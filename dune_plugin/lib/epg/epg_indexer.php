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
require_once 'lib/curl_wrapper.php';
require_once 'lib/perf_collector.php';

/**
 * Cache of the XMLTV sources: download, indexing by the native indexer, access to the indexes (SQLite)
 */
class Epg_Indexer
{
    const INDEX_CHANNELS = 'epg_channels';
    const INDEX_ENTRIES = 'epg_entries';
    const INDEX_EXT = '.db';

    /**
     * native indexer in bin/, it creates and fills all tables of the index
     */
    const INDEX_HELPER = 'xmltv_indexer';

    /**
     * path where cache is stored
     * @var string
     */
    protected $cache_dir;

    /**
     * @var SQLite3[]
     */
    protected $epg_db = array();

    /**
     * @var Hashed_Array<string, Cache_Parameters>
     */
    protected $active_sources;

    /**
     * @var Curl_Wrapper
     */
    protected $curl_wrapper;

    /**
     * @var int
     */
    protected $pid = 0;

    /**
     * Nesting depth of set_index_locked() per source hash for the current process
     * @var array
     */
    protected $lock_depth = array();

    /**
     * @var Perf_Collector
     */
    protected $perf;

    public function __construct()
    {
        $this->curl_wrapper = new Curl_Wrapper();
        $this->perf = new Perf_Collector();
        $this->active_sources = new Hashed_Array();
    }

    /**
     * @param string $cache_dir
     */
    public function init($cache_dir)
    {
        $this->cache_dir = get_slash_trailed_path($cache_dir);
        create_path($this->cache_dir);

        hd_debug_print("Indexer engine: " . get_class($this));
        hd_debug_print("Cache dir: $this->cache_dir");
        hd_debug_print("Storage space in cache dir: " . HD::get_storage_size($this->cache_dir));
    }

    /**
     * @param int $pid
     * @return void
     */
    public function set_pid($pid)
    {
        $this->pid = $pid;
    }

    /**
     * @return int
     */
    public function get_pid()
    {
        return $this->pid;
    }

    /**
     * @return Curl_Wrapper
     */
    public function get_curl_wrapper()
    {
        return $this->curl_wrapper;
    }

    /**
     * @param Hashed_Array<string, Cache_Parameters> $urls
     * @return void
     */
    public function set_active_sources($urls)
    {
        $this->active_sources = $urls;
        if ($this->active_sources->size() === 0) {
            hd_debug_print("No XMLTV source selected");
        } else {
            hd_debug_print("XMLTV sources selected: $this->active_sources");
        }
    }

    /**
     * @return Hashed_Array<string, Cache_Parameters>
     */
    public function get_active_sources()
    {
        return $this->active_sources;
    }

    /**
     * @return string
     */
    public function get_cache_dir()
    {
        return $this->cache_dir;
    }

    /**
     * Indexing xmltv file to make channel to display-name map and collect picons for channels.
     * This function called from script only and plugin not available in this call
     *
     * @param string $hash
     * @return void
     */
    public function index_all($hash)
    {
        /** @var Cache_Parameters $source */
        $source = $this->active_sources->get($hash);
        if ($source === null || empty($source->url)) {
            hd_debug_print("Source not found or XMTLV EPG url not set");
            return;
        }

        if ((int)$source->ttl === -2) {
            hd_debug_print("Source $hash disabled: $source->url");
            return;
        }

        hd_debug_print("Processing source: " . json_format_unescaped($source), true);

        // locks left by killed indexing processes must not block indexing forever
        $this->clear_stalled_locks();
        if ($this->is_index_locked_by_other($hash)) {
            hd_debug_print("Source $hash is indexing or downloading by other process, skipped");
            return;
        }

        // Hold the lock for the whole check/download/index sequence.
        // Without it the plugin sees 'no lock' and 'no indexes' between the steps
        // and reports 'EPG not indexed' instead of 'EPG is not ready'.
        $this->set_index_locked($hash, true);

        try {
            $res = $this->is_xmltv_cache_valid($hash, $source);
            hd_debug_print("cache valid status: $res", true);
            switch ($res) {
                case 1:
                    // downloaded xmltv file not exists or expired
                    // indexes are removed by download_xmltv_source only if a new file was downloaded
                    hd_debug_print("Download and indexing xmltv source: $source->url", true);
                    if ($this->download_xmltv_source($hash, $source) === 1) {
                        $this->index_xmltv_source($hash);
                    }
                    break;
                case 2:
                    // downloaded xmltv file exists, not expired but indexes not valid
                    hd_debug_print("Indexing xmltv source: $source->url", true);
                    $this->remove_all_indexes($hash);
                    $this->index_xmltv_source($hash);
                    break;
                default:
                    break;
            }
        } catch (Exception $ex) {
            print_backtrace_exception($ex);
        }

        $this->set_index_locked($hash, false);
    }

