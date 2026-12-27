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
#include "AccessInfoPage.h"
#include "IPTVChannelEditor.h"
#include "SettingsStorage.h"
#include "PlayListEntry.h"
#include "UrlDlg.h"
#include "Constants.h"
#include "PluginFactory.h"

#include "PluginConfigPage.h"
#include "PluginConfigPageTV.h"
#include "PluginConfigPageEPG.h"
#include "PluginConfigPageVOD.h"
#include "UtilsLib\inet_utils.h"

#ifdef _DEBUG
#define new DEBUG_NEW
#endif

#define LVS_ITEM_CHECKED 8192
#define LVS_ITEM_UNCHECKED 4096

constexpr std::chrono::seconds min_cache_ttl{30};

static std::string get_utf8(const std::wstring& value)
{
	return utils::utf16_to_utf8(value);
}

static std::string get_utf8(const CString& value)
{
	return utils::utf16_to_utf8(std::wstring_view(value.GetString(), value.GetLength()));
}

static std::string get_utf8(const wchar_t* value)
{
	return utils::utf16_to_utf8(value);
}

static std::wstring get_utf16(const std::string& value)
{
	return utils::utf8_to_utf16(value);
}

static std::wstring get_utf16(const char* value)
{
	return utils::utf8_to_utf16(value);
}

// CAccessDlg dialog

IMPLEMENT_DYNAMIC(CAccessInfoPage, CTooltipPropertyPage)

BEGIN_MESSAGE_MAP(CAccessInfoPage, CTooltipPropertyPage)
	ON_BN_CLICKED(IDC_BUTTON_ADD, &CAccessInfoPage::OnBnClickedButtonAdd)
	ON_BN_CLICKED(IDC_BUTTON_REMOVE, &CAccessInfoPage::OnBnClickedButtonRemove)
	ON_BN_CLICKED(IDC_BUTTON_NEW_FROM_URL, &CAccessInfoPage::OnBnClickedButtonNewFromUrl)
	ON_NOTIFY(NM_DBLCLK, IDC_LIST_ACCOUNTS, &CAccessInfoPage::OnNMDblClickList)
	ON_MESSAGE(WM_NOTIFY_END_EDIT, &CAccessInfoPage::OnNotifyEndEdit)
	ON_NOTIFY(LVN_ITEMCHANGED, IDC_LIST_ACCOUNTS, &CAccessInfoPage::OnLvnItemchangedListAccounts)
	ON_NOTIFY(LVN_ITEMCHANGED, IDC_LIST_CHANNELS, &CAccessInfoPage::OnLvnItemchangedListChannels)
	ON_CBN_SELCHANGE(IDC_COMBO_CONFIGS, &CAccessInfoPage::OnCbnSelchangeComboConfigs)
	ON_CBN_SELCHANGE(IDC_COMBO_DEVICE_ID, &CAccessInfoPage::OnCbnSelchangeComboDeviceId)
	ON_CBN_SELCHANGE(IDC_COMBO_SERVER_ID, &CAccessInfoPage::OnCbnSelchangeComboServerId)
	ON_CBN_SELCHANGE(IDC_COMBO_PROFILE, &CAccessInfoPage::OnCbnSelchangeComboProfile)
	ON_CBN_SELCHANGE(IDC_COMBO_QUALITY, &CAccessInfoPage::OnCbnSelchangeComboQuality)
	ON_CBN_SELCHANGE(IDC_COMBO_PL_DOMAIN, &CAccessInfoPage::OnCbnSelchangeComboPlDomain)
	ON_CBN_SELCHANGE(IDC_COMBO_API_DOMAIN, &CAccessInfoPage::OnCbnSelchangeComboApiDomain)
	ON_BN_CLICKED(IDC_CHECK_EMBED, &CAccessInfoPage::OnBnClickedCheckEmbed)
	ON_BN_CLICKED(IDC_CHECK_LEGACY_PLUGIN, &CAccessInfoPage::OnBnClickedCheckLegacyPlugin)
	ON_EN_CHANGE(IDC_EDIT_PLUGIN_CAPTION, &CAccessInfoPage::OnEnChangeEditPluginCaption)
	ON_BN_CLICKED(IDC_CHECK_CUSTOM_PLUGIN_NAME, &CAccessInfoPage::OnBnClickedCheckCustomPluginNameTemplate)
	ON_EN_CHANGE(IDC_EDIT_PLUGIN_ARCHIVE_TEMPLATE, &CAccessInfoPage::OnEnChangeEditPluginNameTemplate)
	ON_BN_CLICKED(IDC_CHECK_CUSTOM_PLUGIN_LOGO, &CAccessInfoPage::OnBnClickedCheckCustomPluginLogo)
	ON_EN_CHANGE(IDC_MFCEDITBROWSE_PLUGIN_LOGO, &CAccessInfoPage::OnEnChangeMfceditbrowsePluginLogo)
	ON_BN_CLICKED(IDC_CHECK_CUSTOM_PLUGIN_BGND, &CAccessInfoPage::OnBnClickedCheckCustomPluginBackground)
	ON_EN_CHANGE(IDC_MFCEDITBROWSE_PLUGIN_BGND, &CAccessInfoPage::OnEnChangeMfceditbrowsePluginBackground)
	ON_EN_CHANGE(IDC_EDIT_PLUGIN_CHANNELS_WEB_PATH, &CAccessInfoPage::OnEnChangeEditPluginChannelsWebPath)
	ON_WM_CUSTOM_MFC_BROWSE(IDC_MFCEDITBROWSE_PLUGIN_CHANNELS_DIRECT, &CAccessInfoPage::OnBnClickedButtonBrowseDirectLink)
	ON_EN_CHANGE(IDC_EDIT_PLUGIN_UPDATE_VERSION, &CAccessInfoPage::OnEnChangeEditPluginUpdateVersion)
	ON_BN_CLICKED(IDC_CHECK_AUTOINCREMENT_VERSION, &CAccessInfoPage::OnBnClickedCheckAutoincrementVersion)
	ON_WM_CUSTOM_MFC_BROWSE(IDC_MFCEDITBROWSE_PLUGIN_UPDATE_URL, &CAccessInfoPage::OnBnClickedButtonBrowseUpdateDesc)
	ON_WM_CUSTOM_MFC_BROWSE(IDC_MFCEDITBROWSE_PLUGIN_UPDATE_FILE_URL, &CAccessInfoPage::OnBnClickedButtonBrowseUpdateFile)
	ON_BN_CLICKED(IDC_CHECK_CUSTOM_UPDATE_NAME, &CAccessInfoPage::OnBnClickedCheckCustomUpdateNameTemplate)
	ON_EN_CHANGE(IDC_EDIT_PLUGIN_UPDATE_NAME_TEMPLATE, &CAccessInfoPage::OnEnChangeEditPluginUpdateNameTemplate)
	ON_BN_CLICKED(IDC_BUTTON_EDIT_CONFIG, &CAccessInfoPage::OnBnClickedButtonEditConfig)
	ON_BN_CLICKED(IDC_CHECK_USE_DROPBOX, &CAccessInfoPage::OnBnClickedCheckUseDropbox)
	ON_BN_CLICKED(IDC_CHECK_CUSTOM_PLUGIN_CAPTION, &CAccessInfoPage::OnBnClickedCheckCustomPluginCaption)
END_MESSAGE_MAP()


CAccessInfoPage::CAccessInfoPage(std::vector<std::shared_ptr<Credentials>>& creds)
	: CTooltipPropertyPage(IDD_DIALOG_ACCESS_INFO)
	, m_all_credentials(creds)
{
}

