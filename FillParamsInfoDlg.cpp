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
#include "resource.h"		// main symbols
#include "IPTVChannelEditor.h"
#include "FillParamsInfoDlg.h"
#include "Constants.h"
#include <boost/algorithm/string/predicate.hpp>

// CFillParamsInfo dialog

IMPLEMENT_DYNAMIC(CFillParamsInfoDlg, CDialogEx)

BEGIN_MESSAGE_MAP(CFillParamsInfoDlg, CDialogEx)
	ON_WM_GETMINMAXINFO()
	ON_NOTIFY(NM_DBLCLK, IDC_LIST_INFO, &CFillParamsInfoDlg::OnNMDblclkListInfo)
	ON_MESSAGE(WM_NOTIFY_END_EDIT, &CFillParamsInfoDlg::OnNotifyEndEdit)
	ON_BN_CLICKED(IDC_BUTTON_ADD, &CFillParamsInfoDlg::OnBnClickedButtonAdd)
	ON_BN_CLICKED(IDC_BUTTON_REMOVE, &CFillParamsInfoDlg::OnBnClickedButtonRemove)
	ON_NOTIFY(LVN_ITEMCHANGED, IDC_LIST_INFO, &CFillParamsInfoDlg::OnLvnItemchangedListInfo)
	ON_BN_CLICKED(IDC_BUTTON_COPY, &CFillParamsInfoDlg::OnBnClickedButtonCopy)
	ON_BN_CLICKED(IDC_BUTTON_PLAYLIST, &CFillParamsInfoDlg::OnBnClickedButtonFromPlaylist)
	ON_BN_CLICKED(IDC_BUTTON_MOVE_UP, &CFillParamsInfoDlg::OnBnClickedButtonUp)
	ON_BN_CLICKED(IDC_BUTTON_MOVE_DOWN, &CFillParamsInfoDlg::OnBnClickedButtonDown)
END_MESSAGE_MAP()


CFillParamsInfoDlg::CFillParamsInfoDlg(CWnd* pParent /*=nullptr*/)
	: CDialogEx(IDD_DIALOG_FILL_PARAMS, pParent)
{
}

void CFillParamsInfoDlg::DoDataExchange(CDataExchange* pDX)
{
	__super::DoDataExchange(pDX);

	DDX_Control(pDX, IDC_LIST_INFO, m_wndListParams);
	DDX_Control(pDX, IDC_BUTTON_ADD, m_wndAdd);
	DDX_Control(pDX, IDC_BUTTON_REMOVE, m_wndRemove);
	DDX_Control(pDX, IDC_BUTTON_COPY, m_wndCopy);
	DDX_Control(pDX, IDC_BUTTON_PLAYLIST, m_wndPlaylist);
	DDX_Control(pDX, IDC_BUTTON_MOVE_UP, m_wndUp);
	DDX_Control(pDX, IDC_BUTTON_MOVE_DOWN, m_wndDown);
}

// FillParamsInfo message handlers

BOOL CFillParamsInfoDlg::OnInitDialog()
{
	__super::OnInitDialog();

	RestoreWindowPos(GetSafeHwnd(), REG_FILL_INFO_WINDOW_POS);

	m_wndListParams.SetExtendedStyle(m_wndListParams.GetExtendedStyle() | LVS_EX_GRIDLINES | LVS_EX_FULLROWSELECT);

	CRect rect;
	m_wndListParams.GetClientRect(&rect);
	int vWidth = rect.Width() - GetSystemMetrics(SM_CXVSCROLL);

	if (!m_plugin)
	{
		m_wndPlaylist.ShowWindow(SW_HIDE);
	}

	// order is important only for EPG sources
	if (m_type != DynamicParamsType::enEpgLinks)
	{
		m_wndUp.ShowWindow(SW_HIDE);
		m_wndDown.ShowWindow(SW_HIDE);
	}

	CString csID;
	CString csName;
	switch (m_type)
	{
		using enum DynamicParamsType;
		case enServers:
			csID = REPL_SERVER_ID;
			csName = REPL_SERVER;
			break;
		case enDevices:
			csID = REPL_DEVICE_ID;
			csName = L"{DEVICE_NAME}";
			break;
		case enQuality:
			csID = REPL_QUALITY_ID;
			csName = L"{QUALITY_NAME}";
			break;
		case enProfiles:
			csID = REPL_PROFILE_ID;
			csName = L"{PROFILE_NAME}";
			break;
		case enManifest:
			m_isFirstColEditable = false;
			VERIFY(csID.LoadString(IDS_STRING_ENTRY));
			VERIFY(csName.LoadString(IDS_STRING_VALUE));
			m_fixed = true;
			break;
		case enLinks:
		case enEpgLinks:
			VERIFY(csID.LoadString(IDS_STRING_NAME));
			VERIFY(csName.LoadString(IDS_STRING_VALUE));
			break;
		case enFiles:
		case enPlaylistTV:
		case enPlaylistVOD:
			m_isFirstColEditable = false;
			VERIFY(csID.LoadString(IDS_STRING_ENTRY));
			VERIFY(csName.LoadString(IDS_STRING_NAME));
			break;
		default:
			break;
	}


	m_wndListParams.InsertColumn(0, csID, LVCFMT_LEFT, 80, 0);
	m_wndListParams.InsertColumn(1, csName, LVCFMT_LEFT, vWidth - 80, 0);

	int idx = 0;
	for (const auto& info : m_paramsList)
	{
		auto id = GetParamId(info);
		if (id.empty())
		{
			id = std::to_wstring(idx);
		}
		m_wndListParams.InsertItem(idx, id.c_str(), 0);
		m_wndListParams.SetItemText(idx, 1, GetParamName(info).c_str());
		idx++;
	}

	m_wndAdd.EnableWindow(!m_readonly && !m_fixed);
	m_wndRemove.EnableWindow(FALSE);
	m_wndCopy.EnableWindow(FALSE);
	m_wndUp.EnableWindow(FALSE);
	m_wndDown.EnableWindow(FALSE);

	GetDlgItem(IDOK)->EnableWindow(!m_readonly);

	return TRUE;  // return TRUE unless you set the focus to a control
	// EXCEPTION: OCX Property Pages should return FALSE
}

