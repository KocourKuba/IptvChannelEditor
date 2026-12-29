<?php
require_once 'lib/hashed_array.php';
require_once 'lib/default_group.php';
require_once 'lib/default_channel.php';
require_once 'lib/epg/default_epg_item.php';
require_once 'lib/perf_collector.php';


class Starnet_Tv implements User_Input_Handler
{
    const ID = 'tv';

    ///////////////////////////////////////////////////////////////////////

    /**
     * @var Starnet_Plugin
     */
    protected $plugin;

    /**
     * @var string
     */
    protected $playback_url_is_stream_url;

    /**
     * @template Channel
     * @var Hashed_Array<Channel>
     */
    protected $channels;

    /**
     * @template Group
     * @var Hashed_Array<Group>
     */
    protected $groups;

    /**
     * @template Group
     * @var Hashed_Array<string, Group>
     */
    protected $special_groups;

    /**
     * @var Perf_Collector
     */
    protected $perf;

    ///////////////////////////////////////////////////////////////////////

    /**
     * @param Starnet_Plugin $plugin
     */
    public function __construct(Starnet_Plugin $plugin)
    {
        $this->plugin = $plugin;
        $this->playback_url_is_stream_url = false;
        $this->perf = new Perf_Collector();

        User_Input_Handler_Registry::get_instance()->register_handler($this);
    }

    /**
     * @inheritDoc
     */
    public function get_handler_id()
    {
        return static::ID . '_handler';
    }

    /**
     * @return Hashed_Array<Channel>
     */
    public function get_channels()
    {
        return $this->channels;
    }

    ///////////////////////////////////////////////////////////////////////

    /**
     * @param string $channel_id
     * @return Channel|null
     */
    public function get_channel($channel_id)
    {
        $channels = $this->get_channels();
        if ($channels === null) {
            hd_debug_print("Channels no loaded");
            return null;
        }

        $channel = $this->channels->get($channel_id);

        if (is_null($channel)) {
            hd_debug_print("Unknown channel: $channel_id");
        }

        return $channel;
    }

    /**
     * Channel is present in the loaded channels list and enabled.
     * @param string $channel_id
     * @return bool
     */
    public function is_channel_visible($channel_id)
    {
        $channels = $this->get_channels();
        if (is_null($channels)) {
            return false;
        }

        $channel = $channels->get($channel_id);
        return !is_null($channel) && !$channel->is_disabled();
    }

    /**
     * @param Channel $channel
     */
    public function set_channel(Channel $channel)
    {
        $this->channels->set($channel->get_id(), $channel);
    }

    ///////////////////////////////////////////////////////////////////////

    /**
     * @template Group
     * @return  Hashed_Array<Group>
     */
    public function get_groups()
    {
        return $this->groups;
    }

    /**
     * @param string $group_id
     * @return Group|null
     */
    public function get_group($group_id)
    {
        if (is_null($this->groups)) {
            hd_debug_print("Playlist not loaded yet. Groups not available");
            return null;
        }

        return $this->groups->get($group_id);
    }

    /**
     * @return Hashed_Array
     */
    public function get_special_groups()
    {
        return $this->special_groups;
    }

    /**
     * @param string $id
     * @return Group
     */
    public function get_special_group($id)
    {
        if (!isset($this->special_groups)) {
            return null;
        }
        return $this->special_groups->get($id);
    }

    /**
     * @param mixed $id
     * @param Group $group
     */
    public function set_special_group($id, $group)
    {
        $this->special_groups->set($id, $group);
    }

    public function unload_channels()
    {
        hd_debug_print(null, true);
        unset($this->channels, $this->groups, $this->special_groups);
        $this->channels = null;
        $this->groups = null;
        $this->special_groups = null;
        // the account or the provider settings could be changed, the media library depends on them too
        $this->plugin->vod->clear_categories();
        $this->plugin->set_need_update_epfs();
    }

