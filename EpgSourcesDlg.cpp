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
#include "IPTVChannelEditor.h"
#include "EpgSourcesDlg.h"
#include "EpgListDlg.h"
#include "PluginFactory.h"
#include "SettingsStorage.h"
#include "Constants.h"

#ifdef _DEBUG
#define new DEBUG_NEW
#endif

constexpr auto PROIPTV_PRESET = "proiptv";
constexpr auto PROIPTV_SERVER = L"http://epg.proiptv.info";
constexpr auto PRESETS_FILE = L"/epg_presets.json";
constexpr auto SERVER_TEMPLATE = L"http://your.server";

static std::wstring GetDlgText(const CWnd& dlg, int id)
{
	CString text;
	dlg.GetDlgItemText(id, text);
	return text.Trim().GetString();
}

//////////////////////////////////////////////////////////////////////////
// EpgSourceContext

static void ShowJson(const std::string& body)
{
	const auto& parsed_json = nlohmann::json::parse(body, nullptr, false);

	const auto out_file = std::filesystem::temp_directory_path() / L"epg_test.json";
	std::ofstream out_stream(out_file, std::ofstream::binary);
	out_stream << (parsed_json.is_discarded() ? body : parsed_json.dump(2, ' ', false, nlohmann::json::error_handler_t::replace)) << std::endl;
	out_stream.close();

	// ShellExecute can't be used: it starts exe of the packaged Windows 11 Notepad directly and it fails without its package
	STARTUPINFO si{};
	si.cb = sizeof(si);
	PROCESS_INFORMATION pi{};
	CString cmd;
	cmd.Format(_T("\"notepad.exe\" \"%s\""), out_file.c_str());
	if (CreateProcess(nullptr, cmd.GetBuffer(), nullptr, nullptr, FALSE, 0, nullptr, nullptr, &si, &pi))
	{
		CloseHandle(pi.hProcess);
		CloseHandle(pi.hThread);
	}
}

static time_t GetDayStart(time_t time)
{
	std::tm lt{};
	localtime_s(&lt, &time);
	lt.tm_hour = 0;
	lt.tm_min = 0;
	lt.tm_sec = 0;
	lt.tm_isdst = -1;
	return std::mktime(&lt);
}

void EpgSourceContext::TestSource(CWnd* pParent, const EpgParameters& params, const uri_stream& uri, const std::wstring& epg_id, time_t for_time) const
{
	// last answer of the source
	std::wstring url;
	std::string body;
	std::wstring error;
	EpgStorageItem epg;

	const auto& load_epg = [&](time_t day) -> bool
	{
		CWaitCursor cur;

		TemplateParams tpl_params
		{
			.creds = m_account
		};

		// link can be the same for all days
		if (!url.empty() && url == m_plugin->compile_epg_url(params, epg_id, day, &uri, tpl_params)) return true;

		url.clear();
		body.clear();
		epg.clear();

		utils::http_request req;
		const bool res = m_plugin->download_json_epg(req, params, epg_id, day, &uri, tpl_params);
		url = req.url;
		if (!res)
		{
			error = req.error_message;
			return false;
		}

		body = req.body.str();
		const auto& parsed_json = nlohmann::json::parse(body, nullptr, false);
		if (!parsed_json.is_discarded())
		{
			JSON_ALL_TRY
			{
				epg = base_plugin::parse_json_epg(params, parsed_json);
			}
			JSON_ALL_CATCH
		}
		return true;
	};

	if (!load_epg(for_time))
	{
		pParent->MessageBox(load_string_resource_fmt(IDS_STRING_EPG_TEST_FAILED, url, error).c_str(),
							load_string_resource(IDS_STRING_JSON_SOURCES).c_str(), MB_ICONERROR | MB_OK);
		return;
	}

	if (epg.empty())
	{
		const auto& msg = load_string_resource_fmt(IDS_STRING_EPG_TEST_RESULT, url, epg.size(), L"");
		if (IDYES == pParent->MessageBox(msg.c_str(), load_string_resource(IDS_STRING_JSON_SOURCES).c_str(), MB_ICONWARNING | MB_YESNO | MB_DEFBUTTON2))
		{
			ShowJson(body);
		}
		return;
	}

	uri_stream info = uri;
	const time_t time_shift = info.get_time_shift_hours() * 3600 + info.get_time_shift_mins() * 60;
	const time_t day = GetDayStart(for_time);
	const time_t now = time(nullptr);

	CEpgListDlg dlg(pParent);
	dlg.m_plugin = m_plugin;
	dlg.m_params.creds = m_account;
	dlg.m_params.streamSubtype = m_stream_type;
	dlg.m_info = &info;
	dlg.m_use_archive = m_uri != nullptr;
	dlg.m_start_time = GetDayStart(now) == day ? now : day;
	// answer has no programs for the requested day, show the nearest day
	if (const auto& it = epg.lower_bound(day + time_shift); it == epg.end())
	{
		dlg.m_start_time = epg.rbegin()->first - time_shift;
	}
	else if (GetDayStart(it->first - time_shift) != day)
	{
		dlg.m_start_time = it->first - time_shift;
	}
	dlg.m_load_epg = [&](time_t selected) -> EpgListData
	{
		load_epg(selected);
		return { url, epg };
	};
	dlg.m_show_json = [&]() { ShowJson(body); };
	dlg.DoModal();
}

//////////////////////////////////////////////////////////////////////////
// CEpgSourcesDlg dialog

