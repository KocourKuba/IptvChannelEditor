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
#include "plugin_config.h"
#include "SettingsStorage.h"
#include "Constants.h"
#include "PluginFactory.h"

plugin_config::plugin_config()
{
	class_name = "default_config";
}

void plugin_config::configure_plugin()
{
	JSON_ALL_TRY
	{
		const auto& custom_sources = GetConfig().get_string(false, REG_CUSTOM_XMLTV_SOURCE);
		if (!custom_sources.empty())
		{
			const auto& sources = nlohmann::json::parse(custom_sources);
			set_custom_epg_urls(sources.get<std::vector<DynamicParamsInfo>>());
		}
	}
	JSON_ALL_CATCH
}

const PlaylistTemplateInfo& plugin_config::get_playlist_info(size_t idx) const
{
	static PlaylistTemplateInfo emptyInfo;

	if (idx != -1 && idx >= playlist_templates.size())
	{
		idx = 0;
	}

	return playlist_templates.empty() ? emptyInfo : playlist_templates[idx];
}

PlaylistTemplateInfo& plugin_config::get_playlist_info(size_t idx)
{
	static PlaylistTemplateInfo emptyInfo;

	if (idx != -1 && idx >= playlist_templates.size())
	{
		idx = 0;
	}

	return playlist_templates.empty() ? emptyInfo : playlist_templates[idx];
}

const PlaylistTemplateInfo& plugin_config::get_vod_info(size_t idx) const
{
	static PlaylistTemplateInfo emptyInfo;

	if (idx != -1 && idx >= vod_templates.size())
	{
		idx = 0;
	}

	return vod_templates.empty() ? emptyInfo : vod_templates[idx];
}

PlaylistTemplateInfo& plugin_config::get_vod_info(size_t idx)
{
	static PlaylistTemplateInfo emptyInfo;

	if (idx != -1 && idx >= vod_templates.size())
	{
		idx = 0;
	}

	return vod_templates.empty() ? emptyInfo : vod_templates[idx];
}

void plugin_config::clear()
{
	config_version = CONFIG_VERSION;
	title.clear();
	name.clear();
	user_agent = "DuneHD/1.0";
	access_type = AccountAccessType::enNone;
	provider_url.clear();

	balance_support = false;

	playlist_template_index = 0;
	playlist_templates.clear();

	servers_list.clear();
	qualities_list.clear();
	devices_list.clear();
	profiles_list.clear();
	domains_list.clear();
	api_domains_list.clear();

	static_servers = false;
	static_domains = false;
	static_qualities = false;
	static_devices = false;
	static_profiles = false;

	files_list.clear();

	manifest_list = {
		{"boot", "" },
		{"boot_end", "bin/update_suppliers.sh" },
		{"gui_start", "" },
		{"install", "#install" },
		{"uninstall", "#uninstall" },
		{"update", "#update" },
	};

	vod_template_index = 0;
	vod_templates.clear();
	vod_engine = VodEngine::enNone;
	vod_filter = false;
	PlaylistTemplateInfo vod_info(IDS_STRING_EDEM_STANDARD);
	vod_templates.emplace_back(vod_info);

	streams_config.fill(StreamParameters());

	internal_epg_urls.clear();
	epg_params.clear();
	epg_presets.clear();
}

bool plugin_config::save_plugin_parameters(const std::wstring& filename, const std::wstring& parent_name, bool use_full_path/* = false*/)
{
	std::filesystem::path full_path;
	if (use_full_path)
	{
		full_path = filename;
	}
	else
	{
		std::filesystem::path config_dir(GetConfig().get_string(true, REG_SAVE_SETTINGS_PATH) + parent_name);
		std::filesystem::create_directories(config_dir);
		full_path = config_dir.append(filename);
	}

	bool res = false;
	JSON_ALL_TRY
	{
		config_version = CONFIG_VERSION;
		nlohmann::json node = *this;

		const auto& str = node.dump(2);
		std::ofstream out_stream(full_path, std::ofstream::binary);
		out_stream << str << std::endl;
		res = true;
	}
	JSON_ALL_CATCH

	return res;
}

void plugin_config::load_plugin_parameters(const std::wstring& filename, const std::wstring& parent_name)
{
	std::filesystem::path config_dir = GetConfig().get_string(true, REG_SAVE_SETTINGS_PATH) + parent_name;
	config_dir.append(filename);
	std::ifstream in_stream(config_dir.c_str());
	if (in_stream.good())
	{
		clear();
		config_version.clear();
		JSON_ALL_TRY
		{
			nlohmann::json node;
			in_stream >> node;
			from_json(node, *this);
			GetPluginFactory().name_epg_sources(utils::utf16_to_utf8(parent_name), epg_params);
		}
		JSON_ALL_CATCH
	}
}

std::wstring plugin_config::get_internal_epg_url(const std::wstring& source_id)
{
	const auto& it = std::find_if(internal_epg_urls.begin(), internal_epg_urls.end(), [source_id](const auto& item)
								  {
									  return item.get_id() == source_id;
								  });
	return it != internal_epg_urls.end() ? it->get_name() : L"";
}

void plugin_config::normalize_epg_params()
{
	static constexpr std::array names = { "first", "second" };
	for (size_t i = 0; i < epg_params.size(); ++i)
	{
		auto& param = epg_params[i];
		if (param.epg_param.empty())
		{
			param.epg_param = i < names.size() ? names[i] : std::format("source{:d}", i + 1);
		}

		if (param.epg_preset.empty())
		{
			param.epg_preset = param.epg_param;
		}
	}

	std::erase_if(epg_params, [](const auto& item) { return item.epg_url.empty(); });
}

