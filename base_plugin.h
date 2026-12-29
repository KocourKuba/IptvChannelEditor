/*
IPTV Channel Editor

The MIT License (MIT)

Author and copyright (2021-2026): sharky72 (https://github.com/KocourKuba)

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to
deal in the Software without restriction, including without limitation the
rights to use, copy, modify, merge, publish, distribute, sublicense, and/or
sell copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included
in all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL
THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING
FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER
DEALINGS IN THE SOFTWARE.
*/

#pragma once
#include "PlayListEntry.h"
#include "Credentials.h"
#include "vod_movie.h"
#include "plugin_config.h"
#include "ThreadConfig.h"

class uri_stream;

struct EpgInfo
{
	time_t time_start = 0;
	time_t time_end = 0;
	std::string name;
	std::string desc;
	std::string img;
#ifdef _DEBUG
	std::wstring start;
	std::wstring end;
#endif // _DEBUG
};

using EpgStorageItem = std::map<time_t, std::shared_ptr<EpgInfo>>;
using EpgStorage = std::unordered_map<std::wstring, EpgStorageItem>;
using EpgAliases = std::unordered_map<std::wstring, std::wstring>;

/// <summary>
/// Interface for stream
/// </summary>
class base_plugin : public plugin_config
{
public:
	base_plugin() = default;
	explicit base_plugin(const base_plugin& src) = delete;
	explicit base_plugin(base_plugin&& src) = delete;
	virtual ~base_plugin() = default;

	base_plugin& operator=(const base_plugin& src) = delete;
	base_plugin& operator=(base_plugin&& src) = delete;

public:
	struct movie_request
	{
		int season_idx = -1;
		int episode_idx = -1;
		int quality_idx = -1;
		int audio_idx = -1;
	};

	/// <summary>
	/// regex of uri parse template
	/// regex string can contain named groups that will be extracted
	/// </summary>
	const boost::wregex& get_regex_parse_stream() const { return regex_uri_template; }
	void set_regex_parse_stream(const std::wstring& val);

	/// <summary>
	/// plugin type
	/// </summary>
	const std::string& get_plugin_type() const { return plugin_type; }
	void set_plugin_type(const std::string& type) { plugin_type = type; }

	/// <summary>
	/// plugin internal name
	/// </summary>
	void set_internal_name(const std::string& val) { internal_name = val; }
	std::wstring get_internal_name() const { return utils::utf8_to_utf16(internal_name); }
	const std::string& get_internal_name_a() const { return internal_name; }

	/// <summary>
	/// returns link to vod download
	/// </summary>
	/// <param name="params">parameters for generating url</param>
	/// <returns>wstring</returns>
	std::wstring get_vod_url(const TemplateParams& params);
	std::wstring get_vod_url(const size_t idx, const TemplateParams& params);

	/// <summary>
	/// returns compiled epg url for channel
	/// </summary>
	/// <param name="epg_param">json EPG source</param>
	/// <param name="epg_id">channel epg id</param>
	/// <param name="for_time">date to request</param>
	/// <returns>wstring</returns>
	std::wstring compile_epg_url(const EpgParameters& epg_param, const std::wstring& epg_id, time_t for_time, const uri_stream* info, const TemplateParams& params);

	/// <summary>
	/// download json EPG for the channel, req.url contains compiled url
	/// </summary>
	/// <returns>bool, req.error_message is set if failed</returns>
	bool download_json_epg(utils::http_request& req, const EpgParameters& epg_param, const std::wstring& epg_id, time_t for_time, const uri_stream* info, TemplateParams& params);

	/// <summary>
	/// parse downloaded json EPG
	/// </summary>
	static EpgStorageItem parse_json_epg(const EpgParameters& epg_param, const nlohmann::json& parsed_json);

	/// <summary>
	/// get playable url
	/// </summary>
	/// <param name="params">parameters for generating url</param>
	/// <returns>string url</returns>
	std::wstring get_play_stream(const TemplateParams& params, const uri_stream* info) const;

	/// <summary>
	/// get template live url
	/// </summary>
	/// <param name="params">parameters for generating url</param>
	/// <returns>string url</returns>
	std::wstring get_live_template(size_t stream_idx, const uri_stream* info) const;

	/// <summary>
	/// get archive template url
	/// </summary>
	/// <param name="params">parameters for generating url</param>
	/// <returns>string url</returns>
	std::wstring get_archive_template(size_t stream_idx, const uri_stream* info) const;

	/// <summary>
	/// is custom archive template url
	/// </summary>
	/// <param name="params">parameters for generating url</param>
	/// <returns>bool url</returns>
	bool is_custom_archive_template(bool is_template, size_t stream_idx, const std::wstring& url) const;

