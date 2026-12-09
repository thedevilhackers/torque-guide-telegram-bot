import test from "node:test";
import assert from "node:assert/strict";
import { createServer } from "node:http";

process.env.ADMIN_PASSWORD = "correct-horse-battery";

const { createApp } = await import("../src/web/app.js");
const { carFaqs, carLabel, carPath, carPaths, vehicleBySlug } = await import("../src/web/car-pages.js");
const { getVehicle, vehicleEntries } = await import("../src/vehicles.js");
const { transact } = await import("../src/db.js");

async function startApp() {
  const server = createServer(createApp());
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  const base = `http://127.0.0.1:${server.address().port}`;
  const get = async (path) => {
    const response = await fetch(base + path, { headers: { "x-forwarded-for": "10.9.0.1" } });
    return { status: response.status, headers: response.headers, text: await response.text() };
  };
  return { get, close: () => server.close() };
}

const tag = (html, name) => html.match(new RegExp(`<${name}[^>]*>([\\s\\S]*?)</${name}>`))?.[1];

test("every car in the database has its own page with a unique title and heading", async (t) => {
  const { get, close } = await startApp();
  t.after(close);
  const titles = new Set();
  const headings = new Set();
  for (const path of carPaths()) {
    const page = await get(path);
    assert.equal(page.status, 200, path);
    const title = tag(page.text, "title");
    assert.ok(!titles.has(title), `duplicate title ${title}`);
    titles.add(title);
    const heading = tag(page.text, "h1");
    assert.ok(!headings.has(heading), `duplicate heading ${heading}`);
    headings.add(heading);
    assert.doesNotMatch(page.text, /\{\{|undefined|NaN/, path);
    for (const [, block] of page.text.matchAll(/<script type="application\/ld\+json">([\s\S]*?)<\/script>/g)) assert.doesNotThrow(() => JSON.parse(block), path);
  }
  assert.equal(titles.size, vehicleEntries().length);
});

test("a car page shows the car's own figures, a WhatsApp booking link and the right canonical address", async (t) => {
  const { get, close } = await startApp();
  t.after(close);
  const page = await get("/tuning/toyota-fortuner-28");
  assert.equal(page.status, 200);
  assert.match(tag(page.text, "title"), /Fortuner 2\.8 ECU Tuning in Ranchi: 204 → 235 hp/);
  assert.match(page.text, /<link rel="canonical" href="http:\/\/[^"]+\/tuning\/toyota-fortuner-28">/);
  assert.match(page.text, /<td>235 hp<\/td><td>580 Nm<\/td>/);
  assert.match(page.text, /href="https:\/\/wa\.me\/918709647229\?text=[^"]*Fortuner/);
  assert.match(page.text, /og:image" content="[^"]+\/api\/vehicles\/toyota_fortuner_28\/graph\.png\?stage=1"/);
  const faq = JSON.parse([...page.text.matchAll(/<script type="application\/ld\+json">([\s\S]*?)<\/script>/g)].map(([, json]) => json).find((json) => json.includes("FAQPage")));
  assert.equal(faq.mainEntity.length, carFaqs(getVehicle("toyota_fortuner_28")).length);
  // A diesel page answers the emissions question; nothing promises a price or a dyno.
  assert.match(page.text, /Do you remove DPF, EGR or AdBlue systems\?/);
  assert.doesNotMatch(page.text, /dyno/i);
});

test("unknown cars are a 404, and the list and sitemap include every car", async (t) => {
  const { get, close } = await startApp();
  t.after(close);
  assert.equal((await get("/tuning/not-a-car")).status, 404);
  const list = await get("/tuning");
  assert.equal(list.status, 200);
  for (const entry of vehicleEntries()) assert.ok(list.text.includes(`href="${carPath(entry.id)}"`), entry.id);
  const sitemap = await get("/sitemap.xml");
  assert.ok(sitemap.text.includes("/tuning</loc>"));
  for (const path of carPaths()) assert.ok(sitemap.text.includes(`${path}</loc>`), path);
});

test("names from the admin panel are escaped, and a car added there gets a page at once", async (t) => {
  const { get, close } = await startApp();
  t.after(close);
  const base = getVehicle("toyota_fortuner_28");
  const entry = vehicleEntries().find((item) => item.id === "toyota_fortuner_28");
  transact((data) => data.vehicles.push({ ...structuredClone(entry), id: "toyota_test_x", model: 'Test <script>alert(1)</script> "X"', generation: "" }));
  t.after(() => transact((data) => (data.vehicles = data.vehicles.filter((item) => item.id !== "toyota_test_x"))));
  const page = await get("/tuning/toyota-test-x");
  assert.equal(page.status, 200);
  assert.doesNotMatch(page.text, /<script>alert/);
  assert.match(page.text, /Test &lt;script&gt;alert\(1\)&lt;\/script&gt; &quot;X&quot;/);
  assert.equal(vehicleBySlug("toyota-test-x").id, "toyota_test_x");
  assert.equal(base.model, "Fortuner 2.8");
});

test("two generations of the same model get different names", () => {
  const twins = vehicleEntries().filter((entry) => entry.brand === "hyundai" && entry.model === "Creta Turbo").map((entry) => carLabel(getVehicle(entry.id)));
  assert.equal(twins.length, 2);
  assert.notEqual(twins[0], twins[1]);
});

test("maintenance mode hides car pages from visitors", async (t) => {
  const { get, close } = await startApp();
  t.after(close);
  transact((data) => (data.settings.maintenanceMode = true));
  t.after(() => transact((data) => (data.settings.maintenanceMode = false)));
  assert.equal((await get("/tuning/toyota-fortuner-28")).status, 503);
  assert.equal((await get("/tuning")).status, 503);
});
