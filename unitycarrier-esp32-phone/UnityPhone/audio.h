// Microphone, speaker and the phone's own tones (ringing, ringback, busy, key beeps).
#pragma once
#include <stdint.h>

class SipPhone;

enum class ToneMode { None, Ring, Ringback, Busy };

bool audio_begin(SipPhone* phone);   // starts the audio task; false if the audio hardware failed
void audio_set_volume(int volume);   // 0..10
void audio_set_mic_gain(int gain);   // 1..10
void audio_set_echo_reduction(bool on);
void audio_set_mute(bool on);
bool audio_muted();
void audio_tone(ToneMode mode);      // played when there is no call voice
void audio_key(char key);            // a short keypad beep
void audio_chime();                  // two-note chime for a new support message or payment
int audio_mic_level();               // 0..100, for the level meter
