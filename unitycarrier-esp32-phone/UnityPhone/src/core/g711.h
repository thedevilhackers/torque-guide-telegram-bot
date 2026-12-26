// G.711 mu-law (PCMU) and A-law (PCMA): 8 kHz telephone audio, one byte per sample.
#pragma once
#include <stdint.h>

inline uint8_t g711_ulaw_encode(int16_t pcm) {
    const int BIAS = 0x84, CLIP = 32635;
    int sign = (pcm >> 8) & 0x80;
    int sample = sign ? -(int)pcm : pcm;
    if (sample > CLIP) sample = CLIP;
    sample += BIAS;
    int exponent = 7;
    for (int mask = 0x4000; (sample & mask) == 0 && exponent > 0; mask >>= 1) exponent--;
    int mantissa = (sample >> (exponent + 3)) & 0x0F;
    return (uint8_t)~(sign | (exponent << 4) | mantissa);
}

inline int16_t g711_ulaw_decode(uint8_t u) {
    u = ~u;
    int sign = u & 0x80, exponent = (u >> 4) & 0x07, mantissa = u & 0x0F;
    int sample = (((mantissa << 3) + 0x84) << exponent) - 0x84;
    return (int16_t)(sign ? -sample : sample);
}

inline uint8_t g711_alaw_encode(int16_t pcm) {
    int sign = pcm >= 0 ? 0x80 : 0x00;
    int sample = pcm >= 0 ? pcm : -(int)pcm - 1;
    if (sample > 32767) sample = 32767;
    int exponent, mantissa;
    if (sample >= 256) {
        exponent = 7;
        for (int mask = 0x4000; (sample & mask) == 0 && exponent > 1; mask >>= 1) exponent--;
        mantissa = (sample >> (exponent + 3)) & 0x0F;
    } else {
        exponent = 0;
        mantissa = sample >> 4;
    }
    return (uint8_t)((sign | (exponent << 4) | mantissa) ^ 0x55);
}

inline int16_t g711_alaw_decode(uint8_t a) {
    a ^= 0x55;
    int sign = a & 0x80, exponent = (a >> 4) & 0x07, mantissa = a & 0x0F;
    int sample = exponent == 0 ? (mantissa << 4) + 8 : ((mantissa << 4) + 0x108) << (exponent - 1);
    return (int16_t)(sign ? sample : -sample);
}