void CAccessInfoPage::DoDataExchange(CDataExchange* pDX)
{
	__super::DoDataExchange(pDX);

	DDX_Control(pDX, IDC_MFCLINK_PROVIDER, m_wndProviderLink);
	DDX_Control(pDX, IDC_BUTTON_REMOVE, m_wndRemove);
	DDX_Control(pDX, IDC_BUTTON_NEW_FROM_URL, m_wndNewFromUrl);
	DDX_Control(pDX, IDC_LIST_ACCOUNTS, m_wndAccounts);
	DDX_Control(pDX, IDC_LIST_INFO, m_wndInfo);
	DDX_Control(pDX, IDC_LIST_CHANNELS, m_wndChLists);
	DDX_Control(pDX, IDC_COMBO_SERVER_ID, m_wndServers);
	DDX_Control(pDX, IDC_COMBO_DEVICE_ID, m_wndDevices);
	DDX_Control(pDX, IDC_COMBO_PROFILE, m_wndProfiles);
	DDX_Control(pDX, IDC_COMBO_QUALITY, m_wndQualities);
	DDX_Control(pDX, IDC_COMBO_PL_DOMAIN, m_wndPlDomains);
	DDX_Control(pDX, IDC_COMBO_API_DOMAIN, m_wndApiDomains);
	DDX_Control(pDX, IDC_CHECK_EMBED, m_wndEmbed);
	DDX_Control(pDX, IDC_CHECK_LEGACY_PLUGIN, m_wndLegacyPlugin);
	DDX_Control(pDX, IDC_COMBO_CONFIGS, m_wndConfigs);
	DDX_Control(pDX, IDC_EDIT_PLUGIN_ARCHIVE_TEMPLATE, m_wndPluginNameTemplate);
	DDX_Control(pDX, IDC_CHECK_CUSTOM_PLUGIN_NAME, m_wndCustomPluginName);
	DDX_Text(pDX, IDC_EDIT_PLUGIN_ARCHIVE_NAME, m_pluginName);
	DDX_Text(pDX, IDC_EDIT_PLUGIN_ARCHIVE_TEMPLATE, m_pluginNameTemplate);
	DDX_Control(pDX, IDC_CHECK_CUSTOM_PLUGIN_CAPTION, m_wndCustomCaption);
	DDX_Control(pDX, IDC_EDIT_PLUGIN_CAPTION, m_wndCaption);
	DDX_Text(pDX, IDC_EDIT_PLUGIN_CAPTION, m_caption);
	DDX_Control(pDX, IDC_CHECK_CUSTOM_PLUGIN_LOGO, m_wndCustomLogo);
	DDX_Control(pDX, IDC_MFCEDITBROWSE_PLUGIN_LOGO, m_wndLogo);
	DDX_Text(pDX, IDC_MFCEDITBROWSE_PLUGIN_LOGO, m_logo);
	DDX_Control(pDX, IDC_CHECK_CUSTOM_PLUGIN_BGND, m_wndCustomBackground);
	DDX_Control(pDX, IDC_MFCEDITBROWSE_PLUGIN_BGND, m_wndBackground);
	DDX_Text(pDX, IDC_MFCEDITBROWSE_PLUGIN_BGND, m_background);
	DDX_Text(pDX, IDC_EDIT_PLUGIN_CHANNELS_WEB_PATH, m_channelsWebPath);
	DDX_Control(pDX, IDC_EDIT_PLUGIN_CHANNELS_WEB_PATH, m_wndChannelsWebPath);
	DDX_Control(pDX, IDC_MFCEDITBROWSE_PLUGIN_CHANNELS_DIRECT, m_wndDirectLink);
	DDX_Control(pDX, IDC_MFCEDITBROWSE_PLUGIN_UPDATE_URL, m_wndUpdateUrl);
	DDX_Control(pDX, IDC_MFCEDITBROWSE_PLUGIN_UPDATE_FILE_URL, m_wndUpdatePackageUrl);
	DDX_Text(pDX, IDC_EDIT_PLUGIN_UPDATE_VERSION, m_versionIdx);
	DDX_Control(pDX, IDC_EDIT_PLUGIN_UPDATE_VERSION, m_wndVersionID);
	DDX_Control(pDX, IDC_CHECK_AUTOINCREMENT_VERSION, m_wndAutoIncrement);
	DDX_Control(pDX, IDC_CHECK_CUSTOM_UPDATE_NAME, m_wndCustomUpdateName);
	DDX_Control(pDX, IDC_EDIT_PLUGIN_UPDATE_NAME_TEMPLATE, m_wndUpdateNameTemplate);
	DDX_Text(pDX, IDC_EDIT_PLUGIN_UPDATE_NAME_TEMPLATE, m_updateNameTemplate);
	DDX_Text(pDX, IDC_EDIT_PLUGIN_UPDATE_NAME, m_updateName);
	DDX_Control(pDX, IDC_BUTTON_EDIT_CONFIG, m_wndEditConfig);
	DDX_Control(pDX, IDC_CHECK_USE_DROPBOX, m_wndUseDropboxUpdate);
}

