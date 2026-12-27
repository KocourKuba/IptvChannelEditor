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

require_once 'vod_series_card_view.php';
require_once 'lib/abstract_regular_screen.php';
require_once 'lib/user_input_handler_registry.php';
require_once 'lib/vod_category.php';
require_once 'lib/epfs/config.php';
require_once 'lib/epfs/rows_factory.php';
require_once 'lib/epfs/gcomps_factory.php';
require_once 'lib/epfs/gcomp_geom.php';
require_once 'lib/text_width.php';

/**
 * NewUI view (r25+) of a movie list: a category, a search or a filter. Rows of posters under the info of the focused
 * movie drawn over its art, as the firmware's own movie lists. It serves the media url of Starnet_Vod_List_Screen,
 * see Default_Dune_Plugin::get_screen_by_url().
 *
 * The next page is loaded when the focus reaches the last rows and the folder is reloaded with it. The rows out of
 * sight are given as placeholders and filled by get_folder_rows().
 */
class Starnet_Vod_Rows_Screen extends Abstract_Regular_Screen
{
    const ID = 'vod_rows_list';

    const ACTION_OPEN_FILTER = 'rows_open_filter';
    const ACTION_OPEN_SEARCH = 'rows_open_search';

    const ROWS_COLS = 9;
    // rows around the focused one given at once, the others are placeholders
    const ROWS_NEAR_FOCUS = 4;
    // the next page is loaded when the focus is in one of the last rows, ahead of the end of the list
    const ROWS_LOAD_AHEAD = 3;
    // how often the view checks whether the next page is needed
    const ROWS_TIMER_MS = 200;
    // movies read at once from a M3U media library
    const M3U_PAGE_SIZE = 270;

    const ROW_ID_PREFIX = 'row';
    const ITEM_ID_PREFIX = 'm';
    const LOADING_ROW_ID = 'ld';
    const ROWS_PARAMS_ID = 'vod_movies';

    // info of the focused movie and its art, the same geometry as the catalog
    const INFO_X = 100;
    const INFO_Y = 40;
    // up to 50 px before a portrait poster at the right of the art: the shell puts the info ~30 px right of INFO_X
    const INFO_WIDTH = 1340;
    const INFO_HEIGHT = 600;
    // the art ends where the rows begin (INFO_HEIGHT), so a poster is seen whole; 16:9 for a landscape art
    const ART_WIDTH = 1067;
    const ART_HEIGHT = 600;
    const ROW_HEIGHT = 302;

    const INFO_TITLE_COLOR = '#FFFFE0FF';
    const INFO_SUBTITLE_COLOR = '#808080FF';
    const INFO_TEXT_COLOR = '#AFAFA0FF';
    const INFO_TEXT_SIZE = 30;
    const INFO_MAX_LINE_ROWS = 2;

    // size of the poster in a row and the watched part
    const POSTER_WIDTH = 190;
    const POSTER_HEIGHT = 285;
    const STICKER_ICON = 28;
    const POSTER_PROGRESS_HEIGHT = 12;
    const PROGRESS_DONE_COLOR = '#3CB043FF';
    const PROGRESS_REST_COLOR = '#404040FF';
    const INFO_PROGRESS_ROW_HEIGHT = 44;
    const INFO_PROGRESS_WIDTH = 320;
    const INFO_PROGRESS_HEIGHT = 12;

    const ROWS_LOADING_URL = 'plugin_file://%shell_ext%/icons/loading_movie_poster_noalpha.png';
    const ROWS_FAILED_URL = 'plugin_file://%shell_ext%/icons/no_movie_poster.png';
    const ROWS_ART_LOADING_URL = 'plugin_file://%shell_ext%/icons/bg0.jpg';
    const HINT_ICON_SIZE = 34;
    const HINT_GAP = 16;
    // the transparent border around the key in the image of a color key (52x50)
    const HINT_KEY_BORDER = 8;
    const HINT_KEY_GAP = 8;

    /**
     * The shown list: key - media url string, movies - Short_Movie[] in the list order, ids - movie id => true,
     * complete - the provider has no more pages
     *
     * @var array|null
     */
    protected $rows_list;

    /**
     * Index of the focused movie
     *
     * @var int
     */
    protected $rows_focus = 0;

    /**
     * Number of the movies in the rows of the last built pane
     *
     * @var int
     */
    protected $rows_shown = 0;

    ///////////////////////////////////////////////////////////////////////

    /**
     * @inheritDoc
     */
    public function get_folder_views()
    {
        return array();
    }

    /**
     * @inheritDoc
     */
    public function get_action_map(MediaURL $media_url, &$plugin_cookies)
    {
        return $this->do_get_action_map();
    }

