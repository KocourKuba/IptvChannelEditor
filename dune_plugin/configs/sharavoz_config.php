<?php
require_once 'lib/default_config.php';
require_once 'lib/xtream/xtream_codes_api.php';

class sharavoz_config extends default_config
{
    /**
     * @var xtream_codes_api
     */
    protected $xtream;

    public function init_defaults()
    {
        parent::init_defaults();

        $this->xtream = new xtream_codes_api();
    }

    /**
     * @inheritDoc
     */
    public function GetAccountInfo($force = false)
    {
        // This is a dummy info taken from xtream codes api
        $this->xtream->init($this->GetVodListUrl(), $this->get_password(), $this->get_password(), $this);
        $this->xtream->reset_cache();
        hd_debug_print("Collect information from account: " . var_export($force, true));
        // {
        //     "user_info": {
        //     "username": "Yz23423fL234StQ",
        //     "password": "Yz23423fL234StQ",
        //     "message": "OK",
        //     "auth": 1,
        //     "status": "Active",
        //     "exp_date": 1782972755,
        //     "is_trial": "0",
        //     "active_cons": "0",
        //     "created_at": 1703229072,
        //     "max_connections": "1",
        //     "allowed_output_formats": [
        //             "m3u8",
        //             "ts",
        //             "mp4"
        //         ]
        //     },
        //     "server_info": {
        //             "url": "app.media24.cc",
        //         "port": "80",
        //         "https_port": "443",
        //         "server_protocol": "http",
        //         "rtmp_port": "8000",
        //         "timezone": "Europe/Moscow",
        //         "timestamp_now": 1706700536,
        //         "time_now": "2024-01-31 14:28:56"
        //     }
        // }

        $this->account_data = $this->xtream->get_auth();

        return $this->account_data;
    }

