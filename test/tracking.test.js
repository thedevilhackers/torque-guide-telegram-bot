import test from "node:test";
import assert from "node:assert/strict";
import { createServer } from "node:http";

process.env.ADMIN_PASSWORD = "correct-horse-battery";

const { createApp } = await import("../src/web/app.js");
const { contentSecurityPolicy } = await import("../src/web/http.js");
const { validateSettings } = await import("../src/validation.js");
const { DEFAULT_SETTINGS } = await import("../src/seed-data.js");
const { transact } = await import("../src/db.js");

async function startApp() {
  const server = createServer(createApp());
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  const base = `http://127.0.0.1:${server.address().port}`;
  const get = async (path) => {
    const response = await fetch(base + path, { headers: { "x-forwarded-for": "10.8.0.1" } });
    return { status: response.status, csp: response.headers.get("content-security-policy"), body: await response.text() };
  };
  return { get, close: () => server.close() };
}

const IDS = { metaPixelId: "123456789012345", googleAnalyticsId: "G-ABC123XYZ9", googleAdsId: "AW-123456789", googleAdsLeadLabel: "AbC-D_efGh" };

test("tracking IDs are checked against the format each dashboard shows", () => {
  const valid = validateSettings({ ...DEFAULT_SETTINGS, ...IDS, googleAnalyticsId: "g-abc123xyz9" });
  assert.equal(valid.metaPixelId, IDS.metaPixelId);
  assert.equal(valid.googleAnalyticsId, "G-ABC123XYZ9");
  assert.equal(validateSettings({ ...DEFAULT_SETTINGS, metaPixelId: " 1234 5678 9012 345 " }).metaPixelId, "123456789012345");
  for (const [key, value] of [
    ["metaPixelId", "abc"],
    ["metaPixelId", "123"],
    ["googleAnalyticsId", "UA-12345-1"],
    ["googleAnalyticsId", "G-ABC'; script-src *"],
    ["googleAdsId", "AW-abc"],
    ["googleAdsLeadLabel", "a b<c>"]
  ]) {
    assert.throws(() => validateSettings({ ...DEFAULT_SETTINGS, [key]: value }), /should look like/, `${key}=${value}`);
  }
  const empty = validateSettings({ ...DEFAULT_SETTINGS });
  for (const key of Object.keys(IDS)) assert.equal(empty[key], "");
});

test("with no IDs set, no tracking host is allowed anywhere", async (t) => {
  const { get, close } = await startApp();
  t.after(close);
  for (const path of ["/", "/tuning/toyota-fortuner-28", "/admin", "/api/site"]) {
    const { csp } = await get(path);
    assert.doesNotMatch(csp, /facebook|google/, path);
  }
  assert.equal(contentSecurityPolicy(), (await get("/")).csp);
});

test("set IDs reach the pages and open the policy for their hosts, but never on the admin panel or API", async (t) => {
  const { get, close } = await startApp();
  t.after(close);
  transact((data) => Object.assign(data.settings, IDS));
  t.after(() => transact((data) => Object.assign(data.settings, { metaPixelId: "", googleAnalyticsId: "", googleAdsId: "", googleAdsLeadLabel: "" })));
  const site = JSON.parse((await get("/api/site")).body);
  for (const [key, value] of Object.entries(IDS)) assert.equal(site.settings[key], value);
  for (const path of ["/", "/tuning", "/offers", "/files"]) {
    const { csp } = await get(path);
    assert.match(csp, /script-src 'self' https:\/\/connect\.facebook\.net https:\/\/\*\.googletagmanager\.com/, path);
    assert.match(csp, /connect-src [^;]*https:\/\/www\.facebook\.com/, path);
    assert.match(csp, /connect-src [^;]*https:\/\/\*\.google-analytics\.com/, path);
  }
  for (const path of ["/admin", "/api/site"]) assert.doesNotMatch((await get(path)).csp, /facebook|google/, path);
});

test("only the Meta Pixel set opens only Meta's hosts", async (t) => {
  const { get, close } = await startApp();
  t.after(close);
  transact((data) => (data.settings.metaPixelId = IDS.metaPixelId));
  t.after(() => transact((data) => (data.settings.metaPixelId = "")));
  const { csp } = await get("/");
  assert.match(csp, /facebook/);
  assert.doesNotMatch(csp, /google/);
});

test("the privacy page explains the ad tracking and is linked from every page", async (t) => {
  const { get, close } = await startApp();
  t.after(close);
  const privacy = await get("/privacy");
  assert.equal(privacy.status, 200);
  assert.match(privacy.body, /Meta Pixel/);
  assert.match(privacy.body, /Google Analytics and Google Ads/);
  for (const path of ["/", "/tuning", "/tuning/toyota-fortuner-28", "/offers", "/franchise", "/files", "/car-tuning-ranchi"]) {
    assert.match((await get(path)).body, /href="\/privacy"/, path);
  }
  assert.match((await get("/sitemap.xml")).body, /\/privacy<\/loc>/);
});
