// Audio, settings storage and the admin status for test/preview: no hardware, sample numbers.
#include "../../UnityPhone/audio.h"
#include "../../UnityPhone/settings.h"
#include "../../UnityPhone/status_client.h"
#include "../../UnityPhone/src/core/platform.h"

#include <cstdarg>
#include <cstdio>
#include <mutex>
#include <random>
#include <vector>

static bool g_muted = false;
static int g_level = 0;
void audio_set_volume(int) {}
void audio_set_mic_gain(int) {}
void audio_set_echo_reduction(bool) {}
void audio_set_mute(bool on) { g_muted = on; }
bool audio_muted() { return g_muted; }
void audio_tone(ToneMode) {}
void audio_key(char) {}
int g_chimes = 0;
void audio_chime() { g_chimes++; }
int audio_mic_level() { return g_level; }
void preview_set_mic_level(int v) { g_level = v; }

void settings_save_audio(const PhoneSettings&) {}
void settings_save_touch(const uint16_t*) {}
static std::vector<CallRecord> g_history;
void settings_load_history(std::vector<CallRecord>& out) { out = g_history; }
void settings_save_history(const std::vector<CallRecord>& list) { g_history = list; }

AdminStatus g_admin;
AdminStatus status_get() { return g_admin; }
uint32_t status_version() { return g_admin.version; }
void status_refresh_now() {}
void status_set_fast(bool) {}

Conversation g_conv;
int g_replies = 0;
bool status_conversation(const String& thread, Conversation& out) {
    out = g_conv;
    out.thread = thread;
    return true;
}
bool status_reply(const String&, const String& templateId, String&) {
    g_replies++;
    if (g_conv.count < 8) {
        Conversation::Message& m = g_conv.messages[g_conv.count++];
        m.in = false;
        m.time = "18:44";
        m.author = "Desk phone (root)";
        m.text = templateId == "3" ? "We're looking into it now and will update you within 15 minutes." : "Thanks, done.";
    }
    return true;
}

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