    /**
     * @return array
     */
    protected function do_get_action_map()
    {
        $actions = array();
        foreach (array(GUI_EVENT_PLUGIN_ROWS_INFO_UPDATE, GUI_EVENT_TIMER, GUI_EVENT_KEY_POPUP_MENU) as $event) {
            $actions[$event] = User_Input_Handler_Registry::create_action($this, $event);
        }

        $actions[GUI_EVENT_KEY_ENTER] = User_Input_Handler_Registry::create_action($this, ACTION_OPEN_FOLDER);
        $actions[GUI_EVENT_KEY_PLAY] = User_Input_Handler_Registry::create_action($this, ACTION_PLAY_ITEM);
        $actions[GUI_EVENT_KEY_D_BLUE] = User_Input_Handler_Registry::create_action($this, ACTION_ADD_FAV);
        $search = User_Input_Handler_Registry::create_action($this, self::ACTION_OPEN_SEARCH);
        $actions[GUI_EVENT_KEY_C_YELLOW] = $search;
        $actions[GUI_EVENT_KEY_SEARCH] = $search;
        if ($this->is_filter_supported()) {
            $actions[GUI_EVENT_KEY_B_GREEN] = User_Input_Handler_Registry::create_action($this, self::ACTION_OPEN_FILTER);
        }

        return $actions;
    }

    /**
     * @return bool
     */
    protected function is_filter_supported()
    {
        return (bool)$this->plugin->config->get_feature(Plugin_Constants::VOD_FILTER_SUPPORTED);
    }

    /**
     * @inheritDoc
     */
    public function handle_user_input(&$user_input, &$plugin_cookies)
    {
        $control_id = $user_input->control_id;
        if ($control_id !== GUI_EVENT_TIMER) {
            hd_debug_print($control_id, true);
        }

        switch ($control_id) {
            case GUI_EVENT_PLUGIN_ROWS_INFO_UPDATE:
                return $this->update_rows_info($user_input);

            case self::ACTION_OPEN_FILTER:
                return Action_Factory::open_folder(Starnet_Vod::newui_url(Starnet_Vod_Filter_Screen::get_media_url_str()), TR::t('filter'));

            case self::ACTION_OPEN_SEARCH:
                return Action_Factory::open_folder(Starnet_Vod::newui_url(Starnet_Vod_Search_Screen::get_media_url_str()), TR::t('search'));
        }

        $reload = $this->make_lost_rows_reload($user_input);
        if ($reload !== null) {
            return $reload;
        }

        if ($control_id === GUI_EVENT_TIMER) {
            return $this->on_rows_timer($user_input);
        }

        if ($control_id === GUI_EVENT_KEY_POPUP_MENU) {
            $menu_items = $this->make_popup_menu_items($user_input);
            return empty($menu_items) ? null : Action_Factory::show_popup_menu($menu_items);
        }

        $movie = isset($user_input->selected_item_id) ? $this->get_rows_movie($user_input->selected_item_id) : null;
        if (is_null($movie)) {
            hd_debug_print('no selected movie', true);
            return null;
        }

        if ($movie->unavailable && ($control_id === ACTION_PLAY_ITEM || $control_id === ACTION_OPEN_FOLDER)) {
            return Action_Factory::show_title_dialog(TR::t('vod_movie_unavailable'), TR::t('vod_movie_unavailable_msg'));
        }

        switch ($control_id) {
            case ACTION_PLAY_ITEM:
                $action = self::play_movie($this->plugin, $movie->id);
                // nothing to play: the movie screen tells about it
                return $action === false ? self::make_open_movie_action($movie) : $action;

            case ACTION_OPEN_FOLDER:
                return self::make_open_movie_action($movie);

            case ACTION_ADD_FAV:
                if (!$this->is_favorite_toggle_allowed($movie)) {
                    return null;
                }

                $this->plugin->vod->change_vod_favorites(
                    $this->plugin->vod->is_favorite_movie_id($movie->id) ? PLUGIN_FAVORITES_OP_REMOVE : PLUGIN_FAVORITES_OP_ADD,
                    $movie->id);
                // the opened lists and the catalog show the favorites too
                return Action_Factory::invalidate_folders(array(), null, true);
        }

        return null;
    }

    /**
     * @param object $user_input
     * @return array
     */
    protected function make_popup_menu_items($user_input)
    {
        $menu_items = array();
        if ($this->is_filter_supported()) {
            $menu_items[] = User_Input_Handler_Registry::create_popup_item($this,
                self::ACTION_OPEN_FILTER, TR::t('filter'), PaneParams::fav_button_green);
        }

        $menu_items[] = User_Input_Handler_Registry::create_popup_item($this,
            self::ACTION_OPEN_SEARCH, TR::t('search'), PaneParams::fav_button_yellow);

        $movie = isset($user_input->selected_item_id) ? $this->get_rows_movie($user_input->selected_item_id) : null;
        if (!is_null($movie) && $this->is_favorite_toggle_allowed($movie)) {
            $menu_items[] = User_Input_Handler_Registry::create_popup_item($this, ACTION_ADD_FAV,
                $this->plugin->vod->is_favorite_movie_id($movie->id) ? TR::t('delete_from_favorite') : TR::t('add_to_favorite'),
                PaneParams::fav_button_blue);
        }

        return $menu_items;
    }

    /**
     * @param Short_Movie $movie
     * @return bool a movie the provider does not return can only leave the favorites
     */
    protected function is_favorite_toggle_allowed($movie)
    {
        return !$movie->unavailable || $this->plugin->vod->is_favorite_movie_id($movie->id);
    }

    ///////////////////////////////////////////////////////////////////////
    // Movie

    /**
     * The card of the movie, see Default_Dune_Plugin::get_screen_by_url()
     *
     * @param Short_Movie $movie
     * @return array
     */
    protected static function make_open_movie_action($movie)
    {
        return Action_Factory::open_folder(
            Starnet_Vod::newui_url(Starnet_Vod_Movie_Screen::get_media_url_string($movie->id, $movie->name, $movie->poster_url, $movie->info)),
            $movie->name);
    }

