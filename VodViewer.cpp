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
#include <afxdialogex.h>
#include "resource.h"
#include "VodViewer.h"
#include "IPTVChannelEditor.h"
#include "PlayListEntry.h"
#include "PlaylistParseM3U8Thread.h"
#include "PlaylistParseJsonThread.h"
#include "IconCache.h"
#include "SettingsStorage.h"
#include "Constants.h"
#include "VodCodeDlg.h"

#include "UtilsLib\inet_utils.h"

// CVodViewer dialog

class stop_exception : public std::exception
{;
};

IMPLEMENT_DYNAMIC(CVodViewer, CDialogEx)

BEGIN_MESSAGE_MAP(CVodViewer, CDialogEx)
	ON_WM_GETMINMAXINFO()
	ON_MESSAGE(WM_END_LOAD_PLAYLIST, &CVodViewer::OnEndLoadM3U8Playlist)
	ON_MESSAGE(WM_END_LOAD_JSON_PLAYLIST, &CVodViewer::OnEndLoadJsonPlaylist)
	ON_NOTIFY(LVN_ITEMCHANGED, IDC_LIST_MOVIES, &CVodViewer::OnItemChanged)
	ON_NOTIFY(LVN_GETDISPINFO, IDC_LIST_MOVIES, &CVodViewer::OnGetDispinfo)
	ON_CBN_SELCHANGE(IDC_COMBO_CATEGORIES, &CVodViewer::OnCbnSelchangeComboCategories)
	ON_CBN_SELCHANGE(IDC_COMBO_GENRES, &CVodViewer::OnCbnSelchangeComboGenres)
	ON_CBN_SELCHANGE(IDC_COMBO_YEARS, &CVodViewer::OnCbnSelchangeComboYears)
	ON_NOTIFY(NM_DBLCLK, IDC_LIST_MOVIES, &CVodViewer::OnNMDblclkListMovies)
	ON_BN_CLICKED(IDC_BUTTON_REFRESH, &CVodViewer::OnBnClickedButtonRefresh)
	ON_BN_CLICKED(IDC_BUTTON_SEARCH, &CVodViewer::OnBnClickedButtonSearch)
	ON_BN_CLICKED(IDC_BUTTON_STOP, &CVodViewer::OnBnClickedButtonStop)
	ON_CBN_SELCHANGE(IDC_COMBO_SEASON, &CVodViewer::OnCbnSelchangeComboSeason)
	ON_CBN_SELCHANGE(IDC_COMBO_EPISODE, &CVodViewer::OnCbnSelchangeComboEpisode)
	ON_CBN_SELCHANGE(IDC_COMBO_QUALITY, &CVodViewer::OnCbnSelchangeComboQuality)
	ON_CBN_SELCHANGE(IDC_COMBO_AUDIO, &CVodViewer::OnCbnSelchangeComboAudio)
	ON_CBN_SELCHANGE(IDC_COMBO_PLAYLIST, &CVodViewer::OnCbnSelchangeComboPlaylist)
END_MESSAGE_MAP()

CVodViewer::CVodViewer(std::map<std::wstring, vod_category_storage>& categories, CWnd* pParent /*=nullptr*/)
	: CDialogEx(IDD_DIALOG_VOD, pParent)
	, m_vod_storages(categories)
	, m_evtStop(FALSE, TRUE)
	, m_evtFinished(TRUE, TRUE)
{
}

CVodViewer::~CVodViewer()
{
}

void CVodViewer::DoDataExchange(CDataExchange* pDX)
{
	__super::DoDataExchange(pDX);

	DDX_Control(pDX, IDC_COMBO_CATEGORIES, m_wndCategories);
	DDX_CBIndex(pDX, IDC_COMBO_CATEGORIES, m_category_idx);
	DDX_Control(pDX, IDC_COMBO_GENRES, m_wndGenres);
	DDX_CBIndex(pDX, IDC_COMBO_GENRES, m_genre_idx);
	DDX_Control(pDX, IDC_COMBO_YEARS, m_wndYears);
	DDX_CBIndex(pDX, IDC_COMBO_YEARS, m_year_idx);
	DDX_Control(pDX, IDC_COMBO_SEASON, m_wndSeason);
	DDX_CBIndex(pDX, IDC_COMBO_SEASON, m_season_idx);
	DDX_Control(pDX, IDC_COMBO_EPISODE, m_wndEpisode);
	DDX_CBIndex(pDX, IDC_COMBO_EPISODE, m_episode_idx);
	DDX_Control(pDX, IDC_COMBO_QUALITY, m_wndQuality);
	DDX_CBIndex(pDX, IDC_COMBO_QUALITY, m_quality_idx);
	DDX_Control(pDX, IDC_COMBO_AUDIO, m_wndAudio);
	DDX_CBIndex(pDX, IDC_COMBO_AUDIO, m_audio_idx);
	DDX_Control(pDX, IDC_LIST_MOVIES, m_wndMoviesList);
	DDX_Control(pDX, IDC_BUTTON_SEARCH, m_wndSearch);
	DDX_Control(pDX, IDC_EDIT_TOTAL_MOVIES, m_wndTotal);
	DDX_Control(pDX, IDC_STATIC_ICON, m_wndPoster);
	DDX_Control(pDX, IDC_RICHEDIT_DESCRIPTION, m_wndDescription);
	DDX_Control(pDX, IDC_PROGRESS_LOAD, m_wndProgress);
	DDX_Text(pDX, IDC_EDIT_SEARCH, m_SearchText);
	DDX_Control(pDX, IDC_BUTTON_STOP, m_wndStop);
	DDX_Control(pDX, IDC_BUTTON_REFRESH, m_wndBtnReload);
	DDX_Control(pDX, IDC_EDIT_STREAM_URL, m_wndStreamUrl);
	DDX_Text(pDX, IDC_EDIT_STREAM_URL, m_streamUrl);
	DDX_Control(pDX, IDC_EDIT_ICON_URL, m_wndSIconUrl);
	DDX_Text(pDX, IDC_EDIT_ICON_URL, m_iconUrl);
	DDX_Control(pDX, IDC_COMBO_PLAYLIST, m_wndPlaylist);
}

