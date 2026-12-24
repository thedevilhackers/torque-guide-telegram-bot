// Audio, settings storage and the admin status for test/preview: no hardware, sample numbers.
#include "../../UnityPhone/audio.h"
#include "../../UnityPhone/settings.h"
#include "../../UnityPhone/status_client.h"
#include "../../UnityPhone/src/core/platform.h"

#include <cstdarg>
#include <cstdio>
#include <mutex>
#include <random>

static bool g_muted = false;
static int g_level = 0;
void audio_set_volume(int) {}
void audio_set_mic_gain(int) {}
void audio_set_echo_reduction(bool) {}
void audio_set_mute(bool on) { g_muted = on; }
bool audio_muted() { return g_muted; }
void audio_tone(ToneMode) {}
void audio_key(char) {}
int audio_mic_level() { return g_level; }
void preview_set_mic_level(int v) { g_level = v; }

void settings_save_audio(const PhoneSettings&) {}
void settings_save_touch(const uint16_t*) {}

AdminStatus g_admin;
AdminStatus status_get() { return g_admin; }
void status_refresh_now() {}

uint32_t phone_millis() { return millis(); }
uint32_t phone_random() {
    static std::mt19937 rng((unsigned)std::random_device{}());
    static std::mutex m;
    std::lock_guard<std::mutex> lock(m);
    return rng();
}
void phone_log(const char* fmt, ...) {
    if (!getenv("PREVIEW_VERBOSE")) return;
    va_list ap;
    va_start(ap, fmt);
    vprintf(fmt, ap);
    va_end(ap);
    printf("\n");
}
