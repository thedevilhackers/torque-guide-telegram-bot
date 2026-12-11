/*
 * Unity Carrier website settings.
 * Edit the values below, upload this file again and refresh the page. Nothing else needs to change.
 */
window.UC_CONFIG = {
  brand: "Unity Carrier",
  founded: 2020,
  basedIn: "United States",

  // MagnusBilling customer panel on this website (folder in /var/www/html), with a slash at both ends.
  // The login and sign-up pages talk to it, so it must be on the same domain as this website.
  panelPath: "/panel/",

  // Crypto top-up page (Magnus OxaPay gateway).
  payUrl: "https://pay.unitycarrier.com/pay/",

  // Customer-panel add-on of the payment gateway on this website. New accounts are activated in the Telegram bot
  // through it (one-time links). Leave empty to turn that off: accounts are then activated with the emailed link.
  panelAddonPath: "/pay/panel/",

  // Terms and Conditions page.
  termsUrl: "https://terms.unitycarrier.com/terms",

  // Telegram bot username, without the @.
  telegramBot: "UNITYPAYMENT_BOT",

  // Support email shown on the website.
  supportEmail: "support@unitycarrier.com",

  // SIP server customers put in their phone, softphone or PBX.
  sipServer: "unitycarrier.com",
  sipPort: "5060",

  // Webphone. Leave both empty to use this website's own domain: wss://<domain>:8089/ws.
  // Asterisk must serve WebSockets on port 8089 with a valid certificate (see magnus-webphone/setup.sh).
  webphoneWss: "",
  webphoneDomain: "",
  // STUN servers help the browser find its public address. Use [] to turn them off.
  stunServers: ["stun:stun.l.google.com:19302"]
};
