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

#include "pch.h"
#include "plugin_tvteam.h"
#include "Constants.h"
#include "resource.h"
#include "IPTVChannelEditor.h"

#include "SettingsStorage.h"
#include "UtilsLib\md5.h"
#include "UtilsLib\utils.h"
#include "UtilsLib\inet_utils.h"

#ifdef _DEBUG
#define new DEBUG_NEW
#endif

constexpr auto API_COMMAND_AUTH    = L"{{API_URL}}?userLogin={{LOGIN}}&userPasswd={:s}";
constexpr auto API_COMMAND_GET_URL = L"{{API_URL}}/?apiAction={:s},{:s},{:s}&sessionId={:s}";
constexpr auto API_COMMAND_SET_URL = L"{{API_URL}}/?apiAction={:s}&{:s}={:s}&sessionId={:s}";

// media library
constexpr auto VOD_AUTH_EXCHANGE = L"/v3/player/auth/exchange";
constexpr auto VOD_AUTH_REFRESH = L"/v3/player/auth/refresh";
constexpr auto VOD_DEVICE_NAME = "IPTV Channel Editor";
constexpr auto VOD_LANGUAGE = L"ru-RU";
constexpr auto VOD_MOVIE_PREFIX = L"m:";
constexpr auto VOD_SERIES_PREFIX = L"s:";
constexpr auto ACCEPT_JSON_HEADER = "Accept: application/json";
constexpr int VOD_PAGE_SIZE = 100; // server does not accept more
constexpr int VOD_PARALLEL_REQUESTS = 6;

namespace
{
void append_name(std::wstring& target, const std::wstring& name, const wchar_t* separator = L", ")
{
	if (name.empty()) return;

	if (!target.empty())
	{
		target += separator;
	}
	target += name;
}

std::wstring join_json_array(const nlohmann::json& node, const std::string& key, const wchar_t* separator = L", ")
{
	std::wstring result;
	if (node.contains(key) && node[key].is_array())
	{
		for (const auto& item : node[key])
		{
			append_name(result, utils::get_json_wstring("", item), separator);
		}
	}

	return result;
}

bool has_array(const nlohmann::json& node, const std::string& key)
{
	return node.contains(key) && node[key].is_array();
}

std::wstring escape_id(const std::wstring& id)
{
	return utils::utf8_to_utf16(utils::encodeURIComponent(utils::utf16_to_utf8(id)));
}
}

bool plugin_tvteam::get_api_token(TemplateParams& params, std::string& api_token)
{
	if (params.creds->login.empty() || params.creds->password.empty())
	{
		return {};
	}

	session_id_name = utils::utf8_to_utf16(std::format("session_{:s}", utils::md5_hash_hex(params.creds->login)));

	api_token = get_file_cookie(session_id_name);
	if (api_token.empty())
	{
		const auto& url = std::format(API_COMMAND_AUTH, utils::utf8_to_utf16(utils::md5_hash_hex(params.creds->password)));
		utils::http_request req{
			.url = replace_params_vars(params, url),
			.timeouts = GetConfig().GetTimeouts(),
		};

		if (utils::DownloadFile(req))
		{
			JSON_ALL_TRY
			{
				const auto& parsed_json = nlohmann::json::parse(req.body.str());
				if (parsed_json.contains("status") && parsed_json["status"] == 1)
				{
					api_token = utils::get_json_string("sessionId", parsed_json["data"]);
					set_file_cookie(session_id_name, api_token, time(nullptr) + 86400*6);
				}
				else
				{
					api_token.clear();
					delete_file_cookie(session_id_name);
				}
			}
			JSON_ALL_CATCH
		}
		else
		{
			LOG_PROTOCOL(std::format(L"plugin_tvteam: Failed to get token: {:s}", req.error_message));
		}
	}


	return !api_token.empty();
}