IMPLEMENT_DYNAMIC(CEpgSourcesDlg, CDialogEx)

BEGIN_MESSAGE_MAP(CEpgSourcesDlg, CDialogEx)
	ON_WM_GETMINMAXINFO()
	ON_WM_SIZE()
	ON_BN_CLICKED(IDC_BUTTON_ADD, &CEpgSourcesDlg::OnBnClickedButtonAdd)
	ON_BN_CLICKED(IDC_BUTTON_EPG_EDIT, &CEpgSourcesDlg::OnBnClickedButtonEdit)
	ON_BN_CLICKED(IDC_BUTTON_COPY, &CEpgSourcesDlg::OnBnClickedButtonCopy)
	ON_BN_CLICKED(IDC_BUTTON_REMOVE, &CEpgSourcesDlg::OnBnClickedButtonRemove)
	ON_BN_CLICKED(IDC_BUTTON_MOVE_UP, &CEpgSourcesDlg::OnBnClickedButtonUp)
	ON_BN_CLICKED(IDC_BUTTON_MOVE_DOWN, &CEpgSourcesDlg::OnBnClickedButtonDown)
	ON_BN_CLICKED(IDC_BUTTON_EPG_SHOW, &CEpgSourcesDlg::OnBnClickedButtonTest)
	ON_NOTIFY(NM_DBLCLK, IDC_LIST_EPG_SOURCES, &CEpgSourcesDlg::OnNMDblclkList)
	ON_NOTIFY(LVN_ITEMCHANGED, IDC_LIST_EPG_SOURCES, &CEpgSourcesDlg::OnLvnItemchangedList)
END_MESSAGE_MAP()

CEpgSourcesDlg::CEpgSourcesDlg(CWnd* pParent /*=nullptr*/) : CDialogEx(IDD_DIALOG_EPG_SOURCES, pParent)
{
}

void CEpgSourcesDlg::DoDataExchange(CDataExchange* pDX)
{
	__super::DoDataExchange(pDX);

	DDX_Control(pDX, IDC_LIST_EPG_SOURCES, m_wndList);
}

BOOL CEpgSourcesDlg::OnInitDialog()
{
	__super::OnInitDialog();

	m_wndList.SetExtendedStyle(m_wndList.GetExtendedStyle() | LVS_EX_GRIDLINES | LVS_EX_FULLROWSELECT);

	CRect rect;
	m_wndList.GetClientRect(&rect);
	const int width = rect.Width() - GetSystemMetrics(SM_CXVSCROLL);
	const int name_width = width * 28 / 100;
	const int type_width = width * 24 / 100;
	m_wndList.InsertColumn(0, load_string_resource(IDS_STRING_NAME).c_str(), LVCFMT_LEFT, name_width);
	m_wndList.InsertColumn(1, load_string_resource(IDS_STRING_EPG_SOURCE_TYPE).c_str(), LVCFMT_LEFT, type_width);
	m_wndList.InsertColumn(2, load_string_resource(IDS_STRING_VALUE).c_str(), LVCFMT_LEFT, width - name_width - type_width);

	m_sources = m_plugin->get_epg_source_list();
	m_config_params = m_plugin->get_epg_parameters();
	m_own = plugin_config::load_own_epg_sources();

	FillList(0);

	CRect window_rect;
	GetWindowRect(&window_rect);
	m_min_size = window_rect.Size();
	RestoreWindowPos(GetSafeHwnd(), REG_EPG_SOURCES_WINDOW_POS);
	AdjustColumns();

	return TRUE;  // return TRUE unless you set the focus to a control
}

BOOL CEpgSourcesDlg::DestroyWindow()
{
	SaveWindowPos(GetSafeHwnd(), REG_EPG_SOURCES_WINDOW_POS);

	return __super::DestroyWindow();
}

void CEpgSourcesDlg::OnGetMinMaxInfo(MINMAXINFO FAR* lpMMI)
{
	if (m_min_size.cx != 0)
	{
		lpMMI->ptMinTrackSize = { m_min_size.cx, m_min_size.cy };
	}

	__super::OnGetMinMaxInfo(lpMMI);
}

void CEpgSourcesDlg::OnSize(UINT nType, int cx, int cy)
{
	__super::OnSize(nType, cx, cy);

	AdjustColumns();
}

void CEpgSourcesDlg::AdjustColumns()
{
	if (!m_wndList.GetSafeHwnd() || m_wndList.GetHeaderCtrl()->GetItemCount() < 3) return;

	// link uses all free space
	CRect rect;
	m_wndList.GetWindowRect(&rect);
	const int width = rect.Width() - 2 * GetSystemMetrics(SM_CXEDGE) - GetSystemMetrics(SM_CXVSCROLL);
	m_wndList.SetColumnWidth(2, std::max(50, width - m_wndList.GetColumnWidth(0) - m_wndList.GetColumnWidth(1)));
}

void CEpgSourcesDlg::OnOK()
{
	plugin_config::save_own_epg_sources(m_own);
	for (const auto& [old_name, new_name] : m_renamed)
	{
		plugin_config::rename_own_epg_source(old_name, new_name);
	}

	__super::OnOK();
}

int CEpgSourcesDlg::GetSelected() const
{
	const int idx = m_wndList.GetNextItem(-1, LVNI_SELECTED);
	return idx >= 0 && idx < (int)m_sources.size() ? idx : -1;
}