    /**
     * Starts the movie without its screen, from the saved position
     *
     * @param Default_Dune_Plugin $plugin
     * @param string $movie_id
     * @return array|null|false false - the movie has nothing to play
     */
    public static function play_movie($plugin, $movie_id)
    {
        $movie = $plugin->vod->get_loaded_movie($movie_id);
        if (is_null($movie) || empty($movie->series_list)) {
            hd_debug_print("Movie $movie_id has no series to play");
            return false;
        }

        return self::play_series($plugin, $movie, self::get_series_to_play($plugin, $movie));
    }

    /**
     * Starts the series of the movie from its saved position, the next series follow in the player
     *
     * @param Default_Dune_Plugin $plugin
     * @param Movie $movie
     * @param string|null $series_id null - the first series
     * @return array|null
     */
    public static function play_series($plugin, $movie, $series_id)
    {
        try {
            return $plugin->vod_player_exec($plugin->vod->get_vod_info(
                MediaURL::decode(Starnet_Vod::newui_url(Starnet_Vod_Series_List_Screen::get_media_url_string($movie->id, null, $series_id)))));
        } catch (Exception $ex) {
            hd_debug_print("Movie can't played");
            print_backtrace_exception($ex);
            return Action_Factory::show_title_dialog(TR::t('err_channel_cant_start'), TR::t('warn_msg2__1', $ex->getMessage()));
        }
    }

    /**
     * The last watched series, the next one if it is watched to the end
     *
     * @param Default_Dune_Plugin $plugin
     * @param Movie $movie
     * @return string|null null - the first series
     */
    public static function get_series_to_play($plugin, $movie)
    {
        $last = $plugin->vod->get_last_viewed($movie->id);
        if (is_null($last)) {
            return null;
        }

        list($last_id, $item) = $last;
        if (empty($item[Movie::WATCHED_FLAG])) {
            return $last_id;
        }

        $is_next = false;
        foreach ($movie->series_list as $series) {
            if ($is_next) {
                return (string)$series->id;
            }
            $is_next = (string)$series->id === $last_id;
        }

        return null;
    }

    ///////////////////////////////////////////////////////////////////////
    // List

    /**
     * Key of the pages of the list
     *
     * @param MediaURL $media_url
     * @return string
     */
    protected static function get_list_key(MediaURL $media_url)
    {
        if (empty($media_url->genre_id) || $media_url->category_id === Vod_Category::FLAG_ALL_MOVIES) {
            return $media_url->category_id;
        }

        return $media_url->category_id . "_" . $media_url->genre_id;
    }

    /**
     * Next page of the list
     *
     * @param MediaURL $media_url
     * @param bool $first_page the first page of a search can be prefetched by Starnet_Vod_List_Screen::make_search_action()
     * @return Short_Movie[]
     */
    protected function fetch_movies(MediaURL $media_url, $first_page)
    {
        // account data, the indexes of a M3U media library in a fresh php process
        $this->plugin->vod->get_categories();

        $config = $this->plugin->config;
        if ($media_url->category_id === Vod_Category::FLAG_SEARCH) {
            $movies = $first_page ? $config->takePrefetchedSearchList($media_url->genre_id) : null;
            return is_null($movies) ? $config->getSearchResults($media_url->genre_id) : $movies;
        }

        if ($media_url->category_id === Vod_Category::FLAG_FILTER) {
            return $config->getFilterList($media_url->genre_id);
        }

        $page_size = $config->set_m3u_page_size(self::M3U_PAGE_SIZE);
        $movies = $config->getMovieList(self::get_list_key($media_url));
        $config->set_m3u_page_size($page_size);

        return $movies;
    }

    /**
     * Adds the next page of the list
     *
     * @param MediaURL $media_url
     * @param bool $first_page
     * @return int number of the added movies
     */
    protected function load_rows_page(MediaURL $media_url, $first_page)
    {
        $added = 0;
        $movies = $this->fetch_movies($media_url, $first_page);
        foreach (is_array($movies) ? $movies : array() as $movie) {
            // a provider without paging returns the same movies again
            if (isset($this->rows_list['ids'][$movie->id])) continue;

            $this->rows_list['ids'][$movie->id] = true;
            $this->rows_list['movies'][] = $movie;
            $added++;
        }

        if ($added === 0) {
            $this->rows_list['complete'] = true;
        }

        hd_debug_print("Rows view: added $added movies, total: " . count($this->rows_list['movies']));
        return $added;
    }

    /**
     * @inheritDoc
     */
    public function get_folder_view(MediaURL $media_url, &$plugin_cookies)
    {
        return $this->get_folder_view_v2($media_url, null, $plugin_cookies);
    }

