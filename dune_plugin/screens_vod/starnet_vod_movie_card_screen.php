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

require_once 'lib/abstract_controls_screen.php';
require_once 'lib/epfs/gcomps_factory.php';
require_once 'lib/epfs/gcomp_geom.php';
require_once 'lib/text_width.php';
require_once 'starnet_vod_movie_screen.php';
require_once 'starnet_vod_rows_screen.php';
require_once 'vod_series_card_view.php';

/**
 * NewUI card of a movie (r25+), a gcomps screen: the info and the buttons at the top, the line of the seasons and the row
 * of the episodes under them (Vod_Series_Card_View); UP/DOWN go between the three zones. The plugin draws the selection
 * itself, the keys change the components by change_gcomps. A movie with one series has no seasons and episodes.
 *
 * It serves the media url of Starnet_Vod_Movie_Screen, see Default_Dune_Plugin::get_screen_by_url(). A movie without data
 * is shown by that screen.
 */
class Starnet_Vod_Movie_Card_Screen extends Starnet_Vod_Movie_Screen
{
    const ID = 'vod_movie_card';

    const MENU_WATCH = 0;
    const MENU_FAVORITE = 1;
    const MENU_SELECT = 3;
    const MENU_WATCHED = 10;

    const KEY_GREEN_ICON_URL = 'plugin_file://%shell_ext%/icons/green.png';
    const KEY_BLUE_ICON_URL = 'plugin_file://%shell_ext%/icons/blue.png';

    const BACKGROUND_COLOR = '#000000FF';

    /**
     * Movie of the focus state below, null - not set in this php process
     *
     * @var string|null
     */
    protected $state_key = null;

    /**
     * Where the focus is, Vod_Series_Card_View::ZONE_*
     *
     * @var int
     */
    protected $series_zone = Vod_Series_Card_View::ZONE_BUTTONS;

    /**
     * The selected button, MENU_*
     *
     * @var int
     */
    protected $series_btn = self::MENU_WATCH;

    /**
     * Index of the open season
     *
     * @var int
     */
    protected $series_season = 0;

    /**
     * Index of the selected episode in the open season
     *
     * @var int
     */
    protected $series_ep = 0;

    /**
     * First shown line of the description
     *
     * @var int
     */
    protected $series_desc_top = 0;

    /**
     * The open menu of the 'Version' button, null - closed. sel, top and the items:
     * list of array(quality id, caption, checked)
     *
     * @var array|null
     */
    protected $series_menu = null;

    ///////////////////////////////////////////////////////////////////////