    /**
     * @return int
     */
    public function load_channels()
    {
        if (isset($this->channels)) {
            return 0;
        }

        $this->perf->reset('start');

        $pass_sex = $this->plugin->get_setting(PARAM_ADULT_PASSWORD, '0000');
        $enable_protected = !empty($pass_sex);

        $this->plugin->config->GetAccountInfo();
        $pl_entries = $this->plugin->config->GetPlaylistStreamsInfo();

        $this->plugin->init_epg_manager();
        $this->plugin->unload_favorites();
        $channels_list_path = '';
        try {
            $channels_list = '';
            $this->plugin->config->get_channel_list($channels_list);
            $source = $this->plugin->get_setting(PARAM_CHANNELS_SOURCE, 1);
            hd_debug_print("Load channels list using source: $source");
            switch ($source) {
                case 1:
                    $channels_list_path = smb_tree::get_folder_info($this->plugin->get_setting(PARAM_CHANNELS_LIST_PATH, get_install_path()));
                    $channels_list_path .= $channels_list;
                    hd_debug_print("load from: $channels_list_path");
                    break;
                case 2:
                    $url_path = $this->plugin->get_setting(PARAM_CHANNELS_URL);
                    if (empty($url_path)) {
                        $url_path = $this->plugin->config->plugin_info['app_channels_url_path'];
                    }

                    $url_path = get_slash_trailed_path($url_path) . $channels_list;
                    hd_debug_print("load folder link: $url_path");
                    break;
                case 3:
                    $url_path = $this->plugin->get_setting(PARAM_CHANNELS_DIRECT_URL);
                    if (empty($url_path)) {
                        if (!isset($this->plugin->config->plugin_info['app_direct_links'][$channels_list])) {
                            throw new Exception(__METHOD__ . ": Direct link not set!");
                        }
                        $url_path = $this->plugin->config->plugin_info['app_direct_links'][$channels_list];
                    }

                    hd_debug_print("load direct link: $url_path");
                    break;
            }

            if (!empty($url_path)) {
                try {
                    $channels_list_path = get_data_path(hash('crc32', $url_path));
                    $content = $this->plugin->config->setup_curl()->download_content($url_path);
                    if (empty($content)) {
                        // keep previously downloaded list as fallback
                        throw new Exception("Empty channels list downloaded from $url_path");
                    }
                    file_put_contents($channels_list_path, $content);
                } catch (Exception $ex) {
                    if (!file_exists($channels_list_path)) {
                        hd_debug_print("Can't fetch channel_list from $url_path");
                        print_backtrace_exception($ex);
                        return -1;
                    }
                    hd_debug_print("Can't fetch channel_list from $url_path, using cached copy: $channels_list_path");
                }
            }

            file_put_contents(get_temp_path("current_list.xml"), file_get_contents($channels_list_path));
            $xml = parse_xml_file($channels_list_path);
        } catch (Exception $ex) {
            hd_debug_print("Can't fetch channel_list $channels_list_path ");
            print_backtrace_exception($ex);
            return -1;
        }

        if ($xml->getName() !== 'tv_info') {
            $msg = "Error: unexpected node '" . $xml->getName() . "'. Expected: 'tv_info'";
            hd_debug_print($msg);
            $this->plugin->config->set_last_error($msg);
            return -1;
        }

        $max_support_ch_list_ver = $this->plugin->config->plugin_info['app_ch_list_version'];
        if ($max_support_ch_list_ver < (int)$xml->version_info->list_version) {
            $message = TR::load('warn_msg1');
            hd_debug_print($message);
            $this->plugin->config->set_last_error($message);
        }

        // All channels category
        $all_channels = new Default_Group(
            $this->plugin,
            ALL_CHANNEL_GROUP_ID,
            TR::load('plugin_all_channels'),
            Default_Group::ALL_CHANNEL_GROUP_ICON);

        // Favorites group
        $fav_group = new Default_Group(
            $this->plugin,
            FAVORITES_GROUP_ID,
            TR::load('plugin_favorites'),
            Default_Group::FAV_CHANNEL_GROUP_ICON);

        // History channels category
        $history_channels = new Default_Group(
            $this->plugin,
            HISTORY_GROUP_ID,
            TR::load('plugin_history'),
            Default_Group::HISTORY_GROUP_ICON);

        // Vod group
        $vod_group = new Default_Group(
            $this->plugin,
            VOD_GROUP_ID,
            TR::load(Default_Group::VOD_GROUP_CAPTION),
            Default_Group::VOD_GROUP_ICON);

        // read category
        $fav_category_id = FAVORITES_GROUP_ID;

        // build categories in correct order
        $this->groups = new Hashed_Array();

        foreach ($xml->tv_categories->children() as $xml_tv_category) {
            if ($xml_tv_category->getName() !== 'tv_category') {
                $error_string = __METHOD__ . ": Error: unexpected node '{$xml_tv_category->getName()}'. Expected: 'tv_category'";
                hd_debug_print($error_string);
                return -1;
            }

            if (isset($xml_tv_category->special_group)) {
                hd_debug_print("special group $xml_tv_category->special_group, icon: $xml_tv_category->icon_url");
                switch ((string)$xml_tv_category->special_group) {
                    case ALL_CHANNEL_GROUP_ID:
                        if (isset($xml_tv_category->icon_url)) {
                            $all_channels->set_icon_url((string)$xml_tv_category->icon_url);
                        }
                        break;
                    case FAVORITES_GROUP_ID:
                        $fav_category_id = (int)$xml_tv_category->id;
                        if (isset($xml_tv_category->icon_url)) {
                            $fav_group->set_icon_url((string)$xml_tv_category->icon_url);
                        }
                        break;
                    case HISTORY_GROUP_ID:
                        if (isset($xml_tv_category->icon_url)) {
                            $history_channels->set_icon_url((string)$xml_tv_category->icon_url);
                        }
                        break;
                    case VOD_GROUP_ID:
                        if (isset($xml_tv_category->icon_url)) {
                            $vod_group->set_icon_url((string)$xml_tv_category->icon_url);
                        }
                        break;
                }
            } else if (!isset($xml_tv_category->disabled)) {
                $group = new Default_Group(
                    $this->plugin,
                    (string)$xml_tv_category->id,
                    (string)$xml_tv_category->caption,
                    (string)$xml_tv_category->icon_url);

                $this->groups->set((string)$xml_tv_category->id, $group);
                hd_debug_print("Added category: $xml_tv_category->caption");
            }
        }

        $fav_channel_list_ids = $this->plugin->get_channels_list_favorites();
        $fav_channel_list_ids->clear();

        $fav_channel_ids = $this->plugin->get_favorites();
        $fav_cnt = $fav_channel_ids->size();

        // Read channels
        $this->channels = new Hashed_Array();
        $num = 0;
        foreach ($xml->tv_channels->children() as $xml_tv_channel) {
            if ($xml_tv_channel->getName() !== 'tv_channel') {
                hd_debug_print("Error: unexpected node '{$xml_tv_channel->getName()}'. Expected: 'tv_channel'");
                continue;
            }

            // ignore disabled channel
            if (isset($xml_tv_channel->disabled)) {
                hd_debug_print("Channel $xml_tv_channel->caption is disabled");
                continue;
            }

            // Read category id from channel
            if (!isset($xml_tv_channel->tv_category_id)) {
                hd_debug_print("Error: Category undefined for channel $xml_tv_channel->caption !");
                continue;
            }

            // read channel id and custom url if exist
            if (isset($xml_tv_channel->channel_id)) {
                $channel_id = (string)$xml_tv_channel->channel_id;
                $ext_params = isset($pl_entries[$channel_id]) ? $pl_entries[$channel_id] : array();
                // update stream url by channel ID
                $hash = $channel_id;
                $streaming_url = isset($xml_tv_channel->streaming_url) ? (string)$xml_tv_channel->streaming_url : '';
            } else {
                // custom url, no id, play as is set channel id as url hash
                $streaming_url = (string)$xml_tv_channel->streaming_url;
                $hash = $channel_id = hash('crc32', $streaming_url);
                $ext_params = array();
            }

            $streaming_url_type = (!empty($streaming_url) && isset($xml_tv_channel->custom_url_type)) ? (string)$xml_tv_channel->custom_url_type : '';

            // custom archive url or template
            $custom_archive_url = isset($xml_tv_channel->catchup_url_template) ? (string)$xml_tv_channel->catchup_url_template : '';
            $custom_arc_url_type = isset($xml_tv_channel->custom_arc_url_type) ? (string)$xml_tv_channel->custom_arc_url_type : '';

            $num++;
            $tv_category_id = (int)$xml_tv_channel->tv_category_id;
            if ($this->channels->has($hash)) {
                $channel = $this->channels->get($hash);
                if ($tv_category_id !== $fav_category_id) {
                    foreach ($channel->get_groups() as $group) {
                        if ($group->get_id() !== $fav_category_id) {
                            hd_debug_print("Channel $xml_tv_channel->caption ($channel_id) already exist in category: {$group->get_title()} ({$group->get_id()})");
                        }
                    }
                }
            } else {
                $icon_url = (string)$xml_tv_channel->icon_url;
                if (strpos($icon_url, 'plugin_file://') === 0) {
                    $icon_url = str_replace('plugin_file://', 'plugin_file://%' . get_plugin_name() . '%/', $icon_url);
                }
                $number = $num;

                // order is a priority of search in the xmltv source
                $epg_id = (string)$xml_tv_channel->epg_id;
                if ($epg_id === '') {
                    // channels lists before version 10
                    $epg_id = (string)$xml_tv_channel->tvg_id;
                }

                $epg_ids = array();
                if ($epg_id !== '') {
                    $epg_ids[Epg_Manager_Json::ID_EPG] = $epg_id;
                }
                $epg_ids[Epg_Manager_Json::ID_CHANNEL] = (string)$channel_id;
                $epg_ids[Epg_Manager_Json::ID_TITLE] = (string)$xml_tv_channel->caption;
                $epg_ids = array_unique($epg_ids);

                $protected = (int)$xml_tv_channel->protected && $enable_protected;
                $channel = new Default_Channel(
                    $hash,
                    $channel_id,
                    (string)$xml_tv_channel->caption,
                    $icon_url,
                    $streaming_url,
                    $custom_archive_url,
                    $streaming_url_type,
                    $custom_arc_url_type,
                    (int)$xml_tv_channel->archive,
                    $number,
                    $epg_ids,
                    $protected,
                    (int)$xml_tv_channel->timeshift_hours,
                    (int)$xml_tv_channel->timeshift_mins,
                    $ext_params
                );

                $this->channels->set($channel->get_id(), $channel);
            }

            // Link group and channel.
            if (($tv_category_id === $fav_category_id || isset($xml_tv_channel->favorite))) {
                // favorites category
                $fav_channel_list_ids->add_item($channel_id);
                if (!$fav_channel_ids->in_order($channel_id)) {
                    hd_debug_print("Added from channels list to favorites channel $hash ($xml_tv_channel->caption)");
                    $fav_channel_ids->add_item($channel_id);
                }
            } else if (!$this->groups->has($tv_category_id)) {
                // Category disabled or unknown
                hd_debug_print("Unknown category $tv_category_id");
            } else {
                $group = $this->groups->get($tv_category_id);
                if (is_null($group))
                    hd_debug_print("unknown group: $tv_category_id");
                $channel->add_group($group);
                $group->add_channel($channel);
            }
        }

        // Save only when the favorites were really loaded: with a missing or unparsable
        // favorites file $fav_cnt is 0 and rewriting it would drop the user's entries.
        // Channel list embedded favorites are re-added on every channels load anyway.
        if ($fav_cnt > 0 && $fav_cnt !== $fav_channel_ids->size()) {
            $this->plugin->save_favorites();
        }

        $this->special_groups = new Hashed_Array();
        $this->special_groups->set($fav_group->get_id(), $fav_group);
        $this->special_groups->set($history_channels->get_id(), $history_channels);
        $this->special_groups->set($all_channels->get_id(), $all_channels);
        $this->special_groups->set($vod_group->get_id(), $vod_group);

        if (empty($pl_entries)
            && $this->plugin->config->plugin_info['app_type_name'] !== 'custom'
            && $this->channels->size()) {
            $message = TR::load('warn_msg6');
            $this->plugin->config->set_last_error($message);
            hd_debug_print($message);
            $this->plugin->config->ClearPlaylistCache(true);
        }

        $this->perf->setLabel('end');
        $report = $this->perf->getFullReport();
        hd_debug_print("Loaded: channels: {$this->channels->size()}, groups: {$this->groups->size()}");
        hd_debug_print("Load time: {$report[Perf_Collector::TIME]} sec");
        hd_debug_print("Memory usage: {$report[Perf_Collector::MEMORY_USAGE_KB]} kb");
        hd_debug_print_separator();

        if ($this->plugin->get_setting(PARAM_EPG_CACHE_ENGINE) === ENGINE_XMLTV) {
            $this->plugin->run_bg_epg_indexing();
        }

        return 1;
    }