// CVodViewer message handlers

BOOL CVodViewer::OnInitDialog()
{
	__super::OnInitDialog();

	RestoreWindowPos(GetSafeHwnd(), REG_VOD_WINDOW_POS);

	m_wndMoviesList.SetExtendedStyle(m_wndMoviesList.GetExtendedStyle() | LVS_EX_GRIDLINES | LVS_EX_FULLROWSELECT);

	CRect rect;
	m_wndMoviesList.GetClientRect(&rect);
	int vWidth = rect.Width() - GetSystemMetrics(SM_CXVSCROLL) - 1;

	m_wndMoviesList.InsertColumn(0, load_string_resource(IDS_STRING_COL_INFO).c_str(), LVCFMT_LEFT, vWidth, 0);

	TemplateParams params
	{
		.creds = m_account
	};
	std::string api_token;
	m_plugin->get_vod_api_token(params, api_token);


	SetButtonImage(IDB_PNG_RELOAD, m_wndBtnReload);

	const auto& vods = m_plugin->get_vod_infos();
	for (const auto& vod : vods)
	{
		int idx = m_wndPlaylist.AddString(vod.get_name().c_str());
	}

	m_saved_vod_idx = m_plugin->get_vod_info_idx();
	m_wndPlaylist.SetCurSel((int)m_saved_vod_idx);
	m_wndPlaylist.EnableWindow(m_wndPlaylist.GetCount() > 1);
	m_current_vod = m_vod_storages[GetVodStorageKey()];

	LoadPlaylist();

	return TRUE;  // return TRUE unless you set the focus to a control
				  // EXCEPTION: OCX Property Pages should return FALSE
}

void CVodViewer::OnGetMinMaxInfo(MINMAXINFO FAR* lpMMI)
{
	CMFCDynamicLayout* layout = GetDynamicLayout();

	if (layout)
	{
		CSize size = layout->GetMinSize();
		CRect rect(0, 0, size.cx, size.cy);
		AdjustWindowRect(&rect, GetStyle(), FALSE);
		lpMMI->ptMinTrackSize.x = rect.Width();
		lpMMI->ptMinTrackSize.y = rect.Height();
	}

	__super::OnGetMinMaxInfo(lpMMI);
}

BOOL CVodViewer::PreTranslateMessage(MSG* pMsg)
{
	if (pMsg->message == WM_KEYDOWN && pMsg->wParam == VK_RETURN)
	{
		m_wndSearch.SendMessage(BM_CLICK, 0, 0);
		return TRUE;
	}

	return __super::PreTranslateMessage(pMsg);
}

void CVodViewer::OnCancel()
{
	if (m_threadRunning)
	{
		m_evtStop.SetEvent();
		// thread uses this dialog until it notifies us, wait for it before closing
		CWaitCursor cur;
		WaitPumpingSentMessages([this]() { return !m_threadRunning; });
	}

	EndDialog(IDCANCEL);
}

BOOL CVodViewer::DestroyWindow()
{
	SaveWindowPos(GetSafeHwnd(), REG_VOD_WINDOW_POS);

	// playlist selection in viewer must not change plugin configuration
	m_plugin->set_vod_info_idx(m_saved_vod_idx);

	return __super::DestroyWindow();
}

void CVodViewer::LoadPlaylist(bool use_cache /*= true*/)
{
	m_wndCategories.EnableWindow(FALSE);
	m_wndGenres.EnableWindow(FALSE);
	m_wndYears.EnableWindow(FALSE);
	m_wndSeason.EnableWindow(FALSE);
	m_wndEpisode.EnableWindow(FALSE);
	m_wndQuality.EnableWindow(FALSE);
	m_wndAudio.EnableWindow(FALSE);
	m_wndBtnReload.EnableWindow(FALSE);
	m_wndPlaylist.EnableWindow(FALSE);

	using enum VodEngine;
	switch (m_plugin->get_vod_engine())
	{
		case enNone:
			m_wndPlaylist.EnableWindow(m_wndPlaylist.GetCount() > 1);
			break;

		case enM3U:
			LoadM3U8Playlist(use_cache);
			break;

		case enJson:
		case enXC:
			LoadJsonPlaylist(use_cache);
			break;
	}
}

void CVodViewer::LoadJsonPlaylist(bool /*= true*/)
{
	m_total = 0;

	if (!m_current_vod.empty())
	{
		// list is already loaded, but session of the media library is expired
		if (m_plugin->is_vod_code_required())
		{
			TemplateParams params{ .creds = m_account };
			AuthorizeVod(params);
		}

		m_total = m_current_vod.get(load_string_resource(IDS_STRING_ALL))->movies.size();

		FillCategories();
		FillGenres();
		FillYears();
		FilterList();
		return;
	}

	m_wndTotal.SetWindowText(load_string_resource(IDS_STRING_LOADING).c_str());
	m_evtStop.ResetEvent();
	m_evtFinished.ResetEvent();

	auto cfg = std::make_shared<ThreadConfig>();
	cfg->m_parent = this;
	cfg->m_hStop = m_evtStop;
	cfg->m_params.creds = m_account;
	cfg->progress_callback = std::bind(&CVodViewer::ProgressCallbackJsonParse, this, std::placeholders::_1);
	if (AuthorizeVod(cfg->m_params))
	{
		m_plugin->update_provider_params(cfg->m_params);
		cfg->m_url = m_plugin->get_vod_url(m_wndPlaylist.GetCurSel(), cfg->m_params);

		m_threadRunning = true;
		std::jthread(&PlaylistParseJsonThread, cfg, m_plugin).detach();
	}
	else
	{
		m_wndTotal.SetWindowText(L"");
		m_wndBtnReload.EnableWindow(TRUE);
		m_wndPlaylist.EnableWindow(m_wndPlaylist.GetCount() > 1);
	}
}

