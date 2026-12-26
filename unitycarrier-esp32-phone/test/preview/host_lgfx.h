// The phone's screen for test/preview: an in-memory picture with a scripted finger.
#pragma once
#define LGFX_USE_V1
#include <LovyanGFX.hpp>

class LGFX : public lgfx::LGFX_Sprite {
public:
    int32_t touchX = -1, touchY = -1;
    bool getTouch(int32_t* x, int32_t* y) {
        if (touchX < 0) return false;
        *x = touchX;
        *y = touchY;
        return true;
    }
    void setBrightness(uint8_t) {}
    void calibrateTouch(uint16_t*, uint32_t, uint32_t, int) {}
    void setTouchCalibrate(uint16_t*) {}
};

#define UC_TOUCH_NEEDS_CALIBRATION 1
