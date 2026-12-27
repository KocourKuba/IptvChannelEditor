<?php

require_once 'lib/default_config.php';

/**
 * The media library is the TeamPlay cinema. It has its own authorization, the login and password of the account do not
 * open it: a one-time 6-digit code from the TeamPlay account is exchanged for an access token (1 hour) and a refresh
 * token (30 days). The access token is renewed by the refresh token, the code is asked again only when there are no
 * tokens or the server rejects the refresh token.
 * The lists are paged by a cursor. Movie ids are prefixed by the kind: 'm:' movie, 's:' series and collection
 * (both have seasons).
 */
class tvteam_config extends default_config
{
    const VOD_API_URL = 'https://teamplay.city/vod-lab/api';
    const VOD_AUTH_EXCHANGE = '/v3/player/auth/exchange';
    const VOD_AUTH_REFRESH = '/v3/player/auth/refresh';

    // credentials parameters of the media library
    const PARAM_VOD_ACCESS_TOKEN = 'vod_access_token';
    const PARAM_VOD_ACCESS_EXPIRE = 'vod_access_expire';
    const PARAM_VOD_REFRESH_TOKEN = 'vod_refresh_token';

    // playlist profile of the account the streams are requested for, the apps use the first one
    const VOD_SLOT = 0;
    const VOD_PAGE_SIZE = 50;

    const MOVIE_PREFIX = 'm:';
    const SERIES_PREFIX = 's:';

    const CATEGORY_FEATURED = 'featured';
    const CATEGORY_MOVIE = 'movie';
    const CATEGORY_SERIES = 'series';
    const CATEGORY_COLLECTION = 'collection';
    const CATEGORY_GENRE = 'genre';

    const API_COMMAND_REQUEST_TOKEN = '{API_URL}/?userLogin={LOGIN}&userPasswd=';
    const API_COMMAND_ACCOUNT_INFO = '{API_URL}/?apiAction=getUserData,getServersGroups,getUserPackages&sessionId=';
    const API_COMMAND_SET_SERVER = '{API_URL}/?apiAction=updateUserData&groupId={SERVER_ID}&sessionId=';

    const SESSION_FILE = "session_id";

    /**
     * @var array
     */
    protected $session_id = array();

    /**
     * @var array
     */
    protected $packages = array();

    /**
     * The media library needs the one-time code: there are no tokens or the server rejected them
     *
     * @var bool
     */
    protected $vod_auth_required = false;

    /**
     * @inheritDoc
     */
    public function set_server_id($server)
    {
        if (!$this->ensure_token_loaded()) {
            hd_debug_print("Token not loaded");
            return false;
        }

        $old = $this->get_server_id();
        parent::set_server_id($server);

        $response = $this->execApiCommand(self::API_COMMAND_SET_SERVER, null, true, $this->session_id);
        hd_debug_print("SetServer: " . json_format_unescaped($response), true);
        if (isset($response->status) && (int)$response->status === 1) {
            $this->account_data = null;
            $this->servers = array();
            return true;
        }

        parent::set_server_id($old);

        return false;
    }

    /**
     * @inheritDoc
     */
    public function GetAccountInfo($force = false)
    {
        hd_debug_print(null, true);
        hd_debug_print("Collect information from account: " . var_export($force, true));

        if (!$this->ensure_token_loaded($force)) {
            hd_debug_print("Token not loaded");
            return null;
        }

        if (empty($this->account_data) || $force) {
            $this->account_data = $this->execApiCommand(self::API_COMMAND_ACCOUNT_INFO, null, true, $this->session_id);
            hd_debug_print("get provider info response: " . json_format_unescaped($this->account_data), true);
            if (isset($this->account_data->data->userData->userToken)) {
                $this->plugin->set_credentials(Ext_Params::M_S_TOKEN, $this->account_data->data->userData->userToken);
            }

            if (isset($this->account_data->data->serversGroupsList)) {
                foreach ($this->account_data->data->serversGroupsList as $server) {
                    $this->servers[$server->groupId] = "$server->groupCountry ($server->streamDomainName)";
                }
                parent::set_server_id($this->account_data->data->userData->groupId);
            }
        } else {
            hd_debug_print("Current account info: " . json_encode($this->account_data), true);
        }

        return $this->account_data;
    }