    /**
     * @param MediaURL $media_url
     * @param string|null $sel_state selection state of the reloaded folder
     * @param object $plugin_cookies
     * @return array
     */
    public function get_folder_view_v2(MediaURL $media_url, $sel_state, &$plugin_cookies)
    {
        hd_debug_print(null, true);

        $key = $media_url->get_raw_string();
        if (is_null($this->rows_list) || $this->rows_list['key'] !== $key) {
            // a new list, the same one is kept: it is reloaded with the next page, after the favorites change
            // or when it is opened again
            $this->plugin->config->reset_movie_counter($media_url->category_id === Vod_Category::FLAG_SEARCH
                && $this->plugin->config->hasPrefetchedSearchList($media_url->genre_id));
            $this->plugin->config->try_reset_pages();
            $this->rows_list = array('key' => $key, 'movies' => array(), 'ids' => array(), 'complete' => false);
            $this->rows_focus = 0;
            $this->load_rows_page($media_url, true);
        }

        return self::make_rows_folder_view($this->get_rows_pane(), $this->do_get_action_map(),
            $this->rows_list['complete'] ? null : Action_Factory::timer(self::ROWS_TIMER_MS), $sel_state);
    }

    /**
     * @param array $pane
     * @param array $actions
     * @param array|null $timer
     * @param string|null $sel_state
     * @return array
     */
    protected static function make_rows_folder_view($pane, $actions, $timer, $sel_state)
    {
        return array(
            PluginFolderView::view_kind => PLUGIN_FOLDER_VIEW_ROWS,
            PluginFolderView::multiple_views_supported => false,
            PluginFolderView::folder_type => null,
            PluginFolderView::archive => null,
            PluginFolderView::data => array(
                PluginRowsFolderView::pane => $pane,
                PluginRowsFolderView::actions => $actions,
                PluginRowsFolderView::timer => $timer,
                PluginRowsFolderView::sel_state => $sel_state,
            )
        );
    }

    /**
     * The movies are kept only in memory: a new php process or a list opened after this one has not got them, the keys
     * on the shown tiles would find no movie. The folder is loaded again instead
     *
     * @param object $user_input
     * @return array|null null when the list of the folder is there
     */
    protected function make_lost_rows_reload($user_input)
    {
        if (!isset($user_input->parent_media_url)) {
            return null;
        }

        $key = MediaURL::decode($user_input->parent_media_url)->get_raw_string();
        if (!is_null($this->rows_list) && $this->rows_list['key'] === $key) {
            return null;
        }

        hd_debug_print('The movies of the rows view are lost, the folder is loaded again');
        return Action_Factory::invalidate_folders(array($user_input->parent_media_url));
    }

    /**
     * Timer of the view while the list has more pages: loads the next page when the focus is in the last rows and
     * reloads the folder with it (the focus stays), otherwise waits again
     *
     * @param object $user_input
     * @return array|null
     */
    protected function on_rows_timer($user_input)
    {
        if (is_null($this->rows_list)) {
            return null;
        }

        $count = count($this->rows_list['movies']);
        $reload = $count > $this->rows_shown;
        if (!$reload && !$this->rows_list['complete']
            && $this->rows_focus >= $count - self::ROWS_LOAD_AHEAD * self::ROWS_COLS) {
            $reload = $this->load_rows_page(MediaURL::decode($this->rows_list['key']), false) > 0;
        }

        if ($reload) {
            return Action_Factory::invalidate_folders(
                array(isset($user_input->parent_media_url) ? $user_input->parent_media_url : $this->rows_list['key']));
        }

        return $this->rows_list['complete'] ? null : Action_Factory::change_behaviour($this->do_get_action_map(), self::ROWS_TIMER_MS);
    }

    ///////////////////////////////////////////////////////////////////////
    // Rows

    /**
     * @return array
     */
    protected static function get_rows_template()
    {
        return Rows_Factory::regular_row_template(self::ROWS_PARAMS_ID, null, 'vod', null, null, self::ROW_HEIGHT, -1);
    }

    /**
     * @return array
     */
    protected function get_rows_pane()
    {
        $count = count($this->rows_list['movies']);
        $this->rows_shown = $count;
        $num_rows = (int)ceil($count / self::ROWS_COLS);
        $focus_row = (int)($this->rows_focus / self::ROWS_COLS);
        $template = self::get_rows_template();

        $rows = array(Rows_Factory::vgap_row(20));
        $with_placeholders = false;
        for ($row_ndx = 0; $row_ndx < $num_rows; $row_ndx++) {
            if (abs($row_ndx - $focus_row) <= self::ROWS_NEAR_FOCUS) {
                $rows[] = $this->make_rows_row($template, $row_ndx);
            } else {
                $rows[] = array(
                    PluginRow::type => PLUGIN_ROW_TYPE_DUP,
                    PluginRow::id => self::ROW_ID_PREFIX . $row_ndx,
                    PluginRow::data => self::LOADING_ROW_ID,
                    PluginRow::options => PLUGIN_ROW_OPT_LOADING | PLUGIN_ROW_OPT_OPTIMIZE_INVISIBLE,
                );
                $with_placeholders = true;
            }
        }

        if ($count === 0) {
            $rows[] = Rows_Factory::gcomps_row('empty',
                array(GComps_Factory::label(GComp_Geom::place_top_left(1500, 60, 125, 0), null,
                    TR::t('tv_screen_not_found'), 1, self::INFO_SUBTITLE_COLOR, 36)),
                '', 1920, 230);
        }

        $initial_item_id = null;
        $initial_row_id = null;
        if ($this->rows_focus > 0 && $this->rows_focus < $count) {
            $initial_item_id = self::ITEM_ID_PREFIX . $this->rows_focus;
            $initial_row_id = self::ROW_ID_PREFIX . $focus_row;
        }

        $pane = Rows_Factory::pane($rows, Rows_Factory::focus(GCOMP_FOCUS_DEFAULT_CUT_IMAGE, GCOMP_FOCUS_DEFAULT_RECT), null,
            false, true, -1, $initial_item_id, $initial_row_id, 0.84, 0.0, -0.8, 50);
        $pane[PluginRowsPane::horizontal_focus_end_min_offset] = 0;

        if ($with_placeholders) {
            $items = array();
            for ($i = 0; $i < self::ROWS_COLS; $i++) {
                // the id is a suffix of the item id, the row id is prepended
                $items[] = Rows_Factory::add_regular_item(".$i", self::ROWS_LOADING_URL);
            }
            $loading_row = Rows_Factory::regular_row_from_template($template, self::LOADING_ROW_ID, $items);
            $loading_row[PluginRow::options] = PLUGIN_ROW_OPT_LOADING;
            $pane[PluginRowsPane::row_dup_map] = array(self::LOADING_ROW_ID => $loading_row);
        }

        self::set_pane_geometry($pane, $count === 0);

        $def_params = Rows_Factory::variable_params(200, self::ROW_HEIGHT, 0, 190, 285, 7, 10, self::INFO_TEXT_COLOR, 28);
        $sel_params = Rows_Factory::variable_params(200, self::ROW_HEIGHT, 0, 200, 300, 0, 10, self::INFO_TITLE_COLOR, 28);
        Rows_Factory::set_item_params_template($pane, self::ROWS_PARAMS_ID, Rows_Factory::item_params($def_params, $sel_params, null,
            self::ROWS_LOADING_URL, self::ROWS_FAILED_URL, 3, 3, Rows_Factory::margins(8, 4, 4, 6)));

        return $pane;
    }