    /**
     * Checks if xmltv source cached and not expired.
     * if xmltv url not set return -1 and set_last_error contains error message
     * if downloaded xmltv file exists and all indexes are present return 0
     * if downloaded xmltv file not exists or expired return 1
     * if downloaded xmltv file exists, not expired but indexes are not complete return 2
     *
     * @param string $hash
     * @param Cache_Parameters $source
     * @return int
     */
    public function is_xmltv_cache_valid($hash, $source)
    {
        hd_debug_print();

        HD::set_last_error("xmltv_last_error", null);
        $cached_file = $this->get_cache_filename($hash);
        hd_debug_print("Checking cached xmltv file: $cached_file");
        if (!file_exists($cached_file)) {
            hd_debug_print("Cached xmltv file not exist");
            return 1;
        }

        $check_time_file = filemtime($cached_file);
        hd_debug_print("Xmltv cache last modified: " . date("Y-m-d H:i", $check_time_file));

        $expired = true;

        if ((int)$source->ttl === -1) {
            if ($this->curl_wrapper->check_is_expired($source->url)) {
                Curl_Wrapper::clear_cached_etag($source->url);
            } else {
                $expired = false;
            }
        } else if (filesize($cached_file) !== 0) {
            $max_cache_time = 3600 * 24 * (float)$source->ttl;
            if ($check_time_file && $check_time_file + $max_cache_time > time()) {
                $expired = false;
            }
        }

        if ($expired) {
            hd_debug_print("Xmltv cache expired.");
            return 1;
        }

        hd_debug_print("Cached file: $cached_file is not expired");
        $indexed = $this->get_indexes_info($hash);

        // the indexer fills both tables in one pass, an empty or missing table means that it was interrupted
        if ($indexed[self::INDEX_CHANNELS] > 0 && $indexed[self::INDEX_ENTRIES] > 0) {
            hd_debug_print("All Xmltv indexes are valid");
            return 0;
        }

        hd_debug_print("Xmltv cache indexes are invalid");
        return 2;
    }

    /**
     * @param string $hash
     * @param string $ext
     * @return string
     */
    public function get_cache_filename($hash, $ext = ".xmltv")
    {
        return $this->cache_dir . $hash . $ext;
    }

