// LovyanGFX set up from config.h: screen, backlight and touch.
#pragma once
#ifdef UC_HOST_PREVIEW
#include UC_HOST_PREVIEW  // test/preview: draws the screens into pictures on a computer
#else
#define LGFX_USE_V1
#include <LovyanGFX.hpp>
#include "config.h"

class LGFX : public lgfx::LGFX_Device {
#if UC_PANEL == 2
    lgfx::Panel_ST7789 panel_;
#elif UC_PANEL == 3
    lgfx::Panel_ST7796 panel_;
#elif UC_PANEL == 4
    lgfx::Panel_ILI9488 panel_;
#else
    lgfx::Panel_ILI9341 panel_;
#endif
    lgfx::Bus_SPI bus_;
    lgfx::Light_PWM light_;
#if UC_TOUCH == 2
    lgfx::Touch_FT5x06 touch_;
#elif UC_TOUCH == 3
    lgfx::Touch_CST816S touch_;
#elif UC_TOUCH == 4
    lgfx::Touch_GT911 touch_;
#else
    lgfx::Touch_XPT2046 touch_;
#endif

public:
    LGFX() {
        {
            auto cfg = bus_.config();
            cfg.spi_host = SPI2_HOST;
            cfg.spi_mode = 0;
            cfg.freq_write = TFT_SPI_HZ;
            cfg.freq_read = 16000000;
            cfg.spi_3wire = false;
            cfg.use_lock = true;
            cfg.dma_channel = SPI_DMA_CH_AUTO;
            cfg.pin_sclk = TFT_SCLK;
            cfg.pin_mosi = TFT_MOSI;
            cfg.pin_miso = TFT_MISO;
            cfg.pin_dc = TFT_DC;
            bus_.config(cfg);
            panel_.setBus(&bus_);
        }
        {
            auto cfg = panel_.config();
            cfg.pin_cs = TFT_CS;
            cfg.pin_rst = TFT_RST;
            cfg.pin_busy = -1;
#if UC_PANEL == 3 || UC_PANEL == 4
            cfg.panel_width = 320;
            cfg.panel_height = 480;
#else
            cfg.panel_width = 240;
            cfg.panel_height = 320;
#endif
            cfg.offset_x = 0;
            cfg.offset_y = 0;
            cfg.offset_rotation = 0;
            cfg.dummy_read_pixel = 8;
            cfg.dummy_read_bits = 1;
            cfg.readable = TFT_MISO >= 0;
            cfg.invert = TFT_INVERT;
            cfg.rgb_order = false;
            cfg.dlen_16bit = false;
            cfg.bus_shared = true;  // the XPT2046 touch shares the bus
            panel_.config(cfg);
        }
        if (TFT_BL >= 0) {
            auto cfg = light_.config();
            cfg.pin_bl = TFT_BL;
            cfg.invert = false;
            cfg.freq = 12000;
            cfg.pwm_channel = 7;
            light_.config(cfg);
            panel_.setLight(&light_);
        }
        {
            auto cfg = touch_.config();
#if UC_PANEL == 3 || UC_PANEL == 4
            cfg.x_max = 319;
            cfg.y_max = 479;
#else
            cfg.x_max = 239;
            cfg.y_max = 319;
#endif
            cfg.x_min = 0;
            cfg.y_min = 0;
            cfg.pin_int = TOUCH_IRQ;
            cfg.offset_rotation = 0;
#if UC_TOUCH == 1
            cfg.bus_shared = true;
            cfg.spi_host = SPI2_HOST;
            cfg.freq = 1000000;
            cfg.pin_sclk = TFT_SCLK;
            cfg.pin_mosi = TFT_MOSI;
            cfg.pin_miso = TFT_MISO;
            cfg.pin_cs = TOUCH_CS;
#else
            cfg.bus_shared = false;
            cfg.i2c_port = 1;
            cfg.pin_sda = TOUCH_SDA;
            cfg.pin_scl = TOUCH_SCL;
            cfg.pin_rst = TOUCH_RST;
            cfg.freq = 400000;
#if UC_TOUCH == 4
            cfg.i2c_addr = 0x5D;
#elif UC_TOUCH == 3
            cfg.i2c_addr = 0x15;
#else
            cfg.i2c_addr = 0x38;
#endif
#endif
            touch_.config(cfg);
            panel_.setTouch(&touch_);
        }
        setPanel(&panel_);
    }
};

// Resistive touch (XPT2046) needs calibrating once; capacitive touch does not.
#define UC_TOUCH_NEEDS_CALIBRATION (UC_TOUCH == 1)
#endif