bool CEpgSourcesDlg::IsEditable(const EpgSource& source) const
{
	switch (source.type)
	{
		case EpgSourceType::enOwn:
			return true;
		case EpgSourceType::enConfig:
			// default config is never saved
			return !m_account->get_config().empty();
		default:
			return false;
	}
}

bool CEpgSourcesDlg::IsNameUsed(const std::string& name) const
{
	const auto& is_equal = [&name](const EpgParameters& item) { return item.epg_preset == name; };
	return std::any_of(m_sources.begin(), m_sources.end(), [&](const auto& item) { return is_equal(item.params); })
		|| std::any_of(m_own.begin(), m_own.end(), is_equal)
		|| std::any_of(m_config_params.begin(), m_config_params.end(), is_equal)
		|| GetPluginFactory().get_epg_presets().contains(name);
}

std::string CEpgSourcesDlg::MakeUniqueName(const std::string& name) const
{
	std::string result = name;
	for (int i = 2; IsNameUsed(result); ++i)
	{
		result = std::format("{:s} {:d}", name, i);
	}

	return result;
}

void CEpgSourcesDlg::FillList(int selected)
{
	m_wndList.DeleteAllItems();
	int idx = 0;
	for (const auto& item : m_sources)
	{
		UINT type_id = IDS_STRING_EPG_SOURCE_CONFIG;
		if (item.type == EpgSourceType::enPreset)
			type_id = IDS_STRING_EPG_SOURCE_PRESET;
		else if (item.type == EpgSourceType::enOwn)
			type_id = IDS_STRING_EPG_SOURCE_OWN;

		m_wndList.InsertItem(idx, item.params.get_epg_preset().c_str());
		m_wndList.SetItemText(idx, 1, load_string_resource(type_id).c_str());
		m_wndList.SetItemText(idx, 2, item.params.get_epg_url().c_str());
		++idx;
	}

	if (idx != 0)
	{
		selected = std::clamp(selected, 0, idx - 1);
		m_wndList.SetItemState(selected, LVIS_SELECTED | LVIS_FOCUSED, LVIS_SELECTED | LVIS_FOCUSED);
		m_wndList.EnsureVisible(selected, FALSE);
	}

	UpdateButtons();
}

void CEpgSourcesDlg::UpdateButtons()
{
	const int idx = GetSelected();
	const BOOL selected = idx != -1;
	GetDlgItem(IDC_BUTTON_EPG_EDIT)->EnableWindow(selected);
	GetDlgItem(IDC_BUTTON_COPY)->EnableWindow(selected);
	GetDlgItem(IDC_BUTTON_REMOVE)->EnableWindow(selected);
	GetDlgItem(IDC_BUTTON_MOVE_UP)->EnableWindow(idx > 0);
	GetDlgItem(IDC_BUTTON_MOVE_DOWN)->EnableWindow(selected && idx + 1 < (int)m_sources.size());
	GetDlgItem(IDC_BUTTON_EPG_SHOW)->EnableWindow(selected && m_uri != nullptr);
}

void CEpgSourcesDlg::MoveSource(int offset)
{
	const int idx = GetSelected();
	const int new_idx = idx + offset;
	if (idx == -1 || new_idx < 0 || new_idx >= (int)m_sources.size()) return;

	std::swap(m_sources[idx], m_sources[new_idx]);
	FillList(new_idx);
}

void CEpgSourcesDlg::AddSource(EpgSourceType type, const EpgParameters& params)
{
	m_sources.emplace_back(type, params);
	FillList((int)m_sources.size() - 1);
}

void CEpgSourcesDlg::AddOwnSource(EpgParameters params)
{
	// own source has no relation to the config
	params.epg_param.clear();

	CEpgSourceEditDlg dlg(*this, this);
	dlg.m_params = std::move(params);
	dlg.m_own = m_own;
	dlg.m_is_name_used = [this](const std::string& name) { return IsNameUsed(name); };
	if (dlg.DoModal() == IDOK)
	{
		m_own.emplace_back(dlg.m_params);
		AddSource(EpgSourceType::enOwn, dlg.m_params);
	}
}

