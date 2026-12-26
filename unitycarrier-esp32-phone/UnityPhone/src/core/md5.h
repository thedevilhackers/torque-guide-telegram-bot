// MD5 (RFC 1321), used only for SIP digest authentication (RFC 2617).
#pragma once
#include <string>

std::string md5_hex(const std::string& data);
