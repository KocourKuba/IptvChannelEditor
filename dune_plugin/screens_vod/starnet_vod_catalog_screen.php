<?php
/**
 * The MIT License (MIT)
 *
 * @Author: sharky72 (https://github.com/KocourKuba)
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to
 * deal in the Software without restriction, including without limitation the
 * rights to use, copy, modify, merge, publish, distribute, sublicense
 * of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included
 * in all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL
 * THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING
 * FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER
 * DEALINGS IN THE SOFTWARE.
 */

require_once 'starnet_vod_rows_screen.php';

/**
 * NewUI view (r25+) of the media library: every row is a category of the provider or a local group (favorites, history)
 * with its first movies and the "show all" tile, the list of the row titles on the left is made by the firmware. It is
 * the pane of the top menu item (see Starnet_Epfs_Handler::update_vod_topmenu()); the classic interface of the plugin
 * opens the classic Starnet_Vod_Category_List_Screen.
 *
 * The rows are stubs that the firmware asks for by get_folder_rows() one by one: an invalidation of the pane saved in
 * the epfs file asks only its stubs again, so the local groups and the favorite marks are up to date after it.
 */
class Starnet_Vod_Catalog_Screen extends Starnet_Vod_Rows_Screen
{
    const ID = 'vod_catalog';

    const ACTION_GREEN_KEY = 'catalog_green_key';
    const ACTION_SHOW_ALL = 'catalog_show_all';
    const PARAM_ROW_ID = 'catalog_row_id';

    const ROW_TILES = 10;
    const ROW_STUBS = 9;
    const ROW_INACTIVE_HEIGHT = 300;
    const TITLE_ROW_HEIGHT = 55;
    const ITEMS_ROW_PREFIX = 'r';
    const TITLE_ROW_PREFIX = 't';
    const GROUP_PREFIX = 'g';
    const PARAMS_ID = 'vod_catalog';

    // tails of the item ids after <row id>:
    const ITEM_MORE = 'more';
    const ITEM_NOTE = 'note';
    const ITEM_STUB = 'stub';
    // a movie tile: <index>.<hash of the movie id>. The shell keeps the info of a tile by its id, a favorites or
    // history row that has changed gives its tiles new ids
    const ITEM_MOVIE_SEP = '.';

    const GROUP_FAVORITES = 'favorites';
    const GROUP_HISTORY = 'history';

    const MORE_ICON_URL = 'plugin_file://%shell_ext%/icons/more.png';

    /**
     * Rows of the media library: row id => title, list_key or local group, media url of "show all",
     * total - number of the movies of a loaded local group
     *
     * @var array
     */
    protected $catalog_rows = array();

    /**
     * Movies of the rows: row id => Short_Movie[]
     *
     * @var array
     */
    protected $catalog_movies = array();

    /**
     * Movies of the local groups, each one can be a request to the provider: movie id => Short_Movie
     *
     * @var array
     */
    protected $local_movies = array();

    /**
     * Categories the movies of the rows belong to
     *
     * @var Vod_Category[]|null
     */
    protected $catalog_categories;

    ///////////////////////////////////////////////////////////////////////

    /**
     * @return array
     */
    protected function do_get_action_map()
    {
        $actions = parent::do_get_action_map();
        unset($actions[GUI_EVENT_TIMER]);
        // the key does not depend on the row in the action map, the handler looks at the selected row
        $actions[GUI_EVENT_KEY_B_GREEN] = User_Input_Handler_Registry::create_action($this, self::ACTION_GREEN_KEY);
        $actions[GUI_EVENT_KEY_CLEAR] = User_Input_Handler_Registry::create_action($this, ACTION_ITEM_DELETE);

        return $actions;
    }