void CEpgSourcesDlg::OnBnClickedButtonAdd()
{
	enum : UINT { ID_ADD_SERVER = 1, ID_ADD_NEW, ID_ADD_FIRST };

	std::vector<std::pair<EpgSourceType, EpgParameters>> items;

	CMenu menu;
	menu.CreatePopupMenu();
	const auto& add_items = [&](EpgSourceType type, const std::vector<EpgParameters>& params)
	{
		bool added = false;
		for (const auto& param : params)
		{
			// source can be added only once
			if (std::any_of(m_sources.begin(), m_sources.end(), [&param](const auto& item) { return item.params.epg_preset == param.epg_preset; })) continue;

			if (!added && menu.GetMenuItemCount() != 0)
			{
				menu.AppendMenu(MF_SEPARATOR);
			}
			added = true;

			CString name(param.get_epg_preset().c_str());
			name.Replace(L"&", L"&&");
			menu.AppendMenu(MF_STRING, ID_ADD_FIRST + items.size(), name);
			items.emplace_back(type, param);
		}
	};

	// sources of the provider, removed from the list before
	add_items(EpgSourceType::enConfig, m_config_params);

	std::vector<EpgParameters> presets;
	for (const auto& [name, preset] : GetPluginFactory().get_epg_presets())
	{
		if (preset.is_private || name == PROIPTV_PRESET) continue;

		// provider has its own source with this name
		if (std::any_of(m_config_params.begin(), m_config_params.end(), [&name](const auto& item) { return item.epg_preset == name; })) continue;

		auto& param = presets.emplace_back(preset);
		param.epg_preset = name;
	}
	add_items(EpgSourceType::enPreset, presets);

	std::vector<EpgParameters> own;
	std::copy_if(m_own.begin(), m_own.end(), std::back_inserter(own), [this](const auto& param)
				 {
					 // the same source can be in the config of the provider
					 return std::none_of(m_config_params.begin(), m_config_params.end(), [&param](const auto& item) { return item.epg_preset == param.epg_preset; });
				 });
	add_items(EpgSourceType::enOwn, own);

	if (menu.GetMenuItemCount() != 0)
	{
		menu.AppendMenu(MF_SEPARATOR);
	}
	menu.AppendMenu(MF_STRING, ID_ADD_SERVER, load_string_resource(IDS_STRING_EPG_ADD_SERVER).c_str());
	menu.AppendMenu(MF_STRING, ID_ADD_NEW, load_string_resource(IDS_STRING_EPG_ADD_OWN).c_str());

	CRect rect;
	GetDlgItem(IDC_BUTTON_ADD)->GetWindowRect(&rect);
	const UINT cmd = menu.TrackPopupMenu(TPM_LEFTALIGN | TPM_TOPALIGN | TPM_RETURNCMD | TPM_NONOTIFY, rect.left, rect.bottom, this);
	if (cmd == ID_ADD_SERVER)
	{
		CEpgServerDlg dlg(this);
		dlg.m_provider = m_plugin->get_internal_name();
		dlg.m_user_agent = m_plugin->get_user_agent();
		if (dlg.DoModal() != IDOK) return;

		const auto& name = dlg.m_params.epg_preset;
		if (std::any_of(m_sources.begin(), m_sources.end(), [&name](const auto& item) { return item.params.epg_preset == name; })
			|| std::any_of(m_config_params.begin(), m_config_params.end(), [&name](const auto& item) { return item.epg_preset == name; }))
		{
			AfxMessageBox(load_string_resource_fmt(IDS_STRING_EPG_NAME_USED, dlg.m_params.get_epg_preset()).c_str(), MB_ICONEXCLAMATION | MB_OK);
			return;
		}

		// saved as own source to be available for all providers. It can be already added for other provider
		auto it = std::find_if(m_own.begin(), m_own.end(), [&name](const auto& item) { return item.epg_preset == name; });
		if (it == m_own.end())
		{
			it = m_own.emplace(m_own.end(), dlg.m_params);
		}
		AddSource(EpgSourceType::enOwn, *it);
	}
	else if (cmd == ID_ADD_NEW)
	{
		EpgParameters params;
		params.epg_preset = MakeUniqueName("EPG");
		AddOwnSource(params);
	}
	else if (cmd >= ID_ADD_FIRST && cmd - ID_ADD_FIRST < items.size())
	{
		const auto& [type, params] = items[cmd - ID_ADD_FIRST];
		AddSource(type, params);
	}
}

void CEpgSourcesDlg::OnBnClickedButtonEdit()
{
	const int idx = GetSelected();
	if (idx == -1) return;

	auto& source = m_sources[idx];
	const auto old_params = source.params;

	CEpgSourceEditDlg dlg(*this, this);
	dlg.m_params = old_params;
	dlg.m_own = m_own;
	dlg.m_readonly = !IsEditable(source);
	dlg.m_fixed_name = source.type != EpgSourceType::enOwn;
	dlg.m_is_name_used = [&](const std::string& name) { return name != old_params.epg_preset && IsNameUsed(name); };
	if (dlg.DoModal() != IDOK || dlg.m_readonly) return;

	source.params = dlg.m_params;
	auto& storage = source.type == EpgSourceType::enConfig ? m_config_params : m_own;
	const auto& it = std::find_if(storage.begin(), storage.end(), [&old_params](const auto& item) { return item.epg_preset == old_params.epg_preset; });
	if (it != storage.end())
	{
		*it = dlg.m_params;
	}

	if (source.type == EpgSourceType::enConfig)
	{
		m_config_changed = true;
	}
	else if (old_params.epg_preset != dlg.m_params.epg_preset)
	{
		m_renamed.emplace_back(old_params.epg_preset, dlg.m_params.epg_preset);
	}

	FillList(idx);
}

void CEpgSourcesDlg::OnBnClickedButtonCopy()
{
	const int idx = GetSelected();
	if (idx == -1) return;

	auto params = m_sources[idx].params;
	params.epg_preset = MakeUniqueName(params.epg_preset);
	AddOwnSource(params);
}

void CEpgSourcesDlg::OnBnClickedButtonRemove()
{
	const int idx = GetSelected();
	if (idx == -1) return;

	const auto& source = m_sources[idx];
	if (source.type == EpgSourceType::enOwn)
	{
		const auto& msg = load_string_resource_fmt(IDS_STRING_EPG_REMOVE_OWN, source.params.get_epg_preset());
		const int res = AfxMessageBox(msg.c_str(), MB_ICONQUESTION | MB_YESNOCANCEL | MB_DEFBUTTON2);
		if (res == IDCANCEL) return;

		if (res == IDYES)
		{
			std::erase_if(m_own, [&source](const auto& item) { return item.epg_preset == source.params.epg_preset; });
		}
	}

	m_sources.erase(m_sources.begin() + idx);
	FillList(idx);
}

void CEpgSourcesDlg::OnBnClickedButtonUp()
{
	MoveSource(-1);
}

