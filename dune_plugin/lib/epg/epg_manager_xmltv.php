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

require_once 'lib/hd.php';
require_once 'lib/hashed_array.php';
require_once 'lib/tr.php';
require_once 'lib/epg/ext_epg_program.php';
require_once 'lib/curl_wrapper.php';

require_once 'epg_indexer_classic.php';
require_once 'epg_indexer_sql.php';

class Epg_Manager_Xmltv
{
    // EPG description parser published on the server (the same file as for ProIPTV), %d is DESC_PARSER_API
    const DESC_PARSER_URL = 'https://iptv.proiptv.info/config/desc_parser_%d.txt';
    // must match Desc_Parser::API, the plugin never loads a parser of another level
    const DESC_PARSER_API = 1;
    const DESC_PARSER_END = '// end of Desc_Parser';
    // downloaded parser is checked for an update once a day, after a failed download again in 12 hours (as ProIPTV)
    const DESC_PARSER_CACHE_TTL = 86400;
    const DESC_PARSER_RETRY_TTL = 43200;

    /**
     * @var Default_Dune_Plugin
     */
    protected $plugin;

    /**
     * @var array
     */
    protected $delayed_epg = array();

    /**
     * @var int
     */
    protected $flags = 0;

    /**
     * @var Epg_Indexer
     */
    protected $indexer;

    /**
     * @param Default_Dune_Plugin|null $plugin
     */
    public function __construct($plugin = null)
    {
        $this->plugin = $plugin;
    }

    /**
     * Function to parse xmltv source in soparate process
     *
     * @param $config_file
     * @return bool
     */
    public function index_by_config($config_file)
    {
        global $LOG_FILE;

        if (!file_exists($config_file)) {
            HD::set_last_error("xmltv_last_error", "Config file for indexing not exist");
            return false;
        }

        $config = json_decode(file_get_contents($config_file));
        safe_unlink($config_file);
        if (!is_object($config)) {
            HD::set_last_error("xmltv_last_error", "Invalid config file for indexing");
            return false;
        }

        if (empty($config->current_xmltv_source)) {
            return false;
        }

        $pid = getmypid();

        $LOG_FILE = $config->cache_dir . $config->current_xmltv_source . "_indexing.log";
        safe_unlink($LOG_FILE);
        date_default_timezone_set('UTC');

        set_debug_log($config->debug);

        hd_print("Script config");
        hd_print("Log: $LOG_FILE");
        hd_print("Process ID: $pid");
        hd_print("Active sources: " . json_format_unescaped($config->active_xmltv_sources));
        hd_print("Current source: $config->current_xmltv_source");

        $this->init_indexer($config->cache_dir);
        $this->indexer->get_curl_wrapper()->set_connect_timeout($config->connect_timeout);
        $this->indexer->get_curl_wrapper()->set_download_timeout($config->download_timeout);
        $this->indexer->set_pid($pid);
        $this->indexer->set_active_sources(Hashed_Array::from_array($config->active_xmltv_sources));
        $this->indexer->index_all($config->current_xmltv_source);

        return true;
    }

    /**
     * @param string $cache_dir
     */
    public function init_indexer($cache_dir)
    {
        if (class_exists('SQLite3')) {
            $this->indexer = new Epg_Indexer_Sql();
        } else {
            $this->indexer = new Epg_Indexer_Classic();
        }

        $this->indexer->init($cache_dir);
        if ($this->plugin) {
            $flags = 0;
            $flags |= $this->plugin->get_bool_setting(PARAM_FAKE_EPG, false) ? EPG_FAKE_EPG : 0;
            $this->set_flags($flags);
            $this->indexer->set_active_sources($this->plugin->get_all_xmltv_sources());
        }
    }

    /**
     * @param int $flags
     * @return void
     */
    public function set_flags($flags)
    {
        $this->flags = $flags;
    }

    public function clear_epg_cache()
    {
        $this->indexer->clear_all_epg_files();
    }