    /**
     * @inheritDoc
     */
    public function handle_user_input(&$user_input, &$plugin_cookies)
    {
        switch ($user_input->control_id) {
            case self::ACTION_GREEN_KEY:
                // on a movie of the history row: delete it, as on the history screen. Otherwise the filter
                if (isset($user_input->selected_item_id) && $this->get_selected_row_group($user_input) === self::GROUP_HISTORY) {
                    return $this->delete_selected_movie($user_input);
                }

                if (!$this->is_filter_supported()) {
                    return null;
                }
                $user_input->control_id = self::ACTION_OPEN_FILTER;
                break;

            case ACTION_ITEM_DELETE:
                return $this->delete_selected_movie($user_input);

            case ACTION_ITEMS_CLEAR:
                $this->plugin->vod->set_history_movies(array());
                return Action_Factory::invalidate_folders(array(), null, true);

            case ACTION_OPEN_FOLDER:
                $action = $this->open_special_item($user_input, $plugin_cookies);
                if ($action !== false) {
                    return $action;
                }
                break;

            case self::ACTION_SHOW_ALL:
                return $this->open_row(safe_get_value($user_input, self::PARAM_ROW_ID));

            case ACTION_CHANGE_PLAYLIST:
                if (!isset($user_input->{PARAM_PLAYLIST})) {
                    return null;
                }

                hd_debug_print("change VOD playlist to: " . $user_input->{PARAM_PLAYLIST});
                $this->plugin->set_setting(PARAM_VOD_IDX, $user_input->{PARAM_PLAYLIST});
                return $this->reload_catalog($plugin_cookies);

            case ACTION_CHANGE_CATEGORY_MODE:
                if (!isset($user_input->{PARAM_VOD_CATEGORY_MODE})
                    || $user_input->{PARAM_VOD_CATEGORY_MODE} === $this->plugin->config->get_category_mode()) {
                    return null;
                }

                hd_debug_print("change VOD category mode to: " . $user_input->{PARAM_VOD_CATEGORY_MODE});
                $this->plugin->config->set_category_mode($user_input->{PARAM_VOD_CATEGORY_MODE});
                return $this->reload_catalog($plugin_cookies);

            case ACTION_RELOAD:
                return $this->reload_catalog($plugin_cookies);
        }

        // actions with the selected movie, it is found by get_rows_movie()
        return parent::handle_user_input($user_input, $plugin_cookies);
    }

    /**
     * The catalog restores its rows itself, see ensure_catalog_rows()
     *
     * @inheritDoc
     */
    protected function make_lost_rows_reload($user_input)
    {
        return null;
    }

    /**
     * Local group of the selected row, on a tile or on the row titles on the left
     *
     * @param object $user_input
     * @return string|null null - a category
     */
    protected function get_selected_row_group($user_input)
    {
        if (isset($user_input->selected_item_id)) {
            list($row_id,) = self::parse_item_id($user_input->selected_item_id);
        } else if (isset($user_input->selected_row_id)) {
            // the items row or the title row of the group
            $row_id = (string)substr($user_input->selected_row_id, strlen(self::ITEMS_ROW_PREFIX));
        } else {
            return null;
        }

        $this->ensure_catalog_rows();
        return isset($this->catalog_rows[$row_id]) ? $this->catalog_rows[$row_id]['group'] : null;
    }

    /**
     * Deletes the movie from the history or the favorites, the row it is selected in
     *
     * @param object $user_input
     * @return array|null
     */
    protected function delete_selected_movie($user_input)
    {
        $movie = isset($user_input->selected_item_id) ? $this->get_rows_movie($user_input->selected_item_id) : null;
        if (is_null($movie)) {
            return null;
        }

        $group = $this->get_selected_row_group($user_input);
        if ($group === self::GROUP_HISTORY) {
            hd_debug_print("Delete movie from history: $movie->id");
            $this->plugin->vod->remove_movie_from_history($movie->id);
        } else if ($group === self::GROUP_FAVORITES) {
            $this->plugin->vod->change_vod_favorites(PLUGIN_FAVORITES_OP_REMOVE, $movie->id);
        } else {
            return null;
        }

        return Action_Factory::invalidate_folders(array(), null, true);
    }