void CEpgSourcesDlg::OnBnClickedButtonDown()
{
	MoveSource(1);
}

void CEpgSourcesDlg::OnBnClickedButtonTest()
{
	const int idx = GetSelected();
	if (idx == -1 || !m_uri) return;

	const auto& params = m_sources[idx].params;
	TestSource(this, params, *m_uri, m_get_epg_id ? m_get_epg_id(params) : m_uri->get_epg_id(), time(nullptr));
}

void CEpgSourcesDlg::OnNMDblclkList(NMHDR* /*pNMHDR*/, LRESULT* pResult)
{
	OnBnClickedButtonEdit();
	*pResult = 0;
}

void CEpgSourcesDlg::OnLvnItemchangedList(NMHDR* /*pNMHDR*/, LRESULT* pResult)
{
	UpdateButtons();
	*pResult = 0;
}

//////////////////////////////////////////////////////////////////////////
// CEpgSourceEditDlg dialog

IMPLEMENT_DYNAMIC(CEpgSourceEditDlg, CDialogEx)

BEGIN_MESSAGE_MAP(CEpgSourceEditDlg, CDialogEx)
	ON_WM_GETMINMAXINFO()
	ON_BN_CLICKED(IDC_BUTTON_EPG_SHOW, &CEpgSourceEditDlg::OnBnClickedButtonTest)
	ON_CBN_SELCHANGE(IDC_COMBO_EPG_PARSER_PRESET, &CEpgSourceEditDlg::OnCbnSelchangeComboParserPreset)
END_MESSAGE_MAP()

CEpgSourceEditDlg::CEpgSourceEditDlg(const EpgSourceContext& context, CWnd* pParent /*= nullptr*/)
	: CDialogEx(IDD_DIALOG_EPG_SOURCE, pParent)
	, EpgSourceContext(context)
{
}

void CEpgSourceEditDlg::DoDataExchange(CDataExchange* pDX)
{
	__super::DoDataExchange(pDX);

	DDX_Control(pDX, IDC_EDIT_EPG_URL, m_wndUrl);
	DDX_Control(pDX, IDC_EDIT_EPG_FMT_DATE, m_wndDateFormat);
	DDX_Control(pDX, IDC_EDIT_EPG_FMT_TIME, m_wndStartFormat);
	DDX_Control(pDX, IDC_COMBO_EPG_ID_SOURCE, m_wndIdSource);
	DDX_Control(pDX, IDC_COMBO_EPG_PARSER_PRESET, m_wndParserPreset);
	DDX_Control(pDX, IDC_DATETIMEPICKER_DATE, m_wndDate);
}

