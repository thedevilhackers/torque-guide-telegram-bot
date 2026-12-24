// Just enough of Arduino for drawing the phone's screens on a computer (test/preview).
#pragma once
#include <algorithm>
#include <chrono>
#include <cstdint>
#include <cstdlib>
#include <cstring>
#include <string>

using std::max;
using std::min;

inline uint32_t millis() {
    using namespace std::chrono;
    static const auto start = steady_clock::now();
    return (uint32_t)duration_cast<milliseconds>(steady_clock::now() - start).count();
}

class String {
public:
    String() {}
    String(const char* s) : s_(s ? s : "") {}
    String(const std::string& s) : s_(s) {}
    String(char c) : s_(1, c) {}
    String(int v) : s_(std::to_string(v)) {}
    String(unsigned v) : s_(std::to_string(v)) {}
    String(long v) : s_(std::to_string(v)) {}
    String(unsigned long v) : s_(std::to_string(v)) {}
    const char* c_str() const { return s_.c_str(); }
    size_t length() const { return s_.size(); }
    bool isEmpty() const { return s_.empty(); }
    void remove(size_t i) { if (i < s_.size()) s_.erase(i); }
    void remove(size_t i, size_t n) { if (i < s_.size()) s_.erase(i, n); }
    char operator[](size_t i) const { return s_[i]; }
    bool startsWith(const char* p) const { return s_.rfind(p, 0) == 0; }
    void trim() {
        size_t a = s_.find_first_not_of(" \t\r\n"), b = s_.find_last_not_of(" \t\r\n");
        s_ = a == std::string::npos ? "" : s_.substr(a, b - a + 1);
    }
    long toInt() const { return atol(s_.c_str()); }
    int indexOf(char c, size_t from = 0) const { size_t p = s_.find(c, from); return p == std::string::npos ? -1 : (int)p; }
    String substring(size_t a, size_t b = std::string::npos) const { return s_.substr(a, b == std::string::npos ? b : b - a); }
    String& operator+=(const String& o) { s_ += o.s_; return *this; }
    String& operator+=(const char* o) { s_ += o; return *this; }
    String& operator+=(char c) { s_ += c; return *this; }
    friend String operator+(const String& a, const String& b) { return String(a.s_ + b.s_); }
    friend String operator+(const String& a, const char* b) { return String(a.s_ + b); }
    friend String operator+(const char* a, const String& b) { return String(std::string(a) + b.s_); }
    friend String operator+(const String& a, char b) { return String(a.s_ + b); }
    bool operator==(const String& o) const { return s_ == o.s_; }
    bool operator!=(const String& o) const { return s_ != o.s_; }
    bool operator==(const char* o) const { return s_ == o; }
    bool operator!=(const char* o) const { return s_ != o; }

private:
    std::string s_;
};
