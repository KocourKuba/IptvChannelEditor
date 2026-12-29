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

require_once 'epg_manager_xmltv.php';

class Epg_Manager_Json extends Epg_Manager_Xmltv
{
    const /* (int)	  */ EPG_PARAM = 'epg_param';
    const /* (char *) */ EPG_PRESET = 'epg_preset';
    const /* (char *) */ PRESET_ID = 'preset_id';
    const /* (int)	  */ EPG_ID_SOURCE = 'epg_id_source';
    const /* (char *) */ EPG_DOMAIN = 'epg_domain';
    const /* (char *) */ EPG_URL = 'epg_url';
    const /* (char *) */ EPG_ROOT = 'epg_root';
    const /* (int)	  */ EPG_START = 'epg_start';
    const /* (int)	  */ EPG_END = 'epg_end';
    const /* (char *) */ EPG_NAME = 'epg_name';
    const /* (char *) */ EPG_DESC = 'epg_desc';
    const /* (char *) */ EPG_ICON = 'epg_icon';
    const /* (char *) */ EPG_DATE_FORMAT = 'epg_date_format';
    const /* (char *) */ EPG_TIME_FORMAT = 'epg_time_format';
    const /* (char *) */ EPG_USE_DURATION = 'epg_use_duration';
    const /* (char *) */ EPG_TIMEZONE = 'epg_timezone';

    // values of epg_id_source
    const SOURCE_TVG_ID = 0;
    const SOURCE_CHANNEL_ID = 1;
    const SOURCE_TITLE = 2;

    // keys of the channel EPG ids
    const ID_EPG = 'epg_id';
    const ID_CHANNEL = 'id';
    const ID_TITLE = 'title';

    const EMPTY_EPG_TTL = 300; // empty answer of the server is not requested again for 5 minutes

    // channels_info.json of the proiptv EPG server
    const INFO_EPG_ID = 'epg_id';
    const INFO_EPG_ALIASES = 'epg_aliases';
    const CHANNELS_INFO_TTL = 14400; // 4 hours
    const INFO_NOT_AVAILABLE = 'not_available';
    const CHANNELS_INFO_RETRY = 600; // retry failed download after 10 minutes
    const CHANNELS_INFO_NOT_AVAILABLE_TTL = 86400; // server without channels info is checked again after 24 hours

    /**
     * urls without EPG and time when they can be requested again
     * @var array
     */
    protected $empty_epg_urls = array();

    /**
     * contains known channels and aliases
     * @var array
     */
    protected $ch_info_cache = array();

    /**
     * channels info url by EPG url folder template
     * @var array
     */
    protected $ch_info_url_cache = array();