    /**
     * ENTER on a tile that is not a movie
     *
     * @param object $user_input
     * @param object $plugin_cookies
     * @return array|null|false false - it is a movie
     */
    protected function open_special_item($user_input, &$plugin_cookies)
    {
        if (!isset($user_input->selected_item_id)) {
            return null;
        }

        list($row_id, $tail) = self::parse_item_id($user_input->selected_item_id);
        if ($tail === self::ITEM_MORE) {
            return $this->open_row($row_id);
        }

        if ($tail === self::ITEM_NOTE) {
            $auth_action = $this->get_auth_action();
            if (!is_null($auth_action)) {
                return $auth_action;
            }

            $this->ensure_catalog_rows();
            // the row is not loaded: the next view asks for it again. A row that is not known is the note of a pane
            // without the catalog
            return isset($this->catalog_rows[$row_id])
                ? Action_Factory::invalidate_folders(array($user_input->parent_media_url)) : $this->reload_catalog($plugin_cookies);
        }

        return strncmp($tail, self::ITEM_STUB, strlen(self::ITEM_STUB)) === 0 ? null : false;
    }

    /**
     * "Show all" of the row: its tile and ENTER on its title on the left
     *
     * @param string|null $row_id
     * @return array|null
     */
    protected function open_row($row_id)
    {
        $this->ensure_catalog_rows();
        if (!isset($this->catalog_rows[$row_id])) {
            return null;
        }

        $row = $this->catalog_rows[$row_id];
        return Action_Factory::open_folder($row['url'], $row['title']);
    }

    /**
     * The media library is read from the provider again
     *
     * @param object $plugin_cookies
     * @return array
     */
    protected function reload_catalog(&$plugin_cookies)
    {
        hd_debug_print('reload catalog');

        $this->plugin->vod->clear_movie_cache();
        $this->plugin->config->ClearPlaylistCache(false);
        $this->clear_catalog();

        if (is_null($this->plugin->vod->get_categories())) {
            $auth_action = $this->get_auth_action();
            return is_null($auth_action) ? Action_Factory::show_title_dialog(TR::t('err_load_vod')) : $auth_action;
        }

        // the row list of the saved pane stays after an invalidation, so the pane is saved again
        return Starnet_Epfs_Handler::store_vod_epf($plugin_cookies)
            ? Action_Factory::reread_all_epfs(true, Action_Factory::invalidate_folders(array(), null, true))
            : Action_Factory::invalidate_folders(array(), null, true);
    }

    /**
     * @return array|null the dialog that asks the one-time code, the catalog is read again after it
     */
    protected function get_auth_action()
    {
        return $this->plugin->config->get_vod_auth_action(User_Input_Handler_Registry::create_action($this, ACTION_RELOAD));
    }

    /**
     * The categories and their movies are read again by the next view
     *
     * @return void
     */
    public function clear_catalog()
    {
        $this->plugin->vod->clear_categories();
        $this->catalog_rows = array();
        $this->catalog_movies = array();
        $this->local_movies = array();
    }