    /**
     * @param array $pane
     * @param bool $is_empty
     * @return void
     */
    protected static function set_pane_geometry(&$pane, $is_empty = false)
    {
        Rows_Factory::pane_set_geometry($pane, 1920, 1080, 0, 0, $is_empty ? 0 : self::INFO_HEIGHT, 0,
            self::INFO_WIDTH, self::INFO_HEIGHT - self::INFO_Y, self::INFO_X, self::INFO_Y, self::ART_WIDTH, self::ART_HEIGHT);
    }

    /**
     * Rows given as placeholders by get_rows_pane()
     *
     * @param MediaURL $media_url
     * @param array $row_ids
     * @return array
     */
    public function get_folder_rows(MediaURL $media_url, $row_ids)
    {
        hd_debug_print(null, true);

        $num_rows = !is_null($this->rows_list) && $this->rows_list['key'] === $media_url->get_raw_string()
            ? (int)ceil(count($this->rows_list['movies']) / self::ROWS_COLS) : 0;
        $template = self::get_rows_template();
        $prefix_len = strlen(self::ROW_ID_PREFIX);

        $rows = array();
        foreach ($row_ids as $row_id) {
            $row_ndx = strncmp($row_id, self::ROW_ID_PREFIX, $prefix_len) === 0 ? (int)substr($row_id, $prefix_len) : -1;
            if ($row_ndx >= 0 && $row_ndx < $num_rows) {
                $rows[] = $this->make_rows_row($template, $row_ndx);
            } else {
                // a stub without a row in the reply is asked again endlessly
                hd_debug_print("No row for: $row_id");
                $rows[] = Rows_Factory::empty_reply_row($row_id);
            }
        }

        return array(PluginFolderRows::rows => $rows);
    }

    /**
     * @param array $template from get_rows_template()
     * @param int $row_ndx
     * @return array
     */
    protected function make_rows_row($template, $row_ndx)
    {
        $movies = $this->rows_list['movies'];
        $from = $row_ndx * self::ROWS_COLS;
        $to = min($from + self::ROWS_COLS, count($movies));

        $items = array();
        for ($i = $from; $i < $to; $i++) {
            $items[] = Rows_Factory::add_regular_item(self::ITEM_ID_PREFIX . $i, self::get_rows_poster($movies[$i]), null,
                $this->get_rows_movie_stickers($movies[$i], $i === $from));
        }

        return Rows_Factory::regular_row_from_template($template, self::ROW_ID_PREFIX . $row_ndx, $items);
    }

    /**
     * Never empty: an item of a row without an icon url string kills the shell (seen by the author of Melange)
     *
     * @param Short_Movie $movie
     * @return string
     */
    protected static function get_rows_poster($movie)
    {
        return is_string($movie->poster_url) && $movie->poster_url !== '' ? $movie->poster_url : self::ROWS_FAILED_URL;
    }

