<?php
///////////////////////////////////////////////////////////////////////////

require_once 'tr.php';
require_once 'mediaurl.php';
require_once 'ordered_array.php';
require_once 'user_input_handler_registry.php';
require_once 'action_factory.php';
require_once 'control_factory.php';
require_once 'control_factory_ext.php';
require_once 'plugin_constants.php';
require_once 'plugin_macros.php';
require_once 'lib/cache_parameters.php';
require_once 'lib/epg/epg_manager_xmltv.php';
require_once 'lib/epg/epg_manager_json.php';
require_once 'lib/epg/ext_epg_program.php';
require_once 'lib/playback_points.php';

class Default_Dune_Plugin implements DunePlugin
{
    const SANDWICH_BASE = 'gui_skin://special_icons/sandwich_base.aai';
    const SANDWICH_MASK = 'cut_icon://{name=sandwich_mask}';
    const SANDWICH_COVER = 'cut_icon://{name=sandwich_cover}';
    const AUTHOR_LOGO = "IPTV Channel Editor by sharky72            ";

    const EPG_DIALOG_WIDTH = 1600;
    const EPG_PROGRESS_WIDTH = 750;

    /////////////////////////////////////////////////////////////////////////////
    // views variables
    const TV_SANDWICH_WIDTH = 245;
    const TV_SANDWICH_HEIGHT = 140;

    const TV_SANDWICH_WIDTH_SMALL = 160;
    const TV_SANDWICH_HEIGHT_SMALL = 160;

    const VOD_SANDWICH_WIDTH = 190;
    const VOD_SANDWICH_HEIGHT = 290;

    const VOD_CHANNEL_ICON_WIDTH = 190;
    const VOD_CHANNEL_ICON_HEIGHT = 290;

    const DEFAULT_MOV_ICON_PATH = 'plugin_file://img/mov_unset.png';
    const VOD_ICON_PATH = 'gui_skin://small_icons/movie.aai';
    const RESOURCE_URL = 'http://iptv.esalecrm.net/res';
    const HISTORY_FOLDER = 'history/';
    const PARSE_CONFIG = "%s_parse_config.json";

    // how many seconds of the stream are read to measure its bitrate
    const MEDIA_INFO_SAMPLE = 5;

    /**
     * @var array
     */
    protected $screens_views;

    /**
     * @var Starnet_Tv
     */
    public $tv;

    /**
     * @var Starnet_Vod
     */
    public $vod;

    /**
     * @var default_config
     */
    public $config;

    /**
     * @var array|Screen[]
     */
    private $screens;

    /**
     * @var M3uParser
     */
    protected $m3u_parser;

    /**
     * @var Epg_Manager_Xmltv|Epg_Manager_Json
     */
    protected $epg_manager;

    /**
     * @var array
     */
    protected $settings;

    /**
     * @var bool
     */
    protected $postpone_save = false;

    /**
     * @var bool
     */
    protected $is_durty = false;

    /**
     * @var array
     */
    protected $credentials;

    /**
     * @var Ordered_Array
     */
    protected $favorite_ids;

    /**
     * @var Ordered_Array
     */
    protected $favorite_channel_list_ids;

    /**
     * @var Playback_Points
     */
    protected $playback_points;

    /**
     * @var bool
     */
    protected $need_update_epfs = false;

    protected function __construct()
    {
        ini_set('memory_limit', '256M');

        $this->screens = array();
        $this->m3u_parser = new M3uParser();
    }

    /**
     * set base plugin info from dune_plugin.xml
     * @throws Exception
     */
    public function plugin_setup()
    {
        set_debug_log(true);
        $plugin_info = get_plugin_manifest_info();

        $plugin_config_class = $plugin_info['app_class_name'];

        if (!class_exists($plugin_config_class)) {
            hd_debug_print("Unknown plugin: $plugin_config_class");
            throw new Exception("Unknown plugin type: $plugin_config_class");
        }

        if (!is_subclass_of($plugin_config_class, 'dynamic_config')) {
            hd_debug_print("plugin: $plugin_config_class not a subclass of 'dynamic_config'");
            throw new Exception("Wrong subclass: $plugin_config_class");
        }

        hd_debug_print("Instantiate class: $plugin_config_class");
        $this->config = new $plugin_config_class;
        $this->config->plugin_info = $plugin_info;
        $this->config->set_plugin($this);
        $this->config->init_defaults();
        $this->config->load_config_parameters();
        $this->config->load_embedded_account();
        $this->config->init_custom_config();

        $this->init_plugin();

        print_sysinfo();

        hd_debug_print_separator();
        hd_print("Plugin ID:           " . $plugin_info['app_type_name']);
        hd_print("Plugin name:         " . $plugin_info['app_caption']);
        hd_print("Plugin version:      " . $plugin_info['app_version']);
        hd_print("Plugin date:         " . $plugin_info['app_release_date']);
        hd_print("Account type:        " . $this->config->get_feature(Plugin_Constants::ACCESS_TYPE));
        hd_print("VOD page:            " . ($this->config->get_feature(Plugin_Constants::VOD_ENGINE) !== "None" ? "yes" : "no"));
        hd_print("LocalTime            " . format_datetime('Y-m-d H:i', time()));
        hd_print("TimeZone             " . getTimeZone());
        hd_print("Daylight             " . (date('I') ? 'yes' : 'no'));
        hd_print("Icon                 " . $plugin_info['app_logo']);
        hd_print("Background           " . $plugin_info['app_background']);
        hd_print("Ext EPG support:     " . var_export(is_ext_epg_supported(), true));
        hd_print("Max ch. list version " . $plugin_info['app_ch_list_version']);

        if (!empty($plugin_info['app_update_path'])) {
            hd_print("Web update url       " . $plugin_info['app_update_path']);
        }

        if (!empty($plugin_info['app_channels_url_path'])) {
            hd_print("Channels path        " . $plugin_info['app_channels_url_path']);
        }

        if (!empty($this->config->plugin_info['app_direct_links'])) {
            foreach ($this->config->plugin_info['app_direct_links'] as $item) {
                hd_print("Channels direct link " . $item);
            }
        }
        hd_debug_print_separator();
    }

    public function create_setup_header(&$defs)
    {
        Control_Factory::add_vgap($defs, -10);
        Control_Factory::add_label($defs, self::AUTHOR_LOGO,
            " v.{$this->config->plugin_info['app_version']} [{$this->config->plugin_info['app_release_date']}]",
            20);
    }

    public function get_background_image()
    {
        return $this->config->plugin_info['app_background'];
    }

    ///////////////////////////////////////////////////////////////////////

    public function init_plugin()
    {
        hd_debug_print_separator();
        // small hack to show parameters in log
        set_debug_log(true);
        $this->load_settings(true);
        $this->update_log_level();

        $this->playback_points = new Playback_Points($this);
        $this->favorite_channel_list_ids = new Ordered_Array();

        $this->init_epg_manager();
        $this->create_screen_views();
        clean_webp_cache();

        hd_debug_print("Init plugin done!");
        hd_debug_print_separator();
    }

    /**
     * @return M3uParser
     */
    public function get_m3u_parser()
    {
        return $this->m3u_parser;
    }

    /**
     * @return Epg_Manager_Xmltv|Epg_Manager_Json
     */
    public function get_epg_manager()
    {
        return $this->epg_manager;
    }

    /**
     * @return Playback_Points
     */
    public function &get_playback_points()
    {
        return $this->playback_points;
    }

    /**
     * @param $object
     * @return void
     */
    public function create_screen($object)
    {
        if (!is_null($object) && method_exists($object, 'get_id')) {
            $this->add_screen($object);
            User_Input_Handler_Registry::get_instance()->register_handler($object);
        } else {
            hd_debug_print(get_class($object) . ": Screen class is illegal. get_id method not defined!");
        }
    }

    public function is_json_capable()
    {
        $epg_url1 = $this->config->get_epg_parameter(Plugin_Constants::EPG_FIRST, Epg_Manager_Json::EPG_URL);
        $epg_url2 = $this->config->get_epg_parameter(Plugin_Constants::EPG_SECOND, Epg_Manager_Json::EPG_URL);
        return !empty($epg_url1) || !empty($epg_url2);
    }

    public function is_ext_epg_enabled()
    {
        return $this->get_bool_setting(PARAM_SHOW_EXT_EPG) && is_ext_epg_supported();
    }

    public function init_epg_manager()
    {
        $this->epg_manager = null;
        $engine = $this->get_setting(PARAM_EPG_CACHE_ENGINE, ENGINE_JSON);
        hd_debug_print("Selected Epg_Manager: $engine");
        if ($engine === ENGINE_JSON) {
            if ($this->is_json_capable()) {
                hd_debug_print("Using 'Epg_Manager_Json' cache engine");
                $this->epg_manager = new Epg_Manager_Json($this);
            } else {
                $this->set_setting(PARAM_EPG_CACHE_ENGINE, ENGINE_XMLTV);
            }
        }

        if (is_null($this->epg_manager)) {
            hd_debug_print("Using 'Epg_Manager_Xmltv' cache engine");
            $this->epg_manager = new Epg_Manager_Xmltv($this);
        }

        $this->epg_manager->init_indexer($this->get_cache_dir());
        $this->epg_manager->get_indexer()->clear_stalled_locks();
    }

    /**
     * @return string
     */
    public function get_cache_dir()
    {
        $cache_dir = get_slash_trailed_path(smb_tree::get_folder_info($this->get_setting(PARAM_CACHE_PATH)));
        if (!is_null($cache_dir) && rtrim($cache_dir, DIRECTORY_SEPARATOR) === get_data_path(EPG_CACHE_SUBDIR)) {
            $this->remove_setting(PARAM_CACHE_PATH);
            $cache_dir = null;
        }

        if (is_null($cache_dir)) {
            $cache_dir = get_slash_trailed_path(get_data_path(EPG_CACHE_SUBDIR));
        }

        return $cache_dir;
    }

