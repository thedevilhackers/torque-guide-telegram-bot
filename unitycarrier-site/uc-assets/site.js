/* Unity Carrier website: shared behaviour and MagnusBilling panel helpers. */
(function () {
  "use strict";

  var cfg = window.UC_CONFIG || {};
  var UC = (window.UC = window.UC || {});
  var root = document.documentElement;
  var reduceMotion = window.matchMedia && matchMedia("(prefers-reduced-motion: reduce)").matches;
  UC.cfg = cfg;

  // ---------------------------------------------------------------- settings

  function panelPath() {
    var path = String(cfg.panelPath || "/panel/");
    if (path.charAt(0) !== "/") path = "/" + path;
    if (path.charAt(path.length - 1) !== "/") path += "/";
    return path;
  }
  UC.panelPath = panelPath;
  UC.panelUrl = function (route) { return panelPath() + "index.php" + (route ? "/" + route : ""); };
  UC.wssUrl = function () {
    return cfg.webphoneWss || "wss://" + (cfg.webphoneDomain || location.hostname) + ":8089/ws";
  };
  UC.sipDomain = function () { return cfg.webphoneDomain || location.hostname; };

  var links = {
    panel: function () { return panelPath(); },
    portal: function () { return UC.portalPath(); },
    pay: function () { return cfg.payUrl; },
    terms: function () { return cfg.termsUrl; },
    "terms-emergency": function () { return cfg.termsUrl && cfg.termsUrl + "#emergency"; },
    telegram: function () { return cfg.telegramBot && "https://t.me/" + cfg.telegramBot; },
    // The bot's "Panel password" menu (reset a forgotten password from the connected Telegram).
    telegramPassword: function () { return cfg.telegramBot && "https://t.me/" + cfg.telegramBot + "?start=pw"; }
  };
  var texts = {
    brand: function () { return cfg.brand; },
    founded: function () { return cfg.founded; },
    basedIn: function () { return cfg.basedIn; },
    telegram: function () { return cfg.telegramBot && "@" + cfg.telegramBot; },
    sipServer: function () { return cfg.sipServer; },
    sipPort: function () { return cfg.sipPort; },
    wss: function () { return UC.wssUrl(); },
    year: function () { return new Date().getFullYear(); }
  };
  function applyConfig() {
    var i, el, value;
    var linkEls = document.querySelectorAll("[data-link]");
    for (i = 0; i < linkEls.length; i += 1) {
      el = linkEls[i];
      value = links[el.getAttribute("data-link")] && links[el.getAttribute("data-link")]();
      if (value) el.setAttribute("href", value);
    }
    var textEls = document.querySelectorAll("[data-text]");
    for (i = 0; i < textEls.length; i += 1) {
      el = textEls[i];
      value = texts[el.getAttribute("data-text")] && texts[el.getAttribute("data-text")]();
      if (value !== undefined && value !== null && value !== "") el.textContent = value;
    }
    // Lines about optional bot features are hidden when config.js turns that feature off.
    var features = cfg.features || {};
    var featureEls = document.querySelectorAll("[data-feature]");
    for (i = 0; i < featureEls.length; i += 1) {
      el = featureEls[i];
      if (features[el.getAttribute("data-feature")] === false) el.hidden = true;
    }
  }

  // ---------------------------------------------------------------- small helpers

  UC.escape = function (value) {
    return String(value).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  };

  var toastEl;
  var toastTimer;
  UC.toast = function (message) {
    if (!toastEl) {
      toastEl = document.createElement("div");
      toastEl.className = "toast";
      toastEl.setAttribute("role", "status");
      toastEl.setAttribute("aria-live", "polite");
      document.body.appendChild(toastEl);
    }
    toastEl.textContent = message;
    toastEl.classList.add("show");
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toastEl.classList.remove("show"); }, 2200);
  };

  UC.copy = function (text) {
    function fallback() {
      var area = document.createElement("textarea");
      area.value = text;
      area.setAttribute("readonly", "");
      area.style.position = "fixed";
      area.style.opacity = "0";
      document.body.appendChild(area);
      area.select();
      var ok = false;
      try { ok = document.execCommand("copy"); } catch (e) { ok = false; }
      document.body.removeChild(area);
      return ok;
    }
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text).then(function () { return true; }, fallback);
    }
    return Promise.resolve(fallback());
  };

  var icons = {
    error: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/></svg>',
    success: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/></svg>',
    warn: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 3 2 20h20L12 3z"/><path d="M12 10v4M12 17h.01"/></svg>',
    info: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>'
  };
  // Shows a message box. html must already be escaped.
  UC.notice = function (el, type, html) {
    if (!html) { el.hidden = true; el.innerHTML = ""; return; }
    el.className = "notice " + type;
    el.setAttribute("role", type === "error" ? "alert" : "status");
    el.innerHTML = icons[type] + "<div>" + html + "</div>";
    el.hidden = false;
  };

  UC.busy = function (button, on, label) {
    if (on) {
      button.dataset.label = button.innerHTML;
      button.disabled = true;
      button.setAttribute("aria-busy", "true");
      button.innerHTML = '<span class="spinner" aria-hidden="true"></span><span>' + UC.escape(label || "Please wait…") + "</span>";
    } else {
      button.disabled = false;
      button.removeAttribute("aria-busy");
      if (button.dataset.label) button.innerHTML = button.dataset.label;
    }
  };

  // Field error helpers for forms.
  UC.fieldError = function (input, message) {
    var id = input.id + "-error";
    var el = document.getElementById(id);
    if (!el) {
      el = document.createElement("p");
      el.className = "field-error";
      el.id = id;
      var field = input.closest(".field") || input.parentNode;
      field.appendChild(el);
    }
    var described = (input.getAttribute("aria-describedby") || "").split(" ").filter(Boolean);
    if (message) {
      el.textContent = message;
      el.hidden = false;
      input.setAttribute("aria-invalid", "true");
      if (described.indexOf(id) < 0) described.push(id);
    } else {
      el.textContent = "";
      el.hidden = true;
      input.removeAttribute("aria-invalid");
      described = described.filter(function (x) { return x !== id; });
    }
    if (described.length) input.setAttribute("aria-describedby", described.join(" "));
    else input.removeAttribute("aria-describedby");
  };

  // ---------------------------------------------------------------- SHA-1 (MagnusBilling sends SHA-1 of the password)

  function utf8(text) {
    if (window.TextEncoder) return new TextEncoder().encode(text);
    var s = unescape(encodeURIComponent(text));
    var out = new Uint8Array(s.length);
    for (var i = 0; i < s.length; i += 1) out[i] = s.charCodeAt(i);
    return out;
  }
  function hex(words) {
    return words.map(function (v) { return ("00000000" + (v >>> 0).toString(16)).slice(-8); }).join("");
  }
  function sha1Js(bytes) {
    var length = bytes.length;
    var total = Math.ceil((length + 9) / 64) * 64;
    var buf = new Uint8Array(total);
    buf.set(bytes);
    buf[length] = 0x80;
    var view = new DataView(buf.buffer);
    view.setUint32(total - 8, Math.floor(length / 0x20000000));
    view.setUint32(total - 4, (length * 8) >>> 0);
    var h = [0x67452301, 0xefcdab89, 0x98badcfe, 0x10325476, 0xc3d2e1f0];
    var w = new Uint32Array(80);
    for (var off = 0; off < total; off += 64) {
      var i;
      for (i = 0; i < 16; i += 1) w[i] = view.getUint32(off + i * 4);
      for (i = 16; i < 80; i += 1) {
        var x = w[i - 3] ^ w[i - 8] ^ w[i - 14] ^ w[i - 16];
        w[i] = (x << 1) | (x >>> 31);
      }
      var a = h[0], b = h[1], c = h[2], d = h[3], e = h[4];
      for (i = 0; i < 80; i += 1) {
        var f, k;
        if (i < 20) { f = (b & c) | (~b & d); k = 0x5a827999; }
        else if (i < 40) { f = b ^ c ^ d; k = 0x6ed9eba1; }
        else if (i < 60) { f = (b & c) | (b & d) | (c & d); k = 0x8f1bbcdc; }
        else { f = b ^ c ^ d; k = 0xca62c1d6; }
        var t = (((a << 5) | (a >>> 27)) + f + e + k + w[i]) >>> 0;
        e = d; d = c; c = ((b << 30) | (b >>> 2)) >>> 0; b = a; a = t;
      }
      h[0] = (h[0] + a) >>> 0; h[1] = (h[1] + b) >>> 0; h[2] = (h[2] + c) >>> 0;
      h[3] = (h[3] + d) >>> 0; h[4] = (h[4] + e) >>> 0;
    }
    return hex(h);
  }
  UC.sha1 = function (text) {
    var bytes = utf8(text);
    if (window.crypto && crypto.subtle && window.isSecureContext) {
      return crypto.subtle.digest("SHA-1", bytes).then(function (digest) {
        var v = new DataView(digest);
        return hex([v.getUint32(0), v.getUint32(4), v.getUint32(8), v.getUint32(12), v.getUint32(16)]);
      }, function () { return sha1Js(bytes); });
    }
    return Promise.resolve(sha1Js(bytes));
  };
  UC._sha1Js = function (text) { return sha1Js(utf8(text)); };

  // The password exactly as MagnusBilling's own login screen sends it: SHA-1 in CAPITAL hex, of the text
  // encoded the way its SHA1() does (\r\n -> \n, each UTF-16 unit as 1-3 bytes). Newer MagnusBilling
  // versions compare it as it is, so a lower-case hash is "Username and password combination is invalid".
  function panelBytes(text) {
    text = String(text).replace(/\r\n/g, "\n");
    var out = [];
    for (var i = 0; i < text.length; i += 1) {
      var c = text.charCodeAt(i);
      if (c < 128) out.push(c);
      else if (c < 2048) out.push((c >> 6) | 192, (c & 63) | 128);
      else out.push((c >> 12) | 224, ((c >> 6) & 63) | 128, (c & 63) | 128);
    }
    return new Uint8Array(out);
  }
  UC.panelHash = function (password) {
    var bytes = panelBytes(password);
    var upper = function (h) { return h.toUpperCase(); };
    if (window.crypto && crypto.subtle && window.isSecureContext) {
      return crypto.subtle.digest("SHA-1", bytes).then(function (digest) {
        var v = new DataView(digest);
        return upper(hex([v.getUint32(0), v.getUint32(4), v.getUint32(8), v.getUint32(12), v.getUint32(16)]));
      }, function () { return upper(sha1Js(bytes)); });
    }
    return Promise.resolve(upper(sha1Js(bytes)));
  };

  // ---------------------------------------------------------------- MagnusBilling panel

  function readVar(js, name) {
    var match = new RegExp("window\\." + name + "\\s*=\\s*(\"(?:[^\"\\\\]|\\\\.)*\"|[^;\\n]*)").exec(js);
    if (!match) return undefined;
    var raw = match[1].trim();
    try { return JSON.parse(raw); } catch (e) { return raw; }
  }

  var infoPromise = null;
  // Loads the panel's settings script: the security (CSRF) token and the sign-up and captcha settings.
  UC.panelInfo = function (refresh) {
    if (infoPromise && !refresh) return infoPromise;
    infoPromise = fetch(UC.panelUrl(""), { credentials: "same-origin", cache: "no-store" })
      .then(function (response) {
        if (!response.ok) throw new Error("panel-http-" + response.status);
        return response.text();
      })
      .then(function (js) {
        var token = readVar(js, "CSRF_TOKEN");
        var hasToken = typeof token === "string" && token !== "";
        // Older MagnusBilling versions send no security token; their settings script still sets window.lang.
        if (!hasToken && !/window\.(lang|theme)\s*=/.test(js)) throw new Error("panel-not-found");
        return {
          tokenName: hasToken ? readVar(js, "CSRF_TOKEN_NAME") || "YII_CSRF_TOKEN" : "",
          token: hasToken ? token : "",
          recaptchaKey: readVar(js, "reCaptchaKey") || "",
          enableSignup: String(readVar(js, "enable_signup")) !== "0",
          autoUser: String(readVar(js, "auto_generate_user_signup")) === "1"
        };
      });
    infoPromise.catch(function () { infoPromise = null; });
    return infoPromise;
  };

  var captchaLoad = null;
  // Google reCAPTCHA v3 token, only when the panel has reCAPTCHA keys set.
  UC.captcha = function (info, action) {
    var key = info && info.recaptchaKey;
    if (!key || String(key).length < 15) return Promise.resolve("");
    if (!captchaLoad) {
      captchaLoad = new Promise(function (resolve, reject) {
        var script = document.createElement("script");
        script.src = "https://www.google.com/recaptcha/api.js?render=" + encodeURIComponent(key);
        script.async = true;
        script.onload = function () { window.grecaptcha.ready(resolve); };
        script.onerror = function () { captchaLoad = null; reject(new Error("captcha-load")); };
        document.head.appendChild(script);
      });
    }
    return captchaLoad.then(function () { return window.grecaptcha.execute(key, { action: action }); });
  };

  // POSTs a form to a panel route with the security token. Retries once with a fresh token if it was rejected.
  UC.panelPost = function (route, data, retried) {
    return UC.panelInfo(retried).then(function (info) {
      var body = new URLSearchParams();
      Object.keys(data).forEach(function (key) {
        if (data[key] !== undefined && data[key] !== null) body.append(key, data[key]);
      });
      if (info.tokenName && info.token) body.append(info.tokenName, info.token);
      return fetch(UC.panelUrl(route), {
        method: "POST",
        credentials: "same-origin",
        cache: "no-store",
        headers: { "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8", "X-Requested-With": "XMLHttpRequest" },
        body: body.toString()
      }).then(function (response) {
        return response.text().then(function (text) {
          var json = null;
          try { json = JSON.parse(text); } catch (e) { json = null; }
          if (!json && !retried && /CSRF/i.test(text)) return UC.panelPost(route, data, true);
          return { status: response.status, text: text, json: json };
        });
      });
    });
  };

  // ---------------------------------------------------------------- customer-panel add-on (payment gateway)

  UC.addonPath = function () {
    // Not in older settings files: use the gateway's usual place. An empty value turns the feature off.
    var path = cfg.panelAddonPath === undefined ? "/pay/panel/" : String(cfg.panelAddonPath || "");
    if (!path) return "";
    if (path.charAt(0) !== "/") path = "/" + path;
    if (path.charAt(path.length - 1) !== "/") path += "/";
    return path;
  };

  // Where customers land after logging in: the add-on's customer portal, or the classic panel without it.
  UC.portalPath = function () { return UC.addonPath() || panelPath(); };

  // The page to open after login, from ?next= (only a path on this website), or "".
  UC.nextPath = function () {
    var next = "";
    try { next = new URLSearchParams(location.search).get("next") || ""; } catch (e) { next = ""; }
    if (!/^\/(?![\/\\])/.test(next) || /[\s\\]/.test(next) || /^\/login\//.test(next)) return "";
    return next;
  };

  // The add-on's security token for the account logged in to the panel in this browser ("" when nobody is logged in).
  UC.addonToken = function () {
    return fetch(UC.addonPath() + "?tab=security", { credentials: "same-origin", cache: "no-store" })
      .then(function (response) {
        if (!response.ok) throw new Error("addon-http-" + response.status);
        return response.text();
      })
      .then(function (html) {
        var match = /<script[^>]*id="panel-config"[^>]*>([\s\S]*?)<\/script>/.exec(html);
        if (!match) throw new Error("addon-no-config");
        return String(JSON.parse(match[1]).csrf || "");
      });
  };

  UC.addonPost = function (token, action, data) {
    var payload = { action: action };
    Object.keys(data || {}).forEach(function (key) { payload[key] = data[key]; });
    return fetch(UC.addonPath(), {
      method: "POST",
      credentials: "same-origin",
      cache: "no-store",
      headers: { "Content-Type": "application/json", "X-CSRF-Token": token },
      body: JSON.stringify(payload)
    }).then(function (response) {
      return response.json().catch(function () { return null; }).then(function (json) {
        if (json && json.ok) return json.data;
        var error = new Error((json && json.error && json.error.message) || "addon-error-" + response.status);
        error.code = (json && json.error && json.error.code) || "";
        throw error;
      });
    });
  };

  // "@Name", "t.me/Name" or "https://t.me/Name" -> "Name"
  UC.telegramHandle = function (value) {
    return String(value || "").trim()
      .replace(/^(https?:\/\/)?(www\.)?(t|telegram)\.me\//i, "")
      .replace(/^@+/, "")
      .replace(/[/?#].*$/, "");
  };
  UC.validTelegram = function (handle) { return /^[A-Za-z][A-Za-z0-9_]{4,31}$/.test(handle); };

  var qrLoad = null;
  // Draws a QR code of text into el (used so people on a computer can scan a Telegram link with their phone).
  UC.qr = function (el, text, label) {
    if (!qrLoad) {
      qrLoad = new Promise(function (resolve, reject) {
        if (typeof window.qrcode === "function") { resolve(); return; }
        var script = document.createElement("script");
        script.src = "/uc-assets/vendor/qrcode.js";
        script.onload = function () { resolve(); };
        script.onerror = function () { qrLoad = null; reject(new Error("qr-load")); };
        document.head.appendChild(script);
      });
    }
    return qrLoad.then(function () {
      var qr = window.qrcode(0, "M");
      qr.addData(text);
      qr.make();
      el.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 2, scalable: true, alt: label || "QR code" });
    });
  };

  // ---------------------------------------------------------------- page effects

  function setupReveal() {
    if (!root.classList.contains("motion")) return;
    var items = document.querySelectorAll(".reveal");
    if (!("IntersectionObserver" in window)) {
      for (var i = 0; i < items.length; i += 1) items[i].classList.add("in");
      return;
    }
    var observer = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        entry.target.classList.add("in");
        observer.unobserve(entry.target);
      });
    }, { rootMargin: "0px 0px -6% 0px" });
    for (var j = 0; j < items.length; j += 1) observer.observe(items[j]);
  }

  function setupHeader() {
    var head = document.querySelector(".masthead");
    if (!head) return;
    var update = function () { head.classList.toggle("scrolled", window.scrollY > 8); };
    window.addEventListener("scroll", update, { passive: true });
    update();
  }

  function setupSpotlight() {
    var cards = document.querySelectorAll(".spot");
    Array.prototype.forEach.call(cards, function (card) {
      card.addEventListener("pointermove", function (event) {
        var rect = card.getBoundingClientRect();
        card.style.setProperty("--mx", event.clientX - rect.left + "px");
        card.style.setProperty("--my", event.clientY - rect.top + "px");
      });
    });
  }

  function setupPasswordToggles() {
    var eye = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>';
    var eyeOff = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 5.1A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a17.6 17.6 0 0 1-3.2 4.2M6.6 6.6C3.7 8.4 2 12 2 12s3.6 7 10 7c1.6 0 3-.4 4.3-1"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>';
    var buttons = document.querySelectorAll(".pw-toggle");
    Array.prototype.forEach.call(buttons, function (button) {
      var input = button.parentNode.querySelector("input");
      button.innerHTML = eye;
      button.setAttribute("aria-label", "Show password");
      button.setAttribute("aria-pressed", "false");
      button.addEventListener("click", function () {
        var show = input.type === "password";
        input.type = show ? "text" : "password";
        button.innerHTML = show ? eyeOff : eye;
        button.setAttribute("aria-label", show ? "Hide password" : "Show password");
        button.setAttribute("aria-pressed", show ? "true" : "false");
      });
    });
  }

  function setupWave() {
    var wave = document.querySelector(".wave");
    if (!wave) return;
    var bars = window.innerWidth < 600 ? 40 : 64;
    var html = "";
    for (var i = 0; i < bars; i += 1) {
      var height = 0.22 + 0.78 * Math.abs(Math.sin(i * 0.37) * Math.cos(i * 0.13 + 0.6));
      html += '<i style="--i:' + i + ";--p:" + (i / (bars - 1)).toFixed(3) + ";--h:" + height.toFixed(2) + '"></i>';
    }
    wave.innerHTML = html;
  }

  // Animated network: nodes linked like a carrier mesh, with call packets travelling between them.
  function setupNetwork() {
    var canvas = document.querySelector(".net");
    if (!canvas || !canvas.getContext) return;
    var ctx = canvas.getContext("2d");
    var host = canvas.parentNode;
    var LINK = 150;
    var width = 0, height = 0, nodes = [], packets = [], running = false, visible = true;

    function build() {
      var ratio = Math.min(window.devicePixelRatio || 1, 2);
      var rect = canvas.getBoundingClientRect();
      width = rect.width;
      height = rect.height;
      canvas.width = Math.round(width * ratio);
      canvas.height = Math.round(height * ratio);
      ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
      var count = Math.round(Math.min(60, Math.max(14, (width * height) / 16000)));
      nodes = [];
      for (var i = 0; i < count; i += 1) {
        nodes.push({ x: Math.random() * width, y: Math.random() * height, vx: (Math.random() - 0.5) * 0.28, vy: (Math.random() - 0.5) * 0.28, r: Math.random() * 1.3 + 0.9 });
      }
      packets = [];
    }

    function draw(moving) {
      ctx.clearRect(0, 0, width, height);
      var i, j, node;
      if (moving) {
        for (i = 0; i < nodes.length; i += 1) {
          node = nodes[i];
          node.x += node.vx;
          node.y += node.vy;
          if (node.x < 0 || node.x > width) node.vx *= -1;
          if (node.y < 0 || node.y > height) node.vy *= -1;
        }
      }
      ctx.lineWidth = 1;
      for (i = 0; i < nodes.length; i += 1) {
        for (j = i + 1; j < nodes.length; j += 1) {
          var distance = Math.sqrt(Math.pow(nodes[i].x - nodes[j].x, 2) + Math.pow(nodes[i].y - nodes[j].y, 2));
          if (distance > LINK) continue;
          ctx.strokeStyle = "rgba(56, 189, 248, " + (1 - distance / LINK) * 0.22 + ")";
          ctx.beginPath();
          ctx.moveTo(nodes[i].x, nodes[i].y);
          ctx.lineTo(nodes[j].x, nodes[j].y);
          ctx.stroke();
        }
      }
      ctx.fillStyle = "rgba(165, 180, 252, 0.75)";
      for (i = 0; i < nodes.length; i += 1) {
        ctx.beginPath();
        ctx.arc(nodes[i].x, nodes[i].y, nodes[i].r, 0, Math.PI * 2);
        ctx.fill();
      }
      if (!moving) return;
      if (packets.length < 9 && Math.random() < 0.06 && nodes.length) {
        var from = nodes[Math.floor(Math.random() * nodes.length)];
        var near = nodes.filter(function (n) { return n !== from && Math.abs(n.x - from.x) + Math.abs(n.y - from.y) < LINK; });
        if (near.length) packets.push({ from: from, to: near[Math.floor(Math.random() * near.length)], t: 0, speed: 0.008 + Math.random() * 0.012, violet: Math.random() < 0.4 });
      }
      packets = packets.filter(function (p) {
        p.t += p.speed;
        if (p.t >= 1) return false;
        var x = p.from.x + (p.to.x - p.from.x) * p.t;
        var y = p.from.y + (p.to.y - p.from.y) * p.t;
        var glow = ctx.createRadialGradient(x, y, 0, x, y, 9);
        glow.addColorStop(0, p.violet ? "rgba(196, 181, 253, 0.95)" : "rgba(103, 232, 249, 0.95)");
        glow.addColorStop(1, "rgba(34, 211, 238, 0)");
        ctx.fillStyle = glow;
        ctx.beginPath();
        ctx.arc(x, y, 9, 0, Math.PI * 2);
        ctx.fill();
        return true;
      });
    }

    function loop() {
      if (!running) return;
      draw(true);
      requestAnimationFrame(loop);
    }
    function update() {
      var should = !reduceMotion && visible && !document.hidden;
      if (should && !running) { running = true; requestAnimationFrame(loop); }
      else if (!should) running = false;
    }

    build();
    draw(false);
    var resizeTimer;
    window.addEventListener("resize", function () {
      clearTimeout(resizeTimer);
      resizeTimer = setTimeout(function () { build(); draw(false); }, 150);
    });
    if ("IntersectionObserver" in window) {
      new IntersectionObserver(function (entries) { visible = entries[0].isIntersecting; update(); }).observe(host);
    }
    document.addEventListener("visibilitychange", update);
    update();
  }

  function setupCopyButtons() {
    document.addEventListener("click", function (event) {
      var button = event.target.closest && event.target.closest("[data-copy]");
      if (!button) return;
      var source = document.getElementById(button.getAttribute("data-copy"));
      if (!source) return;
      UC.copy(source.textContent.trim()).then(function (ok) { UC.toast(ok ? "Copied" : "Press and hold to copy"); });
    });
  }

  function init() {
    applyConfig();
    setupReveal();
    setupHeader();
    setupSpotlight();
    setupPasswordToggles();
    setupWave();
    setupNetwork();
    setupCopyButtons();
  }

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