    /**
     * @inheritDoc
     */
    public function AddSubscriptionUI(&$defs)
    {
        if ($this->GetAccountInfo(true) === false) {
            hd_debug_print("Can't get account status");
            Control_Factory::add_label($defs, TR::t('err_error'), TR::t('warn_msg4'), -10);
            Control_Factory::add_label($defs, TR::t('description'), TR::t('warn_msg5'), 20);
            return;
        }

        $info = $this->account_data->data->userData;
        if (isset($info->userLogin)) {
            Control_Factory::add_label($defs, TR::t('login'), $info->userLogin, -15);
        }

        if (isset($info->userEmail)) {
            Control_Factory::add_label($defs, TR::t('name'), $info->userEmail, -15);
        }

        if (isset($info->userBalance)) {
            Control_Factory::add_label($defs, TR::t('balance'), $info->userBalance . "$", -15);
        }

        if (isset($info->groupId)) {
            $name = isset($this->servers[$info->groupId]) ? $this->servers[$info->groupId] : 'Not set';
            Control_Factory::add_label($defs, TR::t('server'), $name, -15);
        }

        if (isset($info->showPorno)) {
            Control_Factory::add_label($defs, TR::t('disable_adult'), $info->showPorno ? TR::t('no') : TR::t('yes'), -15);
        }

        $this->packages = $this->account_data->data->userPackagesList;
        $packages = '';
        foreach ($this->packages as $package) {
            $packages .= TR::load('package') . " " . $package->packageName . PHP_EOL;
            $packages .= TR::load('start_date') . " " . $package->fromDate . PHP_EOL;
            $packages .= TR::load('end_date') . " " . $package->toDate . PHP_EOL;
            $packages .= TR::load('money_need') . " " . $package->salePrice . "$" . PHP_EOL;
        }

        Control_Factory::add_multiline_label($defs, TR::t('packages'), $packages, 10);

        Control_Factory::add_vgap($defs, 20);
    }

    //////////////////////////////////////////////////////////////////////

    /**
     * @inheritDoc
     */
    protected function ensure_token_loaded($force = false)
    {
        hd_debug_print(null, true);
        hd_debug_print("force request provider token: " . var_export($force, true));

        $login = $this->get_login();
        $password = $this->get_password();

        if (empty($login) || empty($password)) {
            hd_debug_print("Login or password not set");
            return false;
        }

        $session_file = get_temp_path(self::SESSION_FILE);
        $expired = true;
        if (file_exists($session_file)) {
            $expired = time() > filemtime($session_file);
            if ($expired) {
                hd_debug_print("session file $session_file expired", true);
                safe_unlink($session_file);
            } else {
                $this->session_id[CURLOPT_CUSTOMREQUEST] = file_get_contents($session_file);
            }
        }

        if (!$force && isset($this->session_id[CURLOPT_CUSTOMREQUEST]) && !$expired) {
            hd_debug_print("session id '{$this->session_id[CURLOPT_CUSTOMREQUEST]}' is not expired", true);
            return true;
        }

        $error_msg = HD::check_last_error('rq_last_error');
        if (!$force && !empty($error_msg)) {
            $info_msg = str_replace('|', PHP_EOL, TR::load('err_auth_no_spam'));
            hd_debug_print($info_msg);
            HD::set_last_error("pl_last_error", "$info_msg\n\n$error_msg");
        } else {
            HD::set_last_error("pl_last_error", null);
            HD::set_last_error("rq_last_error", null);
            $curl_options[CURLOPT_CUSTOMREQUEST] = md5($password);
            $response = $this->execApiCommand(self::API_COMMAND_REQUEST_TOKEN, null, true, $curl_options);
            hd_debug_print("request provider token response: " . json_format_unescaped($response), true);
            if ($response->status === 0 || !empty($response->error)) {
                HD::set_last_error("pl_last_error", $response->error);
                HD::set_last_error("rq_last_error", $response->error);
            } else if (isset($response->data->sessionId)) {
                file_put_contents($session_file, $response->data->sessionId);
                touch($session_file, time() + 86400);
                HD::set_last_error("rq_last_error", null);
                $this->session_id[CURLOPT_CUSTOMREQUEST] = $response->data->sessionId;
                hd_debug_print("token: {$this->session_id[CURLOPT_CUSTOMREQUEST]}", true);
                return true;
            }
        }

        return false;
    }

    //////////////////////////////////////////////////////////////////////
    // Media library

