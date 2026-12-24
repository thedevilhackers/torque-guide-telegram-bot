#include "sip_msg.h"
#include <ctype.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>

namespace {

struct ShortForm {
    const char* shortName;
    const char* longName;
};

const ShortForm kShortForms[] = {
    {"v", "Via"}, {"f", "From"}, {"t", "To"}, {"i", "Call-ID"}, {"m", "Contact"},
    {"l", "Content-Length"}, {"c", "Content-Type"}, {"k", "Supported"}, {"s", "Subject"},
};

std::string longName(const std::string& name) {
    for (const ShortForm& f : kShortForms) {
        if (sip_iequals(name, f.shortName)) return f.longName;
    }
    return name;
}

}  // namespace

std::string sip_trim(const std::string& s) {
    size_t a = 0, b = s.size();
    while (a < b && isspace((unsigned char)s[a])) a++;
    while (b > a && isspace((unsigned char)s[b - 1])) b--;
    return s.substr(a, b - a);
}

bool sip_iequals(const std::string& a, const char* b) {
    size_t n = strlen(b);
    if (a.size() != n) return false;
    for (size_t i = 0; i < n; i++) {
        if (tolower((unsigned char)a[i]) != tolower((unsigned char)b[i])) return false;
    }
    return true;
}

bool SipMessage::parse(const char* data, size_t len) {
    std::string text(data, len);
    size_t headEnd = text.find("\r\n\r\n");
    size_t sepLen = 4;
    if (headEnd == std::string::npos) {
        headEnd = text.find("\n\n");
        sepLen = 2;
        if (headEnd == std::string::npos) return false;
    }
    std::string head = text.substr(0, headEnd);
    body = text.substr(headEnd + sepLen);

    // Unfold continuation lines and split into lines.
    std::vector<std::string> lines;
    size_t pos = 0;
    while (pos <= head.size()) {
        size_t nl = head.find('\n', pos);
        std::string line = head.substr(pos, nl == std::string::npos ? std::string::npos : nl - pos);
        if (!line.empty() && line.back() == '\r') line.pop_back();
        if (!line.empty() && (line[0] == ' ' || line[0] == '\t') && !lines.empty()) {
            lines.back() += " " + sip_trim(line);
        } else {
            lines.push_back(line);
        }
        if (nl == std::string::npos) break;
        pos = nl + 1;
    }
    if (lines.empty()) return false;

    const std::string& start = lines[0];
    if (start.compare(0, 8, "SIP/2.0 ") == 0) {
        isRequest = false;
        status = atoi(start.c_str() + 8);
        size_t sp = start.find(' ', 8);
        reason = sp == std::string::npos ? "" : start.substr(sp + 1);
        if (status < 100 || status > 699) return false;
    } else {
        size_t a = start.find(' ');
        size_t b = start.rfind(' ');
        if (a == std::string::npos || b == a || start.compare(b + 1, 7, "SIP/2.0") != 0) return false;
        isRequest = true;
        method = start.substr(0, a);
        uri = start.substr(a + 1, b - a - 1);
    }
    headers.clear();
    for (size_t i = 1; i < lines.size(); i++) {
        size_t colon = lines[i].find(':');
        if (colon == std::string::npos) continue;
        headers.push_back({longName(sip_trim(lines[i].substr(0, colon))), sip_trim(lines[i].substr(colon + 1))});
    }
    // Trust Content-Length when it is shorter than what arrived (UDP may add padding).
    std::string cl = get("Content-Length");
    if (!cl.empty()) {
        size_t n = (size_t)atoi(cl.c_str());
        if (n < body.size()) body.resize(n);
    }
    return true;
}

std::string SipMessage::get(const char* name) const {
    std::string want = longName(name);
    for (const SipHeader& h : headers) {
        if (sip_iequals(h.name, want.c_str())) return h.value;
    }
    return "";
}

std::vector<std::string> SipMessage::getAll(const char* name) const {
    std::string want = longName(name);
    std::vector<std::string> out;
    for (const SipHeader& h : headers) {
        if (sip_iequals(h.name, want.c_str())) {
            for (const std::string& part : sip_split_list(h.value)) out.push_back(part);
        }
    }
    return out;
}