std::vector<EpgParameters> plugin_config::load_own_epg_sources()
{
	std::vector<EpgParameters> own;
	JSON_ALL_TRY
	{
		const auto& data = GetConfig().get_string(true, REG_EPG_OWN_SOURCES);
		if (!data.empty())
		{
			own = nlohmann::json::parse(data).get<std::vector<EpgParameters>>();
		}
	}
	JSON_ALL_CATCH

	return own;
}

void plugin_config::save_own_epg_sources(const std::vector<EpgParameters>& sources)
{
	JSON_ALL_TRY
	{
		const nlohmann::json data = sources;
		GetConfig().set_string(true, REG_EPG_OWN_SOURCES, sources.empty() ? L"" : utils::utf8_to_utf16(nlohmann::to_string(data)));
	}
	JSON_ALL_CATCH
}

void plugin_config::rename_own_epg_source(const std::string& old_name, const std::string& new_name)
{
	const auto current = GetConfig().get_plugin_type();
	for (const auto& [type, config] : GetPluginFactory().get_all_configs())
	{
		GetConfig().set_plugin_type(type);
		JSON_ALL_TRY
		{
			const auto& data = GetConfig().get_string(false, REG_JSON_SOURCES);
			if (data.empty()) continue;

			bool changed = false;
			auto sources = nlohmann::json::parse(data).get<std::vector<EpgSource>>();
			for (auto& item : sources)
			{
				if (item.type == EpgSourceType::enOwn && item.params.epg_preset == old_name)
				{
					item.params.epg_preset = new_name;
					changed = true;
				}
			}

			if (changed)
			{
				const nlohmann::json node = sources;
				GetConfig().set_string(false, REG_JSON_SOURCES, utils::utf8_to_utf16(nlohmann::to_string(node)));
			}
		}
		JSON_ALL_CATCH
	}
	GetConfig().set_plugin_type(current);
}

std::vector<EpgSource> plugin_config::get_epg_source_list() const
{
	std::vector<EpgSource> list;
	const auto& data = GetConfig().get_string(false, REG_JSON_SOURCES);
	if (data.empty())
	{
		for (const auto& param : epg_params)
		{
			list.emplace_back(EpgSourceType::enConfig, param);
		}
		return list;
	}

	std::vector<EpgSource> saved;
	JSON_ALL_TRY
	{
		saved = nlohmann::json::parse(data).get<std::vector<EpgSource>>();
	}
	JSON_ALL_CATCH

	const auto& own = load_own_epg_sources();
	for (auto& item : saved)
	{
		// parameters of the config and own sources are references, always use actual values
		if (item.type != EpgSourceType::enPreset)
		{
			const bool is_config = item.type == EpgSourceType::enConfig;
			const auto& storage = is_config ? epg_params : own;
			const auto& it = std::find_if(storage.begin(), storage.end(), [&](const auto& param)
										  {
											  return is_config ? param.epg_param == item.params.epg_param : param.epg_preset == item.params.epg_preset;
										  });
			if (it == storage.end()) continue;

			item.params = *it;
		}

		list.emplace_back(item);
	}

	return list;
}

void plugin_config::set_epg_source_list(const std::vector<EpgSource>& sources)
{
	std::vector<EpgSource> saved;
	for (const auto& item : sources)
	{
		auto& it = saved.emplace_back(item);
		if (item.type != EpgSourceType::enPreset)
		{
			it.params = EpgParameters();
			it.params.epg_param = item.params.epg_param;
			it.params.epg_preset = item.params.epg_preset;
		}
	}

	JSON_ALL_TRY
	{
		const nlohmann::json data = saved;
		GetConfig().set_string(false, REG_JSON_SOURCES, utils::utf8_to_utf16(nlohmann::to_string(data)));
	}
	JSON_ALL_CATCH
}

std::vector<EpgParameters> plugin_config::get_epg_sources() const
{
	std::vector<EpgParameters> result;
	for (const auto& item : get_epg_source_list())
	{
		if (!item.params.epg_url.empty())
		{
			result.emplace_back(item.params);
		}
	}

	return result;
}

void plugin_config::apply_epg_sources()
{
	epg_id_source = get_main_epg_id_source();
	epg_params = get_epg_sources();
	epg_presets.clear();
	for (const auto& param : epg_params)
	{
		epg_presets.emplace_back(param.epg_preset);
	}
}

nlohmann::json plugin_config::get_epg_root(const EpgParameters& epg_param, const nlohmann::json& epg_data)
{
	std::string epg_root = epg_param.epg_root;
	nlohmann::json ch_data = epg_data;
	if (epg_root.empty())
	{
		return ch_data;
	}

	if (epg_root.find('|') == std::string::npos)
	{
		return ch_data.contains(epg_root) ? ch_data[epg_root] : nlohmann::json();
	}

	JSON_ALL_TRY
	{
		const auto& tokens = utils::regex_split(epg_root, "\\|");
		for (auto token : tokens)
		{
			if (token.front() != '[')
			{
				if (ch_data.contains(token))
				{
					epg_root = token;
					ch_data = ch_data[epg_root];
				}
			}
			else if (ch_data.is_array())
			{
				int idx = utils::char_to_int(utils::string_trim(token, "[]"));
				if (idx < (int)ch_data.size() && !ch_data[idx].empty())
				{
					epg_root = std::move(token);
					ch_data = ch_data[idx];
				}
			}
		}
		return ch_data;
	}
	JSON_ALL_CATCH

	return {};
}

void plugin_config::update_provider_params(TemplateParams& params)
{
	fill_servers_list(params);
	fill_domains_list(params);
	fill_devices_list(params);
	fill_profiles_list(params);
	fill_qualities_list(params);
}
