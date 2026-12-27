<?php
///////////////////////////////////////////////////////////////////////////

require_once 'lib/abstract_vod.php';
require_once 'lib/movie.php';
require_once 'lib/default_dune_plugin.php';

///////////////////////////////////////////////////////////////////////////

class Starnet_Vod extends Abstract_Vod
{
    const PARAM_NEWUI = 'newui';
    const VOD_FAVORITES_LIST = 'vod_favorite_items';
    const VOD_HISTORY_ITEMS = 'vod_history_items';

    /**
     * @var Default_Dune_Plugin
     */
    protected $plugin;

    /**
     * @var Ordered_Array
     */
    protected $fav_movie_ids;

    /**
     * @var array
     */
    protected $history_items;

    /**
     * The favorites or the history have changed: the catalog in the top menu has to be updated,
     * see Default_Dune_Plugin::handle_user_input()
     *
     * @var bool
     */
    public $local_changed = false;

    /**
     * @var Vod_Category[]|null
     */
    protected $category_list;

    /**
     * @param Default_Dune_Plugin $plugin
     */
    public function __construct(Default_Dune_Plugin $plugin)
    {
        $this->plugin = $plugin;
    }

    ///////////////////////////////////////////////////////////////////////

    /**
     * @inheritDoc
     * @throws Exception
     */
    public function try_load_movie($movie_id)
    {
        $movie = $this->plugin->config->TryLoadMovie($movie_id);
        if (!is_null($movie)) {
            $this->set_cached_movie($movie);
        }
    }

    /**
     * @inheritDoc
     */
    public function clear_movie_cache()
    {
        parent::clear_movie_cache();

        $this->fav_movie_ids = null;
        $this->history_items = null;
    }

    /**
     * Categories of the provider for the NewUI catalog, read once. Unlike the category list screen it can be opened
     * without the plugin screens before it (from the top menu), so the account data are requested here
     *
     * @return Vod_Category[]|null null - the media library is not available
     */
    public function get_categories()
    {
        if ($this->category_list !== null) {
            return $this->category_list;
        }

        $config = $this->plugin->config;
        if (!$config->is_vod_enabled()) {
            hd_debug_print("VOD not supported or disabled");
            return null;
        }

        try {
            if ($config->is_vod_account_required()) {
                if (!$this->plugin->is_account_set()) {
                    hd_debug_print("Account data not set");
                    return null;
                }
                // account info, provider token etc.
                $this->plugin->tv->load_channels();
            }

            $category_list = null;
            $category_index = null;
            if (!$config->fetchVodCategories($category_list, $category_index) || empty($category_list)) {
                hd_debug_print("Error: Fetch categories");
                return null;
            }
        } catch (Exception $ex) {
            print_backtrace_exception($ex);
            return null;
        }

        $this->category_list = $category_list;
        return $this->category_list;
    }

    /**
     * The url of a VOD screen for the NewUI media library of the top menu: the same screens opened from the classic
     * interface stay classic, see Default_Dune_Plugin::get_screen_by_url()
     *
     * @param string $media_url
     * @param bool $newui false - the url is not changed
     * @return string
     */
    public static function newui_url($media_url, $newui = true)
    {
        return $newui ? MediaURL::encode(array_merge(json_decode($media_url, true), array(self::PARAM_NEWUI => 1))) : $media_url;
    }

    /**
     * @param MediaURL|string|null $media_url
     * @return bool
     */
    public static function is_newui_url($media_url)
    {
        if (is_string($media_url)) {
            $media_url = MediaURL::decode($media_url);
        }

        return !is_null($media_url) && isset($media_url->{self::PARAM_NEWUI});
    }

    /**
     * @return void
     */
    public function clear_categories()
    {
        $this->category_list = null;
    }

    /**
     * @return bool
     */
    public function is_movie_page_supported()
    {
        return $this->plugin->config->get_feature(Plugin_Constants::VOD_ENGINE) !== "None";
    }

