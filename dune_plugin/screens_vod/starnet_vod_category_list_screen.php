<?php
require_once 'lib/abstract_preloaded_regular_screen.php';
require_once 'lib/vod_category.php';
require_once 'starnet_vod_list_screen.php';

class Starnet_Vod_Category_List_Screen extends Abstract_Preloaded_Regular_Screen
{
    const ID = 'vod_category_list';

    const FAV_MOVIES_GROUP_CAPTION = 'plugin_favorites';
    const FAV_MOVIES_GROUP_ICON = 'plugin_file://img/fav_movie.png';

    const SEARCH_MOVIES_GROUP_CAPTION = 'search';
    const SEARCH_MOVIES_GROUP_ICON = 'plugin_file://img/search_movie.png';

    const FILTER_MOVIES_GROUP_CAPTION = 'filter';
    const FILTER_MOVIES_GROUP_ICON = 'plugin_file://img/filter_movie.png';

    const HISTORY_MOVIES_GROUP_CAPTION = 'plugin_history';
    const HISTORY_MOVIES_GROUP_ICON = 'plugin_file://img/history_movie.png';

    /**
     * @var array
     */
    private $category_list;

    /**
     * @var array
     */
    private $category_index;

    /**
     * @param string $category_id
     * @return false|string
     */
    public static function get_media_url_string($category_id)
    {
        return MediaURL::encode(array('screen_id' => static::ID, 'category_id' => $category_id,));
    }

    /**
     * @param MediaURL $media_url
     * @param $plugin_cookies
     * @return array
     */
    public function get_action_map(MediaURL $media_url, &$plugin_cookies)
    {
        $actions = array(
            GUI_EVENT_KEY_ENTER => Action_Factory::open_folder(),
            GUI_EVENT_KEY_C_YELLOW => User_Input_Handler_Registry::create_action($this, ACTION_RELOAD, TR::t('vod_screen_reload_playlist')),
        );

        $popup_menu = User_Input_Handler_Registry::create_action($this, GUI_EVENT_KEY_POPUP_MENU);
        if (count($this->get_vod_lists()) > 1) {
            $popup_menu['caption'] = TR::t('vod_screen_change_playlist');
            if (is_limited_apk()) {
                $actions[GUI_EVENT_KEY_POPUP_MENU] = $popup_menu;
            } else {
                $actions[GUI_EVENT_KEY_B_GREEN] = $popup_menu;
            }
        }

        if (count($this->plugin->config->get_category_modes()) > 1) {
            $actions[GUI_EVENT_KEY_POPUP_MENU] = $popup_menu;
        }

        return $actions;
    }