    /**
     * get all xmltv source
     *
     * @return Hashed_Array<string, Cache_Parameters> const
     */
    public function get_all_xmltv_sources()
    {
        hd_debug_print(null, true);

        /** @var Hashed_Array<string, float> $cache_params */
        $cache_params = $this->get_setting(PARAM_EPG_CACHE_PARAMETERS, new Hashed_Array());

        /** @var Hashed_Array $sources */
        $xmltv_sources = new Hashed_Array();
        $ext_sources = $this->config->get_feature(Plugin_Constants::EPG_CUSTOM_SOURCE);
        if (!empty($ext_sources)) {
            hd_debug_print("ext xmltv sources: " . json_encode($ext_sources), true);
            foreach ($ext_sources as $key => $source) {
                $cached_type = new Cache_Parameters();
                $cached_type->url = $source['name'];
                $hash = Hashed_Array::hash($source['name']);
                $cached_type->ttl = $cache_params->has($hash) ? $cache_params->get($hash) : -1;
                $xmltv_sources->set($hash, $cached_type);
                hd_debug_print("$key => {$source['name']}", true);
            }
        }

        return $xmltv_sources;
    }

    ///////////////////////////////////////////////////////////////////////
    //
    // Screen support.
    //
    ///////////////////////////////////////////////////////////////////////

    /**
     * @param Screen $scr
     */
    protected function add_screen(Screen $scr)
    {
        if (isset($this->screens[$scr->get_id()])) {
            hd_debug_print("Error: screen (id: " . $scr->get_id() . ") already registered.");
        } else {
            $this->screens[$scr->get_id()] = $scr;
        }
    }

    ///////////////////////////////////////////////////////////////////////

    /**
     * @param string $screen_id
     * @return Screen
     * @throws Exception
     */
    protected function get_screen_by_id($screen_id)
    {
        if (isset($this->screens[$screen_id])) {
            // hd_debug_print("'$screen_id'");
            return $this->screens[$screen_id];
        }

        hd_debug_print("Error: no screen with id '$screen_id' found.");
        print_backtrace();
        throw new Exception('Screen not found');
    }

    ///////////////////////////////////////////////////////////////////////////

    /**
     * The media library can be shown in NewUI (r25+): the item of the top menu, the search called by other plugins
     *
     * @return bool
     */
    public function is_vod_newui_supported()
    {
        return is_r25_or_higher() && Starnet_Epfs_Handler::$enabled && $this->config->is_vod_enabled();
    }

    /**
     * @param MediaURL $media_url
     * @return Screen
     * @throws Exception
     */
    protected function get_screen_by_url(MediaURL $media_url)
    {
        $screen_id = isset($media_url->screen_id) ? $media_url->screen_id : $media_url->get_raw_string();

        if ($screen_id === Starnet_Epfs_Handler::VOD_EPF_ID) {
            // the pane of the top menu item
            $screen_id = Starnet_Vod_Catalog_Screen::ID;
        } else if (Starnet_Vod::is_newui_url($media_url)) {
            // opened from that pane or by the search of other plugins, the classic interface opens the classic screens
            if ($screen_id === Starnet_Vod_List_Screen::ID) {
                $screen_id = Starnet_Vod_Rows_Screen::ID;
            } else if ($screen_id === Starnet_Vod_Movie_Screen::ID) {
                $screen_id = Starnet_Vod_Movie_Card_Screen::ID;
            }
        }

        return $this->get_screen_by_id($screen_id);
    }

    ///////////////////////////////////////////////////////////////////////////
    //
    // Folder support.
    //
    ///////////////////////////////////////////////////////////////////////

    /**
     * @param string $media_url
     * @param $plugin_cookies
     * @return array|null
     * @throws Exception
     */
    public function get_folder_view($media_url, &$plugin_cookies)
    {
        //hd_debug_print("MediaUrl: $media_url");
        $decoded_media_url = MediaURL::decode($media_url);

        return $this->get_screen_by_url($decoded_media_url)->get_folder_view($decoded_media_url, $plugin_cookies);
    }

    /**
     * Called by the firmware instead of get_folder_view() when it has a selection state of the folder to restore
     * (a rows or gcomps folder is reloaded)
     *
     * @param string $media_url
     * @param string $sel_state
     * @param $plugin_cookies
     * @return array|null
     * @throws Exception
     */
    public function get_folder_view_v2($media_url, $sel_state, &$plugin_cookies)
    {
        $decoded_media_url = MediaURL::decode($media_url);
        $screen = $this->get_screen_by_url($decoded_media_url);

        return method_exists($screen, 'get_folder_view_v2')
            ? $screen->get_folder_view_v2($decoded_media_url, $sel_state, $plugin_cookies)
            : $screen->get_folder_view($decoded_media_url, $plugin_cookies);
    }

    /**
     * r25+: rows of a rows folder that were given as loading placeholders
     *
     * @param string $media_url
     * @param array $row_ids
     * @return array
     * @throws Exception
     */
    public function get_folder_rows($media_url, $row_ids)
    {
        $decoded_media_url = MediaURL::decode($media_url);
        $screen = $this->get_screen_by_url($decoded_media_url);
        if (method_exists($screen, 'get_folder_rows')) {
            return $screen->get_folder_rows($decoded_media_url, $row_ids);
        }

        // every asked id needs a row, otherwise the shell asks again endlessly
        $rows = array();
        foreach ($row_ids as $id) {
            $rows[] = Rows_Factory::empty_reply_row((string)$id);
        }
        return array(PluginFolderRows::rows => $rows);
    }

    ///////////////////////////////////////////////////////////////////////////

    /**
     * @param string $media_url
     * @param $plugin_cookies
     * @return array|null
     * @throws Exception
     */
    public function get_next_folder_view($media_url, &$plugin_cookies)
    {
        $decoded_media_url = MediaURL::decode($media_url);

        return $this->get_screen_by_url($decoded_media_url)->get_next_folder_view($decoded_media_url, $plugin_cookies);
    }

    ///////////////////////////////////////////////////////////////////////////

    /**
     * @param string $media_url
     * @param int $from_ndx
     * @param $plugin_cookies
     * @return array
     * @throws Exception
     */
    public function get_regular_folder_items($media_url, $from_ndx, &$plugin_cookies)
    {
        $decoded_media_url = MediaURL::decode($media_url);

        return $this->get_screen_by_url($decoded_media_url)->get_folder_range($decoded_media_url, $from_ndx, $plugin_cookies);
    }

    ///////////////////////////////////////////////////////////////////////
    //
    // IPTV channels support (TV support).
    //
    ///////////////////////////////////////////////////////////////////////

    /**
     * @param string $media_url
     * @param $plugin_cookies
     * @return array
     */
    public function get_tv_info($media_url, &$plugin_cookies)
    {
        if (is_null($this->tv)) {
            hd_debug_print("TV is not supported");
            print_backtrace();
            return array();
        }

        $decoded_media_url = MediaURL::decode($media_url);

        return $this->tv->get_tv_info($decoded_media_url);
    }

    ///////////////////////////////////////////////////////////////////////

    /**
     * @param string $media_url
     * @param $plugin_cookies
     * @return string
     */
    public function get_tv_stream_url($media_url, &$plugin_cookies)
    {
        if (is_null($this->tv)) {
            hd_debug_print("TV is not supported");
            print_backtrace();
            return '';
        }

        return $media_url;
    }

    ///////////////////////////////////////////////////////////////////////

    /**
     * @param string $channel_id
     * @param int $archive_tm_sec
     * @param string $protect_code
     * @param $plugin_cookies
     * @return string
     */
    public function get_tv_playback_url($channel_id, $archive_tm_sec, $protect_code, &$plugin_cookies)
    {
        if (is_null($this->tv)) {
            hd_debug_print("TV is not supported");
            print_backtrace();
            return '';
        }

        return $this->tv->get_tv_playback_url($channel_id, $archive_tm_sec, $protect_code);
    }

    ///////////////////////////////////////////////////////////////////////

    /**
     * @param string $channel_id
     * @param integer $day_start_tm_sec
     * @param $plugin_cookies
     * @return array
     */
    public function get_day_epg($channel_id, $day_start_tm_sec, &$plugin_cookies)
    {
        hd_debug_print(null, true);

        $day_epg = array();
        try {
            if (is_null($this->tv)) {
                hd_debug_print("TV is not supported");
                print_backtrace();
                throw new Exception('TV is not supported');
            }

            // get channel by hash
            $channel = $this->tv->get_channel($channel_id);
            if ($channel === null) {
                throw new Exception("Undefined channel!");
            }

            // correct day start to local timezone
            $day_start_tm_sec -= get_local_time_zone_offset();

            // get personal time shift for channel
            $time_shift = 3600 * ($channel->get_timeshift_hours() + $this->get_setting(PARAM_EPG_SHIFT, 0)) + $channel->get_timeshift_mins() * 60;
            hd_debug_print("EPG time shift $time_shift", true);
            $day_start_tm_sec += $time_shift;

            $show_ext_epg = $this->is_ext_epg_enabled();

            if (LogSeverity::$is_debug) {
                hd_debug_print("day_start timestamp: $day_start_tm_sec (" . format_datetime("Y-m-d H:i", $day_start_tm_sec) . ")");
            }

            $update_ext_epg = function ($param, $value) use (&$params) {
                if (!empty($value[$param])) {
                    $params[$param] = $value[$param];
                }
            };

            foreach ($this->epg_manager->get_day_epg_items($channel, $day_start_tm_sec) as $start => $value) {
                $tm_start = (int)$start + $time_shift;
                $tm_end = (int)$value[PluginTvEpgProgram::end_tm_sec] + $time_shift;
                $day_epg[] = array(
                    PluginTvEpgProgram::start_tm_sec => $tm_start,
                    PluginTvEpgProgram::end_tm_sec => $tm_end,
                    PluginTvEpgProgram::name => $value[PluginTvEpgProgram::name],
                    PluginTvEpgProgram::description => $value[PluginTvEpgProgram::description],
                );

                if (LogSeverity::$is_debug) {
                    $str = format_datetime('m-d H:i', $tm_start)
                        . " ($tm_start) - " . format_datetime('m-d H:i', $tm_end)
                        . " ($tm_end) {$value[PluginTvEpgProgram::name]}";
                    hd_debug_print($str, true);
                }

                if (!$show_ext_epg || in_array($channel_id, $this->epg_manager->get_delayed_epg())) continue;

                $params = array();
                $params[PluginTvExtEpgProgram::title] = $value[PluginTvEpgProgram::name];
                $params[PluginTvExtEpgProgram::desc] = $value[PluginTvEpgProgram::description];

                if (empty($value[PluginTvEpgProgram::icon_url])) {
                    $params[PluginTvExtEpgProgram::main_icon] = $channel->get_icon_url();
                } else {
                    $params[PluginTvExtEpgProgram::main_icon] = $value[PluginTvEpgProgram::icon_url];
                }

                $update_ext_epg(PluginTvExtEpgProgram::sub_title, $value);
                $update_ext_epg(PluginTvExtEpgProgram::main_category, $value);
                $update_ext_epg(PluginTvExtEpgProgram::icons, $value);
                $update_ext_epg(PluginTvExtEpgProgram::year, $value);
                $update_ext_epg(PluginTvExtEpgProgram::country, $value);
                $update_ext_epg(PluginTvExtEpgProgram::director, $value);
                $update_ext_epg(PluginTvExtEpgProgram::producer, $value);
                $update_ext_epg(PluginTvExtEpgProgram::composer, $value);
                $update_ext_epg(PluginTvExtEpgProgram::editor, $value);
                $update_ext_epg(PluginTvExtEpgProgram::writer, $value);
                $update_ext_epg(PluginTvExtEpgProgram::actor, $value);
                $update_ext_epg(PluginTvExtEpgProgram::presenter, $value);
                $update_ext_epg(PluginTvExtEpgProgram::imdb_rating, $value);
                $update_ext_epg(PluginTvExtEpgProgram::kp_rating, $value);
                $update_ext_epg(PluginTvExtEpgProgram::km_rating, $value);

                $ext_epg[$start] = $params;
            }

            $apk_subst = getenv('FS_PREFIX');
            $app_name = $this->config->plugin_info['app_type_name'];
            $dir = "$apk_subst/tmp/ext_epg";
            if (!empty($ext_epg) && create_path($dir)) {
                $filename = sprintf("%s-%s-%s.json", $app_name, Hashed_Array::hash($channel_id), strftime('%Y-%m-%d', $day_start_tm_sec));
                hd_debug_print("save ext_epg to: $filename");
                if (file_put_contents(get_temp_path($filename), json_format_unescaped($ext_epg))) {
                    rename(get_temp_path($filename), "$dir/$filename");
                }
            }
        } catch (Exception $ex) {
            print_backtrace_exception($ex);
        }

        return $day_epg;
    }

