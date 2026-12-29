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

// pch.h: This is a precompiled header file.
// Files listed below are compiled only once, improving build performance for future builds.
// This also affects IntelliSense performance, including code completion and many code browsing features.
// However, files listed here are ALL re-compiled if any one of them is updated between builds.
// Do not add files here that you will be updating frequently as this negates the performance advantage.

#ifndef PCH_H
#define PCH_H

//#include "vld.h"

// add headers that you want to pre-compile here
#include <string>
#include <vector>
#include <array>
#include <map>
#include <set>
#include <sstream>
#include <format>
#include <fstream>
#include <filesystem>

#include <boost/regex.hpp>

#include "framework.h"
#include <rapidxml/rapidxml_utils.hpp>
#include <rapidxml/rapidxml_print.hpp>

#include "UtilsLib\Logger.h"
#include "UtilsLib\rapidxml_value.hpp"

#include "Version.h"

#define WM_UPDATE_PROGRESS (WM_USER + 301)
#define WM_END_LOAD_PLAYLIST (WM_UPDATE_PROGRESS + 1)
#define WM_END_LOAD_JSON_PLAYLIST (WM_END_LOAD_PLAYLIST + 1)
#define WM_UPDATE_PROGRESS_STREAM (WM_END_LOAD_JSON_PLAYLIST + 1)
#define WM_END_GET_STREAM_INFO (WM_UPDATE_PROGRESS_STREAM + 1)
#define WM_NOTIFY_END_EDIT (WM_END_GET_STREAM_INFO + 1)
#define WM_SWITCH_PLUGIN (WM_NOTIFY_END_EDIT + 1)
#define WM_ON_EXIT (WM_SWITCH_PLUGIN + 1)
#define WM_LOAD_CHANNEL_IMAGE (WM_ON_EXIT + 1)
#define WM_LOAD_PLAYLIST_IMAGE (WM_LOAD_CHANNEL_IMAGE + 1)
#define WM_CUSTOM_MFC_BROWSE (WM_LOAD_PLAYLIST_IMAGE + 1)
#define WM_FILL_CHANNELS_TREE (WM_CUSTOM_MFC_BROWSE + 1)
#define WM_PARSE_XMLTV_SOURCE (WM_FILL_CHANNELS_TREE + 1)

#define ON_WM_CUSTOM_MFC_BROWSE(id, memberFxn) ON_CONTROL(WM_CUSTOM_MFC_BROWSE, id, memberFxn)

#define SIMPLE_PROGRESS 0
#define STREAM_PROGRESS 1



using namespace std::chrono_literals;

#endif //PCH_H