bool CVodViewer::AuthorizeVod(TemplateParams& params)
{
	std::string api_token;
	if (m_plugin->get_vod_api_token(params, api_token)) return true;

	while (m_plugin->is_vod_code_required())
	{
		CVodCodeDlg dlg(this);
		if (dlg.DoModal() != IDOK) return false;

		CWaitCursor cur;
		params.error_string.clear();
		if (m_plugin->exchange_vod_code(params, dlg.m_code.GetString())) return true;

		if (!params.error_string.empty())
		{
			AfxMessageBox(params.error_string.c_str(), MB_ICONERROR | MB_OK);
		}
	}

	if (!params.error_string.empty())
	{
		AfxMessageBox(params.error_string.c_str(), MB_ICONERROR | MB_OK);
	}

	return false;
}

LRESULT CVodViewer::OnEndLoadJsonPlaylist(WPARAM wParam /*= 0*/, LPARAM /*= 0*/)
{
	m_threadRunning = false;
	bool stopped = ::WaitForSingleObject(m_evtStop, 0) == WAIT_OBJECT_0;
	m_evtStop.ResetEvent();
	m_evtFinished.SetEvent();

	// make copy content not pointers!
	std::unique_ptr<vod_category_storage> deleter((vod_category_storage*)wParam);
	if (deleter != nullptr)
	{
		m_current_vod = *deleter;
		auto& all_category = m_current_vod.get(load_string_resource(IDS_STRING_ALL));
		for (const auto& category : m_current_vod.vec())
		{
			for (const auto& pair : category.second->movies.vec())
			{
				all_category->movies.set_back(pair.second->id, pair.second);
			}

		}
		m_total += all_category->movies.size();
	}
	else
	{
		m_current_vod.clear();
	}

	StoreCurrentVod(stopped);

	FillCategories();
	FillGenres();
	FillYears();
	FilterList();

	return 0;
}

void CVodViewer::LoadM3U8Playlist(bool /*= true*/)
{
	m_total = 0;
	m_evtStop.ResetEvent();
	m_evtFinished.ResetEvent();
	if (!m_current_vod.empty())
	{
		m_total = m_current_vod.get(load_string_resource(IDS_STRING_ALL))->movies.size();

		FillCategories();
		FillGenres();
		FillYears();
		FilterList();
		return;
	}

	m_wndTotal.SetWindowText(load_string_resource(IDS_STRING_LOADING).c_str());

	TemplateParams params
	{
		.creds = m_account
	};

	m_plugin->update_provider_params(params);

	utils::http_request req {
		.url = m_plugin->get_vod_url(m_wndPlaylist.GetCurSel(), params),
		.user_agent = m_plugin->get_user_agent(),
		.timeouts = GetConfig().GetTimeouts(),
	};

	if (!utils::AsyncDownloadFile(req).get())
	{
		AfxMessageBox(IDS_STRING_ERR_CANT_DOWNLOAD_PLAYLIST, MB_OK | MB_ICONERROR);
		OnEndLoadM3U8Playlist(0);
		return;
	}

	auto cfg = std::make_shared<ThreadConfig>();
	cfg->m_parent = this;
	cfg->m_data = std::make_shared<std::stringstream>(std::move(req.body));
	cfg->m_hStop = m_evtStop;

	m_threadRunning = true;
	std::jthread(&PlaylistParseM3U8Thread, cfg, m_plugin, std::move(GetAppPath(utils::PLUGIN_ROOT))).detach();
}

LRESULT CVodViewer::OnEndLoadM3U8Playlist(WPARAM wParam /*= 0*/, LPARAM /*= 0*/)
{
	static vod_movie_def default_vod;

	m_threadRunning = false;
	bool stopped = ::WaitForSingleObject(m_evtStop, 0) == WAIT_OBJECT_0;
	m_evtStop.ResetEvent();
	m_evtFinished.SetEvent();

	m_wndProgress.ShowWindow(SW_HIDE);
	m_wndStop.ShowWindow(SW_HIDE);
	m_wndBtnReload.EnableWindow(TRUE);

	m_playlistEntries.reset((Playlist*)wParam);

	// clear named group
	std::vector<std::wstring> regex_named_groups;

	boost::wregex re;
	try
	{
		const auto& info = m_plugin->get_vod_info(m_wndPlaylist.GetCurSel());
		const auto& pattern = info.get_parse_regex_title();
		if (!pattern.empty())
		{
			re = utils::make_php_regex(pattern);

			boost::wregex re_group(L"(\\?<([^>]+)>)");
			boost::match_results<std::wstring::const_iterator> what;
			std::wstring::const_iterator start = pattern.begin();
			std::wstring::const_iterator end = pattern.end();
			auto flags = boost::match_default;
			while (boost::regex_search(start, end, what, re_group, flags))
			{
				if (default_vod.parser_mapper.find(what[2]) != default_vod.parser_mapper.end())
				{
					// add only known group!
					regex_named_groups.emplace_back(what[2]);
				}
				start = what[0].second;
				flags |= boost::match_prev_avail;
				flags |= boost::match_not_bob;
			}
		}
	}
	catch (...)
	{

	}

	bool parseTitle = !re.empty();
	if (m_playlistEntries)
	{
		m_total = m_playlistEntries->m_entries.size();

		const auto& all_name = load_string_resource(IDS_STRING_ALL);
		auto all_category = std::make_shared<vod_category>(all_name);
		all_category->name = all_name;
		m_current_vod.set_back(all_name, all_category);

		for (const auto& entry : m_playlistEntries->m_entries)
		{
			std::shared_ptr<vod_category> category;
			const auto& category_name = entry->get_category_w();
			if (!m_current_vod.tryGet(category_name, category))
			{
				category = std::make_shared<vod_category>(category_name);
				category->name = category_name;
				m_current_vod.set_back(category_name, category);
			}

			auto movie = std::make_shared<vod_movie_def>();
			movie->id = entry->get_epg_id();
			movie->title = entry->get_title();
			movie->poster_url = entry->get_icon_uri();
			movie->url = entry->get_uri();
			movie->description = entry->get_description();

			if (parseTitle)
			{
				boost::wsmatch m;
				if (boost::regex_match(entry->get_title(), m, re))
				{
					// map groups to parser members, by name: the pattern can have other groups
					for (const auto& group : regex_named_groups)
					{
						auto& value = *movie->parser_mapper[group];
						value = m[group.c_str()].str();
						// playlists can have non-breaking spaces around the separators
						// \x, not \u: without /utf-8 the compiler turns   into two chars, U+0412 (В) and U+00A0
						utils::string_trim(value, L" \t\x00A0");
					}
				}
			}

			all_category->movies.set_back(movie->id, movie);
			category->movies.set_back(movie->id, movie);
		}
	}

	StoreCurrentVod(stopped);

	FillCategories();
	FillGenres();
	FillYears();
	FilterList();

	return 0;
}