    /**
     * @inheritDoc
     */
    public function TryLoadMovie($movie_id)
    {
        hd_debug_print(null, true);
        hd_debug_print($movie_id);

        $arr = explode("_", $movie_id);
        $stream_id = isset($arr[0]) ? $arr[0] : $movie_id;
        $stream_type = isset($arr[1]) ? $arr[1] : xtream_codes_api::VOD;

        $item = $this->xtream->get_stream_info($stream_id, $stream_type);

        if ($item === false) {
            hd_debug_print("failed to load movie: $stream_id from: $stream_type");
            return null;
        }

        // VOD response
        //
        // {
        //    "info": {
        //        "kinopoisk_url": "https://www.kinopoisk.ru/film/1130339/",
        //        "name": "Дивизион",
        //        "o_name": "Дивизион",
        //        "cover_big": "https://avatars.mds.yandex.net/get-kinopoisk-image/1704946/adf2412f-0f8d-4090-9381-dd96b5d0fcfb/x1000",
        //        "movie_image": "https://avatars.mds.yandex.net/get-kinopoisk-image/1704946/adf2412f-0f8d-4090-9381-dd96b5d0fcfb/x1000",
        //        "releasedate": 2019,
        //        "episode_run_time": 0,
        //        "youtube_trailer": "",
        //        "director": "Родриго Монте, Висенте Аморин",
        //        "actors": "Эром Кордейру, Силвиу Гиндани
        //        "cast": "",
        //        "description": "В 1997 году Рио-де-Жанейро потрясла волна похищений людей.
        //        "plot": "В 1997 году Рио-де-Жанейро потрясла волна похищений людей.
        //        "age": "16+",
        //        "rating_mpaa": "",
        //        "rating_count_kinopoisk": "48",
        //        "country": "Бразилия",
        //        "genre": "боевик, триллер, драма, криминал",
        //        "backdrop_path": [],
        //        "tmdb_id": "476299",
        //        "rating": "7.9",
        //        "duration_secs": 0,
        //        "duration": null,
        //        "container_extension": "mp4"
        //    },
        // }

        // Serials response
        //
        //{
        //    "info": {
        //        "name": "Уэнсдэй",
        //        "cover": "http://static.media24.cc/static/posters/304d86b6aeab.jpeg",
        //        "releaseDate": "2022",
        //        "episode_run_time": 45,
        //        "youtube_trailer": null,
        //        "director": "Тим Бёртон, Джеймс Маршалл, Ганджа Монтейру",
        //        "cast": "Дженна Ортега
        //        "plot": "Уэнсдэй, дочь Гомеса и Мортиши Аддамс, учится в академии Nevermore.
        //        "last_modified": 1705606092,
        //        "genre": "фэнтези, комедия, криминал, детектив",
        //        "category_id": 3,
        //        "backdrop_path": null
        //    },
        //    "episodes": {
        //        "1": [
        //            {
        //                "id": 26032,
        //                "episode_num": 1,
        //                "series_id": 3,
        //                "title": "Дочь среды - сестра беды",
        //                "container_extension": "mp4",
        //                "movie_image": "http://static.media24.cc/static/posters/26032.jpeg",
        //                "info": {},
        //                "custom_sid": "",
        //                "added": 1656766454,
        //                "season": 1,
        //                "direct_source": ""
        //            },
        //    },
        //

        $info = $item->info;
        $age = self::get_data_variant($info, "age");
        $age_limit = empty($age) ? array() : array(TR::t('vod_screen_age_limit') => $age);

        $movie = new Movie($movie_id, $this->plugin);
        $movie->set_data(
            self::get_data_variant($info, "name"), // name,
            self::get_data_variant($info, "o_name"), // name_original,
            self::get_data_variant($info, array("plot", "description")),  // description,
            self::get_data_variant($info, array("movie_image", "cover")),  // poster_url,
            self::get_data_variant($info, array("duration", "episode_run_time")), // length_min,
            self::get_data_variant($info, array("releasedate", "releaseDate", "release_date")), // year,
            self::get_data_variant($info, "director"), // director_str,
            '', // scenario_str,
            self::get_data_variant($info, array("actors", "cast")), // actors_str,
            self::get_data_variant($info, "genre"), // genres_str,
            self::get_data_variant($info, "rating"), // rate_imdb,
            self::get_data_variant($info, "rating_count_kinopoisk"), // rate_kinopoisk,
            '', // rate_mpaa,
            self::get_data_variant($info, "country"), // country,
            '',
            array(),
            $age_limit // rate details
        );

        if ($stream_type === xtream_codes_api::VOD) {
            if (!empty($info->container_extension)) {
                $stream_id .= ".m3u8";
            }
            $url = $this->xtream->get_stream_url($stream_id);
            hd_debug_print("movie playback_url: $url", true);
            $movie->add_series_data(new Movie_Series($movie_id, $info->name, $url));
        } else if ($stream_type === xtream_codes_api::SERIES) {
            foreach ($item->episodes as $season_id => $season) {
                $movie_season = new Movie_Season($season_id);
                if (!empty($season->name)) {
                    $movie_season->description = $season->name;
                }
                $movie->add_season_data($movie_season);

                foreach ($season as $episode) {
                    $id = $episode->id;
                    if (!empty($episode->container_extension)) {
                        // sharavoz incorrect fills container_extension with mp4
                        // force to using m3u8 extension
                        $id .= ".m3u8";
                    }
                    $url = $this->xtream->get_stream_url($id);
                    hd_debug_print("episode playback_url: $url", true);
                    $movie_serie = new Movie_Series($episode->id, TR::t('vod_screen_series__1', $episode->episode_num), $url, $season_id);
                    $movie_serie->poster = $episode->movie_image;
                    if (!empty($episode->title)) {
                        $movie_serie->description = $episode->title;
                    }
                    $movie->add_series_data($movie_serie);
                }
            }
        }

        return $movie;
    }

    /**
     * @inheritDoc
     */
    public function fetchVodCategories(&$category_list, &$category_index)
    {
        hd_debug_print(null, true);

        $category_tree = array();
        $this->parse_categories(xtream_codes_api::VOD, $category_tree);
        $this->parse_categories(xtream_codes_api::SERIES, $category_tree);

        $category_count = 0;
        foreach ($category_tree as $key => $value) {
            $category = new Vod_Category($key, $key);
            $gen_arr = array();
            foreach ($value as $sub_cat_name) {
                $sub_pair = explode("_", $sub_cat_name);
                hd_debug_print("Sub Category ($sub_pair[2]): $sub_pair[0] ($sub_pair[1])", true);
                $gen_arr[] = new Vod_Category($sub_pair[1] . "_" . $sub_pair[2], $sub_pair[0], $category);
            }

            $category->set_sub_categories($gen_arr);
            $category_count += count($gen_arr);

            $category_list[] = $category;
            $category_index[$category->get_id()] = $category;
        }

        hd_debug_print("Categories read: $category_count");

        return true;
    }

    ///////////////////////////////////////////////////////////////////////