BOOL CAccessInfoPage::OnInitDialog()
{
	__super::OnInitDialog();

	AddTooltip(IDC_BUTTON_ADD, IDS_STRING_BUTTON_ADD);
	AddTooltip(IDC_BUTTON_REMOVE, IDS_STRING_BUTTON_REMOVE);
	AddTooltip(IDC_BUTTON_NEW_FROM_URL, IDS_STRING_BUTTON_NEW_FROM_URL);
	AddTooltip(IDC_COMBO_SERVER_ID, IDS_STRING_COMBO_SERVER_ID);
	AddTooltip(IDC_COMBO_DEVICE_ID, IDS_STRING_COMBO_DEVICE_ID);
	AddTooltip(IDC_COMBO_PROFILE, IDS_STRING_COMBO_PROFILE);
	AddTooltip(IDC_COMBO_QUALITY, IDS_STRING_QUALITY_ID);
	AddTooltip(IDC_CHECK_EMBED, IDS_STRING_CHECK_EMBED);
	AddTooltip(IDC_CHECK_LEGACY_PLUGIN, IDS_STRING_CHECK_LEGACY_PLUGIN);
	AddTooltip(IDC_CHECK_CUSTOM_PLUGIN_LOGO, IDS_STRING_EDIT_ICON);
	AddTooltip(IDC_MFCEDITBROWSE_PLUGIN_LOGO, IDS_STRING_EDIT_ICON);
	AddTooltip(IDC_CHECK_CUSTOM_PLUGIN_BGND, IDS_STRING_EDIT_BACKGROUND);
	AddTooltip(IDC_MFCEDITBROWSE_PLUGIN_BGND, IDS_STRING_EDIT_BACKGROUND);
	AddTooltip(IDC_CHECK_CUSTOM_PLUGIN_CAPTION, IDS_STRING_EDIT_CAPTION);
	AddTooltip(IDC_EDIT_PLUGIN_CAPTION, IDS_STRING_EDIT_CAPTION);
	AddTooltip(IDC_CHECK_CUSTOM_PLUGIN_NAME, IDS_STRING_CHECK_CUSTOM_PLUGIN_NAME);
	AddTooltip(IDC_EDIT_PLUGIN_ARCHIVE_TEMPLATE, IDS_STRING_EDIT_PLUGIN_ARCHIVE_TEMPLATE);
	AddTooltip(IDC_EDIT_PLUGIN_ARCHIVE_NAME, IDS_STRING_EDIT_PLUGIN_ARCHIVE_NAME);
	AddTooltip(IDC_MFCEDITBROWSE_PLUGIN_CHANNELS_DIRECT, IDS_STRING_MFCEDITBROWSE_PLUGIN_CHANNELS_DIRECT);
	AddTooltip(IDC_EDIT_PLUGIN_CHANNELS_WEB_PATH, IDS_STRING_EDIT_PLUGIN_CHANNELS_WEB_PATH);
	AddTooltip(IDC_MFCEDITBROWSE_PLUGIN_UPDATE_URL, IDS_STRING_EDIT_PLUGIN_UPDATE_URL);
	AddTooltip(IDC_MFCEDITBROWSE_PLUGIN_UPDATE_FILE_URL, IDS_STRING_EDIT_PLUGIN_UPDATE_FILE_URL);
	AddTooltip(IDC_CHECK_AUTOINCREMENT_VERSION, IDS_STRING_CHECK_AUTOINCREMENT_VERSION);
	AddTooltip(IDC_EDIT_PLUGIN_UPDATE_VERSION, IDS_STRING_EDIT_PLUGIN_UPDATE_VERSION);
	AddTooltip(IDC_EDIT_PLUGIN_UPDATE_NAME, IDS_STRING_EDIT_PLUGIN_UPDATE_NAME);
	AddTooltip(IDC_CHECK_CUSTOM_UPDATE_NAME, IDS_STRING_EDIT_PLUGIN_UPDATE_NAME_TEMPLATE);
	AddTooltip(IDC_EDIT_PLUGIN_UPDATE_NAME_TEMPLATE, IDS_STRING_EDIT_PLUGIN_UPDATE_NAME_TEMPLATE);
	AddTooltip(IDC_BUTTON_EDIT_CONFIG, IDS_STRING_BUTTON_EDIT_CONFIG);
	AddTooltip(IDC_COMBO_CONFIGS, IDS_STRING_COMBO_CONFIGS);
	AddTooltip(IDC_CHECK_USE_DROPBOX, IDS_STRING_CHECK_USE_DROPBOX);

	SetButtonImage(IDB_PNG_EDIT, m_wndEditConfig);

	std::wstring provider_url = m_plugin->get_provider_url();
	m_wndProviderLink.SetURL(provider_url.c_str());
	m_wndProviderLink.SetWindowText(provider_url.c_str());
	m_wndDirectLink.EnableWindow(FALSE);
	m_wndDirectLink.EnableBrowseButton();
	m_wndUpdateUrl.EnableBrowseButton();
	m_wndUpdatePackageUrl.EnableBrowseButton();

	CString logo_filter(_T("PNG file(*.png)|*.png|All Files (*.*)|*.*||"));
	m_wndLogo.EnableFileBrowseButton(nullptr,
									 logo_filter.GetString(),
									 OFN_EXPLORER | OFN_ENABLESIZING | OFN_LONGNAMES | OFN_PATHMUSTEXIST | OFN_FILEMUSTEXIST);

	CString bg_filter(_T("JPG file(*.jpg)|*.jpg|PNG file(*.png)|*.png|All Files (*.*)|*.*||"));
	m_wndBackground.EnableFileBrowseButton(nullptr,
										   bg_filter.GetString(),
										   OFN_EXPLORER | OFN_ENABLESIZING | OFN_LONGNAMES | OFN_PATHMUSTEXIST | OFN_FILEMUSTEXIST);

	m_wndAccounts.SetExtendedStyle(m_wndAccounts.GetExtendedStyle() | LVS_EX_GRIDLINES | LVS_EX_FULLROWSELECT | LVS_EX_CHECKBOXES);
	CHeaderCtrl* header = m_wndAccounts.GetHeaderCtrl();
	header->ModifyStyle(0, HDS_CHECKBOXES);

	std::vector<std::wstring> macroses =
	{
		REPL_TYPE,
		REPL_NAME,
		REPL_COMMENT,
		REPL_YEAR,
		REPL_MONTH,
		REPL_DAY,
		REPL_HOUR,
		REPL_MIN,
		REPL_TIMESTAMP,
		REPL_VERSION,
		REPL_VERSION_INDEX,
		REPL_PLUGIN_KIND,
	};

	m_wndPluginNameTemplate.SetTemplateParams(macroses);
	m_wndUpdateNameTemplate.SetTemplateParams(macroses);

	FillConfigs();
	CreateAccountsList();
	CreateAccountInfo();
	CreateChannelsList();

	int account_idx = GetConfig().get_int(false, REG_ACTIVE_ACCOUNT);
	m_wndAccounts.SetCheck(account_idx, TRUE);
	m_wndAccounts.EnsureVisible(account_idx, FALSE);
	m_wndRemove.EnableWindow(m_wndAccounts.GetSelectionMark() != -1);

	UpdateData(FALSE);

	return TRUE;  // return TRUE unless you set the focus to a control
				  // EXCEPTION: OCX Property Pages should return FALSE
}

void CAccessInfoPage::CreateAccountsList()
{
	m_wndAccounts.DeleteAllItems();
	for (int i = m_wndAccounts.GetHeaderCtrl()->GetItemCount() - 1; i >=0; i--)
		m_wndAccounts.DeleteColumn(i);

	CRect rect;
	m_wndAccounts.GetClientRect(&rect);
	int vWidth = rect.Width() - GetSystemMetrics(SM_CXVSCROLL) - 22;

	int last = 0;
	m_wndAccounts.InsertColumn(last++, L"", LVCFMT_LEFT, 22, 0);
	switch (m_plugin->get_access_type())
	{
		using enum AccountAccessType;
		case enPin:
			vWidth /= 2;
			m_wndAccounts.InsertColumn(last++, load_string_resource(IDS_STRING_COL_TOKEN).c_str(), LVCFMT_LEFT, vWidth, 0);
			break;
		case enLoginPass:
			vWidth /= 3;
			m_wndAccounts.InsertColumn(last++, load_string_resource(IDS_STRING_COL_LOGIN).c_str(), LVCFMT_LEFT, vWidth, 0);
			m_wndAccounts.InsertColumn(last++, load_string_resource(IDS_STRING_COL_PASSWORD).c_str(), LVCFMT_LEFT, vWidth, 0);
			break;
		case enOtt:
			vWidth /= 3;
			m_wndAccounts.InsertColumn(last++, load_string_resource(IDS_STRING_COL_TOKEN).c_str(), LVCFMT_LEFT, vWidth, 0);
			m_wndAccounts.InsertColumn(last++, load_string_resource(IDS_STRING_COL_VPORTAL).c_str(), LVCFMT_LEFT, vWidth, 0);
			break;
		default: break;
	}

	m_wndNewFromUrl.EnableWindow(!m_plugin->get_playlist_infos().empty() && !m_plugin->get_playlist_info(0).get_pl_parse_regex().empty());

	m_wndAccounts.InsertColumn(last++, load_string_resource(IDS_STRING_COL_COMMENT).c_str(), LVCFMT_LEFT, vWidth, 0);

	int idx = 0;
	for (const auto& cred : m_all_credentials)
	{
		m_wndAccounts.InsertItem(idx, L"", 0);

		size_t sub_idx = 0;
		switch (m_plugin->get_access_type())
		{
			using enum AccountAccessType;
			case enPin:
				m_wndAccounts.SetItemText(idx, (int)++sub_idx, cred->get_password().c_str());
				break;

			case enLoginPass:
				m_wndAccounts.SetItemText(idx, (int)++sub_idx, cred->get_login().c_str());
				m_wndAccounts.SetItemText(idx, (int)++sub_idx, cred->get_password().c_str());
				break;

			case enOtt:
				m_wndAccounts.SetItemText(idx, (int)++sub_idx, cred->get_ott_key().c_str());
				m_wndAccounts.SetItemText(idx, (int)++sub_idx, cred->get_portal().c_str());
				break;

			default:break;
		}

		m_wndAccounts.SetItemText(idx, (int)++sub_idx, cred->get_comment().c_str());

		++idx;
	}
}

void CAccessInfoPage::CreateAccountInfo()
{
	m_wndInfo.SetExtendedStyle(LVS_EX_FULLROWSELECT | LVS_EX_INFOTIP | LVS_EX_GRIDLINES);

	CRect rect;
	m_wndInfo.GetClientRect(&rect);
	int vWidth = rect.Width() - GetSystemMetrics(SM_CXVSCROLL) - 1;
	int nWidth = vWidth / 4;

	m_wndInfo.InsertColumn(0, load_string_resource(IDS_STRING_COL_INFO).c_str(), LVCFMT_LEFT, nWidth);
	m_wndInfo.InsertColumn(1, load_string_resource(IDS_STRING_COL_DATA).c_str(), LVCFMT_LEFT, vWidth - nWidth);
}