    /**
     * Stickers of the movie in a row: watched in the top left corner, favorite in the top right corner, the watched part
     * at the bottom
     *
     * @param Short_Movie $movie
     * @param bool $preload the item also loads the images of the info, see get_preload_stickers()
     * @param bool $mark_favorite
     * @return array|null
     */
    protected function get_rows_movie_stickers($movie, $preload = false, $mark_favorite = true)
    {
        $stickers = $preload ? self::get_preload_stickers() : array();
        if ($mark_favorite && $this->plugin->vod->is_favorite_movie_id($movie->id)) {
            $stickers = array_merge($stickers, self::get_rows_sticker('fav_on.png', false));
        }

        $last = $this->plugin->vod->get_last_viewed($movie->id);
        if (!is_null($last)) {
            $viewed = Starnet_Vod::get_viewed_position($last[1]);
            if (!empty($last[1][Movie::WATCHED_FLAG])) {
                $stickers = array_merge($stickers, self::get_rows_sticker('eye_show.png', true));
            } else if (!is_null($viewed)) {
                $y = self::POSTER_HEIGHT - self::POSTER_PROGRESS_HEIGHT;
                $stickers[] = Rows_Factory::add_regular_sticker_rect(self::PROGRESS_REST_COLOR,
                    Rows_Factory::r(0, $y, self::POSTER_WIDTH, self::POSTER_PROGRESS_HEIGHT));
                $stickers[] = Rows_Factory::add_regular_sticker_rect(self::PROGRESS_DONE_COLOR,
                    Rows_Factory::r(0, $y, max(4, (int)(self::POSTER_WIDTH * $viewed[0] / $viewed[1])), self::POSTER_PROGRESS_HEIGHT));
            }
        }

        return empty($stickers) ? null : $stickers;
    }

    /**
     * Icon in the top corner of a poster
     *
     * @param string $image
     * @param bool $left the top left corner, otherwise the top right one
     * @return array
     */
    protected static function get_rows_sticker($image, $left)
    {
        $bg = RowsItemsParams::fav_sticker_bg_width;
        $x = $left ? 0 : self::POSTER_WIDTH - $bg;
        $pad = ($bg - self::STICKER_ICON) / 2;
        return array(
            Rows_Factory::add_regular_sticker_rect(RowsItemsParams::fav_sticker_bg_color, Rows_Factory::r($x, 0, $bg, $bg)),
            Rows_Factory::add_regular_sticker_image(get_image_path($image),
                Rows_Factory::r($x + $pad, $pad, self::STICKER_ICON, self::STICKER_ICON)),
        );
    }

    /**
     * Stickers that load the images of the info hints and the movie card with the posters: all of them in the last pixel
     * of the poster. The shell loads the images of the first info only after the posters of the rows, so the plates were
     * drawn without their round corners and the keys without their icons for a while (device, r25)
     *
     * @return array
     */
    protected static function get_preload_stickers()
    {
        $images = array(PaneParams::fav_button_green, PaneParams::fav_button_yellow, PaneParams::fav_button_blue);
        foreach (array('play_small', 'fav_on', 'fav_off', 'filter', 'search', 'remove') as $name) {
            $images[] = get_image_path("$name.png");
        }
        foreach (array('menu', 'accent', 'surface', 'hint') as $kind) {
            $images[] = get_image_path("card_circle_{$kind}_" . Vod_Series_Card_View::BTN_RADIUS . '.png');
        }

        $stickers = array();
        $r = Rows_Factory::r(self::POSTER_WIDTH - 1, self::POSTER_HEIGHT - 1, 1, 1);
        foreach ($images as $url) {
            $stickers[] = Rows_Factory::add_regular_sticker_image($url, $r);
        }

        return $stickers;
    }

    /**
     * @param string $item_id
     * @return Short_Movie|null
     */
    protected function get_rows_movie($item_id)
    {
        $idx = self::get_rows_movie_index($item_id);
        return $idx >= 0 && isset($this->rows_list['movies'][$idx]) ? $this->rows_list['movies'][$idx] : null;
    }

    /**
     * @param string $item_id
     * @return int -1 not a movie (a placeholder)
     */
    protected static function get_rows_movie_index($item_id)
    {
        $prefix_len = strlen(self::ITEM_ID_PREFIX);
        if (strncmp($item_id, self::ITEM_ID_PREFIX, $prefix_len) !== 0) {
            return -1;
        }

        $idx = (string)substr($item_id, $prefix_len);
        return ctype_digit($idx) ? (int)$idx : -1;
    }

    ///////////////////////////////////////////////////////////////////////
    // Info of the focused movie

    /**
     * @param object $user_input
     * @return array|null
     */
    protected function update_rows_info($user_input)
    {
        if (!isset($user_input->item_id, $user_input->folder_key)) {
            return null;
        }

        $movie = $this->get_rows_movie($user_input->item_id);
        if (is_null($movie)) {
            return null;
        }

        // the next page is loaded by the timer, the firmware does not run a post action of the info update
        $this->rows_focus = self::get_rows_movie_index($user_input->item_id);

        return $this->make_rows_info_action($user_input, $movie, $this->get_rows_key_hints($movie));
    }

    /**
     * @param object $user_input
     * @param Short_Movie $movie
     * @param array $hints see add_key_hints()
     * @return array
     */
    protected function make_rows_info_action($user_input, $movie, $hints)
    {
        $art_url = empty($movie->big_poster_url) ? $movie->poster_url : $movie->big_poster_url;

        return Action_Factory::update_rows_info(
            $user_input->folder_key,
            $user_input->item_id,
            $this->get_rows_info_defs($movie, $hints),
            empty($art_url) ? self::ROWS_ART_LOADING_URL : $art_url,
            self::ROWS_ART_LOADING_URL,
            $this->get_rows_art_mask(),
            array(),
            null,
            true
        );
    }

    /**
     * @return string
     */
    protected function get_rows_art_mask()
    {
        return get_image_path('vod_rows_mask.png');
    }

