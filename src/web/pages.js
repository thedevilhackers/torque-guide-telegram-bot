import { readFileSync, statSync } from "node:fs";
import { join } from "node:path";
import { settings } from "../db.js";
import { isHttps } from "./http.js";
import { CARS_PATH, carPaths } from "./car-pages.js";
import { CITY_PAGES, faqHtml, founderHtml, structuredData, verificationTags } from "./seo.js";
import { CONTENT, INDEX_PATHS, SERVICES, contentSitemap, linkLabel } from "./content-pages.js";
import { GUIDES } from "./content/guides.js";

// The website's pages, sent with the site's full address filled in (link previews and search
// engines need absolute links) and the business details as structured data for search engines.

const pageCache = new Map();

// The address the site is reached on: the one set in the admin panel or by the installer, else the
// address this request came in on.
export function siteOrigin(req) {
  const configured = settings().siteUrl || process.env.PUBLIC_URL || process.env.RENDER_EXTERNAL_URL || "";
  if (/^https?:\/\/[^\s/]+$/.test(configured.replace(/\/+$/, ""))) return configured.replace(/\/+$/, "");
  const host = String(req.headers.host ?? "");
  return `${isHttps(req) ? "https" : "http"}://${/^[A-Za-z0-9.-]+(:\d+)?$/.test(host) ? host : "localhost"}`;
}

export function renderPage(req, root, page) {
  const file = join(root, page);
  const { mtimeMs } = statSync(file);
  let cached = pageCache.get(file);
  if (!cached || cached.mtimeMs !== mtimeMs) {
    cached = { mtimeMs, html: readFileSync(file, "utf8") };
    pageCache.set(file, cached);
  }
  const origin = siteOrigin(req);
  return cached.html
    .replaceAll("%ORIGIN%", origin)
    .replace("<!--structured-data-->", () => structuredData(origin, page))
    .replace("<!--faq-->", () => faqHtml(page))
    .replace("<!--founder-->", () => founderHtml())
    .replace("</head>", () => `${verificationTags()}\n</head>`);
}

export function robotsTxt(req) {
  return ["User-agent: *", "Disallow: /admin", "Disallow: /api/", `Sitemap: ${siteOrigin(req)}/sitemap.xml`, ""].join("\n");
}

export function sitemapXml(req) {
  const origin = siteOrigin(req).replace(/&/g, "&amp;");
  const paths = ["/", ...Object.values(CITY_PAGES).map((city) => city.path), "/offers", "/mechanics", "/refer", "/franchise", "/files", "/tools", "/shop", "/privacy", CARS_PATH, ...carPaths()];
  const entries = [...paths.map((path) => ({ path })), ...contentSitemap()];
  const urls = entries.map(({ path, lastmod }) => `  <url><loc>${origin}${path}</loc>${lastmod ? `<lastmod>${lastmod}</lastmod>` : ""}</url>`).join("\n");
  return `<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n${urls}\n</urlset>\n`;
}

// /llms.txt: a plain summary of the business and its key pages, which AI assistants and AI search
// engines read to answer questions about it (llmstxt.org).
export function llmsTxt(req) {
  const origin = siteOrigin(req);
  const current = settings();
  const link = (path, note = "") => `- [${linkLabel(path)}](${origin}${path})${note ? `: ${note}` : ""}`;
  return [
    `# ${current.businessName}`,
    "",
    `> ${current.businessName} (Unity Motorsports Performance) is a car tuning and car care workshop in Argora, Ranchi, Jharkhand, India: Stage 1, 2 and 3 ECU remapping for petrol and diesel cars, gearbox (TCU) tuning, ethanol tuning from E20 to E85, diagnostics, ceramic coating, detailing and servicing, plus an online tuning file service for workshops across India.`,
    "",
    `- Address: ${current.address || "Argora, Ranchi, Jharkhand"}`,
    `- Hours: ${current.hours || "Mon–Sat 9:00–18:00"}`,
    current.phone ? `- Phone and WhatsApp: ${current.phone}` : null,
    `- How it works: a health check before every tune, the original ECU file saved, every file built for the car and checked with road logs. Power figures are estimates for healthy, standard cars; no dyno is used. Emissions equipment (catalyst, DPF, EGR, AdBlue), immobilisers and safety systems are never removed or disabled.`,
    "",
    "## Services",
    ...SERVICES.map((page) => link(page.path, page.description)),
    link("/files", "Tuning files for tuners and workshops anywhere in India."),
    "",
    "## Cars",
    link("/tuning", "Every car model tuned, each with estimated Stage 1–3 power and torque."),
    "",
    "## Areas",
    ...["/car-tuning-ranchi", ...CONTENT.filter((page) => page.kind === "city").map((page) => page.path), "/car-tuning-kolkata", "/car-tuning-shillong"].map((path) => link(path)),
    "",
    "## Guides",
    ...GUIDES.map((page) => link(page.path, page.description)),
    "",
    "## Company",
    link("/about"),
    link(INDEX_PATHS.services),
    link("/franchise", "Open a Unity Performance franchise workshop."),
    link("/refer", "Refer & earn."),
    ""
  ].filter((line) => line !== null).join("\n").replace(/\n{3,}/g, "\n\n");
}
