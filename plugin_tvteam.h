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
#include <atomic>
#include <mutex>
#include "base_plugin.h"

// API documentation https://tv.team/api/manual.php

class plugin_tvteam : public base_plugin
{
public:
	bool get_api_token(TemplateParams& params, std::string& api_token) override;
	void parse_account_info(TemplateParams& params) override;
	bool set_server(TemplateParams& params) override;

	// legacy plugin does not support media library of this provider
	bool is_vod_available(const Credentials& creds) const override { return !creds.legacy_plugin && base_plugin::is_vod_available(creds); }
	bool get_vod_api_token(TemplateParams& params, std::string& api_token) override;
	bool is_vod_code_required() const override { return vod_code_required; }
	bool exchange_vod_code(TemplateParams& params, const std::wstring& code) override;
	void parse_vod(const ThreadConfig& config) override;
	void fetch_movie_info(const TemplateParams& params, vod_movie_def& movie) override;
	std::wstring get_movie_url(const std::shared_ptr<Credentials>& creds, const movie_request& request, const vod_movie_def& movie) override;

private:
	// must be called from the UI thread: reads and writes settings
	void load_vod_session(const TemplateParams& params);
	void save_vod_session();

	std::string get_vod_access_token();
	void drop_vod_access_token(const std::string& token);
	bool vod_auth_request(const std::wstring& path, const nlohmann::json& request, int& status_code);
	nlohmann::json vod_request(const std::wstring& path, bool use_cache);
	std::shared_ptr<vod_movie_def> parse_vod_card(const nlohmann::json& card, const std::wstring& category) const;

private:
	std::wstring session_id_name;

	// media library has its own authorization by one-time code
	std::wstring vod_api_url;
	std::wstring vod_site_url;
	std::string vod_account; // hash of the login
	// catalog pages are loaded by several threads, tokens are used under this lock
	std::mutex vod_mutex;
	std::string vod_access_token;
	std::string vod_refresh_token;
	time_t vod_access_expire = 0;
	bool vod_session_changed = false;
	std::atomic<bool> vod_code_required = false;
	std::wstring vod_error;
};
