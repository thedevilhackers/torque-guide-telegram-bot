// Live admin status from the payment gateway (who is in the customer panel, calls running, support waiting).
#pragma once
#include <Arduino.h>

struct AdminStatus {
    bool configured = false;   // a status link is saved
    bool ok = false;           // the last request worked
    String error;
    String updated;            // server time of the numbers
    int online = 0;            // customers in the panel now
    int admins = 0;
    int today = 0;             // customers seen in the panel today
    int live = 0;              // calls running
    int callsToday = 0;
    int minutesToday = 0;
    int support = 0;           // support chats waiting for a reply
    struct Visitor {
        String user, device;
        int minutes = 0;
    } visitors[8];
    int visitorCount = 0;
    uint32_t version = 0;
};

void status_begin(const String& url);   // starts a background task when url is not empty
AdminStatus status_get();
void status_refresh_now();