    /**
     * @inheritDoc
     * @override
     */
    public function get_day_epg_items(Channel $channel, $day_start_ts)
    {
        $epg_ids = $channel->get_epg_ids();
        if (empty($epg_ids)) {
            hd_debug_print("EPG ID not defined");
            return $this->getFakeEpg($channel, $day_start_ts);
        }

        if (!$this->plugin->is_json_capable()) {
            return array($day_start_ts => array(
                PluginTvEpgProgram::end_tm_sec => $day_start_ts + 86400,
                PluginTvEpgProgram::name => TR::load('epg_not_exist'),
                PluginTvEpgProgram::description => TR::load('epg_not_capable'),
            ));
        }

        $day_epg = array();
        $unknown_on_server = 0;
        $requested = 0;
        $channel_id = $channel->get_id();
        $channel_title = $channel->get_title();
        // sources are listed in the order of priority, next one is used only if previous has no EPG for this day
        foreach ($this->plugin->config->get_epg_presets() as $epg_source) {
            $epg_id = $this->get_source_epg_id($epg_source, $channel);

            hd_debug_print("Try to load EPG ID: '$epg_id' from '$epg_source' for channel '$channel_id' ($channel_title)");

            // proiptv type EPG server knows which channels it has EPG for: do not request unknown ones
            $known_id = $this->resolve_known_epg_id($epg_source, $epg_id, $channel_title);
            if ($known_id === '') {
                hd_debug_print("EPG ID '$epg_id' ($channel_title) is absent on EPG server, request skipped");
                $unknown_on_server++;
                continue;
            }

            if ($known_id !== null) {
                $epg_id = $known_id;
            }

            if ((string)$epg_id === '') {
                hd_debug_print("EPG ID not defined for source '$epg_source'");
                continue;
            }

            $epg_url = $this->get_egp_url($epg_source, $epg_id, $channel_id, $day_start_ts);
            if (empty($epg_url)) continue;

            $requested++;

            if (isset($this->empty_epg_urls[$epg_url])) {
                if ($this->empty_epg_urls[$epg_url] > time()) {
                    hd_debug_print("No EPG on server (cached): $epg_url");
                    continue;
                }
                unset($this->empty_epg_urls[$epg_url]);
            }

            $epg_cache_file = get_data_path('/epg_cache/' . Hashed_Array::hash($epg_url) . ".cache");
            $from_cache = false;
            $all_epg = array();
            if (file_exists($epg_cache_file)) {
                $now = time();
                $mtime = filemtime($epg_cache_file);
                $cache_expired = $mtime + $this->plugin->get_setting(PARAM_EPG_CACHE_TIME, 4) * 3600;
                if ($cache_expired > time()) {
                    $all_epg = parse_json_file($epg_cache_file);
                    $from_cache = true;
                    hd_debug_print("Loading all entries for EPG ID: '$epg_id' from file cache: $epg_cache_file");
                } else {
                    hd_debug_print("EPG cache $epg_cache_file expired " . ($now - $cache_expired) . " sec ago. Timestamp $mtime. Remove cache file");
                    safe_unlink($epg_cache_file);
                }
            }

            if ($from_cache === false) {
                hd_debug_print("Fetching EPG ID: '$epg_id' from server: $epg_url");
                $all_epg = self::get_epg_json($epg_url, $this->plugin->config->get_epg_parameters($epg_source), $this->plugin->is_ext_epg_enabled());
                if (!empty($all_epg) && create_path(dirname($epg_cache_file))) {
                    hd_debug_print("Save EPG ID: '$epg_id' to file cache $epg_cache_file");
                    store_to_json_file($epg_cache_file, $all_epg);
                }
            }

            $counts = count($all_epg);
            if ($counts === 0) {
                hd_debug_print("Empty or no EPG data for $channel_id");
                // connection errors are not remembered, server can be available at the next request
                $curl = Curl_Wrapper::getInstance();
                if ($from_cache || (in_array((int)$curl->get_error_no(), array(0, 22)) && $curl->get_http_code() > 0 && $curl->get_http_code() < 500)) {
                    $this->empty_epg_urls[$epg_url] = time() + self::EMPTY_EPG_TTL;
                }
                continue;
            }

            hd_debug_print("Total $counts EPG entries loaded");

            // filter out epg only for selected day
            $day_end_ts = $day_start_ts + 86400;

            if (LogSeverity::$is_debug) {
                $date_start_l = format_datetime("Y-m-d H:i", $day_start_ts);
                $date_end_l = format_datetime("Y-m-d H:i", $day_end_ts);
                hd_debug_print("Fetch entries for from: $date_start_l to: $date_end_l");
            }

            foreach ($all_epg as $time_start => $entry) {
                if ($time_start >= $day_start_ts && $time_start < $day_end_ts) {
                    $day_epg[$time_start] = $entry;
                }
            }

            if (empty($day_epg)) {
                hd_debug_print("No EPG data for " . $channel->get_id());
                continue;
            }

            break;
        }

        if (empty($day_epg)) {
            hd_debug_print("No EPG for channel");
            $day_epg = $this->getFakeEpg($channel, $day_start_ts);
        }

        if (empty($day_epg) && $unknown_on_server !== 0 && $requested === 0) {
            $day_epg = array($day_start_ts => array(
                PluginTvEpgProgram::end_tm_sec => $day_start_ts + 86400,
                PluginTvEpgProgram::name => TR::load('epg_not_exist'),
                PluginTvEpgProgram::description => TR::load('epg_not_on_server'),
            ));
        }

        return $day_epg;
    }