    ///////////////////////////////////////////////////////////////////////
    // Favorites.

    /**
     * @return Ordered_Array
     */
    public function get_favorite_movie_ids()
    {
        if ($this->fav_movie_ids === null) {
            $this->load_favorites();
        }

        return $this->fav_movie_ids;
    }

    /**
     * @param Ordered_Array $fav_movie_ids
     */
    public function set_movie_favorites($fav_movie_ids)
    {
        $this->fav_movie_ids = $fav_movie_ids;
        $this->save_movie_favorites();
    }

    /**
     * @param string $movie_id
     * @return bool
     */
    public function is_favorite_movie_id($movie_id)
    {
        if (!$this->is_favorites_supported()) {
            hd_debug_print("Favorites not supported");
            return false;
        }

        $fav_movie_ids = $this->get_favorite_movie_ids();
        return !is_null($fav_movie_ids) && $fav_movie_ids->in_order($movie_id);
    }

    /**
     * This function is responsible for the following:
     *  - $this->fav_movie_ids should be initialized with array of movie
     *  ids
     *  - each of these movie ids should have loaded ShortMovie in
     *  short_movie_by_id map.
     *
     */
    protected function load_favorites()
    {
        $fav_movie_ids = HD::get_data_items(self::VOD_FAVORITES_LIST . "_" . $this->plugin->config->get_vod_template_name());
        $this->fav_movie_ids = new Ordered_Array($fav_movie_ids);
        hd_debug_print("Movies loaded from favorites: " . $this->fav_movie_ids->size());
    }

    /**
     * This function should not fail.
     * @return void
     */
    public function save_movie_favorites()
    {
        $path = self::VOD_FAVORITES_LIST . "_" . $this->plugin->config->get_vod_template_name();
        $fav_movie_ids = $this->get_favorite_movie_ids();
        if ($fav_movie_ids->size() === 0) {
            HD::erase_data_items($path);
        } else {
            HD::put_data_items($path, $fav_movie_ids->get_order());
        }
    }

    /**
     * Every favorite is shown in the favorites folder even when its movie info can't be loaded
     * (the screen draws a "no film info" placeholder), so MOVE_UP/MOVE_DOWN always moves the item
     * exactly one visible slot and needs no visible-aware filtering.
     * @param string $fav_op_type
     * @param string $movie_id
     * @return array
     */
    public function change_vod_favorites($fav_op_type, $movie_id)
    {
        hd_debug_print(null, true);

        switch ($fav_op_type) {
            case PLUGIN_FAVORITES_OP_ADD:
                if ($this->get_favorite_movie_ids()->add_item($movie_id)) {
                    hd_debug_print("Movie id: $movie_id added to favorites");
                }
                break;

            case PLUGIN_FAVORITES_OP_REMOVE:
                if ($this->get_favorite_movie_ids()->remove_item($movie_id)) {
                    hd_debug_print("Movie id: $movie_id removed from favorites");
                }
                break;

            case ACTION_ITEMS_CLEAR:
                hd_debug_print("Movie favorites cleared");
                $this->get_favorite_movie_ids()->clear();
                break;

            case PLUGIN_FAVORITES_OP_MOVE_UP:
                $this->get_favorite_movie_ids()->arrange_item($movie_id, Ordered_Array::UP);
                break;

            case PLUGIN_FAVORITES_OP_MOVE_DOWN:
                $this->get_favorite_movie_ids()->arrange_item($movie_id, Ordered_Array::DOWN);
                break;
            default:
                return null;
        }

        $this->local_changed = true;

        // Persist immediately: moves/deletes must survive leaving the screen without RETURN.
        $this->save_movie_favorites();

        $url = Starnet_Vod_Favorites_Screen::get_media_url_str();
        return Action_Factory::invalidate_folders(array($url, self::newui_url($url)));
    }