void CAccessInfoPage::CreateChannelsList()
{
	m_wndChLists.SetExtendedStyle(m_wndAccounts.GetExtendedStyle() | LVS_EX_GRIDLINES | LVS_EX_FULLROWSELECT | LVS_EX_CHECKBOXES);
	CHeaderCtrl* header = m_wndAccounts.GetHeaderCtrl();
	header->ModifyStyle(0, HDS_CHECKBOXES);

	CRect rect;
	m_wndChLists.GetClientRect(&rect);
	int vWidth = rect.Width() - GetSystemMetrics(SM_CXVSCROLL) - 24;

	m_wndChLists.InsertColumn(0, L"", LVCFMT_LEFT, 22, 0);
	m_wndChLists.InsertColumn(1, load_string_resource(IDS_STRING_COL_CHANNEL_NAME).c_str(), LVCFMT_LEFT, vWidth, 0);
	FillChannelsList();
}

void CAccessInfoPage::FillConfigs()
{
	m_wndConfigs.ResetContent();
	for (const auto& entry : m_configs)
	{
		int idx = m_wndConfigs.AddString(entry.c_str());
		if (entry == m_selected_cred->get_config())
			m_initial_config = idx;
	}
	m_wndConfigs.SetCurSel(m_initial_config);
}

void CAccessInfoPage::FillChannelsList()
{
	if (GetCheckedAccount()->invalid)
		return;

	int idx = 0;
	auto ch_list(GetCheckedAccount()->ch_list);
	bool all = ch_list.empty();
	m_wndChLists.DeleteAllItems();
	for (const auto& channel : m_all_channels_lists)
	{
		m_wndChLists.InsertItem(idx, L"", 0);
		m_wndChLists.SetItemText(idx, 1, channel.c_str());
		m_wndChLists.SetCheck(idx++, (!all && std::find(ch_list.begin(), ch_list.end(), get_utf8(channel)) != ch_list.end()));
	}

	m_wndChLists.EnableWindow(TRUE);
}

BOOL CAccessInfoPage::OnApply()
{
	UpdateData(TRUE);

	auto selected = GetCheckedAccount();
	if (selected->invalid)
	{
		return TRUE;
	}

	if (selected->update_url.empty() != selected->update_package_url.empty())
	{
		AfxMessageBox(IDS_STRING_BOTH_PATH_MUST_FILLED, MB_ICONERROR | MB_OK);
		return FALSE;
	}

	TemplateParams params
	{
		.creds = selected
	};

	if (m_wndServers.GetCount())
	{
		m_plugin->set_server(params);
	}

	if (m_wndQualities.GetCount())
	{
		m_plugin->set_quality(params);
	}

	if (m_wndProfiles.GetCount())
	{
		m_plugin->set_profile(params);
	}

	if (m_wndPlDomains.GetCount())
	{
		m_plugin->set_domain(params);
	}

	if (m_wndApiDomains.GetCount())
	{
		m_plugin->set_api_domain(params);
	}

	GetConfig().set_int(false, REG_ACTIVE_ACCOUNT, GetCheckedAccountIdx());

	nlohmann::json j_serialize = m_all_credentials;
	GetConfig().set_string(false, REG_ACCOUNT_DATA, utils::utf8_to_utf16(nlohmann::to_string(j_serialize)));

	m_selected_cred = selected;

	utils::ClearCachedUrl(m_plugin->get_playlist_url(params));

	return TRUE;
}

void CAccessInfoPage::OnBnClickedButtonAdd()
{
	m_wndAccounts.InsertItem(m_wndAccounts.GetItemCount(), L"new");

	auto cred = std::make_shared<Credentials>();
	static constexpr auto newVal = "new";
	switch (m_plugin->get_access_type())
	{
		using enum AccountAccessType;
		case enPin:
			cred->password = newVal;
			m_all_credentials.emplace_back(cred);
			break;

		case enLoginPass:
			cred->login = newVal;
			m_all_credentials.emplace_back(cred);
			break;

		case enOtt:
			cred->token = newVal;
			m_all_credentials.emplace_back(cred);
			break;

		default:break;
	}
}

void CAccessInfoPage::OnBnClickedButtonRemove()
{
	int idx = m_wndAccounts.GetSelectionMark();
	if (idx != -1)
	{
		m_wndAccounts.DeleteItem(idx);
		m_all_credentials.erase(m_all_credentials.begin() + idx);
	}
}

void CAccessInfoPage::OnBnClickedButtonNewFromUrl()
{
	CUrlDlg dlg;

	if (dlg.DoModal() == IDOK)
	{
		m_status.Empty();

		const auto& info = m_plugin->get_playlist_info(0);
		boost::wregex re = utils::make_php_regex(info.get_pl_parse_regex());
		std::wstring url = dlg.m_url.GetString();
		boost::wsmatch m;

		switch (m_plugin->get_access_type())
		{
			using enum AccountAccessType;
			case enOtt:
			{
				utils::http_request req{
					.url = url,
					.user_agent = m_plugin->get_user_agent(),
					.timeouts = GetConfig().GetTimeouts(),
				};
				if (!utils::AsyncDownloadFile(req).get())
				{
					// not an url or download failed, try it as a local file
					std::ifstream instream(url);
					if (instream.good())
					{
						req.body.str("");
						req.body.clear();
						req.body << instream.rdbuf();
					}
				}

				std::istringstream stream(req.body.str());
				if (!stream.good()) return;

				auto playlist = std::make_unique<Playlist>();
				auto entry = std::make_unique<PlaylistEntry>(playlist, GetAppPath(utils::PLUGIN_ROOT));
				std::string line;
				while (std::getline(stream, line))
				{
					utils::string_rtrim(line, "\r");
					if (!entry->Parse(line)) continue;

					m_plugin->parse_stream_uri(utils::utf8_to_utf16(line), *entry);
					if(!entry->is_valid()) continue;

					const auto& access_key = entry->get_ott_key();
					if (!access_key.empty() && access_key != L"00000000000000")
					{
						int cnt = m_wndAccounts.GetItemCount();

						m_wndAccounts.InsertItem(cnt, L"", 0);
						m_wndAccounts.SetItemText(cnt, 1, access_key.c_str());

						auto cred = std::make_shared<Credentials>();
						cred->set_ott_key(access_key);
						m_all_credentials.emplace_back(cred);
						break;
					}
				}
				break;
			}

			// Pin
			case enPin:
			{
				if (boost::regex_match(url, m, re))
				{
					int cnt = m_wndAccounts.GetItemCount();
					m_wndAccounts.InsertItem(cnt, L"", 0);
					m_wndAccounts.SetItemText(cnt, 1, m[1].str().c_str());

					auto cred = std::make_shared<Credentials>();
					cred->set_password(m[1].str());
					m_all_credentials.emplace_back(cred);
				}
				break;
			}

			// Login/Password
			case enLoginPass:
			{
				if (boost::regex_match(url, m, re))
				{
					int cnt = m_wndAccounts.GetItemCount();
					m_wndAccounts.InsertItem(cnt, L"", 0);
					m_wndAccounts.SetItemText(cnt, 1, m[1].str().c_str());
					m_wndAccounts.SetItemText(cnt, 2, m[2].str().c_str());

					auto cred = std::make_shared<Credentials>();
					cred->set_login(m[1].str());
					cred->set_password(m[2].str());
					m_all_credentials.emplace_back(cred);
				}
				break;
			}

			default:
				break;
		}
	}
}

void CAccessInfoPage::OnNMDblClickList(NMHDR* /*pNMHDR*/, LRESULT* pResult)
{
	DWORD pos = GetMessagePos();
	CPoint pt(LOWORD(pos), HIWORD(pos));
	ScreenToClient(&pt);

	CRect rect;
	m_wndAccounts.GetWindowRect(&rect);
	ScreenToClient(&rect);

	pt.x -= rect.left;
	pt.y -= rect.top;

	m_wndAccounts.OnLButtonDown(MK_LBUTTON, pt);

	*pResult = 0;
}