    /**
     * @inheritDoc
     */
    protected function make_popup_menu_items($user_input)
    {
        $menu_items = array();
        $config = $this->plugin->config;

        // on the row titles on the left
        if (!isset($user_input->selected_item_id) && $this->get_selected_row_group($user_input) === self::GROUP_HISTORY) {
            $menu_items[] = $this->plugin->create_menu_item($this, ACTION_ITEMS_CLEAR, TR::t('clear_history'), 'brush.png');
        }

        if ($config->get_feature(Plugin_Constants::VOD_ENGINE) === "M3U") {
            $current_idx = 0;
            $lists = $config->get_vod_list_names($current_idx);
            if (count($lists) > 1) {
                foreach ($lists as $idx => $name) {
                    $menu_items[] = $this->plugin->create_menu_item($this, ACTION_CHANGE_PLAYLIST, $name,
                        (string)$idx === (string)$current_idx ? 'check.png' : null, array(PARAM_PLAYLIST => $idx));
                }
                $menu_items[] = $this->plugin->create_menu_item($this, GuiMenuItemDef::is_separator);
            }
        }

        $category_modes = $config->get_category_modes();
        if (count($category_modes) > 1) {
            $current_mode = $config->get_category_mode();
            foreach ($category_modes as $mode => $caption) {
                $menu_items[] = $this->plugin->create_menu_item($this, ACTION_CHANGE_CATEGORY_MODE,
                    TR::t('vod_categories_by__1', $caption), (string)$mode === $current_mode ? 'check.png' : null,
                    array(PARAM_VOD_CATEGORY_MODE => (string)$mode));
            }
            $menu_items[] = $this->plugin->create_menu_item($this, GuiMenuItemDef::is_separator);
        }

        $menu_items[] = $this->plugin->create_menu_item($this, ACTION_RELOAD, TR::t('vod_screen_reload_playlist'), 'refresh.png');
        $menu_items[] = $this->plugin->create_menu_item($this, GuiMenuItemDef::is_separator);

        return array_merge($menu_items, parent::make_popup_menu_items($user_input));
    }

    ///////////////////////////////////////////////////////////////////////
    // Rows and their data

    /**
     * @inheritDoc
     */
    public function get_folder_view_v2(MediaURL $media_url, $sel_state, &$plugin_cookies)
    {
        hd_debug_print(null, true);

        $this->build_catalog_rows();
        return self::make_rows_folder_view($this->get_catalog_pane(), $this->do_get_action_map(), null, $sel_state);
    }

    /**
     * The pane of the top menu item
     *
     * @param object $plugin_cookies
     * @return array|null null - the media library is not available
     */
    public function get_folder_view_for_epf(&$plugin_cookies)
    {
        if (is_null($this->plugin->vod->get_categories())) {
            return null;
        }

        $this->build_catalog_rows();
        return self::make_rows_folder_view($this->get_catalog_pane(), $this->do_get_action_map(), null, null);
    }

    /**
     * The pane of the top menu item before the first successful load of the media library: ENTER loads it
     *
     * @return array
     */
    public function get_empty_view_for_epf()
    {
        $this->catalog_rows = array();
        return self::make_rows_folder_view($this->get_catalog_pane(), $this->do_get_action_map(), null, null);
    }

    /**
     * One row a call, the firmware asks for the others next. Always a row with the asked id: after a reply without rows
     * the firmware asks again at once
     *
     * @inheritDoc
     */
    public function get_folder_rows(MediaURL $media_url, $row_ids)
    {
        $id = isset($row_ids[0]) ? (string)$row_ids[0] : '';
        hd_debug_print($id, true);
        $this->ensure_catalog_rows();

        $row_id = (string)substr($id, strlen(self::ITEMS_ROW_PREFIX));
        if (isset($this->catalog_rows[$row_id])) {
            $row = $this->make_catalog_row($row_id);
        } else {
            // a row of a saved pane that the provider does not have anymore
            hd_debug_print("Unknown row: $id");
            $row = $this->make_failed_row($row_id);
        }

        return array(PluginFolderRows::rows => array($row));
    }

    /**
     * The failed row keeps the ids of the stub it replaces: the group of its title row on the left and the item ids of
     * the row. A row in an unknown group crashes the shell (SIGSEGV in string_set_remove)
     *
     * @param string $row_id
     * @return array
     */
    protected function make_failed_row($row_id)
    {
        return $this->make_row_from_items($row_id, '', array(self::make_note_item($row_id)));
    }

    /**
     * @param string $row_id
     * @return array
     */
    protected static function make_note_item($row_id)
    {
        return Rows_Factory::add_regular_item(self::make_item_id($row_id, self::ITEM_NOTE), self::ROWS_FAILED_URL,
            TR::load('vod_catalog_row_failed'));
    }