    /**
     * @return int
     */
    public function reload_channels()
    {
        hd_debug_print("Reload channels");
        $this->plugin->config->ClearPlaylistCache(true);
        $this->plugin->config->ClearChannelsCache();

        $this->unload_channels();
        return $this->load_channels();
    }

    /**
     * @param string $channel_id
     * @param int $archive_ts
     * @param string $protect_code
     * @return string
     */
    public function get_tv_playback_url($channel_id, $archive_ts, $protect_code)
    {
        hd_debug_print("channel: $channel_id archive_ts: $archive_ts, protect code: $protect_code");

        try {
            if ($this->load_channels() === -1) {
                throw new Exception("Channels not loaded!");
            }

            $pass_sex = ($this->plugin->get_setting(PARAM_ADULT_PASSWORD, '0000'));
            // get channel by hash
            $channel = $this->get_channel($channel_id);
            if ($channel === null) {
                throw new Exception("Undefined channel!");
            }

            if (!$channel->is_protected()) {
                $now = $channel->get_archive() > 0 ? time() : 0;
                $this->plugin->get_playback_points()->push_point($channel_id, ($archive_ts !== -1 ? $archive_ts : $now));
            } else if (!empty($pass_sex) && $protect_code !== $pass_sex) {
                throw new Exception("Wrong adult password");
            }

            // update url if play archive or different type of the stream
            $url = $this->plugin->config->GenerateStreamUrl($channel, $archive_ts);

            if ($this->plugin->get_bool_setting(PARAM_PER_CHANNELS_ZOOM)) {
                $zoom_preset = $this->plugin->get_channel_zoom($channel_id);
                if (!is_null($zoom_preset)) {
                    if (!is_android()) {
                        $zoom_preset = DuneVideoZoomPresets::normal;
                        hd_debug_print("zoom_preset: reset to normal $zoom_preset");
                    }

                    if ($zoom_preset !== DuneVideoZoomPresets::not_set) {
                        $url .= (strpos($url, HD::DUNE_PARAMS_MAGIC) === false ? HD::DUNE_PARAMS_MAGIC : ",");
                        $url .= "zoom:$zoom_preset";
                    }
                }
            }

            hd_debug_print($url);
        } catch (Exception $ex) {
            print_backtrace_exception($ex);
            $url = '';
        }

        return $url;
    }