    /**
     * Title, original title, the chips of the ratings and the age, the facts (year, country, length, genres) and the
     * description. The full info can be a provider request per movie: only a movie that is already loaded has it, the
     * others show the info of their list
     *
     * @param Short_Movie $short_movie
     * @param array $hints see add_key_hints()
     * @return array
     */
    protected function get_rows_info_defs($short_movie, $hints)
    {
        $title = TR::translate((string)$short_movie->name);
        $subtitle = '';
        $lines = array();
        $chips = array();
        $facts = array();
        $description = '';

        $movie = $short_movie->unavailable || $short_movie->id === '' ? null : $this->plugin->vod->get_cached_movie($short_movie->id);
        if (is_null($movie)) {
            // the name and the lines of the known values
            $info = explode('|', TR::translate((string)$short_movie->info));
            array_shift($info);
            $info = array_filter(array_map('trim', $info), 'strlen');
            if (!empty($info)) {
                $lines[] = implode(' · ', $info);
            }
        } else {
            $info = $movie->get_movie_array();
            $title = $info[PluginMovie::name] === '' ? $title : $info[PluginMovie::name];
            $subtitle = $info[PluginMovie::name_original];
            $description = $info[PluginMovie::description];
            $length = (int)$info[PluginMovie::length_min];
            $chips = Vod_Series_Card_View::get_info_chips($info);
            $facts = Vod_Series_Card_View::get_info_facts($info,
                $length > 0 ? TR::load('vod_rows_length__2', (int)($length / 60), $length % 60) : '');
        }

        $width = self::INFO_WIDTH;
        $height = self::INFO_HEIGHT - self::INFO_Y;
        $item_h = 40;
        $defs = array();

        $y = 20;
        $defs[] = GComps_Factory::label_v2(GComp_Geom::place_top_left($width, 56, 0, $y), null,
            $title, 1, self::INFO_TITLE_COLOR, 56, 'info_title',
            array('line_spacing' => 0, 'min_font_size' => 45, 'valign' => VALIGN_BOTTOM, 'fit' => GCOMP_TEXT_FIT_APPEND_ELLIPSIS));
        $y += 56 + 7;

        // the original title and the chips of the ratings aligned right share one line
        $has_subtitle = $subtitle !== '' && $subtitle !== $title;
        if ($has_subtitle || !empty($chips)) {
            $chips_w = empty($chips) ? 0 : Vod_Series_Card_View::get_chips_width($chips);
            if (!empty($chips)) {
                Vod_Series_Card_View::add_chips($defs, $chips, $width - $chips_w, $y - 1);
            }
            if ($has_subtitle) {
                $defs[] = GComps_Factory::label(GComp_Geom::place_top_left($width - $chips_w - ($chips_w > 0 ? 20 : 0), $item_h + 6, 0, $y - 3), null,
                    $subtitle, 1, self::INFO_SUBTITLE_COLOR, 36, 'info_subtitle',
                    array('line_spacing' => 0, 'min_font_size' => 20, 'fit' => GCOMP_TEXT_FIT_APPEND_ELLIPSIS));
            }
            $y += $item_h + 15;
        } else {
            $y += 10;
        }

        foreach (Vod_Series_Card_View::get_facts_lines($facts) as $line) {
            Vod_Series_Card_View::add_facts($defs, $line, 0, $y, $width);
            $y += $item_h + 10;
        }

        foreach ($lines as $line) {
            // a long text takes two lines and ends with an ellipsis, the label cuts what the estimate missed
            foreach (Text_Width::wrap($line, self::INFO_TEXT_SIZE, $width, self::INFO_MAX_LINE_ROWS) as $i => $row) {
                if ($i > 0) {
                    $y += self::INFO_TEXT_SIZE + 5;
                }
                $defs[] = GComps_Factory::label(GComp_Geom::place_top_left($width, $item_h + 6, 0, $y - 3), null,
                    $row, 1, self::INFO_TEXT_COLOR, self::INFO_TEXT_SIZE, null, array('fit' => GCOMP_TEXT_FIT_APPEND_ELLIPSIS));
            }
            $y += $item_h + 10;
        }

        $bottom_y = $height - PaneParams::fav_btn_height;
        $last = $short_movie->id === '' ? null : $this->plugin->vod->get_last_viewed($short_movie->id);
        $viewed = is_null($last) ? null : Starnet_Vod::get_viewed_position($last[1]);
        if (!is_null($viewed)) {
            $bottom_y -= self::INFO_PROGRESS_ROW_HEIGHT;
            self::add_info_progress($defs, $viewed[0], $viewed[1], $bottom_y);
        }

        $description = trim($description);
        if ($description !== '') {
            $y -= 10;
            // n lines take n * (size + spacing) - spacing
            $max_lines = (int)(($bottom_y - 10 - $y + 5) / (self::INFO_TEXT_SIZE + 5));
            if ($max_lines > 0) {
                $defs[] = GComps_Factory::label(GComp_Geom::place_top_left($width, -1, 0, $y), null,
                    $description, $max_lines, self::INFO_TEXT_COLOR, self::INFO_TEXT_SIZE, 'info_desc', array('line_spacing' => 5));
            }
        }

        self::add_key_hints($defs, $hints, $height - PaneParams::fav_btn_height);

        return $defs;
    }