void plugin_tvteam::parse_account_info(TemplateParams& params)
{
	const auto& session_id = get_file_cookie(session_id_name);
	if (session_id.empty())
	{
		return;
	}

	if (!account_info.empty())
	{
		if (params.creds->s_token.empty())
		{
			params.creds->set_s_token(std::get<std::wstring>(account_info[L"userToken"]));
		}
	}
	else
	{
		const auto& url = std::format(API_COMMAND_GET_URL,
									  L"getUserData",
									  L"getServersGroups",
									  L"getUserPackages",
									  utils::utf8_to_utf16(session_id));
		utils::http_request req{
			.url = replace_params_vars(params, url),
			.timeouts = GetConfig().GetTimeouts(),
		};
		if (!utils::DownloadFile(req))
		{
			LOG_PROTOCOL(std::format(L"plugin_tvteam: Failed to get account info: {:s}", req.error_message));
			return;
		}

		bool success = false;
		JSON_ALL_TRY
		{
			const auto& parsed_json = nlohmann::json::parse(req.body.str());
			if (parsed_json.contains("status") && parsed_json["status"] == 0)
			{
				set_json_info("error", parsed_json, account_info);
			}
			else
			{
				std::string selected_server_id;
				if (parsed_json.contains("data") && parsed_json["data"].contains("userData"))
				{
					const auto& js_account = parsed_json["data"]["userData"];
					set_json_info("userLogin", js_account, account_info);
					set_json_info("userEmail", js_account, account_info);
					set_json_info("userBalance", js_account, account_info);
					set_json_info("showPorno", js_account, account_info);
					params.creds->s_token = utils::get_json_string("userToken", js_account);
					selected_server_id = utils::get_json_string("groupId", js_account);
				}

				if (parsed_json.contains("data") && parsed_json["data"].contains("userPackagesList"))
				{
					for (const auto& item : parsed_json["data"]["userPackagesList"].items())
					{
						const auto& package = item.value();
						set_json_info("packageName", package, account_info);
						set_json_info("fromDate", package, account_info);
						set_json_info("toDate", package, account_info);
						set_json_info("salePrice", package, account_info);
					}
				}

				std::vector<DynamicParamsInfo> servers;
				if (parsed_json.contains("data") && parsed_json["data"].contains("serversGroupsList"))
				{
					int idx = 0;
					for (const auto& item : parsed_json["data"]["serversGroupsList"].items())
					{
						const auto& server = item.value();
						const auto& status = utils::get_json_string("showStatus", server);
						const auto& server_id = utils::get_json_string("groupId", server);
						const auto& server_name = std::format("{:s} ({:s})",
															  utils::get_json_string("groupCountry", server),
															  utils::get_json_string("streamDomainName", server));

						if (status != "1" && server_id != selected_server_id) continue;

						if (server_id == selected_server_id)
						{
							params.creds->server_id = idx;
						}

						DynamicParamsInfo info{ server_id, server_name };
						servers.emplace_back(info);
						++idx;
					}
					set_servers_list(servers);
				}


				success = true;
			}
		}
		JSON_ALL_CATCH
	}
}

bool plugin_tvteam::set_server(TemplateParams& params)
{
	const auto& session_id = get_file_cookie(session_id_name);
	if (!servers_list.empty() && !session_id.empty())
	{

		const auto& url = std::format(API_COMMAND_SET_URL,
									  L"updateUserData",
									  L"groupId",
									  REPL_SERVER_ID,
									  utils::utf8_to_utf16(session_id));

		utils::http_request req{
			.url = replace_params_vars(params, url),
			.timeouts = GetConfig().GetTimeouts(),
		};
		if (utils::DownloadFile(req))
		{
			JSON_ALL_TRY
			{
				const auto& parsed_json = nlohmann::json::parse(req.body.str());
				if (utils::get_json_int("status", parsed_json) == 1)
				{
					return true;
				}

				params.error_string = utils::get_json_wstring("error", parsed_json);
			}
			JSON_ALL_CATCH
		}
		else
		{
			LOG_PROTOCOL(std::format(L"plugin_tvteam: Failed to set server: {:s}", req.error_message));
		}
	}

	return false;
}

