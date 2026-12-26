// What the phone core needs from the device it runs on. The ESP32 sketch and the Linux test harness each
// provide these three functions.
#pragma once
#include <stdint.h>

uint32_t phone_millis();                       // milliseconds since start (wraps after 49 days)
uint32_t phone_random();                       // 32 random bits
void phone_log(const char* fmt, ...);          // one log line (no newline needed)