LRESULT CAccessInfoPage::OnNotifyEndEdit(WPARAM /*wParam*/, LPARAM lParam)
{
	// Get the changed Description field text via the callback
	NMLVDISPINFO* dispinfo = reinterpret_cast<NMLVDISPINFO*>(lParam);

	// Persist the selected attachment details upon updating its text
	m_wndAccounts.SetItemText(dispinfo->item.iItem, dispinfo->item.iSubItem, dispinfo->item.pszText);
	auto cred = m_all_credentials[dispinfo->item.iItem];
	bool changed = true;

	std::wstring text;
	if (dispinfo->item.pszText != nullptr)
	{
		text = dispinfo->item.pszText;
		utils::string_trim(text);
	}

	switch (m_plugin->get_access_type())
	{
		using enum AccountAccessType;
		case enPin:
			switch (dispinfo->item.iSubItem)
			{
				case 1:
					cred->set_password(text);
					break;
				case 2:
					cred->set_comment(text);
					break;
				default:
					changed = false;
					break;
			}
			break;

		case enLoginPass:
			switch (dispinfo->item.iSubItem)
			{
				case 1:
					cred->set_login(text);
					cred->s_token.clear();
					break;
				case 2:
					cred->set_password(text);
					cred->s_token.clear();
					break;
				case 3:
					cred->set_comment(text);
					break;
				default:
					changed = false;
					break;
			}
			break;

		case enOtt:
			switch (dispinfo->item.iSubItem)
			{
				case 1:
					cred->set_ott_key(text);
					break;
				case 2:
					cred->set_portal(text);
					break;
				case 3:
					cred->set_comment(text);
					break;
				default:
					changed = false;
					break;
			}
			break;

		default:
			switch (dispinfo->item.iSubItem)
			{
				case 1:
					cred->set_comment(text);
					break;
				default:
					changed = false;
					break;
			}
			break;
	}

	if (dispinfo->item.iItem == GetCheckedAccountIdx())
	{
		m_plugin->clear_account_info();
		GetAccountInfo();
	}
	GetParent()->GetDlgItem(IDOK)->EnableWindow(changed);

	return 0;
}

void CAccessInfoPage::OnLvnItemchangedListAccounts(NMHDR* pNMHDR, LRESULT* pResult)
{
	auto pNMLV = reinterpret_cast<LPNMLISTVIEW>(pNMHDR);
	*pResult = 0;

	if ((pNMLV->uChanged & LVIF_STATE) == 0)
		return;

	if (pNMLV->uNewState & LVS_ITEM_CHECKED)
	{
		m_wndAccounts.SetItemState(pNMLV->iItem, LVIS_SELECTED | LVIS_FOCUSED, LVIS_SELECTED | LVIS_FOCUSED);
		return;
	}

	if (pNMLV->uNewState & LVS_ITEM_UNCHECKED)
	{
		m_wndAccounts.SetItemState(pNMLV->iItem, 0, 0);
		return;
	}

	BOOL selected = (pNMLV->uNewState & LVIS_SELECTED) == LVIS_SELECTED;

	m_wndAccounts.SetCheck(pNMLV->iItem, selected);
	m_wndRemove.EnableWindow(selected);

	if (selected)
	{
		FillChannelsList();

		m_wndInfo.DeleteAllItems();
		m_plugin->clear_account_info();
		GetAccountInfo();
	}

	BOOL enable = m_wndAccounts.GetCheck(pNMLV->iItem);

	UpdateOptionalControls(enable);

	GetParent()->GetDlgItem(IDOK)->EnableWindow(enable);
}

void CAccessInfoPage::UpdateOptionalControls(BOOL enable)
{
	auto selected = GetCheckedAccount();
	if (selected->invalid)
	{
		enable = FALSE;
	}

	m_wndConfigs.EnableWindow(enable);
	m_wndEditConfig.EnableWindow(enable);
	m_wndChLists.EnableWindow(enable);
	m_wndServers.EnableWindow(enable);
	m_wndProfiles.EnableWindow(enable);
	m_wndPlDomains.EnableWindow(enable);
	m_wndApiDomains.EnableWindow(enable);
	m_wndEmbed.EnableWindow(enable);
	m_wndLegacyPlugin.EnableWindow(enable);
	m_wndCustomLogo.EnableWindow(enable);
	m_wndCustomBackground.EnableWindow(enable);
	m_wndCustomCaption.EnableWindow(enable);
	m_wndCustomPluginName.EnableWindow(enable);
	//m_wndDirectLink.EnableWindow(enable);
	m_wndUpdatePackageUrl.EnableWindow(enable);
	m_wndUpdateUrl.EnableWindow(enable);
	m_wndChannelsWebPath.EnableWindow(enable);
	m_wndAutoIncrement.EnableWindow(enable);
	m_wndCustomUpdateName.EnableWindow(enable);
	m_wndUseDropboxUpdate.EnableWindow(enable);

	if (selected->invalid)
	{
		m_wndCaption.EnableWindow(enable);
		m_wndPluginNameTemplate.EnableWindow(FALSE);
		m_wndLogo.EnableWindow(FALSE);
		m_wndBackground.EnableWindow(FALSE);
		m_wndVersionID.EnableWindow(FALSE);
		m_wndUpdateNameTemplate.EnableWindow(FALSE);
		return;
	}

	auto it = std::find(m_configs.begin(), m_configs.end(), selected->get_config());
	int sel_idx = 0;
	if (it != m_configs.end())
	{
		sel_idx = (int)std::distance(m_configs.begin(), it);
		m_plugin->load_plugin_parameters(selected->get_config(), m_plugin->get_internal_name());
		if (AskResetConfig(*m_plugin, *selected))
		{
			sel_idx = 0;
		}
	}
	m_wndConfigs.SetCurSel(sel_idx);

	TemplateParams params
	{
		.creds = selected
	};

	m_plugin->parse_account_info(params);
	m_plugin->update_provider_params(params);

	m_servers = m_plugin->get_servers_list();
	m_wndServers.ResetContent();
	m_wndServers.EnableWindow(!m_servers.empty() && enable);

	if (!m_servers.empty())
	{
		for (const auto& info : m_servers)
		{
			m_wndServers.AddString(info.get_name().c_str());
		}

		if (selected->server_id >= (int)m_servers.size())
		{
			selected->server_id = 0;
		}

		m_wndServers.SetCurSel(selected->server_id);
	}

	m_devices = m_plugin->get_devices_list();
	m_wndDevices.EnableWindow(!m_devices.empty() && enable);
	m_wndDevices.ResetContent();
	if (!m_devices.empty())
	{
		for (const auto& info : m_devices)
		{
			m_wndDevices.AddString(info.get_name().c_str());
		}

		if (selected->device_id >= (int)m_devices.size())
		{
			selected->device_id = 0;
		}

		m_wndDevices.SetCurSel(selected->device_id);
	}

	m_qualities = m_plugin->get_qualities_list();
	m_wndQualities.EnableWindow(!m_qualities.empty() && enable);
	m_wndQualities.ResetContent();
	if (!m_qualities.empty())
	{
		for (const auto& info : m_qualities)
		{
			m_wndQualities.AddString(info.get_name().c_str());
		}

		if (selected->quality_id >= (int)m_qualities.size())
		{
			selected->quality_id = 0;
		}

		m_wndQualities.SetCurSel(selected->quality_id);
	}

	m_profiles = m_plugin->get_profiles_list();
	m_wndProfiles.EnableWindow(!m_profiles.empty() && enable);
	m_wndProfiles.ResetContent();

	if (!m_profiles.empty())
	{
		for (const auto& info : m_profiles)
		{
			m_wndProfiles.AddString(info.get_name().c_str());
		}

		if (selected->profile_id >= (int)m_profiles.size())
		{
			selected->profile_id = 0;
		}

		m_wndProfiles.SetCurSel(selected->profile_id);
	}

	m_pl_domains = m_plugin->get_domains_list();
	m_wndPlDomains.ResetContent();

	if (!m_pl_domains.empty())
	{
		for (const auto& info : m_pl_domains)
		{
			m_wndPlDomains.AddString(info.get_name().c_str());
		}

		if (selected->domain_id >= (int)m_pl_domains.size())
		{
			selected->domain_id = 0;
		}

		m_wndPlDomains.SetCurSel(selected->domain_id);
	}
	m_wndPlDomains.EnableWindow(m_pl_domains.size() > 1 && enable);

	m_api_domains = m_plugin->get_api_domains_list();
	m_wndApiDomains.ResetContent();

	if (!m_api_domains.empty())
	{
		for (const auto& info : m_api_domains)
		{
			m_wndApiDomains.AddString(info.get_name().c_str());
		}

		if (selected->api_domain_id >= (int)m_api_domains.size())
		{
			selected->api_domain_id = 0;
		}

		m_wndApiDomains.SetCurSel(selected->api_domain_id);
	}
	m_wndApiDomains.EnableWindow(m_api_domains.size() > 1 && enable);

	m_wndLegacyPlugin.SetCheck(selected->legacy_plugin);

	m_wndCustomCaption.SetCheck(selected->custom_caption);
	m_wndCaption.EnableWindow(selected->custom_caption && enable);
	m_caption = selected->get_caption().c_str();

	m_wndCustomPluginName.SetCheck(selected->custom_plugin_name);
	m_wndPluginNameTemplate.EnableWindow(selected->custom_plugin_name && enable);
	m_pluginNameTemplate = (selected->custom_plugin_name ? selected->get_plugin_name().c_str() : utils::DUNE_PLUGIN_FILE_NAME);
	if (m_pluginNameTemplate.IsEmpty())
		m_pluginNameTemplate = utils::DUNE_UPDATE_INFO_NAME;

	m_pluginName = std::format(L"dune_plugin_{:s}.zip", m_plugin->compile_name_template(m_pluginNameTemplate.GetString(), *selected)).c_str();

	m_wndCustomLogo.SetCheck(selected->custom_logo);
	m_wndLogo.EnableWindow(selected->custom_logo && enable);

	if (!selected->get_logo().empty() && std::filesystem::path(selected->get_logo()).parent_path().empty())
		m_logo = std::format(LR"({:s}\{:s})", GetAppPath(utils::PLUGIN_ROOT) + L"plugins_images", selected->get_logo()).c_str();
	else
		m_logo = selected->get_logo().c_str();

	m_wndCustomBackground.SetCheck(selected->custom_background);
	m_wndBackground.EnableWindow(selected->custom_background && enable);

	if (!selected->get_background().empty() && std::filesystem::path(selected->get_background()).parent_path().empty())
		m_background = std::format(LR"({:s}\{:s})", GetAppPath(utils::PLUGIN_ROOT) + L"plugins_images", selected->get_background()).c_str();
	else
		m_background = selected->get_background().c_str();

	m_channelsWebPath = selected->get_ch_web_path().c_str();

	m_wndAutoIncrement.SetCheck(selected->custom_increment);
	m_wndVersionID.EnableWindow(selected->custom_increment && enable);

	m_wndCustomUpdateName.SetCheck(selected->custom_update_name);
	m_wndUpdateNameTemplate.EnableWindow(selected->custom_update_name && enable);

	m_updateNameTemplate = (selected->custom_update_name ? selected->get_update_name().c_str() : utils::DUNE_UPDATE_INFO_NAME);
	if (m_updateNameTemplate.IsEmpty())
		m_updateNameTemplate = utils::DUNE_UPDATE_INFO_NAME;

	m_updateName = m_plugin->compile_name_template(m_updateNameTemplate.GetString(), *selected).c_str();

	if (selected->custom_increment)
	{
		m_versionIdx = selected->get_version_id().c_str();
	}
	else
	{
		COleDateTime date = COleDateTime::GetCurrentTime();
		m_versionIdx = std::format(L"{:d}{:02d}{:02d}{:02d}", date.GetYear(), date.GetMonth(), date.GetDay(), date.GetHour()).c_str();
	}

	m_wndUpdatePackageUrl.SetWindowText(selected->get_update_package_url().c_str());
	m_wndUpdateUrl.SetWindowText(selected->get_update_url().c_str());
	m_wndUseDropboxUpdate.SetCheck(selected->use_dropbox ? 1 : 0);

	UpdateData(FALSE);
}

