// Ad tracking: the Meta Pixel and Google tag (Analytics and Ads), loaded only when their IDs are set in
// the admin panel (Settings → Ads & tracking). They let the ads reach people again who visited the site,
// looked at a car or tapped WhatsApp, and count which ads bring enquiries.
//
// Only what happened is sent (a page view, "tapped WhatsApp", the car's name); never a name, phone
// number, email or anything typed into a form.

let meta = false;
let google = false;
let adsConversion = "";

function loadScript(src) {
  const script = document.createElement("script");
  script.async = true;
  script.src = src;
  document.head.append(script);
}

function startMeta(id) {
  if (!window.fbq) {
    // The queue Meta's own snippet sets up: calls made before fbevents.js arrives are replayed by it.
    const fbq = function () {
      if (fbq.callMethod) fbq.callMethod.apply(fbq, arguments);
      else fbq.queue.push(arguments);
    };
    fbq.push = fbq;
    fbq.loaded = true;
    fbq.version = "2.0";
    fbq.queue = [];
    window.fbq = fbq;
    window._fbq ??= fbq;
    loadScript("https://connect.facebook.net/en_US/fbevents.js");
  }
  window.fbq("init", id);
  window.fbq("track", "PageView");
  meta = true;
}

function startGoogle(ids) {
  window.dataLayer = window.dataLayer || [];
  window.gtag = function () {
    window.dataLayer.push(arguments);
  };
  window.gtag("js", new Date());
  for (const id of ids) window.gtag("config", id);
  loadScript(`https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(ids[0])}`);
  google = true;
}

const isWhatsappLink = (link) => /^https:\/\/(wa\.me|api\.whatsapp\.com)\//.test(link.href);

export function startTracking(settings = {}) {
  if (/^\/admin/.test(location.pathname)) return;
  const pixel = String(settings.metaPixelId ?? "");
  const analytics = String(settings.googleAnalyticsId ?? "");
  const ads = String(settings.googleAdsId ?? "");
  if (/^\d{10,20}$/.test(pixel)) startMeta(pixel);
  const googleIds = [analytics, ads].filter((id) => /^(G|AW)-[A-Z0-9]{4,20}$/.test(id));
  if (googleIds.length) startGoogle(googleIds);
  if (ads && settings.googleAdsLeadLabel && /^[A-Za-z0-9_-]{4,40}$/.test(settings.googleAdsLeadLabel)) adsConversion = `${ads}/${settings.googleAdsLeadLabel}`;
  // Every WhatsApp button on the site, including ones added later, counts as a contact.
  document.addEventListener("click", (event) => {
    const link = event.target.closest?.("a[href]");
    if (link && isWhatsappLink(link)) track("contact", { place: link.dataset.track || "" });
  });
}

const fbq = (...args) => meta && window.fbq?.(...args);
const gtag = (...args) => google && window.gtag?.(...args);

// track("contact"), track("lead", { form }), track("view_car", { name }), track("search", { query }),
// track("order", { value, currency }), track("signup").
export function track(event, data = {}) {
  try {
    if (event === "contact") {
      fbq("track", "Contact");
      gtag("event", "contact", { method: "WhatsApp", ...(data.place && { place: data.place }) });
      if (adsConversion) gtag("event", "conversion", { send_to: adsConversion });
    } else if (event === "lead") {
      fbq("track", "Lead", { content_category: data.form || "enquiry" });
      gtag("event", "generate_lead", { form: data.form || "enquiry" });
      if (adsConversion) gtag("event", "conversion", { send_to: adsConversion });
    } else if (event === "view_car") {
      fbq("track", "ViewContent", { content_name: data.name, content_category: "car" });
      gtag("event", "view_item", { items: [{ item_name: data.name, item_category: "car" }] });
    } else if (event === "search") {
      fbq("track", "Search", { search_string: data.query });
      gtag("event", "search", { search_term: data.query });
    } else if (event === "order") {
      fbq("track", "InitiateCheckout", { value: data.value, currency: data.currency });
      gtag("event", "begin_checkout", { value: data.value, currency: data.currency });
    } else if (event === "signup") {
      fbq("track", "CompleteRegistration");
      gtag("event", "sign_up", { method: "file service" });
    }
  } catch {
    // Tracking must never break the page.
  }
}