BOOL CEpgSourceEditDlg::OnInitDialog()
{
	__super::OnInitDialog();

	static constexpr std::array<std::pair<int, UINT>, 17> tooltips = { {
		{ IDC_EDIT_EPG_DOMAIN, IDS_STRING_EDIT_EPG_DOMAIN },
		{ IDC_EDIT_EPG_AUTH, IDS_STRING_EDIT_AUTH },
		{ IDC_EDIT_EPG_URL, IDS_STRING_EDIT_EPG_URL },
		{ IDC_EDIT_EPG_PROVIDER, IDS_STRING_EDIT_EPG_PROVIDER },
		{ IDC_EDIT_EPG_ROOT, IDS_STRING_EDIT_EPG_ROOT },
		{ IDC_EDIT_EPG_NAME, IDS_STRING_EDIT_EPG_NAME },
		{ IDC_EDIT_EPG_DESC, IDS_STRING_EDIT_EPG_DESC },
		{ IDC_EDIT_EPG_ICON, IDS_STRING_EDIT_EPG_ICON },
		{ IDC_EDIT_EPG_START, IDS_STRING_EDIT_EPG_START },
		{ IDC_EDIT_EPG_END, IDS_STRING_EDIT_EPG_END },
		{ IDC_EDIT_EPG_FMT_DATE, IDS_STRING_EDIT_EPG_FMT_DATE },
		{ IDC_EDIT_EPG_FMT_TIME, IDS_STRING_EDIT_EPG_FMT_TIME },
		{ IDC_EDIT_EPG_TZ, IDS_STRING_EDIT_EPG_TZ },
		{ IDC_EDIT_SET_EPG_ID, IDS_STRING_EDIT_SET_EPG_ID },
		{ IDC_EDIT_SET_ID, IDS_STRING_EDIT_SET_ID },
		{ IDC_CHECK_USE_DURATION, IDS_STRING_CHECK_USE_DURATION },
		{ IDC_COMBO_EPG_ID_SOURCE, IDS_STRING_COMBO_EPG_ID_SOURCE },
	} };

	if (m_wndToolTipCtrl.Create(this, TTS_ALWAYSTIP))
	{
		m_wndToolTipCtrl.SetMaxTipWidth(300);
		for (const auto& [ctrl_id, text_id] : tooltips)
		{
			m_wndToolTipCtrl.AddTool(GetDlgItem(ctrl_id), load_string_resource(text_id).c_str());
		}
		m_wndToolTipCtrl.Activate(TRUE);
	}

	m_wndUrl.SetTemplateParams({
		REPL_API_URL,
		REPL_API_DOMAIN_ID,
		REPL_EPG_DOMAIN,
		REPL_PROVIDER,
		REPL_ID,
		REPL_DOMAIN,
		REPL_EPG_ID,
		REPL_TOKEN,
		REPL_S_TOKEN,
		REPL_TIMESTAMP,
		REPL_DATE,
	});
	m_wndDateFormat.SetTemplateParams({ REPL_YEAR, REPL_MONTH, REPL_DAY });
	m_wndStartFormat.SetTemplateParams({ REPL_YEAR, REPL_MONTH, REPL_DAY, REPL_HOUR, REPL_MIN });

	for (const auto& [name, preset] : GetPluginFactory().get_epg_presets())
	{
		m_wndParserPreset.AddString(utils::utf8_to_utf16(name).c_str());
	}
	for (const auto& preset : m_own)
	{
		m_wndParserPreset.AddString(preset.get_epg_preset().c_str());
	}

	auto name = GetPluginFactory().find_epg_preset(m_params, m_params.epg_preset);
	if (name.empty())
	{
		const auto& it = std::find_if(m_own.begin(), m_own.end(), [this](const auto& item) { return item.is_same_parser(m_params); });
		if (it != m_own.end())
		{
			name = it->epg_preset;
		}
	}
	if (!name.empty())
	{
		m_wndParserPreset.SetCurSel(m_wndParserPreset.FindStringExact(-1, utils::utf8_to_utf16(name).c_str()));
	}

	SetDlgItemText(IDC_EDIT_EPG_SOURCE_NAME, m_params.get_epg_preset().c_str());
	SetDlgItemText(IDC_EDIT_EPG_DOMAIN, m_params.get_epg_domain().c_str());
	SetDlgItemText(IDC_EDIT_EPG_AUTH, m_params.get_epg_auth().c_str());
	SetDlgItemText(IDC_EDIT_EPG_URL, m_params.get_epg_url().c_str());
	SetDlgItemText(IDC_EDIT_EPG_PROVIDER, m_params.get_preset_id().c_str());
	SetDlgItemText(IDC_EDIT_EPG_FMT_DATE, m_params.get_epg_date_format().c_str());
	m_wndIdSource.SetCurSel(m_params.epg_id_source);
	FillParserControls();

	if (m_uri)
	{
		SetDlgItemText(IDC_EDIT_SET_ID, m_uri->get_id().c_str());
		SetDlgItemText(IDC_EDIT_SET_EPG_ID, (m_get_epg_id ? m_get_epg_id(m_params) : m_uri->get_epg_id()).c_str());
	}

	static constexpr std::array edits = {
		IDC_EDIT_EPG_SOURCE_NAME, IDC_EDIT_EPG_DOMAIN, IDC_EDIT_EPG_AUTH, IDC_EDIT_EPG_URL, IDC_EDIT_EPG_PROVIDER, IDC_EDIT_EPG_FMT_DATE,
		IDC_EDIT_EPG_ROOT, IDC_EDIT_EPG_NAME, IDC_EDIT_EPG_DESC, IDC_EDIT_EPG_ICON, IDC_EDIT_EPG_START, IDC_EDIT_EPG_END,
		IDC_EDIT_EPG_FMT_TIME, IDC_EDIT_EPG_TZ,
	};
	for (const auto id : edits)
	{
		static_cast<CEdit*>(GetDlgItem(id))->SetReadOnly(m_readonly || m_fixed_name && id == IDC_EDIT_EPG_SOURCE_NAME);
	}
	m_wndIdSource.EnableWindow(!m_readonly);
	m_wndParserPreset.EnableWindow(!m_readonly);
	GetDlgItem(IDC_CHECK_USE_DURATION)->EnableWindow(!m_readonly);

	CRect window_rect;
	GetWindowRect(&window_rect);
	m_min_size = window_rect.Size();
	RestoreWindowPos(GetSafeHwnd(), REG_EPG_SOURCE_WINDOW_POS);

	return TRUE;  // return TRUE unless you set the focus to a control
}

BOOL CEpgSourceEditDlg::DestroyWindow()
{
	SaveWindowPos(GetSafeHwnd(), REG_EPG_SOURCE_WINDOW_POS);

	return __super::DestroyWindow();
}

void CEpgSourceEditDlg::OnGetMinMaxInfo(MINMAXINFO FAR* lpMMI)
{
	// all fields are single line, only width can be changed
	if (m_min_size.cx != 0)
	{
		lpMMI->ptMinTrackSize = { m_min_size.cx, m_min_size.cy };
		lpMMI->ptMaxTrackSize.y = m_min_size.cy;
	}

	__super::OnGetMinMaxInfo(lpMMI);
}

BOOL CEpgSourceEditDlg::PreTranslateMessage(MSG* pMsg)
{
	if (m_wndToolTipCtrl.GetSafeHwnd())
	{
		m_wndToolTipCtrl.RelayEvent(pMsg);
	}

	return __super::PreTranslateMessage(pMsg);
}

void CEpgSourceEditDlg::FillParserControls()
{
	SetDlgItemText(IDC_EDIT_EPG_ROOT, m_params.get_epg_root().c_str());
	SetDlgItemText(IDC_EDIT_EPG_NAME, m_params.get_epg_name().c_str());
	SetDlgItemText(IDC_EDIT_EPG_DESC, m_params.get_epg_desc().c_str());
	SetDlgItemText(IDC_EDIT_EPG_ICON, m_params.get_epg_icon().c_str());
	SetDlgItemText(IDC_EDIT_EPG_START, m_params.get_epg_start().c_str());
	SetDlgItemText(IDC_EDIT_EPG_END, m_params.get_epg_end().c_str());
	SetDlgItemText(IDC_EDIT_EPG_FMT_TIME, m_params.get_epg_time_format().c_str());
	SetDlgItemInt(IDC_EDIT_EPG_TZ, (UINT)m_params.epg_timezone, FALSE);
	CheckDlgButton(IDC_CHECK_USE_DURATION, m_params.epg_use_duration ? BST_CHECKED : BST_UNCHECKED);
}