void CAccessInfoPage::OnLvnItemchangedListChannels(NMHDR* pNMHDR, LRESULT* pResult)
{
	auto pNMLV = reinterpret_cast<LPNMLISTVIEW>(pNMHDR);

	if ((pNMLV->uChanged & LVIF_STATE))
	{
		auto selected = GetCheckedAccount();
		if (selected->invalid)
			return;

		if (pNMLV->uOldState == 0 && (pNMLV->uNewState & LVIS_SELECTED) == LVIS_SELECTED)
		{
			if (const auto& pair = selected->m_direct_links.find(get_utf8(m_all_channels_lists[pNMLV->iItem])); pair != selected->m_direct_links.end())
			{
				m_wndDirectLink.SetWindowText(get_utf16(pair->second).c_str());
			}
			else
			{
				m_wndDirectLink.SetWindowText(L"");
			}

			m_wndDirectLink.EnableWindow(TRUE);
		}
		else if (pNMLV->uNewState == 0 && (pNMLV->uOldState & LVIS_SELECTED) == LVIS_SELECTED)
		{
			m_wndDirectLink.EnableWindow(FALSE);
		}

		int cnt = m_wndChLists.GetItemCount();
		std::vector<std::string> ch_list;
		for (int nItem = 0; nItem < cnt; nItem++)
		{
			if (m_wndChLists.GetCheck(nItem))
			{
				ch_list.emplace_back(get_utf8(m_all_channels_lists[nItem]));
			}
		}

		selected->ch_list.swap(ch_list);
	}

	*pResult = 0;
}

void CAccessInfoPage::GetAccountInfo()
{
	UpdateData(TRUE);

	m_status = load_string_resource(IDS_STRING_STATUS_TEXT).c_str();
	m_wndProfiles.ResetContent();
	m_wndProfiles.EnableWindow(FALSE);
	m_wndInfo.DeleteAllItems();

	auto selected = GetCheckedAccount();
	if (selected->invalid)
		return;

	m_wndEmbed.SetCheck(selected->embed);
	m_wndEmbed.EnableWindow(TRUE);

	if (m_plugin->get_access_type() == AccountAccessType::enNone)
		return;

	// reset template flag for new parse
	auto playlist = std::make_unique<Playlist>();
	auto entry = std::make_shared<PlaylistEntry>(playlist, GetAppPath(utils::PLUGIN_ROOT));
	entry->set_is_template(false);

	TemplateParams params
	{
		.creds = selected
	};

	std::string api_token;
	if (!m_plugin->get_api_token(params, api_token))
	{
		return;
	}

	m_plugin->parse_account_info(params);
	m_plugin->update_provider_params(params);

	auto pl_url = m_plugin->get_playlist_url(params);

	const auto& account_info = m_plugin->get_account_info();
	if (const auto& it = account_info.find(L"url"); it != account_info.end())
	{
		pl_url = std::get<std::wstring>(it->second);
	}


	if (!pl_url.empty())
	{
		utils::http_request req
		{
			.url = pl_url,
			.cache_ttl = min_cache_ttl,
			.user_agent = m_plugin->get_user_agent(),
			.timeouts = GetConfig().GetTimeouts(),
		};
		if (utils::AsyncDownloadFile(req).get())
		{
			std::istringstream stream(req.body.str());
			if (stream.good())
			{
				int step = 0;
				std::string line;
				while (std::getline(stream, line))
				{
					utils::string_rtrim(line, "\r");
					if (entry->Parse(line))
					{
						m_status = _T("Ok");
						break;
					}
				}
			}
		}
	}

	int idx = 0;
	m_wndInfo.InsertItem(idx, load_string_resource(IDS_STRING_STATUS).c_str());
	m_wndInfo.SetItemText(idx, 1, m_status);
	for (const auto& [key, value] : account_info)
	{
		m_wndInfo.InsertItem(++idx, key.c_str());
		std::wstring str;
		if (std::holds_alternative<bool>(value))
		{
			str = load_string_resource(std::get<bool>(value) ? IDS_STRING_YES : IDS_STRING_NO);
		}
		else
		{
			str = std::get<std::wstring>(value);
		}
		m_wndInfo.SetItemText(idx, 1, str.c_str());
	}

	UpdateData(FALSE);
}