    /**
     * EPG ID of the channel for selected json source
     *
     * @param string $epg_source
     * @param Channel $channel
     * @return string
     */
    public function get_source_epg_id($epg_source, $channel)
    {
        $epg_ids = $channel->get_epg_ids();
        $epg_id = isset($epg_ids[self::ID_EPG]) ? $epg_ids[self::ID_EPG] : '';

        $id_source = (int)$this->plugin->config->get_epg_parameter($epg_source, self::EPG_ID_SOURCE);
        if ($id_source === $this->plugin->config->get_main_epg_id_source()) {
            // the same type as in the channels list, it can be changed by user in the editor
            return $epg_id;
        }

        switch ($id_source) {
            case self::SOURCE_CHANNEL_ID:
                return (string)$channel->get_id();
            case self::SOURCE_TITLE:
                return $channel->get_title();
            default:
                $ext_params = $channel->get_ext_params();
                return empty($ext_params[Stream_Params::TVG_ID]) ? $epg_id : $ext_params[Stream_Params::TVG_ID];
        }
    }

     public function get_egp_url($epg_source, $epg_id, $channel_id, $day_start_ts)
     {
         $epg_url = $this->plugin->config->get_epg_parameter($epg_source, self::EPG_URL);
         if (empty($epg_url)) {
             return '';
         }

         $epg_id = str_replace(array('%28', '%29'), array('(', ')'), rawurlencode($epg_id));
         $epg_url = $this->plugin->config->replace_account_vars($epg_url);
         $epg_url = str_replace(
             array(Plugin_Macros::EPG_DOMAIN,
                 Plugin_Macros::EPG_ID,
                 Plugin_Macros::ID,
                 Plugin_Macros::PROVIDER
             ),
             array($this->plugin->config->get_epg_parameter($epg_source, self::EPG_DOMAIN),
                 $epg_id,
                 $channel_id,
                 $this->plugin->config->get_epg_parameter($epg_source, self::PRESET_ID)
             ),
             $epg_url);

         if (strpos($epg_url, Plugin_Macros::DATE) !== false) {
             $date_format = str_replace(
                 array(Plugin_Macros::YEAR, Plugin_Macros::MONTH, Plugin_Macros::DAY),
                 array('Y', 'm', 'd'),
                 $this->plugin->config->get_epg_parameter($epg_source, self::EPG_DATE_FORMAT));

             $epg_date = gmdate($date_format, $day_start_ts + get_local_time_zone_offset());
             $epg_url = str_replace(Plugin_Macros::DATE, $epg_date, $epg_url);
         }

         if (strpos($epg_url, Plugin_Macros::TIMESTAMP) !== false) {
             $epg_url = str_replace(Plugin_Macros::TIMESTAMP, $day_start_ts, $epg_url);
         }

         $epg_url = str_replace('#', '%23', $epg_url);
         hd_debug_print("EPG URL: $epg_url");
         return $epg_url;
     }

    public function clear_epg_cache()
    {
        $this->ch_info_cache = array();
        $this->ch_info_url_cache = array();
        $this->empty_epg_urls = array();
        $mask = get_data_path(EPG_CACHE_SUBDIR . '/*.cache');
        hd_debug_print("clear cache files: $mask");
        $files = glob($mask);
        if (!empty($files)) {
            foreach ($files as $file) {
                safe_unlink($file);
            }
        }
        clearstatcache();
    }
    ///////////////////////////////////////////////////////////////////////////////
    /// protected methods