void CVodViewer::ProgressCallbackJsonParse(const utils::progress_info& info)
{
	switch (info.type)
	{
		case utils::ProgressType::Initializing:
		{
			m_wndProgress.SetRange32(0, info.maxPos);
			m_wndProgress.SetPos(info.curPos);
			m_wndProgress.ShowWindow(SW_SHOW);
			m_wndStop.ShowWindow(SW_SHOW);
			break;
		}

		case utils::ProgressType::Progress:
		{
			m_wndTotal.SetWindowText(std::format(L"{:d}", info.value).c_str());
			m_wndProgress.SetPos(info.curPos);
			break;
		}

		case utils::ProgressType::Finalizing:
		{
			m_wndProgress.ShowWindow(FALSE);
			m_wndStop.ShowWindow(SW_HIDE);
			m_wndBtnReload.EnableWindow(TRUE);
			break;
		}
	}
}

void CVodViewer::OnItemChanged(NMHDR* pNMHDR, LRESULT* pResult)
{
	auto* pNMLV = (NMLISTVIEW*)pNMHDR;
	*pResult = 0;
	if (pNMLV->iItem == -1 || pNMLV->uOldState) return;

	return LoadMovieInfo(pNMLV->iItem);
}

void CVodViewer::OnGetDispinfo(NMHDR* pNMHDR, LRESULT* pResult)
{
	NMLVDISPINFO* pDispInfo = (NMLVDISPINFO*)pNMHDR;
	LVITEM& lvItem = pDispInfo->item;
	*pResult = 0;

	if (0 == (lvItem.mask & LVIF_TEXT)) return; //valid text buffer?

	StrCpyN(lvItem.pszText, m_filtered_movies[lvItem.iItem]->title.c_str(), lvItem.cchTextMax - 1);
}

void CVodViewer::OnBnClickedButtonStop()
{
	m_evtStop.SetEvent();
}


void CVodViewer::OnCbnSelchangeComboCategories()
{
	UpdateData(TRUE);
	if (m_category_idx == CB_ERR || m_category_idx >= (int)m_current_vod.size()) return;

	const auto& category = m_current_vod.getAt(m_category_idx);
	if (!category->genres.empty())
	{
		m_genres = category->genres;
		FillGenres();
	}
	FilterList();
}

void CVodViewer::OnCbnSelchangeComboGenres()
{
	FilterList();
}

void CVodViewer::OnCbnSelchangeComboYears()
{
	FilterList();
}

void CVodViewer::OnCbnSelchangeComboSeason()
{
	UpdateData(TRUE);

	auto pos = m_wndMoviesList.GetFirstSelectedItemPosition();
	int idx = -1;
	if (pos)
	{
		idx = m_wndMoviesList.GetNextSelectedItem(pos);
	}

	FillEpisodes(GetFilteredMovie(idx));

	return GetUrl(idx);
}

void CVodViewer::OnCbnSelchangeComboEpisode()
{
	UpdateData(TRUE);

	auto pos = m_wndMoviesList.GetFirstSelectedItemPosition();
	int idx = -1;
	if (pos)
	{
		idx = m_wndMoviesList.GetNextSelectedItem(pos);
	}

	if (const auto& movie = GetFilteredMovie(idx); movie != nullptr)
	{
		FillVariants(movie);
	}

	return GetUrl(idx);
}

void CVodViewer::OnCbnSelchangeComboQuality()
{
	UpdateData(TRUE);

	auto pos = m_wndMoviesList.GetFirstSelectedItemPosition();
	int idx = -1;
	if (pos)
	{
		idx = m_wndMoviesList.GetNextSelectedItem(pos);
	}

	return GetUrl(idx);
}

void CVodViewer::OnCbnSelchangeComboAudio()
{
	UpdateData(TRUE);

	auto pos = m_wndMoviesList.GetFirstSelectedItemPosition();
	int idx = -1;
	if (pos)
	{
		idx = m_wndMoviesList.GetNextSelectedItem(pos);
	}

	return GetUrl(idx);
}