std::shared_ptr<Credentials> CAccessInfoPage::GetCheckedAccount()
{
	int checked = GetCheckedAccountIdx();
	if (checked != -1 && checked < (int)m_all_credentials.size())
	{
		return m_all_credentials[checked];
	}

	return std::make_shared<Credentials>(true);
}

int CAccessInfoPage::GetCheckedAccountIdx()
{
	int cnt = m_wndAccounts.GetItemCount();
	for (int i = 0; i < cnt; i++)
	{
		if (m_wndAccounts.GetCheck(i))
		{
			return i;
		}
	}

	return -1;
}

int CAccessInfoPage::GetSelectedList()
{
	POSITION pos = m_wndChLists.GetFirstSelectedItemPosition();
	return (pos == nullptr) ? -1 : m_wndChLists.GetNextSelectedItem(pos);
}

void CAccessInfoPage::OnCbnSelchangeComboConfigs()
{
	int account_idx = GetCheckedAccountIdx();
	auto selected = GetCheckedAccount();
	int idx = m_wndConfigs.GetCurSel();
	if (idx < 1)
	{
		selected->config.clear();
	}
	else
	{
		CString value;
		m_wndConfigs.GetLBText(idx, value);
		selected->set_config(value.GetString());
		m_plugin->load_plugin_parameters(selected->get_config(), m_plugin->get_internal_name());
		if (AskResetConfig(*m_plugin, *selected))
		{
			m_wndConfigs.SetCurSel(0);
		}
		CreateAccountsList();
		m_wndAccounts.SetCheck(account_idx);
	}
}

void CAccessInfoPage::OnCbnSelchangeComboServerId()
{
	GetCheckedAccount()->server_id = m_wndServers.GetCurSel();
}

void CAccessInfoPage::OnCbnSelchangeComboDeviceId()
{
	GetCheckedAccount()->device_id = m_wndDevices.GetCurSel();
}

void CAccessInfoPage::OnCbnSelchangeComboProfile()
{
	GetCheckedAccount()->profile_id = m_wndProfiles.GetCurSel();
}

void CAccessInfoPage::OnCbnSelchangeComboQuality()
{
	GetCheckedAccount()->quality_id = m_wndQualities.GetCurSel();
}

void CAccessInfoPage::OnCbnSelchangeComboPlDomain()
{
	GetCheckedAccount()->domain_id = m_wndPlDomains.GetCurSel();
}

void CAccessInfoPage::OnCbnSelchangeComboApiDomain()
{
	GetCheckedAccount()->api_domain_id = m_wndApiDomains.GetCurSel();
}

void CAccessInfoPage::OnBnClickedCheckEmbed()
{
	GetCheckedAccount()->embed = m_wndEmbed.GetCheck();
}

void CAccessInfoPage::OnBnClickedCheckLegacyPlugin()
{
	UpdateData(TRUE);

	auto selected = GetCheckedAccount();
	selected->legacy_plugin = m_wndLegacyPlugin.GetCheck();

	// names can contain the plugin kind
	m_pluginName = std::format(L"dune_plugin_{:s}.zip", m_plugin->compile_name_template(m_pluginNameTemplate.GetString(), *selected)).c_str();
	m_updateName = m_plugin->compile_name_template(m_updateNameTemplate.GetString(), *selected).c_str();

	UpdateData(FALSE);
}

void CAccessInfoPage::OnBnClickedCheckCustomPluginCaption()
{
	int check = m_wndCustomCaption.GetCheck();
	GetCheckedAccount()->custom_caption = check;

	m_wndCaption.EnableWindow(check);
}

void CAccessInfoPage::OnEnChangeEditPluginCaption()
{
	UpdateData(TRUE);
	m_caption.Trim();
	GetCheckedAccount()->set_caption(m_caption.GetString());
}

void CAccessInfoPage::OnBnClickedCheckCustomPluginNameTemplate()
{
	int check = m_wndCustomPluginName.GetCheck();
	GetCheckedAccount()->custom_plugin_name = check;

	m_wndPluginNameTemplate.EnableWindow(check);

	OnEnChangeEditPluginNameTemplate();
}

void CAccessInfoPage::OnEnChangeEditPluginNameTemplate()
{
	UpdateData(TRUE);
	auto selected = GetCheckedAccount();
	if (utils::is_ascii(m_pluginNameTemplate.GetString()))
	{
		m_pluginNameTemplate.Trim();
		selected->set_plugin_name(m_pluginNameTemplate.GetString());
	}
	else
	{
		AfxMessageBox(IDS_STRING_WRN_NON_ASCII, MB_ICONERROR | MB_OK);

		m_pluginNameTemplate = selected->get_plugin_name().c_str();
	}

	m_pluginName = std::format(L"dune_plugin_{:s}.zip", m_plugin->compile_name_template(m_pluginNameTemplate.GetString(), *selected)).c_str();

	UpdateData(FALSE);
}

void CAccessInfoPage::OnBnClickedCheckCustomPluginLogo()
{
	int check = m_wndCustomLogo.GetCheck();
	GetCheckedAccount()->custom_logo = check;

	m_wndLogo.EnableWindow(check);
}

void CAccessInfoPage::OnEnChangeMfceditbrowsePluginLogo()
{
	UpdateData(TRUE);
	m_logo.Trim();
	if (utils::is_ascii(std::filesystem::path(m_logo.GetString()).filename().wstring().c_str()))
	{
		GetCheckedAccount()->set_logo(m_logo.GetString());
	}
	else
	{
		AfxMessageBox(IDS_STRING_WRN_NON_ASCII, MB_ICONERROR | MB_OK);
		m_logo.Empty();
	}
	UpdateData(FALSE);
}

void CAccessInfoPage::OnBnClickedCheckCustomPluginBackground()
{
	int check = m_wndCustomBackground.GetCheck();
	GetCheckedAccount()->custom_background = check;

	m_wndBackground.EnableWindow(check);
}

void CAccessInfoPage::OnEnChangeMfceditbrowsePluginBackground()
{
	UpdateData(TRUE);
	if (utils::is_ascii(std::filesystem::path(m_background.GetString()).filename().wstring().c_str()))
	{
		m_background.Trim();
		GetCheckedAccount()->set_background(m_background.GetString());
	}
	else
	{
		AfxMessageBox(IDS_STRING_WRN_NON_ASCII, MB_ICONERROR | MB_OK);
		m_background.Empty();
	}
	UpdateData(FALSE);
}

void CAccessInfoPage::OnBnClickedCheckAutoincrementVersion()
{
	int check = m_wndAutoIncrement.GetCheck();
	GetCheckedAccount()->custom_increment = check;

	m_wndVersionID.EnableWindow(check);
}

void CAccessInfoPage::OnEnChangeEditPluginUpdateVersion()
{
	UpdateData(TRUE);

	GetCheckedAccount()->set_version_id(m_versionIdx.GetString());
}

void CAccessInfoPage::OnBnClickedCheckCustomUpdateNameTemplate()
{
	int check = m_wndCustomUpdateName.GetCheck();
	GetCheckedAccount()->custom_update_name = check;

	m_wndUpdateNameTemplate.EnableWindow(check);

	OnEnChangeEditPluginUpdateNameTemplate();
}

void CAccessInfoPage::OnEnChangeEditPluginUpdateNameTemplate()
{
	UpdateData(TRUE);

	if (utils::is_ascii(m_updateNameTemplate.GetString()))
	{
		m_updateNameTemplate.Trim();
		GetCheckedAccount()->set_update_name(m_updateNameTemplate.GetString());
	}
	else
	{
		AfxMessageBox(IDS_STRING_WRN_NON_ASCII, MB_ICONERROR | MB_OK);
		m_updateNameTemplate = GetCheckedAccount()->get_update_name().c_str();
	}

	m_updateName = m_plugin->compile_name_template(m_updateNameTemplate.GetString(), *GetCheckedAccount()).c_str();

	UpdateData(FALSE);
}