    /**
     * Try to load epg from cached file
     *
     * @param Channel $channel
     * @param int $day_start_ts
     * @return array
     */
    public function get_day_epg_items(Channel $channel, $day_start_ts)
    {
        $active_sources = $this->plugin->get_all_xmltv_sources();
        $any_lock = $this->indexer->is_any_index_locked();
        $day_epg = array();
        if (!$active_sources->size()) {
            return array($day_start_ts => array(
                PluginTvEpgProgram::end_tm_sec => $day_start_ts + 86400,
                PluginTvEpgProgram::name => TR::load('epg_not_exist'),
                PluginTvEpgProgram::description => TR::load('epg_not_set'),
            ));
        }

        $channel_id = $channel->get_id();
        foreach($active_sources as $hash => $source) {
            if ($source === null || (int)$source->ttl === -2) {
                continue;
            }

            if ($this->indexer->is_index_locked($hash)) {
                hd_debug_print("EPG $source->url still indexing, append to delayed queue channel id: " . $channel_id);
                $this->delayed_epg[] = $channel_id;
                continue;
            }

            // filter out epg only for selected day
            $day_end_ts = $day_start_ts + 86400;
            $date_start_l = format_datetime("Y-m-d H:i", $day_start_ts);
            $date_end_l = format_datetime("Y-m-d H:i", $day_end_ts);
            hd_debug_print("Fetch entries for from: $date_start_l ($day_start_ts) to: $date_end_l ($day_end_ts)");

            try {
                $positions = $this->indexer->load_program_index($hash, $channel);
                if (!empty($positions)) {
                    $cached_file = $this->indexer->get_cache_filename($hash);
                    if (!file_exists($cached_file)) {
                        throw new Exception("cache file $cached_file not exist");
                    }

                    $update_ext_epg = function($tag_name, $node_name, $tag, &$item) {
                        $value = Epg_Manager_Xmltv::get_node_value($tag, $node_name);
                        if (!empty($value)) {
                            $item[$tag_name] = $value;
                        }
                    };

                    $collect_ext_epg = function($tag_name, $node_name, $tag, &$item) {
                        $value = Epg_Manager_Xmltv::get_node_values($tag, $node_name);
                        if (!empty($value)) {
                            $item[$tag_name] = $value;
                        }
                    };

                    $ext_epg = $this->plugin->is_ext_epg_enabled();
                    $handle = fopen($cached_file, 'rb');
                    if ($handle) {
                        $found_id = null;
                        $has_open_end = false;
                        foreach ($positions as $pos) {
                            // the day is taken from all blocks of the first channel id that has it,
                            // other ids are alternative EPGs of the same channel and are not mixed in
                            $pos_id = isset($pos['channel_id']) ? $pos['channel_id'] : '';
                            if ($found_id !== null && $pos_id !== $found_id) break;

                            $length = $pos['end'] - $pos['start'];
                            if ($length <= 0) continue;
                            if (fseek($handle, $pos['start']) !== 0) continue;

                            $xml_str = "<tv>" . fread($handle, $length) . "</tv>";

                            $xml_node = new DOMDocument();
                            $use_errors = libxml_use_internal_errors(true);
                            $res = $xml_node->loadXML($xml_str, LIBXML_NOWARNING | LIBXML_NOERROR);
                            libxml_clear_errors();
                            libxml_use_internal_errors($use_errors);
                            if ($res === false) {
                                // one broken block must not cost the other blocks and sources
                                hd_debug_print("Malformed EPG block skipped: " . substr($xml_str, 0, 512));
                                continue;
                            }

                            foreach ($xml_node->getElementsByTagName('programme') as $tag) {
                                $program_start = strtotime($tag->getAttribute('start'));
                                if ($program_start === false) continue;

                                // 'stop' is optional in XMLTV: the end is set from the next programme below
                                $program_end = strtotime($tag->getAttribute('stop'));
                                if ($program_end === false) {
                                    $program_end = null;
                                    $has_open_end = true;
                                }

                                if ($program_start < $day_start_ts
                                    && (is_null($program_end) ? $program_start + 86400 : $program_end) < $day_start_ts) continue;
                                if ($program_start >= $day_end_ts) break;

                                $desc = unescape_entity_string(self::get_node_value($tag, 'desc'));
                                $icon = self::get_node_attribute($tag, 'icon', 'src');
                                $day_epg[$program_start][PluginTvEpgProgram::end_tm_sec] = $program_end;
                                $day_epg[$program_start][PluginTvEpgProgram::name] = self::get_node_value($tag, 'title');

                                if (empty($desc)) {
                                    $day_epg[$program_start][PluginTvEpgProgram::description] = '';
                                } else {
                                    $reformatted = self::reformat_description($desc, $icon, $this->plugin->is_ext_epg_enabled());
                                    foreach ($reformatted as $key => $value) {
                                        $day_epg[$program_start][$key] = $value;
                                    }
                                }

                                if (!$ext_epg) continue;

                                $update_ext_epg(PluginTvExtEpgProgram::sub_title, 'sub-title', $tag, $day_epg[$program_start]);
                                $update_ext_epg(PluginTvExtEpgProgram::main_category, 'category', $tag, $day_epg[$program_start]);
                                $update_ext_epg(PluginTvExtEpgProgram::year, 'date', $tag, $day_epg[$program_start]);
                                $update_ext_epg(PluginTvExtEpgProgram::country, 'country', $tag, $day_epg[$program_start]);

                                $collect_ext_epg(PluginTvExtEpgProgram::icons, 'image', $tag, $day_epg[$program_start]);
                                foreach ($tag->getElementsByTagName('credits') as $sub_tag) {
                                    $collect_ext_epg(PluginTvExtEpgProgram::director, 'director', $sub_tag, $day_epg[$program_start]);
                                    $collect_ext_epg(PluginTvExtEpgProgram::producer, 'producer', $sub_tag, $day_epg[$program_start]);
                                    $collect_ext_epg(PluginTvExtEpgProgram::actor, 'actor', $sub_tag, $day_epg[$program_start]);
                                    $collect_ext_epg(PluginTvExtEpgProgram::presenter, 'presenter', $sub_tag, $day_epg[$program_start]);
                                    $collect_ext_epg(PluginTvExtEpgProgram::writer, 'writer', $sub_tag, $day_epg[$program_start]);
                                    $collect_ext_epg(PluginTvExtEpgProgram::editor, 'editor', $sub_tag, $day_epg[$program_start]);
                                    $collect_ext_epg(PluginTvExtEpgProgram::composer, 'composer', $sub_tag, $day_epg[$program_start]);
                                }
                            }

                            if ($found_id === null && !empty($day_epg)) {
                                $found_id = $pos_id;
                            }
                        }

                        fclose($handle);

                        if ($has_open_end) {
                            $day_epg = self::close_open_ends($day_epg, $day_start_ts);
                        }

                        if (!empty($day_epg)) break;
                    }
                }
            } catch (Exception $ex) {
                $day_epg = array();
                print_backtrace_exception($ex);
            }
        }

        if (empty($day_epg)) {
            if ($any_lock !== false) {
                $this->delayed_epg = array_unique($this->delayed_epg);
                $day_epg = array($day_start_ts => array(
                    PluginTvEpgProgram::end_tm_sec => $day_start_ts + 86400,
                    PluginTvEpgProgram::name => TR::load('epg_not_ready'),
                    PluginTvEpgProgram::description => TR::load('epg_not_ready_desc'),
                ));
            } else {
                $day_epg = $this->getFakeEpg($channel, $day_start_ts);
            }
        } else {
            ksort($day_epg);
        }

        return $day_epg;
    }