void CFillParamsInfoDlg::OnGetMinMaxInfo(MINMAXINFO FAR* lpMMI)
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

void CFillParamsInfoDlg::OnNMDblclkListInfo(NMHDR*, LRESULT* pResult)
{
	//LPNMITEMACTIVATE pNMItemActivate = reinterpret_cast<LPNMITEMACTIVATE>(pNMHDR);

	*pResult = 0;

	DWORD pos = GetMessagePos();
	CPoint pt(LOWORD(pos), HIWORD(pos));
	ScreenToClient(&pt);

	CRect rect;
	m_wndListParams.GetWindowRect(&rect);
	ScreenToClient(&rect);

	pt.x -= rect.left;
	pt.y -= rect.top;

	int col = 0;
	m_wndListParams.GetRowFromPoint(pt, &col);
	if (!m_isFirstColEditable && col == 0)
		return;

	m_wndListParams.OnLButtonDown(MK_LBUTTON, pt);
}

LRESULT CFillParamsInfoDlg::OnNotifyEndEdit(WPARAM, LPARAM lParam)
{
	// Get the changed field text via the callback
	auto* dispinfo = reinterpret_cast<NMLVDISPINFO*>(lParam);
	if (m_readonly)
		return 1;

	if (m_type != DynamicParamsType::enManifest && dispinfo->item.pszText[0] == '\0')
		return 1;

	m_wndListParams.SetItemText(dispinfo->item.iItem, dispinfo->item.iSubItem, dispinfo->item.pszText);

	return 0;
}

void CFillParamsInfoDlg::OnBnClickedButtonAdd()
{
	int cnt = m_wndListParams.GetItemCount();
	variantInfo param;
	switch (m_type)
	{
		using enum DynamicParamsType;
		case enServers:
		case enDevices:
		case enQuality:
		case enProfiles:
		case enFiles:
		case enDomains:
			param = DynamicParamsInfo(std::to_string(cnt), std::format("name{:d}", cnt));
			break;
		case enPlaylistTV:
		case enPlaylistVOD:
			param = PlaylistTemplateInfo(std::format("name{:d}", cnt));
			break;
		default:
			break;
	}
	m_paramsList.emplace_back(param);
	m_wndListParams.InsertItem(cnt, std::to_wstring(cnt).c_str(), 0);
	m_wndListParams.SetItemText(cnt, 1, GetParamName(param).c_str());
}

void CFillParamsInfoDlg::OnBnClickedButtonRemove()
{
	POSITION pos = m_wndListParams.GetFirstSelectedItemPosition();
	if (pos != nullptr)
	{
		int idx = m_wndListParams.GetNextSelectedItem(pos);
		m_paramsList.erase(m_paramsList.begin() + idx);
		m_wndListParams.DeleteItem(idx);
	}

	// first column of the links is a name entered by user
	if (m_type == DynamicParamsType::enEpgLinks || m_type == DynamicParamsType::enLinks) return;

	int cnt = m_wndListParams.GetItemCount();
	for (int i = 0; i < cnt; i++)
	{
		m_wndListParams.SetItemText(i, 0, std::to_wstring(i).c_str());
	}
}