    /**
     * @param MediaURL $media_url
     * @return array
     */
    public function get_tv_info(MediaURL $media_url)
    {
        hd_debug_print(null, true);
        hd_debug_print($media_url, true);

        if ($this->load_channels() === -1) {
            hd_debug_print("Channels not loaded!");
            return array();
        }

        $group_all = $this->get_special_group(ALL_CHANNEL_GROUP_ID);
        $ext_epg_enabled = $this->plugin->is_ext_epg_enabled();
        $show_all = $group_all && !$group_all->is_disabled();
        $all_channels = new Hashed_Array();
        $all_groups_ids = array();
        /** @var Group $group */
        foreach ($this->groups as $group) {
            if ($group->is_disabled()) continue;

            $all_groups_ids[] = $group->get_id();
            /** @var Group $group */
            foreach ($group->get_group_channels() as $channel) {
                if (is_null($channel)) continue;

                $group_id_arr = new Hashed_Array();
                if ($show_all) {
                    $group_id_arr->put(ALL_CHANNEL_GROUP_ID, '');
                }

                foreach ($channel->get_groups() as $in_group) {
                    $group_id_arr->put($in_group->get_id(), '');
                }
                if ($group_id_arr->size() === 0) continue;

                $all_channels->put(
                    $channel->get_id(),
                    array(
                        PluginTvChannel::id => $channel->get_id(),
                        PluginTvChannel::caption => $channel->get_title(),
                        PluginTvChannel::group_ids => $group_id_arr->get_keys(),
                        PluginTvChannel::icon_url => $channel->get_icon_url(),
                        PluginTvChannel::number => $channel->get_number(),

                        PluginTvChannel::have_archive => $channel->get_archive() > 0,
                        PluginTvChannel::is_protected => $channel->is_protected(),

                        // set default epg range
                        PluginTvChannel::past_epg_days => $channel->get_past_epg_days(),
                        PluginTvChannel::future_epg_days => $channel->get_future_epg_days(),

                        PluginTvChannel::archive_past_sec => $channel->get_archive_past_sec(),
                        PluginTvChannel::archive_delay_sec => $this->plugin->get_setting(PARAM_ARCHIVE_DELAY_TIME, 60),

                        // Buffering time
                        PluginTvChannel::buffering_ms => $this->plugin->get_setting(PARAM_BUFFERING_TIME, 1000),
                        PluginTvChannel::timeshift_hours => $channel->get_timeshift_hours() + $channel->get_timeshift_mins() / 60,

                        PluginTvChannel::playback_url_is_stream_url => $this->playback_url_is_stream_url,
                        PluginTvChannel::ext_epg_enabled => $ext_epg_enabled,
                    )
                );
            }
        }

        $groups = array();

        if ($show_all) {
            $group = $this->get_special_group(ALL_CHANNEL_GROUP_ID);
            if ($group !== null) {
                $groups[] = array(
                    PluginTvGroup::id => $group->get_id(),
                    PluginTvGroup::caption => $group->get_title(),
                    PluginTvGroup::icon_url => $group->get_icon_url()
                );
            }
        }

        /** @var Group $group */
        foreach ($all_groups_ids as $id) {
            $group = $this->get_group($id);
            if (is_null($group)) continue;

            $groups[] = array(
                PluginTvGroup::id => $group->get_id(),
                PluginTvGroup::caption => $group->get_title(),
                PluginTvGroup::icon_url => $group->get_icon_url()
            );
        }

        if ((string)$media_url->group_id === FAVORITES_GROUP_ID) {
            $initial_group_id = null;
            $initial_is_favorite = 1;
        } else {
            $initial_group_id = (string)$media_url->group_id;
            $initial_is_favorite = 0;
        }

        $fav_group = $this->get_special_group(FAVORITES_GROUP_ID);
        $tv_info = array(
            PluginTvInfo::show_group_channels_only => true,

            PluginTvInfo::groups => $groups,
            PluginTvInfo::channels => $all_channels->get_ordered_values(),

            PluginTvInfo::favorites_supported => $this->plugin->get_bool_setting(PARAM_SHOW_FAVORITES),
            PluginTvInfo::favorites_icon_url => $fav_group !== null ? $fav_group->get_icon_url() : null,

            PluginTvInfo::initial_channel_id => (string)$media_url->channel_id,
            PluginTvInfo::initial_group_id => $initial_group_id,

            PluginTvInfo::initial_is_favorite => $initial_is_favorite,
            // The native TV UI resolves favorites by channel id: stale ids kept on purpose
            // (channels absent from the current list) are simply not resolved there.
            PluginTvInfo::favorite_channel_ids => $this->plugin->get_favorites()->get_order(),

            PluginTvInfo::initial_archive_tm => isset($media_url->archive_tm) ? (int)$media_url->archive_tm : -1,

            PluginTvInfo::epg_font_size => $this->plugin->get_bool_setting(PARAM_EPG_FONT_SIZE) ? PLUGIN_FONT_SMALL : PLUGIN_FONT_NORMAL,

            PluginTvInfo::actions => $this->get_action_map(),
            PluginTvInfo::timer => Action_Factory::timer(1000),
            PluginTvInfo::epg_day_use_local_tz => USE_TZ_LOCAL,
        );

        if ($ext_epg_enabled) {
            $app_name = $this->plugin->config->plugin_info['app_type_name'];
            $content = '';
            foreach ($all_channels as $k => $v) {
                $content .= sprintf("%s=%s-%s", $k, $app_name, Hashed_Array::hash($k)) . PHP_EOL;
            }

            if (!empty($content) && file_put_contents(get_temp_path("channel_ids.txt"), $content) !== false) {
                $tv_info[PluginTvInfo::ext_epg_enabled] = true;
                $tv_info[PluginTvInfo::ext_epg_base_url] = get_noslash_trailed_path(get_plugin_cgi_url());
                $tv_info[PluginTvInfo::ext_epg_channel_ids_url] = get_plugin_cgi_url("channels");
            }
        }

        return $tv_info;
    }