    /**
     * @param string $epg_source
     * @param string $epg_id
     * @param string $channel_id
     * @param int $day_start_ts
     * @return string
     */
    public function get_egp_url($epg_source, $epg_id, $channel_id, $day_start_ts)
    {
        return '';
    }

    /**
     * Load EPG description parser (rules and the code applying them, lib/desc_parser.php).
     * The parser is updated on the server without a new plugin release: the newest revision
     * of the downloaded and the installed file is used.
     * The downloaded copy lives DESC_PARSER_CACHE_TTL; when it expires and the download fails
     * it is kept for DESC_PARSER_RETRY_TTL more. Without a downloaded copy the installed one is used
     * and a failed download is retried after DESC_PARSER_RETRY_TTL. The times are kept in the data folder,
     * so they survive a reboot (old firmware also starts a new php process for every request).
     *
     * @return void
     */
    public static function init_desc_parser()
    {
        if (class_exists('Desc_Parser', false)) {
            return;
        }

        $parser_file = get_install_path('lib/desc_parser.php');
        $installed_rev = self::get_desc_parser_revision(file_get_contents($parser_file));
        $cached_file = get_data_path('desc_parser.php');
        $now = time();
        // without a cached copy the time of the last failed download is kept by this marker
        $failed_marker = get_data_path('desc_parser.failed');
        $cached_exists = file_exists($cached_file);
        if ($cached_exists) {
            $ttl = self::DESC_PARSER_CACHE_TTL;
            $age = $now - filemtime($cached_file);
        } else if (file_exists($failed_marker)) {
            $ttl = self::DESC_PARSER_RETRY_TTL;
            $age = $now - filemtime($failed_marker);
        } else {
            $ttl = 0;
            $age = 0;
        }

        // mtime in the future (clock was not set when it was written) is treated as expired
        if ($age < 0 || $age >= $ttl) {
            $url = sprintf(self::DESC_PARSER_URL, self::DESC_PARSER_API);
            // the parser is loaded while the EPG is shown: a slow server must not hold it up for long
            $curl = Curl_Wrapper::getInstance();
            $curl->set_connect_timeout(5);
            $curl->set_download_timeout(10);
            $content = $curl->download_content($url);
            if (self::get_desc_parser_revision($content) !== false) {
                // written aside and renamed: a half written file must never be included
                $tmp_file = "$cached_file.tmp";
                if (file_put_contents($tmp_file, $content) !== false && rename($tmp_file, $cached_file)) {
                    if (file_exists($failed_marker)) {
                        unlink($failed_marker);
                    }
                }
            } else if ($cached_exists) {
                hd_debug_print("Description parser is not available from $url, cached copy kept for 12 hours");
                touch($cached_file, $now - self::DESC_PARSER_CACHE_TTL + self::DESC_PARSER_RETRY_TTL);
            } else {
                hd_debug_print("Description parser is not available from $url, next try in 12 hours");
                touch($failed_marker, $now);
            }
        }

        $cached_rev = file_exists($cached_file) ? self::get_desc_parser_revision(file_get_contents($cached_file)) : false;
        if ($cached_rev !== false && $cached_rev > $installed_rev) {
            $parser_file = $cached_file;
        }

        hd_debug_print("Load description parser: $parser_file");
        require_once $parser_file;
    }

