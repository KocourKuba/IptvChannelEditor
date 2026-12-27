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
#include <algorithm>
#include <boost/regex.hpp>
#include <locale>
#include <chrono>

namespace utils
{

static constexpr auto DUNE_PLUGIN_FILE_NAME = L"{TYPE}_mod";
static constexpr auto DUNE_UPDATE_INFO_NAME = L"update_{TYPE}_mod";
static constexpr auto ICON_TEMPLATE = L"plugin_file://icons/channels/channel_unset.png";
static constexpr auto ICON_OLD_TEMPLATE = L"plugin_file://icons/channel_unset.png";
static constexpr auto PLUGIN_SCHEME = L"plugin_file://";
static constexpr auto PLUGIN_SCHEME_A = "plugin_file://";
static constexpr auto CHANNELS_LOGO_URL = L"icons/channels/";
static constexpr auto CATEGORIES_LOGO_URL = L"icons/categories/";


static constexpr auto VERSION_INFO = "version_info";
static constexpr auto LIST_VERSION = "list_version";
static constexpr auto PORTAL_SETUP = "portal_setup";
static constexpr auto ACCESS_TOKEN = "access_key";
static constexpr auto ACCESS_DOMAIN = "access_domain";
static constexpr auto ACCESS_LOGIN = "access_login";
static constexpr auto ACCESS_PASSWORD = "access_password";
static constexpr auto PORTAL_KEY = "portal_key";

static constexpr auto TV_INFO = "tv_info";
static constexpr auto TV_CATEGORIES = "tv_categories";
static constexpr auto TV_CATEGORY = "tv_category";
static constexpr auto TV_CHANNELS = "tv_channels";
static constexpr auto TV_CHANNEL = "tv_channel";
static constexpr auto CHANNEL_ID = "channel_id";
static constexpr auto CUSTOM_URL_TYPE = "custom_url_type";
static constexpr auto CUSTOM_ARC_URL_TYPE = "custom_arc_url_type";
static constexpr auto EPG1_ID = "epg_id";
static constexpr auto EPG2_ID = "tvg_id";
static constexpr auto CAPTION = "caption";
static constexpr auto TIME_SHIFT_HOURS = "timeshift_hours";
static constexpr auto TIME_SHIFT_MINS = "timeshift_mins";
static constexpr auto NUM_PAST_EPG_DAYS = "num_past_epg_days";
static constexpr auto NUM_FUTURE_EPG_DAYS = "num_future_epg_days";
static constexpr auto TV_CATEGORY_ID = "tv_category_id";
static constexpr auto INT_ID = "int_id";
static constexpr auto STREAMING_URL = "streaming_url";
static constexpr auto CATCHUP_URL_TEMPLATE = "catchup_url_template";
static constexpr auto ID = "id";
static constexpr auto ARCHIVE = "archive";
static constexpr auto PROTECTED = "protected";
static constexpr auto DISABLED = "disabled";
static constexpr auto FAVORITE = "favorite";
static constexpr auto ICON_URL = "icon_url";
static constexpr auto SPECIAL_GROUP = "special_group";
static constexpr auto FAVORITES = "##favorites##";
static constexpr auto VOD_GROUP = "##mediateka##";
static constexpr auto ALL_GROUP = "##all_channels##";
static constexpr auto HISTORY_GROUP = "##playback_history_tv_group##";

static constexpr auto PLUGIN_MANIFEST = L"dune_plugin.xml";
static constexpr auto PLUGIN_PACKAGE = L"dune_plugin.pkg"; // firmware r22 and newer
static constexpr auto PLUGIN_LEGACY_PACKAGE = L"dune_plugin_legacy.pkg"; // firmware older than r22
static constexpr auto PICONS_PACKAGE = L"picons.pkg";
static constexpr auto PLUGIN_ROOT = L"dune_plugin\\";
static constexpr auto PLUGIN_LEGACY_ROOT = L"dune_plugin_legacy\\";
static constexpr auto PLUGINS_IMAGE_FOLDER = L"plugins_image";
static constexpr auto CHANGELOG_NAME = L"changelog.md";
static constexpr auto PLUGIN_SETTINGS = L"dune_plugin\\settings";
static constexpr auto CHANNELS_LOGO_PATH = L"icons\\channels\\";
static constexpr auto CATEGORIES_LOGO_PATH = L"icons\\categories\\";
static constexpr auto CHANNELS_LIST_PACKAGE = L"ChannelsLists.pkg";
static constexpr auto CHANNELS_LIST_PATH = L"ChannelsLists\\";

static constexpr auto UPDATES_FOLDER = L"Updates\\";
static constexpr auto UPDATE_NAME = L"update.xml";
static constexpr auto UPDATE_NAME_DEV = L"updatedev.xml";
static constexpr auto UPDATE_SERVER1 = L"http://iptv.proiptv.info/update_editor";
static constexpr auto CRASH_REPORT_SERVER = L"https://iptv.proiptv.info/upload/";
//static constexpr auto UPDATE_SERVER2 = L"http://igores.ru/sharky72";


// Yes/No question from the crash handler. The message box has its own thread,
// so the window procedures of the crashed thread are not called while it is open.
bool AskSendCrashReport(const wchar_t* text, const wchar_t* title);

// simulation of Windows GetTickCount()
std::chrono::milliseconds ChronoGetTickCount();
std::chrono::milliseconds GetTimeDiff(const std::chrono::milliseconds& startTime);
bool CheckForTimeOut(const std::chrono::milliseconds& startTime, const std::chrono::seconds& timeOut);

template <typename T> class EMSLiterals;

template <> class EMSLiterals<char>
{
public:
	static constexpr const char* crlf = "\r\n";
	static constexpr const char* whitespace = " \t";
	static constexpr const char* empty = "";
	static constexpr const char* colon = ":";
	static constexpr const char* cr = "\r";
	static constexpr const char* lf = "\n";
	static constexpr const char* space = " ";
	static constexpr const char* tab = "\t";
	static constexpr const char* quote = "\"";
	static constexpr const char* nil = "\0";
};

template <> class EMSLiterals<wchar_t>
{
public:
	static constexpr const wchar_t* crlf = L"\r\n";
	static constexpr const wchar_t* whitespace = L" \t";
	static constexpr const wchar_t* empty = L"";
	static constexpr const wchar_t* colon = L":";
	static constexpr const wchar_t* cr = L"\r";
	static constexpr const wchar_t* lf = L"\n";
	static constexpr const wchar_t* space = L" ";
	static constexpr const wchar_t* tab = L"\t";
	static constexpr const wchar_t* quote = L"\"";
	static constexpr const wchar_t* nil = L"\0";
};

inline std::string& string_tolower(std::string& s)
{
	std::transform(s.begin(), s.end(), s.begin(), [](const char c)
				   {
					   return static_cast<char>(std::tolower(c));
				   });

	return s;
}

inline std::string string_tolower_copy(const std::string& s)
{
	std::string str;
	str.reserve(s.size());
	std::ranges::transform(s, std::back_inserter(str), [](const char c)
				   {
					   return static_cast<char>(std::tolower(c));
				   });

	return str;
}

inline std::wstring& wstring_tolower(std::wstring& s)
{
	std::transform(s.begin(), s.end(), s.begin(), [](const wchar_t c)
				   {
					   return static_cast<wchar_t>(std::tolower(c));
				   });

	return s;
}

inline std::wstring& wstring_tolower_l(std::wstring& s)
{
	auto& f = std::use_facet<std::ctype<wchar_t>>(std::locale());
	f.tolower(&s[0], &s[0] + s.size());

	return s;
}

inline std::wstring wstring_tolower_l_copy(const std::wstring& s)
{
	std::wstring str(s);
	auto& f = std::use_facet<std::ctype<wchar_t>>(std::locale());
	f.tolower(&str[0], &str[0] + str.size());

	return str;
}

std::vector<std::string> regex_split(const std::string& str, const char* token = "\\s+");
std::vector<std::wstring> regex_split(const std::wstring& str, const wchar_t* token = L"\\s+");

// Regex in the configuration is stored in the PHP format: /pattern/modifiers, delimiter is escaped inside the pattern
// Convert a bare pattern (old configurations, user input) to this format, pattern in the PHP format is returned as is
std::string regex_to_php(const std::string& pattern);
// pattern without delimiters and modifiers
std::wstring regex_from_php(const std::wstring& pattern, std::wstring* modifiers = nullptr);
// throws boost::regex_error if pattern is wrong
boost::wregex make_php_regex(const std::wstring& pattern);


template<typename T>
int char_to_int(const std::basic_string<T>& str, int base = 10)
{
	int value = 0;
	try
	{
		value = std::stoul(str, nullptr, base);
	}
	catch (...)
	{
	}
	return value;
}

template<typename T>
__int64 char_to_int64(const std::basic_string<T>& str, int base = 10)
{
	__int64 value = 0;
	try
	{
		value = std::stoull(str, nullptr, base);
	}
	catch (...)
	{
	}
	return value;
}


//////////////////////////////////////////////////////////////////////////
/// <summary>left trim string</summary>
/// <typeparam name="T">char or wchar_t type</typeparam>
/// <param name="str">string to be trimmed by left side</param>
/// <param name="chars">chars that will be removed</param>
/// <returns>trimmed string</returns>
template<class T>
std::basic_string<T>& string_ltrim(std::basic_string<T>& str, const T* chr = EMSLiterals<T>::whitespace)
{
	return str.erase(0, str.find_first_not_of(chr));
}

//////////////////////////////////////////////////////////////////////////
/// <summary>left trim string_view</summary>
/// <typeparam name="T">char or wchar_t type</typeparam>
/// <param name="str">string to be trimmed by left side</param>
/// <param name="chars">chars that will be removed</param>
/// <returns>trimmed string</returns>
template<class T>
std::basic_string_view<T>& string_ltrim(std::basic_string_view<T>& str, const T* chr = EMSLiterals<T>::whitespace)
{
	if (!str.empty())
	{
		str.remove_prefix(str.find_first_not_of(chr));
	}

	return str;
}

//////////////////////////////////////////////////////////////////////////
/// <summary>right trim string</summary>
/// <typeparam name="T">char or wchar_t type</typeparam>
/// <param name="str">string to be trimmed by right side</param>
/// <param name="chars">chars that will be removed</param>
/// <returns>trimmed string</returns>
template<class T>
std::basic_string<T>& string_rtrim(std::basic_string<T>& str, const T* chr = EMSLiterals<T>::whitespace)
{
	return str.erase(str.find_last_not_of(chr) + 1);
}

//////////////////////////////////////////////////////////////////////////
/// <summary>right trim string_view</summary>
/// <typeparam name="T">char or wchar_t type</typeparam>
/// <param name="str">string to be trimmed by right side</param>
/// <param name="chars">chars that will be removed</param>
/// <returns>trimmed string</returns>
template<class T>
std::basic_string_view<T>& string_rtrim(std::basic_string_view<T>& str, const T* chr = EMSLiterals<T>::whitespace)
{
	str.remove_suffix(str.size() - str.find_last_not_of(chr) - 1);
	return str;
}

//////////////////////////////////////////////////////////////////////////
/// <summary>trim string from both sides</summary>
/// <typeparam name="T">char or wchar_t type</typeparam>
/// <param name="s">string to be trimmed by right and left side</param>
/// <param name="chars">chars that will be removed</param>
/// <returns>trimmed string</returns>
template<class T>
std::basic_string<T>& string_trim(std::basic_string<T>& s, const T* chars = EMSLiterals<T>::whitespace)
{
	return string_ltrim(string_rtrim(s, chars), chars);
}

//////////////////////////////////////////////////////////////////////////
/// <summary>trim string_view from both sides</summary>
/// <typeparam name="T">char or wchar_t type</typeparam>
/// <param name="s">string to be trimmed by right and left side</param>
/// <param name="chars">chars that will be removed</param>
/// <returns>trimmed string</returns>
template<class T>
std::basic_string_view<T>& string_trim(std::basic_string_view<T>& s, const T* chars = EMSLiterals<T>::whitespace)
{
	return string_ltrim(string_rtrim(s, chars), chars);
}

//////////////////////////////////////////////////////////////////////////
/// <summary>inplace replace for substring case insensitive</summary>
/// <param name="source">string where to search</param>
/// <param name="search">substring to search</param>
/// <param name="replace">substring to replace</param>
/// <param name="pos">position from searching will start</param>
/// <returns>how many changes performed</returns>
template<typename T>
size_t string_replace_inplace(std::basic_string<T>& source, const std::basic_string<T>& search, const std::basic_string<T>& replace, size_t pos = 0)
{
	size_t replaced = 0;
	if (!search.empty() && pos < source.size())
	{
		for (; (pos = source.find(search, pos)) != std::basic_string<T>::npos; pos += replace.size())
		{
			source.replace(pos, search.size(), replace);
			replaced++;
		}
	}

	return replaced;
}

template<typename T>
size_t string_replace_inplace(std::basic_string<T>& source, const T* search, const T* replace, size_t pos = 0)
{
	return string_replace_inplace(source, std::basic_string<T>(search), std::basic_string<T>(replace), pos);
}


//////////////////////////////////////////////////////////////////////////
/// <summary>replace for substring case insensitive</summary>
/// <param name="source">string where to search</param>
/// <param name="search">substring to search</param>
/// <param name="replace">substring to replace</param>
/// <param name="pos">position from searching will start</param>
/// <returns>replaced string</returns>
template<typename T>
std::basic_string<T> string_replace(const std::basic_string<T>& source, const std::basic_string<T>& search, const std::basic_string<T>& replace, size_t pos = 0)
{
	std::basic_string<T> replaced(source);
	string_replace_inplace(replaced, search, replace, pos);
	return replaced;
}

/// <summary>
/// Converts a UTF-16 string to a UTF-8 string.
/// </summary>
/// <param name="w">A two byte character UTF-16 string.</param>
/// <returns>A single byte character UTF-8 string.</returns>
std::string utf16_to_utf8(const std::wstring_view s);

/// <summary>
/// Converts a UTF-8 string to a UTF-16
/// </summary>
/// <param name="s">A single byte character UTF-8 string.</param>
/// <returns>A two byte character UTF-16 string.</returns>
std::wstring utf8_to_utf16(const std::string_view s);


template<typename T>
std::vector<std::basic_string<T>> string_split(const std::basic_string<T>& str, T delim = ' ')
{
	std::vector<std::basic_string<T>> v;
	std::basic_stringstream<T, std::char_traits<T>, std::allocator<T>> ss(str);
	std::basic_string<T> item;

	while (std::getline(ss, item, delim))
	{
		v.emplace_back(std::move(item));
	}
	return v;
}

template<typename CharT, typename TraitsT = std::char_traits<CharT> >
class vector_to_streambuf : public std::basic_streambuf<CharT, TraitsT>
{
public:
	vector_to_streambuf(std::vector<unsigned char>& vec)
	{
		setg((CharT*)vec.data(), (CharT*)vec.data(), (CharT*)vec.data() + vec.size());
	}
};

template <typename Ch, size_t S>
static constexpr auto any_string(const char(&literal)[S]) -> const std::array<Ch, S>
{
	std::array<Ch, S> r = {};

	for (size_t i = 0; i < S; i++)
		r[i] = literal[i];

	return r;
}

template<typename T>
static std::basic_string<T> make_text_rtf_safe(const std::basic_string<T>& text)
{
	// modify the specified text to make it safe for use in a rich-edit
	// control, by escaping special RTF characters '\', '{' and '}'

	const auto& paragraph = any_string<T>(R"({\par})");

	// remove html tag
	const auto& search = any_string<T>("<br>");
	const auto& replace = any_string<T>("\n");
	const auto& html_fixed = utils::string_replace(text,
												   std::basic_string<T>((const T*)search.data()),
												   std::basic_string<T>((const T*)replace.data()));

	std::basic_string<T> rtf;
	for (const auto ch : html_fixed)
	{
		if (ch == '\r') continue;

		if (ch == '\n')
		{
			rtf += paragraph.data();
			continue;
		}

		if (ch == '\\' || ch == '{' || ch == '}')
		{
			rtf += '\\';
		}

		rtf += ch;
	}

	return rtf;
}

template<typename T>
T get_safe_index(const std::vector<T>& v, const size_t idx)
{
	if (v.empty())
	{
		return {};
	}

	if (idx >= v.size())
	{
		return v[0];
	}

	return v[idx];
}

std::wstring& ensure_backslash(std::wstring& src);
time_t parse_xmltv_date(const char* sz_date, size_t full_len);
std::string generateRandomId(size_t length = 0);
bool is_ascii(const wchar_t* szFilename);

}

#ifndef defer

template <typename T>
struct deferrer
{
	T f;
	deferrer(T f) : f(f) {};
	deferrer(const deferrer&) = delete;
	~deferrer() { f(); }
};

#define TOKEN_CONCAT_NX(a, b) a ## b
#define TOKEN_CONCAT(a, b) TOKEN_CONCAT_NX(a, b)
#define defer deferrer TOKEN_CONCAT(__deferred, __COUNTER__) =

#endif