void CFillParamsInfoDlg::OnBnClickedButtonCopy()
{
	POSITION pos = m_wndListParams.GetFirstSelectedItemPosition();
	if (pos != nullptr)
	{
		auto cnt = (int)m_wndListParams.GetItemCount();
		auto selected = m_wndListParams.GetNextSelectedItem(pos);
		auto item = m_paramsList[selected];
		m_paramsList.emplace_back(item);

		m_wndListParams.InsertItem(cnt, std::to_wstring(cnt).c_str(), 0);
		m_wndListParams.SetItemText(cnt, 1, GetParamName(item).c_str());
	}
}

void CFillParamsInfoDlg::MoveItem(int offset)
{
	const int idx = m_wndListParams.GetNextItem(-1, LVNI_SELECTED);
	const int new_idx = idx + offset;
	if (idx < 0 || new_idx < 0 || new_idx >= m_wndListParams.GetItemCount()) return;

	// edited text is stored only in the list control until OK is pressed
	for (int col = 0; col < 2; ++col)
	{
		const CString text = m_wndListParams.GetItemText(idx, col);
		const CString new_text = m_wndListParams.GetItemText(new_idx, col);
		m_wndListParams.SetItemText(idx, col, new_text);
		m_wndListParams.SetItemText(new_idx, col, text);
	}
	std::swap(m_paramsList[idx], m_paramsList[new_idx]);

	m_wndListParams.SetItemState(idx, 0, LVIS_SELECTED | LVIS_FOCUSED);
	m_wndListParams.SetItemState(new_idx, LVIS_SELECTED | LVIS_FOCUSED, LVIS_SELECTED | LVIS_FOCUSED);
	m_wndListParams.EnsureVisible(new_idx, FALSE);
}

void CFillParamsInfoDlg::OnBnClickedButtonUp()
{
	MoveItem(-1);
}

void CFillParamsInfoDlg::OnBnClickedButtonDown()
{
	MoveItem(1);
}

void CFillParamsInfoDlg::OnBnClickedButtonFromPlaylist()
{
	for (const auto& url : m_plugin->get_internal_epg_urls())
	{
		if (std::find_if(m_paramsList.begin(), m_paramsList.end(), [url, this](const variantInfo& item)
						 {
							 return boost::algorithm::iequals(GetParamName(item), url.get_name());
						 }) == m_paramsList.end())
		{
			int cnt = m_wndListParams.GetItemCount();
			variantInfo param = DynamicParamsInfo(std::to_wstring(cnt), url.get_name());

			const auto& it = m_paramsList.emplace_back(param);
			m_wndListParams.InsertItem(cnt, GetParamId(it).c_str(), 0);
			m_wndListParams.SetItemText(cnt, 1, GetParamName(it).c_str());
		}
	}
}

void CFillParamsInfoDlg::OnLvnItemchangedListInfo(NMHDR* pNMHDR, LRESULT* pResult)
{
	auto pNMLV = reinterpret_cast<LPNMLISTVIEW>(pNMHDR);
	if ((pNMLV->uChanged & LVIF_STATE))
	{
		BOOL enable = (!m_readonly && pNMLV->uNewState & LVIS_SELECTED);
		m_wndRemove.EnableWindow(enable && !m_fixed);
		m_wndCopy.EnableWindow(enable && !m_fixed);
		m_wndUp.EnableWindow(enable && pNMLV->iItem > 0);
		m_wndDown.EnableWindow(enable && pNMLV->iItem + 1 < m_wndListParams.GetItemCount());
	}

	*pResult = 0;
}

void CFillParamsInfoDlg::OnOK()
{
	int cnt = m_wndListParams.GetItemCount();
	for (int i = 0; i < cnt; i++)
	{
		auto& info = m_paramsList[i];

		const auto& id = m_wndListParams.GetItemText(i, 0);
		const auto& name = m_wndListParams.GetItemText(i, 1);

		std::visit(get_id_overload{
			[id](DynamicParamsInfo& t) { t.set_id(id.GetString()); },
			[id](PlaylistTemplateInfo&) {}
				   }, info);

		std::visit([name](auto& t) { t.set_name(name.GetString()); }, info);
	}

	__super::OnOK();
}

BOOL CFillParamsInfoDlg::DestroyWindow()
{
	SaveWindowPos(GetSafeHwnd(), REG_FILL_INFO_WINDOW_POS);

	return __super::DestroyWindow();
}

std::wstring CFillParamsInfoDlg::GetParamId(const variantInfo& info)
{
	return std::visit(get_id_overload{
						[](const DynamicParamsInfo& t) { return t.get_id(); },
						[](const PlaylistTemplateInfo& t) { return t.get_id(); }
					  }, info);
}

std::wstring CFillParamsInfoDlg::GetParamName(const variantInfo& info)
{
	return std::visit([](const auto& t) { return t.get_name(); }, info);
}
