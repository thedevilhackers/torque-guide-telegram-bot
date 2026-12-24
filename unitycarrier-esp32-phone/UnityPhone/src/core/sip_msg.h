// Reading SIP messages: the start line, the headers (with their short forms) and the body.
#pragma once
#include <string>
#include <vector>

struct SipHeader {
    std::string name;   // as sent, e.g. "Via"
    std::string value;  // without surrounding spaces
};

struct SipMessage {
    bool isRequest = false;
    std::string method;      // requests: INVITE, ACK, BYE, ...
    std::string uri;         // requests: Request-URI
    int status = 0;          // responses: 200, 401, ...
    std::string reason;      // responses: "OK"
    std::vector<SipHeader> headers;
    std::string body;

    bool parse(const char* data, size_t len);

    // First header with this name (long or short form, any case), or "".
    std::string get(const char* name) const;
    // Every header with this name, in order (Via, Record-Route can repeat or be comma lists).
    std::vector<std::string> getAll(const char* name) const;

    int cseq() const;                   // CSeq number
    std::string cseqMethod() const;     // CSeq method
    std::string callId() const { return get("Call-ID"); }
};

// ";tag=abc" from a From/To value, or "".
std::string sip_param(const std::string& value, const char* name);
// "sip:100@host" from "\"Name\" <sip:100@host>;tag=x" (or the bare URI).
std::string sip_uri_of(const std::string& value);
// "100" from "sip:100@host;user=phone".
std::string sip_user_of(const std::string& uri);
// "Name" from "\"Name\" <sip:...>", or "".
std::string sip_display_of(const std::string& value);
// Value of key=value or key="value" in a challenge such as Digest realm="x", nonce="y".
std::string sip_auth_param(const std::string& challenge, const char* key);
// Splits a header value at commas that are not inside <> or quotes.
std::vector<std::string> sip_split_list(const std::string& value);
std::string sip_trim(const std::string& s);
bool sip_iequals(const std::string& a, const char* b);
