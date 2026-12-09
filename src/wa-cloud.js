import { createHmac, timingSafeEqual } from "node:crypto";
import { config } from "./config.js";

// Meta's WhatsApp Cloud API: sending messages from the business number, and checking that webhook
// calls really come from Meta. https://developers.facebook.com/documentation/business-messaging/whatsapp
//
// Limits Meta enforces, applied here so a long car name can't make a message fail: buttons have at
// most 3 options of 20 characters; lists have at most 10 rows with 24-character titles and
// 72-character descriptions; a message body is at most 1,024 characters with buttons, 4,096 without.

export class WhatsappError extends Error {
  constructor(message, { status, code } = {}) {
    super(message);
    this.status = status;
    this.code = code;
  }
}

const cut = (value, length) => {
  const text = String(value ?? "").trim();
  return text.length > length ? `${text.slice(0, length - 1).trimEnd()}…` : text;
};

export const LIMITS = { body: 4096, interactiveBody: 1024, button: 20, buttons: 3, rowTitle: 24, rowDescription: 72, rows: 10, footer: 60, listButton: 20, caption: 1024 };

// Checks X-Hub-Signature-256: an HMAC-SHA256 of the exact request body, keyed with the app secret.
export function validSignature(rawBody, header, secret = config.whatsappAppSecret) {
  const match = /^sha256=([a-f0-9]{64})$/.exec(String(header ?? ""));
  if (!match || !secret) return false;
  const expected = createHmac("sha256", secret).update(rawBody).digest();
  return timingSafeEqual(expected, Buffer.from(match[1], "hex"));
}

// Builds the JSON for each kind of message. Kept separate from sending so tests can check the shapes.
export const build = {
  text: (to, body) => ({ messaging_product: "whatsapp", recipient_type: "individual", to, type: "text", text: { body: cut(body, LIMITS.body), preview_url: /https?:\/\//.test(body) } }),
  buttons: (to, body, buttons, { imageUrl, footer } = {}) => ({
    messaging_product: "whatsapp",
    recipient_type: "individual",
    to,
    type: "interactive",
    interactive: {
      type: "button",
      ...(imageUrl && { header: { type: "image", image: { link: imageUrl } } }),
      body: { text: cut(body, LIMITS.interactiveBody) },
      ...(footer && { footer: { text: cut(footer, LIMITS.footer) } }),
      action: { buttons: buttons.slice(0, LIMITS.buttons).map(({ id, title }) => ({ type: "reply", reply: { id: String(id).slice(0, 256), title: cut(title, LIMITS.button) } })) }
    }
  }),
  list: (to, body, buttonLabel, rows, { footer } = {}) => ({
    messaging_product: "whatsapp",
    recipient_type: "individual",
    to,
    type: "interactive",
    interactive: {
      type: "list",
      body: { text: cut(body, LIMITS.interactiveBody) },
      ...(footer && { footer: { text: cut(footer, LIMITS.footer) } }),
      action: {
        button: cut(buttonLabel, LIMITS.listButton),
        sections: [{ title: cut(buttonLabel, LIMITS.rowTitle), rows: rows.slice(0, LIMITS.rows).map(({ id, title, description }) => ({ id: String(id).slice(0, 200), title: cut(title, LIMITS.rowTitle), ...(description && { description: cut(description, LIMITS.rowDescription) }) })) }]
      }
    }
  }),
  image: (to, link, caption = "") => ({ messaging_product: "whatsapp", recipient_type: "individual", to, type: "image", image: { link, ...(caption && { caption: cut(caption, LIMITS.caption) }) } }),
  // params fill the template body's {{1}}, {{2}}… in order.
  template: (to, name, language, params = []) => ({
    messaging_product: "whatsapp",
    to,
    type: "template",
    template: { name, language: { code: language }, ...(params.length && { components: [{ type: "body", parameters: params.map((text) => ({ type: "text", text: cut(text, 60) })) }] }) }
  }),
  read: (messageId) => ({ messaging_product: "whatsapp", status: "read", message_id: messageId })
};

export function createCloud({ fetchImpl = (...args) => fetch(...args) } = {}) {
  async function post(payload) {
    const url = `https://graph.facebook.com/${config.graphApiVersion}/${encodeURIComponent(config.whatsappPhoneNumberId)}/messages`;
    let response;
    try {
      response = await fetchImpl(url, {
        method: "POST",
        headers: { Authorization: `Bearer ${config.whatsappToken}`, "Content-Type": "application/json" },
        body: JSON.stringify(payload),
        signal: AbortSignal.timeout(20_000)
      });
    } catch (error) {
      throw new WhatsappError(`WhatsApp couldn't be reached: ${error.message}`);
    }
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
      const detail = data.error?.error_data?.details || data.error?.message || `HTTP ${response.status}`;
      throw new WhatsappError(`WhatsApp refused the message: ${detail}`, { status: response.status, code: data.error?.code });
    }
    return data;
  }
  // Each send returns the new message's id, for delivery updates.
  const send = async (payload) => (await post(payload)).messages?.[0]?.id ?? "";
  return {
    text: (to, body) => send(build.text(to, body)),
    buttons: (to, body, buttons, options) => send(build.buttons(to, body, buttons, options)),
    list: (to, body, buttonLabel, rows, options) => send(build.list(to, body, buttonLabel, rows, options)),
    image: (to, link, caption) => send(build.image(to, link, caption)),
    template: (to, name, language, params) => send(build.template(to, name, language, params)),
    markRead: (messageId) => post(build.read(messageId)).catch(() => {})
  };
}