    /**
     * request server for epg and parse json response
     * @param string $url
     * @param array $parser_params
     * @param bool $ext_epg
     * @return array
     */
    protected static function get_epg_json($url, $parser_params, $ext_epg)
    {
        $channel_epg = array();

        if (empty($parser_params)) {
            return $channel_epg;
        }

        hd_debug_print("parser params: " . json_encode($parser_params), true);

        $param_epg_root = safe_get_value($parser_params, self::EPG_ROOT);
        $param_epg_start = safe_get_value($parser_params, self::EPG_START);
        $param_epg_name = safe_get_value($parser_params, self::EPG_NAME);
        $param_epg_desc = safe_get_value($parser_params, self::EPG_DESC);
        $param_epg_icon = safe_get_value($parser_params, self::EPG_ICON);
        $param_epg_time_format = safe_get_value($parser_params, self::EPG_TIME_FORMAT);
        $param_epg_timezone = safe_get_value($parser_params, self::EPG_TIMEZONE);

        try {
            $doc = Curl_Wrapper::getInstance()->download_content($url);
            $ch_data = json_decode($doc, true);
            if (empty($ch_data)) {
                hd_debug_print("failed to decode json: $doc");
                return $channel_epg;
            }
        } catch (Exception $ex) {
            print_backtrace_exception($ex);
            return $channel_epg;
        }

        if (!empty($param_epg_root)) {
            foreach (explode('|', $param_epg_root) as $level) {
                $epg_root = trim($level, "[]");
                $ch_data = $ch_data[$epg_root];
            }
        }

        hd_debug_print("json epg root:    $param_epg_root", true);
        hd_debug_print("json start:       $param_epg_start", true);
        hd_debug_print("json title:       $param_epg_name", true);
        hd_debug_print("json desc:        $param_epg_desc", true);
        hd_debug_print("json icon:        $param_epg_icon", true);
        hd_debug_print("json time format: $param_epg_time_format", true);
        hd_debug_print("json timezone:    $param_epg_timezone", true);

        // collect all program that starts after day start and before day end
        $prev_start = 0;
        foreach ($ch_data as $entry) {
            $program_start = safe_get_value($entry, $param_epg_start);
            if (empty($program_start)) continue;

            if (!empty($param_epg_time_format)) {
                $time_format = str_replace(
                    array(Plugin_Macros::YEAR, Plugin_Macros::MONTH, Plugin_Macros::DAY, Plugin_Macros::HOUR, Plugin_Macros::MIN),
                    array('Y', 'm', 'd', 'H', 'i'),
                    $param_epg_time_format);

                $start = date_parse_from_format($time_format, $program_start);
                $program_start = gmmktime($start['hour'], $start['minute'], $start['second'], $start['month'], $start['day'], $start['year']);
            }

            if ($param_epg_timezone != 0) {
                $program_start -= $param_epg_timezone * 3600;
            }

            if ($prev_start !== 0) {
                $channel_epg[$prev_start][PluginTvEpgProgram::end_tm_sec] = $program_start;
            }
            $prev_start = $program_start;

            $channel_epg[$program_start][PluginTvEpgProgram::name] = unescape_entity_string(safe_get_value($entry, $param_epg_name, ''));
            $desc = unescape_entity_string(safe_get_value($entry, $param_epg_desc, ''));
            $icon = safe_get_value($entry, $param_epg_icon, '');

            if (empty($desc)) {
                $channel_epg[$program_start][PluginTvEpgProgram::description] = '';
            } else {
                $reformatted = self::reformat_description($desc, $icon, $ext_epg);
                foreach ($reformatted as $key => $value) {
                    $channel_epg[$program_start][$key] = $value;
                }
            }

            if (!isset($channel_epg[$program_start][PluginTvEpgProgram::icon_url])) {
                $channel_epg[$program_start][PluginTvEpgProgram::icon_url] = $icon;
            }
        }

        if ($prev_start !== 0) {
            $channel_epg[$prev_start][PluginTvEpgProgram::end_tm_sec] = $prev_start + 3600; // fake end
        }

        ksort($channel_epg, SORT_NUMERIC);
        return $channel_epg;
    }