    /**
     * Download XMLTV source.
     *
     * @param string $hash
     * @param Cache_Parameters $source
     * @return int
     */
    public function download_xmltv_source($hash, $source)
    {
        if ($this->is_index_locked_by_other($hash)) {
            hd_debug_print("File is indexing or downloading, skipped");
            return 0;
        }

        hd_debug_print_separator();

        $ret = -1;
        // the cached file is only removed once a new one has been downloaded: a failed download
        // (network down, server error) keeps the old file and its indexes usable
        $replaced = false;
        $this->perf->reset('start');

        hd_debug_print("Storage space in cache dir: " . HD::get_storage_size($this->cache_dir));
        $cached_file = $this->get_cache_filename($hash);
        $tmp_filename = $cached_file . '.tmp';
        safe_unlink($tmp_filename);

        try {
            HD::set_last_error("xmltv_last_error", null);
            $this->set_index_locked($hash, true);

            if (preg_match("/jtv.?\.zip$/", basename($source->url))) {
                throw new Exception("Unsupported EPG format (JTV)");
            }

            $expired = $this->curl_wrapper->check_is_expired($source->url) || !file_exists($cached_file);
            if (!$expired) {
                hd_debug_print("File not changed, using cached file: $cached_file");
                $this->set_index_locked($hash, false);
                return 1;
            }

            Curl_Wrapper::clear_cached_etag($source->url);
            if (!$this->curl_wrapper->download_file($source->url, $tmp_filename, true)) {
                throw new Exception("Ошибка скачивания $source->url\n\n" . $this->curl_wrapper->get_raw_response_headers());
            }

            if ($this->curl_wrapper->get_http_code() !== 200) {
                throw new Exception("Ошибка скачивания $source->url\n\n" . $this->curl_wrapper->get_raw_response_headers());
            }

            $file_time = filemtime($tmp_filename);
            $dl_time = $this->perf->getReportItemCurrent(Perf_Collector::TIME);
            $file_size = filesize($tmp_filename);
            $bps = $file_size / max($dl_time, 0.001);
            $si_prefix = array('B/s', 'KB/s', 'MB/s');
            $base = 1024;
            $class = min((int)log($bps, $base), count($si_prefix) - 1);
            $class = max($class, 0);
            $speed = sprintf('%1.2f', $bps / pow($base, $class)) . ' ' . $si_prefix[$class];

            hd_debug_print("Last changed time of local file: " . date("Y-m-d H:i", $file_time));
            hd_debug_print("Download $file_size bytes of xmltv source $source->url done in: $dl_time secs (speed $speed)");

            $replaced = true;
            safe_unlink($cached_file);

            $this->perf->setLabel('unpack');

            $handle = fopen($tmp_filename, "rb");
            $hdr = fread($handle, 8);
            fclose($handle);

            if (0 === mb_strpos($hdr, "\x1f\x8b\x08")) {
                hd_debug_print("GZ signature: " . bin2hex(substr($hdr, 0, 3)), true);
                $gz_filename = $cached_file . '.gz';
                if (!rename($tmp_filename, $gz_filename)) {
                    throw new Exception("Failed to rename $tmp_filename to $gz_filename");
                }
                $tmp_filename = $gz_filename;
                hd_debug_print("ungzip $tmp_filename to $cached_file");
                $cmd = "gzip -d " . shell_quote($tmp_filename) . " 2>&1";
                $out = system($cmd, $ret);
                if ($ret > 1) {
                    throw new Exception("Failed to unpack $tmp_filename (error code: $ret)\n$out");
                }
                if ($ret === 1 && file_exists($cached_file)) {
                    hd_debug_print("Unpack $tmp_filename with error code: $ret\n$out");
                }
                clearstatcache();
                $size = filesize($cached_file);
                if ($size === 0) {
                    unlink($cached_file);
                    throw new Exception("Unpacked file empty!");
                }
                touch($cached_file, $file_time);
                hd_debug_print("$size bytes ungzipped to $cached_file in "
                    . $this->perf->getReportItemCurrent(Perf_Collector::TIME, 'unpack')
                    . " secs");
            } else if (0 === mb_strpos($hdr, "\x50\x4b\x03\x04")) {
                hd_debug_print("ZIP signature: " . bin2hex(substr($hdr, 0, 4)), true);
                hd_debug_print("unzip $tmp_filename to $cached_file");
                // unpack to separate folder to find out the name of unpacked file
                $unzip_dir = $cached_file . '_unzip';
                self::remove_dir($unzip_dir);
                if (!create_path($unzip_dir)) {
                    throw new Exception("Failed to create folder $unzip_dir");
                }

                $cmd = "unzip -oq " . shell_quote($tmp_filename) . " -d " . shell_quote($unzip_dir) . " 2>&1";
                $out = system($cmd, $ret);
                safe_unlink($tmp_filename);
                clearstatcache();

                $unpacked = array();
                $files = glob($unzip_dir . '/*');
                if (!empty($files)) {
                    foreach ($files as $file) {
                        if (is_file($file)) {
                            $unpacked[] = $file;
                        }
                    }
                }

                if ($ret !== 0 || count($unpacked) !== 1) {
                    self::remove_dir($unzip_dir);
                    if ($ret !== 0) {
                        throw new Exception("Failed to unpack $tmp_filename (error code: $ret)\n$out");
                    }
                    if (empty($unpacked)) {
                        throw new Exception(TR::load('err_empty_zip__1', $tmp_filename));
                    }
                    throw new Exception("Too many files in zip archive, wrong format??!\n" . implode(PHP_EOL, $unpacked));
                }

                hd_debug_print("unpacked file: $unpacked[0]");
                $moved = rename($unpacked[0], $cached_file);
                self::remove_dir($unzip_dir);
                if (!$moved) {
                    throw new Exception("Failed to rename $unpacked[0] to $cached_file");
                }
                $size = filesize($cached_file);
                touch($cached_file, $file_time);
                hd_debug_print("$size bytes unzipped to $cached_file in " . $this->perf->getReportItemCurrent(Perf_Collector::TIME, 'unpack') . " secs");
            } else if (false !== mb_strpos($hdr, "<?xml")) {
                hd_debug_print("XML signature: " . substr($hdr, 0, 5), true);
                hd_debug_print("rename $tmp_filename to $cached_file");
                rename($tmp_filename, $cached_file);
                $size = filesize($cached_file);
                touch($cached_file, $file_time);
                hd_debug_print("$size bytes stored to $cached_file in " . $this->perf->getReportItemCurrent(Perf_Collector::TIME, 'unpack') . " secs");
            } else {
                hd_debug_print("Unknown signature: " . bin2hex($hdr), true);
                throw new Exception(TR::load('err_unknown_file_type'));
            }

            $ret = 1;
            // indexes of the old file are dropped while the lock is still held
            $this->remove_all_indexes($hash);
            $this->set_index_locked($hash, false);
        } catch (Exception $ex) {
            print_backtrace_exception($ex);
            safe_unlink($tmp_filename);
            if ($replaced || !file_exists($cached_file)) {
                safe_unlink($cached_file);
                // cached file is removed, indexes of it are not valid anymore
                $this->remove_all_indexes($hash);
            } else {
                hd_debug_print("Download failed, previously cached file is kept: $cached_file");
            }
            $this->set_index_locked($hash, false);
        }

        hd_debug_print_separator();

        return $ret;
    }