int SipMessage::cseq() const {
    return atoi(get("CSeq").c_str());
}

std::string SipMessage::cseqMethod() const {
    std::string v = get("CSeq");
    size_t sp = v.find(' ');
    return sp == std::string::npos ? "" : sip_trim(v.substr(sp + 1));
}

std::vector<std::string> sip_split_list(const std::string& value) {
    std::vector<std::string> out;
    int angle = 0;
    bool quote = false;
    std::string cur;
    for (char ch : value) {
        if (ch == '"') quote = !quote;
        if (!quote) {
            if (ch == '<') angle++;
            if (ch == '>') angle--;
            if (ch == ',' && angle == 0) {
                out.push_back(sip_trim(cur));
                cur.clear();
                continue;
            }
        }
        cur += ch;
    }
    if (!sip_trim(cur).empty()) out.push_back(sip_trim(cur));
    return out;
}

std::string sip_param(const std::string& value, const char* name) {
    // Parameters after the URI: skip anything inside <...>.
    size_t start = value.find('>');
    start = start == std::string::npos ? 0 : start;
    std::string key = std::string(";") + name + "=";
    size_t n = key.size();
    for (size_t i = start; i + n <= value.size(); i++) {
        bool match = true;
        for (size_t j = 0; j < n; j++) {
            if (tolower((unsigned char)value[i + j]) != tolower((unsigned char)key[j])) { match = false; break; }
        }
        if (match) {
            size_t a = i + n;
            size_t b = value.find_first_of(";, >", a);
            return value.substr(a, b == std::string::npos ? std::string::npos : b - a);
        }
    }
    return "";
}

std::string sip_uri_of(const std::string& value) {
    size_t a = value.find('<');
    if (a != std::string::npos) {
        size_t b = value.find('>', a);
        return value.substr(a + 1, b == std::string::npos ? std::string::npos : b - a - 1);
    }
    size_t semi = value.find(';');
    return sip_trim(value.substr(0, semi));
}

std::string sip_user_of(const std::string& uri) {
    size_t colon = uri.find(':');
    size_t start = colon == std::string::npos ? 0 : colon + 1;
    size_t at = uri.find('@', start);
    if (at == std::string::npos) {
        size_t end = uri.find_first_of(";>", start);
        return uri.substr(start, end == std::string::npos ? std::string::npos : end - start);
    }
    std::string user = uri.substr(start, at - start);
    size_t semi = user.find(';');
    return semi == std::string::npos ? user : user.substr(0, semi);
}

std::string sip_display_of(const std::string& value) {
    std::string v = sip_trim(value);
    if (!v.empty() && v[0] == '"') {
        size_t end = v.find('"', 1);
        if (end != std::string::npos) return v.substr(1, end - 1);
    }
    size_t lt = v.find('<');
    if (lt != std::string::npos && lt > 0) return sip_trim(v.substr(0, lt));
    return "";
}

std::string sip_auth_param(const std::string& challenge, const char* key) {
    size_t n = strlen(key);
    for (size_t i = 0; i + n < challenge.size(); i++) {
        if ((i == 0 || challenge[i - 1] == ' ' || challenge[i - 1] == ',') && strncasecmp(challenge.c_str() + i, key, n) == 0) {
            size_t j = i + n;
            while (j < challenge.size() && challenge[j] == ' ') j++;
            if (j >= challenge.size() || challenge[j] != '=') continue;
            j++;
            while (j < challenge.size() && challenge[j] == ' ') j++;
            if (j < challenge.size() && challenge[j] == '"') {
                size_t end = challenge.find('"', j + 1);
                return challenge.substr(j + 1, end == std::string::npos ? std::string::npos : end - j - 1);
            }
            size_t end = challenge.find(',', j);
            return sip_trim(challenge.substr(j, end == std::string::npos ? std::string::npos : end - j));
        }
    }
    return "";
}