    /**
     * @inheritDoc
     */
    public function get_action_map(MediaURL $media_url, &$plugin_cookies)
    {
        // the actions bring the movie themselves, as the gcomps screens of shell_ext do
        $params = array('movie_id' => $media_url->movie_id);

        $actions = array();
        foreach (array(GUI_EVENT_KEY_UP, GUI_EVENT_KEY_DOWN, GUI_EVENT_KEY_LEFT, GUI_EVENT_KEY_RIGHT, GUI_EVENT_KEY_ENTER, GUI_EVENT_KEY_RETURN,
                     GUI_EVENT_KEY_PLAY, GUI_EVENT_KEY_P_PLUS, GUI_EVENT_KEY_P_MINUS, GUI_EVENT_KEY_D_BLUE, GUI_EVENT_KEY_B_GREEN) as $key) {
            $actions[$key] = User_Input_Handler_Registry::create_action($this, $key, null, $params);
        }

        return $actions;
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
     * @param string|null $sel_state selection of the reloaded screen
     * @param object $plugin_cookies
     * @return array
     */
    public function get_folder_view_v2(MediaURL $media_url, $sel_state, &$plugin_cookies)
    {
        hd_debug_print(null, true);

        $movie = $this->get_card_movie($media_url->movie_id);
        if (is_null($movie)) {
            return parent::get_folder_view($media_url, $plugin_cookies);
        }

        $this->state_key = $movie->id;
        $this->load_series_state($movie, is_string($sel_state) ? json_decode($sel_state, true) : null);

        $page = GComps_Factory::get_panel_def('page', GComp_Geom::place_top_left(1920, 1080, 0, 0), null,
            Vod_Series_Card_View::get_defs($this->get_series_data($movie)));

        return array(
            PluginFolderView::multiple_views_supported => false,
            PluginFolderView::archive => null,
            PluginFolderView::folder_type => null,
            PluginFolderView::view_kind => PLUGIN_FOLDER_VIEW_GCOMPS,
            PluginFolderView::data => array(
                PluginGCompsFolderView::window_def => GComps_Factory::get_window_def(array($page), null, null, self::BACKGROUND_COLOR),
                PluginGCompsFolderView::sel_state => $this->get_sel_state(),
                PluginGCompsFolderView::actions => $this->get_action_map($media_url, $plugin_cookies),
                PluginGCompsFolderView::timer => null,
            ),
        );
    }

    /**
     * The categories are asked first: they load the account data, and the indexes of a M3U media library in a fresh php
     * process
     *
     * @param string $movie_id
     * @return Movie|null null - the movie has nothing to show or to play
     */
    protected function get_card_movie($movie_id)
    {
        $this->plugin->vod->get_categories();
        $movie = $this->plugin->vod->get_loaded_movie($movie_id);
        return is_null($movie) || empty($movie->series_list) ? null : $movie;
    }

    /**
     * The keys bring no selection state: a restarted php_server takes the focus of the card from the state file
     * written by get_sel_state(), it outlives a restart of php_server, not a reboot
     *
     * @return string
     */
    protected static function get_state_path()
    {
        return get_temp_path(self::ID . '_state.json');
    }

    /**
     * After a restart of php_server the card on the screen gets its focus back
     *
     * @param Movie $movie
     * @return void
     */
    protected function restore_sel_state($movie)
    {
        if ($this->state_key === $movie->id) {
            return;
        }

        $this->state_key = $movie->id;
        $saved = file_exists(self::get_state_path()) ? parse_json_file(self::get_state_path()) : null;
        $state = null;
        if (is_array($saved) && (string)safe_get_value($saved, 'key', '') === $movie->id) {
            $state = json_decode((string)safe_get_value($saved, 'state', ''), true);
        }

        hd_debug_print("Restore the card state of $movie->id: " . (is_array($state) ? 'saved' : 'default'), true);
        $this->load_series_state($movie, is_array($state) ? $state : null);
    }

    /**
     * @return string
     */
    protected function get_sel_state()
    {
        $state = json_encode(array(
            'series_zone' => $this->series_zone,
            'series_btn' => $this->series_btn,
            'series_season' => $this->series_season,
            'series_ep' => $this->series_ep,
            'series_desc_top' => $this->series_desc_top,
        ));

        if ($this->state_key !== null) {
            store_to_json_file(self::get_state_path(), array('key' => $this->state_key, 'state' => $state));
        }

        return $state;
    }

    /**
     * @inheritDoc
     */
    public function handle_user_input(&$user_input, &$plugin_cookies)
    {
        $control_id = $user_input->control_id;
        hd_debug_print($control_id, true);

        if ($control_id === PARAM_FAVORITES) {
            // the movie without data, see get_folder_view_v2()
            return parent::handle_user_input($user_input, $plugin_cookies);
        }

        if (!isset($user_input->movie_id)) {
            return null;
        }

        $movie = $this->get_card_movie($user_input->movie_id);
        if (is_null($movie)) {
            return $control_id === GUI_EVENT_KEY_RETURN ? Action_Factory::close_and_run() : null;
        }

        $this->restore_sel_state($movie);
        return $this->handle_series_input($movie, $user_input);
    }

    ///////////////////////////////////////////////////////////////////////
    // Actions

    /**
     * Qualities the user can choose from, without 'auto'. The series of a movie have the same variants, the first series
     * that has them is taken
     *
     * @param Movie $movie
     * @return array quality id => name
     */
    protected function get_choices($movie)
    {
        if (!$this->plugin->config->get_feature(Plugin_Constants::VOD_QUALITY_SUPPORTED)) {
            return array();
        }

        foreach ($movie->series_list as $series) {
            $choices = array();
            foreach (is_array($series->qualities) ? $series->qualities : array() as $key => $variant) {
                if ((string)$key !== 'auto') {
                    $choices[$key] = TR::translate((string)$variant->name);
                }
            }

            if (!empty($choices)) {
                return $choices;
            }
        }

        return array();
    }

    /**
     * @param array $choices from get_choices()
     * @return string the saved choice, 'auto' if it is not one of the choices
     */
    protected function get_current_choice($choices)
    {
        $current = (string)$this->plugin->get_setting(PARAM_VOD_DEFAULT_QUALITY, 'auto');
        return isset($choices[$current]) ? $current : 'auto';
    }

    /**
     * @param Movie $movie
     * @param string|null $series_id null - the first series
     * @return array|null
     */
    protected function play_card($movie, $series_id)
    {
        return Starnet_Vod_Rows_Screen::play_series($this->plugin, $movie, $series_id);
    }

    /**
     * The opened lists under the card get the new star, the card only changes its button
     *
     * @param Movie $movie
     * @param object $user_input
     * @return array
     */
    protected function toggle_favorite($movie, $user_input)
    {
        $in_favorites = $this->plugin->vod->is_favorite_movie_id($movie->id);
        $this->plugin->vod->change_vod_favorites($in_favorites ? PLUGIN_FAVORITES_OP_REMOVE : PLUGIN_FAVORITES_OP_ADD, $movie->id);

        return $this->update_other_folders($movie, $user_input);
    }

    /**
     * All folders except this card, the card redraws itself
     *
     * @param Movie $movie
     * @param object $user_input
     * @return array
     */
    protected function update_other_folders($movie, $user_input)
    {
        return Action_Factory::invalidate_folders(
            isset($user_input->parent_media_url) ? array($user_input->parent_media_url) : array(),
            $this->make_change_menu_action($movie), true);
    }

    /**
     * @param Movie $movie
     * @return array
     */
    protected function make_change_menu_action($movie)
    {
        $change = GComps_Factory::get_change_def('page', null, null, null, null,
            Vod_Series_Card_View::get_defs($this->get_series_data($movie)), GCOMP_TRANSITION_NONE);
        return Action_Factory::change_gcomps(array($change), null, $this->get_sel_state());
    }

    ///////////////////////////////////////////////////////////////////////
    // State of the page

    /**
     * @param Movie $movie
     * @return bool a movie without seasons and with one series at most
     */
    protected static function is_single_movie($movie)
    {
        return !$movie->has_seasons() && count($movie->series_list) <= 1;
    }

    /**
     * @param Movie $movie
     * @return Movie_Season[] the seasons in their order, none for a movie without seasons
     */
    protected static function get_card_seasons($movie)
    {
        return $movie->has_seasons() ? array_values($movie->seasons_list) : array();
    }

    /**
     * Ids of the series of a season in their order, all series of a movie without seasons
     *
     * @param Movie $movie
     * @param int $season_index
     * @return string[]
     */
    protected static function get_season_series_ids($movie, $season_index)
    {
        $seasons = self::get_card_seasons($movie);
        $season_id = isset($seasons[$season_index]) ? (string)$seasons[$season_index]->id : null;

        $ids = array();
        foreach ($movie->series_list as $series) {
            if (is_null($season_id) || (string)$series->season_id === $season_id) {
                $ids[] = (string)$series->id;
            }
        }

        return $ids;
    }

    /**
     * The series "Watch" plays: the last watched one, the next one if it is watched to the end, else the first
     *
     * @param Movie $movie
     * @return array index of its season, index in the season; -1, -1 if the movie has no series
     */
    protected function get_offered_episode($movie)
    {
        $series_id = Starnet_Vod_Rows_Screen::get_series_to_play($this->plugin, $movie);
        $season_count = max(1, count(self::get_card_seasons($movie)));
        for ($season = 0; $season < $season_count; $season++) {
            $ids = self::get_season_series_ids($movie, $season);
            if (empty($ids)) continue;

            $pos = is_null($series_id) ? 0 : array_search((string)$series_id, $ids, true);
            if ($pos !== false) {
                return array($season, $pos);
            }
        }

        return array(-1, -1);
    }

    /**
     * Episode the row selects when a season is opened: the offered one if it is of this season, else the first not
     * watched one, else the first
     *
     * @param Movie $movie
     * @param int $season_index
     * @param array $history series id => history row
     * @return int
     */
    protected function get_default_episode($movie, $season_index, $history)
    {
        list($offered_season, $offered_ep) = $this->get_offered_episode($movie);
        if ($offered_season === $season_index) {
            return $offered_ep;
        }

        foreach (self::get_season_series_ids($movie, $season_index) as $i => $series_id) {
            if (!isset($history[$series_id]) || empty($history[$series_id][Movie::WATCHED_FLAG])) {
                return $i;
            }
        }

        return 0;
    }

    /**
     * The state of the series page from the selection of the reloaded screen, the offered episode without it
     *
     * @param Movie $movie
     * @param array|null $state
     * @return void
     */
    protected function load_series_state($movie, $state)
    {
        $this->series_menu = null;
        $season_count = count(self::get_card_seasons($movie));
        if (isset($state['series_zone'])) {
            $this->series_zone = (int)$state['series_zone'];
            $this->series_btn = (int)$state['series_btn'];
            $this->series_season = max(0, min(max(0, $season_count - 1), (int)$state['series_season']));
            $this->series_ep = max(0, (int)$state['series_ep']);
            $this->series_desc_top = isset($state['series_desc_top']) ? max(0, (int)$state['series_desc_top']) : 0;
        } else {
            list($season, $ep) = $this->get_offered_episode($movie);
            $this->series_zone = Vod_Series_Card_View::ZONE_BUTTONS;
            $this->series_btn = self::MENU_WATCH;
            $this->series_season = max(0, $season);
            $this->series_ep = max(0, $ep);
            $this->series_desc_top = 0;
        }

        if (!in_array($this->series_btn, $this->get_series_buttons($movie), true)) {
            $this->series_btn = self::MENU_WATCH;
        }
        $this->series_ep = min($this->series_ep, max(0, count(self::get_season_series_ids($movie, $this->series_season)) - 1));
        if (!in_array($this->series_zone, $this->get_series_zones($movie), true)) {
            $this->series_zone = Vod_Series_Card_View::ZONE_BUTTONS;
        }
    }

    /**
     * @param Movie $movie
     * @return int[] buttons of the series page in their order, MENU_*
     */
    protected function get_series_buttons($movie)
    {
        $ids = array(self::MENU_WATCH);
        if (count($this->get_choices($movie)) > 1) {
            $ids[] = self::MENU_SELECT;
        }
        if (!is_null($this->get_selected_series_id($movie))) {
            $ids[] = self::MENU_WATCHED;
        }
        $ids[] = self::MENU_FAVORITE;

        return $ids;
    }

    /**
     * @param Movie $movie
     * @return int[] zones the focus can go to, from the top
     */
    protected function get_series_zones($movie)
    {
        $zones = array(Vod_Series_Card_View::ZONE_BUTTONS);
        if (count(self::get_card_seasons($movie)) > 1) {
            $zones[] = Vod_Series_Card_View::ZONE_SEASONS;
        }
        if (!self::is_single_movie($movie) && count(self::get_season_series_ids($movie, $this->series_season)) > 0) {
            $zones[] = Vod_Series_Card_View::ZONE_EPISODES;
        }

        return $zones;
    }

    ///////////////////////////////////////////////////////////////////////
    // Keys

    /**
     * Keys of the series page
     *
     * @param Movie $movie
     * @param object $user_input
     * @return array|null
     */
    protected function handle_series_input($movie, $user_input)
    {
        $zone = $this->series_zone;
        $control_id = $user_input->control_id;

        if (!is_null($this->series_menu)) {
            return $this->handle_series_menu_input($movie, $control_id);
        }

        switch ($control_id) {
            case GUI_EVENT_KEY_LEFT:
            case GUI_EVENT_KEY_RIGHT:
                $delta = $control_id === GUI_EVENT_KEY_LEFT ? -1 : 1;
                if ($zone === Vod_Series_Card_View::ZONE_BUTTONS) {
                    $ids = $this->get_series_buttons($movie);
                    $pos = array_search($this->series_btn, $ids, true);
                    $pos = $pos === false ? 0 : $pos + $delta;
                    if (!isset($ids[$pos])) {
                        return null;
                    }
                    $this->series_btn = $ids[$pos];
                } else if ($zone === Vod_Series_Card_View::ZONE_SEASONS) {
                    $season = $this->series_season + $delta;
                    if ($season < 0 || $season >= count(self::get_card_seasons($movie))) {
                        return null;
                    }
                    $this->series_season = $season;
                    $this->series_ep = $this->get_default_episode($movie, $season, $this->plugin->vod->get_movie_history($movie->id));
                } else {
                    return $this->move_series_episode($movie, $delta);
                }
                return $this->make_change_menu_action($movie);

            case GUI_EVENT_KEY_UP:
            case GUI_EVENT_KEY_DOWN:
                $zones = $this->get_series_zones($movie);
                $pos = array_search($zone, $zones, true);
                $pos = $pos === false ? 0 : $pos + ($control_id === GUI_EVENT_KEY_UP ? -1 : 1);
                if (!isset($zones[$pos])) {
                    return null;
                }
                $this->series_zone = $zones[$pos];
                return $this->make_change_menu_action($movie);

            case GUI_EVENT_KEY_P_PLUS:
            case GUI_EVENT_KEY_P_MINUS:
                $direction = $control_id === GUI_EVENT_KEY_P_PLUS ? -1 : 1;
                if ($zone === Vod_Series_Card_View::ZONE_EPISODES) {
                    return $this->move_series_episode($movie, $direction * Vod_Series_Card_View::ROW_VISIBLE);
                }
                return $this->scroll_series_description($movie, $direction);

            case GUI_EVENT_KEY_D_BLUE:
                return $this->toggle_favorite($movie, $user_input);

            case GUI_EVENT_KEY_B_GREEN:
                return $this->toggle_episode_watched($movie, $user_input);

            case GUI_EVENT_KEY_RETURN:
                if ($zone === Vod_Series_Card_View::ZONE_BUTTONS) {
                    return Action_Factory::close_and_run();
                }
                $this->series_zone = Vod_Series_Card_View::ZONE_BUTTONS;
                $this->series_btn = self::MENU_WATCH;
                return $this->make_change_menu_action($movie);

            case GUI_EVENT_KEY_PLAY:
                if ($zone === Vod_Series_Card_View::ZONE_EPISODES) {
                    return $this->play_card($movie, $this->get_selected_series_id($movie));
                }
                return $this->play_card($movie, Starnet_Vod_Rows_Screen::get_series_to_play($this->plugin, $movie));

            case GUI_EVENT_KEY_ENTER:
                if ($zone === Vod_Series_Card_View::ZONE_EPISODES) {
                    return $this->play_card($movie, $this->get_selected_series_id($movie));
                }

                if ($zone === Vod_Series_Card_View::ZONE_SEASONS) {
                    $this->series_zone = Vod_Series_Card_View::ZONE_EPISODES;
                    return $this->make_change_menu_action($movie);
                }

                if ($this->series_btn === self::MENU_FAVORITE) {
                    return $this->toggle_favorite($movie, $user_input);
                }

                if ($this->series_btn === self::MENU_WATCHED) {
                    return $this->toggle_episode_watched($movie, $user_input);
                }

                if ($this->series_btn === self::MENU_SELECT) {
                    return $this->open_series_menu($movie);
                }

                return $this->play_card($movie, Starnet_Vod_Rows_Screen::get_series_to_play($this->plugin, $movie));
        }

        return null;
    }

    /**
     * Opens the menu of the 'Version' button over it (the popup menu of the firmware is always in the middle of the
     * screen), the current choice is selected
     *
     * @param Movie $movie
     * @return array|null
     */
    protected function open_series_menu($movie)
    {
        $choices = $this->get_choices($movie);
        if (count($choices) < 2) {
            return null;
        }

        $current = $this->get_current_choice($choices);
        $items = array();
        $sel = 0;
        foreach (safe_merge_array(array('auto' => TR::load('by_default')), $choices) as $key => $name) {
            $checked = (string)$key === $current;
            if ($checked) {
                $sel = count($items);
            }
            $items[] = array((string)$key, $name, $checked);
        }

        $visible = Vod_Series_Card_View::get_menu_visible(self::is_single_movie($movie));
        $this->series_menu = array('items' => $items, 'sel' => $sel, 'top' => max(0, min($sel, count($items) - $visible)));
        return $this->make_change_menu_action($movie);
    }

    /**
     * Keys of the open 'Version' menu: up/down and P+/P- move, OK takes the choice, Return closes, the rest wait
     *
     * @param Movie $movie
     * @param string $control_id
     * @return array|null
     */
    protected function handle_series_menu_input($movie, $control_id)
    {
        $menu = &$this->series_menu;
        $count = count($menu['items']);
        $visible = Vod_Series_Card_View::get_menu_visible(self::is_single_movie($movie));

        switch ($control_id) {
            case GUI_EVENT_KEY_UP:
            case GUI_EVENT_KEY_DOWN:
            case GUI_EVENT_KEY_P_PLUS:
            case GUI_EVENT_KEY_P_MINUS:
                $step = $control_id === GUI_EVENT_KEY_UP || $control_id === GUI_EVENT_KEY_DOWN ? 1 : max(1, $visible - 1);
                $up = $control_id === GUI_EVENT_KEY_UP || $control_id === GUI_EVENT_KEY_P_PLUS;
                $sel = max(0, min($count - 1, $menu['sel'] + ($up ? -$step : $step)));
                if ($sel === $menu['sel']) {
                    return null;
                }
                $menu['sel'] = $sel;
                if ($sel < $menu['top']) {
                    $menu['top'] = $sel;
                } else if ($sel >= $menu['top'] + $visible) {
                    $menu['top'] = $sel - $visible + 1;
                }
                break;

            case GUI_EVENT_KEY_ENTER:
                $this->plugin->set_setting(PARAM_VOD_DEFAULT_QUALITY, $menu['items'][$menu['sel']][0]);
                $this->series_menu = null;
                break;

            case GUI_EVENT_KEY_RETURN:
                $this->series_menu = null;
                break;

            default:
                return null;
        }

        return $this->make_change_menu_action($movie);
    }

    /**
     * @param Movie $movie
     * @param int $delta
     * @return array|null
     */
    protected function move_series_episode($movie, $delta)
    {
        $count = count(self::get_season_series_ids($movie, $this->series_season));
        $ep = max(0, min($count - 1, $this->series_ep + $delta));
        if ($ep === $this->series_ep) {
            return null;
        }

        $this->series_ep = $ep;
        return $this->make_change_menu_action($movie);
    }

    /**
     * P+/P- outside the row of the episodes: the description by a page, the last line of the page stays on the screen
     *
     * @param Movie $movie
     * @param int $direction -1 up, 1 down
     * @return array|null
     */
    protected function scroll_series_description($movie, $direction)
    {
        list(, $visible, $lines) = Vod_Series_Card_View::get_desc_layout($this->get_series_data($movie));
        $max_top = max(0, count($lines) - $visible);
        $top = max(0, min($max_top, $this->series_desc_top + $direction * max(1, $visible - 1)));
        if ($top === $this->series_desc_top) {
            return null;
        }

        $this->series_desc_top = $top;
        return $this->make_change_menu_action($movie);
    }

    /**
     * @param Movie $movie
     * @return string|null id of the selected episode of the open season (the focus can be elsewhere)
     */
    protected function get_selected_series_id($movie)
    {
        $ids = self::get_season_series_ids($movie, $this->series_season);
        return isset($ids[$this->series_ep]) ? $ids[$this->series_ep] : null;
    }

    /**
     * "Watched" mark of the selected episode on or off (the green key, the "Watched" button): off removes its history
     * (the position too), on marks it watched to the end. The history and other lists under the card get the change,
     * the card redraws the row and the buttons
     *
     * @param Movie $movie
     * @param object $user_input
     * @return array|null
     */
    protected function toggle_episode_watched($movie, $user_input)
    {
        $series_id = $this->get_selected_series_id($movie);
        if (is_null($series_id)) {
            return null;
        }

        $viewed = $this->plugin->vod->get_movie_history($movie->id);
        if (empty($viewed[$series_id][Movie::WATCHED_FLAG])) {
            $this->plugin->vod->add_movie_to_history($movie->id, $series_id, array(
                Movie::WATCHED_FLAG => true, Movie::WATCHED_POSITION => 0, Movie::WATCHED_DURATION => -1, Movie::WATCHED_DATE => time()));
        } else {
            $this->plugin->vod->remove_series_from_history($movie->id, $series_id);
        }

        return $this->update_other_folders($movie, $user_input);
    }

    ///////////////////////////////////////////////////////////////////////
    // Data of the page

    /**
     * Label of a season tab: its number, the place in the list for a season without a numeric id
     *
     * @param Movie_Season $season
     * @param int $index
     * @return string
     */
    protected static function get_season_label($season, $index)
    {
        $id = trim((string)$season->id);
        return ctype_digit($id) ? (string)(int)$id : (string)($index + 1);
    }

    /**
     * "S1 E3", "E3" without seasons
     *
     * @param Movie $movie
     * @param int $season_index
     * @param int $ep_index
     * @return string
     */
    protected static function get_episode_code($movie, $season_index, $ep_index)
    {
        $seasons = self::get_card_seasons($movie);
        $code = 'E' . ($ep_index + 1);
        return isset($seasons[$season_index]) ? 'S' . self::get_season_label($seasons[$season_index], $season_index) . " $code" : $code;
    }

    /**
     * The title of an episode: its name with the number in front unless the name already has it ("Серия 5")
     *
     * @param string $name
     * @param int $num
     * @return string
     */
    protected static function get_episode_title($name, $num)
    {
        // the providers give the name as the marker of 'vod_screen_series__1' ("Эпизод: %s") or already loaded:
        // the firmware does not translate a marker glued to the number, and the prefix says nothing in the row
        $name = trim(str_replace(array("\r", "\n"), ' ', TR::translate((string)$name)));
        $prefix = trim(TR::load('vod_screen_series__1', ''));
        if ($prefix !== '' && strpos($name, $prefix) === 0) {
            $name = trim(substr($name, strlen($prefix)));
        }

        // no title, only a number: "Эпизод: 2"
        if ($name === '' || ctype_digit($name)) {
            return TR::load('vod_screen_series__1', $name === '' ? $num : $name);
        }

        return preg_match('/(^|\D)0*' . $num . '(\D|$)/', $name) ? $name : "$num. $name";
    }

    /**
     * The line under an episode: watched or what is left of it
     *
     * @param array|null $row history row
     * @return array the text, the watched part 0..1
     */
    protected static function get_episode_progress($row)
    {
        if (empty($row)) {
            return array('', 0);
        }

        if (!empty($row[Movie::WATCHED_FLAG])) {
            return array(TR::load('vod_card_watched'), 0);
        }

        $viewed = Starnet_Vod::get_viewed_position($row);
        if (is_null($viewed)) {
            return array('', 0);
        }
        list($position, $duration) = $viewed;

        $total_min = max(1, (int)round($duration / 60));
        $left = TR::load('vod_card_min__1', min($total_min, (int)ceil(($duration - $position) / 60)));
        $total = TR::load('vod_card_min__1', $total_min);
        return array(TR::load('vod_card_left__2', $left, $total), $position / $duration);
    }

    /**
     * "8 сезонов": the form of the word by the count, the forms are "one|few|many" (ru), "one|other" (en) or one form
     *
     * @param int $count
     * @param string $forms_key
     * @return string
     */
    protected static function get_count_text($count, $forms_key)
    {
        $forms = explode('|', TR::load($forms_key));
        if (count($forms) >= 3) {
            $n10 = $count % 10;
            $n100 = $count % 100;
            if ($n10 === 1 && $n100 !== 11) {
                $form = $forms[0];
            } else if ($n10 >= 2 && $n10 <= 4 && ($n100 < 12 || $n100 > 14)) {
                $form = $forms[1];
            } else {
                $form = $forms[2];
            }
        } else if (count($forms) === 2) {
            $form = $count === 1 ? $forms[0] : $forms[1];
        } else {
            $form = $forms[0];
        }

        return "$count " . trim($form);
    }

    /**
     * @param Movie $movie
     * @return string
     */
    protected function get_select_caption($movie)
    {
        $choices = $this->get_choices($movie);
        $current = $this->get_current_choice($choices);
        return $current === 'auto' ? TR::load('by_default') : $choices[$current];
    }

    /**
     * What Vod_Series_Card_View draws
     *
     * @param Movie $movie
     * @return array
     */
    protected function get_series_data($movie)
    {
        $info = $movie->get_movie_array();
        $seasons = self::get_card_seasons($movie);
        $history = $this->plugin->vod->get_movie_history($movie->id);
        $single = self::is_single_movie($movie);

        $chips = Vod_Series_Card_View::get_info_chips($info);
        $length = (int)safe_get_value($info, PluginMovie::length_min, -1);
        $year = (int)safe_get_value($info, PluginMovie::year, -1);
        // label, value, lines of a long value
        $details = array(
            array(trim(TR::load('vod_screen_movie_year__1', '')), $year > 0 ? (string)$year : '', 1),
            array(trim(TR::load('vod_screen_movie_country__1', '')), trim((string)safe_get_value($info, PluginMovie::country, '')), 1),
            array(TR::load('vod_card_length'), $single && $length > 0 ? TR::load('vod_rows_length__2', (int)($length / 60), $length % 60) : '', 1),
            array(trim(TR::load('vod_screen_movie_genre__1', '')), trim((string)safe_get_value($info, PluginMovie::genres_str, '')), 1),
            array(trim(TR::load('vod_card_cast')), trim((string)safe_get_value($info, PluginMovie::actors_str, '')), 4),
        );
        foreach ((array)safe_get_value($info, PluginMovie::details, array()) as $name => $value) {
            $details[] = array(rtrim(TR::translate((string)$name), ': ') . ':', trim(TR::translate((string)$value)), 1);
        }

        $buttons = array();
        foreach ($this->get_series_buttons($movie) as $id) {
            if ($id === self::MENU_WATCH) {
                list($season, $ep) = $this->get_offered_episode($movie);
                $caption = $single || $ep < 0
                    ? TR::load('vod_card_watch') : TR::load('vod_card_watch_episode__1', self::get_episode_code($movie, $season, $ep));
                $buttons[] = array($id, $caption, get_image_path('play_small.png'));
            } else if ($id === self::MENU_SELECT) {
                $buttons[] = array($id, TR::load('vod_card_select__1', $this->get_select_caption($movie)), '');
            } else if ($id === self::MENU_WATCHED) {
                // what the button (and the green key) does with the selected episode
                $series_id = $this->get_selected_series_id($movie);
                $watched = !empty($history[$series_id][Movie::WATCHED_FLAG]);
                // icon only buttons: the icon shows the state (the episode is watched, the series is in favorites)
                $buttons[] = array($id, '', get_image_path($watched ? 'eye_show.png' : 'eye_hide.png'), Vod_Series_Card_View::BTN_SOLO_ICON,
                    self::KEY_GREEN_ICON_URL);
            } else if ($this->plugin->vod->is_favorite_movie_id($movie->id)) {
                $buttons[] = array($id, '', get_image_path('fav_on.png'), Vod_Series_Card_View::BTN_SOLO_ICON,
                    self::KEY_BLUE_ICON_URL);
            } else {
                $buttons[] = array($id, '', get_image_path('fav_off.png'), Vod_Series_Card_View::BTN_SOLO_ICON,
                    self::KEY_BLUE_ICON_URL);
            }
        }

        $labels = array();
        foreach ($seasons as $i => $season) {
            $labels[] = self::get_season_label($season, $i);
        }

        $series_list = $movie->series_list;
        $episodes = array();
        $progress = null;
        if ($single) {
            // the watched part of the movie instead of the row of the episodes
            $series_id = $this->get_selected_series_id($movie);
            if (!is_null($series_id) && isset($history[$series_id])) {
                $progress = self::get_episode_progress($history[$series_id]);
                if ($progress[0] === '') {
                    $progress = null;
                }
            }
        }
        foreach ($single ? array() : self::get_season_series_ids($movie, $this->series_season) as $i => $series_id) {
            $series = $series_list[$series_id];
            list($line, $share) = self::get_episode_progress(isset($history[$series_id]) ? $history[$series_id] : null);
            $episodes[] = array(
                'title' => self::get_episode_title($series->name, $i + 1),
                'line' => $line,
                'poster' => is_string($series->poster) ? get_webp_proxy_url($series->poster) : '',
                'watched' => !empty($history[$series_id][Movie::WATCHED_FLAG]),
                'share' => $share,
            );
        }

        return array(
            'title' => (string)safe_get_value($info, PluginMovie::name, ''),
            'subtitle' => self::get_original_title($info),
            'chips' => $chips,
            'details' => $details,
            'desc' => trim(str_replace(array("\r", "\n"), ' ', (string)safe_get_value($info, PluginMovie::description, ''))),
            'desc_top' => $this->series_desc_top,
            'poster' => (string)safe_get_value($info, PluginMovie::poster_url, ''),
            'buttons' => $buttons,
            'btn_sel' => $this->series_btn,
            'season_word' => TR::load('vod_card_season'),
            'seasons' => $labels,
            'season_sel' => $this->series_season,
            'count' => self::get_count_text(count($episodes), 'vod_card_episodes_forms'),
            'episodes' => $episodes,
            'ep_sel' => $this->series_ep,
            'zone' => $this->series_zone,
            'single' => $single,
            'progress' => $progress,
            'menu' => $this->get_series_menu_data(),
        );
    }

    /**
     * @return array|null the open 'Version' menu as Vod_Series_Card_View draws it
     */
    protected function get_series_menu_data()
    {
        if (is_null($this->series_menu)) {
            return null;
        }

        $items = array();
        foreach ($this->series_menu['items'] as $item) {
            $items[] = array($item[1], $item[2], false);
        }

        return array('btn' => self::MENU_SELECT, 'items' => $items, 'sel' => $this->series_menu['sel'], 'top' => $this->series_menu['top']);
    }

    /**
     * @param array $info PluginMovie info
     * @return string the original title, empty if it is the same as the title
     */
    protected static function get_original_title($info)
    {
        $original = trim((string)safe_get_value($info, PluginMovie::name_original, ''));
        return $original === trim((string)safe_get_value($info, PluginMovie::name, '')) ? '' : $original;
    }
}