void CVodViewer::OnNMDblclkListMovies(NMHDR* pNMHDR, LRESULT* pResult)
{
	auto pNMItemActivate = reinterpret_cast<LPNMITEMACTIVATE>(pNMHDR);
	*pResult = 0;

	UpdateData(TRUE);
	if (!pNMItemActivate || pNMItemActivate->iItem >= (int)m_filtered_movies.size()) return;

	const auto& movie = m_filtered_movies[pNMItemActivate->iItem];

	// same url as shown in the stream url field
	base_plugin::movie_request request
	{
		.season_idx = m_season_idx,
		.episode_idx = m_episode_idx,
		.quality_idx = m_quality_idx,
		.audio_idx = m_audio_idx
	};

	const auto& url = m_plugin->get_movie_url(m_account, request, *movie);

	if (!url.empty())
	{
		ShellExecuteW(nullptr, L"open", GetConfig().get_string(true, REG_PLAYER).c_str(), url.c_str(), nullptr, SW_SHOWNORMAL);
	}
}

void CVodViewer::OnBnClickedButtonRefresh()
{
	m_current_vod.clear();
	LoadPlaylist(false);
}

void CVodViewer::OnBnClickedButtonSearch()
{
	UpdateData(TRUE);

	if (m_current_vod.empty()) return;

	if (m_SearchText.IsEmpty())
	{
		FilterList();
		return;
	}

	vod_movie_storage searchMovies;
	for (const auto& category : m_current_vod.vec())
	{
		for (const auto& movies : category.second->movies.vec())
		{
			const auto& movie = movies.second;
			if (StrStrI(movie->title.c_str(), m_SearchText.GetString()) != nullptr)
			{
				searchMovies.set_back(movie->id, movie);
			}
		}
	}

	std::swap(m_filtered_movies, searchMovies);
	m_wndTotal.SetWindowText(std::format(L"{:d}", m_filtered_movies.size()).c_str());
	m_wndMoviesList.SetItemCount((int)m_filtered_movies.size());
	m_wndMoviesList.Invalidate();
	m_wndMoviesList.SetItemState(-1, 0, LVIS_SELECTED);
	m_wndMoviesList.SetItemState(0, LVIS_SELECTED | LVIS_FOCUSED, LVIS_SELECTED | LVIS_FOCUSED);
	LoadMovieInfo(0);
}

//////////////////////////////////////////////////////////////////////////

void CVodViewer::FillCategories()
{
	m_wndCategories.ResetContent();
	m_category_idx = -1;

	if (m_current_vod.empty()) return;

	m_genres.clear();
	m_years.clear();
	for (const auto& pair : m_current_vod.vec())
	{
		m_wndCategories.AddString(pair.second->name.c_str());
		if (m_plugin->get_vod_server_filter())
		{
			for (const auto& [key, value] : pair.second->filters.vec())
			{
				if (key == L"genre")
				{
					for (const auto& filter_item : value.vec())
					{
						vod_genre_def genre({ filter_item.second.id, filter_item.second.title });
						m_genres.set_back(filter_item.second.id, genre);
					}
				}
				else if (key == L"years")
				{
					for (const auto& filter_item : value.vec())
					{
						m_years.set_back(filter_item.second.title, filter_item.second.title);
					}
				}
			}
		}
		else
		{
			for (const auto& pair : m_current_vod.vec())
			{
				if (pair.second->genres.empty())
				{
					for (const auto& movie_pair : pair.second->movies.vec())
					{
						for (const auto& [key, value] : movie_pair.second->genres.vec())
						{
							m_genres.set_back(key, value);
						}
						m_years.set_back(movie_pair.second->year, movie_pair.second->year);
					}
				}
				else
				{
					for (const auto& [key, value] : pair.second->genres.vec())
					{
						m_genres.set_back(key, value);
					}

				}

				if (pair.second->years.empty())
				{
					for (const auto& movie_pair : pair.second->movies.vec())
					{
						m_years.set_back(movie_pair.second->year, movie_pair.second->year);
					}
				}
				else
				{
					for (const auto& [key, value] : pair.second->years.vec())
					{
						m_years.set_back(key, value.title);
					}

				}
			}
		}
	}

	m_category_idx = m_current_vod.empty() ? -1 : 0;
	m_wndCategories.EnableWindow(!m_current_vod.empty());

	UpdateData(FALSE);
}

void CVodViewer::FillGenres()
{
	m_genre_idx = -1;
	m_wndGenres.ResetContent();

	for (const auto& genre : m_genres.vec())
	{
		m_wndGenres.AddString(genre.second.title.c_str());
	}

	if (m_wndGenres.GetCount())
	{
		m_wndGenres.InsertString(0, load_string_resource(m_plugin->get_vod_server_filter() ? IDS_STRING_NONE : IDS_STRING_ALL).c_str());
	}

	m_genre_idx = m_genres.empty() ? -1 : 0;
	m_wndGenres.EnableWindow(!m_genres.empty());

	UpdateData(FALSE);
}

void CVodViewer::FillYears()
{
	m_year_idx = -1;
	m_wndYears.ResetContent();

	std::vector<std::wstring> sortedYears;
	for (const auto& year : m_years.vec())
	{
		if (!year.first.empty())
		{
			sortedYears.emplace_back(year.first);
		}
	}
	std::sort(sortedYears.rbegin(), sortedYears.rend());

	for (const auto& year : sortedYears)
	{
		m_wndYears.AddString(year.c_str());
	}

	if (m_wndYears.GetCount())
	{
		m_wndYears.InsertString(0, load_string_resource(m_plugin->get_vod_server_filter() ? IDS_STRING_NONE : IDS_STRING_ALL).c_str());
	}

	m_year_idx = sortedYears.empty() ? -1 : 0;
	m_wndYears.EnableWindow(!sortedYears.empty());

	UpdateData(FALSE);
}