    /**
     * Rows of the media library in the order of the provider: the local groups and the categories, the sub categories
     * instead of their parent. The local groups change while the catalog is under another screen, their movies are
     * collected again; the movies of the categories are kept until a reload
     *
     * @return void
     */
    protected function build_catalog_rows()
    {
        $this->catalog_rows = array();

        $categories = $this->plugin->vod->get_categories();
        if ($categories !== $this->catalog_categories) {
            // read again: the movies can be of another account
            $this->catalog_categories = $categories;
            $this->catalog_movies = array();
            $this->local_movies = array();
        }

        foreach ($this->get_shown_local_groups() as $group) {
            $row_id = self::make_row_id($group);
            unset($this->catalog_movies[$row_id]);
            $is_history = $group === self::GROUP_HISTORY;
            $this->catalog_rows[$row_id] = array(
                'title' => TR::load($is_history
                    ? Starnet_Vod_Category_List_Screen::HISTORY_MOVIES_GROUP_CAPTION : Starnet_Vod_Category_List_Screen::FAV_MOVIES_GROUP_CAPTION),
                'group' => $group,
                'list_key' => null,
                'url' => Starnet_Vod::newui_url($is_history
                    ? Starnet_Vod_History_Screen::get_media_url_str() : Starnet_Vod_Favorites_Screen::get_media_url_str()),
            );
        }

        $this->add_category_rows(is_null($categories) ? array() : $categories);

        hd_debug_print('Catalog rows: ' . count($this->catalog_rows));
    }

    /**
     * @param Vod_Category[] $categories
     * @return void
     */
    protected function add_category_rows($categories)
    {
        foreach ($categories as $category) {
            $sub_categories = $category->get_sub_categories();
            if (!is_null($sub_categories)) {
                $this->add_category_rows($sub_categories);
                continue;
            }

            $category_id = $category->get_id();
            // these are not lists of movies
            if ($category_id === Vod_Category::FLAG_SEARCH || $category_id === Vod_Category::FLAG_FILTER) continue;

            $url = Starnet_Vod::newui_url(Starnet_Vod_Category_List_Screen::get_movies_media_url_string($category));
            $this->catalog_rows[self::make_row_id($url)] = array(
                'title' => TR::translate((string)$category->get_caption()),
                'group' => null,
                'list_key' => self::get_list_key(MediaURL::decode($url)),
                'url' => $url,
            );
        }
    }

    /**
     * @param string $key unique in the catalog, the row id does not depend on the place of the row
     * @return string
     */
    protected static function make_row_id($key)
    {
        return substr(md5($key), 0, 8);
    }

    /**
     * @return string[] the local groups shown as rows, in the order of the rows
     */
    public function get_shown_local_groups()
    {
        $groups = array();
        if ($this->plugin->vod->get_favorite_movie_ids()->size() !== 0) {
            $groups[] = self::GROUP_FAVORITES;
        }

        if (count($this->plugin->vod->get_history_movies()) !== 0) {
            $groups[] = self::GROUP_HISTORY;
        }

        return $groups;
    }

    /**
     * Local groups that have their row in the saved pane
     *
     * @param string $content json of the pane
     * @return string[]
     */
    public static function get_saved_local_groups($content)
    {
        $groups = array();
        foreach (array(self::GROUP_FAVORITES, self::GROUP_HISTORY) as $group) {
            if (strpos($content, '"' . self::GROUP_PREFIX . self::make_row_id($group) . '"') !== false) {
                $groups[] = $group;
            }
        }

        return $groups;
    }

    /**
     * A fresh php process has no rows, also the pane of the top menu is shown without a request of its view
     *
     * @return void
     */
    protected function ensure_catalog_rows()
    {
        if (empty($this->catalog_rows)) {
            $this->build_catalog_rows();
        }
    }

    /**
     * The local groups have changed, their movies are collected again
     *
     * @return void
     */
    public function clear_local_rows()
    {
        $this->catalog_rows = array();
    }

