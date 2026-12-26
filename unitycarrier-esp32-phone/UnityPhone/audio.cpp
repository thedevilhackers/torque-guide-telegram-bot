// Audio for the desk phone. Everything runs at 8000 samples per second in 20 ms frames (160 samples):
//   microphone -> clean up (DC, filter, gain, echo reduction, mute) -> RTP
//   RTP or tones -> volume -> speaker
#include "audio.h"
#include "config.h"
#include "src/core/sip_phone.h"

#include <Arduino.h>
#include <atomic>
#include <math.h>
#include <string.h>

#if UC_AUDIO == 2
#include "driver/i2s_std.h"
#else
#include "driver/i2s_pdm.h"
#include "esp_adc/adc_continuous.h"
#endif

namespace {

const int kFrame = 160;
SipPhone* g_phone = nullptr;
std::atomic<int> g_volume{6};
std::atomic<int> g_micGain{5};
std::atomic<bool> g_echo{true};
std::atomic<bool> g_mute{false};
std::atomic<int> g_tone{0};
std::atomic<char> g_key{0};
std::atomic<bool> g_chime{false};
std::atomic<int> g_level{0};

i2s_chan_handle_t g_tx = nullptr;
#if UC_AUDIO == 2
i2s_chan_handle_t g_rx = nullptr;
#else
adc_continuous_handle_t g_adc = nullptr;
#endif

// ---------------------------------------------------------------- tones

struct Osc {
    float phase = 0, step = 0;
    void set(float hz) { step = 2.0f * (float)M_PI * hz / 8000.0f; }
    float next() {
        float v = sinf(phase);
        phase += step;
        if (phase > 2.0f * (float)M_PI) phase -= 2.0f * (float)M_PI;
        return v;
    }
};

Osc g_o1, g_o2;
uint32_t g_toneSamples = 0;   // position in the tone's cadence
int g_lastTone = -1;
Osc g_k1, g_k2;
int g_keyLeft = 0;            // samples left of the key beep

void makeTone(int16_t* out) {
    int mode = g_tone.load();
    if (mode != g_lastTone) {
        g_lastTone = mode;
        g_toneSamples = 0;
    }
    for (int i = 0; i < kFrame; i++, g_toneSamples++) {
        float v = 0;
        uint32_t t = g_toneSamples;
        switch ((ToneMode)mode) {
            case ToneMode::Ring: {  // two short warbling bursts, then a pause (3 s cycle)
                uint32_t c = t % 24000;
                if (c < 3200 || (c >= 4800 && c < 8000)) {
                    bool hi = (c / 400) % 2;
                    g_o1.set(hi ? 1200.0f : 960.0f);
                    v = 0.55f * g_o1.next();
                }
                break;
            }
            case ToneMode::Ringback: {  // 440 + 480 Hz, 2 s on, 4 s off (North America)
                uint32_t c = t % 48000;
                if (c < 16000) {
                    g_o1.set(440);
                    g_o2.set(480);
                    v = 0.22f * (g_o1.next() + g_o2.next());
                }
                break;
            }
            case ToneMode::Busy: {  // 480 + 620 Hz, 0.5 s on, 0.5 s off
                if ((t % 8000) < 4000) {
                    g_o1.set(480);
                    g_o2.set(620);
                    v = 0.22f * (g_o1.next() + g_o2.next());
                }
                break;
            }
            default:
                break;
        }
        out[i] = (int16_t)(v * 20000.0f);
    }
}

void mixKey(int16_t* out) {
    char key = g_key.exchange(0);
    if (key) {
        static const char* keys = "123456789*0#";
        static const float lowHz[4] = {697, 770, 852, 941};
        static const float highHz[3] = {1209, 1336, 1477};
        const char* at = strchr(keys, key);
        int idx = at ? (int)(at - keys) : 0;
        g_k1.set(lowHz[idx / 3]);
        g_k2.set(highHz[idx % 3]);
        g_keyLeft = 640;  // 80 ms
    }
    for (int i = 0; i < kFrame && g_keyLeft > 0; i++, g_keyLeft--) {
        int v = out[i] + (int)(4000.0f * (g_k1.next() + g_k2.next()));
        out[i] = (int16_t)(v > 32767 ? 32767 : (v < -32768 ? -32768 : v));
    }
    // Chime: 880 Hz then 1320 Hz, fading out (0.45 s).
    static int chimeAt = -1;
    static Osc chime;
    if (g_chime.exchange(false)) chimeAt = 0;
    for (int i = 0; i < kFrame && chimeAt >= 0; i++, chimeAt++) {
        if (chimeAt >= 3600) {
            chimeAt = -1;
            break;
        }
        chime.set(chimeAt < 1300 ? 880.0f : 1320.0f);
        float env = chimeAt < 1300 ? 1.0f - chimeAt / 2600.0f : 1.0f - (chimeAt - 1300) / 2300.0f;
        int v = out[i] + (int)(9000.0f * env * chime.next());
        out[i] = (int16_t)(v > 32767 ? 32767 : (v < -32768 ? -32768 : v));
    }
}

// ---------------------------------------------------------------- microphone clean-up

float g_dc = 2048;            // the mic's resting level
float g_duck = 1.0f;          // echo reduction gain, follows the speaker
float g_hp1 = 0, g_hp2 = 0;   // high-pass (removes hum and rumble under ~120 Hz)

void cleanMic(int16_t* pcm, const float* raw, int n, float speakerLevel) {
    float gain = 3.0f * (float)g_micGain.load();
    // Echo reduction: while the other side talks loudly, the mic is turned down (half-duplex feel, no feedback).
    float target = 1.0f;
    if (g_echo.load() && speakerLevel > 900.0f) target = 0.18f;
    long sum = 0;
    for (int i = 0; i < n; i++) {
        g_duck += (target - g_duck) * (target < g_duck ? 0.05f : 0.004f);
        float x = raw[i];
        g_dc += (x - g_dc) * 0.002f;
        float y = x - g_dc;
        float hp = y - g_hp1 + 0.97f * g_hp2;  // one-pole high-pass
        g_hp1 = y;
        g_hp2 = hp;
        float s = hp * gain * g_duck;
        if (s > 32767) s = 32767;
        if (s < -32768) s = -32768;
        pcm[i] = (int16_t)s;
        sum += labs((long)pcm[i]);
    }
    int level = (int)(sum / n / 80);
    g_level.store(level > 100 ? 100 : level);
    if (g_mute.load()) memset(pcm, 0, sizeof(int16_t) * n);
}

float frameLevel(const int16_t* pcm) {
    long sum = 0;
    for (int i = 0; i < kFrame; i++) sum += labs((long)pcm[i]);
    return (float)sum / kFrame;
}

void applyVolume(int16_t* pcm) {
    int v = g_volume.load();
    float g = (float)(v * v) / 25.0f;  // 5 = as received, 10 = four times louder
    for (int i = 0; i < kFrame; i++) {
        float s = pcm[i] * g;
        pcm[i] = (int16_t)(s > 32767 ? 32767 : (s < -32768 ? -32768 : s));
    }
}

// 8 kHz -> 16 kHz for the speaker (linear interpolation).
int16_t g_prevOut = 0;
void upsample(const int16_t* in, int16_t* out) {
    for (int i = 0; i < kFrame; i++) {
        out[2 * i] = (int16_t)((g_prevOut + in[i]) / 2);
        out[2 * i + 1] = in[i];
        g_prevOut = in[i];
    }
}

// ---------------------------------------------------------------- hardware

#if UC_AUDIO == 2
// INMP441 at 16 kHz -> 8 kHz with a small low-pass.
bool readMic(float* raw) {
    static int32_t buf[2 * kFrame];
    size_t got = 0;
    if (i2s_channel_read(g_rx, buf, sizeof(buf), &got, 100) != ESP_OK || got < sizeof(buf)) return false;
    static float z1 = 0, z2 = 0;
    for (int i = 0; i < kFrame; i++) {
        float a = (float)(buf[2 * i] >> 18), b = (float)(buf[2 * i + 1] >> 18);
        raw[i] = 0.25f * z1 + 0.25f * z2 + 0.25f * a + 0.25f * b + 2048.0f;  // keep the same resting level as the ADC
        z1 = a;
        z2 = b;
    }
    return true;
}

bool hardwareBegin() {
    i2s_chan_config_t rxc = I2S_CHANNEL_DEFAULT_CONFIG(I2S_NUM_1, I2S_ROLE_MASTER);
    if (i2s_new_channel(&rxc, nullptr, &g_rx) != ESP_OK) return false;
    i2s_std_config_t rcfg = {};
    rcfg.clk_cfg = I2S_STD_CLK_DEFAULT_CONFIG(16000);
    rcfg.slot_cfg = I2S_STD_PHILIPS_SLOT_DEFAULT_CONFIG(I2S_DATA_BIT_WIDTH_32BIT, I2S_SLOT_MODE_MONO);
    rcfg.slot_cfg.slot_mask = I2S_STD_SLOT_LEFT;  // INMP441 with L/R tied to GND
    rcfg.gpio_cfg.mclk = I2S_GPIO_UNUSED;
    rcfg.gpio_cfg.bclk = (gpio_num_t)I2S_MIC_SCK;
    rcfg.gpio_cfg.ws = (gpio_num_t)I2S_MIC_WS;
    rcfg.gpio_cfg.dout = I2S_GPIO_UNUSED;
    rcfg.gpio_cfg.din = (gpio_num_t)I2S_MIC_SD;
    if (i2s_channel_init_std_mode(g_rx, &rcfg) != ESP_OK || i2s_channel_enable(g_rx) != ESP_OK) return false;

    i2s_chan_config_t txc = I2S_CHANNEL_DEFAULT_CONFIG(I2S_NUM_0, I2S_ROLE_MASTER);
    txc.dma_desc_num = 4;
    txc.dma_frame_num = 2 * kFrame;
    txc.auto_clear = true;
    if (i2s_new_channel(&txc, &g_tx, nullptr) != ESP_OK) return false;
    i2s_std_config_t tcfg = {};
    tcfg.clk_cfg = I2S_STD_CLK_DEFAULT_CONFIG(16000);
    tcfg.slot_cfg = I2S_STD_PHILIPS_SLOT_DEFAULT_CONFIG(I2S_DATA_BIT_WIDTH_16BIT, I2S_SLOT_MODE_MONO);
    tcfg.gpio_cfg.mclk = I2S_GPIO_UNUSED;
    tcfg.gpio_cfg.bclk = (gpio_num_t)I2S_AMP_BCLK;
    tcfg.gpio_cfg.ws = (gpio_num_t)I2S_AMP_LRC;
    tcfg.gpio_cfg.dout = (gpio_num_t)I2S_AMP_DIN;
    tcfg.gpio_cfg.din = I2S_GPIO_UNUSED;
    return i2s_channel_init_std_mode(g_tx, &tcfg) == ESP_OK && i2s_channel_enable(g_tx) == ESP_OK;
}
#else
// Electret mic module on the ADC at 24 kHz, filtered and reduced to 8 kHz (less hiss and aliasing than
// sampling at 8 kHz directly).
const int kAdcRate = 24000;
const int kTaps = 15;
float g_fir[kTaps];
float g_hist[kTaps] = {0};
int g_histPos = 0;

void firInit() {
    // Windowed-sinc low-pass at 3.4 kHz for 24 kHz.
    float fc = 3400.0f / kAdcRate, sum = 0;
    for (int i = 0; i < kTaps; i++) {
        int m = i - kTaps / 2;
        float h = m == 0 ? 2 * fc : sinf(2 * (float)M_PI * fc * m) / ((float)M_PI * m);
        h *= 0.54f - 0.46f * cosf(2 * (float)M_PI * i / (kTaps - 1));  // Hamming
        g_fir[i] = h;
        sum += h;
    }
    for (int i = 0; i < kTaps; i++) g_fir[i] /= sum;
}

bool readMic(float* raw) {
    static adc_continuous_data_t parsed[3 * kFrame];
    uint32_t have = 0;
    uint32_t start = millis();
    while (have < 3 * kFrame) {
        uint32_t n = 0;
        if (adc_continuous_read_parse(g_adc, parsed + have, 3 * kFrame - have, &n, 50) != ESP_OK) {
            if (millis() - start > 200) return false;
            continue;
        }
        have += n;
    }
    for (int i = 0; i < kFrame; i++) {
        for (int k = 0; k < 3; k++) {
            const adc_continuous_data_t& d = parsed[3 * i + k];
            g_hist[g_histPos] = d.valid ? (float)d.raw_data : g_dc;
            g_histPos = (g_histPos + 1) % kTaps;
        }
        float acc = 0;
        for (int t = 0; t < kTaps; t++) acc += g_fir[t] * g_hist[(g_histPos + t) % kTaps];
        raw[i] = acc;
    }
    return true;
}

bool hardwareBegin() {
    firInit();
    adc_continuous_handle_cfg_t hcfg = {};
    hcfg.max_store_buf_size = 8 * 3 * kFrame * SOC_ADC_DIGI_RESULT_BYTES;
    hcfg.conv_frame_size = 3 * kFrame * SOC_ADC_DIGI_RESULT_BYTES;
    if (adc_continuous_new_handle(&hcfg, &g_adc) != ESP_OK) return false;
    adc_unit_t unit;
    adc_channel_t channel;
    if (adc_continuous_io_to_channel(MIC_ADC_PIN, &unit, &channel) != ESP_OK || unit != ADC_UNIT_1) {
        Serial.println("MIC_ADC_PIN must be an ADC1 pin (GPIO 1-10)");
        return false;
    }
    static adc_digi_pattern_config_t pattern = {};
    pattern.atten = ADC_ATTEN_DB_12;
    pattern.channel = channel;
    pattern.unit = ADC_UNIT_1;
    pattern.bit_width = SOC_ADC_DIGI_MAX_BITWIDTH;
    adc_continuous_config_t ccfg = {};
    ccfg.pattern_num = 1;
    ccfg.adc_pattern = &pattern;
    ccfg.sample_freq_hz = kAdcRate;
    ccfg.conv_mode = ADC_CONV_SINGLE_UNIT_1;
    if (adc_continuous_config(g_adc, &ccfg) != ESP_OK || adc_continuous_start(g_adc) != ESP_OK) return false;

    // Speaker: PDM on one pin; the RC filter turns it into audio for the amplifier.
    i2s_chan_config_t txc = I2S_CHANNEL_DEFAULT_CONFIG(I2S_NUM_0, I2S_ROLE_MASTER);
    txc.dma_desc_num = 4;
    txc.dma_frame_num = 2 * kFrame;
    txc.auto_clear = true;
    if (i2s_new_channel(&txc, &g_tx, nullptr) != ESP_OK) return false;
    i2s_pdm_tx_config_t pcfg = {};
    pcfg.clk_cfg = I2S_PDM_TX_CLK_DEFAULT_CONFIG(16000);
    pcfg.slot_cfg = I2S_PDM_TX_SLOT_DEFAULT_CONFIG(I2S_DATA_BIT_WIDTH_16BIT, I2S_SLOT_MODE_MONO);
    pcfg.gpio_cfg.clk = (gpio_num_t)SPEAKER_PDM_CLK;
    pcfg.gpio_cfg.dout = (gpio_num_t)SPEAKER_PDM_PIN;
    return i2s_channel_init_pdm_tx_mode(g_tx, &pcfg) == ESP_OK && i2s_channel_enable(g_tx) == ESP_OK;
}
#endif

void writeSpeaker(const int16_t* pcm8k) {
    static int16_t out[2 * kFrame];
    upsample(pcm8k, out);
    size_t written = 0;
    i2s_channel_write(g_tx, out, sizeof(out), &written, 60);
}

void audioTask(void*) {
    static float raw[kFrame];
    static int16_t mic[kFrame], spk[kFrame];
    float speakerLevel = 0;
    for (;;) {
        if (!readMic(raw)) {
            vTaskDelay(pdMS_TO_TICKS(20));  // keep the loop going even if the mic stalls
            for (int i = 0; i < kFrame; i++) raw[i] = g_dc;
        }
        cleanMic(mic, raw, kFrame, speakerLevel);
        RtpStream& media = g_phone->media();
        bool voice = false;
        if (media.active()) {
            media.sendFrame(mic);
            voice = media.readFrame(spk);
        }
        if (!voice) {
            makeTone(spk);  // ringing, ringback (when the network sends none) or busy
        } else {
            g_lastTone = -1;
        }
        speakerLevel = 0.7f * speakerLevel + 0.3f * frameLevel(spk);
        applyVolume(spk);
        mixKey(spk);
        writeSpeaker(spk);
    }
}

}  // namespace