void CVodViewer::FillSeasons(const std::shared_ptr<vod_movie_def>& movie)
{
	m_season_idx = -1;
	m_wndSeason.ResetContent();
	m_wndSeason.EnableWindow(FALSE);

	const auto& str = load_string_resource(IDS_STRING_SEASON);

	for (const auto& season_it : movie->seasons.vec())
	{
		const auto& season = season_it.second;
		if (season.title.empty())
		{
			m_wndSeason.AddString(std::format(L"{:s} {:s}", str, season.number).c_str());
		}
		else
		{
			m_wndSeason.AddString(season.title.c_str());
		}
	}

	m_season_idx = movie->seasons.empty() ? -1 : 0;
	m_wndSeason.EnableWindow(!movie->seasons.empty());

	FillEpisodes(movie);
}

void CVodViewer::FillEpisodes(const std::shared_ptr<vod_movie_def>& movie)
{
	m_episode_idx = -1;
	m_wndEpisode.ResetContent();
	m_wndEpisode.EnableWindow(FALSE);

	if (!movie) return;

	if (movie->seasons.empty() || m_season_idx < 0 || m_season_idx >= (int)movie->seasons.size())
	{
		FillVariants(movie);
		return;
	}

	const auto& episodes = movie->seasons[m_season_idx].episodes;
	const auto& str = load_string_resource(IDS_STRING_EPISODE);

	m_episode_idx = 0;
	for (const auto& episode_it : episodes.vec())
	{
		const auto& episode = episode_it.second;
		if (episode.title.empty())
		{
			m_wndEpisode.AddString(std::format(L"{:s} {:s}", str, episode.number).c_str());
		}
		else
		{
			m_wndEpisode.AddString(episode.title.c_str());
		}

	}

	m_episode_idx = episodes.empty() ? -1 : 0;
	m_wndEpisode.EnableWindow(!episodes.empty());

	FillVariants(movie);
}

void CVodViewer::FillVariants(const std::shared_ptr<vod_movie_def>& movie)
{
	if (!movie) return;

	// qualities and audios of selected episode, or of the movie itself
	const vod_episode_def* source = movie.get();
	if (m_season_idx >= 0 && m_season_idx < (int)movie->seasons.size())
	{
		const auto& episodes = movie->seasons[m_season_idx].episodes;
		if (m_episode_idx >= 0 && m_episode_idx < (int)episodes.size())
		{
			const auto& episode = episodes[m_episode_idx];
			if (!episode.qualities.empty() || !episode.audios.empty())
			{
				source = &episode;
			}
		}
	}

	FillQuality(source->qualities);
	FillAudio(source->audios);
}

void CVodViewer::FillQuality(const vod_variants_storage& qualities)
{
	m_quality_idx = 0;
	m_wndQuality.ResetContent();

	for (const auto& q_it : qualities.vec())
	{
		m_wndQuality.AddString(q_it.second.title.c_str());
	}

	m_quality_idx = qualities.empty() ? -1 : 0;
	m_wndQuality.EnableWindow(!qualities.empty());
}

void CVodViewer::FillAudio(const vod_variants_storage& audios)
{
	m_audio_idx = 0;
	m_wndAudio.ResetContent();

	for (const auto& q_it : audios.vec())
	{
		m_wndAudio.AddString(q_it.second.title.c_str());
	}

	m_audio_idx = audios.empty() ? -1 : 0;
	m_wndAudio.EnableWindow(!audios.empty());
}

std::shared_ptr<vod_movie_def> CVodViewer::GetFilteredMovie(int idx)
{
	if (idx < 0 || idx >= (int)m_filtered_movies.size())
	{
		m_streamUrl.Empty();
		m_iconUrl.Empty();
		UpdateData(FALSE);
		return nullptr;
	}

	std::shared_ptr<vod_movie_def> movie = m_filtered_movies[idx];
	if (movie->url.empty() && movie->seasons.empty())
	{
		TemplateParams params
		{
			.creds = m_account
		};

		m_plugin->update_provider_params(params);
		m_plugin->fetch_movie_info(params, *movie);
	}

	return movie;
}

void CVodViewer::LoadMovieInfo(int idx)
{
	UpdateData(TRUE);

	m_wndDescription.SetWindowText(L"");
	m_wndPoster.SetBitmap(nullptr);

	auto movie = GetFilteredMovie(idx);
	if (movie == nullptr)
	{
		m_wndSeason.ResetContent();
		m_wndEpisode.ResetContent();
		m_wndQuality.ResetContent();
		m_wndAudio.ResetContent();

		m_wndSeason.EnableWindow(FALSE);
		m_wndEpisode.EnableWindow(FALSE);
		m_wndQuality.EnableWindow(FALSE);
		m_wndAudio.EnableWindow(FALSE);
		return;
	}

	// also fills episodes, qualities and audios
	FillSeasons(movie);


	SetImageControl(GetIconCache().get_icon(movie->poster_url.get_uri()), m_wndPoster);

	std::string text = std::format(R"({{\rtf1 \b {:s}\b0\par )", utils::utf16_to_utf8(movie->title));

	if (!movie->title_orig.empty())
		text += std::format(R"({:s}\par )", utils::utf16_to_utf8(movie->title_orig));

	if (!movie->description.empty())
		text += std::format(R"({:s}\par )", utils::utf16_to_utf8(movie->description));

	utils::string_rtrim(text);
	text += R"(\par )";

	if (!movie->year.empty())
		text += load_string_resource_fmt_a(IDS_STRING_VOD_YEAR, utils::utf16_to_utf8(movie->year));

	if (!movie->country.empty())
		text += load_string_resource_fmt_a(IDS_STRING_VOD_COUNTRY, utils::utf16_to_utf8(movie->country));

	if (!movie->director.empty())
		text += load_string_resource_fmt_a(IDS_STRING_VOD_DIRECTOR, utils::utf16_to_utf8(movie->director));

	if (!movie->casting.empty())
		text += load_string_resource_fmt_a(IDS_STRING_VOD_ACTORS, utils::utf16_to_utf8(movie->casting));

	if (!movie->age.empty())
		text += load_string_resource_fmt_a(IDS_STRING_VOD_AGE, utils::utf16_to_utf8(movie->age));

	if (movie->movie_time != 0)
	{
		int mins = movie->movie_time;
		int hours = movie->movie_time / 60;
		if (hours)
		{
			text += load_string_resource_fmt_a(IDS_STRING_VOD_HOUR_MIN, hours, mins % 60);
		}
		else
		{
			text += load_string_resource_fmt_a(IDS_STRING_VOD_MIN, mins);
		}
	}

	utils::string_rtrim(text);
	text += "}";

	SETTEXTEX set_text_ex = { ST_SELECTION, CP_UTF8 };
	m_wndDescription.SendMessage(EM_SETTEXTEX, (WPARAM)&set_text_ex, (LPARAM)text.c_str());

	GetUrl(idx);

	UpdateData(FALSE);
}