    /**
     * @param array $defs
     * @param int $position
     * @param int $duration
     * @param int $y
     * @return void
     */
    protected static function add_info_progress(&$defs, $position, $duration, $y)
    {
        // the middle of the letters of the label is lower than the middle of its row
        $bar_y = $y + (int)((self::INFO_PROGRESS_ROW_HEIGHT - self::INFO_PROGRESS_HEIGHT) / 2) + 6;
        $defs[] = GComps_Factory::get_rect_def(
            GComp_Geom::place_top_left(self::INFO_PROGRESS_WIDTH, self::INFO_PROGRESS_HEIGHT, 0, $bar_y), null, self::PROGRESS_REST_COLOR);
        $defs[] = GComps_Factory::get_rect_def(
            GComp_Geom::place_top_left(max(4, (int)(self::INFO_PROGRESS_WIDTH * $position / $duration)), self::INFO_PROGRESS_HEIGHT, 0, $bar_y),
            null, self::PROGRESS_DONE_COLOR);

        if ($duration > $position) {
            $defs[] = GComps_Factory::label(GComp_Geom::place_top_left(600, self::INFO_PROGRESS_ROW_HEIGHT, self::INFO_PROGRESS_WIDTH + 40, $y), null,
                TR::load('vod_rows_left__1', format_duration_seconds($duration - $position)), 1,
                self::INFO_TEXT_COLOR, PaneParams::fav_btn_font_size);
        }
    }

    /**
     * Keys of the movie: Play with its caption, the color keys with the icons of what they do
     *
     * @param Short_Movie $movie
     * @param bool $in_history the green key deletes the movie from the history
     * @return array see add_key_hints()
     */
    protected function get_rows_key_hints($movie, $in_history = false)
    {
        $hints = array();
        if (!$movie->unavailable) {
            $hints[] = array('', get_image_path('play_small.png'), TR::load('vod_card_watch'));
        }

        if ($in_history) {
            $hints[] = array(PaneParams::fav_button_green, get_image_path('remove.png'), '');
        } else if ($this->is_filter_supported()) {
            $hints[] = array(PaneParams::fav_button_green, get_image_path('filter.png'), '');
        }

        $hints[] = array(PaneParams::fav_button_yellow, get_image_path('search.png'), '');

        if ($this->is_favorite_toggle_allowed($movie)) {
            // the icon shows the state: a filled heart - the movie is in favorites
            $in_favorites = $this->plugin->vod->is_favorite_movie_id($movie->id);
            $hints[] = array(PaneParams::fav_button_blue, get_image_path($in_favorites ? 'fav_on.png' : 'fav_off.png'), '',
                get_image_path($in_favorites ? 'fav_off.png' : 'fav_on.png'));
        }

        return $hints;
    }

    /**
     * Key images with the icons and captions in one line
     *
     * @param array $defs
     * @param array $hints list of array(key image or '', icon, caption or '' [, icon of the other state])
     * @param int $y
     * @return void
     */
    protected static function add_key_hints(&$defs, $hints, $y)
    {
        $x = 0;
        $icon_dy = (PaneParams::fav_btn_height - self::HINT_ICON_SIZE) / 2;
        foreach ($hints as $hint) {
            list($key, $icon, $caption) = $hint;
            // every hint on a plate as the buttons of the movie card. The key image has a transparent border of
            // HINT_KEY_BORDER: it starts at the edge of the plate, the key itself after the padding
            $key_w = $key === '' ? self::HINT_KEY_BORDER : PaneParams::fav_btn_width - self::HINT_KEY_BORDER + self::HINT_KEY_GAP;
            $text_w = $caption === '' ? 0 : Text_Width::get($caption, PaneParams::fav_btn_font_size);
            $plate_w = $key_w + self::HINT_ICON_SIZE + ($caption === '' ? 0 : $text_w + 14) + self::HINT_KEY_BORDER;
            Vod_Series_Card_View::add_plate($defs, $x, $y, $plate_w, PaneParams::fav_btn_height, Vod_Series_Card_View::BTN_RADIUS, 'hint');

            if ($key !== '') {
                $defs[] = GComps_Factory::get_image_def(
                    GComp_Geom::place_top_left(PaneParams::fav_btn_width, PaneParams::fav_btn_height, $x, $y), null, $key);
            }

            $icon_geom = GComp_Geom::place_top_left(self::HINT_ICON_SIZE, self::HINT_ICON_SIZE, $x + $key_w, $y + $icon_dy);
            if (isset($hint[3])) {
                // after the shell rereads the epfs files it loads only the images of the info shown right after a move of
                // the focus (device, r25): the icon of the other state is sent too, invisible, so that the info after
                // the key finds it loaded
                $defs[] = GComps_Factory::get_image_def($icon_geom, null, $hint[3], false, true, null, null, null, 0);
            }
            $defs[] = GComps_Factory::get_image_def($icon_geom, null, $icon);

            if ($caption !== '') {
                $defs[] = GComps_Factory::label(
                    GComp_Geom::place_top_left($text_w + 4, -1, $x + $key_w + self::HINT_ICON_SIZE + 10, $y - 4), null,
                    $caption, 1, PaneParams::fav_btn_font_color, PaneParams::fav_btn_font_size);
            }

            $x += $plate_w + self::HINT_GAP;
        }
    }
}