bool plugin_tvteam::get_vod_api_token(TemplateParams& params, std::string& api_token)
{
	load_vod_session(params);
	api_token = get_vod_access_token();
	save_vod_session();

	if (api_token.empty() && !vod_code_required)
	{
		params.error_string = load_string_resource_fmt(IDS_STRING_ERR_LOAD_VOD, vod_error);
	}

	return !api_token.empty();
}

bool plugin_tvteam::exchange_vod_code(TemplateParams& params, const std::wstring& code)
{
	load_vod_session(params);

	nlohmann::json request;
	request["code"] = utils::utf16_to_utf8(code);
	request["deviceName"] = VOD_DEVICE_NAME;

	int status_code = 0;
	bool res = false;
	{
		std::lock_guard<std::mutex> lock(vod_mutex);
		res = vod_auth_request(VOD_AUTH_EXCHANGE, request, status_code);
	}

	if (!res)
	{
		params.error_string = (status_code == 401)
			? load_string_resource(IDS_STRING_VOD_CODE_REJECTED)
			: load_string_resource_fmt(IDS_STRING_ERR_LOAD_VOD, vod_error);
		return false;
	}

	save_vod_session();
	return true;
}

void plugin_tvteam::load_vod_session(const TemplateParams& params)
{
	save_vod_session();

	auto url = get_vod_url(params);
	while (!url.empty() && url.back() == L'/')
	{
		url.pop_back();
	}

	const auto& account = utils::md5_hash_hex(params.creds->login);

	std::lock_guard<std::mutex> lock(vod_mutex);
	if (url == vod_api_url && account == vod_account) return;

	vod_api_url = url;
	const auto host = url.find(L"://");
	vod_site_url = (host == std::wstring::npos) ? url : url.substr(0, url.find(L'/', host + 3));

	vod_account = account;
	vod_access_token.clear();
	vod_refresh_token.clear();
	vod_access_expire = 0;
	vod_code_required = false;

	const auto& saved = GetConfig().get_string(false, REG_VOD_TOKENS);
	if (saved.empty()) return;

	JSON_ALL_TRY
	{
		vod_refresh_token = utils::get_json_string(vod_account, nlohmann::json::parse(utils::utf16_to_utf8(saved)));
	}
	JSON_ALL_CATCH
}

void plugin_tvteam::save_vod_session()
{
	std::lock_guard<std::mutex> lock(vod_mutex);
	if (!vod_session_changed) return;

	vod_session_changed = false;

	auto tokens = nlohmann::json::object();
	const auto& saved = GetConfig().get_string(false, REG_VOD_TOKENS);
	if (!saved.empty())
	{
		JSON_ALL_TRY
		{
			auto parsed_json = nlohmann::json::parse(utils::utf16_to_utf8(saved));
			if (parsed_json.is_object())
			{
				tokens = std::move(parsed_json);
			}
		}
		JSON_ALL_CATCH
	}

	if (vod_refresh_token.empty())
	{
		tokens.erase(vod_account);
	}
	else
	{
		tokens[vod_account] = vod_refresh_token;
	}

	GetConfig().set_string(false, REG_VOD_TOKENS, tokens.empty() ? L"" : utils::utf8_to_utf16(tokens.dump()));
	GetConfig().SaveSettings();
}

std::string plugin_tvteam::get_vod_access_token()
{
	std::lock_guard<std::mutex> lock(vod_mutex);
	if (!vod_access_token.empty() && time(nullptr) < vod_access_expire)
	{
		return vod_access_token;
	}

	vod_access_token.clear();
	if (vod_refresh_token.empty())
	{
		vod_code_required = true;
		return {};
	}

	nlohmann::json request;
	request["refreshToken"] = vod_refresh_token;

	int status_code = 0;
	if (!vod_auth_request(VOD_AUTH_REFRESH, request, status_code) && (status_code == 401 || status_code == 403))
	{
		// session is expired or revoked
		vod_refresh_token.clear();
		vod_session_changed = true;
		vod_code_required = true;
	}

	return vod_access_token;
}

void plugin_tvteam::drop_vod_access_token(const std::string& token)
{
	std::lock_guard<std::mutex> lock(vod_mutex);
	// it can be already renewed by another thread
	if (vod_access_token == token)
	{
		vod_access_token.clear();
	}
}

