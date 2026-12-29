<?php

require_once 'default_dune_plugin.php';
require_once 'dynamic_config.php';
require_once 'channel.php';
require_once 'catchup_params.php';
require_once 'm3u/M3uParser.php';
require_once "lib/curl_wrapper.php";
require_once 'lib/perf_collector.php';
require_once 'lib/epg/epg_manager_json.php';
require_once 'lib/epg/epg_manager_xmltv.php';

class default_config extends dynamic_config
{
    // sec without a byte from the server of the TV playlist
    const TV_PLAYLIST_STALL_TIME = 20;
    const TV_PLAYLIST_RETRY_DELAY = 10;

    const VOD_FAVORITES_LIST = 'vod_favorite_items';
    const VOD_HISTORY_ITEMS = 'vod_history_items';

    // page counter for some plugins
    protected $pages = array();
    protected $is_entered = false;

    /**
     * @var int
     */
    protected $m3u_page_size = 5000;

    /**
     * VOD playlist of $vod_m3u_indexes
     *
     * @var string|null
     */
    protected $vod_m3u_file;
    protected $movie_counter = array();
    protected $filters = array();

    /**
     * @var array|null array(keyword, Short_Movie[]) fetched by prefetchSearchList()
     */
    protected $prefetched_search;

    /**
     * @var array movie id => true, movies already returned by getSearchResults()
     */
    protected $search_movie_ids = array();

    /**
     * @var Object|null
     */
    protected $embedded_account;

    /**
     * @var string
     */
    protected $last_error;

    /**
     * @var object
     */
    protected $account_data;

    /**
     * @var Default_Dune_Plugin
     */
    protected $plugin;

    /**
     * @var Entry[]
     */
    protected $tv_m3u_entries;

    /**
     * TV playlist url => time of the last failed download
     * @var int[]
     */
    protected $tv_playlist_failed = array();

    /**
     * @var array[]
     */
    protected $vod_m3u_indexes;

    /**
     * @var array|false
     */
    protected $vod_items;

    /**
     * @var Curl_Wrapper
     */
    protected $curl_wrapper;

    /**
     * @var Perf_Collector
     */
    protected $perf;

    public function set_plugin($plugin)
    {
        $this->plugin = $plugin;
        $this->curl_wrapper = new Curl_Wrapper();
        $this->perf = new Perf_Collector();
    }

