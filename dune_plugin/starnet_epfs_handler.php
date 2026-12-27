<?php
/**
 * The MIT License (MIT)
 *
 * @Author: sharky72 (https://github.com/KocourKuba)
 * Original code from DUNE HD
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

////////////////////////////////////////////////////////////////////////////////

require_once "screens_tv/starnet_tv_rows_screen.php";

require_once 'lib/dune_stb_api.php';
require_once "lib/epfs/config.php";
require_once "lib/epfs/dummy_epfs_screen.php";

////////////////////////////////////////////////////////////////////////////////

class Starnet_Epfs_Handler
{
    const EPFS_PATH = '/flashdata/plugins_epfs/';

    // the shell takes the first file instead of the second one, it is shared with other plugins
    const SHELL_MENU_CONFIG = '/config/rows_menu_config.json';
    const FW_MENU_CONFIG = '/firmware/config/rows_menu_config.json';

    // the pane of the media library in the top menu and how often it is built again on the start of the shell
    const VOD_EPF_ID = 'vod_lib';
    const VOD_EPF_MAX_AGE = 86400;

    /**
     * @var string
     */
    public static $epf_id;

    /**
     * @var bool
     */
    public static $enabled;

    /**
     * @var string
     */
    protected static $dir_path;

    /**
     * @var string
     */
    protected static $no_internet_epfs;

    /**
     * @var Default_Dune_Plugin
     */
    protected static $plugin;

    /**
     * @var Starnet_Tv_Rows_Screen
     */
    protected static $tv_rows_screen;

    /**
     * @var Dummy_Epfs_Screen
     */
    protected static $dummy_epf_screen;

    /**
     * @var bool
     */
    protected static $no_internet_epfs_created = false;

    ////////////////////////////////////////////////////////////////////////////

    /**
     * @param Default_Dune_Plugin $plugin
     * @param object $plugin_cookies
     * @return void
     */
    public static function init(Default_Dune_Plugin $plugin, $plugin_cookies)
    {
        self::$plugin = $plugin;
        self::$enabled = get_cookie_bool_param($plugin_cookies, PARAM_COOKIE_ENABLE_NEWUI);
        self::$epf_id = $plugin->config->plugin_info['app_name'];
        self::$no_internet_epfs = self::$epf_id . '.no_internet';
        self::$dir_path = getenv('FS_PREFIX') . self::EPFS_PATH . self::$epf_id;

        // The rows screen is registered even with NewUI off: the shell keeps the TV pane it has loaded until
        // its own restart, a removed epfs file does not drop it (DUNE8K r25). Without the handler the popup menu
        // and the info of that pane get no answer.
        hd_debug_print("epf_id: '" . self::$epf_id . "'", true);
        self::create_screens($plugin);

        if (!self::$enabled) {
            // no pane after the next restart of the shell
            if (is_file(self::get_epfs_path(self::$epf_id)) || is_file(self::get_epfs_path(self::$no_internet_epfs))) {
                hd_debug_print("NewUI disabled, remove stale epf files");
                self::clear_epfs_file();
            }
        }
    }

    /**
     * Applies the NewUI setting (cookie) at once, without a restart of the shell: the epfs files are written
     * (or removed), then the shell reads the epfs files again. A pane already loaded by the shell stays
     * until its restart even when the file is removed, the registered rows screen keeps serving it.
     *
     * @param Default_Dune_Plugin $plugin
     * @param object $plugin_cookies
     * @param array|null $post_action
     * @return array|null
     */
    public static function apply_newui_setting(Default_Dune_Plugin $plugin, &$plugin_cookies, $post_action = null)
    {
        self::$enabled = get_cookie_bool_param($plugin_cookies, PARAM_COOKIE_ENABLE_NEWUI);
        hd_debug_print("NewUI " . (self::$enabled ? "enabled" : "disabled"));

        if (self::$enabled) {
            self::create_screens($plugin);
            self::$no_internet_epfs_created = false;
            self::update_all_epfs($plugin_cookies, true);
        } else {
            self::clear_epfs_file();
        }

        if (self::update_vod_topmenu($plugin_cookies)) {
            $post_action = Action_Factory::update_rows_menu($post_action);
        }

        return Action_Factory::reread_all_epfs(true, $post_action);
    }

    /**
     * @param Default_Dune_Plugin $plugin
     * @return void
     */
    protected static function create_screens(Default_Dune_Plugin $plugin)
    {
        if (empty(self::$tv_rows_screen)) {
            self::$tv_rows_screen = new Starnet_Tv_Rows_Screen($plugin);
            $plugin->create_screen(self::$tv_rows_screen);
        }

        if (empty(self::$dummy_epf_screen)) {
            self::$dummy_epf_screen = new Dummy_Epfs_Screen($plugin);
            $plugin->create_screen(self::$dummy_epf_screen);
        }
    }

    /**
     * @return void
     */
    public static function need_update_epf_mapping()
    {
        if (self::$enabled && !empty(self::$tv_rows_screen))
            self::$tv_rows_screen->need_update_epf_mapping_flag = true;
    }

    /**
     * @return void
     */
    public static function clear_epfs_file()
    {
        hd_debug_print(null, true);
        safe_unlink(self::get_epfs_path(self::$epf_id));
        safe_unlink(self::get_epfs_path(self::$no_internet_epfs));
    }

    /**
     * @param $plugin_cookies
     * @param array|null $media_urls
     * @param array|null $post_action
     * @return array
     */
    public static function epfs_invalidate_folders($plugin_cookies, $media_urls = null, $post_action = null)
    {
        self::update_all_epfs($plugin_cookies);

        if (self::$enabled) {
            $arr = array_merge(array(self::$epf_id), (is_array($media_urls) ? $media_urls : array()));
        } else {
            $arr = $media_urls;
        }

        return Action_Factory::invalidate_folders($arr, $post_action);
    }

    /**
     * @param bool $first_run
     * @param Object $plugin_cookies
     * @return array|null
     */
    public static function update_all_epfs(&$plugin_cookies, $first_run = false)
    {
        if (!self::$enabled)
            return null;

        if ($first_run)
            hd_debug_print("First run", true);

        self::ensure_no_internet_epfs_created($first_run, $plugin_cookies);

        $folder_view = self::$tv_rows_screen->get_folder_view_for_epf($plugin_cookies);

        if (!is_file(self::warmed_up_path())) {
            hd_debug_print("Cold run", true);
            file_put_contents(self::warmed_up_path(), '');
        }

        $path = self::get_epfs_path(self::$epf_id);
        if (!file_exists($path) || hash('md5', json_encode($folder_view)) !== hash_file('md5', $path)) {
            self::write_epf_view(self::$epf_id, $folder_view);
        }

        return Action_Factory::status(0);
    }

    /**
     * @param bool $first_run
     * @param Object $plugin_cookies
     * @return void
     */
    private static function ensure_no_internet_epfs_created($first_run, &$plugin_cookies)
    {
        if (!self::$enabled || self::$no_internet_epfs_created)
            return;

        if ($first_run || !is_file(self::get_epfs_path(self::$no_internet_epfs))) {
            self::write_epf_view(self::$no_internet_epfs, self::$dummy_epf_screen->get_folder_view_for_epf(true, $plugin_cookies));
        }

        self::$no_internet_epfs_created = true;
    }

    /**
     * @param string $epf_id
     * @return string
     */
    protected static function get_epfs_path($epf_id)
    {
        return self::$dir_path . "/$epf_id.json";
    }

    ////////////////////////////////////////////////////////////////////////////

    /**
     * @param string $epf_id
     * @param array|object $folder_view
     * @return void
     */
    protected static function write_epf_view($epf_id, $folder_view)
    {
        if ($folder_view) {
            $path = self::get_epfs_path($epf_id);
            hd_debug_print(null, true);
            hd_debug_print("write epf path: $path");
            $tmp_path = "$path.tmp";

            if (false === file_put_contents($tmp_path, json_encode($folder_view))) {
                hd_debug_print("Failed to write tmp file: $tmp_path");
            } else if (!rename($tmp_path, $path)) {
                hd_debug_print("Failed to rename $tmp_path to $path");
                safe_unlink($tmp_path);
            }
        }
    }

    ////////////////////////////////////////////////////////////////////////////
    // Media library in the top menu of the shell (r25+)

    /**
     * Adds the media library to the top menu, updates or removes it. The item exists only while this plugin is the
     * application of the TV section, the media library is shown in NewUI and the item is turned on in the settings.
     * The provider is asked only when the saved pane is missing or old, a provider that does not answer keeps it
     *
     * @param object $plugin_cookies
     * @return bool true - the top menu has changed, see Action_Factory::update_rows_menu()
     */
    public static function update_vod_topmenu(&$plugin_cookies)
    {
        if (!self::is_vod_topmenu_enabled()) {
            return self::remove_vod_topmenu();
        }

        $path = self::get_epfs_path(self::VOD_EPF_ID);
        if (!is_file($path) || abs(time() - filemtime($path)) > self::VOD_EPF_MAX_AGE) {
            if (!self::store_vod_epf($plugin_cookies) && !is_file($path)) {
                $screen = self::get_catalog_screen();
                self::write_epf_view(self::VOD_EPF_ID, $screen->get_empty_view_for_epf());
                // the next start of the shell tries again
                self::expire_vod_epf();
            }
        }

        $group = self::get_vod_topmenu_group();
        $items = array(array(
            'type' => 'plugin',
            'name' => self::$epf_id,
            'epf_id' => self::VOD_EPF_ID,
            'caption' => self::$plugin->config->plugin_info['app_caption'],
            'left' => 50,
        ));

        // the sub items first: the shell reads them when it finds the group
        $changed = self::write_file_if_changed(self::get_vod_topmenu_items_path(),
            json_format_readable(array('rows_menu_items' => $items)));

        return self::update_shell_topmenu(array(
            'type' => 'group',
            'name' => $group,
            // the translations of a plugin are in the dictionary of the shell as <plugin>_plugin_<key>
            'caption_t_key' => self::$epf_id . '_plugin_plugin_vod',
            'icon_url' => 'plugin_file://%' . self::$epf_id . '%/img/vod_logo.png',
            'left' => 50,
            // a strip of text items
            'sub_height' => 100,
            'sub_small_icon_height' => 0,
            'sub_caption_with_small_icon' => false,
            'sub_items_from_file' => true,
            // the shell requires the sub items of a group; they are used only when the file above is missing
            'sub_items' => $items,
        )) || $changed;
    }

    /**
     * Removes the media library from the top menu and its pane
     *
     * @return bool true - the top menu has changed
     */
    public static function remove_vod_topmenu()
    {
        // the group first: an item without its file would show the sub items of its own config line
        $removed = self::update_shell_topmenu(null);
        safe_unlink(self::get_vod_topmenu_items_path());
        safe_unlink(self::get_epfs_path(self::VOD_EPF_ID));
        return $removed;
    }

    /**
     * Another application may have been chosen for the TV section: the shell does not tell the previous one about it
     *
     * @return bool true - the top menu has changed
     */
    public static function remove_foreign_vod_topmenu()
    {
        return !self::is_vod_topmenu_enabled() && self::remove_vod_topmenu();
    }

    /**
     * Builds the catalog again and saves it as the pane of the top menu item, the shell has to read it then
     * (Action_Factory::reread_all_epfs())
     *
     * @param object $plugin_cookies
     * @return bool true - the pane is saved
     */
    public static function store_vod_epf(&$plugin_cookies)
    {
        $screen = self::is_vod_topmenu_enabled() ? self::get_catalog_screen() : null;
        $view = is_null($screen) ? null : $screen->get_folder_view_for_epf($plugin_cookies);
        if (is_null($view)) {
            hd_debug_print("the pane of the media library is not updated", true);
            return false;
        }

        self::write_epf_view(self::VOD_EPF_ID, $view);
        return true;
    }

    /**
     * The saved pane is built again by the next update of the epfs files: the plugin is updated, the account is changed
     *
     * @return void
     */
    public static function expire_vod_epf()
    {
        $path = self::get_epfs_path(self::VOD_EPF_ID);
        if (is_file($path)) {
            touch($path, 1);
        }
    }

    /**
     * The favorites or the history have changed. Their rows are asked again after an invalidation of the pane, a row that
     * has to appear or disappear needs a new pane
     *
     * @param object $plugin_cookies
     * @param array|null $post_action
     * @return array|null
     */
    public static function update_vod_epf_local_rows(&$plugin_cookies, $post_action)
    {
        $screen = self::get_catalog_screen();
        if (is_null($screen)) {
            return $post_action;
        }

        $screen->clear_local_rows();
        $path = self::get_epfs_path(self::VOD_EPF_ID);
        if (!self::is_vod_topmenu_enabled() || !is_file($path)) {
            return $post_action;
        }

        if ($screen->get_shown_local_groups() !== Starnet_Vod_Catalog_Screen::get_saved_local_groups(file_get_contents($path))
            && self::store_vod_epf($plugin_cookies)) {
            return Action_Factory::reread_all_epfs(true, $post_action);
        }

        return Action_Factory::invalidate_folders(array(self::VOD_EPF_ID), $post_action);
    }

    /**
     * @return bool
     */
    private static function is_vod_topmenu_enabled()
    {
        return !is_null(self::$plugin)
            && self::$plugin->is_vod_newui_supported()
            && self::$plugin->get_bool_setting(PARAM_VOD_TOPMENU, false)
            && self::is_tv_section_plugin();
    }

    /**
     * @return bool this plugin is the application of the TV section
     */
    public static function is_tv_section_plugin()
    {
        $mapping = (string)@file_get_contents(getenv('FS_PREFIX') . self::EPFS_PATH . 'epf_mapping.txt');
        return preg_match('/^shell_ext:tv\s*=\s*(\S+)/m', $mapping, $m) && $m[1] === self::$epf_id;
    }

    /**
     * @return Starnet_Vod_Catalog_Screen|null null - the provider has no media library
     */
    private static function get_catalog_screen()
    {
        $screen = User_Input_Handler_Registry::get_instance()->get_registered_handler(Starnet_Vod_Catalog_Screen::ID);
        return $screen instanceof Starnet_Vod_Catalog_Screen ? $screen : null;
    }

    /**
     * @return string
     */
    private static function get_vod_topmenu_group()
    {
        return self::$epf_id . '_vod';
    }

    /**
     * @return string
     */
    private static function get_vod_topmenu_items_path()
    {
        return getenv('FS_PREFIX') . self::EPFS_PATH . 'rows_menu_config_' . self::get_vod_topmenu_group() . '.json';
    }

    /**
     * Adds, replaces or removes the own group in the top menu file of the shell: it goes after the TV item, the other
     * items stay as they are. The file is only rewritten, never removed, other plugins keep their items there
     *
     * @param array|null $item the group, null to remove it
     * @return bool true - the file has been changed
     */
    private static function update_shell_topmenu($item)
    {
        $path = getenv('FS_PREFIX') . self::SHELL_MENU_CONFIG;
        $exists = is_file($path);
        if (!$exists && is_null($item)) {
            return false;
        }

        // decoded into objects: an empty object {} of an item of another plugin must not become []
        $config = json_decode((string)@file_get_contents($exists ? $path : getenv('FS_PREFIX') . self::FW_MENU_CONFIG));
        if (!is_object($config) || !isset($config->rows_menu_items) || !is_array($config->rows_menu_items)) {
            hd_debug_print("the top menu of the shell is not readable");
            return false;
        }

        $group = self::get_vod_topmenu_group();
        $items = array();
        $tv_pos = 0;
        foreach ($config->rows_menu_items as $menu_item) {
            if (isset($menu_item->type, $menu_item->name) && $menu_item->type === 'group' && $menu_item->name === $group) continue;

            $items[] = $menu_item;
            // the TV item of the shell, not an item of another plugin with the same epf_id
            if (isset($menu_item->name, $menu_item->epf_id) && $menu_item->name === 'shell_ext' && $menu_item->epf_id === 'tv') {
                $tv_pos = count($items);
            }
        }

        if (is_null($item)) {
            if (count($items) === count($config->rows_menu_items)) {
                return false;
            }
        } else {
            array_splice($items, $tv_pos, 0, array((object)$item));
        }

        $config->rows_menu_items = $items;
        return self::write_file_if_changed($path, json_format_readable($config));
    }

    /**
     * @param string $path
     * @param string $content
     * @return bool true - the file has been rewritten
     */
    private static function write_file_if_changed($path, $content)
    {
        if (is_file($path) && file_get_contents($path) === $content) {
            return false;
        }

        // the shell can read the file at any moment: rename replaces it at once
        $tmp_path = "$path.tmp";
        if (file_put_contents($tmp_path, $content) === false || !rename($tmp_path, $path)) {
            hd_debug_print("Failed to write: $path");
            safe_unlink($tmp_path);
            return false;
        }

        hd_debug_print("written: $path", true);
        return true;
    }

    public static function warmed_up_path()
    {
        return get_temp_path('epfs_warmed_up');
    }

    public static function async_worker_warmed_up_path()
    {
        return get_temp_path('async_worker_warmed_up');
    }

    public static function get_epfs_changed_path()
    {
        return get_temp_path('update_epfs_if_needed_flag');
    }

    ////////////////////////////////////////////////////////////////////////////

    protected static function get_ilang_path()
    {
        return self::$dir_path . '/ilang';
    }

    protected static function read_epfs_ts($id)
    {
        return is_file($path = self::get_epfs_ts_path($id)) ? file_get_contents($path) : '';
    }

    protected static function get_epfs_ts_path($id)
    {
        return self::$dir_path . "/{$id}_timestamp";
    }
}
