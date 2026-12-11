/* Unity Carrier webphone: a SIP over WebSocket (WebRTC) phone built on JsSIP. */
(function () {
  "use strict";

  var UC = window.UC;
  var cfg = UC.cfg;
  var JsSIP = window.JsSIP;
  var $ = function (id) { return document.getElementById(id); };

  var views = { signin: $("signin-view"), dial: $("dial-view"), call: $("call-view") };
  var statusEl = $("status");
  var statusText = $("status-text");
  var signinForm = $("signin-form");
  var signinBtn = $("signin-btn");
  var signinNotice = $("signin-notice");
  var dialNotice = $("dial-notice");
  var numberInput = $("number");
  var remoteAudio = $("remote-audio");

  var ua = null;
  var account = null;
  var session = null;
  var call = null; // { number, dir, answeredAt, timer, ended }
  var history = [];
  var KEYS = [["1", ""], ["2", "ABC"], ["3", "DEF"], ["4", "GHI"], ["5", "JKL"], ["6", "MNO"], ["7", "PQRS"], ["8", "TUV"], ["9", "WXYZ"], ["*", ""], ["0", ""], ["#", ""]];

  var store = {
    get: function (key) { try { return window.localStorage.getItem(key); } catch (e) { return null; } },
    set: function (key, value) { try { window.localStorage.setItem(key, value); } catch (e) { /* storage blocked */ } },
    del: function (key) { try { window.localStorage.removeItem(key); } catch (e) { /* storage blocked */ } }
  };

  if (JsSIP && JsSIP.debug) {
    if (/[?&]debug\b/.test(location.search)) JsSIP.debug.enable("JsSIP:*");
    else JsSIP.debug.disable();
  }

  // ------------------------------------------------------------------ helpers

  function show(name) {
    Object.keys(views).forEach(function (key) { views[key].hidden = key !== name; });
  }
  function setStatus(state, text) {
    statusEl.setAttribute("data-state", state);
    statusText.textContent = text;
  }
  function pad(n) { return (n < 10 ? "0" : "") + n; }
  function clock(seconds) {
    var h = Math.floor(seconds / 3600);
    var m = Math.floor((seconds % 3600) / 60);
    var s = seconds % 60;
    return (h ? h + ":" + pad(m) : pad(m)) + ":" + pad(s);
  }
  function cleanNumber(raw) {
    return String(raw || "").replace(/[^\d*#]/g, "");
  }
  function cleanUser(raw) {
    return String(raw || "").trim();
  }

  function unsupportedReason() {
    if (!window.isSecureContext) return "Open this page with <strong>https://</strong> to use the webphone.";
    if (!window.RTCPeerConnection || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      return "This browser can’t make calls. Use the latest Chrome, Edge, Firefox or Safari. If you opened this link inside an app such as Telegram or Instagram, open it in your browser instead.";
    }
    if (!JsSIP) return "The webphone did not load. Refresh the page.";
    return "";
  }

  // ------------------------------------------------------------------ sounds (ringback, ringtone, key beeps) and the audio meter

  var audioCtx = null;
  function context() {
    var Ctx = window.AudioContext || window.webkitAudioContext;
    if (!Ctx) return null;
    if (!audioCtx) {
      try { audioCtx = new Ctx(); } catch (e) { return null; }
    }
    if (audioCtx.state === "suspended" && audioCtx.resume) audioCtx.resume().catch(function () {});
    return audioCtx;
  }

  var tone = {
    loop: null,
    nodes: [],
    beep: function (freqs, ms, volume) {
      var ctx = context();
      if (!ctx) return;
      var gain = ctx.createGain();
      var now = ctx.currentTime;
      gain.gain.setValueAtTime(0, now);
      gain.gain.linearRampToValueAtTime(volume, now + 0.015);
      gain.gain.setValueAtTime(volume, now + ms / 1000 - 0.03);
      gain.gain.linearRampToValueAtTime(0, now + ms / 1000);
      gain.connect(ctx.destination);
      freqs.forEach(function (freq) {
        var osc = ctx.createOscillator();
        osc.frequency.value = freq;
        osc.connect(gain);
        osc.start(now);
        osc.stop(now + ms / 1000 + 0.02);
        tone.nodes.push(osc);
        osc.onended = function () { tone.nodes = tone.nodes.filter(function (n) { return n !== osc; }); };
      });
    },
    repeat: function (freqs, on, off, volume) {
      tone.stop();
      tone.beep(freqs, on, volume);
      tone.loop = setInterval(function () { tone.beep(freqs, on, volume); }, on + off);
    },
    ringback: function () { tone.repeat([440, 480], 2000, 4000, 0.06); },
    ring: function () {
      tone.repeat([523.25, 659.25], 900, 1600, 0.12);
      if (navigator.vibrate) { try { navigator.vibrate([400, 200, 400]); } catch (e) { /* not allowed */ } }
    },
    stop: function () {
      clearInterval(tone.loop);
      tone.loop = null;
      tone.nodes.forEach(function (osc) { try { osc.stop(); } catch (e) { /* already stopped */ } });
      tone.nodes = [];
      if (navigator.vibrate) { try { navigator.vibrate(0); } catch (e) { /* not allowed */ } }
    }
  };
  var DTMF = { "1": [697, 1209], "2": [697, 1336], "3": [697, 1477], "4": [770, 1209], "5": [770, 1336], "6": [770, 1477], "7": [852, 1209], "8": [852, 1336], "9": [852, 1477], "*": [941, 1209], "0": [941, 1336], "#": [941, 1477] };

  var meter = { raf: 0, source: null, analyser: null };
  var waveBars = [];
  (function buildWave() {
    var wave = $("mini-wave");
    for (var i = 0; i < 13; i += 1) {
      var bar = document.createElement("i");
      wave.appendChild(bar);
      waveBars.push(bar);
    }
  })();
  function startMeter(stream) {
    stopMeter();
    var ctx = context();
    if (!ctx || !ctx.createMediaStreamSource) return;
    try {
      meter.source = ctx.createMediaStreamSource(stream);
      meter.analyser = ctx.createAnalyser();
      meter.analyser.fftSize = 64;
      meter.source.connect(meter.analyser);
    } catch (e) { return; }
    var data = new Uint8Array(meter.analyser.frequencyBinCount);
    var reduce = window.matchMedia && matchMedia("(prefers-reduced-motion: reduce)").matches;
    if (reduce) return;
    (function frame() {
      meter.analyser.getByteFrequencyData(data);
      for (var i = 0; i < waveBars.length; i += 1) {
        var value = data[Math.min(data.length - 1, i + 1)] / 255;
        waveBars[i].style.transform = "scaleY(" + Math.max(0.15, value).toFixed(2) + ")";
      }
      meter.raf = requestAnimationFrame(frame);
    })();
  }
  function stopMeter() {
    cancelAnimationFrame(meter.raf);
    if (meter.source) { try { meter.source.disconnect(); } catch (e) { /* ignore */ } }
    meter.source = null;
    meter.analyser = null;
    waveBars.forEach(function (bar) { bar.style.transform = ""; });
  }

  // ------------------------------------------------------------------ keypads

  function buildPad(container, onPress) {
    KEYS.forEach(function (key) {
      var button = document.createElement("button");
      button.type = "button";
      button.className = "key";
      button.setAttribute("data-key", key[0]);
      button.setAttribute("aria-label", key[0] === "*" ? "Star" : key[0] === "#" ? "Hash" : key[0]);
      button.innerHTML = key[0] + "<small>" + key[1] + "</small>";
      button.addEventListener("click", function () { onPress(key[0]); });
      container.appendChild(button);
    });
  }
  function flashKey(container, key) {
    var button = container.querySelector('[data-key="' + key + '"]');
    if (!button) return;
    button.classList.add("pressed");
    setTimeout(function () { button.classList.remove("pressed"); }, 120);
  }
  function typeDigit(key) {
    tone.beep(DTMF[key], 110, 0.05);
    var start = numberInput.selectionStart;
    var end = numberInput.selectionEnd;
    var value = numberInput.value;
    if (document.activeElement === numberInput && typeof start === "number") {
      numberInput.value = value.slice(0, start) + key + value.slice(end);
      numberInput.setSelectionRange(start + 1, start + 1);
    } else {
      numberInput.value = value + key;
    }
  }
  buildPad($("keypad"), typeDigit);
  buildPad($("dtmf-pad"), sendDtmf);

  $("backspace").addEventListener("click", function () {
    numberInput.value = numberInput.value.slice(0, -1);
  });

  // ------------------------------------------------------------------ recent calls (kept in this browser only)

  function loadHistory() {
    try { history = JSON.parse(store.get("uc.webphone.history") || "[]") || []; } catch (e) { history = []; }
    renderHistory();
  }
  function addHistory(entry) {
    history.unshift(entry);
    history = history.slice(0, 25);
    store.set("uc.webphone.history", JSON.stringify(history));
    renderHistory();
  }
  function ago(time) {
    var seconds = Math.round((Date.now() - time) / 1000);
    if (seconds < 60) return "just now";
    if (seconds < 3600) return Math.floor(seconds / 60) + " min ago";
    if (seconds < 86400) return Math.floor(seconds / 3600) + " h ago";
    return new Date(time).toLocaleDateString();
  }
  var arrows = {
    out: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M7 17 17 7M8 7h9v9"/></svg>',
    in: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M17 7 7 17M16 17H7V8"/></svg>'
  };
  function renderHistory() {
    var list = $("history-list");
    $("history-empty").hidden = history.length > 0;
    $("clear-history").hidden = history.length === 0;
    list.innerHTML = history.map(function (item, index) {
      var label = item.status === "answered" ? clock(item.duration || 0) : item.status === "missed" ? "Missed" : "Not connected";
      var kind = item.status === "answered" ? item.dir : item.status;
      var spoken = (item.dir === "in" ? "Incoming" : "Outgoing") + " call, " + item.number + ", " + label + ", " + ago(item.time) + ". Tap to dial.";
      return '<li><button type="button" data-redial="' + index + '" aria-label="' + UC.escape(spoken) + '">' +
        '<span class="dir ' + kind + '" aria-hidden="true">' + arrows[item.dir === "in" ? "in" : "out"] + "</span>" +
        '<span class="num">' + UC.escape(item.number) + "</span>" +
        '<span class="meta">' + UC.escape(label) + "<br>" + UC.escape(ago(item.time)) + "</span></button></li>";
    }).join("");
  }
  $("history-list").addEventListener("click", function (event) {
    var button = event.target.closest("[data-redial]");
    if (!button) return;
    var item = history[Number(button.getAttribute("data-redial"))];
    if (!item) return;
    numberInput.value = item.number;
    $("call-btn").focus();
  });
  $("clear-history").addEventListener("click", function () {
    history = [];
    store.del("uc.webphone.history");
    renderHistory();
  });

  // ------------------------------------------------------------------ connecting (registration)

  var registered = false;
  var stopping = false;
  var connectTimer = null;

  function registrationMessage(event) {
    var causes = JsSIP.C.causes;
    var code = event && event.response && event.response.status_code;
    switch (event && event.cause) {
      case causes.AUTHENTICATION_ERROR:
        return "Wrong SIP username or password, or browser calling (WebRTC) is not turned on for this line. Check the details under SIP Users in your panel.";
      case causes.REJECTED:
      case causes.NOT_FOUND:
        return "The server did not accept this SIP line. Make sure browser calling (WebRTC) is turned on for it, or contact support.";
      case causes.REQUEST_TIMEOUT:
        return "The call server did not answer. Try again in a moment.";
      case causes.CONNECTION_ERROR:
        return "The connection to the call server was lost. Check your internet connection.";
      default:
        return "Sign-in failed" + (code ? " (error " + code + ")" : "") + ". Try again, or contact support.";
    }
  }

  function failConnect(html) {
    clearTimeout(connectTimer);
    stopUa();
    UC.busy(signinBtn, false);
    setStatus("error", "Not connected");
    show("signin");
    UC.notice(signinNotice, "error", "<p>" + html + "</p>");
  }

  function stopUa() {
    if (!ua) return;
    stopping = true;
    try { ua.stop(); } catch (e) { /* already stopped */ }
    ua = null;
    registered = false;
    setTimeout(function () { stopping = false; }, 0);
  }

  function pcConfig() {
    var servers = (cfg.stunServers || []).filter(Boolean).map(function (url) { return { urls: url }; });
    return { iceServers: servers, rtcpMuxPolicy: "require", bundlePolicy: "max-bundle" };
  }

  function connect(details) {
    stopUa();
    account = details;
    registered = false;
    UC.notice(signinNotice);
    UC.busy(signinBtn, true, "Connecting…");
    setStatus("connecting", "Connecting…");
    context(); // unlock sounds while we still have the click

    // Ask for the microphone now, so calls can start straight away and a blocked microphone is found early.
    navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
      stream.getTracks().forEach(function (track) { track.stop(); });
    }, function (error) {
      var blocked = error && (error.name === "NotAllowedError" || error.name === "SecurityError");
      var text = blocked
        ? "<p>The microphone is blocked. Allow it for this site (the lock or camera icon in the address bar), then reload the page.</p>"
        : "<p>No microphone was found. Plug in a headset or microphone to make calls.</p>";
      UC.notice(dialNotice, "warn", text);
    });

    var socket;
    try {
      socket = new JsSIP.WebSocketInterface(details.wss);
      ua = new JsSIP.UA({
        sockets: [socket],
        uri: "sip:" + details.user + "@" + details.domain,
        authorization_user: details.user,
        password: details.password,
        register: true,
        register_expires: 300,
        session_timers: false,
        user_agent: "UnityCarrier-Webphone/1.0",
        connection_recovery_min_interval: 2,
        connection_recovery_max_interval: 30
      });
    } catch (error) {
      failConnect("These settings are not valid. Check the SIP username and the server address under Advanced settings.");
      return;
    }

    var thisUa = ua;
    ua.on("connecting", function () {
      if (ua !== thisUa) return;
      setStatus("connecting", registered ? "Reconnecting…" : "Connecting…");
    });
    ua.on("connected", function () {
      if (ua !== thisUa) return;
      if (!registered) setStatus("connecting", "Signing in…");
    });
    ua.on("disconnected", function () {
      if (ua !== thisUa || stopping) return;
      if (!registered) {
        failConnect("We can’t reach the call server at <code>" + UC.escape(details.wss) + "</code>. Your network may block it, or the server may be down. Try another network, or contact support.");
      } else {
        setStatus("connecting", "Reconnecting…");
      }
    });
    ua.on("registered", function () {
      if (ua !== thisUa) return;
      clearTimeout(connectTimer);
      var first = !registered;
      registered = true;
      setStatus("ready", "Ready");
      if (first) {
        UC.busy(signinBtn, false);
        $("sip-pass").value = "";
        $("account-name").textContent = details.user;
        if ($("remember").checked) store.set("uc.webphone.user", details.user);
        else store.del("uc.webphone.user");
        if (!session) {
          show("dial");
          numberInput.focus();
        }
      }
    });
    ua.on("unregistered", function () {
      if (ua !== thisUa || stopping) return;
      setStatus("connecting", "Signing in…");
    });
    ua.on("registrationFailed", function (event) {
      if (ua !== thisUa) return;
      var message = registrationMessage(event);
      if (!registered) {
        failConnect(UC.escape(message));
      } else {
        setStatus("error", "Signed out");
        UC.notice(dialNotice, "error", "<p>" + UC.escape(message) + "</p>");
      }
    });
    ua.on("newRTCSession", onSession);

    connectTimer = setTimeout(function () {
      if (ua === thisUa && !registered) failConnect("The call server did not answer in time. Check your internet connection and try again.");
    }, 20000);
    ua.start();
  }

  function signOut() {
    if (session) {
      try { session.terminate(); } catch (e) { /* already ended */ }
    }
    stopUa();
    clearTimeout(connectTimer);
    setStatus("offline", "Offline");
    UC.notice(dialNotice);
    show("signin");
    $("sip-pass").focus();
  }

  signinForm.addEventListener("submit", function (event) {
    event.preventDefault();
    var reason = unsupportedReason();
    if (reason) { UC.notice(signinNotice, "error", "<p>" + reason + "</p>"); return; }
    var user = cleanUser($("sip-user").value);
    var password = $("sip-pass").value;
    var validUser = /^[A-Za-z0-9._~+-]+$/.test(user);
    UC.fieldError($("sip-user"), !user ? "Enter your SIP username." : validUser ? "" : "Use only letters, numbers and . _ - + in the SIP username.");
    UC.fieldError($("sip-pass"), password ? "" : "Enter your SIP password.");
    if (!user || !validUser) { $("sip-user").focus(); return; }
    if (!password) { $("sip-pass").focus(); return; }
    var wss = $("sip-wss").value.trim() || UC.wssUrl();
    var domain = $("sip-domain").value.trim() || UC.sipDomain();
    if ($("sip-wss").value.trim() && $("sip-wss").value.trim() !== UC.wssUrl()) store.set("uc.webphone.wss", wss); else store.del("uc.webphone.wss");
    if ($("sip-domain").value.trim() && $("sip-domain").value.trim() !== UC.sipDomain()) store.set("uc.webphone.domain", domain); else store.del("uc.webphone.domain");
    connect({ user: user, password: password, wss: wss, domain: domain });
  });
  $("signout-btn").addEventListener("click", signOut);

  // ------------------------------------------------------------------ calls

  var CALL_TEXT = {};
  var CALL_HELP = {};
  if (JsSIP) {
    var c = JsSIP.C.causes;
    CALL_TEXT[c.BUSY] = "Busy";
    CALL_TEXT[c.REJECTED] = "Call declined";
    CALL_TEXT[c.REDIRECTED] = "Call redirected";
    CALL_TEXT[c.UNAVAILABLE] = "Not available";
    CALL_TEXT[c.NOT_FOUND] = "Number not found";
    CALL_TEXT[c.ADDRESS_INCOMPLETE] = "Number incomplete";
    CALL_TEXT[c.INCOMPATIBLE_SDP] = "Audio not supported";
    CALL_TEXT[c.MISSING_SDP] = "Audio not supported";
    CALL_TEXT[c.BAD_MEDIA_DESCRIPTION] = "Audio not supported";
    CALL_TEXT[c.AUTHENTICATION_ERROR] = "Not allowed";
    CALL_TEXT[c.BYE] = "Call ended";
    CALL_TEXT[c.CANCELED] = "Call cancelled";
    CALL_TEXT[c.NO_ANSWER] = "No answer";
    CALL_TEXT[c.EXPIRES] = "No answer";
    CALL_TEXT[c.NO_ACK] = "Connection lost";
    CALL_TEXT[c.DIALOG_ERROR] = "Connection lost";
    CALL_TEXT[c.CONNECTION_ERROR] = "Connection lost";
    CALL_TEXT[c.RTP_TIMEOUT] = "Audio lost";
    CALL_TEXT[c.REQUEST_TIMEOUT] = "No response";
    CALL_TEXT[c.USER_DENIED_MEDIA_ACCESS] = "Microphone blocked";
    CALL_TEXT[c.WEBRTC_ERROR] = "Browser audio error";
    CALL_HELP[c.USER_DENIED_MEDIA_ACCESS] = "Allow the microphone for this site (the lock or camera icon in the address bar), then try again.";
    CALL_HELP[c.INCOMPATIBLE_SDP] = CALL_HELP[c.MISSING_SDP] = CALL_HELP[c.BAD_MEDIA_DESCRIPTION] = CALL_HELP[c.WEBRTC_ERROR] =
      "This SIP line is not set up for browser calls yet. Ask support to turn on WebRTC (with the opus, alaw or ulaw codec) for your line.";
    CALL_HELP[c.NOT_FOUND] = CALL_HELP[c.ADDRESS_INCOMPLETE] = "Check the number. Dial the country code and number, for example 14155550123.";
    CALL_HELP[c.AUTHENTICATION_ERROR] = "The server did not allow this call. Check your balance, or contact support.";
  }

  function callState(text) { $("call-state").textContent = text; }

  function setTool(id, on) {
    $(id).setAttribute("aria-pressed", on ? "true" : "false");
  }

  function startTimer() {
    stopTimer();
    var tick = function () {
      if (!call || !call.answeredAt) return;
      $("call-timer").textContent = clock(Math.floor((Date.now() - call.answeredAt) / 1000));
    };
    tick();
    call.timer = setInterval(tick, 1000);
  }
  function stopTimer() {
    if (call && call.timer) clearInterval(call.timer);
  }

  var titleTimer = null;
  var baseTitle = document.title;
  function flashTitle(text) {
    clearInterval(titleTimer);
    if (!text) { document.title = baseTitle; return; }
    var on = false;
    titleTimer = setInterval(function () { on = !on; document.title = on ? text : baseTitle; }, 1000);
  }

  function watchConnection(pc) {
    pc.addEventListener("track", function (event) {
      var stream = (event.streams && event.streams[0]) || new MediaStream([event.track]);
      if (remoteAudio.srcObject !== stream) remoteAudio.srcObject = stream;
      var play = remoteAudio.play && remoteAudio.play();
      if (play && play.catch) play.catch(function () { /* started by the next click */ });
      startMeter(stream);
    });
  }

  // Do not wait up to 40 seconds for every network path: start the call once a public address is known.
  function speedUpIce(rtcSession) {
    var timer = null;
    var lastReady = null;
    rtcSession.on("icecandidate", function (event) {
      if (event.ready !== lastReady) {
        clearTimeout(timer);
        timer = null;
        lastReady = event.ready;
      }
      var line = (event.candidate && event.candidate.candidate) || "";
      if (/ typ (srflx|relay) /.test(line)) {
        clearTimeout(timer);
        timer = setTimeout(event.ready, 250);
      } else if (!timer) {
        timer = setTimeout(event.ready, 3000);
      }
    });
  }

  function remoteName(rtcSession) {
    var identity = rtcSession.remote_identity;
    if (!identity) return "Unknown";
    var number = identity.uri && identity.uri.user;
    var name = identity.display_name;
    if (name && number && name !== number) return name + " · " + number;
    return number || name || "Unknown";
  }

  function onSession(event) {
    var rtcSession = event.session;
    var incoming = event.originator === "remote";

    if (session) {
      if (incoming) {
        try { rtcSession.terminate({ status_code: 486, reason_phrase: "Busy Here" }); } catch (e) { /* ignore */ }
        addHistory({ number: remoteName(rtcSession), dir: "in", status: "missed", time: Date.now() });
      }
      return;
    }

    session = rtcSession;
    call = { number: incoming ? remoteName(rtcSession) : call && call.number, dir: incoming ? "in" : "out", answeredAt: 0, timer: null, ended: false };

    if (rtcSession.connection) watchConnection(rtcSession.connection);
    else rtcSession.on("peerconnection", function (e) { watchConnection(e.peerconnection); });
    speedUpIce(rtcSession);

    rtcSession.on("progress", function (e) {
      if (incoming) return;
      callState("Ringing…");
      var code = e.response && e.response.status_code;
      var earlyMedia = e.response && e.response.body;
      if (code === 180 && !earlyMedia) tone.ringback();
      else tone.stop();
    });
    rtcSession.on("accepted", function () {
      tone.stop();
      flashTitle("");
      call.answeredAt = Date.now();
      callState("Connected");
      $("avatar").classList.remove("live");
      startTimer();
    });
    rtcSession.on("hold", function (e) { if (e.originator === "local") { setTool("hold-btn", true); callState("On hold"); } });
    rtcSession.on("unhold", function (e) { if (e.originator === "local") { setTool("hold-btn", false); callState("Connected"); } });
    rtcSession.on("muted", function () { setTool("mute-btn", true); });
    rtcSession.on("unmuted", function () { setTool("mute-btn", false); });
    rtcSession.on("ended", function (e) { finish(e); });
    rtcSession.on("failed", function (e) { finish(e); });

    if (incoming) {
      $("incoming-peer").textContent = call.number;
      $("incoming").hidden = false;
      show("dial");
      tone.ring();
      flashTitle("Incoming call…");
      $("answer-btn").focus();
    } else {
      openCallView(call.number, "Calling…");
    }
  }

  function openCallView(number, state) {
    $("call-peer").textContent = number;
    $("call-timer").textContent = "00:00";
    $("dtmf-digits").textContent = "";
    $("dtmf").hidden = true;
    setTool("mute-btn", false);
    setTool("hold-btn", false);
    setTool("pad-btn", false);
    $("avatar").classList.add("live");
    callState(state);
    show("call");
    $("hangup-btn").focus();
  }

  function finish(event) {
    if (!call || call.ended) return;
    call.ended = true;
    tone.stop();
    stopTimer();
    stopMeter();
    flashTitle("");
    remoteAudio.srcObject = null;
    $("incoming").hidden = true;

    var cause = event && event.cause;
    var answered = !!call.answeredAt;
    var duration = answered ? Math.floor((Date.now() - call.answeredAt) / 1000) : 0;
    var status = answered ? "answered" : call.dir === "in" ? "missed" : "failed";
    addHistory({ number: call.number || "Unknown", dir: call.dir, status: status, duration: duration, time: Date.now() });

    var text = answered ? "Call ended" : CALL_TEXT[cause] || "Call failed";
    if (!answered && cause === JsSIP.C.causes.SIP_FAILURE_CODE && event.message && event.message.status_code) {
      text = "Call failed (" + event.message.status_code + ")";
    }
    var help = !answered && CALL_HELP[cause];
    UC.notice(dialNotice, "warn", help ? "<p>" + UC.escape(help) + "</p>" : "");

    session = null;
    var wasIncomingUnanswered = call.dir === "in" && !answered;
    call = null;
    if (wasIncomingUnanswered) {
      show(ua ? "dial" : "signin");
      return;
    }
    callState(text);
    $("avatar").classList.remove("live");
    setTimeout(function () {
      if (session) return;
      show(ua ? "dial" : "signin");
      if (ua) numberInput.focus();
    }, 1600);
  }

  function startCall() {
    var number = cleanNumber(numberInput.value);
    UC.notice(dialNotice);
    if (!number) {
      UC.toast("Enter a number to call");
      numberInput.focus();
      return;
    }
    if (!ua || !registered) {
      UC.toast("Not connected yet. Wait a moment.");
      return;
    }
    if (session) return;
    context();
    numberInput.value = number;
    call = { number: number };
    try {
      ua.call("sip:" + number + "@" + account.domain, {
        mediaConstraints: { audio: true, video: false },
        pcConfig: pcConfig(),
        rtcOfferConstraints: { offerToReceiveAudio: true, offerToReceiveVideo: false }
      });
    } catch (error) {
      session = null;
      call = null;
      UC.notice(dialNotice, "error", "<p>The call could not start. Check the number and try again.</p>");
    }
  }

  function hangUp() {
    if (!session) return;
    try { session.terminate(); } catch (e) { finish(null); }
  }

  function answer() {
    if (!session) return;
    context();
    tone.stop();
    flashTitle("");
    $("incoming").hidden = true;
    openCallView(call.number, "Connecting…");
    try {
      session.answer({
        mediaConstraints: { audio: true, video: false },
        pcConfig: pcConfig()
      });
    } catch (e) {
      finish({ cause: JsSIP.C.causes.WEBRTC_ERROR });
    }
  }

  function decline() {
    if (!session) return;
    try { session.terminate({ status_code: 603, reason_phrase: "Decline" }); } catch (e) { finish(null); }
  }

  function sendDtmf(key) {
    tone.beep(DTMF[key], 110, 0.05);
    flashKey($("dtmf-pad"), key);
    if (!session || !call || !call.answeredAt) return;
    try {
      session.sendDTMF(key, { transportType: JsSIP.C.DTMF_TRANSPORT.RFC2833, duration: 120, interToneGap: 70 });
    } catch (e) {
      try { session.sendDTMF(key); } catch (e2) { /* call not ready */ }
    }
    var shown = $("dtmf-digits").textContent + key;
    $("dtmf-digits").textContent = shown.slice(-20);
  }

  $("dial-form").addEventListener("submit", function (event) {
    event.preventDefault();
    startCall();
  });
  $("hangup-btn").addEventListener("click", hangUp);
  $("answer-btn").addEventListener("click", answer);
  $("decline-btn").addEventListener("click", decline);
  $("mute-btn").addEventListener("click", function () {
    if (!session) return;
    if (session.isMuted().audio) session.unmute({ audio: true });
    else session.mute({ audio: true });
  });
  $("hold-btn").addEventListener("click", function () {
    if (!session || !call || !call.answeredAt) return;
    if (session.isOnHold().local) session.unhold();
    else session.hold();
  });
  $("pad-btn").addEventListener("click", function () {
    var open = $("dtmf").hidden;
    $("dtmf").hidden = !open;
    setTool("pad-btn", open);
  });

  // Keyboard: type digits anywhere on the dialer, Enter calls, Escape hangs up.
  document.addEventListener("keydown", function (event) {
    if (event.ctrlKey || event.metaKey || event.altKey) return;
    var target = event.target;
    var typing = target && (target.tagName === "INPUT" || target.tagName === "TEXTAREA" || target.tagName === "SELECT");
    var key = event.key;
    if (!views.call.hidden) {
      if (key === "Escape") { event.preventDefault(); hangUp(); return; }
      if (DTMF[key] && !typing) { event.preventDefault(); sendDtmf(key); }
      return;
    }
    if (views.dial.hidden || !$("incoming").hidden) return;
    if (typing && target !== numberInput) return;
    if (target === numberInput) {
      if (DTMF[key]) { flashKey($("keypad"), key); tone.beep(DTMF[key], 110, 0.05); }
      return;
    }
    if (DTMF[key]) { event.preventDefault(); typeDigit(key); flashKey($("keypad"), key); }
    else if (key === "Backspace") { event.preventDefault(); numberInput.value = numberInput.value.slice(0, -1); }
    else if (key === "Enter" && target === document.body) { event.preventDefault(); startCall(); }
  });

  // Paste a number from anywhere on the dialer.
  numberInput.addEventListener("paste", function (event) {
    var text = (event.clipboardData || window.clipboardData).getData("text");
    if (!text) return;
    event.preventDefault();
    numberInput.value = cleanNumber(text.replace(/^\s*\+/, ""));
  });

  window.addEventListener("beforeunload", function (event) {
    if (session) {
      event.preventDefault();
      event.returnValue = "";
    }
  });
  window.addEventListener("pagehide", function () { stopUa(); });
  // Coming back with the Back button restores the page from memory, already signed out.
  window.addEventListener("pageshow", function (event) {
    if (event.persisted && !ua) {
      setStatus("offline", "Offline");
      show("signin");
    }
  });

  // ------------------------------------------------------------------ start

  (function init() {
    var reason = unsupportedReason();
    if (reason) {
      UC.notice($("unsupported"), "error", "<p>" + reason + "</p>");
      signinBtn.disabled = true;
    }
    var savedUser = store.get("uc.webphone.user");
    if (savedUser) $("sip-user").value = savedUser;
    $("sip-wss").placeholder = UC.wssUrl();
    $("sip-domain").placeholder = UC.sipDomain();
    $("sip-wss").value = store.get("uc.webphone.wss") || "";
    $("sip-domain").value = store.get("uc.webphone.domain") || "";
    if ($("sip-wss").value || $("sip-domain").value) document.querySelector("details.more").open = true;
    loadHistory();
    show("signin");
    if (savedUser) $("sip-pass").focus();
  })();
})();
