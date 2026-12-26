import { settings } from "../db.js";
import { getVehicle, stageFigures } from "../vehicles.js";
import { carPath, fill } from "./car-pages.js";
import { ABOUT_PAGE, CITY_CONTENT, JHARKHAND_HUB } from "./content/places.js";
import { GUIDES } from "./content/guides.js";
import { SERVICE_PAGES } from "./content/services.js";
import { siteOrigin } from "./pages.js";
import { business, faqData, jsonLd } from "./seo.js";

// Pages built from the content modules: services (/ecu-remapping-ranchi …), places (/car-tuning-
// jamshedpur, /car-tuning-jharkhand), guides (/guides/…), /about, and the /services and /guides lists.
// They share the car pages' template, so menu and footer match the rest of the site.

const escapeHtml = (value) => String(value ?? "").replace(/[&<>"']/g, (char) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[char]);

export const SERVICES = SERVICE_PAGES.map((page) => ({ ...page, kind: "service" }));
export const PLACES = [JHARKHAND_HUB, ...CITY_CONTENT];
export const CONTENT = [...SERVICES, ...PLACES, ABOUT_PAGE, ...GUIDES];
export const CONTENT_BY_PATH = new Map(CONTENT.map((page) => [page.path, page]));
export const INDEX_PATHS = { services: "/services", guides: "/guides" };

// Labels for links to the site's other pages.
const SITE_LINKS = {
  "/": "Home", "/files": "Tuning file service", "/offers": "Offers", "/tuning": "Cars we tune", "/tools": "Tool support",
  "/franchise": "Franchise", "/refer": "Refer & earn", "/car-tuning-ranchi": "Car tuning in Ranchi", "/car-tuning-kolkata": "Car tuning for Kolkata",
  "/car-tuning-shillong": "Car tuning for Shillong", "/services": "All services", "/guides": "All guides", "/privacy": "Privacy"
};
const shortTitle = (page) => page.h1.replace(/\.$/, "");
export const linkLabel = (path) => (CONTENT_BY_PATH.has(path) ? shortTitle(CONTENT_BY_PATH.get(path)) : SITE_LINKS[path] ?? path);

function whatsappHref(text) {
  const number = String(settings().whatsappNumber ?? "").replace(/\D/g, "");
  return number ? `https://wa.me/${number}?text=${encodeURIComponent(text)}` : "";
}

function breadcrumbs(origin, trail) {
  return { "@context": "https://schema.org", "@type": "BreadcrumbList", itemListElement: trail.map(([name, path], index) => ({ "@type": "ListItem", position: index + 1, name, item: `${origin}${path}` })) };
}

function areaServed(page) {
  if (page.area === "India") return [{ "@type": "Country", name: "India" }];
  if (page.area === "Jharkhand") return [{ "@type": "State", name: "Jharkhand" }];
  if (page.area) return [{ "@type": "City", name: page.area }, { "@type": "State", name: page.region ?? "Jharkhand" }];
  return [{ "@type": "City", name: "Ranchi" }, { "@type": "State", name: "Jharkhand" }];
}

function trail(page) {
  if (page.kind === "guide") return [["Home", "/"], ["Guides", "/guides"], [shortTitle(page), page.path]];
  if (page.kind === "service") return [["Home", "/"], ["Services", "/services"], [shortTitle(page), page.path]];
  if (page.kind === "city" && page.path !== JHARKHAND_HUB.path) return [["Home", "/"], ["Car tuning in Jharkhand", JHARKHAND_HUB.path], [shortTitle(page), page.path]];
  return [["Home", "/"], [shortTitle(page), page.path]];
}

function pageData(origin, page) {
  const url = `${origin}${page.path}`;
  const blocks = [business(origin), breadcrumbs(origin, trail(page))];
  if (page.kind === "guide") {
    blocks.push({
      "@context": "https://schema.org",
      "@type": "Article",
      headline: shortTitle(page),
      description: page.description,
      datePublished: page.published,
      dateModified: page.modified ?? page.published,
      inLanguage: "en-IN",
      image: `${origin}/brand/share.jpg`,
      author: { "@type": "Organization", name: settings().businessName, url: `${origin}/` },
      publisher: { "@id": `${origin}/#business` },
      mainEntityOfPage: url
    });
  } else if (page.kind === "about") {
    blocks.push({ "@context": "https://schema.org", "@type": "AboutPage", url, name: page.title, mainEntity: { "@id": `${origin}/#business` } });
  } else {
    blocks.push({ "@context": "https://schema.org", "@type": "Service", name: shortTitle(page), serviceType: page.serviceType, description: page.description, provider: { "@id": `${origin}/#business` }, areaServed: areaServed(page), url });
  }
  if (page.faqs?.length) blocks.push(faqData(page.faqs));
  return blocks.map(jsonLd).join("\n  ");
}

function sectionHtml(section) {
  const paragraphs = (section.p ?? []).map((text) => `<p>${escapeHtml(text)}</p>`).join("");
  const list = section.ul ? `<ul>${section.ul.map((item) => `<li>${escapeHtml(item)}</li>`).join("")}</ul>` : "";
  const steps = section.steps ? `<ol class="content-steps">${section.steps.map((item) => `<li>${escapeHtml(item)}</li>`).join("")}</ol>` : "";
  return `<h2>${escapeHtml(section.h)}</h2>${paragraphs}${list}${steps}`;
}

function carLinks(ids = []) {
  const cars = ids.map(getVehicle).filter((vehicle) => vehicle?.tunable);
  if (!cars.length) return "";
  return `<section class="section container" aria-labelledby="cars-title">
      <header class="section-head reveal"><p class="eyebrow">Estimated Stage 1 figures</p><h2 class="headline" id="cars-title">Popular cars we tune.</h2></header>
      <nav class="area-links reveal" aria-label="Popular cars">
          ${cars.map((vehicle) => `<a href="${carPath(vehicle.id)}">${escapeHtml(`${vehicle.brand} ${vehicle.model}`)} · ${vehicle.stock.hp} → ${stageFigures(vehicle, 1).hp} hp</a>`).join("\n          ")}
          <a href="/tuning">All cars we tune</a>
      </nav>
    </section>`;
}

function render(req, { page, main, title, description, path, data }) {
  const origin = siteOrigin(req);
  return fill({
    title: escapeHtml(title),
    description: escapeHtml(description),
    url: escapeHtml(`${origin}${path}`),
    image: escapeHtml(`${origin}/brand/share.jpg`),
    imageWidth: "1200",
    imageHeight: "630",
    imageAlt: escapeHtml(page ? shortTitle(page) : title),
    structuredData: data,
    main
  });
}

export function renderContentPage(req, path) {
  const page = CONTENT_BY_PATH.get(path);
  if (!page) return null;
  const origin = siteOrigin(req);
  const book = whatsappHref(page.cta ?? `Hello ${settings().businessName}, I have a question.`);
  const second = page.kind === "guide" ? ["/guides", "All guides"] : page.kind === "about" ? ["/services", "Our services"] : ["/#find", "Find your car"];
  const updated = page.kind === "guide" ? `<p class="content-meta reveal">Updated ${escapeHtml(new Date(`${page.modified ?? page.published}T00:00:00Z`).toLocaleDateString("en-IN", { day: "numeric", month: "long", year: "numeric", timeZone: "UTC" }))} · ${escapeHtml(settings().businessName)}, Ranchi</p>` : "";
  const images = page.images?.length
    ? `<section class="section container" aria-label="Our work"><div class="content-gallery reveal">${page.images.map((image) => `<figure><img src="${escapeHtml(image.src)}" alt="${escapeHtml(image.alt)}" loading="lazy" width="800" height="600"><figcaption>${escapeHtml(image.alt)}</figcaption></figure>`).join("")}</div></section>`
    : "";
  const faqs = page.faqs?.length
    ? `<section class="section container faq" id="faq" aria-labelledby="faq-title">
      <header class="section-head reveal"><p class="eyebrow">Questions</p><h2 class="headline" id="faq-title">Your questions.</h2></header>
      <div class="faq-list">
          ${page.faqs.map(([question, answer]) => `<details class="faq-item reveal"><summary>${escapeHtml(question)}</summary><p>${escapeHtml(answer)}</p></details>`).join("\n          ")}
      </div>
    </section>`
    : "";
  const related = page.related?.length
    ? `<section class="section container"><nav class="area-links reveal" aria-label="Related pages"><span class="area-links-label">Read next</span>${page.related.map((link) => `<a href="${escapeHtml(link)}">${escapeHtml(linkLabel(link))}</a>`).join("")}</nav></section>`
    : "";
  const main = `
    <section class="container tools-hero city-hero" aria-labelledby="page-title">
      <p class="eyebrow reveal">${escapeHtml(page.eyebrow ?? "")}</p>
      <h1 class="headline reveal" id="page-title">${escapeHtml(page.h1)}</h1>
      <p class="lead reveal">${escapeHtml(page.lead)}</p>
      ${updated}
      <div class="cta-row reveal">
        ${book ? `<a class="btn btn-whatsapp" href="${escapeHtml(book)}" target="_blank" rel="noopener" data-track="${escapeHtml(page.kind)}">Ask on WhatsApp</a>` : ""}
        <a class="link-arrow" href="${second[0]}">${second[1]}</a>
      </div>
    </section>
    <section class="section container"><div class="prose content-body">${page.sections.map(sectionHtml).join("")}</div></section>
    ${images}
    ${carLinks(page.cars)}
    ${faqs}
    ${related}`;
  return render(req, { page, main, title: page.title, description: page.description, path: page.path, data: pageData(origin, page) });
}

const cardList = (pages) => `<ul class="tool-grid content-cards">${pages.map((page) => `<li class="tool-card reveal"><h3><a href="${page.path}">${escapeHtml(shortTitle(page))}</a></h3><p>${escapeHtml(page.description)}</p></li>`).join("")}</ul>`;

export function renderIndex(req, kind) {
  const origin = siteOrigin(req);
  const guides = kind === "guides";
  const path = guides ? INDEX_PATHS.guides : INDEX_PATHS.services;
  const title = guides ? `Car Tuning Guides: Remapping, Stages, E20 & Care | ${settings().businessName}` : `Car Tuning & Car Care Services in Ranchi | ${settings().businessName}`;
  const description = guides
    ? "Plain-English guides to ECU remapping, Stage 1–3, E20 and ethanol tuning, diesel tuning, turbos, ceramic coating and looking after a tuned car."
    : "ECU remapping, Stage 1–3 tuning, diesel, gearbox and ethanol tuning, diagnostics, ceramic coating, detailing and servicing at our workshop in Argora, Ranchi.";
  const main = guides
    ? `
    <section class="container tools-hero city-hero" aria-labelledby="page-title">
      <p class="eyebrow reveal">Guides</p>
      <h1 class="headline reveal" id="page-title">Car tuning, explained.</h1>
      <p class="lead reveal">Straight answers to the questions people ask us every day, from our workshop in Ranchi. No jargon, no made-up numbers.</p>
    </section>
    <section class="section container">${cardList(GUIDES)}</section>`
    : `
    <section class="container tools-hero city-hero" aria-labelledby="page-title">
      <p class="eyebrow reveal">Services</p>
      <h1 class="headline reveal" id="page-title">What we do in Ranchi.</h1>
      <p class="lead reveal">ECU tuning, car care and diagnostics at one workshop in Argora, Ranchi, for drivers from across Jharkhand, and tuning files for workshops across India.</p>
    </section>
    <section class="section container">${cardList(SERVICES)}</section>
    <section class="section container" aria-labelledby="areas-title">
      <header class="section-head reveal"><p class="eyebrow">Areas</p><h2 class="headline" id="areas-title">Drivers come from across Jharkhand.</h2></header>
      ${cardList([...PLACES, ...[["/car-tuning-ranchi", "Car tuning in Ranchi", "Our workshop in Argora, Ranchi."], ["/car-tuning-kolkata", "Car tuning for Kolkata", "By appointment at our Ranchi workshop, or tuning files online."], ["/car-tuning-shillong", "Car tuning for Shillong", "By appointment at our Ranchi workshop, or tuning files online."]].map(([p, h1, d]) => ({ path: p, h1, description: d }))])}
    </section>`;
  const list = guides ? GUIDES : SERVICES;
  const data = [
    business(origin),
    breadcrumbs(origin, [["Home", "/"], [guides ? "Guides" : "Services", path]]),
    { "@context": "https://schema.org", "@type": "ItemList", itemListElement: list.map((page, index) => ({ "@type": "ListItem", position: index + 1, url: `${origin}${page.path}`, name: shortTitle(page) })) }
  ].map(jsonLd).join("\n  ");
  return render(req, { main, title, description, path, data });
}

// For the sitemap: every page here, with the date it last changed.
export const contentSitemap = () => [
  ...CONTENT.map((page) => ({ path: page.path, lastmod: page.modified ?? page.published })),
  { path: INDEX_PATHS.services, lastmod: SERVICES[0].published },
  { path: INDEX_PATHS.guides, lastmod: GUIDES[0].published }
];