EpgParameters CEpgSourceEditDlg::CollectParameters()
{
	EpgParameters params = m_params;
	params.set_epg_preset(GetDlgText(*this, IDC_EDIT_EPG_SOURCE_NAME));
	params.set_epg_domain(GetDlgText(*this, IDC_EDIT_EPG_DOMAIN));
	params.set_epg_auth(GetDlgText(*this, IDC_EDIT_EPG_AUTH));
	params.set_epg_url(GetDlgText(*this, IDC_EDIT_EPG_URL));
	params.set_preset_id(GetDlgText(*this, IDC_EDIT_EPG_PROVIDER));
	params.set_epg_date_format(GetDlgText(*this, IDC_EDIT_EPG_FMT_DATE));
	params.set_epg_root(GetDlgText(*this, IDC_EDIT_EPG_ROOT));
	params.set_epg_name(GetDlgText(*this, IDC_EDIT_EPG_NAME));
	params.set_epg_desc(GetDlgText(*this, IDC_EDIT_EPG_DESC));
	params.set_epg_icon(GetDlgText(*this, IDC_EDIT_EPG_ICON));
	params.set_epg_start(GetDlgText(*this, IDC_EDIT_EPG_START));
	params.set_epg_end(GetDlgText(*this, IDC_EDIT_EPG_END));
	params.set_epg_time_format(GetDlgText(*this, IDC_EDIT_EPG_FMT_TIME));
	params.epg_timezone = GetDlgItemInt(IDC_EDIT_EPG_TZ, nullptr, FALSE);
	params.epg_use_duration = IsDlgButtonChecked(IDC_CHECK_USE_DURATION) == BST_CHECKED;
	params.epg_id_source = std::max(0, m_wndIdSource.GetCurSel());

	return params;
}

void CEpgSourceEditDlg::OnCbnSelchangeComboParserPreset()
{
	CString name;
	const int idx = m_wndParserPreset.GetCurSel();
	if (idx == CB_ERR) return;

	m_wndParserPreset.GetLBText(idx, name);
	const auto& preset_name = utils::utf16_to_utf8(name.GetString());
	const auto& own = std::find_if(m_own.begin(), m_own.end(), [&preset_name](const auto& item) { return item.epg_preset == preset_name; });
	const auto& preset = own != m_own.end() ? *own : GetPluginFactory().get_epg_preset(preset_name);

	m_params = CollectParameters();
	m_params.copy_parser(preset);
	FillParserControls();

	// link is offered only for the new source
	if (m_params.epg_url.empty())
	{
		SetDlgItemText(IDC_EDIT_EPG_URL, preset.get_epg_url().c_str());
	}
}

void CEpgSourceEditDlg::OnBnClickedButtonTest()
{
	COleDateTime date;
	m_wndDate.GetTime(date);
	const CTime day(date.GetYear(), date.GetMonth(), date.GetDay(), 0, 0, 0);

	uri_stream uri;
	if (m_uri)
	{
		uri = *m_uri;
	}
	uri.set_is_template(true);
	uri.set_id(GetDlgText(*this, IDC_EDIT_SET_ID));
	TestSource(this, CollectParameters(), uri, GetDlgText(*this, IDC_EDIT_SET_EPG_ID), day.GetTime());
}

void CEpgSourceEditDlg::OnOK()
{
	if (!m_readonly)
	{
		const auto& params = CollectParameters();
		if (params.epg_preset.empty() || params.epg_url.empty())
		{
			AfxMessageBox(IDS_STRING_EPG_EMPTY_FIELDS, MB_ICONEXCLAMATION | MB_OK);
			return;
		}

		if (m_is_name_used && m_is_name_used(params.epg_preset))
		{
			AfxMessageBox(load_string_resource_fmt(IDS_STRING_EPG_NAME_USED, params.get_epg_preset()).c_str(), MB_ICONEXCLAMATION | MB_OK);
			return;
		}

		m_params = params;
	}

	__super::OnOK();
}

//////////////////////////////////////////////////////////////////////////
// CEpgServerDlg dialog

IMPLEMENT_DYNAMIC(CEpgServerDlg, CDialogEx)

BEGIN_MESSAGE_MAP(CEpgServerDlg, CDialogEx)
	ON_BN_CLICKED(IDC_BUTTON_EPG_LOAD, &CEpgServerDlg::OnBnClickedButtonLoad)
	ON_CBN_SELENDOK(IDC_COMBO_EPG_SERVER, &CEpgServerDlg::OnBnClickedButtonLoad)
END_MESSAGE_MAP()

CEpgServerDlg::CEpgServerDlg(CWnd* pParent /*= nullptr*/) : CDialogEx(IDD_DIALOG_EPG_SERVER, pParent)
{
}

void CEpgServerDlg::DoDataExchange(CDataExchange* pDX)
{
	__super::DoDataExchange(pDX);

	DDX_Control(pDX, IDC_COMBO_EPG_SERVER, m_wndServer);
	DDX_Control(pDX, IDC_COMBO_EPG_PROVIDER, m_wndProvider);
}