    public function get_program_info($channel_id, $program_ts)
    {
        $program_ts = ($program_ts > 0 ? $program_ts : time());
        hd_debug_print("for $channel_id at time $program_ts " . format_datetime("Y-m-d H:i", $program_ts));
        $day_start = date("Y-m-d", $program_ts);
        $day_ts = strtotime($day_start) + get_local_time_zone_offset();
        $day_epg = $this->get_day_epg($channel_id, $day_ts, $plugin_cookies);
        foreach ($day_epg as $item) {
            if ($program_ts >= $item[PluginTvEpgProgram::start_tm_sec] && $program_ts < $item[PluginTvEpgProgram::end_tm_sec]) {
                return $item;
            }
        }

        hd_debug_print("No entries found for time $program_ts");
        return null;
    }

    ///////////////////////////////////////////////////////////////////////

    /**
     * @override DunePlugin
     * @param string $op_type
     * @param string $channel_id
     * @param $plugin_cookies
     * @return array
     */
    public function change_tv_favorites($op_type, $channel_id, &$plugin_cookies = null)
    {
        hd_debug_print(null, true);

        if (is_null($this->tv)) {
            hd_debug_print("TV is not supported");
            print_backtrace();
            return array();
        }

        $favorites = &$this->get_favorites();
        switch ($op_type) {

            case PLUGIN_FAVORITES_OP_ADD:
                if ($favorites->add_item($channel_id)) {
                    hd_debug_print("Add channel $channel_id to favorites", true);
                }
                break;

            case PLUGIN_FAVORITES_OP_REMOVE:
                if ($favorites->remove_item($channel_id)) {
                    hd_debug_print("Remove channel $channel_id from favorites", true);
                }
                break;

            case PLUGIN_FAVORITES_OP_MOVE_UP:
                $favorites->arrange_item($channel_id, Ordered_Array::UP);
                hd_debug_print("Move channel $channel_id up", true);
                break;

            case PLUGIN_FAVORITES_OP_MOVE_DOWN:
                $favorites->arrange_item($channel_id, Ordered_Array::DOWN);
                hd_debug_print("Move channel $channel_id down", true);
                break;

            case ACTION_ITEMS_CLEAR:
                hd_debug_print("Clear favorites", true);
                $favorites->clear();
                break;
        }

        $this->save_favorites();
        $this->set_need_update_epfs();
        return Starnet_Epfs_Handler::epfs_invalidate_folders($plugin_cookies, array(
                Starnet_Tv_Favorites_Screen::get_media_url_string(FAVORITES_GROUP_ID),
                Starnet_Tv_Channel_List_Screen::get_media_url_string(ALL_CHANNEL_GROUP_ID))
        );
    }

    /**
     * Move favorite one visible position up or down. Favorites of channels that are not in the
     * loaded channels list are skipped, so the item always moves one slot on the screen.
     * Falls back to the regular move when the visible positions are unknown.
     * @param string $channel_id
     * @param int $direction Ordered_Array::UP or Ordered_Array::DOWN
     * @param $plugin_cookies
     * @return array|null null when the favorite is already at the edge of the visible list
     */
    public function move_tv_favorite_visible($channel_id, $direction, &$plugin_cookies)
    {
        if (is_null($this->tv) || is_null($this->tv->get_channels())) {
            $op_type = ($direction === Ordered_Array::UP) ? PLUGIN_FAVORITES_OP_MOVE_UP : PLUGIN_FAVORITES_OP_MOVE_DOWN;
            return $this->change_tv_favorites($op_type, $channel_id, $plugin_cookies);
        }

        $favorites = &$this->get_favorites();
        $pos = $favorites->get_item_pos($channel_id);
        if ($pos === false) {
            return null;
        }

        $order = $favorites->get_order();
        $count = count($order);
        $target = null;
        for ($i = $pos + $direction; $i >= 0 && $i < $count; $i += $direction) {
            if ($this->tv->is_channel_visible($order[$i])) {
                $target = $i;
                break;
            }
        }

        if (is_null($target)) {
            hd_debug_print("Favorite $channel_id is already at the edge of the visible list");
            return null;
        }

        $selected_item = $favorites->get_selected_item();
        $favorites->set_item_by_idx($pos, $order[$target]);
        $favorites->set_item_by_idx($target, $channel_id);
        $favorites->update_saved_pos($selected_item);

        $this->save_favorites();
        $this->set_need_update_epfs();
        return Starnet_Epfs_Handler::epfs_invalidate_folders($plugin_cookies, array(
            Starnet_Tv_Favorites_Screen::get_media_url_string(FAVORITES_GROUP_ID),
            Starnet_Tv_Channel_List_Screen::get_media_url_string(ALL_CHANNEL_GROUP_ID)
        ));
    }