    public function load_embedded_account()
    {
        hd_debug_print("Loading embedded account");
        $plugin_account = get_install_path('account.dat');
        $plugin_data = '';
        if (file_exists($plugin_account)) {
            $plugin_data = file_get_contents($plugin_account, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($plugin_data !== false) {
                $plugin_data = base64_decode(substr($plugin_data, 5));
            }
        }

        $backup_account = get_data_path('account.dat');
        $backup_data = '';
        if (file_exists($backup_account)) {
            $backup_data = file_get_contents($backup_account, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        }

        if (empty($plugin_data) && empty($backup_data)) {
            hd_debug_print("No embedded account in main and backup locations");
            return;
        }

        if (!empty($plugin_data)) {
            if ($plugin_data !== $backup_data) {
                hd_debug_print("backup main account data.");
                $backup_data = $plugin_data;
                file_put_contents($backup_account, $backup_data);
            }
        } else if (!empty($backup_data)) {
            hd_debug_print("using backup account data.");
            $plugin_data = $backup_data;
        }

        $account = json_decode($plugin_data);
        if ($account !== false) {
            hd_debug_print("account data loaded.");
            $this->embedded_account = $account;
        }
    }

    public function init_custom_config()
    {
    }

    /**
     * Curl with the timeouts from the plugin settings: playlists, channels list, media library
     *
     * @return Curl_Wrapper
     */
    public function setup_curl()
    {
        $curl_wrapper = Curl_Wrapper::getInstance();
        $curl_wrapper->set_connect_timeout($this->plugin->get_setting(PARAM_CURL_CONNECT_TIMEOUT, DEF_CURL_CONNECT_TIMEOUT));
        $curl_wrapper->set_download_timeout($this->plugin->get_setting(PARAM_CURL_DOWNLOAD_TIMEOUT, DEF_CURL_DOWNLOAD_TIMEOUT));
        return $curl_wrapper;
    }

    /**
     * @return Entry[]
     */
    public function get_tv_m3u_entries()
    {
        hd_debug_print(null, true);
        if (empty($this->tv_m3u_entries)) {
            if ($this->plugin->get_m3u_parser()->parseInMemory()) {
                $this->tv_m3u_entries = $this->plugin->get_m3u_parser()->getM3uEntries();
            } else {
                hd_debug_print("Failed to parse M3U file");
                return array();
            }
        }

        return $this->tv_m3u_entries;
    }

    /**
     * @return Object|null
     */
    public function get_embedded_account()
    {
        return isset($this->embedded_account) ? $this->embedded_account : null;
    }

    /**
     * @param Object|null $val
     */
    public function set_embedded_account($val)
    {
        $this->embedded_account = $val;
    }

    /**
     * @return string
     */
    public function get_login()
    {
        return isset($this->embedded_account->login) ? $this->embedded_account->login : $this->plugin->get_credentials(Ext_Params::M_LOGIN);
    }

    /**
     * @return string
     */
    public function get_password()
    {
        return isset($this->embedded_account->password) ? $this->embedded_account->password : $this->plugin->get_credentials(Ext_Params::M_PASSWORD);
    }

    /**
     * @return string
     */
    public function get_ott_key()
    {
        return null;
    }

    /**
     * @return string
     */
    public function get_server_name()
    {
        $servers = $this->get_servers();
        return $servers[$this->get_server_id()];
    }

    /**
     * @return mixed
     */
    public function get_server_id()
    {
        $server = $this->plugin->get_setting(Ext_Params::M_SERVER_ID);
        $embedded_acc = $this->get_embedded_account();
        if (!is_null($embedded_acc) && isset($embedded_acc->server_id) && is_null($server)) {
            $this->plugin->set_setting(Ext_Params::M_SERVER_ID, $embedded_acc->server_id);
            $server = $embedded_acc->server_id;
        }

        $servers = $this->get_servers();
        reset($servers);
        return !is_null($server) && isset($servers[$server]) ? $server : key($servers);
    }

    /**
     * @param $server int
     */
    public function set_server_id($server)
    {
        $this->plugin->set_setting(Ext_Params::M_SERVER_ID, $server);
    }

    /**
     * @return string
     */
    public function get_device_name()
    {
        $devices = $this->get_devices();
        return $devices[$this->get_device_id()];
    }

    /**
     * @return int
     */
    public function get_device_id()
    {
        $embedded_acc = $this->get_embedded_account();
        $device = $this->plugin->get_setting(Ext_Params::M_DEVICE_ID);
        if (!is_null($embedded_acc) && isset($embedded_acc->device_id) && empty($device)) {
            $this->plugin->set_setting(Ext_Params::M_DEVICE_ID, $embedded_acc->device_id);
            $device = $embedded_acc->device_id;
        }

        $devices = $this->get_devices();
        return !empty($device) && isset($devices[$device]) ? $device : key($devices);
    }

    /**
     * @param $device_id
     */
    public function set_device_id($device_id)
    {
        $this->plugin->set_setting(Ext_Params::M_DEVICE_ID, $device_id);
    }

    /**
     * @return string
     */
    public function get_quality_name()
    {
        $qualities = $this->get_qualities();
        return $qualities[$this->get_quality_id()];
    }

    /**
     * @return mixed|null
     */
    public function get_quality_id()
    {
        $embedded_acc = $this->get_embedded_account();
        $quality = $this->plugin->get_setting(Ext_Params::M_QUALITY_ID);
        if (!is_null($embedded_acc) && isset($embedded_acc->quality_id) && empty($quality)) {
            $this->plugin->set_setting(Ext_Params::M_QUALITY_ID, $embedded_acc->quality_id);
            $quality = $embedded_acc->quality_id;
        }

        $qualities = $this->get_qualities();
        reset($qualities);
        return !empty($quality) && isset($qualities[$quality]) ? $quality : key($qualities);
    }

    /**
     * @param $quality_id
     */
    public function set_quality_id($quality_id)
    {
        $this->plugin->set_setting(Ext_Params::M_QUALITY_ID, $quality_id);
    }

    /**
     * @return string
     */
    public function get_profile_name()
    {
        $profiles = $this->get_profiles();
        return $profiles[$this->get_profile_id()];
    }

    /**
     * @return string|null
     */
    public function get_profile_id()
    {
        $embedded_acc = $this->get_embedded_account();
        $profile = $this->plugin->get_setting(Ext_Params::M_PROFILE_ID);
        if (!is_null($embedded_acc) && isset($embedded_acc->profile_id) && empty($profile)) {
            $this->plugin->set_setting(Ext_Params::M_PROFILE_ID, $embedded_acc->profile_id);
            $profile = $embedded_acc->profile_id;
        }

        $profiles = $this->get_profiles();
        reset($profiles);
        return !empty($profile) && isset($profiles[$profile]) ? $profile : key($profiles);
    }

    /**
     * @param $profile_id
     */
    public function set_profile_id($profile_id)
    {
        $this->plugin->set_setting(Ext_Params::M_PROFILE_ID, $profile_id);
    }

    /**
     * @return string
     */
    public function get_domain_name()
    {
        $domains = $this->get_domains();
        $domain = $domains[$this->get_domain_id()];
        hd_debug_print("domain: '$domain'");
        return $domain;
    }

    /**
     * @return string|null
     */
    public function get_domain_id()
    {
        $embedded_acc = $this->get_embedded_account();
        $domain_id = $this->plugin->get_setting(Ext_Params::M_DOMAIN_ID);
        hd_debug_print("get_domain_id: $domain_id");
        if (is_null($domain_id) && !is_null($embedded_acc) && isset($embedded_acc->domain_id)) {
            $this->plugin->set_setting(Ext_Params::M_DOMAIN_ID, $embedded_acc->domain_id);
            $domain_id = $embedded_acc->domain_id;
            hd_debug_print("get_domain_id default: $domain_id");
        }

        $domains = $this->get_domains();
        return !empty($domain_id) && isset($domains[$domain_id]) ? $domain_id : key($domains);
    }

    /**
     * @param $domain_id
     */
    public function set_domain_id($domain_id)
    {
        $this->plugin->set_setting(Ext_Params::M_DOMAIN_ID, $domain_id);
    }

    /**
     * @return string
     */
    public function get_api_domain_name()
    {
        $api_domains = $this->get_api_domains();
        $api_domain = $api_domains[$this->get_api_domain_id()];
        hd_debug_print("API domain: '$api_domain'");
        return $api_domain;
    }

    /**
     * @return string|null
     */
    public function get_api_domain_id()
    {
        $embedded_acc = $this->get_embedded_account();
        $api_domain_id = $this->plugin->get_setting(Ext_Params::M_API_DOMAIN_ID);
        hd_debug_print("get_api_domain_id: $api_domain_id");
        if (is_null($api_domain_id) && !is_null($embedded_acc) && isset($embedded_acc->api_domain_id)) {
            $this->plugin->set_setting(Ext_Params::M_API_DOMAIN_ID, $embedded_acc->api_domain_id);
            $api_domain_id = $embedded_acc->api_domain_id;
            hd_debug_print("get_api_domain_id default: $api_domain_id");
        }

        $api_domains = $this->get_api_domains();
        return !empty($api_domain_id) && isset($api_domains[$api_domain_id]) ? $api_domain_id : key($api_domains);
    }

    /**
     * @param $api_domain_id
     */
    public function set_api_domain_id($api_domain_id)
    {
        $this->plugin->set_setting(Ext_Params::M_API_DOMAIN_ID, $api_domain_id);
    }

    /**
     * @param string &$used_list
     * @return array $all_channels
     */
    public function get_channel_list(&$used_list)
    {
        $channels_list_name = $this->plugin->get_setting(PARAM_CHANNELS_LIST_NAME);
        if (empty($channels_list_name)) {
            $used_list = sprintf('%s_channel_list.xml', $this->plugin_info['app_type_name']);
        } else {
            $used_list = $channels_list_name;
        }

        $channels_source = $this->plugin->get_setting(PARAM_CHANNELS_SOURCE, 1);

        switch ($channels_source) {
            case 1: // folder
                hd_debug_print("Channels source: folder");
                $channels_list_path = smb_tree::get_folder_info($this->plugin->get_setting(PARAM_CHANNELS_LIST_PATH, get_install_path()));
                break;
            case 2: // url
                hd_debug_print("Channels source: url");
                $channels_list_path = get_install_path();
                break;
            case 3: // direct url
                hd_debug_print("Channels source: direct url");
                $channels_list_path = get_install_path();
                break;
            default:
                return array();
        }

        hd_debug_print("Channels list search path: $channels_list_path");

        $all_channels = array();
        $list = glob_dir($channels_list_path, '/\.xml$/i');
        foreach ($list as $filename) {
            $filename = basename($filename);
            if ($filename !== 'dune_plugin.xml') {
                hd_debug_print("Found channels list: $filename");
                $all_channels[$filename] = $filename;
            }
        }

        if (empty($all_channels)) {
            hd_debug_print("No channels list found in selected location: " . $channels_list_path);
            return $all_channels;
        }

        if (!in_array($used_list, $all_channels)) {
            $used_list = (string)reset($all_channels);
        }

        hd_debug_print("Used channels list: $used_list");
        return $all_channels;
    }

    /**
     * @return int
     */
    public function get_tv_list_idx()
    {
        $playlist_idx = $this->plugin->get_setting(PARAM_PLAYLIST_IDX);
        return $playlist_idx === null ? $this->get_feature(Plugin_Constants::PLAYLIST_TEMPLATE_INDEX) : $playlist_idx;
    }

    /**
     * VOD is supported by the provider and can be used (data required for VOD are set)
     *
     * @return bool
     */
    public function is_vod_enabled()
    {
        return $this->get_feature(Plugin_Constants::VOD_ENGINE) !== "None";
    }

    /**
     * VOD uses the account access data (otherwise VOD has its own access data checked by is_vod_enabled())
     *
     * @return bool
     */
    public function is_vod_account_required()
    {
        return true;
    }

    /**
     * The dialog that asks the one-time code of the media library
     *
     * @param array|null $post_action run when the code is accepted
     * @return array|null null - the media library does not need the code
     */
    public function get_vod_auth_action($post_action = null)
    {
        return null;
    }

    /**
     * Authorizes the media library by the one-time code
     *
     * @param string $code
     * @param string $error why the code is not accepted
     * @return bool
     */
    public function exchange_vod_code($code, &$error)
    {
        $error = TR::load('err_vod_not_available');
        return false;
    }

    /**
     * VOD only provider does not have tv playlist
     *
     * @return bool
     */
    public function is_vod_only()
    {
        $tv_lists_array = $this->get_feature(Plugin_Constants::PLAYLIST_TEMPLATES);
        return empty($tv_lists_array) && $this->get_feature(Plugin_Constants::VOD_ENGINE) !== "None";
    }

    /**
     * @return array
     */
    public function get_tv_list_names()
    {
        $tv_lists_array = $this->get_feature(Plugin_Constants::PLAYLIST_TEMPLATES);
        $tv_lists = array();
        foreach ($tv_lists_array as $list) {
            $tv_lists[] = $list[Plugin_Constants::PLAYLIST_NAME];
        }
        return $tv_lists;
    }

    /**
     * @return array
     */
    public function get_current_tv_template()
    {
        $tv_lists_array = $this->get_feature(Plugin_Constants::PLAYLIST_TEMPLATES);
        $current_idx = $this->get_tv_list_idx();
        return isset($tv_lists_array[$current_idx]) ? $tv_lists_array[$current_idx] : array();
    }

    /**
     * @return int
     */
    public function get_vod_list_idx()
    {
        $vod_idx = $this->plugin->get_setting(PARAM_VOD_IDX);
        return empty($vod_idx) ? 0 : $vod_idx;
    }

    /**
     * @return array
     */
    public function get_current_vod_template()
    {
        $current_idx = $this->get_vod_list_idx();
        $vod_templates = $this->get_feature(Plugin_Constants::VOD_TEMPLATES);
        return isset($vod_templates[$current_idx]) ? $vod_templates[$current_idx] : array();
    }

    /**
     * @param int &$current_idx
     * @return array
     */
    public function get_vod_list_names(&$current_idx)
    {
        $vod_lists_array = $this->get_feature(Plugin_Constants::VOD_TEMPLATES);
        $current_idx = $this->get_vod_list_idx();
        $vod_lists = array();
        foreach ($vod_lists_array as $list) {
            $vod_lists[] = $list[Plugin_Constants::PLAYLIST_NAME];
        }
        return $vod_lists;
    }

    /**
     * @param Channel $a
     * @param Channel $b
     * @return int
     */
    public static function sort_channels_cb($a, $b)
    {
        // Sort by channel numbers.
        return strnatcasecmp($a->get_number(), $b->get_number());
    }

    /**
     * The state of the opened movie list (pages, counters). The catalog reads the first pages of the lists
     * while a list can be opened over it, see set_list_state()
     *
     * @return array
     */
    public function get_list_state()
    {
        return array($this->is_entered, $this->pages, $this->movie_counter, $this->search_movie_ids);
    }

    /**
     * @param array $state from get_list_state()
     * @return void
     */
    public function set_list_state($state)
    {
        list($this->is_entered, $this->pages, $this->movie_counter, $this->search_movie_ids) = $state;
    }

    /**
     * Movies in one page of the M3U VOD
     *
     * @param int $size
     * @return int the previous size
     */
    public function set_m3u_page_size($size)
    {
        $previous = $this->m3u_page_size;
        $this->m3u_page_size = $size;
        return $previous;
    }

    /**
     * The M3U parser is shared with the TV playlist: the VOD playlist is set again after a reload of the channels
     *
     * @return void
     */
    protected function select_vod_m3u()
    {
        if (!empty($this->vod_m3u_file)) {
            $this->plugin->get_m3u_parser()->setupParser($this->vod_m3u_file);
        }
    }

    public function try_reset_pages()
    {
        if ($this->is_entered) {
            $this->is_entered = false;
            $this->pages = array();
            $this->search_movie_ids = array();
        }
    }

    /**
     * @param bool $keep_pages keep the page indexes, the first page was already fetched
     * @return void
     */
    public function reset_movie_counter($keep_pages = false)
    {
        $this->is_entered = !$keep_pages;
        $this->movie_counter = array();
    }

    /**
     * Runs the search before its folder is opened, to know whether there is only
     * one movie to show. The result is kept for the movie list so the search
     * is not executed twice.
     *
     * @param string $keyword plain string or json encoded array, see getSearchResults()
     * @return Short_Movie[]
     */
    public function prefetchSearchList($keyword)
    {
        $this->reset_movie_counter();
        $this->try_reset_pages();
        $movies = $this->getSearchResults($keyword);
        $this->prefetched_search = array($keyword, $movies);

        return $movies;
    }

    /**
     * Next page of the search. The keyword can be a json encoded array (external search):
     * the results of the search by 'title' and by 'original_title' are merged.
     * Movies already returned since the search start are skipped.
     *
     * @param string $keyword
     * @return Short_Movie[]
     */
    public function getSearchResults($keyword)
    {
        $keywords = self::decode_search_keywords($keyword);
        do {
            $movies = array();
            $fetched = false;
            foreach ($keywords as $search) {
                foreach ($this->getSearchList($search) as $movie) {
                    $fetched = true;
                    if (isset($this->search_movie_ids[$movie->id])) continue;

                    $this->search_movie_ids[$movie->id] = true;
                    $movies[] = $movie;
                }
            }
            // a page of duplicates only, the next page can have new movies
        } while (empty($movies) && $fetched);

        return $movies;
    }

    /**
     * Search strings to try: a plain string as is, or 'title' and 'original_title'
     * of a json encoded array
     *
     * @param string $keyword
     * @return string[]
     */
    public static function decode_search_keywords($keyword)
    {
        $data = json_decode($keyword, true);
        if (!is_array($data)) {
            return array($keyword);
        }

        $keywords = array();
        foreach (array('title', 'original_title') as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                $value = trim((string)$data[$key]);
                if ($value !== '' && !in_array($value, $keywords, true)) {
                    $keywords[] = $value;
                }
            }
        }

        return $keywords;
    }

    /**
     * Returns the prefetched search result once
     *
     * @param string $keyword
     * @return Short_Movie[]|null
     */
    public function takePrefetchedSearchList($keyword)
    {
        if (!$this->hasPrefetchedSearchList($keyword)) {
            return null;
        }

        $movies = $this->prefetched_search[1];
        $this->prefetched_search = null;
        return $movies;
    }

    /**
     * @param string $keyword
     * @return bool
     */
    public function hasPrefetchedSearchList($keyword)
    {
        return !is_null($this->prefetched_search) && $this->prefetched_search[0] === $keyword;
    }

    /**
     * Guard of the search without pagination. The movie list requests the next page
     * until an empty list is returned, so only the first request runs the search.
     *
     * @param string $keyword
     * @return bool true if the search was already done
     */
    protected function is_search_done($keyword)
    {
        return $this->get_next_page("search_$keyword") > 1;
    }

    /**
     * @param mixed $key
     * @return integer
     */
    public function get_movie_counter($key)
    {
        if (!array_key_exists($key, $this->movie_counter)) {
            $this->movie_counter[$key] = 0;
        }

        return $this->movie_counter[$key];
    }

    /**
     * @param string $key
     * @param int $val
     */
    public function add_movie_counter($key, $val)
    {
        // repeated count data
        if (!array_key_exists($key, $this->movie_counter)) {
            $this->movie_counter[$key] = 0;
        }

        $this->movie_counter[$key] += $val;
    }

    /**
     * @param string $page_id
     * @param int $increment
     * @return int
     */
    public function get_next_page($page_id, $increment = 1)
    {
        if (!array_key_exists($page_id, $this->pages)) {
            $this->pages[$page_id] = 0;
        }

        if ($this->pages[$page_id] !== -1) {
            $this->pages[$page_id] += $increment;
        }

        hd_debug_print("get_next_page page_id: $page_id next_idx: {$this->pages[$page_id]}", true);
        return $this->pages[$page_id];
    }

    /**
     * @param string $page_id
     * @param int $value
     */
    public function set_next_page($page_id, $value)
    {
        hd_debug_print("set_next_page page_id: $page_id idx: $value", true);
        $this->pages[$page_id] = $value;
    }

    /**
     * @param string $page_id
     * @return int
     */
    public function get_current_page($page_id)
    {
        $current_idx = array_key_exists($page_id, $this->pages) ? $this->pages[$page_id] : 0;
        hd_debug_print("get_current_page page_id: $page_id current_idx: $current_idx", true);
        return $current_idx;
    }

    /**
     * @param string $name
     * @return mixed|null
     */
    public function get_filter($name)
    {
        return isset($this->filters[$name]) ? $this->filters[$name] : null;
    }

    /**
     * @param array $filters
     */
    public function set_filter_types($filters)
    {
        $this->filters = $filters;
    }

    /**
     * Category list modes the user can switch between from the category list popup menu
     * (mode id => caption). Empty if the VOD has a single category list.
     *
     * @return array
     */
    public function get_category_modes()
    {
        return array();
    }

    /**
     * @return string
     */
    public function get_category_mode()
    {
        return '';
    }

    /**
     * Select the category list mode, the categories are rebuilt on the next fetchVodCategories
     *
     * @param string $mode
     * @return void
     */
    public function set_category_mode($mode)
    {
    }

    /**
     * @return string
     */
    public function get_last_error()
    {
        return $this->last_error;
    }

    /**
     * @param string $error
     */
    public function set_last_error($error)
    {
        $this->last_error .= $error . PHP_EOL;
    }

    public function clear_last_error()
    {
        $this->last_error = '';
    }

    /**
     * @param Starnet_Vod_Filter_Screen $parent
     * @param string $user_filter
     * @return array|null
     */
    public function AddFilterUI($parent, $user_filter)
    {
        $vod_filters = $this->get_feature(Plugin_Constants::VOD_FILTERS);
        if (empty($vod_filters)) {
            return null;
        }

        hd_debug_print("used filter: $user_filter", true);
        $added = false;
        $filter_items = HD::get_data_items(Starnet_Vod_Filter_Screen::VOD_FILTER_LIST);
        hd_debug_print("user filters: " . json_format_unescaped($filter_items), true);
        $initial = array_search($user_filter, $filter_items);
        hd_debug_print("user filter idx: " . ($initial !== false ? $initial: -1), true);

        $defs = array();
        Control_Factory::add_vgap($defs, 20);

        foreach ($vod_filters as $name) {
            $filter = $this->get_filter($name);
            hd_debug_print("filter: $name : " . json_encode($filter), true);
            if ($filter === null) {
                hd_debug_print("no filters with '$name'");
                continue;
            }

            // fill get value from already set user filter
            $user_value = null;
            if (!empty($user_filter)) {
                foreach (explode(",", $user_filter) as $pair) {
                    if (strpos($pair, $name . ":") === 0 && strlen($pair) > strlen($name) + 1) {
                        $user_value = substr($pair, strlen($name) + 1);
                        break;
                    }
                }
            }

            if (isset($filter['text'])) {
                $initial_value = isset($user_value) ? $user_value : '';
                Control_Factory::add_text_field($defs, $parent, $name, $filter['title'],
                    $initial_value, true, false, false, false);
                Control_Factory::add_vgap($defs, 20);
                $added = true;
            }

            if (!empty($filter['values'])) {
                $idx = -1;
                if (isset($user_value)) {
                    $idx = array_search($user_value, $filter['values']);
                    if ($idx === false) {
                        $idx = -1;
                    }
                }

                Control_Factory::add_combobox($defs, $parent, $name, $filter['title'], $idx, $filter['values']);
                Control_Factory::add_vgap($defs, 20);
                $added = true;
            }
        }

        if (!$added) {
            return null;
        }

        Control_Factory::add_close_dialog_and_apply_button($defs, $parent, ACTION_RUN_FILTER, TR::t('ok'), 300, array(ACTION_ITEMS_EDIT => $initial));
        Control_Factory::add_close_dialog_button($defs, TR::t('cancel'), 300);
        Control_Factory::add_vgap($defs, 10);
        return Action_Factory::show_dialog(TR::t('filter'), $defs, true);
    }

    /**
     * @param Object $user_input
     * @return string
     */
    public function CompileSaveFilterItem($user_input)
    {
        hd_debug_print(null, true);
        dump_input_handler($user_input);

        $vod_filters = $this->get_feature(Plugin_Constants::VOD_FILTERS);
        if (empty($vod_filters)) {
            return '';
        }

        $compiled_string = "";
        foreach ($vod_filters as $name) {
            $filter = $this->get_filter($name);
            if ($filter === null) continue;

            $add_text = '';
            if (isset($filter['text']) && !empty($user_input->{$name})) {
                $add_text = $user_input->{$name};
            } else if ((int)$user_input->{$name} !== -1){
                $add_text = $filter['values'][$user_input->{$name}];
            }

            if (empty($add_text)) {
                continue;
            }

            if (!empty($compiled_string)) {
                $compiled_string .= ",";
            }

            $compiled_string .= $name . ":" . $add_text;
        }

        return $compiled_string;
    }

    /**
     * @param array &$defs
     */
    public function AddSubscriptionUI(&$defs)
    {
        Control_Factory::add_label($defs, TR::t('balance'), TR::t('balance_not_support'));
    }

    /**
     * Generate url from template with macros substitution
     * Make url ts wrapped
     * @param Channel $channel
     * @param int $archive_ts
     * @param bool $clean
     * @return string
     * @throws Exception
     */
    public function GenerateStreamUrl(Channel $channel, $archive_ts, $clean = false)
    {
        $now = time();
        $is_archive = (int)$archive_ts > 0;
        $stream_type = $this->get_format();
        $ext_params = $channel->get_ext_params();
        $channel_id = $channel->get_channel_id();
        if (!isset($ext_params[Ext_Params::M_SCHEME])) {
            // playlist is not loaded, some providers need nothing else from it
            $ext_params[Ext_Params::M_SCHEME] = 'http';
        }
        $ext_params[Plugin_Constants::CGI_BIN] = get_plugin_cgi_url();
        $ext_params[Plugin_Constants::CHANNEL_ID] = $channel_id;
        $ext_params[Stream_Params::CU_START] = $archive_ts;
        $ext_params[Stream_Params::CU_NOW] = $now;
        $ext_params[Stream_Params::CU_OFFSET] = $now - $archive_ts;
        $ext_params[Stream_Params::CU_STOP] = $archive_ts + $this->get_stream_parameter($stream_type, Stream_Params::CU_DURATION);
        $ext_params[Stream_Params::CU_DURATION] = $this->get_stream_parameter($stream_type, Stream_Params::CU_DURATION);
        $ext_params[Stream_Params::CU_DURMIN] = $this->get_stream_parameter($stream_type, Stream_Params::CU_DURATION) / 60;

        $replaces = array(
            Plugin_Constants::CGI_BIN    => Plugin_Macros::CGI_BIN,
            Plugin_Constants::CHANNEL_ID => Plugin_Macros::ID,
            Stream_Params::CU_START      => Plugin_Macros::START,
            Stream_Params::CU_NOW        => Plugin_Macros::NOW,
            Stream_Params::CU_DURATION   => Plugin_Macros::DURATION,
            Stream_Params::CU_DURMIN     => Plugin_Macros::DURMIN,
            Stream_Params::CU_STOP       => Plugin_Macros::STOP,
            Stream_Params::CU_OFFSET     => Plugin_Macros::OFFSET,
            Ext_Params::M_SCHEME         => Plugin_Macros::SCHEME,
            Ext_Params::M_DOMAIN         => Plugin_Macros::DOMAIN,
            Ext_Params::M_PORT           => Plugin_Macros::PORT,
            Ext_Params::M_TOKEN          => Plugin_Macros::TOKEN,
            Ext_Params::M_INT_ID         => Plugin_Macros::INT_ID,
            Ext_Params::M_HOST           => Plugin_Macros::HOST,
            Ext_Params::M_VAR1           => Plugin_Macros::VAR1,
            Ext_Params::M_VAR2           => Plugin_Macros::VAR2,
            Ext_Params::M_VAR3           => Plugin_Macros::VAR3,
        );
        $m3u_replaces = array(
            catchup_params::CU_START       => Plugin_Macros::START,
            catchup_params::CU_UTC         => Plugin_Macros::START,
            catchup_params::CU_CURRENT_UTC => Plugin_Macros::NOW,
            catchup_params::CU_TIMESTAMP   => Plugin_Macros::NOW,
            catchup_params::CU_END         => Plugin_Macros::NOW,
            catchup_params::CU_UTCEND      => Plugin_Macros::NOW,
            catchup_params::CU_OFFSET      => Plugin_Macros::OFFSET,
            catchup_params::CU_DURATION    => Plugin_Macros::DURATION,
            catchup_params::CU_DURMIN      => Plugin_Macros::DURMIN,
        );

        $channel_custom_url = $channel->get_custom_url();
        $channel_custom_arc_url = $channel->get_custom_archive_template();
        if (empty($channel_custom_url)) {
            // url template, live or archive
            $live_url = $this->get_stream_parameter($stream_type, Stream_Params::URL_TEMPLATE);

            if (empty($channel_custom_arc_url)) {
                // global url archive template
                $archive_url = $this->get_stream_parameter($stream_type, Stream_Params::URL_ARC_TEMPLATE);
            } else {
                // custom archive url template
                $archive_url = $channel_custom_arc_url;
            }
        } else {
            // custom url
            $live_url = $channel_custom_url;

            if (empty($channel_custom_arc_url)) {
                // global custom url archive template
                $archive_url = $this->get_stream_parameter($stream_type, Stream_Params::URL_CUSTOM_ARC_TEMPLATE);
            } else {
                // custom url archive or template
                $archive_url = $channel_custom_arc_url;
            }
        }

        if ($is_archive) {
            // replace macros to live url
            $cu_source = isset($ext_params[Stream_Params::CU_SOURCE]) ? $ext_params[Stream_Params::CU_SOURCE] : "";
            $play_template_url = str_replace(
                array(Plugin_Macros::LIVE_URL, Plugin_Macros::CH_CATCHUP),
                array($live_url, $cu_source),
                $archive_url);
            $custom_stream_type = $channel->get_custom_archive_url_type();
            foreach ($m3u_replaces as $key => $value) {
                $play_template_url = str_replace($key, $value, $play_template_url);
            }
        } else {
            $play_template_url = $live_url;
            $custom_stream_type = $channel->get_custom_url_type();
        }

        // replace all macros
        hd_debug_print("Replace stream template in url: $play_template_url", true);
        foreach ($replaces as $key => $value) {
            if (isset($ext_params[$key])) {
                $play_template_url = str_replace($value, $ext_params[$key], $play_template_url);
            }
        }

        $play_template_url = $this->replace_account_vars($play_template_url);

        foreach ($replaces as $value) {
            if (strpos($play_template_url, $value) !== false) {
                throw new Exception("Template $value not replaced. Url not generated.");
            }
        }

        if ($clean) {
            return $play_template_url;
        }

        $url = $this->UpdateDuneParams($play_template_url, $custom_stream_type);
        return HD::make_ts($url, $stream_type === Plugin_Constants::MPEG);
    }

    /**
     * Get information from the account
     * @param bool $force default false, force downloading playlist even it already cached
     * @return bool | object | string[] information collected and status valid otherwise - false
     */
    public function GetAccountInfo($force = false)
    {
        hd_debug_print("Collect information from account: " . var_export($force, true));

        $parse_pattern = $this->get_tv_parse_pattern();
        if (empty($parse_pattern))
            return false;

        if (isset($this->account_data) && !$force) {
            return $this->account_data;
        }

        unset($this->account_data);

        $this->ClearPlaylistCache(true);
        $this->plugin->get_m3u_parser()->setupParser($this->FetchM3U(true));
        foreach ($this->get_tv_m3u_entries() as $entry) {
            /** @var array $m */
            if (preg_match($parse_pattern, $entry->getPath(), $m)) {
                $this->account_data = $m;
                return $this->account_data;
            }
        }

        return false;
    }

    /**
     * Collect information from m3u8 playlist
     * @return array
     */
    public function GetPlaylistStreamsInfo()
    {
        hd_debug_print(null, true);
        $pl_entries = array();

        $parse_pattern = $this->get_tv_parse_pattern();
        if (empty($parse_pattern)) {
            hd_debug_print("Empty tv parsing pattern!");
        }

        $template = $this->get_current_tv_template();
        $tag_id = isset($template[Plugin_Constants::TAG_ID_MATCH]) ? $template[Plugin_Constants::TAG_ID_MATCH] : '';
        if (!empty($tag_id)) {
            hd_debug_print("ID matching tag: $tag_id");
        }

        $this->plugin->get_m3u_parser()->setupParser($this->FetchM3U(true));
        $m3u_entries = $this->get_tv_m3u_entries();
        $total = count($m3u_entries);
        hd_debug_print("Parsing $total playlist entries");

        $mapped = 0;
        foreach ($m3u_entries as $entry) {
            if (!empty($tag_id)) {
                // special case for name, otherwise take ID from selected tag
                $id = ($tag_id === 'name') ? $entry->getEntryTitle() : $entry->getEntryAttribute($tag_id);
                if (empty($id)) {
                    hd_debug_print("Unable to map ID by $tag_id for entry with url: " . $entry->getPath());
                    continue;
                }
            }

            // http://some_domain/some_token/index.m3u8
            /** @var array $m */
            if (!empty($parse_pattern) && preg_match($parse_pattern, $entry->getPath(), $m)) {
                $id = !empty($tag_id) ? $id : $m['id'];
                $pl_entries[$id] = $m;
                $mapped++;
            } else {
                // threat as custom url
                $id = hash('crc32', $entry->getPath());
                $pl_entries[$id] = array();
            }

            $catchup = $entry->getCatchupSource();
            if (!empty($catchup)) {
                $pl_entries[$id][Stream_Params::CU_SOURCE] = $catchup;
            }

            $tvg_id = $entry->getEntryAttribute('tvg-id');
            if (!empty($tvg_id)) {
                $pl_entries[$id][Stream_Params::TVG_ID] = $tvg_id;
            }
        }

        hd_debug_print("Total entries:" . count($pl_entries) . ", mapped to ID $mapped");

        return $pl_entries;
    }

    /**
     * @param bool $is_tv
     * @return string
     */
    protected function get_cached_playlist_name($is_tv)
    {
        if ($is_tv) {
            $tmp_file = get_temp_path($this->get_tv_list_idx() . "_playlist_tv.m3u8");
        } else {
            $tmp_file = get_temp_path($this->get_vod_list_idx() . "_playlist_vod.m3u8");
        }

        return $tmp_file;
    }

    /**
     * Clear downloaded playlist
     * @param bool $is_tv
     * @return void
     */
    public function ClearPlaylistCache($is_tv)
    {
        $tmp_file = $this->get_cached_playlist_name($is_tv);
        hd_debug_print($tmp_file, true);
        safe_unlink($tmp_file);

        if ($is_tv) {
            unset($this->tv_m3u_entries);
        } else {
            unset($this->vod_m3u_indexes);
            $vod_cache = self::get_vod_cache_file();
            safe_unlink($vod_cache);
        }
    }

    /**
     * Clear downloaded playlist
     * @return void
     */
    public function ClearChannelsCache()
    {
        $name = $this->plugin->get_setting(PARAM_CHANNELS_LIST_NAME);
        if (empty($name)) {
            return;
        }

        $tmp_file = get_temp_path($name);
        hd_debug_print($tmp_file);
        safe_unlink($tmp_file);
    }

    protected static function get_vod_cache_file()
    {
        return get_temp_path("playlist_vod.json");
    }

    /**
     * @param array &$category_list
     * @param array &$category_index
     * @return bool
     */
    public function fetchVodCategories(&$category_list, &$category_index)
    {
        $this->perf->reset('start');

        $category_list = array();
        $category_index = array();

        $this->vod_m3u_file = $this->FetchM3U(false);
        $this->plugin->get_m3u_parser()->setupParser($this->vod_m3u_file);

        $this->vod_m3u_indexes = $this->plugin->get_m3u_parser()->indexFile();
        $all_indexes = array();
        foreach ($this->vod_m3u_indexes as $index_array) {
            foreach ($index_array as $element) {
                $all_indexes[] = $element;
            }
        }
        sort($all_indexes);
        $this->vod_m3u_indexes[Vod_Category::FLAG_ALL_MOVIES] = $all_indexes;

        // all movies
        $count = count($all_indexes);
        $category = new Vod_Category(Vod_Category::FLAG_ALL_MOVIES, "Все фильмы ($count)");
        $category_list[] = $category;
        $category_index[Vod_Category::FLAG_ALL_MOVIES] = $category;

        foreach ($this->vod_m3u_indexes as $group => $indexes) {
            if ($group === Vod_Category::FLAG_ALL_MOVIES) continue;

            $count = count($indexes);
            $cat = new Vod_Category($group, "$group ($count)");
            $category_list[] = $cat;
            $category_index[$group] = $cat;
        }

        $this->perf->setLabel('end');
        $report = $this->perf->getFullReport();
        hd_debug_print("Categories read: " . count($category_list));
        hd_debug_print("Fetch categories time: {$report[Perf_Collector::TIME]} sec");
        hd_debug_print("Memory usage: {$report[Perf_Collector::MEMORY_USAGE_KB]} kb");
        hd_debug_print_separator();

        return true;
    }

    /**
     * @param string $keyword
     * @return array
     */
    public function getSearchList($keyword)
    {
        // pagination is not used, only the first request runs the search
        if ($this->is_search_done($keyword)) {
            return array();
        }

        hd_debug_print($keyword);

        $this->perf->reset('start');
        $this->select_vod_m3u();

        $vod_pattern = $this->get_vod_parse_title_pattern();
        $movies = array();
        $keyword = utf8_encode(mb_strtolower($keyword, 'UTF-8'));

        foreach ($this->vod_m3u_indexes[Vod_Category::FLAG_ALL_MOVIES] as $index) {
            $title = $this->plugin->get_m3u_parser()->getTitleByIdx($index);
            if (empty($title)) continue;

            $search_in = utf8_encode(mb_strtolower($title, 'UTF-8'));
            if (strpos($search_in, $keyword) === false) continue;

            /** @var array $m */
            if (!empty($vod_pattern) && preg_match($vod_pattern, $title, $m)) {
                $title = isset($m['title']) ? self::trim_title($m['title']) : $title;
            }

            $entry = $this->plugin->get_m3u_parser()->getEntryByIdx($index);
            if ($entry === null) continue;

            $poster_url = $entry->getEntryAttribute('tvg-logo');
            hd_debug_print("Found at $index movie '$title', poster url: '$poster_url'");
            $movies[] = new Short_Movie($index, $title, $poster_url);
        }

        $this->perf->setLabel('end');
        $report = $this->perf->getFullReport();

        hd_debug_print("Movies found: " . count($movies));
        hd_debug_print("Search time: {$report[Perf_Collector::TIME]} sec");

        return $movies;
    }

    /**
     * @param string $query_id
     * @return array
     */
    public function getFilterList($query_id)
    {
        return array();
    }

    /**
     * @param string $query_id
     * @return array
     */
    public function getMovieList($query_id)
    {
        hd_debug_print($query_id);
        $movies = array();

        // categories have no genres: query id is the category itself, category names can contain '_'
        $category_id = $query_id;

        $current_offset = $this->get_current_page($query_id);
        if (!isset($this->vod_m3u_indexes[$category_id])) {
            hd_debug_print("Unknown category: $category_id");
            return $movies;
        }
        $indexes = $this->vod_m3u_indexes[$category_id];
        $this->select_vod_m3u();

        $vod_pattern = $this->get_vod_parse_title_pattern();
        $max = count($indexes);
        $ubound = min($max, $current_offset + $this->m3u_page_size);
        hd_debug_print("Read from: $current_offset to $ubound");

        $pos = $current_offset;
        while($pos < $ubound) {
            $index = $indexes[$pos++];
            $entry = $this->plugin->get_m3u_parser()->getEntryByIdx($index);
            if ($entry === null || $entry->isM3U_Header()) continue;

            $title = $entry->getEntryTitle();
            /** @var array $m */
            if (!empty($vod_pattern) && preg_match($vod_pattern, $title, $m)) {
                $title = isset($m['title']) ? $m['title'] : $title;
            }
            $title = self::trim_title($title);

            $movies[] = new Short_Movie($index, $title, $entry->getEntryAttribute('tvg-logo'));
        }

        $this->get_next_page($query_id, $pos - $current_offset);

        return $movies;
    }

    /**
     * @param string $movie_id
     * @return Movie
     * @throws Exception
     */
    public function TryLoadMovie($movie_id)
    {
        hd_debug_print($movie_id);
        $movie = new Movie($movie_id, $this->plugin);

        $vod_pattern = $this->get_vod_parse_title_pattern();
        $this->select_vod_m3u();
        $entry = $this->plugin->get_m3u_parser()->getEntryByIdx($movie_id);
        if ($entry === null) {
            hd_debug_print("Movie not found");
        } else {
            $logo = $entry->getEntryAttribute('tvg-logo');
            $title = $entry->getEntryAttribute('tvg-name');
            if (empty($title)) {
                $title = $entry->getEntryTitle();
            }
            $title_orig = '';
            $country = '';
            $year = $entry->getEntryAttribute('year');
            $imdb = $entry->getEntryAttribute('rating');

            /** @var array $m */
            if (!empty($vod_pattern) && preg_match($vod_pattern, $title, $m)) {
                $title = isset($m['title']) && $m['title'] !== '' ? self::trim_title($m['title']) : $title;
                $title_orig = isset($m['title_orig']) ? self::trim_title($m['title_orig']) : $title_orig;
                $country = isset($m['country']) ? self::trim_title($m['country']) : $country;
                $year = empty($year) && isset($m['year']) ? $m['year'] : $year;
                // the editor names this group 'rating'
                if (empty($imdb)) {
                    if (isset($m['imdb']) && $m['imdb'] !== '') {
                        $imdb = self::trim_title($m['imdb']);
                    } else if (isset($m['rating']) && $m['rating'] !== '') {
                        $imdb = self::trim_title($m['rating']);
                    }
                }
                hd_debug_print("title: $title, country: $country, year: $year");
            }

            $category = '';
            foreach ($this->vod_m3u_indexes as $group => $indexes) {
                if ($group === Vod_Category::FLAG_ALL_MOVIES) continue;
                if (in_array($movie_id, $indexes)) {
                    $category = $group;
                    break;
                }
            }

            $movie->set_data(
                $title,
                $title_orig,
                '',
                $logo,
                '',
                $year,
                '',
                '',
                '',
                $category,
                $imdb,
                '',
                '',
                $country
            );

            $movie->add_series_data(new Movie_Series($movie_id, $title, $entry->getPath()));
        }

        return $movie;
    }

    /**
     * @param string $url
     * @return string
     */
    public function UpdateVodUrlParams($url)
    {
        $vod_template = $this->get_current_vod_template();
        $url_prefix = isset($vod_template[Plugin_Constants::URL_PREFIX]) ? $vod_template[Plugin_Constants::URL_PREFIX] : '';

        $url_prefix = str_replace(Plugin_Macros::CGI_BIN, get_plugin_cgi_url(), $url_prefix);
        if (!empty($url_prefix)) {
            $url = $url_prefix . $url;
        }

        $url_params = isset($vod_template[Plugin_Constants::URL_PARAMS]) ? $vod_template[Plugin_Constants::URL_PARAMS] : '';
        if ($url_params) {
            $url .= $url_params;
        }

        return $url;
    }

    /**
     * Make stream url for movie playback url that is not a stream url (playback_url_is_stream_url is false)
     *
     * @param string $playback_url
     * @return string
     */
    public function GetVodStreamUrl($playback_url)
    {
        return $playback_url;
    }

    /**
     * @param string $url
     * @param int $custom_type
     * @return string
     */
    public function UpdateDuneParams($url, $custom_type = '')
    {
        $type = empty($custom_type) ? $this->get_format() : $custom_type;

        $dune_params = $this->get_stream_parameter($type, Stream_Params::DUNE_PARAMS);
        if (!empty($dune_params)) {
            $buf_time = $this->plugin->get_setting(PARAM_BUFFERING_TIME, 1000);
            $dune_params = trim($dune_params, '|');
            $dune_params = str_replace(Plugin_Macros::BUFFERING, $buf_time, $dune_params);
            $url .= HD::DUNE_PARAMS_MAGIC . $dune_params;
        }

        return $url;
    }

    /**
     * @return string
     */
    public function get_format()
    {
        return $this->plugin->get_setting(PARAM_STREAM_FORMAT, Plugin_Constants::HLS);
    }

    /**
     * @param string $command
     * @param string $file
     * @param bool $decode
     * @param array $curl_opt
     * @return bool|object
     */
    public function execApiCommand($command, $file = null, $decode = true, $curl_opt = array())
    {
        hd_debug_print(null, true);
        hd_debug_print("execApiCommand: $command", true);

        $command_url = $this->replace_account_vars($command);
        if (isset($curl_opt[CURLOPT_CUSTOMREQUEST])) {
            $command_url .= $curl_opt[CURLOPT_CUSTOMREQUEST];
        }

        hd_debug_print("ApiCommandUrl: $command_url", true);

        $this->curl_wrapper->reset();
        $this->curl_wrapper->set_connect_timeout($this->plugin->get_setting(PARAM_CURL_CONNECT_TIMEOUT, DEF_CURL_CONNECT_TIMEOUT));
        $this->curl_wrapper->set_download_timeout($this->plugin->get_setting(PARAM_CURL_DOWNLOAD_TIMEOUT, DEF_CURL_DOWNLOAD_TIMEOUT));

        if (!empty($curl_opt[CURLOPT_HTTPHEADER])) {
            $this->curl_wrapper->set_send_headers($curl_opt[CURLOPT_HTTPHEADER]);
        }

        if (isset($curl_opt[CURLOPT_POST])) {
            $this->curl_wrapper->set_post($curl_opt[CURLOPT_POST]);
        }

        if (isset($curl_opt[CURLOPT_POSTFIELDS])) {
            $this->curl_wrapper->set_post_data($curl_opt[CURLOPT_POSTFIELDS]);
        }

        if (is_null($file)) {
            $response = $this->curl_wrapper->download_content($command_url);
        } else {
            $response = $this->curl_wrapper->download_file($command_url, $file);
        }

        if ($response === false) {
            hd_debug_print("Can't get response on request: " . $command_url);
            return false;
        }

        if (!is_null($file)) {
            return true;
        }

        if (!$decode) {
            return $response;
        }

        $data = Curl_Wrapper::decodeJsonResponse(false, $response);
        if ($data === false || $data === null) {
            hd_debug_print("Can't decode response on request: " . $command_url);
        }

        return $data;
    }

    ///////////////////////////////////////////////////////////////////////
    /// protected functions

    /**
     * @param string $query_id
     * @return array
     */
    protected function get_filter_params($query_id)
    {
        $filter_params = array();
        foreach (explode(",", $query_id) as $pair) {
            /** @var array $m */
            if (preg_match("/^(.+):(.+)$/", $pair, $m)) {
                $filter = $this->get_filter($m[1]);
                if ($filter !== null && !empty($filter['values'])) {
                    $item_idx = array_search($m[2], $filter['values']);
                    if ($item_idx !== false && $item_idx !== -1) {
                        $filter_params[$m[1]] = $item_idx;
                    }
                }
            }
        }
        return $filter_params;
    }

    /**
     * @param bool $is_tv
     * @param bool $force
     * @return string
     */
    protected function FetchM3U($is_tv, $force = false)
    {
        $type = $is_tv ? "TV" : "VOD";
        $m3u_file = $this->get_cached_playlist_name($is_tv);
        hd_debug_print($m3u_file, true);
        if ($force === false) {
            if (file_exists($m3u_file)) {
                $now = time();
                $mtime = filemtime($m3u_file);
                $cache_expired = $mtime + $this->plugin->get_setting(PARAM_PLAYLIST_CACHE_TIME, 1) * 3600;
                if ($cache_expired > $now) {
                    hd_debug_print("$type playlist cache not expired");
                } else {
                    hd_debug_print("$type playlist cache expired. Forcing reload");
                    $force = true;
                }
            } else {
                hd_debug_print("$type playlist not exist. Forcing reload");
                $force = true;
            }
        }

        if ($force !== false) {
            try {
                $url = $is_tv ? $this->GetPlaylistUrl() : $this->GetVodListUrl();
                if (empty($url)) {
                    hd_debug_print("$type playlist not defined");
                    throw new Exception('$type playlist not defined');
                }
                // one start asks for the playlist several times, do not wait for a dead server each time
                if ($is_tv && isset($this->tv_playlist_failed[$url])
                    && abs(time() - $this->tv_playlist_failed[$url]) < self::TV_PLAYLIST_RETRY_DELAY) {
                    hd_debug_print("$type playlist download has just failed, skipped");
                    return $m3u_file;
                }

                $curl = $this->setup_curl();
                if ($is_tv && (int)$this->plugin->get_setting(PARAM_CURL_DOWNLOAD_TIMEOUT, DEF_CURL_DOWNLOAD_TIMEOUT) === DEF_CURL_DOWNLOAD_TIMEOUT) {
                    // the plugin does not open until the playlist is loaded: do not wait the whole timeout for a silent server.
                    // a timeout changed by user in the settings is used as is
                    $curl->set_options(array(CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => self::TV_PLAYLIST_STALL_TIME));
                }
                $content = $curl->download_content($url);
                if ($content === false) {
                    if ($is_tv) {
                        $this->tv_playlist_failed[$url] = time();
                    }
                    hd_debug_print("CURL errno: {$curl->get_error_no()} ({$curl->get_error_desc()}); HTTP error: {$curl->get_http_code()};");
                    throw new Exception("Can't download playlist");
                }
                file_put_contents($m3u_file, $content);
            } catch (Exception $ex) {
                hd_debug_print("Unable to load $type playlist");
                print_backtrace_exception($ex);
            }
        }

        return $m3u_file;
    }

    /**
     * @return string
     */
    protected function GetPlaylistUrl()
    {
        hd_debug_print("Get playlist url for " . $this->get_tv_template_name());
        $template = $this->get_current_tv_template();
        $url = isset($template[Plugin_Constants::PL_TEMPLATE]) ? $template[Plugin_Constants::PL_TEMPLATE] : '';
        return $this->replace_account_vars($url);
    }

    /**
     * @return string
     */
    protected function GetVodListUrl()
    {
        return $this->replace_account_vars($this->get_vod_uri());
    }

    /**
     * @param string $url
     * @return string
     */
    public function replace_account_vars($url)
    {
        hd_debug_print(null, true);
        hd_debug_print("Replace account vars in url: $url", true);

        if (empty($url)) {
            hd_debug_print("Url to replace is empty", true);
            return $url;
        }

        if (strpos($url, Plugin_Macros::API_URL) !== false) {
            $api_url = $this->get_feature(Plugin_Constants::PROVIDER_API_URL);
            if (empty($api_url)) {
                hd_debug_print("Provider API url not set, but macro was used");
            } else {
                $url = str_replace(Plugin_Macros::API_URL, $api_url, $url);
            }
        }

        if (strpos($url, Plugin_Macros::DOMAIN_ID) !== false) {
            $domain = $this->get_domain_name();
            if (empty($domain)) {
                hd_debug_print("Domain ID not set, but macro was used");
            } else {
                $url = str_replace(Plugin_Macros::DOMAIN_ID, $domain, $url);
            }
        }

        if (strpos($url, Plugin_Macros::API_DOMAIN_ID) !== false) {
            $api_domain = $this->get_api_domain_name();
            if (empty($api_domain)) {
                hd_debug_print("API Domain ID not set, but macro was used");
            } else {
                $url = str_replace(Plugin_Macros::API_DOMAIN_ID, $api_domain, $url);
            }
        }

        if (strpos($url, Plugin_Macros::OTT_KEY) !== false) {
            $ott_key = $this->get_ott_key();
            if (empty($ott_key)) {
                hd_debug_print("OTT key not set, but macro was used");
            } else {
                $url = str_replace(Plugin_Macros::OTT_KEY, $ott_key, $url);
            }
        }

        if (strpos($url, Plugin_Macros::LOGIN) !== false) {
            $login = $this->get_login();
            if (empty($login)) {
                hd_debug_print("Login not set, but macro was used");
            } else {
                $url = str_replace(Plugin_Macros::LOGIN, $login, $url);
            }
        }

        if (strpos($url, Plugin_Macros::PASSWORD) !== false) {
            $password = $this->get_password();
            if (empty($password)) {
                hd_debug_print("Password not set, but macro was used");
            } else {
                $url = str_replace(Plugin_Macros::PASSWORD, $password, $url);
            }
        }

        if (strpos($url, Plugin_Macros::TOKEN) !== false) {
            $this->ensure_token_loaded();
            $token = $this->plugin->get_credentials(Ext_Params::M_TOKEN);
            if (empty($token)) {
                hd_debug_print("Token not set, but macro was used");
            } else {
                $url = str_replace(Plugin_Macros::TOKEN, $token, $url);
            }
        }

        if (strpos($url, Plugin_Macros::S_TOKEN) !== false) {
            $this->ensure_token_loaded();
            $s_token = $this->plugin->get_credentials(Ext_Params::M_S_TOKEN);
            if (empty($s_token)) {
                hd_debug_print("SToken not set, but macro was used");
            } else {
                $url = str_replace(Plugin_Macros::S_TOKEN, $s_token, $url);
            }
        }

        if (strpos($url, Plugin_Macros::SERVER) !== false) {
            $server = $this->get_server_name();
            if (empty($server)) {
                hd_debug_print("Server not set, but macro was used");
            } else {
                $url = str_replace(Plugin_Macros::SERVER, $server, $url);
            }
        }

        if (strpos($url, Plugin_Macros::SERVER_ID) !== false) {
            $server_id = $this->get_server_id();
            if (empty($server_id)) {
                hd_debug_print("Server ID not set, but macro was used");
            } else {
                $url = str_replace(Plugin_Macros::SERVER_ID, $server_id, $url);
            }
        }

        if (strpos($url, Plugin_Macros::QUALITY_ID) !== false) {
            $quality = $this->get_quality_id();
            if (empty($quality)) {
                hd_debug_print("Quality ID not set, but macro was used");
            } else {
                $url = str_replace(Plugin_Macros::QUALITY_ID, $quality, $url);
            }
        }

        if (strpos($url, Plugin_Macros::DEVICE_ID) !== false) {
            $device = $this->get_device_id();
            if (empty($device)) {
                hd_debug_print("Device ID not set, but macro was used");
            } else {
                $url = str_replace(Plugin_Macros::DEVICE_ID, $device, $url);
            }
        }

        if (strpos($url, Plugin_Macros::PROFILE_ID) !== false) {
            $profile = $this->get_profile_id();
            if (empty($profile)) {
                hd_debug_print("Profile ID not set, but macro was used");
            } else {
                $url = str_replace(Plugin_Macros::PROFILE_ID, $profile, $url);
            }
        }

        hd_debug_print("Result url: $url", true);

        return $url;
    }

    /**
     * @return bool
     */
    protected function ensure_token_loaded($force = false)
    {
        return true;
    }

    /**
     * @return string
     */
    public function get_tv_template_name()
    {
        $template = $this->get_current_tv_template();
        return isset($template[Plugin_Constants::PLAYLIST_NAME]) ? $template[Plugin_Constants::PLAYLIST_NAME] : $this->plugin_info['app_type_name'];
    }

    /**
     * @return string
     */
    protected function get_tv_parse_pattern()
    {
        $template = $this->get_current_tv_template();
        $parse_pattern = isset($template[Plugin_Constants::PARSE_REGEX]) ? $template[Plugin_Constants::PARSE_REGEX] : '';
        if (!empty($parse_pattern)) {
            hd_debug_print("Parse pattern $parse_pattern");
        }
        return $parse_pattern;
    }

    /**
     * @return string
     */
    public function get_vod_uri()
    {
        $vod_template = $this->get_current_vod_template();
        return isset($vod_template[Plugin_Constants::PL_TEMPLATE]) ? $vod_template[Plugin_Constants::PL_TEMPLATE] : '';
    }

    /**
     * @return string
     */
    public function get_vod_template_name()
    {
        $vod_template = $this->get_current_vod_template();
        return isset($vod_template[Plugin_Constants::PLAYLIST_NAME]) ? $vod_template[Plugin_Constants::PLAYLIST_NAME] : $this->plugin_info['app_type_name'];
    }

    /**
     * @return string
     */
    protected function get_vod_parse_title_pattern()
    {
        $vod_template = $this->get_current_vod_template();
        $vod_pattern = isset($vod_template[Plugin_Constants::PARSE_REGEX_TITLE]) ? $vod_template[Plugin_Constants::PARSE_REGEX_TITLE] : '';
        if (!empty($vod_pattern)) {
            hd_debug_print("vod pattern: $vod_pattern");
        }

        return $vod_pattern;
    }

    /**
     * Trims a title parsed by the vod pattern, playlists can have non-breaking spaces around the separators
     *
     * @param string $title
     * @return string
     */
    protected static function trim_title($title)
    {
        return trim(str_replace("\xC2\xA0", ' ', $title));
    }

    /**
     * @return bool
     */
    protected function load_vod_json_full($assoc = false)
    {
        $this->vod_items = false;
        $tmp_file = self::get_vod_cache_file();
        $need_load = true;
        if (file_exists($tmp_file)) {
            $mtime = filemtime($tmp_file);
            $diff = time() - $mtime;
            if ($diff > 3600) {
                hd_debug_print("Vod playlist cache expired " . ($diff - 3600) . " sec ago. Timestamp $mtime. Forcing reload");
                safe_unlink($tmp_file);
            } else {
                $need_load = false;
            }
        }

        if (!$need_load) {
            $this->vod_items = parse_json_file($tmp_file, $assoc);
        } else {
            $response = $this->execApiCommand($this->GetVodListUrl(), $tmp_file);
            if ($response === false) {
                $exception_msg = "Ошибка скачивания медиатеки!\n\n" . $this->curl_wrapper->get_raw_response_headers();
                HD::set_last_error("vod_last_error", $exception_msg);
                safe_unlink($tmp_file);
            } else {
                $this->vod_items = Curl_Wrapper::decodeJsonResponse(true, $tmp_file, $assoc);
                if ($this->vod_items === false) {
                    $exception_msg = "Ошибка декодирования данных медиатеки!\n\n";
                    HD::set_last_error("vod_last_error", $exception_msg);
                    if (file_exists($tmp_file)) {
                        safe_unlink($tmp_file . "_bad.json");
                        rename($tmp_file, $tmp_file . "_bad.json");
                    }
                }
            }
        }

        return $this->vod_items !== false;
    }
}