    /**
     * @inheritDoc
     */
    public function handle_user_input(&$user_input, &$plugin_cookies)
    {
        hd_debug_print(null, true);
        dump_input_handler($user_input);

        if (!isset($user_input->selected_media_url)) {
            return null;
        }

        switch ($user_input->control_id) {
            case ACTION_RELOAD:
                hd_debug_print("reload categories");
                $this->clear_vod();
                $media_url = MediaURL::decode($user_input->parent_media_url);
                $range = $this->get_folder_range($media_url, 0, $plugin_cookies);
                return Action_Factory::update_regular_folder($range, true, -1);

            case ACTION_CHANGE_PLAYLIST:
                $current_idx = $this->plugin->get_setting(PARAM_VOD_IDX, 0);

                if (isset($user_input->{PARAM_PLAYLIST})
                    && $user_input->{PARAM_PLAYLIST} !== false
                    && $user_input->{PARAM_PLAYLIST} !== $current_idx) {
                    $this->plugin->set_setting(PARAM_VOD_IDX, $user_input->{PARAM_PLAYLIST});
                    hd_debug_print("change VOD playlist to: " . $user_input->{PARAM_PLAYLIST});
                    return User_Input_Handler_Registry::create_action($this, ACTION_RELOAD);
                }
                break;

            case ACTION_CHANGE_CATEGORY_MODE:
                if (!isset($user_input->{PARAM_VOD_CATEGORY_MODE})
                    || $user_input->{PARAM_VOD_CATEGORY_MODE} === $this->plugin->config->get_category_mode()) {
                    break;
                }

                hd_debug_print("change VOD category mode to: " . $user_input->{PARAM_VOD_CATEGORY_MODE});
                $this->plugin->config->set_category_mode($user_input->{PARAM_VOD_CATEGORY_MODE});
                unset($this->category_list, $this->category_index);
                $media_url = MediaURL::decode($user_input->parent_media_url);
                $range = $this->get_folder_range($media_url, 0, $plugin_cookies);
                return Action_Factory::update_regular_folder($range, true, -1);

            case GUI_EVENT_KEY_POPUP_MENU:
                $menu_items = array();
                $current_idx = 0;
                $all_vod_lists = $this->get_vod_lists($current_idx);
                if (count($all_vod_lists) > 1) {
                    foreach ($all_vod_lists as $idx => $list) {
                        $add_param[PARAM_PLAYLIST] = $idx;

                        $icon_url = null;
                        if ($idx === $current_idx) {
                            $icon_url = "check.png";
                        }
                        $menu_items[] = $this->plugin->create_menu_item($this, ACTION_CHANGE_PLAYLIST, $list, $icon_url, $add_param);
                    }
                }

                // category list modes (genres, types, ...), the current one is checked
                $category_modes = $this->plugin->config->get_category_modes();
                if (count($category_modes) > 1) {
                    if (!empty($menu_items)) {
                        $menu_items[] = array(GuiMenuItemDef::is_separator => true);
                    }

                    $current_mode = $this->plugin->config->get_category_mode();
                    foreach ($category_modes as $mode => $caption) {
                        $menu_items[] = $this->plugin->create_menu_item($this,
                            ACTION_CHANGE_CATEGORY_MODE,
                            TR::t('vod_categories_by__1', $caption),
                            (string)$mode === $current_mode ? "check.png" : null,
                            array(PARAM_VOD_CATEGORY_MODE => (string)$mode)
                        );
                    }
                }

                if (empty($menu_items)) break;

                return Action_Factory::show_popup_menu($menu_items);
        }

        return null;
    }