    /**
     * The media library has its own access data
     *
     * @inheritDoc
     */
    public function is_vod_account_required()
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function get_vod_auth_action($post_action = null)
    {
        // an expired access token is renewed here, so a rejected refresh token is known before the library is opened
        if ($this->get_vod_access_token() !== '' || !$this->vod_auth_required) {
            return null;
        }

        return Starnet_Vod_Auth_Dialog::make_action($post_action);
    }

    /**
     * @inheritDoc
     */
    public function exchange_vod_code($code, &$error)
    {
        hd_debug_print(null, true);

        $response = $this->vod_auth_request(self::VOD_AUTH_EXCHANGE,
            array('code' => $code, 'deviceName' => 'Dune HD ' . get_product_id()));
        if ($response === false) {
            $http_code = $this->curl_wrapper->get_http_code();
            $error_code = $this->get_vod_error_code();
            hd_debug_print("code exchange failed: $http_code $error_code");
            if ($error_code === 'invalid_code' || $http_code === 401) {
                $error = TR::load('vod_auth_code_rejected');
            } else {
                $details = $http_code === 0 ? $this->curl_wrapper->get_error_desc() : trim("HTTP $http_code $error_code");
                $error = TR::load('err_load_vod') . "\n" . $details;
            }
            return false;
        }

        if (!$this->save_vod_tokens(safe_get_value($response, 'data', array()))) {
            hd_debug_print('no tokens in the code exchange response');
            $error = TR::load('vod_auth_code_rejected');
            return false;
        }

        hd_debug_print('the media library is authorized');
        return true;
    }

    /**
     * @inheritDoc
     */
    public function fetchVodCategories(&$category_list, &$category_index)
    {
        hd_debug_print(null, true);

        $options = $this->vod_request('/options?documents=1&locale=' . self::get_vod_language());
        if ($options === false) {
            // the list stays null: it is read again by the next opening
            hd_debug_print("Failed to load VOD categories");
            return false;
        }

        $category_list = array();

        // the shelves of the home screen
        $category = new Vod_Category(self::CATEGORY_FEATURED, TR::load('vod_featured'));
        $shelves = array();
        foreach ($this->get_vod_home_rows($options) as $row) {
            $id = (string)safe_get_value($row, 'id', '');
            $title = safe_get_value($row, 'title');
            if ($id !== '' && !empty($title)) {
                $shelves[] = new Vod_Category($id, $title, $category);
            }
        }

        if (!empty($shelves)) {
            $category->set_sub_categories($shelves);
            $category_list[] = $category;
        }

        $kind_captions = array(
            self::CATEGORY_MOVIE => TR::load('vod_screen_all_movies'),
            self::CATEGORY_SERIES => TR::load('vod_screen_all_serials'),
            self::CATEGORY_COLLECTION => TR::load('vod_collections'),
        );
        $kinds = safe_get_value($options, 'kinds', array(self::CATEGORY_MOVIE, self::CATEGORY_SERIES));
        $kind_values = array(-1 => TR::load('no'));
        foreach ($kind_captions as $kind => $caption) {
            if (!in_array($kind, $kinds)) continue;

            $category_list[] = new Vod_Category($kind, $caption);
            $kind_values[$kind] = $caption;
        }

        // all kinds together
        $category = new Vod_Category(self::CATEGORY_GENRE, TR::load('genre'));
        $genres = array();
        $genre_values = array(-1 => TR::load('no'));
        foreach (safe_get_value($options, 'genres', array()) as $genre) {
            if (is_string($genre) && $genre !== '') {
                $genres[] = new Vod_Category($genre, $genre, $category);
                $genre_values[$genre] = $genre;
            }
        }

        if (!empty($genres)) {
            $category->set_sub_categories($genres);
            $category_list[] = $category;
        }

        $country_values = array(-1 => TR::load('no'));
        foreach (safe_get_value($options, 'countries', array()) as $country) {
            if (is_string($country) && $country !== '') {
                $country_values[$country] = $country;
            }
        }

        $category_index = array();
        foreach ($category_list as $category) {
            $category_index[$category->get_id()] = $category;
        }

        $this->set_filter_types(array(
            'kind' => array('title' => TR::load('category'), 'values' => $kind_values),
            'genre' => array('title' => TR::load('genre'), 'values' => $genre_values),
            'country' => array('title' => TR::load('country'), 'values' => $country_values),
            'order' => array('title' => TR::load('vod_order'), 'values' => array(
                -1 => TR::load('no'),
                'newest' => TR::load('vod_order_newest'),
                'oldest' => TR::load('vod_order_oldest'),
                'rating' => TR::load('vod_order_rating'),
                'popularity' => TR::load('vod_order_popularity'),
                'title' => TR::load('vod_order_title'),
            )),
        ));

        hd_debug_print("Categories read: " . count($category_list));
        return true;
    }