BOOL CEpgServerDlg::OnInitDialog()
{
	__super::OnInitDialog();

	m_wndServer.AddString(PROIPTV_SERVER);
	JSON_ALL_TRY
	{
		const auto& data = GetConfig().get_string(true, REG_EPG_SERVERS);
		if (!data.empty())
		{
			for (const auto& item : nlohmann::json::parse(data).get<std::vector<std::string>>())
			{
				m_servers.emplace_back(utils::utf8_to_utf16(item));
				m_wndServer.AddString(m_servers.back().c_str());
			}
		}
	}
	JSON_ALL_CATCH

	m_wndServer.SetCurSel(0);
	m_wndProvider.SetWindowText(m_provider.c_str());
	OnBnClickedButtonLoad();

	return TRUE;  // return TRUE unless you set the focus to a control
}

std::wstring CEpgServerDlg::GetServer() const
{
	CString text;
	// text of the edit control is not updated yet when item is selected from the list
	if (const int idx = m_wndServer.GetCurSel(); idx != CB_ERR)
	{
		m_wndServer.GetLBText(idx, text);
	}
	else
	{
		m_wndServer.GetWindowText(text);
	}

	text.Trim();
	if (!text.IsEmpty() && text.Find(L"://") == -1)
	{
		text = L"http://" + text;
	}
	text.TrimRight(L'/');

	return text.GetString();
}

void CEpgServerDlg::OnBnClickedButtonLoad()
{
	CString provider;
	m_wndProvider.GetWindowText(provider);
	m_wndProvider.ResetContent();

	const auto& server = GetServer();
	m_preset = GetPluginFactory().get_epg_preset(PROIPTV_PRESET);
	m_preset.set_epg_url(std::format(L"{:s}/{:s}/epg/{:s}.json", server, REPL_PROVIDER, REPL_EPG_ID));

	CWaitCursor cur;
	utils::http_request req
	{
		.url = server + PRESETS_FILE,
		.user_agent = m_user_agent,
		.timeouts = GetConfig().GetTimeouts(),
	};

	std::wstring status;
	if (server.empty() || !utils::AsyncDownloadFile(req).get())
	{
		status = load_string_resource(IDS_STRING_EPG_SERVER_FAILED);
	}
	else
	{
		JSON_ALL_TRY
		{
			const auto& parsed_json = nlohmann::json::parse(req.body.str());
			const auto& presets = parsed_json.at("epg_presets");
			// own server can have other name of the preset
			const auto& preset = presets.contains(PROIPTV_PRESET) ? presets.at(PROIPTV_PRESET) : presets.front();
			for (const auto& alias : preset.at("aliases"))
			{
				m_wndProvider.AddString(utils::get_json_wstring("", alias).c_str());
			}

			if (preset.contains("parser"))
			{
				// names of the fields are the same
				EpgParameters parser;
				EpgParameters::from_json_wrapper(preset.at("parser"), parser);
				m_preset.copy_parser(parser);
			}

			// links of the public server are not changed, legacy plugin uses http
			if (server != PROIPTV_SERVER && preset.contains("json_source"))
			{
				auto url = utils::get_json_wstring("json_source", preset);
				utils::string_replace_inplace<wchar_t>(url, SERVER_TEMPLATE, server);
				m_preset.set_epg_url(url);
			}
		}
		JSON_ALL_CATCH

		if (m_wndProvider.GetCount() == 0)
		{
			status = load_string_resource(IDS_STRING_EPG_SERVER_FAILED);
		}
	}
	SetDlgItemText(IDC_STATIC_EPG_SERVER_INFO, status.c_str());

	if (const int idx = m_wndProvider.FindStringExact(-1, provider); idx != CB_ERR)
	{
		m_wndProvider.SetCurSel(idx);
	}
	else
	{
		// list is not loaded, name can be entered by user
		m_wndProvider.SetWindowText(m_wndProvider.GetCount() == 0 ? provider.GetString() : L"");
	}
}

void CEpgServerDlg::OnOK()
{
	CString text;
	m_wndProvider.GetWindowText(text);
	const std::wstring provider = text.Trim().GetString();
	const auto& server = GetServer();
	if (provider.empty() || server.empty())
	{
		AfxMessageBox(IDS_STRING_EPG_EMPTY_FIELDS, MB_ICONEXCLAMATION | MB_OK);
		return;
	}

	if (m_preset.get_epg_url().find(server) == std::wstring::npos)
	{
		// address changed after the list was loaded
		m_preset.set_epg_url(std::format(L"{:s}/{:s}/epg/{:s}.json", server, REPL_PROVIDER, REPL_EPG_ID));
	}

	std::wstring name = utils::utf8_to_utf16(PROIPTV_PRESET);
	if (server != PROIPTV_SERVER)
	{
		name = server.substr(server.find(L"://") + 3);
		if (std::find(m_servers.begin(), m_servers.end(), server) == m_servers.end())
		{
			std::vector<std::string> servers;
			for (const auto& item : m_servers)
			{
				servers.emplace_back(utils::utf16_to_utf8(item));
			}
			servers.emplace_back(utils::utf16_to_utf8(server));
			const nlohmann::json data = servers;
			GetConfig().set_string(true, REG_EPG_SERVERS, utils::utf8_to_utf16(nlohmann::to_string(data)));
		}
	}

	m_params = m_preset;
	m_params.set_preset_id(provider);
	m_params.set_epg_preset(std::format(L"{:s} ({:s})", name, provider));

	__super::OnOK();
}
