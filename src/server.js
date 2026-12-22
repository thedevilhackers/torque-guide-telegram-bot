import { createServer } from "node:http";
import { startAlerts } from "./alerts.js";
import { config, optionalSettingWarnings, whatsappConfigured } from "./config.js";
import { settings } from "./db.js";
import { startAutoBackups } from "./backups.js";
import { startFileCleanup } from "./file-service.js";
import { startBot } from "./telegram-bot.js";
import { sendText } from "./telegram.js";
import { createApp } from "./web/app.js";
import { createWhatsapp } from "./web/whatsapp-api.js";
import { createSocial } from "./social.js";
import { createGrowthReports } from "./growth.js";

// Runs the website, the admin panel and the Telegram bot in one process, so they share one database.

let botUsername = "";
const sendAlert = config.telegramBotToken ? sendText : null;
const whatsapp = createWhatsapp();
const social = createSocial();
const server = createServer(createApp({ botUsername: () => botUsername, sendAlert, whatsapp, social }));
// Instagram and Facebook posts from the queue, checked every five minutes (only while switched on in Settings).
social.start();
// Review requests and service reminders on WhatsApp, checked every hour.
if (whatsappConfigured()) whatsapp.outbound.startFollowUps();

startFileCleanup();
startAutoBackups();

server.listen(config.port, config.host, () => {
  console.log(`${settings().businessName} website is running on http://${config.host ?? "localhost"}:${config.port} (admin: /admin)`);
  for (const warning of optionalSettingWarnings()) console.warn(`Note: ${warning}`);
});

if (config.telegramBotToken) {
  startAlerts({ send: sendText });
  // The morning to-do list (Monday to Saturday, 9:30) and the Monday report, to the linked chats.
  createGrowthReports({ send: sendText }).start();
  startBot()
    .then((username) => {
      botUsername = username;
    })
    .catch((error) => console.error("Telegram bot could not start:", error.message));
}

for (const signal of ["SIGINT", "SIGTERM"]) {
  process.on(signal, () => {
    server.close();
    process.exit(0);
  });
}