    /**
     * @inheritDoc
     */
    public function getMovieList($query_id)
    {
        hd_debug_print(null, true);
        hd_debug_print("getMovieList: $query_id");

        // a sub category comes as 'parent_child', a genre or a shelf id can have '_' itself
        $pair = explode('_', $query_id, 2);
        if ($pair[0] === self::CATEGORY_FEATURED && isset($pair[1])) {
            return $this->get_vod_page($query_id, '/home/' . rawurlencode($pair[1]), array('locale' => self::get_vod_language()));
        }

        if ($pair[0] === self::CATEGORY_GENRE && isset($pair[1])) {
            return $this->get_vod_catalog_page($query_id, array('genre' => $pair[1]));
        }

        return $this->get_vod_catalog_page($query_id, array('kind' => $query_id));
    }

    /**
     * @inheritDoc
     */
    public function getSearchList($keyword)
    {
        hd_debug_print(null, true);
        hd_debug_print("getSearchList: $keyword");

        return $this->get_vod_catalog_page("search_$keyword", array('q' => $keyword));
    }

    /**
     * @inheritDoc
     */
    public function getFilterList($query_id)
    {
        hd_debug_print(null, true);
        hd_debug_print("getFilterList: $query_id");

        $filter_params = $this->get_filter_params($query_id);
        if (empty($filter_params)) {
            return array();
        }

        $params = array();
        foreach (array('kind' => 'kind', 'genre' => 'genre', 'country' => 'country', 'order' => 'sort') as $key => $name) {
            if (isset($filter_params[$key])) {
                $params[$name] = $filter_params[$key];
            }
        }

        return $this->get_vod_catalog_page($query_id, $params);
    }

    /**
     * @inheritDoc
     */
    public function TryLoadMovie($movie_id)
    {
        hd_debug_print(null, true);
        hd_debug_print($movie_id);

        $id = rawurlencode((string)substr($movie_id, 2));
        $is_movie = strpos($movie_id, self::MOVIE_PREFIX) === 0;
        if ($is_movie) {
            $path = '/movies/' . self::get_vod_language() . "/$id?variants=all";
        } else if (strpos($movie_id, self::SERIES_PREFIX) === 0) {
            $path = '/series/' . self::get_vod_language() . "/$id";
        } else {
            hd_debug_print("Unknown movie id: $movie_id");
            return null;
        }

        $data = $this->vod_request($path);
        $title = safe_get_value($data, 'title');
        if (empty($title)) {
            hd_debug_print("Failed to load movie: $movie_id");
            return null;
        }

        $movie = new Movie($movie_id, $this->plugin);
        if ($is_movie) {
            $this->add_vod_variants($movie, $title, safe_get_value($data, 'variants', array()));
        } else {
            $this->add_vod_seasons($movie, safe_get_value($data, 'seasons', array()));
        }

        if (empty($movie->series_list)) {
            hd_debug_print("No files for movie: $movie_id");
            return null;
        }

        $people = safe_get_value($data, 'people', array());
        $directors = array();
        foreach (safe_get_value($data, 'directors', array()) as $person_id) {
            $directors[] = safe_get_value($people, array($person_id, 'name'), '');
        }

        $actors = array();
        foreach (safe_get_value($data, 'actors', array()) as $actor) {
            $actors[] = safe_get_value($people, array(safe_get_value($actor, 'person_id', ''), 'name'), '');
        }

        // the source of the rating is not told: it is not of IMDb or Kinopoisk
        $rate_details = array();
        $rating = safe_get_value($data, 'rating');
        if (!empty($rating)) {
            $rate_details[TR::t('vod_rating')] = (string)round((float)$rating, 1);
        }

        $age = (string)safe_get_value($data, 'age_rating', '');
        if ($age !== '') {
            $rate_details[TR::t('vod_screen_age_limit')] = "$age+";
        }

        $details = array();
        $resolution = safe_get_value($data, 'resolution');
        if (!empty($resolution)) {
            $details[TR::t('vod_screen_quality')] = $resolution;
        }

        $movie->set_data(
            $title,// caption,
            safe_get_value($data, 'original_title', ''),// caption_original,
            safe_get_value($data, 'description', ''),// description,
            $this->get_vod_poster($data, array('poster_thumb_url', 'poster_url')),// poster_url,
            (int)round((int)safe_get_value($data, 'duration_sec', 0) / 60),// length,
            safe_get_value($data, 'year', ''),// year,
            implode(', ', array_filter($directors)),// director,
            '',// scenario,
            implode(', ', array_filter($actors)),// actors,
            implode(', ', (array)safe_get_value($data, 'genres', array())),// genres,
            '',// rate_imdb,
            '',// rate_kinopoisk,
            '',// rate_mpaa,
            implode(', ', (array)safe_get_value($data, 'countries', array())),// country,
            '',// budget
            $details,// details
            $rate_details// rate details
        );

        return $movie;
    }