    /**
     * @param string $hash
     * @return bool
     */
    public function is_index_locked($hash)
    {
        $dirs = glob($this->cache_dir . $hash . '_*.lock', GLOB_ONLYDIR);
        return !empty($dirs);
    }

    /**
     * @return bool|array
     */
    public function is_any_index_locked()
    {
        $locks = array();
        $dirs = array();
        if ($this->active_sources->size() === 0) {
            $dirs = glob($this->cache_dir . '*_*.lock', GLOB_ONLYDIR);
        } else {
            foreach ($this->active_sources as $key => $value) {
                $dirs = safe_merge_array($dirs, glob($this->cache_dir . $key . '_*.lock', GLOB_ONLYDIR));
            }
        }

        foreach ($dirs as $dir) {
            $locks[] = basename($dir);
        }
        return empty($locks) ? false : $locks;
    }

    /**
     * Is source locked by any process except the current one
     *
     * @param string $hash
     * @return bool
     */
    public function is_index_locked_by_other($hash)
    {
        $own_lock = basename($this->get_cache_filename($hash, "_$this->pid.lock"));
        $dirs = glob($this->cache_dir . $hash . '_*.lock', GLOB_ONLYDIR);
        if (!empty($dirs)) {
            foreach ($dirs as $dir) {
                if (basename($dir) !== $own_lock) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Lock is reentrant: nested lock/unlock pairs of the same process keep the lock
     * until the outermost unlock.
     *
     * @param string $hash
     * @param bool $lock
     */
    public function set_index_locked($hash, $lock)
    {
        $lock_dir = $this->get_cache_filename($hash, "_$this->pid.lock");
        $depth = isset($this->lock_depth[$hash]) ? $this->lock_depth[$hash] : 0;
        if ($lock) {
            $this->lock_depth[$hash] = $depth + 1;
            if ($depth > 0 && is_dir($lock_dir)) {
                return;
            }

            if (!create_path($lock_dir, 0644)) {
                hd_debug_print("Directory '$lock_dir' was not created");
            } else {
                hd_debug_print("Lock $lock_dir");
            }
            return;
        }

        if ($depth > 1) {
            $this->lock_depth[$hash] = $depth - 1;
            return;
        }

        unset($this->lock_depth[$hash]);
        if (is_dir($lock_dir)) {
            hd_debug_print("Unlock $lock_dir");
            self::remove_dir($lock_dir);
        }
    }

    /**
     * clear memory cache and cache for selected filename (hash) mask
     *
     * @return void
     */
    public function clear_all_epg_files()
    {
        hd_debug_print(null, true);
        Curl_Wrapper::save_cached_etags(array());
        $this->clear_memory_index();

        if (empty($this->cache_dir)) {
            return;
        }

        $dirs = glob($this->cache_dir . "*_*.lock", GLOB_ONLYDIR);
        $locks = array();
        foreach ($dirs as $dir) {
            hd_debug_print("Found locks: $dir");
            $locks[] = $dir;
        }

        if (!empty($locks)) {
            foreach ($locks as $lock) {
                $ar = explode('_', basename($lock));
                $pid = (int)end($ar);

                if ($pid !== 0 && send_process_signal($pid, 0)) {
                    hd_debug_print("Kill process $pid");
                    // its children first: the native indexer would go on writing the removed files
                    shell_exec("pkill -9 -P $pid >/dev/null 2>&1");
                    send_process_signal($pid, 9);
                    // give a time to terminate process
                    sleep(1);
                }
                hd_debug_print("Remove lock: $lock");
                self::remove_dir($lock);
            }
        }

        // cache dir can be selected by user, remove only files created by plugin
        hd_debug_print("clear epg files in: $this->cache_dir");
        $masks = array('*.xmltv', '*.xmltv.tmp', '*.xmltv.gz', '*.db', '*.db-journal', '*_indexing.log', '*.cache', 'curl_*');
        foreach ($masks as $mask) {
            $files = glob($this->cache_dir . $mask);
            if (empty($files)) continue;

            foreach ($files as $file) {
                safe_unlink($file);
            }
        }

        $dirs = glob($this->cache_dir . '*.xmltv_unzip', GLOB_ONLYDIR);
        if (!empty($dirs)) {
            foreach ($dirs as $dir) {
                self::remove_dir($dir);
            }
        }
        clearstatcache();
        hd_debug_print("Storage space in cache dir: " . HD::get_storage_size($this->cache_dir));
    }

    public function clear_stalled_locks()
    {
        $locks = $this->is_any_index_locked();
        if ($locks !== false) {
            foreach ($locks as $lock) {
                $ar = explode('_', $lock);
                $pid = (int)end($ar);

                if ($pid !== 0 && !send_process_signal($pid, 0)) {
                    hd_debug_print("Remove stalled lock: $lock");
                    self::remove_dir($this->cache_dir . $lock);
                }
            }
        }
    }

    /**
     * @param string $hash
     * @param Channel $channel
     * @return array
     */
    public function load_program_index($hash, $channel)
    {
        $channel_position = array();
        $table_ch = self::INDEX_CHANNELS;
        $table_pos = self::INDEX_ENTRIES;

        try {
            $db = $this->open_sqlite_db($hash);
            if (is_null($db)) {
                throw new Exception("Problem with open SQLite db! Possible url not set");
            }

            if (!$this->is_all_indexes_valid(array($table_ch, $table_pos), $hash)) {
                // indexing is not finished or failed, it is not an exceptional state
                hd_debug_print("EPG for $hash not indexed");
                return $channel_position;
            }

            $channel_title = $channel->get_title();
            // names and id's of the channel in the order of priority: EPG ID, channel ID, title
            $channel_ids = array_values($channel->get_epg_ids());

            $found = array();
            $placeHolders = implode(',', array_fill(0, count($channel_ids), '?'));
            $stm = $db->prepare("SELECT DISTINCT alias, channel_id FROM $table_ch WHERE alias IN ($placeHolders);");
            if ($stm !== false) {
                foreach ($channel_ids as $index => $val) {
                    $stm->bindValue($index + 1, mb_convert_case($val, MB_CASE_LOWER, "UTF-8"));
                }

                $res = $stm->execute();
                if (!$res) {
                    throw new Exception("Query failed for epg's: " . json_format_unescaped($channel_ids) . " ($channel_title)");
                }

                while ($row = $res->fetchArray(SQLITE3_NUM)) {
                    $found[(string)$row[0]][] = (string)$row[1];
                }
            }

            $epg_ids = array();
            foreach ($channel_ids as $val) {
                $epg_ids[] = $val;
                $alias = mb_convert_case($val, MB_CASE_LOWER, "UTF-8");
                if (isset($found[$alias])) {
                    $epg_ids = array_merge($epg_ids, $found[$alias]);
                }
            }

            $epg_ids = array_values(array_unique($epg_ids));
            hd_debug_print("Found epg_ids: " . json_format_unescaped($epg_ids), true);
            $channel_id = $channel->get_id();
            if (!empty($epg_ids)) {
                hd_debug_print("Load position indexes for: $channel_id ($channel_title)", true);
                $placeHolders = implode(',', array_fill(0, count($epg_ids), '?'));
                // grouped by channel id: one id can be split into several blocks (e.g. a feed written day by day),
                // other ids are alternative EPGs of the same channel and must not be mixed into one day
                $stmt = $db->prepare("SELECT channel_id, start, end FROM $table_pos WHERE channel_id IN ($placeHolders) ORDER BY channel_id, start;");
                if ($stmt !== false) {
                    foreach ($epg_ids as $index => $val) {
                        $stmt->bindValue($index + 1, $val);
                    }

                    $res = $stmt->execute();
                    if (!$res) {
                        throw new Exception("Query failed for epg's: " . json_format_unescaped($epg_ids) . " ($channel_title)");
                    }

                    $positions = array();
                    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
                        $row['channel_id'] = (string)$row['channel_id'];
                        $positions[$row['channel_id']][] = $row;
                    }

                    foreach ($epg_ids as $val) {
                        if (isset($positions[$val])) {
                            $channel_position = array_merge($channel_position, $positions[$val]);
                        }
                    }
                }
            }

            if (empty($channel_position)) {
                hd_debug_print("No positions for channel $channel_id ($channel_title) and epg id's: " . json_format_unescaped($epg_ids));
            }
        } catch (Exception $ex) {
            print_backtrace_exception($ex);
        }

        return $channel_position;
    }

    /**
     * Read one indexed block of the cached xmltv file.
     * php is 32-bit and can not seek past 2Gb, such blocks are read by the native indexer
     *
     * @param resource $handle
     * @param string $cached_file
     * @param int|string $start
     * @param int|float $length
     * @return string|false
     */
    public static function read_block($handle, $cached_file, $start, $length)
    {
        if ((float)$start + $length <= PHP_INT_MAX) {
            return fseek($handle, (int)$start) === 0 ? fread($handle, (int)$length) : false;
        }

        $block = shell_exec(sprintf('%s range %s %.0f %.0f',
            self::get_helper_cmd(), shell_quote($cached_file), (float)$start, $length));
        return empty($block) ? false : $block;
    }

    /**
     * Remove all indexes of the source
     *
     * @param string $hash
     */
    public function remove_all_indexes($hash)
    {
        if ($this->is_index_locked_by_other($hash)) {
            hd_debug_print("Unable to drop table because current index '$hash' is locked");
            return;
        }

        $db = $this->open_sqlite_db($hash);
        if (is_null($db)) {
            hd_debug_print("Problem with open SQLite db! Possible url not set");
            return;
        }

        foreach (array(self::INDEX_CHANNELS, self::INDEX_ENTRIES) as $name) {
            $db->exec("DROP TABLE IF EXISTS $name;");
        }
    }

    /**
     * Number of the indexed channels in every table, -1 if the table is absent or has an old structure
     *
     * @param string $hash
     * @return array
     */
    public function get_indexes_info($hash)
    {
        hd_debug_print(null, true);
        $result = array(self::INDEX_CHANNELS => -1, self::INDEX_ENTRIES => -1);
        $db = $this->open_sqlite_db($hash);
        if (is_null($db)) {
            hd_debug_print("Problem with open SQLite db! Possible url not set");
            return $result;
        }

        foreach ($result as $key => $name) {
            $res = $db->querySingle("SELECT sql FROM sqlite_master WHERE type='table' AND name='$key';");
            if (empty($res)) continue;

            if (stripos($res, 'STRING') !== false) {
                // indexed by old version with NUMERIC column affinity, force reindex
                hd_debug_print("Index $key has old schema");
                continue;
            }

            if ($key === self::INDEX_ENTRIES
                && !$db->querySingle("SELECT name FROM sqlite_master WHERE type='index' AND name='{$key}_idx';")) {
                // positions indexed by old version without lookup index, force reindex
                hd_debug_print("Lookup index for $key not exist");
                continue;
            }

            $result[$key] = (int)$db->querySingle("SELECT count(DISTINCT channel_id) FROM $key;");
        }
        return $result;
    }

    ///////////////////////////////////////////////////////////////////////////////
    /// protected methods

    /**
     * Build all indexes of the downloaded source by the native indexer.
     * It writes the database itself, both tables at once
     *
     * @param string $hash
     * @return bool
     */
    protected function index_xmltv_source($hash)
    {
        if ($this->is_index_locked_by_other($hash)) {
            hd_debug_print("File is indexing or downloading, skipped");
            return false;
        }

        $this->set_index_locked($hash, true);
        $this->perf->reset('reindex');

        // the database must not be opened here while the indexer writes it
        $this->clear_memory_index($hash);

        $cmd = sprintf('%s index %s %s 2>&1',
            self::get_helper_cmd(),
            shell_quote($this->get_cache_filename($hash)),
            shell_quote($this->get_cache_filename($hash, self::INDEX_EXT)));
        hd_debug_print("exec: $cmd", true);

        $out = array();
        $rc = -1;
        exec($cmd, $out, $rc);

        $this->perf->setLabel('end');
        $report = $this->perf->getFullReport();
        hd_debug_print(self::INDEX_HELPER . " exit code: $rc, {$report[Perf_Collector::TIME]} secs: " . trim(implode("\n", $out)));
        hd_debug_print("Storage space in cache dir after reindexing: " . HD::get_storage_size($this->cache_dir));

        if ($rc !== 0) {
            $this->remove_all_indexes($hash);
            HD::set_last_error("xmltv_last_error", TR::load('err_index_xmltv__1', $rc));
        }

        $this->set_index_locked($hash, false);
        hd_debug_print_separator();
        return $rc === 0;
    }

    /**
     * @return string
     */
    protected static function get_helper_cmd()
    {
        return get_bin_cmd(get_install_path('bin/' . self::INDEX_HELPER));
    }

    /**
     * Check is all indexes is valid
     *
     * @param array $names
     * @param string $hash
     * @return bool
     */
    protected function is_all_indexes_valid($names, $hash)
    {
        hd_debug_print(null, true);
        $db = $this->open_sqlite_db($hash);
        if (is_null($db)) {
            hd_debug_print("Problem with open SQLite db! Possible url not set");
            return false;
        }

        foreach ($names as $name) {
            if (!$db->querySingle("SELECT name FROM sqlite_master WHERE type='table' AND name='$name';")) {
                return false;
            }
        }
        return true;
    }

    /**
     * Close the database of the source, or all databases
     *
     * @param string $id
     * @return void
     */
    protected function clear_memory_index($id = '')
    {
        if (empty($id)) {
            foreach ($this->epg_db as $db) {
                $db->close();
            }
            $this->epg_db = array();
        } else if (isset($this->epg_db[$id])) {
            $this->epg_db[$id]->close();
            unset($this->epg_db[$id]);
        }
    }

    /**
     * open sqlite database
     * @param string $db_name
     * @return SQLite3|null
     */
    protected function open_sqlite_db($db_name)
    {
        if (empty($db_name)) {
            hd_debug_print("No handler for empty url!");
            return null;
        }
        if (!isset($this->epg_db[$db_name])) {
            $index_name = $this->get_cache_filename($db_name, self::INDEX_EXT);
            hd_debug_print("Open db: $index_name", true);
            $flags = SQLITE3_OPEN_READWRITE;
            if (!file_exists($index_name)) {
                $flags |= SQLITE3_OPEN_CREATE;
            }
            $this->epg_db[$db_name] = new SQLite3($index_name, $flags, '');
            $this->epg_db[$db_name]->busyTimeout(60);
        }

        return $this->epg_db[$db_name];
    }

    /**
     * Remove directory with content
     *
     * @param string $dir
     * @return void
     */
    protected static function remove_dir($dir)
    {
        if (!empty($dir) && is_dir($dir)) {
            shell_exec('rm -rf ' . shell_quote($dir));
            clearstatcache();
        }
    }
}