    /**
     * @inheritDoc
     */
    public function getMovieList($query_id)
    {
        hd_debug_print(null, true);
        hd_debug_print($query_id);

        $page_idx = $this->get_current_page($query_id);
        if ($page_idx < 0)
            return array();

        // Фильмы_1_vod
        $arr = explode("_", $query_id);
        $category_id = isset($arr[1]) ? $arr[1] : $query_id;

        $vod_items = $this->xtream->get_streams($arr[2], $category_id);
        $pos = 0;
        $movies = array();
        foreach ($vod_items as $movieData) {
            if ($pos++ < $page_idx) continue;

            $category = (string)safe_get_value($movieData, 'category_id');
            if (empty($category)) {
                $category = TR::load('no_category');
            }

            if ($category_id === Vod_Category::FLAG_ALL_MOVIES || $category_id === $category) {
                $movies[] = $this->CreateShortMovie((array)$movieData);
            }
        }
        $this->get_next_page($query_id, $pos - $page_idx);

        hd_debug_print("Movies read for query: $query_id: " . count($movies));
        return $movies;
    }

    /**
     * @inheritDoc
     */
    public function getSearchList($keyword)
    {
        // pagination is not used, only the first request runs the search
        if ($this->is_search_done($keyword)) {
            return array();
        }

        hd_debug_print(null, true);
        hd_debug_print($keyword);

        $movies = array();

        $keyword = utf8_encode(mb_strtolower($keyword, 'UTF-8'));

        $this->search(xtream_codes_api::VOD, $keyword, $movies);
        $this->search(xtream_codes_api::SERIES, $keyword, $movies);

        hd_debug_print("Movies found: " . count($movies));

        return array_values($movies);
    }

    /**
     * @param array $movieData
     * @return Short_Movie
     */
    protected function CreateShortMovie($movieData)
    {
        $id = '-1';
        $icon = '';
        if (isset($movieData['stream_id'])) {
            $id = $movieData['stream_id'] . "_" . xtream_codes_api::VOD;
            $icon = (string)safe_get_value($movieData, 'stream_icon');
        } else if (isset($movieData['series_id'])) {
            $id = safe_get_value($movieData, 'series_id') . "_" . xtream_codes_api::SERIES;
            $icon = safe_get_value($movieData, 'cover');
        }

        $name = safe_get_value($movieData, 'name');
        $movie = new Short_Movie($id, $name, $icon,
            TR::t('vod_screen_movie_info__2', $name, safe_get_value($movieData, 'rating'))
        );

        $this->plugin->vod->set_cached_short_movie($movie);

        return $movie;
    }

    /**
     * @param string $stream_type
     * @param array &$category_tree
     */
    protected function parse_categories($stream_type, &$category_tree)
    {
        $categories = $this->xtream->get_categories($stream_type);
        if ($categories !== false) {
            foreach ($categories as $item) {
                hd_debug_print("$item->category_id ($item->category_name)", true);
                $pair = explode("|", $item->category_name);

                $parent_id = trim($pair[0]);
                $query_id = trim($pair[1]) . "_" . $item->category_id . "_" . $stream_type;
                $category_tree[$parent_id][] = $query_id;
            }
        }
    }

    protected function search($stream_type, $keyword, &$movies)
    {
        $categories = $this->xtream->get_categories($stream_type);
        if ($categories === false) {
            return;
        }

        $keyword = utf8_encode(mb_strtolower($keyword, 'UTF-8'));
        foreach ($categories as $category) {
            $streams = $this->xtream->get_streams($stream_type, $category->category_id);
            if ($streams === false) continue;

            foreach ($streams as $stream) {
                $search = utf8_encode(mb_strtolower(safe_get_value($stream, 'name'), 'UTF-8'));
                if (strpos($search, $keyword) !== false) {
                    $id = safe_get_value($stream, $stream_type === xtream_codes_api::SERIES ?'series_id' : 'stream_id');
                    $movies[$id] = $this->CreateShortMovie((array)$stream);
                }
            }
        }
    }

    /**
     * @param $data object
     * @param $names array|string
     * @return string
     */
    protected static function get_data_variant($data, $names)
    {
        $ret_val = '';
        if (is_array($names)) {
            foreach ($names as $name) {
                if (!empty($data->{$name})) {
                    $ret_val = $data->{$name};
                    break;
                }
            }
        } else if (!empty($data->{$names})) {
            $ret_val = $data->{$names};
        }

        return $ret_val;
    }
}