	/// <summary>
	/// compile name from template
	/// </summary>
	/// <param name="packed_name">template for generating url</param>
	/// <param name="cred">parameters for generating url</param>
	/// <param name="defaultTemplate">default template for generating url</param>
	/// <returns>string url</returns>
	std::wstring compile_name_template(std::wstring packed_name, const Credentials& cred) const;

	//////////////////////////////////////////////////////////////////////////
	// virtual methods

	/// <summary>
	/// parse uri to get id
	/// </summary>
	/// <param name="url"></param>
	void parse_stream_uri(const std::wstring& url, uri_stream& info);

	/// <summary>
	/// returns parsed account info
	/// </summary>
	const std::map<std::wstring, std::variant<std::wstring, bool>, std::less<>>& get_account_info() { return account_info; }

	/// <summary>
	/// clear account info
	/// </summary>
	virtual void clear_account_info() { return account_info.clear(); }

	/// <summary>
	/// parse access info
	/// </summary>
	/// <param name="params">parameters used to download access info</param>
	virtual void parse_account_info(TemplateParams& params) {}

	/// <summary>
	/// get url to obtain account playlist
	/// </summary>
	/// <param name="params">parameters used to download url</param>
	/// <returns>wstring</returns>
	virtual std::wstring get_playlist_url(const TemplateParams& params, std::wstring url = L"");

	/// <summary>
	/// returns s_token from account if exist
	/// </summary>
	/// <param name="creds">credentials</param>
	virtual void update_entry(PlaylistEntry& entry) {};

	/// <summary>
	/// returns s_token from account if exist
	/// </summary>
	/// <param name="params">parameters used to download url</param>
	/// <param name="token">api token returned after successeful call</param>
	virtual bool get_api_token(TemplateParams&, std::string&) { return true; };

	/// <summary>
	/// returns s_token from account if exist
	/// </summary>
	/// <param name="params">parameters used to download url</param>
	virtual bool get_vod_api_token(TemplateParams& params, std::string& api_token) { return get_api_token(params, api_token); };

	/// <summary>
	/// media library is available in the plugin selected in the account (new or legacy)
	/// </summary>
	virtual bool is_vod_available(const Credentials& creds) const { return get_vod_engine() != VodEngine::enNone; }

	/// <summary>
	/// get_vod_api_token failed because the media library must be authorized by one-time code
	/// </summary>
	virtual bool is_vod_code_required() const { return false; }

	/// <summary>
	/// authorize media library by one-time code
	/// </summary>
	/// <param name="params">parameters used to download url, error_string is filled if code is not accepted</param>
	/// <param name="code">one-time code entered by user</param>
	virtual bool exchange_vod_code(TemplateParams& params, const std::wstring& code) { return false; }

	/// <summary>
	/// parse vod
	/// </summary>
	virtual void parse_vod(const ThreadConfig& config) { SendNotifyParent(config.m_parent, WM_END_LOAD_JSON_PLAYLIST); }

	/// <summary>
	/// parse movie
	/// </summary>
	virtual void fetch_movie_info(const TemplateParams& params, vod_movie_def& movie) {}

	/// <summary>
	/// ids of the movies of the genre, used when movies list does not contain movie genres
	/// </summary>
	/// <returns>false if not supported, movies are filtered by own genres</returns>
	virtual bool get_genre_movies(const TemplateParams& params, const std::wstring& category_id, const std::wstring& genre_id, std::set<std::wstring>& movie_ids) { return false; }

	/// <summary>
	/// get movie url
	/// </summary>
	virtual std::wstring get_movie_url(const std::shared_ptr<Credentials>&, const movie_request& request, const vod_movie_def& movie) { return get_variant_url(request, movie); }

	/// <summary>
	/// url of the selected movie or episode, taking in account selected quality or audio
	/// </summary>
	static std::wstring get_variant_url(const movie_request& request, const vod_movie_def& movie);

protected:

	std::string get_file_cookie(const std::wstring& name) const;
	void set_file_cookie(const std::wstring& name, const std::string& session, time_t expire_time) const;
	void delete_file_cookie(const std::wstring& name) const;

	void set_json_info(const std::string& name, const nlohmann::json& js_data, std::map<std::wstring, std::variant<std::wstring, bool>, std::less<>>& info) const;
	std::wstring replace_params_vars(const TemplateParams& params, const std::wstring& url) const;
	std::wstring replace_uri_stream_vars(const uri_stream* info, const std::wstring& url) const;

protected:
	std::string plugin_type;
	std::string internal_name;

	// compiled regex for uri parse template
	boost::wregex regex_uri_template{};

	// extracted named groups from uri parse template
	std::vector<std::wstring> regex_named_groups{};
	std::map<std::wstring, std::variant<std::wstring, bool>, std::less<>> account_info{};
};