    /**
     * Number of favorites that are really displayed, i.e. present in the loaded channels list.
     * @return int
     */
    public function get_visible_favorites_count()
    {
        if (is_null($this->tv)) {
            return 0;
        }

        $count = 0;
        foreach ($this->get_favorites()->get_order() as $channel_id) {
            if ($this->tv->is_channel_visible($channel_id)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param $user_input
     * @param $plugin_cookies
     * @return array|null
     */
    public function handle_user_input(&$user_input, &$plugin_cookies)
    {
        hd_debug_print(null, true);

        $result = User_Input_Handler_Registry::get_instance()->handle_user_input($user_input, $plugin_cookies);

        if (!is_null($this->vod) && $this->vod->local_changed) {
            // on any screen: the media library in the top menu shows the favorites and the history too
            $this->vod->local_changed = false;
            $result = Starnet_Epfs_Handler::update_vod_epf_local_rows($plugin_cookies, $result);
        }

        return $result;
    }

    /**
     * @param bool $is_durty
     * @return void
     */
    public function set_need_update_epfs($is_durty = true)
    {
        $this->need_update_epfs = $is_durty;
    }

    /**
     * @param $plugin_cookies
     * @param array|null $media_urls
     * @param array|null $post_action
     * @param bool $all_except
     * @return array
     */
    public function invalidate_epfs_folders($plugin_cookies, $media_urls = null, $post_action = null, $all_except = false)
    {
        hd_debug_print(null, true);

        if ($this->need_update_epfs) {
            $this->need_update_epfs = false;
            Starnet_Epfs_Handler::update_all_epfs($plugin_cookies);
        }
        return Action_Factory::invalidate_folders($media_urls, $post_action, $all_except);
    }

    /**
     * @param $plugin_cookies
     * @param array|null $action
     * @param array|null $media_urls
     * @param array|null $post_action
     * @return array
     */
    public function update_invalidate_epfs_folders($plugin_cookies, $action, $media_urls = null, $post_action = null)
    {
        hd_debug_print(null, true);

        if ($this->need_update_epfs) {
            $this->need_update_epfs = false;
            Starnet_Epfs_Handler::update_all_epfs($plugin_cookies);
        }

        return Action_Factory::update_invalidate_folders(
            Action_Factory::update_invalidate_folders($action, Starnet_Tv_Rows_Screen::ID),
            $media_urls,
            $post_action
        );
    }
    ///////////////////////////////////////////////////////////////////////
    //
    // VOD support.
    //
    ///////////////////////////////////////////////////////////////////////

    /**
     * @param string $media_url
     * @param $plugin_cookies
     * @return array|null
     */
    public function get_vod_info($media_url, &$plugin_cookies)
    {
        if (is_null($this->vod)) {
            hd_debug_print("VOD is not supported");
            print_backtrace();
            return array();
        }

        return $this->vod->get_vod_info(MediaURL::decode($media_url));
    }

    ///////////////////////////////////////////////////////////////////////

    /**
     * @param string $media_url
     * @param $plugin_cookies
     * @return string
     */
    public function get_vod_stream_url($media_url, &$plugin_cookies)
    {
        if (is_null($this->vod)) {
            hd_print("VOD is not supported");
            return '';
        }

        return $this->config->GetVodStreamUrl($media_url);
    }

    ///////////////////////////////////////////////////////////////////////
    // Setting storage methods

    /**
     * load plugin setting
     *
     * @param bool $force
     * @return void
     */
    public function load_settings($force = false)
    {
        if ($force) {
            $this->settings = null;
        }

        if (is_null($this->settings)) {
            hd_debug_print("Load: common.settings", true);
            $this->settings = HD::get_data_items("common.settings", true, false);
            if (LogSeverity::$is_debug) {
                foreach ($this->settings as $key => $param) hd_debug_print("$key => $param");
            }
            $this->upgrade_timeouts();
        }
    }

    /**
     * Settings of the versions with one download timeout for all: it becomes the XMLTV timeout too.
     * 30 sec was the default connect timeout and was saved with the other settings even if user did not choose it
     *
     * @return void
     */
    private function upgrade_timeouts()
    {
        if (isset($this->settings[PARAM_CURL_XMLTV_TIMEOUT])) {
            return;
        }

        $this->settings[PARAM_CURL_XMLTV_TIMEOUT] = isset($this->settings[PARAM_CURL_DOWNLOAD_TIMEOUT])
            ? $this->settings[PARAM_CURL_DOWNLOAD_TIMEOUT] : DEF_CURL_XMLTV_TIMEOUT;

        if (isset($this->settings[PARAM_CURL_CONNECT_TIMEOUT]) && (int)$this->settings[PARAM_CURL_CONNECT_TIMEOUT] === 30) {
            $this->settings[PARAM_CURL_CONNECT_TIMEOUT] = DEF_CURL_CONNECT_TIMEOUT;
        }
    }

    /**
     * save plugin parameters
     *
     * @return void
     */
    public function save_settings()
    {
        hd_debug_print(null, true);

        if (is_null($this->settings)) {
            hd_debug_print("parameters is not set!", true);
        } else if (!$this->postpone_save) {
            $this->is_durty = false;
            hd_debug_print("Save: common.settings", true);
            foreach ($this->settings as $key => $param) hd_debug_print("$key => $param", true);
            HD::put_data_items("common.settings", $this->settings, false);
        }
    }

    /**
     * Get plugin parameters
     * Parameters does not depend on playlists and used globally
     *
     * @param string $type
     * @param mixed|null $default
     * @return mixed
     */
    public function get_setting($type, $default = null)
    {
        $this->load_settings();

        if (!isset($this->settings[$type])) {
            if ($default === null) {
                return null;
            }
            $this->settings[$type] = $default;
        }

        return $this->settings[$type];
    }

    /**
     * set plugin parameters
     *
     * @param string $type
     * @param mixed $val
     */
    public function set_setting($type, $val)
    {
        hd_debug_print(null, true);
        $this->settings[$type] = $val;
        $this->is_durty = true;
        $this->save_settings();
    }

    /**
     * Get plugin boolean parameters
     *
     * @param string $type
     * @param bool $default
     * @return bool
     */
    public function get_bool_setting($type, $default = true)
    {
        $val = $this->get_setting($type, SwitchOnOff::to_def($default));
        return SwitchOnOff::to_bool($val);
    }

    /**
     * Set plugin boolean parameters
     *
     * @param string $type
     * @param bool $val
     */
    public function set_bool_setting($type, $val)
    {
        $this->set_setting($type, SwitchOnOff::to_def($val));
    }

    /**
     * Remove setting
     * @param string $type
     */
    public function remove_setting($type)
    {
        unset($this->settings[$type]);
        $this->save_settings();
    }

    /**
     * @param string $param
     * @param bool $default
     * @return bool
     */
    public function toggle_setting($param, $default = true)
    {
        $new_val = !$this->get_bool_setting($param, $default);
        $this->set_bool_setting($param, $new_val);
        return $new_val;
    }

    /**
     * Get plugin setting
     * Parameters does not depend on playlists and used globally
     *
     * @param string $type
     * @return mixed
     */
    public function get_credentials($type)
    {
        if (is_null($this->credentials)) {
            hd_debug_print("Load: credentials", true);
            $this->credentials = HD::get_data_items("credentials.settings");
        }

        return isset($this->credentials[$type]) ? $this->credentials[$type] : '';
    }

    /**
     * set plugin parameters
     *
     * @param string $type
     * @param string $val
     */
    public function set_credentials($type, $val)
    {
        // the other saved credentials are kept
        $this->get_credentials($type);
        $this->credentials[$type] = $val;
        hd_debug_print("Save: credentials.settings", true);
        HD::put_data_items("credentials.settings", $this->credentials);
    }

    /**
     * Account access data exist and are not empty (or the account is embedded)
     *
     * @return bool
     */
    public function is_account_set()
    {
        if ($this->config->get_embedded_account() !== null) {
            return true;
        }

        switch ($this->config->get_feature(Plugin_Constants::ACCESS_TYPE)) {
            case Plugin_Constants::ACCOUNT_OTT_KEY:
                $ott_key = $this->get_credentials(Ext_Params::M_OTT_KEY);
                return !empty($ott_key);

            case Plugin_Constants::ACCOUNT_LOGIN:
                $login = $this->get_credentials(Ext_Params::M_LOGIN);
                $password = $this->get_credentials(Ext_Params::M_PASSWORD);
                return !empty($login) && !empty($password);

            case Plugin_Constants::ACCOUNT_PIN:
                $password = $this->get_credentials(Ext_Params::M_PASSWORD);
                return !empty($password);

            default:
                // no access data needed
                return true;
        }
    }

    /**
     * @param $plugin_cookies
     * @return void
     */
    public function upgrade_old_settings(&$plugin_cookies)
    {
        hd_debug_print("upgrade old settings");
        $creds = array(
            'subdomain' => Ext_Params::M_SUBDOMAIN,
            'ott_key' => Ext_Params::M_OTT_KEY,
            'mediateka'=> Ext_Params::M_VPORTAL,
            'login' => Ext_Params::M_LOGIN,
            'password' => Ext_Params::M_PASSWORD,
            );

        foreach ($creds as $key => $value) {
            if (isset($plugin_cookies->{$key})) {
                $this->set_credentials($value, $plugin_cookies->{$key});
                unset($plugin_cookies->{$key});
            }
        }

        $params = array(
            PARAM_HISTORY_PATH => PARAM_HISTORY_PATH,
            PARAM_USE_UPDATER_PROXY => PARAM_USE_UPDATER_PROXY,
            PARAM_STREAM_FORMAT => PARAM_STREAM_FORMAT,
            PARAM_CACHE_PATH => PARAM_CACHE_PATH,
            PARAM_EPG_CACHE_TTL => PARAM_EPG_CACHE_TTL,
            PARAM_EPG_SHIFT => PARAM_EPG_SHIFT,
            PARAM_CHANNELS_SOURCE => PARAM_CHANNELS_SOURCE,
            PARAM_SHOW_ALL => PARAM_SHOW_ALL,
            PARAM_SHOW_FAVORITES => PARAM_SHOW_FAVORITES,
            PARAM_SHOW_HISTORY => PARAM_SHOW_HISTORY,
            PARAM_VOD_LAST => PARAM_VOD_LAST,
            PARAM_PLAYLIST_IDX => PARAM_PLAYLIST_IDX,
            PARAM_CHANNELS_LIST_PATH => PARAM_CHANNELS_LIST_PATH,
            PARAM_VOD_DEFAULT_QUALITY => PARAM_VOD_DEFAULT_QUALITY,
            'channels_list' => PARAM_CHANNELS_LIST_NAME,
            'buf_time' => PARAM_BUFFERING_TIME,
            'delay_time' => PARAM_ARCHIVE_DELAY_TIME,
            'channels_url' => PARAM_CHANNELS_URL,
            'channels_direct_url' => PARAM_CHANNELS_DIRECT_URL,
            'pass_sex' => PARAM_ADULT_PASSWORD,
            'server_id' => Ext_Params::M_SERVER_ID,
            'quality_id'=> Ext_Params::M_QUALITY_ID,
            'device_id' => Ext_Params::M_DEVICE_ID,
            'profile_id' => Ext_Params::M_PROFILE_ID,
        );

        foreach ($params as $key => $value) {
            if (isset($plugin_cookies->{$key})) {
                hd_debug_print("$key to $value");
                $this->set_setting($value, $plugin_cookies->{$key});
                unset($plugin_cookies->{$key});
            }
        }

        $channel_list = $this->get_setting(PARAM_CHANNELS_LIST_NAME);
        $channel_list = empty($channel_list) ? 'default' : $channel_list;
        $favorites = 'favorite_channels_' . hash('crc32', $channel_list);
        if (isset($plugin_cookies->{$favorites})) {
            hd_debug_print("Upgrade $favorites");
            $ids = array_filter(explode(",", $plugin_cookies->{$favorites}));
            HD::put_data_items($favorites, $ids);
            unset($plugin_cookies->{$favorites});
        }
    }

    /**
     * @return void
     */
    public function update_log_level()
    {
        set_debug_log($this->get_bool_setting(PARAM_ENABLE_DEBUG, false));
    }

    /**
     * @return Hashed_Array
     */
    public function get_channels_zoom()
    {
        return $this->get_setting(PARAM_CHANNELS_ZOOM, new Hashed_Array());
    }

    /**
     * @return string
     */
    public function get_channel_zoom($channel_id)
    {
        $channels_zoom = $this->get_channels_zoom();

        if (is_null($channels_zoom)) {
            return DuneVideoZoomPresets::not_set;
        }

        $zoom = $channels_zoom->get($channel_id);
        return is_null($zoom) ? DuneVideoZoomPresets::not_set : $zoom;
    }

    /**
     * @param string $channel_id
     * @param string|null $preset
     * @return void
     */
    public function set_channel_zoom($channel_id, $preset)
    {
        $channels_zoom = $this->get_channels_zoom();
        if (!is_null($channels_zoom)) {
            if ($preset === null) {
                $channels_zoom->erase($channel_id);
            } else {
                $channels_zoom->set($channel_id, $preset);
            }
        }
        $this->set_setting(PARAM_CHANNELS_ZOOM, $channels_zoom);
    }

    /**
     * @param string $channel_id
     * @param bool $external
     * @return void
     */
    public function set_channel_for_ext_player($channel_id, $external)
    {
        $ext_player = $this->get_channels_for_ext_player();

        if (!is_null($ext_player)){
            if ($external) {
                $ext_player->add_item($channel_id);
            } else {
                $ext_player->remove_item($channel_id);
            }
        }
        $this->set_setting(PARAM_CHANNEL_PLAYER, $ext_player);
    }

    /**
     * @return Ordered_Array
     */
    public function get_channels_for_ext_player()
    {
        return $this->get_setting(PARAM_CHANNEL_PLAYER, new Ordered_Array());
    }

    /**
     * @return bool
     */
    public function is_channel_for_ext_player($channel_id)
    {
        $ext_player = $this->get_channels_for_ext_player();
        return !is_null($ext_player) && $ext_player->in_order($channel_id);
    }

    /**
     * @param MediaURL $media_url
     * @param int $archive_ts
     * @throws Exception
     */
    public function tv_player_exec($media_url, $archive_ts = -1)
    {
        $url = $this->config->GenerateStreamUrl($this->tv->get_channel($media_url->channel_id), $archive_ts);

        if (!$this->is_channel_for_ext_player($media_url->channel_id)) {
            return Action_Factory::tv_play($media_url);
        }

        $url = str_replace("ts://", "", $url);
        $param_pos = strpos($url, '|||dune_params');
        $url =  $param_pos!== false ? substr($url, 0, $param_pos) : $url;
        $cmd = 'am start -d ' . shell_quote($url) . ' -t "video/*" -a android.intent.action.VIEW 2>&1';
        hd_debug_print("play movie in the external player: $cmd");
        /** @var array $output */
        exec($cmd, $output);
        hd_debug_print("external player exec result code" . HD::ArrayToStr($output));
        return null;
    }

    /**
     * @param array $vod_info
     * @param bool $is_external
     * @param null $post_action
     * @return array|null
     */
    public function vod_player_exec($vod_info, $is_external = false, $post_action = null)
    {
        if (!isset($vod_info[PluginVodInfo::initial_series_ndx], $vod_info[PluginVodInfo::series][$vod_info[PluginVodInfo::initial_series_ndx]])) {
            return null;
        }

        if (!$is_external) {
            return Action_Factory::vod_play($vod_info);
        }

        $series = $vod_info[PluginVodInfo::series];
        $idx = $vod_info[PluginVodInfo::initial_series_ndx];
        $url = $series[$idx][PluginVodSeriesInfo::playback_url];
        if (!safe_get_value($series[$idx], PluginVodSeriesInfo::playback_url_is_stream_url, true)) {
            $url = $this->config->GetVodStreamUrl($url);
        }
        $param_pos = strpos($url, '|||dune_params');
        $url = $param_pos !== false ? substr($url, 0, $param_pos) : $url;
        // the prefixes are known only to the Dune player
        $url = preg_replace('#^(https?://)(?:ts|mp4)://#', '$1', $url);
        $cmd = 'am start -d ' . shell_quote($url) . ' -t "video/*" -a android.intent.action.VIEW 2>&1';
        hd_debug_print("play movie in the external player: $cmd");
        /** @var array $output */
        exec($cmd, $output);
        hd_debug_print("external player exec result code" . HD::ArrayToStr($output));
        return $post_action;
    }

    /**
     * @param string|null $filename
     * @return string
     */
    public function get_history_path($filename = null)
    {
        $param = $this->get_setting(PARAM_HISTORY_PATH);
        if (empty($param)) {
            $path = get_data_path(self::HISTORY_FOLDER);
        } else {
            $path = smb_tree::get_folder_info($param);
            $path = get_slash_trailed_path($path);
            if ($path === get_data_path() || $path === get_data_path(self::HISTORY_FOLDER)) {
                // reset old settings to new
                $this->remove_setting(PARAM_HISTORY_PATH);
                $path = get_data_path(self::HISTORY_FOLDER);
            }
        }

        if ($filename !== null) {
            $path .= $filename;
        }

        return $path;
    }

    /**
     * @return Ordered_Array
     */
    public function &get_favorites()
    {
        if ($this->favorite_ids === null) {
            $channel_list = $this->get_setting(PARAM_CHANNELS_LIST_NAME);
            $channel_list = empty($channel_list) ? 'default' : $channel_list;
            $ids = HD::get_data_items('favorite_channels_' . hash('crc32', $channel_list));

            $this->favorite_ids = new Ordered_Array(array_unique($ids));
            if (LogSeverity::$is_debug) {
                hd_debug_print("Load favorites: " . $this->favorite_ids);
            }
        }

        return $this->favorite_ids;
    }

    /**
     * @return Ordered_Array
     */
    public function &get_channels_list_favorites()
    {
        return $this->favorite_channel_list_ids;
    }

    /**
     * @return void
     */
    public function unload_favorites()
    {
        $this->favorite_ids = null;
    }

    /**
     * @return void
     */
    public function save_favorites()
    {
        // favorite_ids stays null when unload_favorites() was not followed by a successful load
        if ($this->favorite_ids === null) {
            hd_debug_print("Favorites are not loaded, nothing to save");
            return;
        }

        $channel_list = $this->get_setting(PARAM_CHANNELS_LIST_NAME);
        $channel_list = empty($channel_list) ? 'default' : $channel_list;
        if (LogSeverity::$is_debug) {
            hd_debug_print("Save favorites: " . $this->favorite_ids);
        }
        HD::put_data_items('favorite_channels_' . hash('crc32', $channel_list), $this->favorite_ids->get_order());
    }

    /**
     * @param User_Input_Handler $handler
     * @param string $action_id
     * @param string $caption
     * @param string $icon
     * @param $add_params array|null
     * @return array
     */
    public function create_menu_item($handler, $action_id, $caption = null, $icon = null, $add_params = null)
    {
        if ($action_id === GuiMenuItemDef::is_separator) {
            return array($action_id => true);
        }

        return User_Input_Handler_Registry::create_popup_item($handler,
            $action_id, $caption, ($icon === null) ? null : get_image_path($icon), $add_params);
    }

    /**
     * clear memory cache and entire cache folder
     *
     * @return void
     */
    public function clear_all_epg_cache()
    {
        if (isset($this->epg_manager)) {
            $this->epg_manager->get_indexer()->clear_all_epg_files();
            $this->epg_manager->clear_epg_cache();
        }
    }

    /**
     * @return void
     */
    public function run_bg_epg_indexing()
    {
        hd_debug_print(null, true);

        $sources = $this->get_all_xmltv_sources();

        foreach ($sources as $key => $value) {
            if (empty($value->url)) continue;

            hd_debug_print("Run background indexing for: ($key) $value");
            $config = array(
                'debug' => LogSeverity::$is_debug,
                'cache_dir' => $this->get_cache_dir(),
                'current_xmltv_source' => $key,
                'active_xmltv_sources' => $sources->to_array(),
                'connect_timeout' => $this->get_setting(PARAM_CURL_CONNECT_TIMEOUT, DEF_CURL_CONNECT_TIMEOUT),
                'download_timeout' => $this->get_setting(PARAM_CURL_XMLTV_TIMEOUT, DEF_CURL_XMLTV_TIMEOUT),
            );
            $config_file = get_temp_path(sprintf(self::PARSE_CONFIG, $key));
            hd_debug_print("Config: " . json_format_unescaped($config), true);
            file_put_contents($config_file, json_format_readable($config));

            $cmd = 'sh ' . shell_quote(get_install_path('bin/cgi_wrapper.sh')) . ' index_epg.php ' . shell_quote($config_file) . ' &';
            hd_debug_print("exec: $cmd", true);
            exec($cmd);
        }
    }

    /**
     * @param $channel_id
     * @return array|null
     */
    public function do_show_channel_info($channel_id)
    {
        $channel = $this->tv->get_channel($channel_id);
        if (is_null($channel)) {
            return null;
        }

        $defs = array();

        $epg_ids = $channel->get_epg_ids();

        Control_Factory::add_vgap($defs, -20);
        self::format_smart_label($defs, "ID:", $channel_id);
        self::format_smart_label($defs, TR::load('name'), $channel->get_title());
        $groups = array();
        foreach ($channel->get_groups() as $group) {
            $groups[] = $group->get_title();
        }
        self::format_smart_label($defs, TR::load('categories'), implode(', ', $groups));
        self::format_smart_label($defs, TR::load('archive'), $channel->get_archive() . ' ' . TR::load('days'));
        self::format_smart_label($defs, TR::load('adult'), $channel->is_protected() ? TR::load('yes') : TR::load('no'));
        self::format_smart_label($defs, "EPG ID:", implode(', ', $epg_ids));

        if ($channel->get_timeshift_hours() !== 0 || $channel->get_timeshift_mins() !== 0) {
            $epg_shift = format_duration_minutes($channel->get_timeshift_hours() * 60 + $channel->get_timeshift_mins());
            self::format_smart_label($defs, TR::load('time_shift'), $epg_shift . ' ' . TR::load('hours'));
        }
        self::format_smart_label($defs, TR::load('icon'), $channel->get_icon_url(true));
        Control_Factory::add_vgap($defs, 30);

        if (!empty($epg_ids)) {
            if ($this->get_setting(PARAM_EPG_CACHE_ENGINE, ENGINE_JSON) === ENGINE_JSON) {
                $time_shift = 3600 * ($channel->get_timeshift_hours() + $this->get_setting(PARAM_EPG_SHIFT, 0));
                $time_shift += 60 * $channel->get_timeshift_mins();
                $day_start_ts = strtotime(date("Y-m-d", time())) + $time_shift;

                self::format_smart_label($defs, TR::load('setup_epg_engine'), TR::load('setup_epg_engine_json'));
                $first = reset($epg_ids);
                foreach (array(Plugin_Constants::EPG_FIRST, Plugin_Constants::EPG_SECOND) as $key => $epg_source) {
                    $epg_id = isset($epg_ids[$key]) ? $epg_ids[$key] : $first;
                    $epg_url = $this->get_epg_manager()->get_egp_url($epg_source, $epg_id, $channel_id, $day_start_ts);
                    if (!empty($epg_url)) {
                        self::format_smart_label($defs, TR::load('epg_url'), $epg_url);
                    }
                }
            } else {
                self::format_smart_label($defs, TR::load('setup_epg_engine'), TR::load('setup_epg_engine_xmltv'));
                foreach ($this->get_all_xmltv_sources() as $source) {
                    self::format_smart_label($defs, TR::load('epg_url'), $source->url);
                }
            }
        }
        $live_url = '';
        try {
            $live_url = $this->config->GenerateStreamUrl($channel, -1, true);
            $live_url_text = wrap_string_to_lines(htmlspecialchars($live_url), 120, "<br/>");
            self::format_smart_label($defs, TR::load('live_url'), $live_url_text);
        } catch (Exception $ex) {
            print_backtrace_exception($ex);
        }

        try {
            $archive_url = $this->config->GenerateStreamUrl($channel, time() - 3600, true);
            $archive_url = wrap_string_to_lines(htmlspecialchars($archive_url), 120, "<br/>");
            self::format_smart_label($defs, TR::load('archive_url'), $archive_url);
        } catch (Exception $ex) {
            print_backtrace_exception($ex);
        }

        $dune_params = $this->config->UpdateDuneParams('');
        if (!empty($dune_params)) {
            Control_Factory::add_vgap($defs, 30);
            self::format_smart_label($defs, "dune_params:", $dune_params);
            Control_Factory::add_vgap($defs, 30);
        }

        if (!empty($live_url) && is_ffmpeg_available()) {
            foreach ($this->get_streams_info($live_url) as $line) {
                self::format_smart_label($defs, TR::load('stream'), htmlspecialchars($line));
            }
        }

        Control_Factory::add_vgap($defs, 20);
        Control_Factory::add_close_dialog_button($defs, TR::t('ok'), 250, true);
        Control_Factory::add_vgap($defs, 10);

        return Action_Factory::show_dialog(TR::t('channel_info_dlg'), $defs, true, 1750);
    }

    /**
     * Video and audio streams of the url. bin/media_check.sh reads the stream for a few seconds,
     * it is the only way to get the bitrate of a live stream.
     *
     * @param string $stream_url
     * @return array
     */
    protected function get_streams_info($stream_url)
    {
        $ffmpeg = get_ffmpeg_path();
        $loader = get_bin_loader($ffmpeg);
        hd_debug_print("Get media info for: $stream_url, ffmpeg: $ffmpeg");

        $cmd = sprintf('sh %s%s -f %s -d %d %s </dev/null 2>/dev/null',
            shell_quote(get_install_path('bin/media_check.sh')),
            $loader === '' ? '' : ' -x ' . shell_quote($loader),
            shell_quote($ffmpeg),
            self::MEDIA_INFO_SAMPLE,
            shell_quote($stream_url));

        return self::parse_streams_info((string)shell_exec($cmd));
    }

    /**
     * Parse the ffmpeg output collected by bin/media_check.sh
     *
     * @param string $output
     * @return array description of each detected stream with its measured bitrate
     */
    protected static function parse_streams_info($output)
    {
        // the progress report is separated by CR, turn it into regular lines
        $output = str_replace("\r", "\n", $output);

        $streams = array();  // input stream index => description
        $mapping = array();  // output stream index => input stream index
        $muxed = array();    // output stream index => bytes muxed
        $duration = 0.0;     // how many seconds of the stream were really read
        $in_header = true;   // everything before the 'Stream mapping' block describes the input

        foreach (explode("\n", $output) as $line) {
            $line = trim($line);
            if (empty($line)) continue;

            if ($in_header) {
                if (strpos($line, 'Stream mapping') !== false || strpos($line, 'Output ') === 0) {
                    $in_header = false;
                } else if (preg_match('/^Stream #\d+:(\d+)\D/', $line, $m)) {
                    $streams[(int)$m[1]] = substr($line, 7);
                }
                continue;
            }

            if (preg_match('/^Stream #\d+:(\d+) -> #\d+:(\d+)/', $line, $m)) {
                $mapping[(int)$m[2]] = (int)$m[1];
            } else if (preg_match('/Output stream #\d+:(\d+) \(\w+\): \d+ packets muxed \((\d+) bytes\)/', $line, $m)) {
                $muxed[(int)$m[1]] = (float)$m[2];
            } else if (preg_match('/\btime=(\d+):(\d+):(\d+(?:\.\d+)?)/', $line, $m)) {
                // the last progress report tells how much of the stream was processed
                $duration = $m[1] * 3600 + $m[2] * 60 + (float)$m[3];
            }
        }

        // bytes muxed are reported per output stream, report them per input stream
        $measured = array();
        foreach ($muxed as $out_idx => $bytes) {
            if (isset($mapping[$out_idx])) {
                $measured[$mapping[$out_idx]] = $bytes;
            }
        }

        $out = array();
        foreach ($streams as $idx => $description) {
            $description = preg_replace(
                '/ \(\[.*?\)| \(\w+ \/ 0x[0-9A-Fa-f]+\)| \[.*?]|, \d+ reference frames?|, [0-9k.]+ tb[rcnf]|, start [0-9.]+|, q=[0-9\-]+/',
                "", $description);
            if ($duration > 0 && isset($measured[$idx])) {
                $rate = sprintf(', ~%d kb/s', round($measured[$idx] * 8 / 1000 / $duration));
                // some streams declare a bitrate, the measured one is what really comes over the wire
                $replaced = preg_replace('/,\s*\d+\s*kb\/s/', $rate, $description, 1, $count);
                $description = $count ? $replaced : $description . $rate;
            }
            $out[] = $description;
        }

        hd_debug_print("Detected streams: " . count($streams) . ", measured: " . count($measured)
            . ", sampled: $duration sec", true);

        return $out;
    }

    /**
     * @param string $channel_id
     * @param int $program_ts
     * @return array|null
     */
    public function do_show_channel_epg($channel_id, $program_ts)
    {
        hd_debug_print(null, true);

        $prog_info = $this->get_epg_info($channel_id, $program_ts);

        if (!isset($prog_info[PluginTvEpgProgram::ext_id])) {
            hd_debug_print("Unknown channel ID", true);
            return null;
        }

        $defs = array();
        if (!isset($prog_info[PluginTvEpgProgram::name])) {
            $title = TR::load('epg_not_exist');
        } else {
            // program epg available
            $title = $prog_info[PluginTvEpgProgram::name];
            $diff = time() - $prog_info[PluginTvEpgProgram::start_tm_sec];

            // begin and end of program, elapsed time
            $elapsed_text = sprintf("<gap width=0/><text color=%s size=normal>%s %s - %s</text><gap width=50/><text color=%s size=normal>%s %s</text>",
                DEF_LABEL_TEXT_COLOR_GOLD,
                TR::load('time'),
                format_datetime('H:i', $prog_info[PluginTvEpgProgram::start_tm_sec]),
                format_datetime('H:i', $prog_info[PluginTvEpgProgram::end_tm_sec]),
                DEF_LABEL_TEXT_COLOR_TURQUOISE,
                TR::load('live'),
                format_duration_seconds($diff)
            );
            Control_Factory::add_smart_label($defs, null, $elapsed_text);

            // Progress bar placed after elapsed time on the same line
            Control_Factory::add_vgap($defs, -64);
            $duration = $prog_info[PluginTvEpgProgram::end_tm_sec] - $prog_info[PluginTvEpgProgram::start_tm_sec];
            $pos_percent = $duration > 0 ? round(100 * $diff / $duration) : 0;
            Control_Factory_Ext::add_progressbar($defs,
                self::EPG_DIALOG_WIDTH - self::EPG_PROGRESS_WIDTH - 150,
                self::EPG_PROGRESS_WIDTH, $pos_percent);

            // Elapsed percent placed after elapsed time on the same line
            $percent_text = sprintf("<gap width=%s/><text color=%s size=normal>%s%%</text>",
                self::EPG_DIALOG_WIDTH - 100,
                DEF_LABEL_TEXT_COLOR_TURQUOISE,
                $pos_percent);
            Control_Factory::add_vgap($defs, -74);
            Control_Factory::add_smart_label($defs, null, $percent_text);

            // EPG description
            Control_Factory::add_multiline_label($defs, null, $prog_info[PluginTvEpgProgram::description], 14);
            Control_Factory::add_vgap($defs, 30);

            // help line if description more than dialog height
            $help_text = sprintf("<gap width=%s/><icon>%s</icon><gap width=10/><icon>%s</icon><text color=%s size=small>  %s</text>",
                self::EPG_DIALOG_WIDTH - 1050,
                get_image_path('page_plus_btn.png'),
                get_image_path('page_minus_btn.png'),
                DEF_LABEL_TEXT_COLOR_SILVER,
                TR::load('scroll_page')
            );
            Control_Factory::add_smart_label($defs, '', $help_text);
            Control_Factory::add_vgap($defs, -80);
        }

        Control_Factory::add_close_dialog_button($defs, TR::t('ok'), 250, true);

        Control_Factory::add_vgap($defs, 10);

        return Action_Factory::show_dialog($title, $defs, true, self::EPG_DIALOG_WIDTH);
    }

    /**
     * @param string $channel_id
     * @param int $program_ts
     * @return mixed|null
     */
    public function get_epg_info($channel_id, $program_ts)
    {
        hd_debug_print(null, true);

        $program_ts = ($program_ts > 0 ? $program_ts : time());
        $day_start_ts = strtotime(format_datetime("Y-m-d", $program_ts) . " UTC");
        $program_ts_str = format_datetime("Y-m-d H:i", $day_start_ts);
        hd_debug_print("channel ID: $channel_id at time $program_ts_str ($day_start_ts)", true);
        $day_epg = $this->get_day_epg($channel_id, $day_start_ts, $plugin_cookies);
        $result = array();
        if (empty($day_epg)) {
            hd_debug_print("No entries found for channel $channel_id");
        } else {
            foreach ($day_epg as $item) {
                if ($program_ts >= $item[PluginTvEpgProgram::start_tm_sec] && $program_ts < $item[PluginTvEpgProgram::end_tm_sec]) {
                    $result = $item;
                    break;
                }
            }

            if (empty($result)) {
                hd_debug_print("No entries in range for selected time in " . count($day_epg) . " entries");
            }
        }

        $result[PluginTvEpgProgram::ext_id] = $channel_id;
        return $result;
    }

    protected static function format_smart_label(&$defs, $name, $text)
    {
        if ($name === null) {
            Control_Factory::add_smart_label($defs, null,
                sprintf("<text color=%s size=small>%s</text>", DEF_LABEL_TEXT_COLOR_WHITE, $text),  -30);
        } else {
            Control_Factory::add_smart_label($defs, null,
                sprintf("<gap width=0/><text color=%s size=small>%s</text><gap width=20/><text color=%s size=small>%s</text>",
                    DEF_LABEL_TEXT_COLOR_GOLD, $name,
                    DEF_LABEL_TEXT_COLOR_WHITE, $text),
                -30
            );
        }
    }

    ///////////////////////////////////////////////////////////////////////
    // Folder views.

    public function get_screen_view($name)
    {
        return isset($this->screens_views[$name]) ? $this->screens_views[$name] : array();
    }

    /**
     * @return void
     */
    public function create_screen_views()
    {
        hd_debug_print(null, true);

        $background = $this->config->plugin_info['app_background'];
        hd_debug_print("Selected background: $background", true);

        $this->screens_views = array(

            // 1x10 title list view with right side icon
            'list_1x11_small_info' => array(
                PluginRegularFolderView::async_icon_loading => true,

                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 1,
                    ViewParams::num_rows => 11,
                    ViewParams::paint_icon_selection_box=> true,
                    ViewParams::paint_details => true,
                    ViewParams::paint_details_box_background => true,
                    ViewParams::paint_content_box_background => true,
                    ViewParams::paint_scrollbar => true,
                    ViewParams::paint_widget => true,
                    ViewParams::paint_help_line => true,
                    ViewParams::help_line_text_color => DEF_LABEL_TEXT_COLOR_WHITE,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,
                    ViewParams::item_detailed_info_text_color => DEF_LABEL_TEXT_COLOR_TURQUOISE,
                    ViewParams::item_detailed_info_auto_line_break => true,
                    ViewParams::item_detailed_info_font_size => FONT_SIZE_SMALL,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                    ViewParams::zoom_detailed_icon => false,
                ),

                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_layout => HALIGN_LEFT,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::icon_width => 60,
                    ViewItemParams::icon_height => 60,
                    ViewItemParams::icon_dx => 35,
                    ViewItemParams::icon_dy => -5,
                    ViewItemParams::item_caption_dx => 30,
                    ViewItemParams::item_caption_width => 1100,
                    ViewItemParams::item_caption_font_size => FONT_SIZE_NORMAL,
                    ViewItemParams::icon_keep_aspect_ratio => true,
                ),

                PluginRegularFolderView::not_loaded_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_detailed_icon_path => 'missing://',
                ),
            ),

            'list_1x11_normal_info' => array(
                PluginRegularFolderView::async_icon_loading => true,
                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 1,
                    ViewParams::num_rows => 11,
                    ViewParams::paint_icon_selection_box=> true,
                    ViewParams::paint_details => true,
                    ViewParams::paint_details_box_background => true,
                    ViewParams::paint_content_box_background => true,
                    ViewParams::paint_scrollbar => true,
                    ViewParams::paint_widget => true,
                    ViewParams::paint_help_line => true,
                    ViewParams::help_line_text_color => DEF_LABEL_TEXT_COLOR_WHITE,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,
                    ViewParams::item_detailed_info_text_color => DEF_LABEL_TEXT_COLOR_TURQUOISE,
                    ViewParams::item_detailed_info_auto_line_break => true,
                    ViewParams::item_detailed_info_font_size => FONT_SIZE_NORMAL,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                    ViewParams::zoom_detailed_icon => false,
                ),
                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_layout => HALIGN_LEFT,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::icon_width => 60,
                    ViewItemParams::icon_height => 60,
                    ViewItemParams::icon_dx => 35,
                    ViewItemParams::icon_dy => -5,
                    ViewItemParams::item_caption_dx => 30,
                    ViewItemParams::item_caption_width => 1100,
                    ViewItemParams::item_caption_font_size => FONT_SIZE_NORMAL,
                    ViewItemParams::icon_keep_aspect_ratio => true,
                ),
                PluginRegularFolderView::not_loaded_view_item_params => array(),
            ),