    /**
     * Movies of the row, loaded if they are not yet. An empty result is not kept: it can be a failure of the request
     *
     * @param string $row_id
     * @return Short_Movie[]
     */
    protected function get_row_movies($row_id)
    {
        if (isset($this->catalog_movies[$row_id])) {
            return $this->catalog_movies[$row_id];
        }

        if (!isset($this->catalog_rows[$row_id])) {
            return array();
        }

        $row = $this->catalog_rows[$row_id];
        if (is_null($row['group'])) {
            // the first page always. A list opened over the catalog keeps its place
            $config = $this->plugin->config;
            $state = $config->get_list_state();
            $page_size = $config->set_m3u_page_size(self::ROW_TILES);
            $config->reset_movie_counter();
            $config->try_reset_pages();
            $movies = $config->getMovieList($row['list_key']);
            $config->set_m3u_page_size($page_size);
            $config->set_list_state($state);
            $movies = is_array($movies) ? array_slice($movies, 0, self::ROW_TILES) : array();
        } else {
            $movies = $this->load_local_group_movies($row_id, $row['group']);
        }

        if (!empty($movies)) {
            $this->catalog_movies[$row_id] = $movies;
        }

        return $movies;
    }

    /**
     * Favorites or history, the first ROW_TILES of them
     *
     * @param string $row_id
     * @param string $group
     * @return Short_Movie[]
     */
    protected function load_local_group_movies($row_id, $group)
    {
        $ids = $group === self::GROUP_HISTORY
            ? array_keys($this->plugin->vod->get_history_movies()) : $this->plugin->vod->get_favorite_movie_ids()->get_order();
        $this->catalog_rows[$row_id]['total'] = count($ids);

        $movies = array();
        foreach (array_slice($ids, 0, self::ROW_TILES) as $movie_id) {
            $movie_id = (string)$movie_id;
            if (isset($this->local_movies[$movie_id])) {
                $movies[] = $this->local_movies[$movie_id];
                continue;
            }

            $movie = $this->plugin->vod->get_loaded_movie($movie_id);
            if (is_null($movie) || $movie->name === '') {
                // removed by the provider or its request failed: the tile keeps the place, it can be deleted from the group
                $short_movie = new Short_Movie($movie_id, TR::load('vod_movie_unavailable'), '', '|' . TR::load('vod_movie_unavailable_msg'));
                $short_movie->unavailable = true;
            } else {
                $short_movie = new Short_Movie($movie_id, $movie->name, $movie->poster_url);
                $this->local_movies[$movie_id] = $short_movie;
            }
            $movies[] = $short_movie;
        }

        return $movies;
    }

    /**
     * @param string $row_id
     * @return array
     */
    protected function make_catalog_row($row_id)
    {
        $group = $this->catalog_rows[$row_id]['group'];
        $items = array();
        foreach ($this->get_row_movies($row_id) as $i => $movie) {
            // all movies of the favorites row are favorites, no need to mark them
            $items[] = Rows_Factory::add_regular_item(self::make_item_id($row_id, $i . self::ITEM_MOVIE_SEP . self::make_movie_hash($movie)
                    . self::ITEM_MOVIE_SEP . $this->make_movie_state_hash($movie)),
                self::get_rows_poster($movie), null, $this->get_rows_movie_stickers($movie, $i === 0, $group !== self::GROUP_FAVORITES));
        }

        $show_all = null;
        if (empty($items)) {
            // ENTER on it tries again
            $items[] = self::make_note_item($row_id);
        } else if (is_null($group) || safe_get_value($this->catalog_rows[$row_id], 'total', 0) > self::ROW_TILES) {
            // a local group has "show all" only if the row does not hold all its movies, the end of a category is not known
            $items[] = Rows_Factory::add_regular_item(self::make_item_id($row_id, self::ITEM_MORE), self::MORE_ICON_URL,
                TR::load('vod_catalog_show_all'));
            $show_all = $this->make_show_all_action($row_id);
        }

        return $this->make_row_from_items($row_id, $this->catalog_rows[$row_id]['title'], $items, $show_all);
    }

