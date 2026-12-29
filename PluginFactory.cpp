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
#include "PluginFactory.h"
#include "plugin_antifriz.h"
#include "plugin_edem.h"
#include "plugin_glanz.h"
#include "plugin_ipstream.h"
#include "plugin_iptvonline.h"
#include "plugin_itv.h"
#include "plugin_kineskop.h"
#include "plugin_korona.h"
#include "plugin_mirkino.h"
#include "plugin_oneott.h"
#include "plugin_ottclub.h"
#include "plugin_piktv.h"
#include "plugin_sharaclub.h"
#include "plugin_sharavoz.h"
#include "plugin_sharavozpro.h"
#include "plugin_shuriktv.h"
#include "plugin_ttv.h"
#include "plugin_tvclub.h"
#include "plugin_tvizi.h"
#include "plugin_tvteam.h"
#include "plugin_vidok.h"
#include "SettingsStorage.h"

#ifdef _DEBUG
#define new DEBUG_NEW
#endif

// special plugin id. all these plugins has own implementation not covered by configuration
constexpr const char* const antifriz = "antifriz";
constexpr const char* const cbilling = "cbilling";
constexpr const char* const edem = "edem";
constexpr const char* const glanz = "glanz";
constexpr const char* const ipstream = "ipstream";
constexpr const char* const iptvonline = "iptvonline";
constexpr const char* const itv = "itv";
constexpr const char* const kineskop = "kineskop";
constexpr const char* const korona = "korona";
constexpr const char* const mirkino = "mirkino";
constexpr const char* const oneott = "oneott";
constexpr const char* const ottclub = "ottclub";
constexpr const char* const piktv = "piktv";
constexpr const char* const sharaclub = "sharaclub";
constexpr const char* const sharavoz = "sharavoz";
constexpr const char* const sharavozpro = "sharavozpro";
constexpr const char* const shuriktv = "shuriktv";
constexpr const char* const ttv = "ttv";
constexpr const char* const tvclub = "tvclub";
constexpr const char* const tvizi = "tvizi";
constexpr const char* const tvteam = "tvteam";
constexpr const char* const vidok = "vidok";
constexpr const char* const custom = "~custom";


std::shared_ptr<base_plugin> PluginFactory::create_plugin(const std::string& type)
{
	std::shared_ptr<base_plugin> plugin;

	const auto& it_s = m_config_storage.find(type);

	if (type == antifriz)
	{
		plugin = std::make_shared<plugin_antifriz>();
	}
	else if (type == cbilling)
	{
		plugin = std::make_shared<plugin_cbilling>();
	}
	else if (type == edem)
	{
		plugin = std::make_shared<plugin_edem>();
	}
	else if (type == glanz)
	{
		plugin = std::make_shared<plugin_glanz>();
	}
	else if (type == ipstream)
	{
		plugin = std::make_shared<plugin_ipstream>();
	}
	else if (type == iptvonline)
	{
		plugin = std::make_shared<plugin_iptvonline>();
	}
	else if (type == itv)
	{
		plugin = std::make_shared<plugin_itv>();
	}
	else if (type == kineskop)
	{
		plugin = std::make_shared<plugin_kineskop>();
	}
	else if (type == korona)
	{
		plugin = std::make_shared<plugin_korona>();
	}
	else if (type == mirkino)
	{
		plugin = std::make_shared<plugin_mirkino>();
	}
	else if (type == oneott)
	{
		plugin = std::make_shared<plugin_oneott>();
	}
	else if (type == ottclub)
	{
		plugin = std::make_shared<plugin_ottclub>();
	}
	else if (type == piktv)
	{
		plugin = std::make_shared<plugin_piktv>();
	}
	else if (type == sharaclub)
	{
		plugin = std::make_shared<plugin_sharaclub>();
	}
	else if (type == sharavoz)
	{
		plugin = std::make_shared<plugin_sharavoz>();
	}
	else if (type == sharavozpro)
	{
		plugin = std::make_shared<plugin_sharavozpro>();
	}
	else if (type == shuriktv)
	{
		plugin = std::make_shared<plugin_shuriktv>();
	}
	else if (type == ttv)
	{
		plugin = std::make_shared<plugin_ttv>();
	}
	else if (type == tvclub)
	{
		plugin = std::make_shared<plugin_tvclub>();
	}
	else if (type == tvizi)
	{
		plugin = std::make_shared<plugin_tvizi>();
	}
	else if (type == tvteam)
	{
		plugin = std::make_shared<plugin_tvteam>();
	}
	else if (type == vidok)
	{
		plugin = std::make_shared<plugin_vidok>();
	}
	else if (it_s != m_config_storage.end())
	{
		plugin = std::make_shared<base_plugin>();
	}

	if (plugin)
	{
		plugin->set_plugin_type(type);
		plugin->set_internal_name(type);
		plugin->copy_config(it_s->second);
	}

	return plugin;
}

EpgParameters PluginFactory::get_epg_preset(const std::string& name) const
{
	if (const auto& pair = m_known_presets.find(name); pair != m_known_presets.end())
	{
		return pair->second;
	}

	return {};
}

const std::map<std::string, EpgParameters>& PluginFactory::get_epg_presets() const
{
	return m_known_presets;
}

