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
#include "inet_utils.h"
#include <winhttp.h>
#include <unordered_map>
#include <filesystem>
#include <fstream>
#include <future>
#include "Logger.h"
#include "xxhash.hpp"
#include "utils.h"

#pragma comment(lib, "Winhttp.lib")

#define MAX_URL_LENGTH 210

namespace utils
{

std::string encodeURIComponent(const std::string& value)
{
	std::ostringstream escaped;
	escaped.fill('0');
	escaped << std::hex;

	for (char c : value) {
		// Keep alphanumeric and other accepted characters intact
		// cast: negative char (utf-8 byte) is undefined behavior for isalnum
		if (std::isalnum(static_cast<unsigned char>(c)) ||c == '-' || c == '_' || c == '.' || c == '~') {
			escaped << c;
			continue;
		}

		// Any other characters are percent-encoded
		escaped << std::uppercase;
		escaped << '%' << std::setw(2) << static_cast<int>((static_cast<unsigned char>(c)));
		escaped << std::nouppercase;
	}

	return escaped.str();
}

bool CrackUrl(const std::wstring& url, CrackedUrl* st /*= nullptr*/)
{
	URL_COMPONENTS urlComp{};
	SecureZeroMemory(&urlComp, sizeof(urlComp));
	urlComp.dwStructSize = sizeof(urlComp);

	// Set required component lengths to non-zero so that they are cracked.
	urlComp.dwSchemeLength = (DWORD)-1;
	urlComp.dwUserNameLength = (DWORD)-1;
	urlComp.dwPasswordLength = (DWORD)-1;
	urlComp.dwHostNameLength = (DWORD)-1;
	urlComp.dwUrlPathLength = (DWORD)-1;
	urlComp.dwExtraInfoLength = (DWORD)-1;

	if (!WinHttpCrackUrl(url.c_str(), static_cast<DWORD>(url.size()), 0, &urlComp))
	{
		return false;
	}

	if (st != nullptr)
	{
		if (urlComp.dwSchemeLength)
			st->scheme.assign(urlComp.lpszScheme, urlComp.dwSchemeLength);
		if (urlComp.dwUserNameLength)
			st->user.assign(urlComp.lpszUserName, urlComp.dwUserNameLength);
		if (urlComp.dwPasswordLength)
			st->password.assign(urlComp.lpszPassword, urlComp.dwPasswordLength);
		if (urlComp.dwHostNameLength)
			st->host.assign(urlComp.lpszHostName, urlComp.dwHostNameLength);
		if (urlComp.dwUrlPathLength)
			st->path.assign(urlComp.lpszUrlPath, urlComp.dwUrlPathLength);
		if (urlComp.dwExtraInfoLength)
			st->extra_info.assign(urlComp.lpszExtraInfo, urlComp.dwExtraInfoLength);

		st->port = urlComp.nPort;
		st->nScheme = urlComp.nScheme;
	}

	return true;
}


bool DownloadFile(http_request& request)
{
	request.error_message.clear();
	request.status_code = 0;
	if (request.url.empty())
	{
		return false;
	}

	std::wstring hash_str = request.url;
	if (!request.post_data.empty())
	{
		hash_str += utf8_to_utf16(request.post_data);
	}

	LOG_PROTOCOL(std::format(L"Download url: {:s}", request.url));

	const auto& cache_file = GetCachedPath(hash_str);
	if (!CheckIsCacheExpired(cache_file, request.cache_ttl))
	{
		std::ifstream in_file(cache_file.c_str(), std::ifstream::binary);
		if (in_file.good())
		{
			std::stringstream body;
			body << in_file.rdbuf();
			in_file.close();
			size_t data_size = body.rdbuf()->_Get_buffer_view()._Size;
			LOG_PROTOCOL(std::format(L"loaded: {:d} bytes from cache {:s}", data_size, cache_file.c_str()));
			if (data_size != 0)
			{
				body.seekg(0);
				std::swap(request.body, body);
				return true;
			}
		}
	}
	else if (std::filesystem::exists(cache_file))
	{
		LOG_PROTOCOL("Cache expired. Download again.");
	}

	do
	{
		CrackedUrl cracked;
		if (!utils::CrackUrl(request.url, &cracked))
		{
			request.error_message += L"Error: Failed to parse url";
			LOG_PROTOCOL(request.error_message);
			break;
		}

		// Use WinHttpOpen to obtain a session handle.
		LOG_PROTOCOL(std::format(L"UserAgent: {}", request.user_agent));
		auto hSession = WinHttpOpen(request.user_agent.c_str(),
									WINHTTP_ACCESS_TYPE_DEFAULT_PROXY,
									WINHTTP_NO_PROXY_NAME,
									WINHTTP_NO_PROXY_BYPASS, 0);
		if (!hSession)
		{
			request.error_message = L"Error: Failed to open connection";
			LOG_PROTOCOL(request.error_message);
			break;
		}
		defer[&]{ WinHttpCloseHandle(hSession); };

		WinHttpSetTimeouts(hSession, 0, request.timeouts.connect_timeout * 1000, 10000, request.timeouts.download_timeout * 1000);

		// Specify an HTTP server.
		auto hConnect = WinHttpConnect(hSession, cracked.host.c_str(), cracked.port, 0);
		if (!hConnect)
		{
			request.error_message = L"Error: Failed to connect";
			LOG_PROTOCOL(request.error_message);
			break;
		}
		defer[&]{ WinHttpCloseHandle(hConnect); };

		const auto& verb = request.verb_post ? L"POST" : L"GET";
		LOG_PROTOCOL(std::format(L"Verb: {}", verb));
		// no WINHTTP_FLAG_ESCAPE_PERCENT: it turns '%' of already encoded query values into '%25'
		// (TorrentTV auth gets username=a%2540b and answers 'noparam'). Default mode still escapes
		// unsafe characters (spaces, non-ASCII) but keeps existing %XX sequences
		DWORD dwFlags = WINHTTP_FLAG_BYPASS_PROXY_CACHE;
		if (cracked.nScheme == 2) /*INTERNET_SCHEME_HTTPS*/
			dwFlags |= 0x00800000; // INTERNET_FLAG_SECURE
		// Create an HTTP request handle.
		LPCWSTR acceptTypes[] = { L"*/*", nullptr };
		auto hRequest = WinHttpOpenRequest(hConnect,
										   verb,
										   (cracked.path + cracked.extra_info).c_str(),
										   nullptr,
										   WINHTTP_NO_REFERER,
										   acceptTypes,
										   dwFlags);

		if (!hRequest)
		{
			request.error_message = L"Error: Failed to open request";
			LOG_PROTOCOL(request.error_message);
			break;
		}
		defer[&]{ WinHttpCloseHandle(hRequest); };

		std::wstring all_headers;
		if (!request.request_headers.empty())
		{
			LOG_PROTOCOL(L"Request headers:");
			for (const auto& hdr : request.request_headers)
			{
				LOG_PROTOCOL(hdr);
				request.response_headers.emplace_back(hdr);
				all_headers += utils::utf8_to_utf16(hdr) + L"\n";
			}
			LOG_PROTOCOL(L"------");
		}

		DWORD options = SECURITY_FLAG_IGNORE_ALL_CERT_ERRORS;
		WinHttpSetOption(hRequest, WINHTTP_OPTION_SECURITY_FLAGS, &options, sizeof(DWORD));

		// Send a request.
		bool bResults = false;
		bool bRepeat = false;
		bool bSaveBadCache = false;
		bool bAuthSent = false;
		DWORD dwToDownload = 0;
		for (;;)
		{
			if (request.stop_token.stop_requested())
			{
				bResults = false;
				LOG_PROTOCOL("Download abort requested");
				break;
			}

			DWORD post_size = request.post_data.empty() ? 0 : static_cast<DWORD>(request.post_data.length());
			if (!WinHttpSendRequest(hRequest,
									all_headers.empty() ? WINHTTP_NO_ADDITIONAL_HEADERS : all_headers.c_str(),
									static_cast<DWORD>(all_headers.size()),
									request.post_data.empty() ? WINHTTP_NO_REQUEST_DATA : reinterpret_cast<void*>(request.post_data.data()),
									post_size,
									post_size,
									0))
			{
				request.error_message = L"Error: Failed to send request";
				LOG_PROTOCOL(request.error_message);
				break;
			}


			// End the request.
			if (!WinHttpReceiveResponse(hRequest, nullptr))
			{
				request.error_message = std::format(L"Error: Failed to receive response: error code {:d}", GetLastError());
				LOG_PROTOCOL(request.error_message);
				break;
			}


			DWORD dwStatusCode = 0;
			DWORD dwSize = sizeof(dwStatusCode);

			if (!WinHttpQueryHeaders(hRequest,
									 WINHTTP_QUERY_STATUS_CODE | WINHTTP_QUERY_FLAG_NUMBER,
									 WINHTTP_HEADER_NAME_BY_INDEX,
									 &dwStatusCode, &dwSize, WINHTTP_NO_HEADER_INDEX))
			{
				request.error_message = std::format(L"Error: Failed to query headers: error code {:d}", GetLastError());
				LOG_PROTOCOL(request.error_message);
				break;
			}

			request.status_code = static_cast<int>(dwStatusCode);

			dwSize = 0;
			BOOL bRes = WinHttpQueryHeaders(hRequest,
											WINHTTP_QUERY_RAW_HEADERS_CRLF,
											WINHTTP_HEADER_NAME_BY_INDEX,
											nullptr, &dwSize, WINHTTP_NO_HEADER_INDEX);

			if (GetLastError() == ERROR_INSUFFICIENT_BUFFER)
			{
				std::wstring buffer;
				buffer.resize(dwSize / sizeof(wchar_t));
				// Allocate buffer for headers
				// Retrieve the headers
				if (WinHttpQueryHeaders(hRequest,
										WINHTTP_QUERY_RAW_HEADERS_CRLF,
										WINHTTP_HEADER_NAME_BY_INDEX,
										buffer.data(), &dwSize,
										WINHTTP_NO_HEADER_INDEX))
				{
					auto headers = utils::string_split(buffer, L'\n');
					if (!headers.empty())
					{
						LOG_PROTOCOL(L"Response headers:");
						for (auto& line : headers)
						{
							const auto& clean_line = utils::string_trim(line, L" \r");
							if (clean_line.empty() || clean_line[0] == '\0') continue;
							LOG_PROTOCOL(clean_line);

							if (_wcsnicmp(clean_line.c_str(), L"Content-Length:", 15) == 0)
							{
								auto hdrVal = clean_line.substr(15);
								dwToDownload = std::stol(utils::string_trim(hdrVal));
							}
						}
						LOG_PROTOCOL(L"------");
					}
				}
			}
			else if (!bRes)
			{
				request.error_message = std::format(L"Error: Failed to query headers: error code {:d}", GetLastError());
				LOG_PROTOCOL(request.error_message);
				break;
			}

			switch (dwStatusCode)
			{
				case 401:
				{
					if (bAuthSent)
					{
						// credentials already sent and rejected, do not retry endlessly
						request.error_message = std::format(L"Response: {:d}", dwStatusCode);
						LOG_PROTOCOL(request.error_message);
						bResults = false;
						bRepeat = false;
						break;
					}

					DWORD dwSupportedSchemes = 0;
					DWORD dwFirstScheme = 0;
					DWORD dwAuthTarget = 0;

					if (!WinHttpQueryAuthSchemes(hRequest, &dwSupportedSchemes, &dwFirstScheme, &dwAuthTarget))
					{
						request.error_message = L"Error: Failed to query authentication schemes";
						break;
					}

					//This default implementation will allow any authentication scheme support
					//and will pick in order of "decreasing strength"
					DWORD dwAuthScheme = 0;

					if (dwSupportedSchemes & WINHTTP_AUTH_SCHEME_NEGOTIATE)
						dwAuthScheme = WINHTTP_AUTH_SCHEME_NEGOTIATE;
					else if (dwSupportedSchemes & WINHTTP_AUTH_SCHEME_NTLM)
						dwAuthScheme = WINHTTP_AUTH_SCHEME_NTLM;
					else if (dwSupportedSchemes & WINHTTP_AUTH_SCHEME_PASSPORT)
						dwAuthScheme = WINHTTP_AUTH_SCHEME_PASSPORT;
					else if (dwSupportedSchemes & WINHTTP_AUTH_SCHEME_DIGEST)
						dwAuthScheme = WINHTTP_AUTH_SCHEME_DIGEST;
					else if (dwSupportedSchemes & WINHTTP_AUTH_SCHEME_BASIC)
						dwAuthScheme = WINHTTP_AUTH_SCHEME_BASIC;

					if (!WinHttpSetCredentials(hRequest,
												WINHTTP_AUTH_TARGET_SERVER,
												dwAuthScheme,
												cracked.user.empty() ? nullptr : cracked.user.c_str(),
												cracked.password.c_str(),
												nullptr))
					{
						request.error_message = std::format(L"Error: Failed to set credentials: error code {:d}", GetLastError());
						LOG_PROTOCOL(request.error_message);
						break;
					}

					bAuthSent = true;
					bResults = true;
					bRepeat = true;
					break;
				}

				case 200:
				case 201:
				{
					request.max_redirect = 5;
					bResults = true;
					bRepeat = false;
					break;
				}

				case 301:
				case 302:
				{
					--request.max_redirect;
					if (request.max_redirect <= 0)
					{
						LOG_PROTOCOL("Max redirect reached...");
						return false;
					}

					LOG_PROTOCOL(std::format(L"Response: {:d}", dwStatusCode));
					DWORD dwBuffer = 0;
					WinHttpQueryHeaders(hRequest, WINHTTP_QUERY_RAW_HEADERS_CRLF, nullptr, nullptr, &dwBuffer, nullptr);
					std::wstring chData;
					chData.resize(dwBuffer / 2);
					wchar_t* chBuf = &chData[0];
					WinHttpQueryHeaders(hRequest, WINHTTP_QUERY_RAW_HEADERS_CRLF, nullptr, chBuf, &dwBuffer, nullptr);
					const auto& lines = utils::regex_split(chData, L"\r\n");
					boost::wregex re(LR"(^Location:\s(.+)$)");
					boost::wsmatch m;
					for (const auto& line : lines)
					{
						if (boost::regex_match(line, m, re))
						{
							request.url = m[1].str();
							LOG_PROTOCOL(std::format(L"Follow redirect: {:s}", request.url));
							return DownloadFile(request);
						}
					}
					break;
				}

				case 304:
					request.error_message = std::format(L"Response: {:d}", dwStatusCode);
					bResults = false;
					bRepeat = false;
					bSaveBadCache = true;
					break;

				default:
					request.error_message = std::format(L"Response: {:d}", dwStatusCode);
					LOG_PROTOCOL(request.error_message);
					break;
			}

			if (!bResults || !bRepeat) break;
		}

		progress_info info;

		if (dwToDownload && request.progress_callback != nullptr)
		{
			info.maxPos = dwToDownload / 1024;
			request.progress_callback(info);
			info.type = ProgressType::Progress;
		}
		else
		{
			request.progress_callback = nullptr;
		}

		std::stringstream body;
		DWORD dwDownloaded = 0;
		int prev = 0;
		for (;;)
		{
			if (request.stop_token.stop_requested())
			{
				bResults = false;
				break;
			}

			// Check for available data.
			DWORD dwSize = 0;
			if (!WinHttpQueryDataAvailable(hRequest, &dwSize))
			{
				request.error_message += std::format(L"\nError: WinHttpQueryDataAvailable error code {:d}", GetLastError());
				bResults = false;
				LOG_PROTOCOL(request.error_message);
				break;
			}

			// Allocate space for the buffer.
			if (!dwSize) break;
			std::vector<unsigned char> chunk(dwSize);

			DWORD dwChunkSize = 0;
			if (WinHttpReadData(hRequest, chunk.data(), dwSize, &dwChunkSize))
			{
				body.write(reinterpret_cast<const char*>(chunk.data()), dwChunkSize);
				dwDownloaded += dwChunkSize;
				int percent = MulDiv(dwDownloaded, 100, dwToDownload);
				if (request.progress_callback && percent != prev && !request.stop_token.stop_requested())
				{
					prev = percent;
					info.curPos = info.value = dwDownloaded / 1024;
					request.progress_callback(info);
				}
			}
			else
			{
				request.error_message = std::format(L"\nError: WinHttpReadData error code {:d}", GetLastError());
				bResults = false;
				LOG_PROTOCOL(request.error_message);
				break;
			}
		}

		if (request.progress_callback && !request.stop_token.stop_requested())
		{
			info.type = ProgressType::Finalizing,
			request.progress_callback(info);
		}

		if (!bResults)
		{
			request.error_message += std::format(L"\nError code: {:d}", GetLastError());
			LOG_PROTOCOL(request.error_message);
			if (!body.fail() && body.view().size())
			{
				body.seekg(0);
				LOG_PROTOCOL(std::format("\n{}", body.str()));
			}
			break;
		}

		if (request.cache_ttl.count() > 0 && !body.fail() && !body.view().empty() || bSaveBadCache)
		{
			std::ofstream out_stream(cache_file, std::ofstream::binary);
			body.seekg(0);
			out_stream << body.rdbuf();
			LOG_PROTOCOL(std::format(L"Save to cache for {:d} seconds: {:s}", request.cache_ttl.count(), cache_file.c_str()));
		}

		bool res = body.tellp() != std::streampos(0);
		if (!res)
		{
			if (request.error_message.empty())
			{
				request.error_message = L"Error: Empty response";
				LOG_PROTOCOL(request.error_message);
			}
			break;
		}

		body.seekg(0);
		std::swap(request.body, body);
		return true;
	} while (false);

#ifdef _DEBUG
	if (!request.error_message.empty())
	{
		request.error_message = request.url + L"\n" + request.error_message;
		LOG_PROTOCOL(request.error_message);
	}
#endif // _DEBUG

	return false;
}

std::future<bool> AsyncDownloadFile(http_request& request)
{
	return std::async(std::launch::async, [&request]() {
		return DownloadFile(request);
	});
}


std::filesystem::path GetCachedPath(const std::wstring& url)
{
	return GetCacheDir() / std::format(L"{:08x}", xxh::xxhash<32>(url));
}

std::filesystem::path GetCacheDir()
{
	std::filesystem::path dir = std::filesystem::temp_directory_path().append(L"iptv_cache");
	std::error_code err;
	std::filesystem::create_directories(dir, err);
	return dir;
}

void ClearCache()
{
	std::error_code err;
	std::filesystem::remove_all(GetCacheDir(), err);
}

void ClearCachedUrl(const std::wstring& url)
{
	const auto& cache_file = GetCachedPath(url);
	if (std::filesystem::exists(cache_file))
	{
		std::error_code err;
		std::filesystem::remove(cache_file, err);
	}
}

bool CheckIsCacheExpired(const std::wstring& cache_file, const std::chrono::seconds& cache_ttl)
{
	if (cache_ttl != std::chrono::seconds::zero() && std::filesystem::exists(cache_file) && std::filesystem::file_size(cache_file) != 0)
	{
		auto diff = std::chrono::duration_cast<std::chrono::seconds>(std::filesystem::file_time_type::clock::now() - std::filesystem::last_write_time(cache_file));
		LOG_PROTOCOL(std::format(L"ttl: {:d} hours {:d} minutes {:d} seconds",
				 std::chrono::duration_cast<std::chrono::hours>(diff).count(),
				 std::chrono::duration_cast<std::chrono::minutes>(diff).count() % 60,
				 diff.count() % 60));
		return (diff > cache_ttl);
	}

	return true;
}

std::string entityDecrypt(const std::string& text)
{
	std::unordered_map<std::string, std::string> convert(
		{
			{ "&quot;",  "\"" },
			{ "&apos;",  "'"  },
			{ "&#39;",   "'"  },
			{ "&amp;",   "&"  },
			{ "&gt;",    ">"  },
			{ "&lt;",    "<"  },
			{ "&frasl;", "/"  },
			{ "<br>",   "\n" },
		});

	std::string res;
	for (size_t i = 0; i < text.size(); ++i)
	{
		bool flag = false;
		for (const auto& [key, value] : convert)
		{
			if ((i + key.size() - 1 < text.size()) && (text.substr(i, key.size()) == key))
			{
				res += value;
				i += key.size() - 1;
				flag = true;
				break;
			}
		}

		if (!flag)
		{
			res += text[i];
		}
	}
	return res;
}

//////////////////////////////////////////////////////////////////////////

bool CBase64Coder::Encode(const unsigned char* pData, int nSize, unsigned long dwFlags /*= ATL_BASE64_FLAG_NOCRLF*/)
{
	//Tidy up any heap memory we have been using
	m_buf.clear();

	//Calculate and allocate the buffer to store the encoded data
	m_nSize = Base64EncodeGetRequiredLength(nSize, dwFlags) + 1; //We allocate an extra byte so that we can null terminate the result
	m_buf.resize(m_nSize);

	//Finally do the encoding
	if (!ATL::Base64Encode(pData, nSize, reinterpret_cast<char*>(m_buf.data()), &m_nSize, dwFlags)) return false;

	//Null terminate the data
	m_buf[m_nSize] = 0;

	return true;
}

bool CBase64Coder::Encode(const char* szMessage, int nSize /*= 0*/, unsigned long dwFlags /*= ATL_BASE64_FLAG_NOCRLF*/)
{
	if (!nSize)
	{
		nSize = static_cast<int>(std::strlen(szMessage));
	}

	return Encode(reinterpret_cast<const BYTE*>(szMessage), nSize, dwFlags);
}

bool CBase64Coder::Decode(const char* pData, int nSize)
{
	//Tidy up any heap memory we have been using
	m_buf.clear();

	//Calculate and allocate the buffer to store the encoded data
	m_nSize = Base64DecodeGetRequiredLength(nSize) + 1;
	m_buf.resize(m_nSize);

	//Finally do the encoding
	if (!Base64Decode(pData, nSize, m_buf.data(), &m_nSize)) return false;

	//Null terminate the data
	m_buf[m_nSize] = 0;

	return true;
}

bool CBase64Coder::Decode(const char* szMessage)
{
	return Decode(szMessage, static_cast<int>(std::strlen(szMessage)));
}

}