    /**
     * The stream url of the file is requested right before the playback: it carries a token of its own
     *
     * @inheritDoc
     */
    public function GetVodStreamUrl($playback_url)
    {
        hd_debug_print(null, true);
        hd_debug_print("asset: $playback_url", true);

        $response = $this->vod_request('/stream/' . rawurlencode($playback_url) . '?slot=' . self::VOD_SLOT);
        $url = (string)safe_get_value($response, array('data', 'streamUrl'), '');
        if (strpos($url, 'https://') !== 0) {
            hd_debug_print("No stream url for asset $playback_url");
            return '';
        }

        return $this->UpdateDuneParams($url);
    }

    /**
     * @return string
     */
    protected static function get_vod_language()
    {
        switch (TR::get_current_language()) {
            case 'english':
                return 'en-US';
            case 'german':
                return 'de-DE';
        }

        return 'ru-RU';
    }

    /**
     * @return string
     */
    protected function get_vod_api_url()
    {
        $url = safe_get_value($this->get_current_vod_template(), Plugin_Constants::PL_TEMPLATE);
        return rtrim(empty($url) ? self::VOD_API_URL : $url, '/');
    }

    /**
     * The images, the documents and the authorization are relative to the site of the api
     *
     * @param string $url
     * @return string
     */
    protected function make_vod_site_url($url)
    {
        if (strpos($url, '/') !== 0) {
            return $url;
        }

        return preg_replace('#^(https?://[^/]+).*$#', '$1', $this->get_vod_api_url()) . $url;
    }

    /**
     * Rows of the home screen: the static document of the release, the api if there is no document
     *
     * @param array $options
     * @return array
     */
    protected function get_vod_home_rows($options)
    {
        /** @var array $m */
        $url = (string)safe_get_value($options, array('home_urls', self::CATEGORY_FEATURED), '');
        if (preg_match('#/metadata/([0-9a-f]{64})\.json$#', $url, $m)) {
            // public, named by the hash of its content
            $body = $this->execApiCommand($this->make_vod_site_url($url), null, false);
            if ($body !== false && hash('sha256', $body) === $m[1]) {
                $rows = safe_get_value(json_decode($body, true), 'rows');
                if (is_array($rows)) {
                    return $rows;
                }
            }
            hd_debug_print("Bad static document: $url");
        }

        return safe_get_value($this->vod_request('/home?locale=' . self::get_vod_language()), 'rows', array());
    }

    /**
     * @param string $page_id
     * @param array $params
     * @return Short_Movie[]
     */
    protected function get_vod_catalog_page($page_id, $params)
    {
        return $this->get_vod_page($page_id, '/catalog',
            array_merge(array('lang' => self::get_vod_language(), 'view' => 'all', 'sort' => 'newest'), $params));
    }