    /**
     * Download channels_info.json. Its presence is what makes the server a proiptv type EPG server
     * (created by proiptv-epg-converter), the domain does not matter.
     *
     * @param string $channels_info_url
     * @return array|false|null channels info,
     *                          false if server has no valid channels info (not a proiptv type server),
     *                          null if server is not reachable (result unknown)
     */
    protected static function get_channels_info($channels_info_url)
    {
        $ch_info_cache_file = get_data_path(EPG_CACHE_SUBDIR . '/' . Hashed_Array::hash($channels_info_url) . ".cache");
        if (file_exists($ch_info_cache_file)) {
            $ch_data = parse_json_file($ch_info_cache_file);
            $mtime = filemtime($ch_info_cache_file);
            if (!empty($ch_data[self::INFO_EPG_ID]) && $mtime + self::CHANNELS_INFO_TTL > time()) {
                hd_debug_print("Channels info loaded from cache: $ch_info_cache_file", true);
                return $ch_data;
            }

            if (isset($ch_data[self::INFO_NOT_AVAILABLE]) && $mtime + self::CHANNELS_INFO_NOT_AVAILABLE_TTL > time()) {
                hd_debug_print("EPG server has no channels info (cached): $channels_info_url", true);
                return false;
            }
        }

        hd_debug_print("Fetching channels info from server: $channels_info_url");
        $curl_wrapper = Curl_Wrapper::getInstance();
        $doc = $curl_wrapper->download_content($channels_info_url);
        $http_code = (int)$curl_wrapper->get_http_code();
        $error_no = (int)$curl_wrapper->get_error_no();
        // A curl error (timeout, connection reset) can come after the server already answered 200: the body
        // is then missing or cut off and says nothing about the server. 408/429 are temporary refusals too.
        // Only a complete answer may mark the server as 'no channels info' for CHANNELS_INFO_NOT_AVAILABLE_TTL.
        // Error 22 is a complete answer: the shell curl (old firmware) runs with --fail and reports HTTP >= 400 so
        if (($error_no !== 0 && $error_no !== 22) ||(empty($doc) && ($http_code === 0 || $http_code === 408 || $http_code === 429 || $http_code >= 500))) {
            // server not reachable or temporary failed, try again later
            hd_debug_print("Channels info is not available now (HTTP code: $http_code, curl error: $error_no): $channels_info_url");
            return null;
        }

        $ch_data = empty($doc) ? null : json_decode($doc, true);
        $valid = !empty($ch_data[self::INFO_EPG_ID]) && is_array($ch_data[self::INFO_EPG_ID]);
        if (!$valid) {
            // the server answered but has no channels info: it is not a proiptv type server
            hd_debug_print("EPG server has no channels info (HTTP code: $http_code): $channels_info_url");
            $doc = json_encode(array(self::INFO_NOT_AVAILABLE => true));
        }

        if (create_path(dirname($ch_info_cache_file))) {
            file_put_contents($ch_info_cache_file, $doc);
        }

        return $valid ? $ch_data : false;
    }

    /**
     * channels_info.json is located in the same folder as per channel EPG files: '<folder>/{EPG_ID}...'
     *
     * @param string $epg_source
     * @return string empty if EPG url has no such layout
     */
    protected function get_channels_info_url($epg_source)
    {
        $epg_url = $this->plugin->config->get_epg_parameter($epg_source, self::EPG_URL);
        $pos = strpos($epg_url, Plugin_Macros::EPG_ID);
        if ($pos === false) {
            return '';
        }

        $folder = substr($epg_url, 0, $pos);
        if (substr($folder, -1) !== '/' || strpos($folder, '?') !== false) {
            return '';
        }

        // the same link template can be used by several sources
        $preset_id = $this->plugin->config->get_epg_parameter($epg_source, self::PRESET_ID);
        $key = $epg_source . '|' . $folder;
        if (isset($this->ch_info_url_cache[$key])) {
            return $this->ch_info_url_cache[$key];
        }

        $url = str_replace(
            array(Plugin_Macros::EPG_DOMAIN, Plugin_Macros::PROVIDER),
            array($this->plugin->config->get_epg_parameter($epg_source, self::EPG_DOMAIN), $preset_id),
            $this->plugin->config->replace_account_vars($folder));

        // all macros must be resolved
        if (strpos($url, '{') !== false || !preg_match('#^https?://[^/]+/#', $url)) {
            $url = '';
        } else {
            $url .= 'channels_info.json';
        }

        $this->ch_info_url_cache[$key] = $url;
        return $url;
    }

