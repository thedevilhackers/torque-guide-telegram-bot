import test from "node:test";
import assert from "node:assert/strict";
import { createServer } from "node:http";

process.env.ADMIN_PASSWORD = "correct-horse-battery";

const { createApp } = await import("../src/web/app.js");
const { CONTENT, INDEX_PATHS } = await import("../src/web/content-pages.js");
const { openingHours } = await import("../src/web/seo.js");
const { getVehicle } = await import("../src/vehicles.js");
const { transact } = await import("../src/db.js");
const { validateSettings } = await import("../src/validation.js");
const { DEFAULT_SETTINGS } = await import("../src/seed-data.js");

async function startApp() {
  const server = createServer(createApp());
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  const base = `http://127.0.0.1:${server.address().port}`;
  const get = async (path) => {
    const response = await fetch(base + path, { headers: { "x-forwarded-for": "10.9.1.1" } });
    return { status: response.status, headers: response.headers, text: await response.text() };
  };
  return { get, close: () => server.close() };
}

const tag = (html, name) => html.match(new RegExp(`<${name}[^>]*>([\\s\\S]*?)</${name}>`))?.[1]?.trim();
const meta = (html, name) => html.match(new RegExp(`<meta name="${name}" content="([^"]*)"`))?.[1];
const blocks = (html) => [...html.matchAll(/<script type="application\/ld\+json">([\s\S]*?)<\/script>/g)].map(([, json]) => JSON.parse(json));
const decode = (text) => text.replace(/&amp;/g, "&").replace(/&#39;/g, "'").replace(/&quot;/g, '"');

test("every service, area, guide and the About page renders with unique, search-sized titles", async (t) => {
  const { get, close } = await startApp();
  t.after(close);
  const titles = new Set();
  const descriptions = new Set();
  for (const page of [...CONTENT.map((entry) => entry.path), INDEX_PATHS.services, INDEX_PATHS.guides]) {
    const response = await get(page);
    assert.equal(response.status, 200, page);
    const title = decode(tag(response.text, "title"));
    const description = decode(meta(response.text, "description"));
    assert.ok(title.length <= 75, `${page} title is ${title.length} characters`);
    assert.ok(description.length >= 70 && description.length <= 170, `${page} description is ${description.length} characters`);
    assert.ok(!titles.has(title), `duplicate title ${title}`);
    assert.ok(!descriptions.has(description), `duplicate description on ${page}`);
    titles.add(title);
    descriptions.add(description);
    assert.equal((response.text.match(/<h1[\s>]/g) ?? []).length, 1, `${page} has one h1`);
    assert.match(response.text, new RegExp(`<link rel="canonical" href="[^"]*${page.replace(/\//g, "\\/")}">`), page);
    assert.doesNotMatch(response.text, /\{\{|undefined|NaN/, page);
    assert.ok(blocks(response.text).length >= 2, `${page} has structured data`);
  }
});

test("pages carry the right structured data for their kind", async (t) => {
  const { get, close } = await startApp();
  t.after(close);
  const types = async (path) => blocks((await get(path)).text).map((block) => block["@type"]);

  assert.deepEqual(await types("/ecu-remapping-ranchi"), ["AutoRepair", "BreadcrumbList", "Service", "FAQPage"]);
  assert.deepEqual(await types("/guides/what-is-ecu-remapping"), ["AutoRepair", "BreadcrumbList", "Article", "FAQPage"]);
  assert.deepEqual(await types("/about"), ["AutoRepair", "BreadcrumbList", "AboutPage"]);
  assert.deepEqual(await types("/guides"), ["AutoRepair", "BreadcrumbList", "ItemList"]);

  const ethanol = blocks((await get("/ethanol-tuning")).text);
  assert.deepEqual(ethanol.find((block) => block["@type"] === "Service").areaServed, [{ "@type": "Country", name: "India" }]);
  const jamshedpur = blocks((await get("/car-tuning-jamshedpur")).text);
  assert.equal(jamshedpur.find((block) => block["@type"] === "Service").areaServed[0].name, "Jamshedpur");
  assert.deepEqual(jamshedpur.find((block) => block["@type"] === "BreadcrumbList").itemListElement.map((item) => item.name), ["Home", "Car tuning in Jharkhand", "Car tuning and ECU remapping for Jamshedpur"]);

  const article = blocks((await get("/guides/how-to-choose-a-car-tuner")).text).find((block) => block["@type"] === "Article");
  assert.equal(article.datePublished, "2026-12-26");
  assert.equal(article.inLanguage, "en-IN");
});

test("the business entity lists opening hours and every service page", async (t) => {
  const { get, close } = await startApp();
  t.after(close);
  const business = blocks((await get("/about")).text)[0];
  assert.deepEqual(business.openingHoursSpecification, [{ "@type": "OpeningHoursSpecification", dayOfWeek: ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"], opens: "09:00", closes: "18:00" }]);
  const offered = business.hasOfferCatalog.itemListElement.map((offer) => new URL(offer.itemOffered.url).pathname);
  for (const path of offered) assert.equal((await get(path)).status, 200, path);
  assert.ok(offered.includes("/ethanol-tuning"));

  assert.equal(openingHours("Mon-Fri 8:30-17:00")[0].opens, "08:30");
  assert.equal(openingHours("By appointment"), null, "wording that isn't a time range is left out, not guessed");
});

test("internal links on the new pages all work, and car links point at real cars", async (t) => {
  const { get, close } = await startApp();
  t.after(close);
  const seen = new Set();
  for (const page of CONTENT) {
    for (const id of page.cars ?? []) assert.ok(getVehicle(id)?.tunable, `${page.path} links to missing car ${id}`);
    const { text } = await get(page.path);
    for (const [, href] of text.matchAll(/href="(\/[^"#?]*)/g)) {
      if (seen.has(href)) continue;
      seen.add(href);
      assert.ok((await get(href)).status < 400, `${page.path} links to ${href}`);
    }
  }
});

test("the sitemap lists every new page with a last-modified date, and llms.txt summarises the site", async (t) => {
  const { get, close } = await startApp();
  t.after(close);
  const sitemap = (await get("/sitemap.xml")).text;
  for (const page of CONTENT) assert.match(sitemap, new RegExp(`${page.path}</loc><lastmod>\\d{4}-\\d{2}-\\d{2}</lastmod>`), page.path);
  assert.match(sitemap, /\/guides<\/loc><lastmod>/);

  const llms = await get("/llms.txt");
  assert.equal(llms.status, 200);
  assert.match(llms.headers.get("content-type"), /text\/plain/);
  assert.match(llms.text, /^# Unity Performance/);
  assert.match(llms.text, /\/ethanol-tuning\)/);
  assert.match(llms.text, /\/guides\/what-is-ecu-remapping\)/);
  assert.match(llms.text, /never removed or disabled/);
});

test("Search Console and Bing codes appear on every kind of page once saved", async (t) => {
  const { get, close } = await startApp();
  t.after(close);
  for (const path of ["/", "/about", "/tuning"]) assert.doesNotMatch((await get(path)).text, /google-site-verification|msvalidate/, path);

  const pasted = validateSettings({ ...DEFAULT_SETTINGS, googleSiteVerification: '<meta name="google-site-verification" content="AbC123_xyz-987654" />', bingSiteVerification: "0123456789ABCDEF0123456789ABCDEF" });
  assert.equal(pasted.googleSiteVerification, "AbC123_xyz-987654", "the whole pasted tag is reduced to its code");
  assert.throws(() => validateSettings({ ...DEFAULT_SETTINGS, googleSiteVerification: 'abc"><script>' }), /verification tag/);

  transact((data) => Object.assign(data.settings, { googleSiteVerification: pasted.googleSiteVerification, bingSiteVerification: pasted.bingSiteVerification }));
  t.after(() => transact((data) => Object.assign(data.settings, { googleSiteVerification: "", bingSiteVerification: "" })));
  for (const path of ["/", "/car-tuning-ranchi", "/about", "/tuning", "/tuning/toyota-fortuner-28", "/guides"]) {
    const { text } = await get(path);
    assert.match(text, /<meta name="google-site-verification" content="AbC123_xyz-987654">/, path);
    assert.match(text, /<meta name="msvalidate.01" content="0123456789ABCDEF0123456789ABCDEF">/, path);
  }
});

test("content stays honest: no dyno claims, no emissions deletes offered, no superlatives", () => {
  const text = JSON.stringify(CONTENT);
  const claims = JSON.stringify(CONTENT.filter((page) => page.path !== "/guides/how-to-choose-a-car-tuner"));
  assert.doesNotMatch(text, /dyno-proven|dyno tested|on our dyno/i);
  // "Best" only ever describes a choice ("the best balance for road cars"), never the business itself;
  // the guide on how to choose a tuner asks the question, so it's left out.
  assert.doesNotMatch(claims, /\b(best|no\.? ?1|number one|#1|top)\b (car )?(tuner|tuning|workshop|garage|remap|detailing|ceramic)/i);
  assert.doesNotMatch(text, /\b(no\.? ?1|number one|#1)\b/i);
  assert.doesNotMatch(text, /(we|we'll|we can) (remove|delete|disable) (the )?(dpf|egr|adblue|catalyst|cat)/i);
});
