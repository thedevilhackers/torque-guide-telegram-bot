import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync, existsSync } from "node:fs";
import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";

const site = join(dirname(fileURLToPath(import.meta.url)), "..", "unitycarrier-site");
const pages = ["index.html", "login/index.html", "signup/index.html", "webphone/index.html"];

test("every local link and asset on the Unity Carrier website exists", () => {
  for (const page of pages) {
    const html = readFileSync(join(site, page), "utf8");
    const refs = [...html.matchAll(/(?:href|src)="(\/[^"#?]*)"/g)].map((m) => m[1]);
    for (const ref of refs) {
      if (ref.startsWith("/panel/")) continue; // MagnusBilling, already on the server
      const file = join(site, ref.endsWith("/") ? ref + "index.html" : ref);
      assert.ok(existsSync(file), `${page} links to ${ref}, which is missing`);
    }
  }
});

test("the home page has the four quick-access boxes", () => {
  const html = readFileSync(join(site, "index.html"), "utf8");
  const quick = html.slice(html.indexOf('<ul class="quick">'), html.indexOf("</ul>", html.indexOf('<ul class="quick">')));
  const titles = [...quick.matchAll(/<span class="qbox-title">([^<]+)<\/span>/g)].map((m) => m[1]);
  assert.deepEqual(titles, ["Log in", "Create account", "Top up", "Webphone"]);
});

test("in-page anchors on the home page point at real sections", () => {
  const html = readFileSync(join(site, "index.html"), "utf8");
  for (const [, id] of html.matchAll(/href="#([\w-]+)"/g)) {
    assert.ok(html.includes(`id="${id}"`), `#${id} has no matching section`);
  }
});

test("site settings use the panel path and Telegram bot Unity Carrier gave", () => {
  const config = readFileSync(join(site, "uc-assets/config.js"), "utf8");
  assert.match(config, /panelPath: "\/panel\/"/);
  assert.match(config, /telegramBot: "UNITYPAYMENT_BOT"/);
  assert.match(config, /founded: 2020/);
  assert.match(config, /basedIn: "United States"/);
});

test("sign-up asks for a Telegram username and activates the account through the gateway add-on", () => {
  const html = readFileSync(join(site, "signup/index.html"), "utf8");
  assert.match(html, /<input[^>]+id="telegram"[^>]+required/);
  assert.match(html, /addon\("activate_telegram", \{ telegram: tg\.handle \}\)/);
  assert.match(html, /addon\("activation_status", \{\}\)/);
  const config = readFileSync(join(site, "uc-assets/config.js"), "utf8");
  assert.match(config, /panelAddonPath: "\/pay\/panel\/"/);
  const js = readFileSync(join(site, "uc-assets/site.js"), "utf8");
  assert.ok(js.includes('"/uc-assets/vendor/qrcode.js"') && existsSync(join(site, "uc-assets/vendor/qrcode.js")), "QR code library is bundled");
});

test("login and sign-up send the password hash in capitals, like MagnusBilling's own login", () => {
  const js = readFileSync(join(site, "uc-assets/site.js"), "utf8");
  assert.match(js, /UC\.panelHash = function/);
  assert.match(js, /h\.toUpperCase\(\)/);
  assert.match(readFileSync(join(site, "login/index.html"), "utf8"), /UC\.panelHash\(password\)/);
  assert.match(readFileSync(join(site, "signup/index.html"), "utf8"), /UC\.panelHash\(password\)/);
});
