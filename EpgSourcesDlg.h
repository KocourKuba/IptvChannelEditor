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

#include <afxdialogex.h>
#include "ListCtrlEx.h"
#include "MenuEdit.h"
#include "base_plugin.h"

/// <summary>
/// Data shared by all dialogs of JSON EPG sources
/// </summary>
struct EpgSourceContext
{
	std::shared_ptr<base_plugin> m_plugin;
	std::shared_ptr<Credentials> m_account;
	// current channel, used for tests
	const uri_stream* m_uri = nullptr;
	// stream type selected in the main window, used for the archive link
	StreamType m_stream_type = StreamType::enHLS;
	// returns EPG ID of the current channel for the source
	std::function<std::wstring(const EpgParameters&)> m_get_epg_id;

	/// download and parse EPG, show result
	void TestSource(CWnd* pParent, const EpgParameters& params, const uri_stream& uri, const std::wstring& epg_id, time_t for_time) const;
};

/// <summary>
/// Ordered list of JSON EPG sources
/// </summary>
class CEpgSourcesDlg : public CDialogEx, public EpgSourceContext
{
	DECLARE_DYNAMIC(CEpgSourcesDlg)

public:
	CEpgSourcesDlg(CWnd* pParent = nullptr);   // standard constructor
	virtual ~CEpgSourcesDlg() = default;

// Dialog Data
#ifdef AFX_DESIGN_TIME
	enum { IDD = IDD_DIALOG_EPG_SOURCES };
#endif

	// result
	std::vector<EpgSource> m_sources;
	std::vector<EpgParameters> m_config_params;
	bool m_config_changed = false;

protected:
	void DoDataExchange(CDataExchange* pDX) override;    // DDX/DDV support
	BOOL OnInitDialog() override;
	void OnOK() override;
	BOOL DestroyWindow() override;

	DECLARE_MESSAGE_MAP()

	afx_msg void OnGetMinMaxInfo(MINMAXINFO FAR* lpMMI);
	afx_msg void OnSize(UINT nType, int cx, int cy);
	afx_msg void OnBnClickedButtonAdd();
	afx_msg void OnBnClickedButtonEdit();
	afx_msg void OnBnClickedButtonCopy();
	afx_msg void OnBnClickedButtonRemove();
	afx_msg void OnBnClickedButtonUp();
	afx_msg void OnBnClickedButtonDown();
	afx_msg void OnBnClickedButtonTest();
	afx_msg void OnNMDblclkList(NMHDR* pNMHDR, LRESULT* pResult);
	afx_msg void OnLvnItemchangedList(NMHDR* pNMHDR, LRESULT* pResult);

private:
	void FillList(int selected);
	void AdjustColumns();
	void UpdateButtons();
	void MoveSource(int offset);
	void AddSource(EpgSourceType type, const EpgParameters& params);
	void AddOwnSource(EpgParameters params);
	int GetSelected() const;
	bool IsEditable(const EpgSource& source) const;
	bool IsNameUsed(const std::string& name) const;
	std::string MakeUniqueName(const std::string& name) const;

	CListCtrl m_wndList;

	// common for all providers
	std::vector<EpgParameters> m_own;
	// renamed own sources: old name, new name
	std::vector<std::pair<std::string, std::string>> m_renamed;
	CSize m_min_size{ 0, 0 };
};

/// <summary>
/// Parameters of JSON EPG source
/// </summary>
class CEpgSourceEditDlg : public CDialogEx, public EpgSourceContext
{
	DECLARE_DYNAMIC(CEpgSourceEditDlg)

public:
	CEpgSourceEditDlg(const EpgSourceContext& context, CWnd* pParent = nullptr);
	virtual ~CEpgSourceEditDlg() = default;

// Dialog Data
#ifdef AFX_DESIGN_TIME
	enum { IDD = IDD_DIALOG_EPG_SOURCE };
#endif

	EpgParameters m_params;
	bool m_readonly = false;
	bool m_fixed_name = false;
	// own sources, can be used as the parser preset
	std::vector<EpgParameters> m_own;
	// check that name is not used by other source
	std::function<bool(const std::string&)> m_is_name_used;

protected:
	void DoDataExchange(CDataExchange* pDX) override;    // DDX/DDV support
	BOOL OnInitDialog() override;
	BOOL PreTranslateMessage(MSG* pMsg) override;
	void OnOK() override;
	BOOL DestroyWindow() override;

	DECLARE_MESSAGE_MAP()

	afx_msg void OnGetMinMaxInfo(MINMAXINFO FAR* lpMMI);
	afx_msg void OnBnClickedButtonTest();
	afx_msg void OnCbnSelchangeComboParserPreset();

private:
	void FillParserControls();
	EpgParameters CollectParameters();

	CToolTipCtrl m_wndToolTipCtrl;
	CMenuEdit m_wndUrl;
	CMenuEdit m_wndDateFormat;
	CMenuEdit m_wndStartFormat;
	CComboBox m_wndIdSource;
	CComboBox m_wndParserPreset;
	CDateTimeCtrl m_wndDate;
	CSize m_min_size{ 0, 0 };
};

/// <summary>
/// Selection of the provider on the ProIPTV EPG server
/// </summary>
class CEpgServerDlg : public CDialogEx
{
	DECLARE_DYNAMIC(CEpgServerDlg)

public:
	CEpgServerDlg(CWnd* pParent = nullptr);
	virtual ~CEpgServerDlg() = default;

// Dialog Data
#ifdef AFX_DESIGN_TIME
	enum { IDD = IDD_DIALOG_EPG_SERVER };
#endif

	// provider selected by default
	std::wstring m_provider;
	std::wstring m_user_agent;
	// result
	EpgParameters m_params;

protected:
	void DoDataExchange(CDataExchange* pDX) override;    // DDX/DDV support
	BOOL OnInitDialog() override;
	void OnOK() override;

	DECLARE_MESSAGE_MAP()

	afx_msg void OnBnClickedButtonLoad();

private:
	std::wstring GetServer() const;

	CComboBox m_wndServer;
	CComboBox m_wndProvider;
	// parameters of the server preset
	EpgParameters m_preset;
	std::vector<std::wstring> m_servers;
};