bool audio_begin(SipPhone* phone) {
    g_phone = phone;
    if (AMP_ENABLE_PIN >= 0) {
        pinMode(AMP_ENABLE_PIN, OUTPUT);
        digitalWrite(AMP_ENABLE_PIN, HIGH);
    }
    if (!hardwareBegin()) {
        Serial.println("audio: hardware setup failed, check the pins in config.h");
        return false;
    }
    // Core 1, above the screen and touch work, so voice never waits for drawing.
    xTaskCreatePinnedToCore(audioTask, "audio", 8192, nullptr, 20, nullptr, 1);
    return true;
}

void audio_set_volume(int volume) { g_volume.store(volume < 0 ? 0 : (volume > 10 ? 10 : volume)); }
void audio_set_mic_gain(int gain) { g_micGain.store(gain < 1 ? 1 : (gain > 10 ? 10 : gain)); }
void audio_set_echo_reduction(bool on) { g_echo.store(on); }
void audio_set_mute(bool on) { g_mute.store(on); }
bool audio_muted() { return g_mute.load(); }
void audio_tone(ToneMode mode) { g_tone.store((int)mode); }
void audio_key(char key) { g_key.store(key); }
void audio_chime() { g_chime.store(true); }
int audio_mic_level() { return g_level.load(); }