    /**
     * Next page of the movies. The page index is the cursor of the server
     *
     * @param string $page_id
     * @param string $path
     * @param array $params
     * @return Short_Movie[]
     */
    protected function get_vod_page($page_id, $path, $params)
    {
        $movies = array();
        $cursor = $this->get_current_page($page_id);

        // a page can have only cards that are not shown, an empty page would be the end of the list
        while ($cursor >= 0 && empty($movies)) {
            $params['cursor'] = $cursor;
            $params['limit'] = self::VOD_PAGE_SIZE;
            $response = $this->vod_request("$path?" . http_build_query($params));
            if ($response === false) {
                // the list ends here, it is requested again when it is opened again
                $this->set_next_page($page_id, -1);
                break;
            }

            foreach (safe_get_value($response, 'cards', array()) as $card) {
                $movie = $this->make_vod_short_movie($card);
                if (!is_null($movie)) {
                    $movies[] = $movie;
                }
            }

            $next = safe_get_value($response, 'next_cursor');
            $cursor = is_numeric($next) && (int)$next > $cursor ? (int)$next : -1;
            $this->set_next_page($page_id, $cursor);
        }

        hd_debug_print("Movies read for query: $page_id: " . count($movies));
        return $movies;
    }

    /**
     * @param array $card
     * @return Short_Movie|null
     */
    protected function make_vod_short_movie($card)
    {
        $title = safe_get_value($card, 'title');
        if (empty($title) || safe_get_value($card, 'adult')) {
            return null;
        }

        if (safe_get_value($card, 'kind') === self::CATEGORY_MOVIE && !empty($card['movie_id'])) {
            $id = self::MOVIE_PREFIX . $card['movie_id'];
        } else if (!empty($card['series_key'])) {
            $id = self::SERIES_PREFIX . $card['series_key'];
        } else {
            return null;
        }

        $rating = safe_get_value($card, 'rating');
        $movie = new Short_Movie($id, $title, $this->get_vod_poster($card, array('poster_thumb_url', 'poster_url')),
            TR::t('vod_screen_movie_info__5',
                $title,
                safe_get_value($card, 'year', ''),
                implode(', ', (array)safe_get_value($card, 'countries', array())),
                implode(', ', (array)safe_get_value($card, 'genres', array())),
                empty($rating) ? '' : round((float)$rating, 1))
        );
        $this->plugin->vod->set_cached_short_movie($movie);

        return $movie;
    }

    /**
     * @param array $data
     * @param array $keys the first one that is set is used
     * @return string
     */
    protected function get_vod_poster($data, $keys)
    {
        foreach ($keys as $key) {
            $url = safe_get_value($data, $key);
            if (!empty($url)) {
                return $this->make_vod_site_url($url);
            }
        }

        return '';
    }

    /**
     * The variants of a movie are its qualities
     *
     * @param Movie $movie
     * @param string $title
     * @param array $variants
     * @return void
     */
    protected function add_vod_variants($movie, $title, $variants)
    {
        $first_id = null;
        $qualities = array();
        foreach ($variants as $variant) {
            $asset_id = safe_get_value($variant, 'asset_id');
            if (empty($asset_id)) continue;

            if (is_null($first_id)) {
                $first_id = $asset_id;
            }

            $languages = (array)safe_get_value($variant, 'audio_languages', array());
            $name = implode(' ', array_filter(array(
                safe_get_value($variant, 'resolution', ''),
                safe_get_value($variant, 'codec', ''),
                implode('/', $languages),
            )));
            if ($name === '' || isset($qualities[$name])) {
                $name = trim("$name $asset_id");
            }
            $qualities[$name] = new Movie_Variant($asset_id, $name, $asset_id, false);
        }

        if (is_null($first_id)) {
            return;
        }

        $series = new Movie_Series($movie->id, $title, $first_id);
        $series->playback_url_is_stream_url = false;
        if (count($qualities) > 1) {
            // default quality
            $qualities['auto'] = new Movie_Variant('auto', 'auto', $first_id, false);
            $series->qualities = $qualities;
        }
        $movie->add_series_data($series);
    }

    /**
     * @param Movie $movie
     * @param array $seasons
     * @return void
     */
    protected function add_vod_seasons($movie, $seasons)
    {
        foreach ($seasons as $season) {
            $season_id = (string)safe_get_value($season, 'season', '1');
            $season_added = false;
            foreach (safe_get_value($season, 'episodes', array()) as $episode) {
                $asset_id = safe_get_value($episode, 'asset_id');
                if (empty($asset_id)) continue;

                if (!$season_added) {
                    $season_added = true;
                    $movie->add_season_data(new Movie_Season($season_id));
                }

                $series = new Movie_Series($asset_id,
                    TR::t('vod_screen_series__1', safe_get_value($episode, 'episode', '')), $asset_id, $season_id);
                $series->playback_url_is_stream_url = false;
                $series->description = (string)safe_get_value($episode, 'title', '');
                $series->poster = $this->get_vod_poster($episode, array('episode_poster_thumb_url', 'poster_thumb_url'));
                $movie->add_series_data($series);
            }
        }
    }