    /**
     * ENTER on the title of the row on the left runs it, without it ENTER moves the focus into the row
     *
     * @param string $row_id
     * @return array
     */
    protected function make_show_all_action($row_id)
    {
        return User_Input_Handler_Registry::create_action($this, self::ACTION_SHOW_ALL, null, array(self::PARAM_ROW_ID => $row_id));
    }

    /**
     * Row the firmware asks for by get_folder_rows()
     *
     * @param string $row_id
     * @return array
     */
    protected function make_stub_row($row_id)
    {
        $items = array();
        for ($i = 0; $i < self::ROW_STUBS; $i++) {
            $items[] = Rows_Factory::add_regular_item(self::make_item_id($row_id, self::ITEM_STUB . $i), self::ROWS_LOADING_URL);
        }

        // a category opens without its first page, the number of movies of a local group is not known yet
        $row = $this->make_row_from_items($row_id, $this->catalog_rows[$row_id]['title'], $items,
            is_null($this->catalog_rows[$row_id]['group']) ? $this->make_show_all_action($row_id) : null);
        $row[PluginRow::options] = PLUGIN_ROW_OPT_LOADING;

        return $row;
    }

    /**
     * @param string $row_id
     * @param string $title
     * @param array $items
     * @param array|null $show_all_action
     * @return array
     */
    protected function make_row_from_items($row_id, $title, $items, $show_all_action = null)
    {
        $template = Rows_Factory::regular_row_template(self::PARAMS_ID, $title, self::GROUP_PREFIX . $row_id, null, $show_all_action,
            self::ROW_HEIGHT, self::ROW_INACTIVE_HEIGHT);
        $row = Rows_Factory::regular_row_from_template($template, self::ITEMS_ROW_PREFIX . $row_id, $items);
        $row[PluginRow::data][PluginRegularRow::inactive_left_padding] = 120;

        return $row;
    }

    /**
     * @return array
     */
    protected function get_catalog_pane()
    {
        $rows = array(Rows_Factory::vgap_row(10, 10));
        foreach ($this->catalog_rows as $row_id => $row) {
            $rows[] = Rows_Factory::title_row(self::TITLE_ROW_PREFIX . $row_id, $row['title'], self::GROUP_PREFIX . $row_id,
                TitleRowsParams::width, self::TITLE_ROW_HEIGHT, TitleRowsParams::def_caption_color, 30, 100, 9, 0,
                true, TitleRowsParams::fade_color, TitleRowsParams::lite_fade_color);
            $rows[] = $this->make_stub_row($row_id);
        }

        $is_empty = empty($this->catalog_rows);
        if ($is_empty) {
            $rows[] = $this->make_failed_row('empty');
        }
        $rows[] = Rows_Factory::vgap_row(80, 80);

        $pane = Rows_Factory::pane($rows, Rows_Factory::focus(GCOMP_FOCUS_DEFAULT_CUT_IMAGE, GCOMP_FOCUS_DEFAULT_RECT), null,
            !$is_empty, false, -1, null, null, 0.89, 0.0, -0.5, 50);
        $pane[PluginRowsPane::horizontal_focus_end_min_offset] = 130;
        // the list of the rows on the left takes no more than a third of the screen: the shell adds ~110 px of paddings to
        // the header width. A longer title is drawn with a smaller font, down to header_min_font_size
        if (defined('PluginRowsPane::max_header_width')) {
            $pane[PluginRowsPane::max_header_width] = 530;
            $pane[PluginRowsPane::header_min_font_size] = 24;
        }
        self::set_pane_geometry($pane);

        $def_params = Rows_Factory::variable_params(200, self::ROW_HEIGHT, 0, 190, 285, 7, 10, self::INFO_TEXT_COLOR, 28);
        $sel_params = Rows_Factory::variable_params(200, self::ROW_HEIGHT, 0, 200, 300, 0, 10, self::INFO_TITLE_COLOR, 28);
        $inactive_params = Rows_Factory::variable_params(200, self::ROW_INACTIVE_HEIGHT, 5, 190, 285, 0, 0,
            RowsItemsParams::inactive_caption_color, 28);
        Rows_Factory::set_item_params_template($pane, self::PARAMS_ID, Rows_Factory::item_params($def_params, $sel_params, $inactive_params,
            self::ROWS_LOADING_URL, self::ROWS_FAILED_URL, 3, 3, Rows_Factory::margins(3, 3, 3, 4)));

        return $pane;
    }