            'list_2x11_small_info' => array(
                PluginRegularFolderView::async_icon_loading => true,
                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 2,
                    ViewParams::num_rows => 11,
                    ViewParams::paint_details => true,
                    ViewParams::paint_details_box_background => true,
                    ViewParams::paint_content_box_background => true,
                    ViewParams::paint_scrollbar => true,
                    ViewParams::paint_widget => true,
                    ViewParams::paint_help_line => true,
                    ViewParams::help_line_text_color => DEF_LABEL_TEXT_COLOR_WHITE,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,
                    ViewParams::item_detailed_info_text_color => DEF_LABEL_TEXT_COLOR_TURQUOISE,
                    ViewParams::item_detailed_info_auto_line_break => true,
                    ViewParams::item_detailed_info_font_size => FONT_SIZE_SMALL,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                ),
                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_layout => HALIGN_LEFT,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::icon_width => 60,
                    ViewItemParams::icon_height => 60,
                    ViewItemParams::icon_dx => 35,
                    ViewItemParams::icon_dy => -5,
                    ViewItemParams::item_caption_dx => 74,
                    ViewItemParams::item_caption_width => 550,
                    ViewItemParams::item_caption_font_size => FONT_SIZE_NORMAL,
                    ViewItemParams::icon_keep_aspect_ratio => true,
                ),
                PluginRegularFolderView::not_loaded_view_item_params => array(),
            ),

            'list_3x11_no_info' => array(
                PluginRegularFolderView::async_icon_loading => true,

                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 3,
                    ViewParams::num_rows => 11,
                    ViewParams::paint_details => false,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                ),

                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_layout => HALIGN_LEFT,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::icon_width => 60,
                    ViewItemParams::icon_height => 60,
                    ViewItemParams::icon_dx => 35,
                    ViewItemParams::icon_dy => -5,
                    ViewItemParams::item_caption_dx => 97,
                    ViewItemParams::item_caption_width => 600,
                    ViewItemParams::item_caption_font_size => FONT_SIZE_NORMAL,
                    ViewItemParams::icon_keep_aspect_ratio => true,
                ),

                PluginRegularFolderView::not_loaded_view_item_params => array(),
            ),

            'icons_5x3_caption' => array(
                PluginRegularFolderView::async_icon_loading => true,

                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 5,
                    ViewParams::num_rows => 3,
                    ViewParams::paint_details => false,
                    ViewParams::paint_sandwich => true,
                    ViewParams::content_box_padding_left => 70,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                    ViewParams::sandwich_base => self::SANDWICH_BASE,
                    ViewParams::sandwich_mask => self::SANDWICH_MASK,
                    ViewParams::sandwich_cover => self::SANDWICH_COVER,
                    ViewParams::sandwich_width => self::TV_SANDWICH_WIDTH,
                    ViewParams::sandwich_height => self::TV_SANDWICH_HEIGHT,
                ),

                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_layout => HALIGN_CENTER,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::item_paint_caption => true,
                    ViewItemParams::icon_scale_factor => 1.0,
                    ViewItemParams::icon_sel_scale_factor => 1.2,
                    ViewItemParams::icon_keep_aspect_ratio => true,
                ),

                PluginRegularFolderView::not_loaded_view_item_params => array(),
            ),

            'icons_5x3_no_caption' => array
            (
                PluginRegularFolderView::async_icon_loading => true,

                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 5,
                    ViewParams::num_rows => 3,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,
                    ViewParams::paint_details => false,
                    ViewParams::paint_sandwich => true,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                    ViewParams::sandwich_base => self::SANDWICH_BASE,
                    ViewParams::sandwich_mask => self::SANDWICH_MASK,
                    ViewParams::sandwich_cover => self::SANDWICH_COVER,
                    ViewParams::sandwich_width => self::TV_SANDWICH_WIDTH,
                    ViewParams::sandwich_height => self::TV_SANDWICH_HEIGHT,
                ),

                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_layout => HALIGN_CENTER,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::item_paint_caption => false,
                    ViewItemParams::icon_scale_factor => 1.0,
                    ViewItemParams::icon_sel_scale_factor => 1.2,
                    ViewItemParams::icon_keep_aspect_ratio => true,
                ),

                PluginRegularFolderView::not_loaded_view_item_params => array(),
            ),

            'icons_5x4_caption' => array(
                PluginRegularFolderView::async_icon_loading => true,

                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 5,
                    ViewParams::num_rows => 4,
                    ViewParams::paint_details => false,
                    ViewParams::paint_sandwich => true,
                    ViewParams::content_box_padding_left => 70,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                    ViewParams::sandwich_base => self::SANDWICH_BASE,
                    ViewParams::sandwich_mask => self::SANDWICH_MASK,
                    ViewParams::sandwich_cover => self::SANDWICH_COVER,
                    ViewParams::sandwich_width => self::TV_SANDWICH_WIDTH,
                    ViewParams::sandwich_height => self::TV_SANDWICH_HEIGHT,
                ),

                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_layout => HALIGN_CENTER,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::item_paint_caption => true,
                    ViewItemParams::icon_scale_factor => 0.9,
                    ViewItemParams::icon_sel_scale_factor => 1.0,
                    ViewItemParams::icon_keep_aspect_ratio => true,
                ),

                PluginRegularFolderView::not_loaded_view_item_params => array(),
            ),

            'icons_5x4_no_caption' => array
            (
                PluginRegularFolderView::async_icon_loading => true,

                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 5,
                    ViewParams::num_rows => 4,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,
                    ViewParams::paint_details => false,
                    ViewParams::paint_sandwich => true,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                    ViewParams::sandwich_base => self::SANDWICH_BASE,
                    ViewParams::sandwich_mask => self::SANDWICH_MASK,
                    ViewParams::sandwich_cover => self::SANDWICH_COVER,
                    ViewParams::sandwich_width => self::TV_SANDWICH_WIDTH,
                    ViewParams::sandwich_height => self::TV_SANDWICH_HEIGHT,
                ),

                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_layout => HALIGN_CENTER,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::item_paint_caption => false,
                    ViewItemParams::icon_scale_factor => 0.9,
                    ViewItemParams::icon_sel_scale_factor => 1.0,
                    ViewItemParams::icon_keep_aspect_ratio => true,
                ),

                PluginRegularFolderView::not_loaded_view_item_params => array(),
            ),

            'icons_4x3_caption' => array(
                PluginRegularFolderView::async_icon_loading => true,

                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 4,
                    ViewParams::num_rows => 3,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,
                    ViewParams::paint_details => false,
                    ViewParams::paint_sandwich => true,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                    ViewParams::sandwich_base => self::SANDWICH_BASE,
                    ViewParams::sandwich_mask => self::SANDWICH_MASK,
                    ViewParams::sandwich_cover => self::SANDWICH_COVER,
                    ViewParams::sandwich_width => self::TV_SANDWICH_WIDTH,
                    ViewParams::sandwich_height => self::TV_SANDWICH_HEIGHT,
                ),

                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_layout => HALIGN_CENTER,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::item_paint_caption => true,
                    ViewItemParams::icon_scale_factor => 1.2,
                    ViewItemParams::icon_sel_scale_factor => 1.4,
                    ViewItemParams::icon_keep_aspect_ratio => true,
                ),

                PluginRegularFolderView::not_loaded_view_item_params => array(),
            ),

            'icons_4x3_no_caption' => array(
                PluginRegularFolderView::async_icon_loading => true,

                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 4,
                    ViewParams::num_rows => 3,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,
                    ViewParams::paint_details => false,
                    ViewParams::paint_sandwich => true,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                    ViewParams::sandwich_base => self::SANDWICH_BASE,
                    ViewParams::sandwich_mask => self::SANDWICH_MASK,
                    ViewParams::sandwich_cover => self::SANDWICH_COVER,
                    ViewParams::sandwich_width => self::TV_SANDWICH_WIDTH,
                    ViewParams::sandwich_height => self::TV_SANDWICH_HEIGHT,
                ),

                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_layout => HALIGN_CENTER,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::item_paint_caption => false,
                    ViewItemParams::icon_scale_factor => 1.2,
                    ViewItemParams::icon_sel_scale_factor => 1.4,
                    ViewItemParams::icon_keep_aspect_ratio => true,
                ),

                PluginRegularFolderView::not_loaded_view_item_params => array(),
            ),

            'icons_3x3_caption' => array(
                PluginRegularFolderView::async_icon_loading => true,

                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 3,
                    ViewParams::num_rows => 3,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,
                    ViewParams::paint_details => false,
                    ViewParams::paint_sandwich => true,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                    ViewParams::sandwich_base => self::SANDWICH_BASE,
                    ViewParams::sandwich_mask => self::SANDWICH_MASK,
                    ViewParams::sandwich_cover => self::SANDWICH_COVER,
                    ViewParams::sandwich_width => self::TV_SANDWICH_WIDTH,
                    ViewParams::sandwich_height => self::TV_SANDWICH_HEIGHT,
                ),

                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_layout => HALIGN_CENTER,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::item_paint_caption => true,
                    ViewItemParams::icon_scale_factor => 1.2,
                    ViewItemParams::icon_sel_scale_factor => 1.4,
                    ViewItemParams::icon_keep_aspect_ratio => true,
                ),

                PluginRegularFolderView::not_loaded_view_item_params => array(),
            ),

            'icons_3x3_no_caption' => array(
                PluginRegularFolderView::async_icon_loading => true,

                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 3,
                    ViewParams::num_rows => 3,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,
                    ViewParams::paint_details => false,
                    ViewParams::paint_sandwich => true,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                    ViewParams::sandwich_base => self::SANDWICH_BASE,
                    ViewParams::sandwich_mask => self::SANDWICH_MASK,
                    ViewParams::sandwich_cover => self::SANDWICH_COVER,
                    ViewParams::sandwich_width => self::TV_SANDWICH_WIDTH,
                    ViewParams::sandwich_height => self::TV_SANDWICH_HEIGHT,
                ),

                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_layout => HALIGN_CENTER,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::item_paint_caption => false,
                    ViewItemParams::icon_scale_factor => 1.2,
                    ViewItemParams::icon_sel_scale_factor => 1.4,
                    ViewItemParams::icon_keep_aspect_ratio => true,
                ),

                PluginRegularFolderView::not_loaded_view_item_params => array(),
            ),

            'icons_5x2_movie_no_caption' => array(
                PluginRegularFolderView::async_icon_loading => true,

                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 5,
                    ViewParams::num_rows => 2,
                    ViewParams::paint_details => true,
                    ViewParams::paint_item_info_in_details => true,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,

                    ViewParams::item_detailed_info_auto_line_break => true,
                    ViewParams::item_detailed_info_title_color => DEF_LABEL_TEXT_COLOR_GREEN,
                    ViewParams::item_detailed_info_text_color => DEF_LABEL_TEXT_COLOR_WHITE,
                    ViewParams::item_detailed_info_font_size => FONT_SIZE_SMALL,

                    ViewParams::paint_sandwich => true,
                    ViewParams::sandwich_base => self::SANDWICH_BASE,
                    ViewParams::sandwich_mask => self::SANDWICH_MASK,
                    ViewParams::sandwich_cover => self::SANDWICH_COVER,
                    ViewParams::sandwich_width => self::VOD_SANDWICH_WIDTH,
                    ViewParams::sandwich_height => self::VOD_SANDWICH_HEIGHT,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                ),

                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::icon_sel_scale_factor => 1.2,
                    ViewItemParams::icon_path => self::VOD_ICON_PATH,
                    ViewItemParams::item_layout => HALIGN_LEFT,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::icon_dx => 10,
                    ViewItemParams::icon_dy => -5,
                    ViewItemParams::icon_width => self::VOD_CHANNEL_ICON_WIDTH,
                    ViewItemParams::icon_height => self::VOD_CHANNEL_ICON_HEIGHT,
                    ViewItemParams::icon_sel_margin_top => 0,
                    ViewItemParams::item_paint_caption => false,
                    ViewItemParams::item_caption_width => 1100
                ),

                PluginRegularFolderView::not_loaded_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::icon_path => self::DEFAULT_MOV_ICON_PATH,
                    ViewItemParams::item_detailed_icon_path => 'missing://',
                ),
            ),

            'icons_7x4_no_caption' => array
            (
                PluginRegularFolderView::async_icon_loading => true,

                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 7,
                    ViewParams::num_rows => 4,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,
                    ViewParams::paint_details => false,
                    ViewParams::paint_sandwich => true,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                    ViewParams::sandwich_base => self::SANDWICH_BASE,
                    ViewParams::sandwich_mask => self::SANDWICH_MASK,
                    ViewParams::sandwich_cover => self::SANDWICH_COVER,
                    ViewParams::sandwich_width => self::TV_SANDWICH_WIDTH_SMALL,
                    ViewParams::sandwich_height => self::TV_SANDWICH_HEIGHT_SMALL,
                ),

                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_layout => HALIGN_CENTER,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::item_paint_caption => false,
                    ViewItemParams::icon_scale_factor => 0.9,
                    ViewItemParams::icon_sel_scale_factor => 1.0,
                    ViewItemParams::icon_keep_aspect_ratio => true,
                ),

                PluginRegularFolderView::not_loaded_view_item_params => array(),
            ),

            'icons_7x4_caption' => array
            (
                PluginRegularFolderView::async_icon_loading => true,

                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 7,
                    ViewParams::num_rows => 4,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,
                    ViewParams::paint_details => false,
                    ViewParams::paint_sandwich => true,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                    ViewParams::sandwich_base => self::SANDWICH_BASE,
                    ViewParams::sandwich_mask => self::SANDWICH_MASK,
                    ViewParams::sandwich_cover => self::SANDWICH_COVER,
                    ViewParams::sandwich_width => self::TV_SANDWICH_WIDTH_SMALL,
                    ViewParams::sandwich_height => self::TV_SANDWICH_HEIGHT_SMALL,
                ),

                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_layout => HALIGN_CENTER,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::item_caption_font_size => FONT_SIZE_SMALL,
                    ViewItemParams::item_paint_caption => true,
                    ViewItemParams::icon_scale_factor => 0.7,
                    ViewItemParams::icon_sel_scale_factor => 0.8,
                    ViewItemParams::icon_keep_aspect_ratio => true,
                ),

                PluginRegularFolderView::not_loaded_view_item_params => array(),
            ),

            'list_1x10_movie_info_normal' => array(
                PluginRegularFolderView::async_icon_loading => true,
                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 1,
                    ViewParams::num_rows => 10,
                    ViewParams::paint_details => true,
                    ViewParams::paint_item_info_in_details => true,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,

                    ViewParams::item_detailed_info_auto_line_break => true,
                    ViewParams::item_detailed_info_title_color => DEF_LABEL_TEXT_COLOR_GREEN,
                    ViewParams::item_detailed_info_text_color => DEF_LABEL_TEXT_COLOR_WHITE,
                    ViewParams::item_detailed_info_font_size => FONT_SIZE_SMALL,

                    ViewParams::paint_sandwich => false,
                    ViewParams::sandwich_base => self::SANDWICH_BASE,
                    ViewParams::sandwich_mask => self::SANDWICH_MASK,
                    ViewParams::sandwich_cover => self::SANDWICH_COVER,
                    ViewParams::sandwich_width => self::VOD_SANDWICH_WIDTH,
                    ViewParams::sandwich_height => self::VOD_SANDWICH_HEIGHT,
                    ViewParams::sandwich_icon_upscale_enabled => true,
                    ViewParams::sandwich_icon_keep_aspect_ratio => true,
                ),

                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::icon_sel_scale_factor => 1.2,
                    ViewItemParams::icon_path => self::VOD_ICON_PATH,
                    ViewItemParams::item_layout => HALIGN_LEFT,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::icon_dx => 12,
                    ViewItemParams::icon_dy => -5,
                    ViewItemParams::icon_width => 50,
                    ViewItemParams::icon_height => 50,
                    ViewItemParams::icon_sel_margin_top => 0,
                    ViewItemParams::item_paint_caption => true,
                    ViewItemParams::item_caption_width => 1100,
                    ViewItemParams::item_caption_font_size => FONT_SIZE_NORMAL,
                ),

                PluginRegularFolderView::not_loaded_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::icon_path => self::DEFAULT_MOV_ICON_PATH,
                    ViewItemParams::item_detailed_icon_path => 'missing://',
                ),
            ),

            'list_1x12_vod_info_normal' => array(
                PluginRegularFolderView::async_icon_loading => false,
                PluginRegularFolderView::view_params => array
                (
                    ViewParams::num_cols => 1,
                    ViewParams::num_rows => 12,
                    ViewParams::paint_details => true,
                    ViewParams::background_path => $background,
                    ViewParams::background_order => 'before_all',
                    ViewParams::background_height => 1080,
                    ViewParams::background_width => 1920,
                    ViewParams::optimize_full_screen_background => true,
                ),
                PluginRegularFolderView::base_view_item_params => array
                (
                    ViewItemParams::item_paint_icon => true,
                    ViewItemParams::item_layout => HALIGN_LEFT,
                    ViewItemParams::icon_valign => VALIGN_CENTER,
                    ViewItemParams::icon_dx => 20,
                    ViewItemParams::icon_dy => -5,
                    ViewItemParams::icon_width => 50,
                    ViewItemParams::icon_height => 55,
                    ViewItemParams::item_caption_font_size => FONT_SIZE_NORMAL,
                    ViewItemParams::item_caption_width => 1100
                ),
                PluginRegularFolderView::not_loaded_view_item_params => array(),
            ),
        );
    }
}