void CAccessInfoPage::OnEnChangeEditPluginChannelsWebPath()
{
	UpdateData(TRUE);

	GetCheckedAccount()->set_ch_web_path(m_channelsWebPath.GetString());
}

void CAccessInfoPage::OnBnClickedButtonEditConfig()
{
	auto pSheet = std::make_unique<CPluginConfigPropertySheet>(m_configs, load_string_resource(IDS_STRING_PLUGIN_CONFIG).c_str(), REG_PLUGIN_CFG_WINDOW_POS);
	pSheet->m_psh.dwFlags |= PSH_NOAPPLYNOW;
	pSheet->m_psh.dwFlags &= ~PSH_HASHELP;
	pSheet->m_plugin = GetPluginFactory().create_plugin(m_plugin->get_plugin_type());
	if (m_wndConfigs.GetCurSel() != m_initial_config)
		pSheet->m_plugin->load_plugin_parameters(GetCheckedAccount()->get_config(), m_plugin->get_internal_name());
	else
		pSheet->m_plugin->copy_config(*m_plugin);
	pSheet->m_CurrentStream = m_CurrentStream;
	pSheet->m_selected_cred = GetCheckedAccount();

	auto pDlgCfg = std::make_unique<CPluginConfigPage>();
	pDlgCfg->m_psp.dwFlags &= ~PSP_HASHELP;

	auto pDlgCfgTV = std::make_unique<CPluginConfigPageTV>();
	pDlgCfgTV->m_psp.dwFlags &= ~PSP_HASHELP;

	auto pDlgCfgEPG = std::make_unique<CPluginConfigPageEPG>();
	pDlgCfgEPG->m_psp.dwFlags &= ~PSP_HASHELP;

	auto pDlgCfgVOD = std::make_unique<CPluginConfigPageVOD>();
	pDlgCfgVOD->m_psp.dwFlags &= ~PSP_HASHELP;

	pSheet->AddPage(pDlgCfg.get());
	pSheet->AddPage(pDlgCfgTV.get());
	pSheet->AddPage(pDlgCfgEPG.get());
	pSheet->AddPage(pDlgCfgVOD.get());

	if (pSheet->DoModal() == IDOK)
	{
		m_plugin->copy_config(*pSheet->m_plugin);
		CreateAccountsList();
		FillConfigs();
		m_wndAccounts.SetCheck(GetConfig().get_int(false, REG_ACTIVE_ACCOUNT), TRUE);
	}
}

void CAccessInfoPage::OnBnClickedButtonBrowseDirectLink()
{
	if (GetCheckedAccount()->invalid)
		return;

	int selectedList = GetSelectedList();
	if (selectedList == -1)
		return;

	CUrlDlg dlg;
	m_wndDirectLink.GetWindowText(dlg.m_url);
	if (dlg.DoModal() != IDOK)
		return;

	const auto& ch_list = get_utf8(m_all_channels_lists[selectedList]);
	if (dlg.m_url.IsEmpty())
	{
		GetCheckedAccount()->m_direct_links.erase(ch_list);
	}
	else
	{
		if (dlg.m_url.Find(L"www.dropbox.com") != -1)
		{
			dlg.m_url.Replace(L"www.dropbox.com", L"dl.dropboxusercontent.com");
			int pos = dlg.m_url.Find('?');
			if (pos != -1)
			{
				int new_pos = dlg.m_url.Find(L"?rlkey");
				if (new_pos == -1)
				{
					dlg.m_url = dlg.m_url.Mid(0, pos);
				}
				else
				{
					dlg.m_url.Replace(L"&dl=0", L"");
				}
			}
			GetCheckedAccount()->m_direct_links[ch_list] = get_utf8(dlg.m_url);
		}
		else
		{
			GetCheckedAccount()->m_direct_links[ch_list] = get_utf8(dlg.m_url);
		}
	}

	m_wndDirectLink.SetWindowText(dlg.m_url);
}

void CAccessInfoPage::OnBnClickedButtonBrowseUpdateDesc()
{
	if (GetCheckedAccount()->invalid)
		return;

	CUrlDlg dlg;
	m_wndUpdateUrl.GetWindowText(dlg.m_url);
	if (dlg.DoModal() != IDOK)
		return;

	std::wstring url(dlg.m_url.GetString());
	CString updateName = m_updateNameTemplate + L".xml";
	if (!TransformDropboxPath(url, m_plugin->compile_name_template(updateName.GetString(), *GetCheckedAccount())))
		return;

	m_wndUpdateUrl.SetWindowText(url.c_str());
	GetCheckedAccount()->set_update_url(url);
}

void CAccessInfoPage::OnBnClickedButtonBrowseUpdateFile()
{
	auto selected = GetCheckedAccount();
	if (selected->invalid)
		return;

	CUrlDlg dlg;
	m_wndUpdatePackageUrl.GetWindowText(dlg.m_url);
	if (dlg.DoModal() != IDOK)
		return;

	std::wstring url(dlg.m_url.GetString());
	CString updateName = m_updateNameTemplate + L".tar.gz";
	if (!TransformDropboxPath(url, m_plugin->compile_name_template(updateName.GetString(), *selected)))
		return;

	m_wndUpdatePackageUrl.SetWindowText(url.c_str());
	GetCheckedAccount()->set_update_package_url(url);
}

bool CAccessInfoPage::TransformDropboxPath(std::wstring& dropbox_link, const std::wstring& file)
{
	utils::CrackedUrl cracked;
	if (!dropbox_link.empty() && !CrackUrl(dropbox_link, &cracked))
	{
		AfxMessageBox(IDS_STRING_ERR_WRONG_URL, MB_ICONERROR | MB_OK);
		return false;
	}

	if (cracked.host == L"www.dropbox.com" || cracked.host == L"dl.dropboxusercontent.com")
	{
		cracked.host = L"dl.dropboxusercontent.com";
		std::filesystem::path file_path(cracked.path);
		if (file_path.filename() != file)
		{
			AfxMessageBox(IDS_STRING_ERR_WRONG_UPLOADED_NAME, MB_ICONERROR | MB_OK);
			return false;
		}

		utils::string_replace_inplace<wchar_t>(cracked.extra_info, L"&dl=0", L"");
		utils::string_replace_inplace<wchar_t>(cracked.extra_info, L"?dl=0", L"");
		dropbox_link = std::format(L"{:s}://{:s}{:s}{:s}", cracked.scheme, cracked.host, file_path.wstring(), cracked.extra_info);
	}

	return true;
}

void CAccessInfoPage::UpdateTemplatedFields(const Credentials& selected)
{
	m_pluginNameTemplate = (selected.custom_plugin_name ? selected.get_plugin_name().c_str() : utils::DUNE_PLUGIN_FILE_NAME);
	if (m_pluginNameTemplate.IsEmpty())
		m_pluginNameTemplate = utils::DUNE_UPDATE_INFO_NAME;

	m_pluginName = std::format(L"dune_plugin_{:s}.zip", m_plugin->compile_name_template(m_pluginNameTemplate.GetString(), selected)).c_str();

	m_updateNameTemplate = (selected.custom_update_name ? selected.get_update_name().c_str() : utils::DUNE_UPDATE_INFO_NAME);
	if (m_updateNameTemplate.IsEmpty())
		m_updateNameTemplate = utils::DUNE_UPDATE_INFO_NAME;

	m_updateName = m_plugin->compile_name_template(m_updateNameTemplate.GetString(), selected).c_str();

	UpdateData(FALSE);
}

void CAccessInfoPage::OnBnClickedCheckUseDropbox()
{
	if (!GetCheckedAccount()->invalid)
	{
		GetCheckedAccount()->use_dropbox = m_wndUseDropboxUpdate.GetCheck() != 0;
	}
}
