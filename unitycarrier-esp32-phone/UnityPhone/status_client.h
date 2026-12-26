// Admin data from the payment gateway's desk phone link: who is in the customer panel, live and recent calls,
// money today, sign-ups waiting, support chats, and answering a chat with a saved message.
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
    String revenueToday, profitToday, topupsAmount;
    int topupsToday = 0;
    int pending = -1;          // sign-ups waiting for activation (-1 unknown)
    int low = -1;              // active customers with a low balance
    uint32_t lastPaid = 0;     // when the latest payment was credited (server time)
    String lastPaidText;       // "alice $25.00"
    String supportLast;        // id of the newest customer message: changes when one comes in
    bool canReply = false;     // the link may answer support chats with saved messages

    struct Visitor { String user, device; int minutes = 0; } visitors[8];
    int visitorCount = 0;
    struct Chat { String thread, name, text; int minutes = 0, unread = 0; } chats[6];
    int chatCount = 0;
    struct LiveCall { String sip, number, status; int seconds = 0; } liveCalls[8];
    int liveCount = 0;
    struct RecentCall { String time, user, number, cost, country; int seconds = 0; } recent[8];
    int recentCount = 0;
    struct Template { String id, title; } templates[8];
    int templateCount = 0;
    uint32_t version = 0;
};

struct Conversation {
    bool ok = false;
    String error, thread, name, phone;
    struct Message { bool in = true; String time, author, text; } messages[8];
    int count = 0;
};

void status_begin(const String& url);   // starts a background task when url is not empty
AdminStatus status_get();
uint32_t status_version();               // cheap: changes when status_get() would return something new
void status_refresh_now();
void status_set_fast(bool fast);         // every 5 s while an admin screen is open, else every 20 s

// These wait for the network (a second or two); call them from the screen task after showing "Loading...".
bool status_conversation(const String& thread, Conversation& out);
bool status_reply(const String& thread, const String& templateId, String& error);