bool plugin_tvteam::vod_auth_request(const std::wstring& path, const nlohmann::json& request, int& status_code)
{
	utils::http_request req
	{
		.url = vod_site_url + path,
		.request_headers{ CONTENT_TYPE_JSON, ACCEPT_JSON_HEADER },
		.post_data = request.dump(),
		.verb_post = true,
		.timeouts = GetConfig().GetTimeouts(),
	};

	const bool res = utils::DownloadFile(req);
	status_code = req.status_code;
	vod_error = req.error_message;
	if (!res)
	{
		LOG_PROTOCOL(std::format(L"plugin_tvteam: Media library authorization failed: {:s}", req.error_message));
		return false;
	}

	JSON_ALL_TRY
	{
		const auto& parsed_json = nlohmann::json::parse(req.body.str());
		if (parsed_json.contains("data"))
		{
			const auto& data = parsed_json["data"];
			const auto& access_token = utils::get_json_string("accessToken", data);
			if (!access_token.empty())
			{
				// refresh response may omit the refresh token, then the saved one stays valid
				const auto& refresh_token = utils::get_json_string("refreshToken", data);
				if (!refresh_token.empty() && refresh_token != vod_refresh_token)
				{
					vod_refresh_token = refresh_token;
					vod_session_changed = true;
				}

				// renew it a minute earlier
				const int expires_in = utils::get_json_int("accessExpiresIn", data);
				vod_access_expire = time(nullptr) + std::max(60, (expires_in > 0 ? expires_in : 3600) - 60);
				vod_access_token = access_token;
				vod_code_required = false;
				return true;
			}
		}
	}
	JSON_ALL_CATCH

	vod_error = L"Bad response";
	LOG_PROTOCOL(L"plugin_tvteam: No tokens in the media library authorization response");
	return false;
}

nlohmann::json plugin_tvteam::vod_request(const std::wstring& path, bool use_cache)
{
	for (int attempt = 0; attempt < 2; attempt++)
	{
		const auto& token = get_vod_access_token();
		if (token.empty()) break;

		utils::http_request req
		{
			.url = vod_api_url + path,
			.cache_ttl = use_cache ? GetConfig().get_chrono(true, REG_MAX_CACHE_TTL) : std::chrono::seconds::zero(),
			.request_headers{ "Authorization: Bearer " + token, ACCEPT_JSON_HEADER },
			.timeouts = GetConfig().GetTimeouts(),
		};

		if (utils::DownloadFile(req))
		{
			JSON_ALL_TRY
			{
				auto result = nlohmann::json::parse(req.body.str());
				if (result.is_object()) return result;
			}
			JSON_ALL_CATCH

			// bad response must not be taken from cache again
			utils::ClearCachedUrl(req.url);
			break;
		}

		LOG_PROTOCOL(std::format(L"plugin_tvteam: Can't get response ({:s}) on request: {:s}", req.error_message, req.url));
		if (req.status_code != 401) break;

		drop_vod_access_token(token);
	}

	return nlohmann::json::object();
}

std::shared_ptr<vod_movie_def> plugin_tvteam::parse_vod_card(const nlohmann::json& card, const std::wstring& category) const
{
	const auto& title = utils::get_json_wstring("title", card);
	if (title.empty() || utils::get_json_bool("adult", card)) return nullptr;

	auto movie = std::make_shared<vod_movie_def>();
	const auto& movie_id = utils::get_json_wstring("movie_id", card);
	const auto& series_key = utils::get_json_wstring("series_key", card);
	if (utils::get_json_string("kind", card) == "movie" && !movie_id.empty())
	{
		movie->id = VOD_MOVIE_PREFIX + movie_id;
	}
	else if (!series_key.empty())
	{
		movie->id = VOD_SERIES_PREFIX + series_key;
		movie->is_series = true;
	}
	else
	{
		return nullptr;
	}

	movie->title = title;
	movie->title_orig = utils::get_json_wstring("original_title", card);
	movie->year = utils::get_json_wstring("year", card);
	movie->age = utils::get_json_wstring("age_rating", card);
	movie->country = join_json_array(card, "countries");
	movie->category = category;
	if (card.contains("rating") && card["rating"].is_number())
	{
		movie->rating = std::format(L"{:.1f}", card["rating"].get<double>());
	}

	if (has_array(card, "genres"))
	{
		for (const auto& genre_item : card["genres"])
		{
			const auto& genre = utils::get_json_wstring("", genre_item);
			if (!genre.empty())
			{
				movie->genres.set_back(genre, vod_genre_def({ genre, genre }));
			}
		}
	}

	auto poster = utils::get_json_wstring("poster_thumb_url", card);
	if (poster.empty())
	{
		poster = utils::get_json_wstring("poster_url", card);
	}

	if (!poster.empty())
	{
		movie->poster_url.set_uri(poster.front() == L'/' ? vod_site_url + poster : poster);
	}

	return movie;
}