    ///////////////////////////////////////////////////////////////////////
    // Items

    /**
     * @param string $row_id
     * @param string $tail
     * @return string
     */
    protected static function make_item_id($row_id, $tail)
    {
        return "$row_id:$tail";
    }

    /**
     * @param Short_Movie $movie
     * @return string
     */
    protected static function make_movie_hash($movie)
    {
        return substr(md5($movie->id), 0, 6);
    }

    /**
     * The shell keeps the info of a tile by its id and does not ask it again: a new id for a new state of the movie
     *
     * @param Short_Movie $movie
     * @return string
     */
    protected function make_movie_state_hash($movie)
    {
        $vod = $this->plugin->vod;
        return substr(md5(json_encode(array($vod->is_favorite_movie_id($movie->id), $vod->get_last_viewed($movie->id)))), 0, 4);
    }

    /**
     * @param string $item_id
     * @return array row id, tail
     */
    protected static function parse_item_id($item_id)
    {
        $pos = strrpos($item_id, ':');
        return $pos === false ? array('', '') : array((string)substr($item_id, 0, $pos), (string)substr($item_id, $pos + 1));
    }

    /**
     * @inheritDoc
     */
    protected function get_rows_movie($item_id)
    {
        list($row_id, $tail) = self::parse_item_id($item_id);
        $parts = explode(self::ITEM_MOVIE_SEP, $tail);
        if (count($parts) !== 3 || !ctype_digit($parts[0])) {
            return null;
        }

        // the movies are lost in a fresh php process
        $this->ensure_catalog_rows();
        $movies = $this->get_row_movies($row_id);
        $idx = (int)$parts[0];

        // a tile of a row that has changed since: another movie is at its place now
        return isset($movies[$idx]) && $parts[1] === self::make_movie_hash($movies[$idx]) ? $movies[$idx] : null;
    }

    /**
     * @inheritDoc
     */
    protected function update_rows_info($user_input)
    {
        if (!isset($user_input->item_id, $user_input->folder_key)) {
            return null;
        }

        list($row_id, $tail) = self::parse_item_id($user_input->item_id);
        if ($tail === self::ITEM_MORE) {
            // only the title of the row
            $this->ensure_catalog_rows();
            return isset($this->catalog_rows[$row_id])
                ? $this->make_rows_info_action($user_input, new Short_Movie('', $this->catalog_rows[$row_id]['title'], ''), array()) : null;
        }

        if ($tail === self::ITEM_NOTE) {
            return $this->make_rows_info_action($user_input, new Short_Movie('', TR::load('err_load_vod'), ''), array());
        }

        // null - a stub
        $movie = $this->get_rows_movie($user_input->item_id);
        if (is_null($movie)) {
            return null;
        }

        $in_history = isset($this->catalog_rows[$row_id]) && $this->catalog_rows[$row_id]['group'] === self::GROUP_HISTORY;
        return $this->make_rows_info_action($user_input, $movie, $this->get_rows_key_hints($movie, $in_history));
    }

    /**
     * @inheritDoc
     */
    protected function get_rows_art_mask()
    {
        return 'plugin_file://%shell_ext%/icons/mask.png';
    }
}
