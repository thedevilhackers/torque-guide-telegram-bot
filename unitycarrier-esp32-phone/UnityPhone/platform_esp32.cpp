// The three things the phone core needs from the ESP32 (see src/core/platform.h).
#include <Arduino.h>
#include <stdarg.h>
#include "src/core/platform.h"

uint32_t phone_millis() {
    return millis();
}

uint32_t phone_random() {
    return esp_random();
}

void phone_log(const char* fmt, ...) {
    char buf[256];
    va_list ap;
    va_start(ap, fmt);
    vsnprintf(buf, sizeof(buf), fmt, ap);
    va_end(ap);
    Serial.println(buf);
}