void plugin_tvteam::parse_vod(const ThreadConfig& config)
{
	auto categories = std::make_unique<vod_category_storage>();

	const auto& all_name = load_string_resource(IDS_STRING_ALL);
	auto all_category = std::make_shared<vod_category>(all_name);
	all_category->name = all_name;
	categories->set_back(all_name, all_category);

	const std::pair<std::wstring, UINT> kinds[] = {
		{ L"movie", IDS_STRING_VOD_MOVIES },
		{ L"series", IDS_STRING_VOD_SERIES },
		{ L"collection", IDS_STRING_VOD_COLLECTIONS },
	};

	const auto is_stopped = [&config]() { return ::WaitForSingleObject(config.m_hStop, 0) == WAIT_OBJECT_0; };

	utils::progress_info info{ .type = utils::ProgressType::Initializing, .maxPos = static_cast<int>(std::size(kinds)) };
	config.progress_callback(info);
	info.type = utils::ProgressType::Progress;

	for (const auto& [kind, name_id] : kinds)
	{
		const auto& name = load_string_resource(name_id);
		auto category = std::make_shared<vod_category>(kind);
		category->name = name;

		// total amount is unknown, cursor is an offset: pages are requested in parallel until the last one is reached
		bool last_page = false;
		for (int offset = 0; !last_page && !is_stopped(); offset += VOD_PAGE_SIZE * VOD_PARALLEL_REQUESTS)
		{
			std::vector<std::future<nlohmann::json>> pages;
			for (int i = 0; i < VOD_PARALLEL_REQUESTS; i++)
			{
				const auto& path = std::format(L"/catalog?lang={:s}&view=all&sort=newest&kind={:s}&cursor={:d}&limit={:d}",
											   VOD_LANGUAGE, kind, offset + i * VOD_PAGE_SIZE, VOD_PAGE_SIZE);
				pages.emplace_back(std::async(std::launch::async, [this, path]()
													 {
														 auto result = vod_request(path, true);
														 // a lost page is a hole in the list, try once more
														 return result.empty() ? vod_request(path, true) : result;
													 }));
			}

			bool loaded = false;
			for (auto& page : pages)
			{
				JSON_ALL_TRY
				{
					const auto& result = page.get();
					if (!has_array(result, "cards")) continue;

					loaded = true;
					for (const auto& card : result["cards"])
					{
						const auto& movie = parse_vod_card(card, name);
						if (movie && !category->movies.contains(movie->id))
						{
							category->movies.set_back(movie->id, movie);
							++info.value;
						}
					}

					if (!result.contains("next_cursor") || !result["next_cursor"].is_number())
					{
						last_page = true;
					}
				}
				JSON_ALL_CATCH
			}

			config.progress_callback(info);

			// server is not available
			if (!loaded) break;
		}

		if (!category->movies.empty())
		{
			categories->set_back(kind, category);
		}

		++info.curPos;
		config.progress_callback(info);
	}

	// nothing loaded: do not keep an empty list
	if (is_stopped() || categories->size() == 1)
	{
		categories.reset();
	}

	info.type = utils::ProgressType::Finalizing;
	config.progress_callback(info);
	SendNotifyParent(config.m_parent, WM_END_LOAD_JSON_PLAYLIST, (WPARAM)categories.release());
}