    /**
     * @return bool
     */
    public function is_favorites_supported()
    {
        return $this->plugin->config->get_feature(Plugin_Constants::VOD_ENGINE) !== "None";
    }

    ///////////////////////////////////////////////////////////////////////
    // History.

    protected function do_save_history_movies()
    {
        $path = $this->plugin->get_history_path(self::VOD_HISTORY_ITEMS . "_" . $this->plugin->config->get_vod_template_name());
        $history_items = $this->get_history_movies();
        if (empty($history_items)) {
            HD::erase_items($path);
        } else {
            HD::put_items($path, $history_items);
        }
    }

    protected function load_history()
    {
        $filename = self::VOD_HISTORY_ITEMS . "_" . $this->plugin->config->get_vod_template_name();
        $this->history_items = HD::get_items($this->plugin->get_history_path($filename));
        hd_debug_print("movies loaded from history: " . count($this->history_items));
    }

    /**
     * @return array
     */
    public function get_history_movies()
    {
        if ($this->history_items === null) {
            $this->load_history();
        }


        return $this->history_items;
    }

    /**
     * @param array $history_items
     */
    public function set_history_movies($history_items)
    {
        $this->history_items = $history_items;
        $this->local_changed = true;
        $this->do_save_history_movies();
    }

    public function add_movie_to_history($id, $series_idx, $item)
    {
        hd_debug_print("add movie to history: id: $id, series: $series_idx", true);

        // the last viewed movie goes first, the oldest ones are dropped from the end
        $history_items = $this->get_history_movies();
        $movie_items = isset($history_items[$id]) ? $history_items[$id] : array();
        unset($history_items[$id]);
        $movie_items[$series_idx] = $item;
        $history_items = array($id => $movie_items) + $history_items;

        while (count($history_items) > 64) {
            array_pop($history_items);
        }

        $this->set_history_movies($history_items);
    }

    /**
     * @param string $movie_id
     * @return array series id => viewing, Movie::WATCHED_*
     */
    public function get_movie_history($movie_id)
    {
        $history_items = $this->get_history_movies();
        return isset($history_items[$movie_id]) && is_array($history_items[$movie_id]) ? $history_items[$movie_id] : array();
    }

    /**
     * The last viewing of the movie
     *
     * @param string $movie_id
     * @return array|null series id, viewing (Movie::WATCHED_*)
     */
    public function get_last_viewed($movie_id)
    {
        $last_id = null;
        $last = null;
        foreach ($this->get_movie_history($movie_id) as $series_id => $item) {
            if (!is_array($item)) continue;

            if (is_null($last) || safe_get_value($item, Movie::WATCHED_DATE, 0) > safe_get_value($last, Movie::WATCHED_DATE, 0)) {
                $last_id = (string)$series_id;
                $last = $item;
            }
        }

        return is_null($last) ? null : array($last_id, $last);
    }

    /**
     * @param array $item Movie::WATCHED_*
     * @return array|null position, duration in seconds; null - watched to the end or nothing is known
     */
    public static function get_viewed_position($item)
    {
        $duration = (int)safe_get_value($item, Movie::WATCHED_DURATION, 0);
        if (!empty($item[Movie::WATCHED_FLAG]) || $duration <= 0) {
            return null;
        }

        return array(max(0, min((int)safe_get_value($item, Movie::WATCHED_POSITION, 0), $duration)), $duration);
    }

    /**
     * @param string $movie_id
     * @param string $series_id
     * @return void
     */
    public function remove_series_from_history($movie_id, $series_id)
    {
        $history_items = $this->get_history_movies();
        unset($history_items[$movie_id][$series_id]);
        if (empty($history_items[$movie_id])) {
            unset($history_items[$movie_id]);
        }

        $this->set_history_movies($history_items);
    }

    public function remove_movie_from_history($id)
    {
        $history_items = $this->get_history_movies();
        unset($history_items[$id]);

        $this->set_history_movies($history_items);
    }
}