    /**
     * @param MediaURL $media_url
     * @param $plugin_cookies
     * @return array
     */
    public function get_all_folder_items(MediaURL $media_url, &$plugin_cookies)
    {
        hd_debug_print(null, true);

        if (is_null($this->category_index) || is_null($this->category_list)) {
            if (!$this->plugin->config->fetchVodCategories($this->category_list, $this->category_index)) {
                hd_debug_print("Error: Fetch categories");
                return array();
            }
        }

        $category_list = $this->category_list;

        if (isset($media_url->category_id)) {
            if (!isset($this->category_index[$media_url->category_id])) {
                hd_debug_print("Error: parent category (id: $media_url->category_id) not found.");
                return array();
            }

            $parent_category = $this->category_index[$media_url->category_id];
            $category_list = $parent_category->get_sub_categories();
        }

        $items = array();

        // Favorites
        if (!isset($media_url->category_id)) {
            $items[] = array(
                PluginRegularFolderItem::media_url => Starnet_Vod_Favorites_Screen::get_media_url_str(),
                PluginRegularFolderItem::caption => TR::t(self::FAV_MOVIES_GROUP_CAPTION),
                PluginRegularFolderItem::view_item_params => array(
                    ViewItemParams::icon_path => self::FAV_MOVIES_GROUP_ICON,
                    ViewItemParams::item_caption_color => DEF_LABEL_TEXT_COLOR_GOLD, // Light yellow
                    ViewItemParams::item_detailed_icon_path => self::FAV_MOVIES_GROUP_ICON,
                )
            );

            // History
            $items[] = array(
                PluginRegularFolderItem::media_url => Starnet_Vod_History_Screen::get_media_url_str(),
                PluginRegularFolderItem::caption => TR::t(self::HISTORY_MOVIES_GROUP_CAPTION),
                PluginRegularFolderItem::view_item_params => array(
                    ViewItemParams::icon_path => self::HISTORY_MOVIES_GROUP_ICON,
                    ViewItemParams::item_caption_color => DEF_LABEL_TEXT_COLOR_TURQUOISE, // Cyan
                    ViewItemParams::item_detailed_icon_path => self::HISTORY_MOVIES_GROUP_ICON,
                )
            );

            // Search
            $items[] = array(
                PluginRegularFolderItem::media_url => Starnet_Vod_Search_Screen::get_media_url_str(),
                PluginRegularFolderItem::caption => TR::t(self::SEARCH_MOVIES_GROUP_CAPTION),
                PluginRegularFolderItem::view_item_params => array(
                    ViewItemParams::icon_path => self::SEARCH_MOVIES_GROUP_ICON,
                    ViewItemParams::item_caption_color => DEF_LABEL_TEXT_COLOR_GREEN, // Green
                    ViewItemParams::item_detailed_icon_path => self::SEARCH_MOVIES_GROUP_ICON,
                )
            );

            // Filter
            if ($this->plugin->config->get_feature(Plugin_Constants::VOD_FILTER_SUPPORTED)) {
                $items[] = array(
                    PluginRegularFolderItem::media_url => Starnet_Vod_Filter_Screen::get_media_url_str(),
                    PluginRegularFolderItem::caption => TR::t(self::FILTER_MOVIES_GROUP_CAPTION),
                    PluginRegularFolderItem::view_item_params => array(
                        ViewItemParams::icon_path => self::FILTER_MOVIES_GROUP_ICON,
                        ViewItemParams::item_caption_color => DEF_LABEL_TEXT_COLOR_GREEN, // Green
                        ViewItemParams::item_detailed_icon_path => self::FILTER_MOVIES_GROUP_ICON,
                    )
                );
            }
        }

        if (empty($category_list)) {
            hd_debug_print("No categories found!");
        } else {
            foreach ($category_list as $category) {
                $category_id = $category->get_id();
                if (!is_null($category->get_sub_categories())) {
                    $media_url_str = self::get_media_url_string($category_id);
                } else {
                    $media_url_str = self::get_movies_media_url_string($category);
                }

                $items[] = array(
                    PluginRegularFolderItem::media_url => $media_url_str,
                    PluginRegularFolderItem::caption => $category->get_caption(),
                    PluginRegularFolderItem::view_item_params => array(
                        ViewItemParams::icon_path => $category->get_icon_path(),
                        ViewItemParams::item_detailed_icon_path => $category->get_icon_path(),
                    )
                );
            }
        }

        return $items;
    }

    /**
     * Movies of a category without sub categories
     *
     * @param Vod_Category $category
     * @return string
     */
    public static function get_movies_media_url_string($category)
    {
        $category_id = $category->get_id();
        $is_special = $category_id === Vod_Category::FLAG_ALL_MOVIES
            || $category_id === Vod_Category::FLAG_SEARCH
            || $category_id === Vod_Category::FLAG_FILTER;

        return $is_special || $category->get_parent() === null
            ? Starnet_Vod_List_Screen::get_media_url_string($category_id, null)
            : Starnet_Vod_List_Screen::get_media_url_string($category->get_parent()->get_id(), $category_id);
    }

    /**
     * M3U VOD playlists to switch between
     *
     * @param int $current_idx
     * @return array
     */
    protected function get_vod_lists(&$current_idx = 0)
    {
        if ($this->plugin->config->get_feature(Plugin_Constants::VOD_ENGINE) !== "M3U") {
            return array();
        }

        return $this->plugin->config->get_vod_list_names($current_idx);
    }

    /**
     * Clear vod information
     * @return void
     */
    public function clear_vod()
    {
        unset($this->category_list, $this->category_index);
        $this->plugin->vod->clear_movie_cache();
        $this->plugin->vod->clear_categories();
        $this->plugin->config->ClearPlaylistCache(false);
    }

    /**
     * @inheritDoc
     */
    public function get_folder_views()
    {
        hd_debug_print(null, true);

        return array(
            $this->plugin->get_screen_view('list_1x12_vod_info_normal'),
        );
    }
}