    public function get_action_map()
    {
        hd_debug_print(null, true);

        return array(
            GUI_EVENT_PLAYBACK_STOP => User_Input_Handler_Registry::create_action($this, GUI_EVENT_PLAYBACK_STOP),
            GUI_EVENT_TIMER => User_Input_Handler_Registry::create_action($this, GUI_EVENT_TIMER),
        );
    }

    /**
     * @inheritDoc
     */
    public function handle_user_input(&$user_input, &$plugin_cookies)
    {
        hd_debug_print(null, true);
        dump_input_handler($user_input);

        if (!isset($user_input->control_id))
            return null;

        switch ($user_input->control_id) {
            case GUI_EVENT_TIMER:
                $post_action = null;
                $epg_manager = $this->plugin->get_epg_manager();
                if ($epg_manager === null) {
                    return null;
                }

                clearstatcache();
                $res = $epg_manager->import_indexing_log();
                if ($res === false) {
                    return Action_Factory::change_behaviour($this->get_action_map(), 1000);
                }
                hd_debug_print("delayed epg: " . json_encode($epg_manager->get_delayed_epg()));

                foreach ($epg_manager->get_delayed_epg() as $channel_id) {
                    hd_debug_print("Refresh EPG for channel ID: $channel_id");
                    $day_start_ts = strtotime(date("Y-m-d")) + get_local_time_zone_offset();
                    $day_epg = $this->plugin->get_day_epg($channel_id, $day_start_ts, $plugin_cookies);
                    $post_action = Action_Factory::update_epg($channel_id, true, $day_start_ts, $day_epg, $post_action);
                }

                $epg_manager->clear_delayed_epg();
                return $post_action;

            case GUI_EVENT_PLAYBACK_STOP:
                $channel = $this->plugin->tv->get_channel($user_input->plugin_tv_channel_id);
                if (is_null($channel) || $channel->is_protected()) break;

                $this->plugin->get_playback_points()->update_point($user_input->plugin_tv_channel_id);

                if (isset($user_input->playback_stop_pressed) || isset($user_input->playback_power_off_needed)) {
                    return Action_Factory::invalidate_all_folders($plugin_cookies);
                }
        }

        return null;
    }
}