void plugin_tvteam::fetch_movie_info(const TemplateParams& params, vod_movie_def& movie)
{
	if (movie.id.size() < 3) return;

	load_vod_session(params);

	const auto& id = escape_id(movie.id.substr(2));
	const auto& data = vod_request(movie.is_series
								   ? std::format(L"/series/{:s}/{:s}", VOD_LANGUAGE, id)
								   : std::format(L"/movies/{:s}/{:s}?variants=all", VOD_LANGUAGE, id), true);
	save_vod_session();

	JSON_ALL_TRY
	{
		movie.description = utils::get_json_wstring("description", data);
		movie.movie_time = utils::get_json_int("duration_sec", data) / 60;

		const auto& people = data.contains("people") ? data["people"] : nlohmann::json::object();
		const auto get_person = [&people](const std::string& person_id)
		{
			return people.is_object() && people.contains(person_id) ? utils::get_json_wstring("name", people[person_id]) : std::wstring();
		};

		movie.director.clear();
		if (has_array(data, "directors"))
		{
			for (const auto& person : data["directors"])
			{
				append_name(movie.director, get_person(utils::get_json_string("", person)));
			}
		}

		movie.casting.clear();
		if (has_array(data, "actors"))
		{
			for (const auto& person : data["actors"])
			{
				append_name(movie.casting, get_person(utils::get_json_string("person_id", person)));
			}
		}

		// url is an id of the file, real url is requested by get_movie_url
		if (!movie.is_series)
		{
			if (!has_array(data, "variants")) return;

			for (const auto& variant : data["variants"])
			{
				vod_variant_def quality;
				quality.id = utils::get_json_wstring("asset_id", variant);
				if (quality.id.empty()) continue;

				quality.url = quality.id;
				append_name(quality.title, utils::get_json_wstring("resolution", variant), L" ");
				append_name(quality.title, utils::get_json_wstring("codec", variant), L" ");
				append_name(quality.title, join_json_array(variant, "audio_languages", L"/"), L" ");
				if (quality.title.empty())
				{
					quality.title = quality.id;
				}

				if (movie.url.empty())
				{
					movie.url = quality.url;
				}
				movie.qualities.set_back(quality.id, quality);
			}
			return;
		}

		if (!has_array(data, "seasons")) return;

		for (const auto& season_item : data["seasons"])
		{
			if (!has_array(season_item, "episodes")) continue;

			vod_season_def season;
			season.number = utils::get_json_wstring("season", season_item);
			season.id = season.number;

			for (const auto& episode_item : season_item["episodes"])
			{
				vod_episode_def episode;
				episode.id = utils::get_json_wstring("asset_id", episode_item);
				if (episode.id.empty()) continue;

				episode.url = episode.id;
				episode.number = utils::get_json_wstring("episode", episode_item);
				episode.title = episode.number;
				append_name(episode.title, utils::get_json_wstring("title", episode_item), L". ");
				season.episodes.set_back(episode.id, episode);
			}

			if (!season.episodes.empty())
			{
				movie.seasons.set_back(season.id, season);
			}
		}
	}
	JSON_ALL_CATCH
}

std::wstring plugin_tvteam::get_movie_url(const std::shared_ptr<Credentials>& creds, const movie_request& request, const vod_movie_def& movie)
{
	const auto& asset_id = get_variant_url(request, movie);
	if (asset_id.empty()) return {};

	TemplateParams params{ .creds = creds };
	update_provider_params(params);
	load_vod_session(params);

	// url has its own token, so it is always requested again
	const auto& result = vod_request(std::format(L"/stream/{:s}?slot=0", escape_id(asset_id)), false);
	save_vod_session();

	std::wstring url;
	JSON_ALL_TRY
	{
		if (result.contains("data"))
		{
			url = utils::get_json_wstring("streamUrl", result["data"]);
		}
	}
	JSON_ALL_CATCH

	// it is passed to the external player
	return url.starts_with(L"https://") ? url : std::wstring();
}
