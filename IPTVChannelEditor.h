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

#ifndef __AFXWIN_H__
#error "include 'StdAfx.h' before including this file for PCH"
#endif

#include "7zpp\SevenZipWrapper.h"

class base_plugin;
class Credentials;

// CEdemChannelEditorApp:
// See EdemChannelEditor.cpp for the implementation of this class
//

enum class PackResult
{
	enOk,
	enFailed,
	enSkipped, // user does not want to create plugin with outdated channels lists
};

/// answers of the user stored until the end of the batch creation
struct PackBatchInfo
{
	bool yes_to_all = false;
	std::map<std::wstring, bool> answers;
	// images of the plugins that already were reported as not available
	std::set<std::wstring> missing_images;
};

class CIPTVChannelEditorApp : public CWinAppEx
{
public:
	CIPTVChannelEditorApp();

	// Overrides
public:
	BOOL InitInstance() override;

	std::wstring CheckAndCreateDirs(const std::wstring& settings, const std::wstring& default_path);

	int CheckPluginConsistency(bool isDev);

	void FillLangMap();

	PackResult PackPlugin(const std::string& plugin_type,
					bool showMessage,
					bool make_web_update = false,
					std::wstring output_path = L"",
					bool noEmbed = false,
					bool noCustom = false,
					PackBatchInfo* batch = nullptr);


	DECLARE_MESSAGE_MAP()

public:
	bool m_bDev = false;
	static std::wstring DEV_PATH;
	static std::wstring PACK_DLL_PATH;
	std::map<WORD, std::tuple<HMODULE, std::wstring>> m_LangMap;
	SevenZip::SevenZipWrapper m_archiver;
};

class CCommandLineInfoEx : public CCommandLineInfo
{
public:
	void ParseParam(LPCTSTR szParam, BOOL bFlag, BOOL bLast) override;

public:
#ifdef _DEBUG
	bool m_bDev = true;
#else
	bool m_bDev = false;
#endif // _DEBUG
	bool m_bMake = false;
	bool m_bMakeAll = false;
	bool m_bPortable = false;
	bool m_bRestoreReg = false;
	bool m_bNoEmbed = false;
	bool m_bNoCustom = false;
	bool m_bCleanupReg = false;
};

BOOL LoadImageFromUrl(const std::wstring& fullPath, CImage& image);
void SetImageControl(const CImage& image, CStatic& wnd);

// wait until done() returns true, while dispatching messages sent (SendMessage) from other threads
void WaitPumpingSentMessages(const std::function<bool()>& done);
void JoinPumpingSentMessages(std::jthread& thread);

std::wstring GetAppPath(LPCWSTR szSubFolder = nullptr, bool no_end_slash = false);
std::wstring GetDevAppPath(LPCWSTR szSubFolder = nullptr, bool no_end_slash = false);

void ConvertAccounts();

// accounts saved before 10.0 have no plugin kind, ask the user once
void AskPluginKind();

// saved config without version is incompatible, ask the user to use default config instead (once per run for each config)
// returns true if account was switched to the default config
bool AskResetConfig(base_plugin& plugin, Credentials& creds);

void SaveWindowPos(HWND hWnd, LPCTSTR name);
bool LoadPngImage(UINT id, CImage& img);
void SetButtonImage(UINT imgId, CButton& btn);
void SetButtonImage(UINT imgId, CButton* btn);
void RestoreWindowPos(HWND hWnd, LPCTSTR name);
int RequestToUpdateServer(const std::wstring& command, bool isThread = true);

std::wstring load_string_resource(unsigned int id);
std::wstring load_string_resource(unsigned int cp, unsigned int id);

template <typename ... Args>
auto load_string_resource_fmt(unsigned int id, Args&&... args)
{
	auto str = load_string_resource(id);
	return std::vformat(std::wstring_view(str), std::make_wformat_args(args...));
}

std::string load_string_resource_a(unsigned int id);
std::string load_string_resource_a(unsigned int cp, unsigned int id);

template <typename ... Args>
auto load_string_resource_fmt_a(unsigned int id, Args&&... args)
{
	auto str = load_string_resource_a(id);
	return std::vformat(std::string_view(str), std::make_format_args(args...));
}

uintmax_t calc_folder_size(const std::wstring& path);

std::wstring GetPluginTypeNameW(const std::string& plugin_type, bool bCamel = false);
std::string  GetPluginTypeNameA(const std::string& plugin_type, bool bCamel = false);

extern CIPTVChannelEditorApp theApp;
extern std::string g_szServerPath;

#define JSON_ALL_TRY try

#define JSON_STD_CATCH \
		catch (const nlohmann::json::parse_error& ex) \
		{ \
			/* parse errors are ok, because input may be random bytes*/ \
			LOG_PROTOCOL(std::format("{:s} ({:d}): parse error: {:s}", __FILE__, __LINE__, ex.what())); \
		} \
		catch (const nlohmann::json::out_of_range& ex) \
		{ \
			/* out of range errors may happen if provided sizes are excessive */ \
			LOG_PROTOCOL(std::format("{:s} ({:d}): out of range error: {:s}", __FILE__, __LINE__, ex.what())); \
		} \
		catch (const nlohmann::detail::type_error& ex) \
		{ \
			/* type error */ \
			LOG_PROTOCOL(std::format("{:s} ({:d}): type error: {:s}", __FILE__, __LINE__, ex.what())); \
		}

#define JSON_FINAL_CATCH \
		catch (...) \
		{ \
			LOG_PROTOCOL(std::format("{:s} ({:d}): unknown exception", __FILE__, __LINE__)); \
		}

#define JSON_ALL_CATCH \
		JSON_STD_CATCH \
		JSON_FINAL_CATCH