void CVodViewer::FilterList()
{
	UpdateData(TRUE);

	m_wndPlaylist.EnableWindow(m_wndPlaylist.GetCount() > 1);

	if (m_category_idx == LB_ERR || m_category_idx >= (int)m_current_vod.size())
	{
		m_filtered_movies.clear();
		m_wndProgress.ShowWindow(SW_HIDE);
		m_wndStop.ShowWindow(SW_HIDE);
		m_wndTotal.SetWindowText(std::format(L"{:d} / {:d}", m_filtered_movies.size(), m_total).c_str());
		m_wndMoviesList.SetItemCount(0);
		m_wndMoviesList.Invalidate();
		m_wndPoster.SetBitmap(nullptr);
		return;
	}

	m_wndBtnReload.EnableWindow(FALSE);

	bool filterByGenre = false;
	bool filterByYear = false;
	CString selectedGenre;
	if (m_wndGenres.IsWindowEnabled() && m_genre_idx != CB_ERR)
	{
		m_wndGenres.GetLBText(m_genre_idx, selectedGenre);
		filterByGenre = !selectedGenre.IsEmpty();
	}

	CString selectedYear;
	if (m_wndYears.IsWindowEnabled() && m_year_idx != CB_ERR)
	{
		m_wndYears.GetLBText(m_year_idx, selectedYear);
		filterByYear = !selectedYear.IsEmpty();
	}

	vod_movie_storage filtered_movies;

	if (m_plugin->get_vod_server_filter())
	{
		do
		{
			if (m_genre_idx <= 0 && m_year_idx <= 0)
			{
				for (const auto& [key, value] : m_current_vod.getAt(m_category_idx)->movies.vec())
				{
					filtered_movies.set_back(key, value);
				}

				break;
			}

			boost::wregex re_url(LR"(^portal::\[key:(.+)\](.+)$)");
			boost::wsmatch m;
			const auto& vportal = m_account->get_portal();
			if (!boost::regex_match(vportal, m, re_url)) break;

			const auto& key = m[1].str();
			const auto& url = m[2].str();

			constexpr int limit = 300;
			nlohmann::json json_request;
			json_request["filter"] = "on";
			json_request["limit"] = limit;
			json_request["offset"] = 0;
			json_request["key"] = utils::utf16_to_utf8(key);
			json_request["mac"] = "000000000000";
			json_request["app"] = "IPTV ChannelEditor";
			if (m_genre_idx > 0)
			{
				int id = utils::char_to_int(m_genres[static_cast<size_t>(m_genre_idx) - 1].id);
				json_request["genre"] = id;
				ATLTRACE("genre id: %d\n", id);
			}

			if (m_year_idx > 0 && !selectedYear.IsEmpty())
			{
				// years combobox is sorted, so index does not match m_years order
				const auto& years = utils::utf16_to_utf8(selectedYear.GetString());
				json_request["years"] = years;
				ATLTRACE("years: %s\n", years.c_str());
			}



			auto cache_ttl = GetConfig().get_chrono(true, REG_MAX_CACHE_TTL);
			utils::http_request req
			{
				.url = url,
				.cache_ttl = cache_ttl,
				.request_headers{ CONTENT_TYPE_JSON },
				.user_agent = m_plugin->get_user_agent(),
				.post_data = json_request.dump(),
				.verb_post = true,
				.timeouts = GetConfig().GetTimeouts(),
			};
			ATLTRACE("%s\n", req.post_data.c_str());

			if (!utils::AsyncDownloadFile(req).get()) break;

			JSON_ALL_TRY
			{
				nlohmann::json parsed_json = nlohmann::json::parse(req.body.str());
				int total = utils::get_json_int("count", parsed_json);
				ATLTRACE("filtered movies: %d\n", total);

				utils::progress_info info { .maxPos = total };
				ProgressCallbackJsonParse(info);
				info.type = utils::ProgressType::Progress;

				int cnt = 0;
				int offset = 0;
				int prev_offset = -1;
				for (;;)
				{
					for (const auto& item_it : parsed_json["items"].items())
					{
						const auto& movie_item = item_it.value();

						auto movie = std::make_shared<vod_movie_def>();

						if (utils::get_json_wstring("type", movie_item) == L"next")
						{
							offset = utils::get_json_int("offset", movie_item["request"]);
							continue;
						}

						movie->id = utils::get_json_wstring("fid", movie_item["request"]);
						movie->title = utils::get_json_wstring("title", movie_item);
						movie->description = utils::get_json_wstring("description", movie_item);
						movie->poster_url.set_uri(utils::get_json_wstring("img", movie_item));
						movie->poster_url.set_scheme(L"http://");
						movie->rating = utils::get_json_wstring("rating", movie_item);
						movie->country = utils::get_json_wstring("country", movie_item);
						movie->year = utils::get_json_wstring("year", movie_item);
						movie->age = utils::get_json_wstring("agelimit", movie_item);
						movie->movie_time = utils::get_json_int("duration", movie_item);

						filtered_movies.set_back(movie->id, movie);
						cnt++;

						if (cnt % limit == 0)
						{
							info.curPos = cnt;
							ProgressCallbackJsonParse(info);
							if (::WaitForSingleObject(m_evtStop, 0) == WAIT_OBJECT_0)
							{
								throw stop_exception();
							}
						}
					}

					ATLTRACE("readed: %d\n", cnt);

					if (::WaitForSingleObject(m_evtStop, 0) == WAIT_OBJECT_0)
					{
						throw stop_exception();
					}

					if (offset == prev_offset) break;

					prev_offset = offset;
					json_request["offset"] = offset;
					ATLTRACE("offset: %d\n", offset);

					req.post_data = json_request.dump();
					ATLTRACE("%s\n", req.post_data.c_str());

					if (!utils::AsyncDownloadFile(req).get()) break;

					parsed_json = nlohmann::json::parse(req.body.str());
				}
			}
			JSON_STD_CATCH
			catch (const stop_exception& ex)
			{
				LOG_PROTOCOL(std::format("{:s} ({:d}): {:s}", __FILE__, __LINE__, ex.what())); \
			}
			JSON_FINAL_CATCH
		} while (false);

		if (::WaitForSingleObject(m_evtStop, 0) == WAIT_OBJECT_0)
			filtered_movies.clear();

		utils::progress_info info { .type = utils::ProgressType::Finalizing };
		ProgressCallbackJsonParse(info);
	}
	else
	{
		const auto& category = m_current_vod.getAt(m_category_idx);

		// movies of the genre provided by plugin, if movies list does not contain genres
		std::set<std::wstring> genre_movies;
		bool by_genre_movies = false;
		if (filterByGenre && m_genre_idx > 0 && m_genre_idx <= (int)m_genres.size())
		{
			TemplateParams params
			{
				.creds = m_account
			};

			m_plugin->update_provider_params(params);
			by_genre_movies = m_plugin->get_genre_movies(params, category->id, m_genres[static_cast<size_t>(m_genre_idx) - 1].id, genre_movies);
		}

		for (const auto& [key, movie] : category->movies.vec())
		{
			bool genre = true;
			bool year = true;

			if (by_genre_movies)
			{
				genre = genre_movies.contains(movie->id);
			}
			else if (filterByGenre && m_genre_idx != 0)
			{
				const auto& genres = movie->genres.vec();
				genre = std::find_if(genres.begin(), genres.end(), [&selectedGenre](const auto& pair)
									 {
										 return (selectedGenre.CompareNoCase(pair.second.title.c_str()) == 0);
									 }) != genres.end();
			}

			if (m_year_idx > 0)
			{
				year = selectedYear.CompareNoCase(movie->year.c_str()) == 0;
			}

			if (genre && year)
			{
				filtered_movies.set_back(key, movie);
			}
		}
	}

	std::swap(m_filtered_movies, filtered_movies);

	m_wndBtnReload.EnableWindow(TRUE);
	m_wndTotal.SetWindowText(std::format(L"{:d} / {:d}", m_filtered_movies.size(), m_total).c_str());
	m_wndMoviesList.SetItemCount((int)m_filtered_movies.size());
	m_wndMoviesList.Invalidate();

	m_wndMoviesList.SetItemState(-1, 0, LVIS_SELECTED);
	m_wndMoviesList.SetItemState(0, LVIS_SELECTED | LVIS_FOCUSED, LVIS_SELECTED | LVIS_FOCUSED);
	LoadMovieInfo(0);
}