    /**
     * Load channels info into the memory cache.
     * Unreachable server is retried after CHANNELS_INFO_RETRY seconds to not repeat the request for every channel.
     *
     * @param string $epg_source
     * @return array|null channels info: 'ids' (lower case id => id), 'aliases' (lower case alias => id) or null if not available
     */
    protected function load_channels_info($epg_source)
    {
        $channels_info_url = $this->get_channels_info_url($epg_source);
        if (empty($channels_info_url)) {
            return null;
        }

        if (isset($this->ch_info_cache[$channels_info_url])
            && $this->ch_info_cache[$channels_info_url]['expired'] > time()) {
            return $this->ch_info_cache[$channels_info_url]['valid'] ? $this->ch_info_cache[$channels_info_url] : null;
        }

        $info = array('valid' => false, 'expired' => time() + self::CHANNELS_INFO_RETRY, 'ids' => array(), 'aliases' => array());
        $ch_data = self::get_channels_info($channels_info_url);
        if ($ch_data === false) {
            $info['expired'] = time() + self::CHANNELS_INFO_NOT_AVAILABLE_TTL;
        }

        if (!empty($ch_data[self::INFO_EPG_ID])) {
            foreach ($ch_data[self::INFO_EPG_ID] as $id) {
                $id = (string)$id;
                $info['ids'][mb_convert_case($id, MB_CASE_LOWER, "UTF-8")] = $id;
            }

            if (!empty($ch_data[self::INFO_EPG_ALIASES]) && is_array($ch_data[self::INFO_EPG_ALIASES])) {
                foreach ($ch_data[self::INFO_EPG_ALIASES] as $alias => $id) {
                    $info['aliases'][mb_convert_case((string)$alias, MB_CASE_LOWER, "UTF-8")] = (string)$id;
                }
            }

            $info['valid'] = true;
            $info['expired'] = time() + self::CHANNELS_INFO_TTL;
            hd_debug_print("Channels info: " . count($info['ids']) . " epg id's, " . count($info['aliases']) . " aliases");
        } else {
            hd_debug_print("No channels info for EPG server, EPG is requested without check", true);
        }

        $this->ch_info_cache[$channels_info_url] = $info;
        return $info['valid'] ? $info : null;
    }

    /**
     * Find EPG id known to the EPG server: by EPG id itself or by aliases of EPG id and channel title.
     *
     * @param string $epg_source
     * @param string $epg_id
     * @param string $channel_title
     * @return string|null id known to the server, empty string if server has no EPG for channel,
     *                     null if channels info not available (no check possible)
     */
    protected function resolve_known_epg_id($epg_source, $epg_id, $channel_title)
    {
        $info = $this->load_channels_info($epg_source);
        if ($info === null) {
            return null;
        }

        $lower_id = mb_convert_case((string)$epg_id, MB_CASE_LOWER, "UTF-8");
        if (isset($info['ids'][$lower_id])) {
            return $info['ids'][$lower_id];
        }

        // this epg id is not known, try to find it in aliases (lower case)
        // channel info array contains alias as key and mapped epg id as value
        hd_debug_print("EPG ID '$epg_id' not found in known list", true);
        foreach (array($lower_id, mb_convert_case((string)$channel_title, MB_CASE_LOWER, "UTF-8")) as $alias) {
            if (empty($alias) || !isset($info['aliases'][$alias])) continue;

            $mapped_id = mb_convert_case($info['aliases'][$alias], MB_CASE_LOWER, "UTF-8");
            if (isset($info['ids'][$mapped_id])) {
                hd_debug_print("EPG ID for '$alias' found in known list: {$info['ids'][$mapped_id]}", true);
                return $info['ids'][$mapped_id];
            }

            // alias is known but the server has no EPG program for it
            hd_debug_print("EPG ID '{$info['aliases'][$alias]}' has no EPG program on server", true);
            return '';
        }

        hd_debug_print("No EPG id found in known aliases list", true);
        return '';
    }
}
