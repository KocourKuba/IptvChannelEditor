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
#include "uri_stream.h"
#include "ListCtrlEx.h"
#include "base_plugin.h"

#define WM_EPG_IMAGE_LOADED (WM_USER + 302)

/// <summary>
/// EPG received from the tested source
/// </summary>
struct EpgListData
{
	std::wstring url;
	EpgStorageItem epg;
};

// Data object handling class
class CEpgListDlg : public CDialogEx
{
	DECLARE_DYNAMIC(CEpgListDlg)

public:
	CEpgListDlg(CWnd* pParent = nullptr);   // standard constructor
	virtual ~CEpgListDlg() = default;

	CEpgListDlg(const CEpgListDlg&) = delete;
	CEpgListDlg(CEpgListDlg&&) = delete;
	CEpgListDlg& operator=(const CEpgListDlg&) = delete;
	CEpgListDlg& operator=(CEpgListDlg&&) = delete;

	// Dialog Data
#ifdef AFX_DESIGN_TIME
	enum { IDD = IDD_DIALOG_EPG_LIST };
#endif

protected:
	BOOL OnInitDialog() override;

	void FillList(const COleDateTime& now);
	void LoadEpgImage(const std::wstring& url);
	void ShowEpgImage(const std::shared_ptr<CImage>& image);

	void DoDataExchange(CDataExchange* pDX) override;    // DDX/DDV support
	BOOL DestroyWindow() override;


	DECLARE_MESSAGE_MAP()

	afx_msg void OnGetMinMaxInfo(MINMAXINFO FAR* lpMMI);
	afx_msg void OnItemchangedList(NMHDR* pNMHDR, LRESULT* pResult);
	afx_msg void OnDtnDatetimechangeDatetimepicker(NMHDR* pNMHDR, LRESULT* pResult);
	afx_msg void OnNMDblclkListEpg(NMHDR* pNMHDR, LRESULT* pResult);
	afx_msg void OnBnClickedButtonJson();
	afx_msg LRESULT OnEpgImageLoaded(WPARAM wParam, LPARAM lParam);

public:
	TemplateParams m_params;
	uri_stream* m_info = nullptr;

	// plugin of the main window is used if it is not set
	std::shared_ptr<base_plugin> m_plugin;
	// returns EPG of the tested source for the day. EPG of the main window is used if it is not set
	std::function<EpgListData(time_t)> m_load_epg;
	// show received json of the tested source
	std::function<void()> m_show_json;
	// time selected on open, 0 - now
	time_t m_start_time = 0;
	// test without channel, archive link can't be made
	bool m_use_archive = true;

protected:
	CListCtrlEx m_wndEpgList;
	CRichEditCtrl m_wndEpg;
	CDateTimeCtrl m_day;
	CStatic m_wndEpgImage;

	CString m_csEpgUrl;
	CString m_csArchiveUrl;

	// copy of the channel EPG. Parent cache can be replaced by worker threads at any time
	EpgStorageItem m_epgChannelMap;
	std::map<int, std::pair<time_t, time_t>> m_idx_map;

	// loaded program images, nullptr if image can't be loaded
	std::map<std::wstring, std::shared_ptr<CImage>> m_imageCache;
	std::wstring m_pendingImage;
};