std::string PluginFactory::find_epg_preset(const EpgParameters& params, const std::string& preferred) const
{
	// name can contain alias: "proiptv (edem)"
	const auto& name = preferred.substr(0, preferred.find(" ("));
	if (const auto& it = m_known_presets.find(name); it != m_known_presets.end() && it->second.is_same_parser(params))
	{
		return name;
	}

	std::string found;
	for (const auto& [key, preset] : m_known_presets)
	{
		if (!preset.is_same_parser(params)) continue;

		if (preset.epg_url == params.epg_url)
		{
			return key;
		}

		if (found.empty())
		{
			found = key;
		}
	}

	return found;
}

void PluginFactory::name_epg_sources(const std::string& type, std::vector<EpgParameters>& params) const
{
	const auto& pair = m_config_storage.find(type);
	for (auto& param : params)
	{
		if (param.epg_preset != param.epg_param) continue;

		std::string name;
		if (pair != m_config_storage.end())
		{
			// source of the user config, use the name from the default config
			const auto& defaults = pair->second.get_epg_parameters();
			const auto& it = std::find_if(defaults.begin(), defaults.end(), [&param](const auto& item)
										  {
											  return item.epg_param == param.epg_param && item.is_same_parser(param);
										  });
			if (it != defaults.end())
			{
				name = it->epg_preset;
			}
		}

		if (name.empty())
		{
			name = find_epg_preset(param, type);
		}

		if (!name.empty() && std::none_of(params.begin(), params.end(), [&name](const auto& item) { return item.epg_preset == name; }))
		{
			param.epg_preset = name;
		}
	}
}

IconPackInfo PluginFactory::get_icon_pack_info(const size_t idx) const
{
	if (idx < m_image_libs.size())
	{
		return m_image_libs[idx];
	}

	return {};
}

const std::vector<IconPackInfo>& PluginFactory::get_icon_packs() const
{
	return m_image_libs;
}

void PluginFactory::add_config_presets(const nlohmann::json& presets, plugin_config& cfg) const
{
	// "epg_presets": [{ "name": "proiptv", "alias": "edem" }], other fields overrides values of the preset
	auto& params = cfg.get_epg_parameters();
	for (const auto& item : presets)
	{
		const auto& name = utils::get_json_string("name", item);
		const auto& pair = m_known_presets.find(name);
		if (pair == m_known_presets.end()) continue;

		EpgParameters param = pair->second;
		param.epg_preset = name;
		if (const auto& alias = utils::get_json_string("alias", item); !alias.empty())
		{
			param.preset_id = alias;
			param.epg_preset = std::format("{:s} ({:s})", name, alias);
		}
		EpgParameters::from_json_wrapper(item, param);
		params.emplace_back(param);
	}

	// set epg_param
	cfg.normalize_epg_params();
}

bool PluginFactory::load_configs(bool dev /*= false*/)
{
	bool res = false;
	std::stringstream data;
	m_known_presets.clear();

	if (!dev)
	{
		const auto& url = std::format(L"{:s}/editor/configs?ver={:d}.{:d}.{:d}", utils::utf8_to_utf16(g_szServerPath), MAJOR, MINOR, BUILD);
		utils::http_request req{
			.url = url,
			.timeouts = GetConfig().GetTimeouts(),
		};
		req.user_agent = std::format(L"IPTV Channel Editor/{:d}.{:d}.{:d}", MAJOR, MINOR, BUILD);
		if (utils::AsyncDownloadFile(req).get())
		{
			std::swap(data, req.body);
		}
	}

	nlohmann::json config;
	// downloaded config can be broken (proxy error page etc.). Parse it here to be able to fallback to the local copy
	if (data.rdbuf()->_Get_buffer_view()._Size != 0)
	{
		config = nlohmann::json::parse(data.str(), nullptr, false);
		if (config.is_discarded() || !config.is_object() || !config.contains("plugins"))
		{
			LOG_PROTOCOL("Downloaded config is not valid, use local copy");
			config = nlohmann::json();
		}
	}

	if (config.empty())
	{
		std::wstring path;
		path = std::format(L"{:s}defaults_{:d}.{:d}.json", GetDevAppPath(), MAJOR, MINOR);
		std::ifstream in_file(path);
		if (in_file.good())
		{
			std::stringstream local_data;
			local_data << in_file.rdbuf();
			in_file.close();
			config = nlohmann::json::parse(local_data.str(), nullptr, false);
			if (config.is_discarded())
			{
				config = nlohmann::json();
			}
		}
	}

	JSON_ALL_TRY
	{

		for (const auto& item : config["epg_presets"].items())
		{
			EpgParameters preset;
			EpgParameters::from_json_wrapper(item.value(), preset);
			m_known_presets.emplace(item.key(), preset);
		}

		for (const auto& item : config["image_libs"].items())
		{
			IconPackInfo preset;
			IconPackInfo::from_json_wrapper(item.value(), preset);
			m_image_libs.emplace_back(preset);
		}

		for (const auto& item : config["plugins"].items())
		{
			plugin_config cfg;
			cfg.clear();
			plugin_config::from_json_wrapper(item.value(), cfg);
			if (item.value().contains("epg_presets"))
			{
				add_config_presets(item.value()["epg_presets"], cfg);
			}
			name_epg_sources(item.key(), cfg.get_epg_parameters());

			if (cfg.get_enabled())
			{
				m_config_storage.emplace(item.key(), cfg);
			}
		}

		res = !m_config_storage.empty();
	}
	JSON_ALL_CATCH

	return res;
}

const std::map<std::string, plugin_config>& PluginFactory::get_all_configs() const
{
	return m_config_storage;
}

const plugin_config PluginFactory::get_config(const std::string& type) const
{
	const auto it = m_config_storage.find(type);
	return it != m_config_storage.end() ? it->second : plugin_config();
}