    /**
     * Revision of the description parser source or false if the source is not usable by this plugin:
     * it is included as code, so a truncated or foreign file would break the whole plugin
     *
     * @param string|bool $content
     * @return int|bool
     */
    protected static function get_desc_parser_revision($content)
    {
        if (empty($content)
            || strpos($content, '<?php') !== 0
            || substr(rtrim($content), -strlen(self::DESC_PARSER_END)) !== self::DESC_PARSER_END
            || !preg_match('/^class Desc_Parser\b/m', $content)
            || !preg_match('/^\s*const API = (\d+);/m', $content, $m) || (int)$m[1] !== self::DESC_PARSER_API
            || !preg_match('/^\s*const REVISION = (\d+);/m', $content, $m)) {
            return false;
        }

        return (int)$m[1];
    }

    /**
     * Clean up the program description and extract extended epg fields from it (Desc_Parser)
     *
     * @param string $raw_descr
     * @param string $icon
     * @param bool $ext_epg
     * @return array
     */
    public static function reformat_description($raw_descr, $icon, $ext_epg)
    {
        self::init_desc_parser();
        $parsed = Desc_Parser::reformat('', $raw_descr, $icon);

        $result = array();
        if ($ext_epg) {
            $result = $parsed;
            unset($result[PluginTvExtEpgProgram::title], $result[PluginTvExtEpgProgram::desc]);
        }

        $result[PluginTvEpgProgram::description] = $parsed[PluginTvExtEpgProgram::desc];
        $result[PluginTvEpgProgram::icon_url] = $parsed[PluginTvExtEpgProgram::main_icon];

        return $result;
    }