    /**
     * Request of the media library. An access token that is not accepted is renewed once
     *
     * @param string $path
     * @return array|false
     */
    protected function vod_request($path)
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $token = $this->get_vod_access_token();
            if ($token === '') {
                break;
            }

            $response = $this->execApiCommand($this->get_vod_api_url() . $path, null, false,
                array(CURLOPT_HTTPHEADER => array("Authorization: Bearer $token", 'Accept: application/json')));
            if ($response !== false) {
                $data = Curl_Wrapper::decodeJsonResponse(false, $response, true);
                return is_array($data) ? $data : false;
            }

            if ($this->curl_wrapper->get_http_code() !== 401) {
                break;
            }

            hd_debug_print('access token is not accepted');
            $this->plugin->set_credentials(self::PARAM_VOD_ACCESS_TOKEN, '');
        }

        return false;
    }

    /**
     * @return string the access token, renewed if it is expired; empty if there is none
     */
    protected function get_vod_access_token()
    {
        $token = (string)$this->plugin->get_credentials(self::PARAM_VOD_ACCESS_TOKEN);
        if ($token !== '' && time() < (int)$this->plugin->get_credentials(self::PARAM_VOD_ACCESS_EXPIRE)) {
            return $token;
        }

        $refresh_token = (string)$this->plugin->get_credentials(self::PARAM_VOD_REFRESH_TOKEN);
        if ($refresh_token === '') {
            hd_debug_print('no refresh token, the one-time code is needed');
            $this->vod_auth_required = true;
            return '';
        }

        $response = $this->vod_auth_request(self::VOD_AUTH_REFRESH, array('refreshToken' => $refresh_token));
        if ($response === false) {
            $http_code = $this->curl_wrapper->get_http_code();
            hd_debug_print("token refresh failed: $http_code " . $this->get_vod_error_code());
            if ($http_code === 401 || $http_code === 403) {
                $this->plugin->set_credentials(self::PARAM_VOD_ACCESS_TOKEN, '');
                $this->plugin->set_credentials(self::PARAM_VOD_REFRESH_TOKEN, '');
                $this->vod_auth_required = true;
            }
            return '';
        }

        return $this->save_vod_tokens(safe_get_value($response, 'data', array()))
            ? (string)$this->plugin->get_credentials(self::PARAM_VOD_ACCESS_TOKEN) : '';
    }

    /**
     * @param array $data data of the exchange or refresh response
     * @return bool
     */
    protected function save_vod_tokens($data)
    {
        $access_token = safe_get_value($data, 'accessToken');
        if (empty($access_token)) {
            return false;
        }

        // the refresh response may omit the refresh token: the saved one stays valid
        $refresh_token = safe_get_value($data, 'refreshToken');
        if (!empty($refresh_token)) {
            $this->plugin->set_credentials(self::PARAM_VOD_REFRESH_TOKEN, $refresh_token);
        }

        // renewed a minute earlier: the token must not expire on the way
        $ttl = max(60, (int)safe_get_value($data, 'accessExpiresIn', 3600) - 60);
        $this->plugin->set_credentials(self::PARAM_VOD_ACCESS_EXPIRE, time() + $ttl);
        $this->plugin->set_credentials(self::PARAM_VOD_ACCESS_TOKEN, $access_token);
        $this->vod_auth_required = false;

        return true;
    }

    /**
     * @param string $path
     * @param array $body
     * @return array|false
     */
    protected function vod_auth_request($path, $body)
    {
        $response = $this->execApiCommand($this->make_vod_site_url($path), null, false, array(
            CURLOPT_HTTPHEADER => array(CONTENT_TYPE_JSON, 'Accept: application/json'),
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
        ));
        $data = Curl_Wrapper::decodeJsonResponse(false, $response, true);
        return is_array($data) ? $data : false;
    }

    /**
     * Error code of the last failed response: {"error":"code"} or {"error":{"code":"code"}}
     *
     * @return string
     */
    protected function get_vod_error_code()
    {
        $error = safe_get_value(json_decode($this->curl_wrapper->get_error_response(), true), 'error', '');
        if (is_array($error)) {
            $error = safe_get_value($error, 'code', '');
        }

        return is_string($error) ? $error : '';
    }
}
