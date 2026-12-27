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
#include "VodCodeDlg.h"

constexpr int CODE_LENGTH = 6;

// CVodCodeDlg dialog

IMPLEMENT_DYNAMIC(CVodCodeDlg, CDialogEx)

BEGIN_MESSAGE_MAP(CVodCodeDlg, CDialogEx)
END_MESSAGE_MAP()

CVodCodeDlg::CVodCodeDlg(CWnd* pParent /*=nullptr*/)
	: CDialogEx(IDD_DIALOG_VOD_CODE, pParent)
{
}

void CVodCodeDlg::DoDataExchange(CDataExchange* pDX)
{
	__super::DoDataExchange(pDX);

	DDX_Text(pDX, IDC_EDIT_VOD_CODE, m_code);
}

void CVodCodeDlg::OnOK()
{
	UpdateData(TRUE);

	// code can be pasted with spaces
	m_code.Remove(L' ');
	if (m_code.GetLength() != CODE_LENGTH || m_code.SpanIncluding(L"0123456789") != m_code)
	{
		AfxMessageBox(IDS_STRING_VOD_CODE_INVALID, MB_ICONERROR | MB_OK);
		return;
	}

	__super::OnOK();
}