void CVodViewer::GetUrl(int idx)
{
	if (idx == CB_ERR || idx >= (int)m_filtered_movies.size()) return;

	const auto& movie = m_filtered_movies[idx];

	base_plugin::movie_request request
	{
		.season_idx = m_season_idx,
		.episode_idx = m_episode_idx,
		.quality_idx = m_quality_idx,
		.audio_idx = m_audio_idx
	};

	m_streamUrl = m_plugin->get_movie_url(m_account, request, *movie).c_str();
	m_iconUrl = movie->poster_url.get_uri().c_str();

	UpdateData(FALSE);
}

void CVodViewer::OnCbnSelchangeComboPlaylist()
{
	int idx = m_wndPlaylist.GetCurSel();
	if (idx == CB_ERR || m_threadRunning) return;

	// plugin api (fetch_movie_info, get_vod_url) uses current vod index
	m_plugin->set_vod_info_idx(idx);

	m_SearchText.Empty();
	m_filtered_movies.clear();
	m_genres.clear();
	m_years.clear();
	m_playlistEntries.reset();
	m_current_vod = m_vod_storages[GetVodStorageKey()];
	UpdateData(FALSE);

	LoadPlaylist();
}

std::wstring CVodViewer::GetVodStorageKey() const
{
	return m_plugin->get_vod_info(m_wndPlaylist.GetCurSel()).get_pl_template();
}

void CVodViewer::StoreCurrentVod(bool stopped)
{
	// do not cache partially loaded playlist
	if (stopped)
	{
		m_vod_storages.erase(GetVodStorageKey());
	}
	else
	{
		m_vod_storages[GetVodStorageKey()] = m_current_vod;
	}
}