    /**
     * Import indexing log to plugin logs
     *
     * @return bool true if import successful and no other active locks, false if any active source is locked
     */
    public function import_indexing_log()
    {
        $has_locks = false;
        foreach ($this->indexer->get_active_sources()->get_keys() as $hash) {
            if ($this->indexer->is_index_locked($hash)) {
                $has_locks = true;
                continue;
            }

            $index_log = $this->indexer->get_cache_dir() . "{$hash}_indexing.log";
            if (file_exists($index_log)) {
                hd_debug_print("Read epg indexing log $index_log...");
                hd_debug_print_separator();
                $logfile = @file_get_contents($index_log);
                foreach (explode(PHP_EOL, $logfile) as $l) {
                    hd_print(preg_replace("|^\[.+\]\s(.*)$|", "$1", rtrim($l)));
                }
                hd_debug_print_separator();
                hd_debug_print("Read finished");
            }
            safe_unlink($index_log);
        }

        return !$has_locks;
    }

    /**
     * @return Epg_Indexer
     */
    public function get_indexer()
    {
        return $this->indexer;
    }

    /**
     * returns list of requested epg when indexing in process
     *
     * @return array
     */
    public function get_delayed_epg()
    {
        return $this->delayed_epg;
    }

    /**
     * clear all delayed epg
     */
    public function clear_delayed_epg()
    {
        $this->delayed_epg = array();
    }

    ///////////////////////////////////////////////////////////////////////////////
    /// protected methods

    /**
     * @param Channel $channel
     * @param int $day_start_ts
     * @return array
     */
    protected function getFakeEpg(Channel $channel, $day_start_ts)
    {
        $day_epg = array();
        if (($this->flags & EPG_FAKE_EPG) && $channel->get_archive() !== 0) {
            hd_debug_print("Create fake data for non existing EPG data");
            for ($start = $day_start_ts, $n = 1; $start <= $day_start_ts + 86400; $start += 3600, $n++) {
                $day_epg[$start][PluginTvEpgProgram::end_tm_sec] = $start + 3600;
                $day_epg[$start][PluginTvEpgProgram::name] = TR::load('fake_epg_program') . " $n";
                $day_epg[$start][PluginTvEpgProgram::description] = '';
            }
        } else {
            hd_debug_print("No EPG for channel: {$channel->get_id()}");
        }

        return $day_epg;
    }

    ///////////////////////////////////////////////////////////////////////////////
    /// static methods

    /**
     * Sets the end of the programmes without 'stop' (optional in XMLTV): the start of the next one,
     * one hour for the last one. Programmes that end before the day are dropped.
     *
     * @param array $day_items start => programme, end_tm_sec null for an unknown end
     * @param int $day_start_ts
     * @return array
     */
    public static function close_open_ends($day_items, $day_start_ts)
    {
        ksort($day_items);
        $starts = array_keys($day_items);
        $result = array();
        foreach ($starts as $i => $start) {
            $item = $day_items[$start];
            if (is_null($item[PluginTvEpgProgram::end_tm_sec])) {
                $item[PluginTvEpgProgram::end_tm_sec] = isset($starts[$i + 1]) ? $starts[$i + 1] : $start + 3600;
            }

            // kept by the day filter only because its end was unknown
            if ($item[PluginTvEpgProgram::end_tm_sec] < $day_start_ts) continue;

            $result[$start] = $item;
        }

        return $result;
    }

    /**
     * @param DOMElement $node
     * @param string $name
     * @return string
     */
    public static function get_node_value($node, $name)
    {
        $value = '';
        foreach ($node->getElementsByTagName($name) as $element) {
            if (!empty($element->nodeValue)) {
                $value = $element->nodeValue;
                break;
            }
        }

        return $value;
    }

    /**
     * @param DOMElement $node
     * @param string $name
     * @return array
     */
    public static function get_node_values($node, $name)
    {
        $values = array();
        foreach ($node->getElementsByTagName($name) as $element) {
            if (!empty($element->nodeValue)) {
                $values[] = $element->nodeValue;
            }
        }

        return $values;
    }

    protected static function get_node_attribute($node, $name, $attribute)
    {
        $value = '';
        foreach ($node->getElementsByTagName($name) as $element) {
            $value = $element->getAttribute($attribute);
            break;
        }

        return $value;
    }
}
