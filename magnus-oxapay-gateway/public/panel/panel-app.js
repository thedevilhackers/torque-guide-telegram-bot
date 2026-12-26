/* Panel add-on: Home, Calls, SIP lines, Support and Security for customers; Dashboard, Customers, Inbox, Send message, Calls and Activity for admins. */
(function () {
    'use strict';

    var P = window.UCPanel;
    if (!P) {
        return; // not logged in
    }
    var cfg = P.cfg;
    var post = P.post;
    var say = P.say;
    var busy = P.busy;

    // ---------------------------------------------------------------- helpers

    function $(id) {
        return document.getElementById(id);
    }

    /** el('a', {href: '#', class: 'x', text: 'Hi'}, [children]) */
    function el(tag, attrs, children) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (key) {
            var value = attrs[key];
            if (value === null || value === undefined || value === false) return;
            if (key === 'text') node.textContent = value;
            else if (key === 'class') node.className = value;
            else if (key.indexOf('on') === 0) node.addEventListener(key.slice(2), value);
            else node.setAttribute(key, value === true ? '' : value);
        });
        (children || []).forEach(function (child) {
            if (child === null || child === undefined || child === false) return;
            node.appendChild(typeof child === 'string' || typeof child === 'number' ? document.createTextNode(String(child)) : child);
        });
        return node;
    }

    function clear(node) {
        while (node && node.firstChild) node.removeChild(node.firstChild);
        return node;
    }

    function money(value, digits) {
        var n = Number(value) || 0;
        var d = digits === undefined ? 2 : digits;
        return (n < 0 ? '-' : '') + cfg.symbol + Math.abs(n).toFixed(d).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    }

    function callCost(value) {
        var n = Number(value) || 0;
        return money(n, n !== 0 && Math.abs(n) < 0.1 ? 4 : 2);
    }

    function duration(seconds) {
        seconds = Math.max(0, Math.round(seconds || 0));
        var h = Math.floor(seconds / 3600);
        var m = Math.floor((seconds % 3600) / 60);
        var s = seconds % 60;
        return (h > 0 ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(s).padStart(2, '0');
    }

    function minutes(seconds) {
        var m = (seconds || 0) / 60;
        return (m >= 100 ? Math.round(m).toLocaleString() : m.toFixed(m >= 10 ? 0 : 1)) + ' min';
    }

    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /** "2026-12-17 14:05:09" → "17 Dec 14:05" */
    function callTime(text) {
        var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(text || '');
        return m ? Number(m[3]) + ' ' + MONTHS[Number(m[2]) - 1] + ' ' + m[4] + ':' + m[5] : (text || '');
    }

    function shortDate(text) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(text || '');
        return m ? Number(m[3]) + ' ' + MONTHS[Number(m[2]) - 1] : text;
    }

    function ago(unix) {
        var diff = Math.max(0, Date.now() / 1000 - unix);
        if (diff < 60) return 'just now';
        if (diff < 3600) return Math.floor(diff / 60) + ' min ago';
        if (diff < 86400) return Math.floor(diff / 3600) + ' h ago';
        var d = new Date(unix * 1000);
        return d.getDate() + ' ' + MONTHS[d.getMonth()] + (diff > 300 * 86400 ? ' ' + d.getFullYear() : '') + ', '
            + String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
    }

    function plural(n, word) {
        return Number(n).toLocaleString() + ' ' + word + (Number(n) === 1 ? '' : 's');
    }

    function place(call) {
        var parts = [];
        if (call.country) parts.push(call.country.flag + ' ' + call.country.name);
        if (call.destination && (!call.country || call.destination.indexOf(call.country.name) !== 0)) parts.push(call.destination);
        else if (call.destination) parts[0] = (call.country ? call.country.flag + ' ' : '') + call.destination;
        return parts.join(' · ');
    }

    function errorBox(node, err) {
        clear(node).appendChild(el('p', { class: 'msg err', text: err.message }));
    }

    function confirmText(text) {
        return window.confirm(text);
    }

    /** Runs fn now and every `seconds` while the tab is visible. */
    function every(seconds, fn) {
        setInterval(function () {
            if (!document.hidden) fn();
        }, seconds * 1000);
    }

    function link(href, text, cls) {
        return el('a', { href: href, text: text, class: cls || null });
    }

    function playButton(callId) {
        var src = '?rec=' + encodeURIComponent(callId) + '&t=' + encodeURIComponent(cfg.csrf);
        var button = el('button', { type: 'button', class: 'mini', text: '▶ Recording', title: 'Play the recording' });
        button.addEventListener('click', function () {
            var holder = el('span', { class: 'player' }, [
                el('audio', { controls: true, autoplay: true, preload: 'none', src: src }),
                el('a', { href: src + '&download=1', text: '⬇', title: 'Download', class: 'mini' })
            ]);
            button.replaceWith(holder);
        });
        return button;
    }

    // ------------------------------------------------------------- statistics

    function statTile(label, main, sub, extra) {
        return el('div', { class: 'stat' }, [
            el('span', { class: 'muted small', text: label }),
            el('b', { text: main }),
            sub ? el('small', { class: 'muted', text: sub }) : null,
            extra || null
        ]);
    }

    function periodStats(node, periods, admin, live) {
        clear(node);
        [['today', 'Today'], ['week', 'Last 7 days'], ['month', 'Last 30 days']].forEach(function (p) {
            var t = periods[p[0]];
            var all = t.answered + t.failed;
            var bits = [minutes(t.seconds), (admin ? 'revenue ' : '') + money(t.cost)];
            if (admin && t.profit !== null && t.profit !== undefined) bits.push('profit ' + money(t.profit));
            var sub = bits.join(' · ');
            var extra = admin && all > 0 ? el('small', { class: 'muted', text: plural(t.failed, 'failed call') + ' · ASR ' + Math.round(t.answered * 100 / all) + '%' }) : null;
            node.appendChild(statTile(p[1], plural(t.answered, 'call'), sub, extra));
        });
        if (live !== null && live !== undefined) {
            node.appendChild(statTile('Right now', live > 0 ? plural(live, 'live call') : 'No live calls', live > 0 ? 'in progress' : '', null));
        }
    }

    function barChart(node, days, label) {
        if (!node) return;
        clear(node);
        var max = 0;
        days.forEach(function (d) { max = Math.max(max, d.cost); });
        if (max <= 0) {
            node.appendChild(el('p', { class: 'muted small', text: 'No calls in the last ' + days.length + ' days.' }));
            return;
        }
        node.appendChild(el('p', { class: 'muted small chart-title', text: label }));
        var bars = el('div', { class: 'bars', role: 'img', 'aria-label': label });
        days.forEach(function (d, i) {
            var pct = Math.max(d.cost > 0 ? 3 : 0, Math.round(d.cost * 100 / max));
            var tip = shortDate(d.date) + ': ' + money(d.cost) + ' · ' + plural(d.answered, 'call') + ' · ' + minutes(d.seconds);
            bars.appendChild(el('div', { class: 'bar-col', title: tip }, [
                el('i', { style: 'height:' + pct + '%' }),
                el('span', { class: 'muted', text: i % 2 === days.length % 2 ? '' : shortDate(d.date).split(' ')[0] })
            ]));
        });
        node.appendChild(bars);
    }

    function callItem(call, opts) {
        opts = opts || {};
        var meta = [callTime(call.time), duration(call.seconds)];
        if (!call.status) meta.push(callCost(call.cost));
        if (opts.admin && call.username) meta.push(call.username);
        if (call.sip && opts.admin) meta.push('SIP ' + call.sip);
        if (opts.admin && call.trunk) meta.push('trunk ' + call.trunk);
        var right = [];
        if (call.recording) right.push(playButton(call.id));
        return el('li', { class: 'call' + (call.status ? ' failed' : '') }, [
            el('div', { class: 'c-main' }, [
                el('b', { text: call.number || 'unknown number' }),
                el('span', { class: 'muted small', text: place(call) })
            ]),
            el('div', { class: 'c-meta small muted' }, [meta.join(' · ')]),
            call.status ? el('div', { class: 'c-status small', text: call.status }) : null,
            right.length ? el('div', { class: 'c-extra' }, right) : null
        ]);
    }

    // ------------------------------------------------------------ announcements

    var noticesClose = $('notices-close');
    if (noticesClose) {
        noticesClose.addEventListener('click', function () {
            $('notices').hidden = true;
            post('notice_close', { id: noticesClose.getAttribute('data-id') }).catch(function () { /* shows again next time */ });
        });
    }

    // ------------------------------------------------------------ customer: home

    if (!cfg.admin && cfg.tab === 'home' && $('home-stats')) {
        post('home').then(function (data) {
            periodStats($('home-stats'), data.periods, false, data.live);
            barChart($('home-chart'), data.daily, 'Spending, last 14 days');
            var list = clear($('home-calls'));
            if (data.recent.length === 0) {
                list.appendChild(el('li', { class: 'muted small', text: 'No calls yet.' }));
            }
            data.recent.forEach(function (call) { list.appendChild(callItem(call)); });
        }).catch(function (err) {
            errorBox($('home-stats'), err);
        });
    }

    // ------------------------------------------------------------------ calls

    if (cfg.tab === 'calls') {
        var calls = { kind: 'answered', before: 0, q: '', user: cfg.user || '' };
        var rows = $('call-rows');
        var more = $('call-more');
        var csv = $('call-csv');
        var searchTimer = null;

        var updateCsv = function () {
            csv.href = '?export=calls&t=' + encodeURIComponent(cfg.csrf) + (cfg.admin && calls.user ? '&user=' + encodeURIComponent(calls.user) : '');
        };

        var loadCalls = function (append) {
            var msg = $('calls-msg');
            msg.hidden = true;
            if (!append) {
                calls.before = 0;
                clear(rows).appendChild(el('li', { class: 'muted small', text: 'Loading…' }));
            }
            busy(more, true, 'Loading…');
            var request = cfg.admin
                ? post('admin_calls', { kind: calls.kind, user: calls.user, before: calls.before, q: calls.q })
                : post('calls', { kind: calls.kind, before: calls.before, q: calls.q });
            request.then(function (data) {
                if (!append) clear(rows);
                if (cfg.admin && data.found === false) {
                    rows.appendChild(el('li', { class: 'muted', text: 'No customer with the username ' + calls.user + '.' }));
                }
                if (data.periods) periodStats($('call-stats'), data.periods, true, data.live);
                data.calls.forEach(function (call) { rows.appendChild(callItem(call, { admin: cfg.admin })); });
                if (!append && data.calls.length === 0 && data.found !== false) {
                    rows.appendChild(el('li', { class: 'muted', text: calls.q ? 'No calls to numbers with ' + calls.q + '.' : (calls.kind === 'failed' ? 'No failed calls.' : 'No calls yet.') }));
                }
                if (data.calls.length) calls.before = data.calls[data.calls.length - 1].id;
                more.hidden = !data.more;
            }).catch(function (err) {
                if (!append) clear(rows);
                say(msg, err.message, 'err');
            }).then(function () {
                busy(more, false);
            });
        };

        if (!cfg.admin) {
            post('home').then(function (data) {
                periodStats($('call-stats'), data.periods, false, data.live);
            }).catch(function (err) {
                errorBox($('call-stats'), err);
            });
        }
        Array.prototype.forEach.call(document.querySelectorAll('[data-kind]'), function (button) {
            button.addEventListener('click', function () {
                calls.kind = button.getAttribute('data-kind');
                Array.prototype.forEach.call(document.querySelectorAll('[data-kind]'), function (b) { b.classList.toggle('on', b === button); });
                loadCalls(false);
            });
        });
        $('call-search').addEventListener('input', function () {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(function () {
                calls.q = $('call-search').value.replace(/\D/g, '');
                loadCalls(false);
            }, 400);
        });
        if ($('call-user')) {
            $('call-user').addEventListener('change', function () {
                calls.user = $('call-user').value.trim();
                updateCsv();
                loadCalls(false);
            });
        }
        more.addEventListener('click', function () { loadCalls(true); });
        updateCsv();
        loadCalls(false);
    }

    // -------------------------------------------------------------- top bar

    var logoutButton = $('logout');
    if (logoutButton) {
        logoutButton.addEventListener('click', function () {
            busy(logoutButton, true, 'Logging out…');
            post('logout').catch(function () { /* shown offline after 3 minutes anyway */ }).then(function () {
                return fetch(cfg.magnus + 'index.php/authentication/logoff', { credentials: 'same-origin', cache: 'no-store' });
            })
                .catch(function () { /* the session ends anyway when it expires */ })
                .then(function () { window.top.location.href = cfg.login; });
        });
    }
    // While the page is open and visible, tell the server once a minute (admins see who is in the panel now).
    every(60, function () { post('ping').catch(function () { /* offline for a moment */ }); });

    var magnusLink = $('open-magnus');
    if (magnusLink) {
        // Admins who open MagnusBilling's own panel keep getting it at its address (see panel-addon.sh --direct).
        magnusLink.addEventListener('click', function () {
            document.cookie = 'uc_classic=1; path=/; max-age=31536000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
        });
    }

    function copyText(text, button) {
        var done = function () {
            var old = button.textContent;
            button.textContent = 'Copied ✓';
            setTimeout(function () { button.textContent = old; }, 1500);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done, function () { window.prompt('Copy this:', text); });
        } else {
            window.prompt('Copy this:', text);
        }
    }

    // ------------------------------------------------------------ SIP lines

    if (cfg.tab === 'sip') {
        document.addEventListener('click', function (ev) {
            var copy = ev.target.closest('[data-copy]');
            if (copy) {
                copyText(copy.getAttribute('data-copy'), copy);
                return;
            }
            var reveal = ev.target.closest('[data-reveal]');
            if (!reveal) return;
            var id = reveal.getAttribute('data-reveal');
            busy(reveal, true, '…');
            post('sip_secret', { id: Number(id) }).then(function (r) {
                var span = document.querySelector('.secret[data-sip="' + id + '"]');
                span.textContent = r.secret || '(none)';
                busy(reveal, false);
                reveal.removeAttribute('data-reveal');
                reveal.setAttribute('data-copy', r.secret || '');
                reveal.textContent = 'Copy';
            }).catch(function (err) {
                busy(reveal, false);
                say($('sip-msg'), err.message, 'err');
            });
        });
    }

    // ---------------------------------------------------------- saved messages

    var AUDIENCE_NAMES = { user: 'One customer', all: 'All customers', low: 'Low balance', bot: 'Bot users' };

    /** Puts a saved message in the box: replaces an empty box or the last one picked, else adds it below. */
    function useTemplate(textarea, template, memo) {
        var current = textarea.value;
        if (current.trim() === '' || current === memo.last) textarea.value = template.text;
        else textarea.value = current.replace(/\s+$/, '') + '\n\n' + template.text;
        memo.last = textarea.value;
        textarea.dispatchEvent(new Event('input'));
        textarea.focus();
        try { textarea.setSelectionRange(textarea.value.length, textarea.value.length); } catch (e) { /* older browsers */ }
    }

    function templateChips(node, templates, onPick) {
        clear(node);
        if (!templates.length) {
            node.appendChild(el('span', { class: 'muted small', text: 'No saved messages yet.' }));
            return;
        }
        templates.forEach(function (t) {
            node.appendChild(el('button', { type: 'button', class: 'tpl-chip', title: t.text, text: t.title, onclick: function () { onPick(t); } }));
        });
    }

    // ---------------------------------------------------------------- support

    function bubble(message, perspective) {
        var mine = (perspective === 'customer') === (message.from === 'customer');
        var who = message.from === 'customer'
            ? (perspective === 'customer' ? 'You' : (message.author || 'Customer'))
            : (perspective === 'customer' ? 'Support' : 'Support' + (message.author ? ' · ' + message.author : ''));
        var tags = [ago(message.time)];
        if (message.via === 'telegram') tags.push('in Telegram');
        if (message.via === 'broadcast') tags.push('message to several customers');
        if (perspective === 'customer' && message.from === 'customer' && message.read) tags.push('seen');
        return el('div', { class: 'bubble ' + (mine ? 'mine' : 'theirs'), 'data-id': message.id }, [
            el('small', { class: 'who', text: who }),
            el('p', { text: message.text }),
            el('small', { class: 'when', text: tags.join(' · ') })
        ]);
    }

    /**
     * A conversation view: thread element, older button, form, and how to load/send.
     */
    function chatView(opts) {
        var state = { first: '', last: '' };
        var render = function (data, older) {
            var thread = opts.thread;
            if (!older) clear(thread);
            if (!older && data.messages.length === 0) {
                thread.appendChild(el('p', { class: 'muted small empty', text: opts.empty }));
            }
            var frag = document.createDocumentFragment();
            data.messages.forEach(function (m) { frag.appendChild(bubble(m, opts.perspective)); });
            if (older) {
                var empty = thread.querySelector('.empty');
                if (empty) empty.remove();
                thread.insertBefore(frag, thread.firstChild);
            } else {
                thread.appendChild(frag);
                thread.scrollTop = thread.scrollHeight;
            }
            if (data.messages.length) {
                state.first = data.messages[0].id;
                if (!older) state.last = data.messages[data.messages.length - 1].id;
            }
            if (opts.older) opts.older.hidden = !data.more;
        };
        var load = function (quiet) {
            return opts.load('').then(function (data) {
                var last = data.messages.length ? data.messages[data.messages.length - 1].id : '';
                if (!quiet || last !== state.last) render(data, false);
                return data;
            }).catch(function (err) {
                if (!quiet) errorBox(opts.thread, err);
                throw err;
            });
        };
        if (opts.older) {
            opts.older.addEventListener('click', function () {
                busy(opts.older, true, 'Loading…');
                opts.load(state.first).then(function (data) { render(data, true); }).catch(function (err) {
                    say(opts.msg, err.message, 'err');
                }).then(function () { busy(opts.older, false); });
            });
        }
        opts.form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var text = opts.text.value.trim();
            if (!text) return;
            var button = opts.form.querySelector('button[type=submit]');
            busy(button, true, 'Sending…');
            opts.msg.hidden = true;
            opts.send(text).then(function (result) {
                opts.text.value = '';
                if (opts.sent) opts.sent(result);
                return load(false);
            }).catch(function (err) {
                say(opts.msg, err.message, 'err');
            }).then(function () {
                busy(button, false);
                opts.text.focus();
            });
        });
        opts.text.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' && (ev.ctrlKey || ev.metaKey)) {
                ev.preventDefault();
                opts.form.requestSubmit ? opts.form.requestSubmit() : opts.form.querySelector('button[type=submit]').click();
            }
        });
        return { load: load };
    }

    if (!cfg.admin && cfg.tab === 'support') {
        var customerChat = chatView({
            perspective: 'customer',
            thread: $('thread'),
            older: $('chat-older'),
            form: $('chat-form'),
            text: $('chat-text'),
            msg: $('chat-msg'),
            empty: 'No messages yet. Ask us anything: rates, a call that failed, a top-up, your account.',
            load: function (before) { return post('support', { before: before }); },
            send: function (text) { return post('support_send', { text: text }); },
            sent: function () { say($('chat-msg'), 'Sent. We will answer here' + (cfg.bot ? ' and in Telegram if it is connected.' : '.'), 'ok'); }
        });
        customerChat.load(false).then(function () {
            Array.prototype.forEach.call(document.querySelectorAll('a[href="?tab=support"] .count'), function (badge) { badge.remove(); });
        }).catch(function () {});
        every(20, function () { customerChat.load(true).catch(function () {}); });
    }

    /**
     * Turns a value into a small inline form: an input with Save and Cancel. save(value) returns a promise of the
     * new text to show; the form closes when it resolves.
     */
    function inlineEdit(holder, current, placeholder, save, onDone) {
        var input = el('input', { value: current, placeholder: placeholder, inputmode: 'tel', maxlength: '24', 'aria-label': placeholder });
        var ok = el('button', { type: 'submit', class: 'mini go', text: 'Save' });
        var cancel = el('button', { type: 'button', class: 'mini', text: 'Cancel' });
        var form = el('form', { class: 'inline-edit' }, [input, ok, cancel]);
        var old = Array.prototype.slice.call(holder.childNodes);
        clear(holder).appendChild(form);
        input.focus();
        input.select();
        var restore = function () {
            clear(holder);
            old.forEach(function (n) { holder.appendChild(n); });
        };
        cancel.addEventListener('click', restore);
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            busy(ok, true, 'Saving…');
            save(input.value.trim()).then(function (text) {
                restore();
                if (onDone) onDone(text);
            }).catch(function (err) {
                busy(ok, false);
                if (onDone) onDone(null, err);
            });
        });
    }

    // ------------------------------------------------------- SIP lines: caller ID

    if (cfg.tab === 'sip') {
        document.addEventListener('click', function (ev) {
            var button = ev.target.closest('[data-cid]');
            if (!button) return;
            var line = button.getAttribute('data-cid');
            var holder = button.parentNode;
            inlineEdit(holder, button.getAttribute('data-current') || '', 'e.g. 14155550123', function (value) {
                return post('sip_callerid', { line: line, callerid: value }).then(function (r) {
                    return r;
                });
            }, function (r, err) {
                if (err) { say($('sip-msg'), err.message, 'err'); return; }
                holder.querySelector('.cid-value').textContent = r.callerid;
                holder.querySelector('[data-cid]').setAttribute('data-current', r.callerid);
                say($('sip-msg'), 'Caller ID of ' + r.name + ' is now ' + r.callerid + '. Calls you make from now on show it.', 'ok');
            });
        });
    }

    // ------------------------------------------------------ security: alert level

    var alertLevels = $('alert-levels');
    if (alertLevels) {
        Array.prototype.forEach.call(alertLevels.querySelectorAll('button'), function (button) {
            button.addEventListener('click', function () {
                var buttons = alertLevels.querySelectorAll('button');
                Array.prototype.forEach.call(buttons, function (b) { b.disabled = true; });
                post('alert_set', { level: button.getAttribute('data-level') }).then(function (a) {
                    Array.prototype.forEach.call(buttons, function (b) { b.classList.toggle('on', Number(b.getAttribute('data-level')) === Number(a.level)); });
                    $('alert-badge').textContent = a.level > 0 ? 'On' : 'Off';
                    $('alert-badge').className = 'badge' + (a.level > 0 ? ' ok' : '');
                    say($('alert-msg'), a.level > 0 ? 'Saved. We will warn you when your balance drops below ' + money(a.level) + '.' : 'Low-balance alerts are off.', 'ok');
                }).catch(function (err) {
                    say($('alert-msg'), err.message, 'err');
                }).then(function () {
                    Array.prototype.forEach.call(buttons, function (b) { b.disabled = false; });
                });
            });
        });
    }

    // ---------------------------------------------------- security: change password

    var pwForm = $('pw-form');
    if (pwForm) {
        pwForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var msg = $('pw-msg');
            var next = $('pw-new').value;
            if (next !== $('pw-again').value) {
                say(msg, 'The two new passwords are not the same.', 'err');
                $('pw-again').focus();
                return;
            }
            if (!/^[^\s'"]{6,30}$/.test(next)) {
                say(msg, 'Use 6 to 30 characters without spaces or quotes.', 'err');
                $('pw-new').focus();
                return;
            }
            var button = $('pw-save');
            busy(button, true, 'Saving…');
            post('password', { current: $('pw-current').value, new: next }).then(function () {
                pwForm.reset();
                say(msg, 'Your password is changed. Use the new one next time you log in.', 'ok');
            }).catch(function (err) {
                say(msg, err.message, 'err');
            }).then(function () {
                busy(button, false);
            });
        });
    }

    // ====================================================================== admin

    if (!cfg.admin) {
        return;
    }

    /** "🟢 in the panel now", "last login 3 Dec 14:05", "never logged in" */
    function loginText(c) {
        if (c.online) return '🟢 in the panel now';
        if (c.seen) return 'in the panel ' + ago(c.seen);
        return c.last_login ? 'last login ' + callTime(c.last_login) : 'no login seen';
    }

    function statusBadge(status) {
        var cls = { active: 'ok', pending: 'warn', blocked: 'err' }[status] || '';
        return el('span', { class: 'badge ' + cls, text: status });
    }

    // ------------------------------------------------------------- dashboard

    function kpi(label, value, sub, href) {
        var body = [el('span', { class: 'muted small', text: label }), el('b', { text: value }), sub ? el('small', { class: 'muted', text: sub }) : null];
        return href ? el('a', { class: 'kpi', href: href }, body) : el('div', { class: 'kpi' }, body);
    }

    function smallTable(title, headers, rowsData) {
        var card = el('section', { class: 'card' }, [el('h2', { text: title })]);
        if (rowsData.length === 0) {
            card.appendChild(el('p', { class: 'muted small', text: 'Nothing yet today.' }));
            return card;
        }
        var table = el('table', { class: 'mini-table' }, [
            el('thead', {}, [el('tr', {}, headers.map(function (h) { return el('th', { text: h }); }))]),
            el('tbody', {}, rowsData.map(function (r) {
                return el('tr', {}, r.map(function (c) { return el('td', {}, [c]); }));
            }))
        ]);
        card.appendChild(el('div', { class: 'table-wrap' }, [table]));
        return card;
    }

    function setStatus(customer, status, button, done) {
        var verb = status === 'active' ? (customer.status === 'pending' ? 'Activate' : 'Unblock') : 'Block';
        var warning = status === 'blocked' ? ' They will not be able to log in or make calls.' : '';
        if (!confirmText(verb + ' ' + customer.username + '?' + warning)) return;
        busy(button, true, verb === 'Block' ? 'Blocking…' : 'Saving…');
        post('user_status', { id: customer.id, status: status }).then(function (after) {
            done(after, null);
        }).catch(function (err) {
            busy(button, false);
            done(null, err);
        });
    }

    function loadDashboard() {
        var root = $('dash');
        post('dashboard').then(function (d) {
            clear(root);
            var u = d.users;
            root.appendChild(el('section', { class: 'kpis' }, [
                kpi('Customers', u.total.toLocaleString(), u.active + ' active · ' + u.pending + ' pending · ' + u.blocked + ' blocked', '?tab=users'),
                kpi('New sign-ups', u.new_today.toLocaleString() + ' today', u.new_week + ' in the last 7 days', '?tab=users'),
                kpi('Called this week', u.callers_week === null ? '–' : u.callers_week.toLocaleString(), 'customers who made a call', null),
                kpi('Telegram connected', u.linked.toLocaleString(), u.total ? Math.round(u.linked * 100 / u.total) + '% of customers' : '', null),
                kpi('Low balance', u.low.toLocaleString(), 'active, below ' + money(u.low_threshold), '?tab=users'),
                kpi('Customer balances', money(u.balance), 'total credit on accounts', null),
                kpi('Support', d.support.waiting ? plural(d.support.waiting, 'conversation') : 'All answered', d.support.waiting ? 'waiting for a reply' : 'nothing waiting', '?tab=inbox'),
                kpi('Top-ups today', d.topups.today.amount, plural(d.topups.today.count, 'payment') + ' · 7 days: ' + d.topups.week.amount, null),
                d.online ? kpi('In the panel now', d.online.customers.length.toLocaleString(), plural(d.online.today, 'customer') + ' today' + (d.online.admins.length ? ' · ' + plural(d.online.admins.length, 'admin') + ' online' : ''), '?tab=users&filter=online') : null
            ]));
            if (d.online) {
                root.appendChild(onlineCard(d.online));
            }
            if (d.topups.attention > 0) {
                root.appendChild(el('p', { class: 'msg warn', text: '⚠️ ' + plural(d.topups.attention, 'payment') + ' need attention. Open 📋 Recent orders in the Telegram bot.' }));
            }

            if (d.pending.length) {
                var pend = el('section', { class: 'card' }, [
                    el('div', { class: 'row' }, [el('h2', { text: '🕓 Waiting for activation' }), link('?tab=users', 'All customers →', 'small')]),
                    el('p', { class: 'muted small', text: 'New sign-ups activate themselves in Telegram. You can also activate them here.' })
                ]);
                var list = el('ul', { class: 'plain' });
                d.pending.forEach(function (c) {
                    var li = el('li', { class: 'pending-row' }, [
                        el('span', {}, [el('b', { text: c.username }), el('small', { class: 'muted', text: ' ' + [c.name, c.email, c.created ? 'signed up ' + callTime(c.created) : ''].filter(Boolean).join(' · ') })])
                    ]);
                    if (d.can.block) {
                        var button = el('button', { type: 'button', class: 'btn small-btn', text: 'Activate' });
                        button.addEventListener('click', function () {
                            setStatus(c, 'active', button, function (after, err) {
                                if (err) { window.alert(err.message); return; }
                                li.replaceWith(el('li', { class: 'muted small', text: '✅ ' + after.username + ' is active.' }));
                            });
                        });
                        li.appendChild(button);
                    }
                    list.appendChild(li);
                });
                pend.appendChild(list);
                root.appendChild(pend);
            }

            if (d.calls) {
                var callsCard = el('section', { class: 'card' }, [
                    el('div', { class: 'row' }, [el('h2', { text: '📞 Calls' }), link('?tab=calls', 'All calls →', 'small')])
                ]);
                var stats = el('div', { class: 'stats' });
                periodStats(stats, d.calls.periods, true, d.calls.live);
                callsCard.appendChild(stats);
                var chart = el('div', { class: 'chart' });
                callsCard.appendChild(chart);
                root.appendChild(callsCard);
                barChart(chart, d.calls.daily, 'Revenue, last 14 days');

                var two = el('div', { class: 'two' });
                two.appendChild(smallTable('Top customers today', ['Customer', 'Calls', 'Minutes', 'Spent'], d.calls.top.map(function (t) {
                    return [link('?tab=calls&user=' + encodeURIComponent(t.username), t.username), t.answered.toLocaleString(), minutes(t.seconds), money(t.cost)];
                })));
                two.appendChild(smallTable('Countries today', ['Country', 'Answered', 'Failed', 'Minutes'], d.calls.countries.map(function (c) {
                    return [c.flag + ' ' + c.name, c.answered.toLocaleString(), c.failed.toLocaleString(), minutes(c.seconds)];
                })));
                root.appendChild(two);
            } else {
                root.appendChild(el('p', { class: 'msg warn', text: 'Call records could not be read right now.' }));
            }
            root.appendChild(el('p', { class: 'muted small', text: 'Updated ' + new Date().toLocaleTimeString() + ' · refreshes every minute.' }));
        }).catch(function (err) {
            errorBox(root, err);
        });
    }

    function onlineCard(o) {
        var card = el('section', { class: 'card' }, [
            el('div', { class: 'row' }, [
                el('h2', { text: '🟢 In the panel now' }),
                o.customers.length > 8 ? link('?tab=users&filter=online', 'All ' + o.customers.length + ' →', 'small') : null
            ])
        ]);
        if (!o.customers.length) {
            card.appendChild(el('p', { class: 'muted small', text: 'No customer has the panel open right now.' }));
        } else {
            var table = el('table', { class: 'mini-table' }, [
                el('thead', {}, [el('tr', {}, ['Customer', 'Balance', 'Since', 'Device', 'IP'].map(function (h) { return el('th', { text: h }); }))]),
                el('tbody', {}, o.customers.slice(0, 8).map(function (c) {
                    return el('tr', {}, [
                        el('td', {}, [link('?tab=users&q=' + encodeURIComponent(c.username), c.username), ' ', statusBadge(c.status)]),
                        el('td', { text: money(c.credit) }),
                        el('td', { text: ago(c.since).replace(' ago', '') }),
                        el('td', { text: c.device || '–' }),
                        el('td', {}, [el('code', { text: c.ip || '–' })])
                    ]);
                }))
            ]);
            card.appendChild(el('div', { class: 'table-wrap' }, [table]));
        }
        if (o.admins.length) {
            card.appendChild(el('p', { class: 'muted small', text: 'Admins: ' + o.admins.map(function (a) { return a.username + ' (' + a.device + ')'; }).join(', ') }));
        }
        card.appendChild(el('p', { class: 'muted small', text: 'Someone counts as online while the panel is open on their screen (checked every minute) until they log out.' }));
        return card;
    }

    if (cfg.tab === 'dash') {
        loadDashboard();
        every(60, loadDashboard);
    }

    // -------------------------------------------------------- desk phone status

    if ($('device')) {
        var devPaint = function (d) {
            $('dev-badge').textContent = d.on ? 'On' : 'Off';
            $('dev-badge').className = 'badge' + (d.on ? ' ok' : '');
            $('dev-off').hidden = !d.on;
            $('dev-create').textContent = d.on ? 'Make a new link' : 'Make a link';
            $('dev-info').textContent = d.on
                ? 'Made by ' + d.by + ', ' + ago(d.at) + (d.reply ? ' · may answer support with saved messages' : ' · read only')
                    + (d.used ? ' · last read by the phone ' + ago(d.used) : ' · not used by a phone yet') + '.'
                : 'No link: no desk phone can read the numbers.';
        };
        post('device_info').then(devPaint).catch(function (err) { say($('dev-msg'), err.message, 'err'); });
        $('dev-create').addEventListener('click', function () {
            if ($('dev-off').hidden === false && !confirmText('Make a new link? The phone using the old one stops showing the numbers until you give it the new link.')) return;
            busy($('dev-create'), true, 'Making…');
            post('device_create', { reply: $('dev-reply').checked }).then(function (d) {
                devPaint(d);
                $('dev-url').value = d.url;
                $('dev-new').hidden = false;
                $('dev-url').select();
                say($('dev-msg'), 'Copy the link now: it is not shown again. On the phone: Menu → Wi-Fi & SIP setup → Admin screen.', 'ok');
            }).catch(function (err) {
                say($('dev-msg'), err.message, 'err');
            }).then(function () { busy($('dev-create'), false); });
        });
        $('dev-copy').addEventListener('click', function () { copyText($('dev-url').value, $('dev-copy')); });
        $('dev-off').addEventListener('click', function () {
            if (!confirmText('Turn off the desk phone status link? The phone stops showing the numbers.')) return;
            post('device_off').then(function (d) {
                devPaint(d);
                $('dev-new').hidden = true;
                $('dev-url').value = '';
                say($('dev-msg'), 'Turned off.', 'ok');
            }).catch(function (err) { say($('dev-msg'), err.message, 'err'); });
        });
    }

    // -------------------------------------------------------------- activity

    if (cfg.tab === 'activity') {
        var act = { q: '', before: 0 };
        var actRows = $('act-rows');
        var actTimer = null;
        var loadActivity = function (more) {
            if (!more) {
                act.before = 0;
                clear(actRows).appendChild(el('li', { class: 'muted small', text: 'Loading…' }));
            }
            busy($('act-more'), true, 'Loading…');
            post('activity', act).then(function (data) {
                if (!more) clear(actRows);
                if (!more && !data.entries.length) {
                    actRows.appendChild(el('li', { class: 'muted small', text: act.q ? 'Nothing found.' : 'No changes recorded yet. Changes made from now on show here.' }));
                }
                data.entries.forEach(function (e) {
                    actRows.appendChild(el('li', {}, [
                        el('div', {}, [el('b', { text: e.action }), e.target ? el('span', {}, [' · ', link('?tab=users&q=' + encodeURIComponent(e.target), e.target)]) : null]),
                        el('small', { class: 'muted', text: ago(e.at) + ' · by ' + e.actor + (e.detail ? ' · ' + e.detail : '') })
                    ]));
                    act.before = e.at;
                });
                $('act-more').hidden = !data.more;
            }).catch(function (err) {
                say($('act-msg'), err.message, 'err');
            }).then(function () {
                busy($('act-more'), false);
            });
        };
        $('act-search').addEventListener('input', function () {
            clearTimeout(actTimer);
            actTimer = setTimeout(function () {
                act.q = $('act-search').value.trim();
                loadActivity(false);
            }, 350);
        });
        $('act-more').addEventListener('click', function () { loadActivity(true); });
        loadActivity(false);
    }

    // ------------------------------------------------------------- customers

    if (cfg.tab === 'users') {
        var start = new URLSearchParams(window.location.search);
        var users = { filter: start.get('filter') || 'all', q: (start.get('q') || '').slice(0, 60), page: 0 };
        var userRows = $('user-rows');
        var userTimer = null;
        $('user-search').value = users.q;
        Array.prototype.forEach.call(document.querySelectorAll('[data-filter]'), function (b) { b.classList.toggle('on', b.getAttribute('data-filter') === users.filter); });
        var updateUserCsv = function () {
            $('user-csv').href = '?export=customers&t=' + encodeURIComponent(cfg.csrf) + '&filter=' + encodeURIComponent(users.filter) + '&q=' + encodeURIComponent(users.q);
        };

        // 👤 Details: plan, SIP lines, latest balance changes, calls, panel visits and the admins' private note.
        var detailBox = function (c, box) {
            clear(box).appendChild(el('p', { class: 'muted small', text: 'Loading…' }));
            post('customer_card', { id: c.id }).then(function (d) {
                clear(box);
                var facts = [
                    ['Plan', d.plan || '–'],
                    ['Joined', d.customer.created ? callTime(d.customer.created) : '–'],
                    ['Last call', d.customer.last_call ? callTime(d.customer.last_call) : 'none'],
                    ['Panel', d.panel ? (d.panel.online ? '🟢 open now · ' : 'last seen ' + ago(d.panel.last_seen) + ' · ') + (d.panel.device || '') + (d.panel.ip ? ' · ' + d.panel.ip : '') : (d.customer.last_login ? 'last login ' + callTime(d.customer.last_login) : 'never opened')],
                    ['Telegram', d.customer.telegram ? plural(d.customer.telegram, 'chat') + ' connected' : 'not connected'],
                    ['Own caller ID', d.customer.cid ? 'customer may change it' : 'locked']
                ];
                box.appendChild(el('dl', { class: 'facts' }, facts.map(function (f) { return el('div', {}, [el('dt', { text: f[0] }), el('dd', { text: f[1] })]); })));
                if (d.calls) {
                    var stats = el('div', { class: 'stats' });
                    periodStats(stats, d.calls, true);
                    box.appendChild(stats);
                }
                var lines = el('div', { class: 'c-col' }, [el('h3', { text: '☎️ SIP lines' })]);
                if (!d.lines.length) lines.appendChild(el('p', { class: 'muted small', text: 'No SIP lines.' }));
                d.lines.forEach(function (l) {
                    var cid = el('span', { class: 'cid' }, [' · caller ID ', el('b', { class: 'cid-value', text: l.callerid || 'not set' })]);
                    if (d.can.sip) {
                        var edit = el('button', { type: 'button', class: 'link small', text: '✏️', title: 'Change the caller ID of ' + l.name, 'aria-label': 'Change the caller ID of ' + l.name });
                        edit.addEventListener('click', function () {
                            inlineEdit(cid, l.callerid, 'e.g. 14155550123', function (value) {
                                return post('admin_sip_cid', { id: c.id, line: l.name, callerid: value });
                            }, function (r, err) {
                                if (err) { say($('users-msg'), err.message, 'err'); return; }
                                l.callerid = r.callerid;
                                cid.querySelector('.cid-value').textContent = r.callerid;
                                say($('users-msg'), 'Caller ID of ' + r.name + ' is now ' + r.callerid + '.', 'ok');
                            });
                        });
                        cid.appendChild(edit);
                    }
                    lines.appendChild(el('p', { class: 'small' }, [
                        el('span', { class: 'dot ' + (l.online ? 'on' : 'off'), title: l.online ? 'Phone connected' : 'No phone connected' }), ' ',
                        el('b', { text: l.name }), cid,
                        l.online ? el('small', { class: 'muted', text: ' · ' + [l.phone, l.ip].filter(Boolean).join(' · ') }) : el('small', { class: 'muted', text: ' · offline' })
                    ]));
                });
                var refills = el('div', { class: 'c-col' }, [el('h3', { text: '💳 Latest balance changes' })]);
                if (!d.refills.length) refills.appendChild(el('p', { class: 'muted small', text: 'None yet.' }));
                d.refills.forEach(function (r) {
                    refills.appendChild(el('p', { class: 'small' }, [
                        el('b', { class: r.amount < 0 ? 'neg' : 'pos', text: (r.amount > 0 ? '+' : '') + money(r.amount) }), ' ',
                        el('small', { class: 'muted', text: callTime(r.date) + (r.note ? ' · ' + r.note : '') })
                    ]));
                });
                box.appendChild(el('div', { class: 'two' }, [lines, refills]));

                var noteText = el('textarea', { rows: '3', maxlength: '2000', placeholder: 'Only admins see this. E.g. "Pays by bank transfer", "Asked for a callback on Friday"', 'aria-label': 'Admin note' });
                noteText.value = d.note ? d.note.text : '';
                var noteInfo = el('small', { class: 'muted', text: d.note ? 'Last changed by ' + d.note.by + ', ' + ago(d.note.at) : '' });
                var note = el('div', { class: 'c-note' }, [el('h3', { text: '🗒 Admin note' }), noteText]);
                if (d.can.block) {
                    var save = el('button', { type: 'button', class: 'mini', text: 'Save note' });
                    save.addEventListener('click', function () {
                        busy(save, true, 'Saving…');
                        post('note_save', { id: c.id, text: noteText.value }).then(function (r) {
                            noteInfo.textContent = r.note ? 'Saved · ' + r.note.by + ', just now' : 'Note deleted.';
                        }).catch(function (err) {
                            noteInfo.textContent = err.message;
                        }).then(function () { busy(save, false); });
                    });
                    note.appendChild(el('div', { class: 'row' }, [noteInfo, save]));
                } else {
                    noteText.readOnly = true;
                    note.appendChild(noteInfo);
                }
                box.appendChild(note);
            }).catch(function (err) {
                errorBox(box, err);
            });
        };

        var userCard = function (c, can) {
            var card = el('div', { class: 'user' });
            var paint = function (customer) {
                clear(card);
                c = customer;
                var details = [c.name, c.email, c.phone, c.created ? 'joined ' + shortDate(c.created) : '', c.last_call ? 'last call ' + callTime(c.last_call) : 'no calls yet', loginText(c)]
                    .filter(Boolean).join(' · ');
                card.appendChild(el('div', { class: 'u-main' }, [
                    el('div', { class: 'u-name' }, [
                        c.online ? el('span', { class: 'dot on', title: 'In the panel now' }) : null,
                        el('b', { text: c.username }), ' ', statusBadge(c.status),
                        c.telegram ? el('span', { class: 'badge tg', title: 'Telegram connected', text: '✈ Telegram' }) : null,
                        c.cdr ? el('span', { class: 'badge cdr', title: 'This customer sees their calls and call prices', text: '📜 Call records' }) : null,
                        c.cid ? el('span', { class: 'badge cdr', title: 'This customer may change the caller ID of their SIP lines', text: '📞 Own caller ID' }) : null
                    ]),
                    el('small', { class: 'muted', text: details })
                ]));
                card.appendChild(el('div', { class: 'u-credit' }, [el('b', { text: money(c.credit) }), el('small', { class: 'muted', text: 'balance' })]));
                var actions = el('div', { class: 'u-actions' });
                var box = el('div', { class: 'u-detail', hidden: true });
                var db = el('button', { type: 'button', class: 'mini', text: '👤 Details', 'aria-expanded': 'false' });
                db.addEventListener('click', function () {
                    box.hidden = !box.hidden;
                    db.setAttribute('aria-expanded', box.hidden ? 'false' : 'true');
                    if (!box.hidden) detailBox(c, box);
                });
                actions.appendChild(db);
                if (can.block) {
                    var target = c.status === 'active' ? 'blocked' : 'active';
                    var label = c.status === 'pending' ? 'Activate' : (c.status === 'active' ? 'Block' : 'Unblock');
                    var sb = el('button', { type: 'button', class: 'mini' + (target === 'blocked' ? ' danger' : ' go'), text: label });
                    sb.addEventListener('click', function () {
                        setStatus(c, target, sb, function (after, err) {
                            if (err) { say($('users-msg'), err.message, 'err'); return; }
                            paint(after);
                        });
                    });
                    actions.appendChild(sb);
                }
                if (can.credit) {
                    var cb = el('button', { type: 'button', class: 'mini', text: '± Credit' });
                    cb.addEventListener('click', function () {
                        form.hidden = !form.hidden;
                        if (!form.hidden) form.querySelector('input').focus();
                    });
                    actions.appendChild(cb);
                }
                if (can.block) {
                    var rb = el('button', { type: 'button', class: 'mini', text: c.cdr ? '📜 Hide calls' : '📜 Show calls',
                        title: c.cdr ? 'Hide calls and call prices from this customer (panel and bot)' : 'Let this customer see their calls and call prices (panel and bot)' });
                    rb.addEventListener('click', function () {
                        var on = !c.cdr;
                        if (!confirmText(on
                            ? 'Show call records to ' + c.username + '?\nIn the panel and the bot they will see all their calls with prices, failed calls and recordings.'
                            : 'Hide call records from ' + c.username + '?\nTheir calls and call prices disappear from the panel and from the bot\u2019s detailed list.')) return;
                        busy(rb, true, 'Saving…');
                        post('user_cdr', { id: c.id, on: on }).then(function (after) {
                            paint(after);
                            say($('users-msg'), 'Call records are ' + (after.cdr ? 'on' : 'off') + ' for ' + after.username + '.', 'ok');
                        }).catch(function (err) {
                            busy(rb, false);
                            say($('users-msg'), err.message, 'err');
                        });
                    });
                    actions.appendChild(rb);
                    var ib = el('button', { type: 'button', class: 'mini', text: c.cid ? '📞 Lock caller ID' : '📞 Allow caller ID',
                        title: c.cid ? 'The customer may no longer change the caller ID of their SIP lines' : 'Let the customer change the caller ID of their SIP lines (panel and bot)' });
                    ib.addEventListener('click', function () {
                        var on = !c.cid;
                        if (!confirmText(on
                            ? 'Let ' + c.username + ' change the caller ID of their SIP lines?\nIn the panel (☎️ SIP lines) and in the bot. You get a Telegram message for every change.'
                            : 'Lock the caller ID of ' + c.username + '?\nThey can no longer change it; the current caller ID stays.')) return;
                        busy(ib, true, 'Saving…');
                        post('user_cid', { id: c.id, on: on }).then(function (after) {
                            paint(after);
                            say($('users-msg'), after.username + (after.cid ? ' can now change their caller ID.' : '\u2019s caller ID is locked.'), 'ok');
                        }).catch(function (err) {
                            busy(ib, false);
                            say($('users-msg'), err.message, 'err');
                        });
                    });
                    actions.appendChild(ib);
                }
                actions.appendChild(link('?tab=inbox&thread=' + encodeURIComponent(c.username.toLowerCase()), '✉️ Message', 'mini'));
                if (can.calls) actions.appendChild(link('?tab=calls&user=' + encodeURIComponent(c.username), '📞 Calls', 'mini'));
                card.appendChild(actions);
                card.appendChild(box);

                var form = el('form', { class: 'u-form', hidden: true }, [
                    el('input', { name: 'amount', inputmode: 'decimal', placeholder: 'Amount, e.g. 10 or -5', required: true, 'aria-label': 'Amount' }),
                    el('input', { name: 'note', maxlength: '80', placeholder: 'Note (optional)', 'aria-label': 'Note' }),
                    el('button', { type: 'submit', class: 'btn small-btn', text: 'Apply' })
                ]);
                form.addEventListener('submit', function (ev) {
                    ev.preventDefault();
                    var amount = form.elements.amount.value.trim();
                    if (!confirmText((amount.charAt(0) === '-' ? 'Remove ' : 'Add ') + money(Math.abs(parseFloat(amount.replace(',', '.')) || 0)) + (amount.charAt(0) === '-' ? ' from ' : ' to ') + c.username + '?')) return;
                    var button = form.querySelector('button');
                    busy(button, true, 'Saving…');
                    post('user_credit', { id: c.id, amount: amount, note: form.elements.note.value }).then(function (r) {
                        paint(r.customer);
                        say($('users-msg'), 'Balance of ' + r.customer.username + ' is now ' + money(r.customer.credit) + '.', 'ok');
                    }).catch(function (err) {
                        busy(button, false);
                        say($('users-msg'), err.message, 'err');
                    });
                });
                card.appendChild(form);
            };
            paint(c);
            return card;
        };

        var loadUsers = function () {
            updateUserCsv();
            clear(userRows).appendChild(el('p', { class: 'muted small', text: 'Loading…' }));
            post('users', users).then(function (data) {
                clear(userRows);
                var from = data.page * 25 + 1;
                $('user-total').textContent = data.total === 0 ? 'No customers found.'
                    : 'Showing ' + from + '–' + (from + data.customers.length - 1) + ' of ' + plural(data.total, 'customer') + (users.filter === 'low' ? ' (balance below ' + money(data.low_threshold) + ')' : '')
                        + (users.filter === 'online' ? ' with the panel open right now' : '');
                if (data.total === 0 && users.filter === 'online') $('user-total').textContent = 'No customer has the panel open right now.';
                data.customers.forEach(function (c) { userRows.appendChild(userCard(c, data.can)); });
                $('user-prev').hidden = data.page === 0;
                $('user-next').hidden = !data.more;
            }).catch(function (err) {
                errorBox(userRows, err);
            });
        };

        Array.prototype.forEach.call(document.querySelectorAll('[data-filter]'), function (button) {
            button.addEventListener('click', function () {
                users.filter = button.getAttribute('data-filter');
                users.page = 0;
                Array.prototype.forEach.call(document.querySelectorAll('[data-filter]'), function (b) { b.classList.toggle('on', b === button); });
                loadUsers();
            });
        });
        $('user-search').addEventListener('input', function () {
            clearTimeout(userTimer);
            userTimer = setTimeout(function () {
                users.q = $('user-search').value.trim();
                users.page = 0;
                loadUsers();
            }, 350);
        });
        $('user-prev').addEventListener('click', function () { users.page = Math.max(0, users.page - 1); loadUsers(); });
        $('user-next').addEventListener('click', function () { users.page += 1; loadUsers(); });
        loadUsers();
    }

    // ------------------------------------- customers: set balances of inactive accounts to 0

    if (cfg.tab === 'users' && $('clear-form')) {
        var clearForm = $('clear-form');
        var clearBox = $('clear-result');
        var clearMsg = $('clear-msg');
        var clearKind = function () {
            var checked = clearForm.querySelector('input[name="clear-kind"]:checked');
            return checked ? checked.value : 'blocked';
        };
        // "3 blocked (inactive) accounts", "1 account with no calls and no top-ups for 90 days"
        var clearWho = function (p, n) {
            if (p.kind === 'nologin') return plural(n, 'account') + ' with no login, no calls and no top-ups for ' + p.days + ' days';
            return p.kind === 'idle' ? plural(n, 'account') + ' with no calls and no top-ups for ' + p.days + ' days' : plural(n, 'blocked (inactive) account');
        };
        var csvLink = function (rows) {
            var lines = ['Username,Status,Removed'];
            rows.forEach(function (r) { lines.push([r.username, r.status, r.amount.toFixed(4)].map(function (v) { return '"' + String(v).replace(/"/g, '""') + '"'; }).join(',')); });
            var a = link('#', '⬇ List of changed accounts (CSV)', 'small');
            a.href = URL.createObjectURL(new Blob([lines.join('\r\n') + '\r\n'], { type: 'text/csv' }));
            a.setAttribute('download', 'balances-set-to-0-' + new Date().toISOString().slice(0, 10) + '.csv');
            return a;
        };
        $('clear-days').addEventListener('change', function () {
            clearForm.querySelector('input[value="idle"]').checked = true;
        });
        $('clear-days-login').addEventListener('change', function () {
            clearForm.querySelector('input[value="nologin"]').checked = true;
        });
        var clearDays = function () {
            return parseInt($(clearKind() === 'nologin' ? 'clear-days-login' : 'clear-days').value, 10);
        };

        var runClear = function (p, button) {
            var bar = el('span');
            var status = el('p', { class: 'small muted', text: 'Starting…' });
            var cleared = [];
            clear(clearBox).appendChild(el('div', { class: 'clear-bar' }, [bar]));
            clearBox.appendChild(status);
            var show = function (r) {
                cleared = cleared.concat(r.cleared);
                bar.style.width = Math.round(r.next * 100 / Math.max(1, r.total)) + '%';
                status.textContent = r.next + ' of ' + r.total + ' checked · ' + plural(r.done, 'balance') + ' set to 0 · ' + money(r.removed) + ' removed';
            };
            var finish = function (r, err) {
                busy(button, false);
                if (r) status.hidden = true;
                var parts = [el('p', { class: 'clear-sum' }, r
                    ? [el('b', { text: plural(r.done, 'balance') + ' set to 0' }), ' · ' + money(r.removed) + ' removed'
                        + (r.skipped ? ' · ' + plural(r.skipped, 'account') + ' skipped (balance or activity changed meanwhile)' : '')]
                    : [el('b', { text: 'Stopped.' })])];
                if (cleared.length) parts.push(csvLink(cleared));
                clearBox.appendChild(el('div', {}, parts));
                if (err) say(clearMsg, err.message, 'err');
                else say(clearMsg, 'Done. Each change is a refill in MagnusBilling with a note.', 'ok');
                loadUsers();
            };
            var step = function (r) {
                show(r);
                if (r.finished) { finish(r, null); return; }
                post('clear_more', { job: r.job }).then(step).catch(function (err) { finish(null, err); });
            };
            post('clear_start', { kind: p.kind, days: p.days, expect: p.count }).then(step).catch(function (err) { finish(null, err); });
        };

        clearForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var button = $('clear-check');
            clearMsg.hidden = true;
            busy(button, true, 'Checking…');
            post('clear_preview', { kind: clearKind(), days: clearDays() }).then(function (p) {
                busy(button, false);
                clear(clearBox);
                clearBox.hidden = false;
                if (!p.count) {
                    clearBox.appendChild(el('p', { class: 'clear-sum', text: (p.kind === 'nologin' ? 'No account with no login, no calls and no top-ups for ' + p.days + ' days'
                        : p.kind === 'idle' ? 'No account with no calls and no top-ups for ' + p.days + ' days' : 'No blocked (inactive) account') + ' has credit left. Nothing to do.' }));
                    return;
                }
                clearBox.appendChild(el('p', { class: 'clear-sum' }, [
                    el('b', { text: clearWho(p, p.count) }), ' · ', el('b', { text: money(p.total) }), ' credit left in total'
                ]));
                var list = el('div', { class: 'users clear-list' });
                p.customers.forEach(function (c) {
                    list.appendChild(el('div', { class: 'user' }, [
                        el('div', { class: 'u-main' }, [
                            el('div', { class: 'u-name' }, [el('b', { text: c.username }), ' ', statusBadge(c.status)]),
                            el('small', { class: 'muted', text: [c.name, c.last_call ? 'last call ' + callTime(c.last_call) : 'no calls yet', loginText(c), c.created ? 'joined ' + shortDate(c.created) : ''].filter(Boolean).join(' · ') })
                        ]),
                        el('div', { class: 'u-credit' }, [el('b', { text: money(c.credit) }), el('small', { class: 'muted', text: 'balance' })])
                    ]));
                });
                clearBox.appendChild(list);
                if (p.count > p.customers.length) {
                    clearBox.appendChild(el('p', { class: 'muted small', text: 'The ' + p.customers.length + ' largest balances are shown; all ' + p.count + ' accounts are included.' }));
                }
                var go = el('button', { type: 'button', class: 'btn danger', text: p.count === 1 ? 'Set this balance to 0' : 'Set these ' + p.count + ' balances to 0' });
                go.addEventListener('click', function () {
                    if (!confirmText('Set the balance of ' + clearWho(p, p.count) + ' to 0?\n'
                        + money(p.total) + ' is removed in total. This cannot be undone in one step (you can give credit back per account with ± Credit).')) return;
                    busy(go, true, 'Working…');
                    runClear(p, go);
                });
                clearBox.appendChild(el('div', { class: 'actions' }, [go]));
            }).catch(function (err) {
                busy(button, false);
                say(clearMsg, err.message, 'err');
            });
        });
    }

    // ----------------------------------------------------------------- inbox

    if (cfg.tab === 'inbox') {
        var inbox = { waiting: 1, q: '', current: cfg.thread ? cfg.thread.toLowerCase() : '' };
        var threadList = $('threads');
        var conv = $('conv');
        var openChat = null;
        var inboxTimer = null;

        var loadThreads = function () {
            return post('inbox', inbox).then(function (data) {
                clear(threadList);
                if (data.threads.length === 0) {
                    threadList.appendChild(el('li', { class: 'muted small', text: inbox.waiting ? 'Nothing waiting. All conversations are answered. 🎉' : 'No conversations yet.' }));
                }
                if (!inbox.current && data.threads.length && window.innerWidth >= 861) {
                    setTimeout(function () { openThread(data.threads[0].thread); }, 0); // desktop: show the newest one
                }
                data.threads.forEach(function (t) {
                    var last = t.last || { text: '', time: 0, from: 'customer' };
                    var item = el('li', {}, [el('button', {
                        type: 'button',
                        class: 'thread-item' + (t.thread === inbox.current ? ' on' : '') + (t.unread ? ' unread' : ''),
                        onclick: function () { openThread(t.thread); }
                    }, [
                        el('span', { class: 't-top' }, [el('b', { text: t.name }), t.unread ? el('span', { class: 'count', text: String(t.unread) }) : null]),
                        el('span', { class: 't-last small muted', text: (last.from === 'support' ? 'You: ' : '') + last.text.slice(0, 90) }),
                        el('small', { class: 'muted', text: ago(last.time) + (last.via === 'telegram' ? ' · Telegram' : last.via === 'panel' ? ' · panel' : '') })
                    ])]);
                    threadList.appendChild(item);
                });
            }).catch(function (err) {
                errorBox(threadList, err);
            });
        };

        var savedReplies = null;
        var openThread = function (thread) {
            inbox.current = thread;
            Array.prototype.forEach.call(threadList.querySelectorAll('.thread-item'), function (b) { b.classList.remove('on'); });
            clear(conv);
            var head = el('div', { class: 'conv-head' }, [el('p', { class: 'muted small', text: 'Loading…' })]);
            var older = el('button', { type: 'button', class: 'link small', hidden: true, text: 'Show older messages' });
            var box = el('div', { class: 'thread' });
            var text = el('textarea', { rows: '3', maxlength: '3000', placeholder: 'Type your reply, or pick a saved message… (Ctrl+Enter sends)', required: true, 'aria-label': 'Reply' });
            var form = el('form', { class: 'composer' }, [text, el('button', { type: 'submit', class: 'btn', text: 'Send' })]);
            var msg = el('p', { class: 'msg', role: 'status', hidden: true });
            var chips = el('div', { class: 'tpl-chips scroll', 'aria-label': 'Saved messages' });
            var memo = { last: '' };
            var showChips = function (list) {
                var replies = list.filter(function (t) { return t.audience === '' || t.audience === 'user'; });
                templateChips(chips, replies.length ? replies : list, function (t) { useTemplate(text, t, memo); });
                chips.appendChild(link('?tab=send#saved', 'Edit…', 'tpl-edit small'));
            };
            if (savedReplies) showChips(savedReplies);
            else {
                post('templates').then(function (data) {
                    savedReplies = data.templates;
                    showChips(savedReplies);
                }).catch(function () { chips.hidden = true; });
            }
            conv.appendChild(head);
            conv.appendChild(older);
            conv.appendChild(box);
            conv.appendChild(chips);
            conv.appendChild(form);
            conv.appendChild(msg);
            var first = true;
            openChat = chatView({
                perspective: 'support',
                thread: box,
                older: older,
                form: form,
                text: text,
                msg: msg,
                empty: 'No messages yet. Write the first one: the customer sees it in their panel, and in Telegram if it is connected.',
                load: function (before) {
                    return post('conversation', { thread: thread, before: before }).then(function (data) {
                        if (first && before === '') {
                            first = false;
                            clear(head);
                            var c = data.customer;
                            if (c) {
                                head.appendChild(el('div', { class: 'row' }, [
                                    el('div', {}, [el('b', { text: c.username }), ' ', statusBadge(c.status), el('small', { class: 'muted', text: ' ' + [c.name, c.email].filter(Boolean).join(' · ') })]),
                                    el('b', { text: money(c.credit) })
                                ]));
                            } else if (thread.indexOf('tg:') === 0) {
                                head.appendChild(el('p', { class: 'small', text: 'Telegram chat without an account (' + thread.slice(3) + ').' }));
                            } else {
                                head.appendChild(el('p', { class: 'msg err', text: 'No customer with the username ' + thread + '.' }));
                            }
                            head.appendChild(el('p', { class: 'muted small', text: data.telegram > 0
                                ? 'Your reply goes to the panel and to Telegram (' + plural(data.telegram, 'chat') + ').'
                                : (thread.indexOf('tg:') === 0 ? 'Your reply goes to their Telegram.' : 'Not connected to Telegram: your reply shows in their panel.') }));
                            if (c) {
                                head.appendChild(el('p', { class: 'small' }, [link('?tab=calls&user=' + encodeURIComponent(c.username), '📞 Their calls'), ' · ', link('?tab=users', '👥 Customers')]));
                            }
                        }
                        return data;
                    });
                },
                send: function (value) { return post('reply', { thread: thread, text: value }); },
                sent: function (r) {
                    say(msg, 'Sent' + (r.telegram > 0 ? ' (panel and Telegram).' : ' (panel).'), 'ok');
                    loadThreads();
                }
            });
            openChat.load(false).then(function () { loadThreads(); }).catch(function () {});
            if (window.innerWidth < 860) conv.scrollIntoView({ behavior: 'smooth' });
        };

        Array.prototype.forEach.call(document.querySelectorAll('[data-waiting]'), function (button) {
            button.addEventListener('click', function () {
                inbox.waiting = Number(button.getAttribute('data-waiting'));
                Array.prototype.forEach.call(document.querySelectorAll('[data-waiting]'), function (b) { b.classList.toggle('on', b === button); });
                loadThreads();
            });
        });
        $('inbox-search').addEventListener('input', function () {
            clearTimeout(inboxTimer);
            inboxTimer = setTimeout(function () {
                inbox.q = $('inbox-search').value.trim();
                loadThreads();
            }, 350);
        });
        loadThreads();
        if (inbox.current) {
            if (cfg.thread) inbox.waiting = 0;
            Array.prototype.forEach.call(document.querySelectorAll('[data-waiting]'), function (b) { b.classList.toggle('on', Number(b.getAttribute('data-waiting')) === inbox.waiting); });
            openThread(inbox.current);
        }
        every(20, function () {
            loadThreads();
            if (openChat) openChat.load(true).catch(function () {});
        });
    }

    // ------------------------------------------------------------------ send

    if (cfg.tab === 'send') {
        var form = $('send-form');
        var text = $('send-text');
        var counts = null;

        var audience = function () {
            var checked = form.querySelector('input[name=audience]:checked');
            return checked ? checked.value : 'user';
        };

        var refreshForm = function () {
            var a = audience();
            $('send-user').hidden = a !== 'user';
            $('send-where').hidden = a === 'user';
            var panelBox = $('send-panel');
            var tgBox = $('send-telegram');
            panelBox.disabled = a === 'bot';
            if (a === 'bot') panelBox.checked = false;
            tgBox.disabled = counts !== null && !counts.telegram;
            if (counts !== null && !counts.telegram) tgBox.checked = false;
            $('send-days-wrap').hidden = !(a === 'all' && panelBox.checked);
            $('send-btn').textContent = a === 'user' ? 'Send to this customer' : 'Send';
        };

        var describe = function () {
            if (!counts) return;
            $('aud-all').textContent = plural(counts.all.panel, 'active customer') + ' see an announcement in the panel · ' + plural(counts.all.telegram, 'Telegram chat');
            $('aud-low').textContent = plural(counts.low.panel, 'customer') + ' below ' + money(counts.low.threshold) + ' get it in their panel · ' + plural(counts.low.telegram, 'Telegram chat');
            $('aud-bot').textContent = counts.telegram ? plural(counts.bot.telegram, 'Telegram chat') + ', customers or not (Telegram only)' : 'Telegram is not turned on';

            var notices = clear($('notice-list'));
            if (counts.notices.length === 0) notices.appendChild(el('li', { class: 'muted small', text: 'None. Announcements show at the top of every customer\u2019s panel.' }));
            counts.notices.forEach(function (n) {
                var remove = el('button', { type: 'button', class: 'mini danger', text: 'Remove' });
                var li = el('li', {}, [
                    el('p', { class: 'pre', text: n.text }),
                    el('small', { class: 'muted', text: 'by ' + (n.by || 'admin') + ' · ' + ago(n.time) + ' · until ' + new Date(n.expires * 1000).toLocaleDateString() + ' ' }),
                    remove
                ]);
                remove.addEventListener('click', function () {
                    if (!confirmText('Remove this announcement from every customer\u2019s panel?')) return;
                    busy(remove, true, 'Removing…');
                    post('notice_remove', { id: n.id }).then(function () { li.remove(); }).catch(function (err) {
                        busy(remove, false);
                        window.alert(err.message);
                    });
                });
                notices.appendChild(li);
            });

            var batches = clear($('batch-list'));
            if (counts.recent.length === 0) batches.appendChild(el('li', { class: 'muted small', text: 'Nothing sent yet.' }));
            counts.recent.forEach(function (b) {
                batches.appendChild(el('li', {}, [
                    el('p', { text: b.label }),
                    el('small', { class: 'muted', text: ago(b.time) + ' · ' + b.sent + ' sent' + (b.failed ? ' · ' + b.failed + ' failed' : '') + (b.waiting ? ' · ' + b.waiting + ' waiting' : '') + ' of ' + b.total })
                ]));
            });
            refreshForm();
        };

        var memo = { last: '' };
        var pickTemplate = function (t) {
            useTemplate(text, t, memo);
            if (t.audience) {
                var radio = form.querySelector('input[name=audience][value="' + t.audience + '"]');
                if (radio) radio.checked = true;
                refreshForm();
                if (t.audience === 'user' && !$('send-user').value.trim()) $('send-user').focus();
            }
            say($('send-msg'), '\u201c' + t.title + '\u201d is in the message box' + (t.audience ? ' and \u201c' + AUDIENCE_NAMES[t.audience] + '\u201d is selected' : '') + '. Check it, then press Send.', 'ok');
        };

        var tplForm = $('tpl-form');
        var editing = '';
        var openEditor = function (t, fromSend) {
            editing = t ? t.id : '';
            tplForm.hidden = false;
            $('tpl-title').value = t ? t.title : '';
            $('tpl-audience').value = t ? t.audience : (fromSend ? audience() : '');
            $('tpl-text').value = t ? t.raw : (fromSend ? text.value : '');
            $('tpl-save').textContent = t ? 'Save changes' : 'Save';
            $('tpl-msg').hidden = true;
            $('saved').scrollIntoView({ behavior: 'smooth', block: 'start' });
            $('tpl-title').focus();
        };
        var closeEditor = function () {
            tplForm.hidden = true;
            editing = '';
        };

        var showTemplates = function (list) {
            templateChips($('tpl-chips'), list, pickTemplate);
            var ul = clear($('tpl-list'));
            if (!list.length) ul.appendChild(el('li', { class: 'muted small', text: 'None yet. Press + New, or write a message and save it.' }));
            list.forEach(function (t) {
                var edit = el('button', { type: 'button', class: 'mini', text: 'Edit', onclick: function () { openEditor(t, false); } });
                var del = el('button', { type: 'button', class: 'mini danger', text: 'Delete' });
                var li = el('li', {}, [
                    el('div', { class: 'row' }, [
                        el('button', { type: 'button', class: 'link', text: t.title, title: 'Use it', onclick: function () { pickTemplate(t); text.scrollIntoView({ behavior: 'smooth', block: 'center' }); } }),
                        el('span', { class: 'tpl-actions' }, [edit, ' ', del])
                    ]),
                    el('p', { class: 'small muted pre clamp', text: t.text }),
                    t.audience ? el('small', { class: 'tag', text: AUDIENCE_NAMES[t.audience] }) : null
                ]);
                del.addEventListener('click', function () {
                    if (!confirmText('Delete the saved message \u201c' + t.title + '\u201d?')) return;
                    busy(del, true, 'Deleting…');
                    post('template_delete', { id: t.id }).then(function () {
                        if (editing === t.id) closeEditor();
                        loadAudiences();
                    }).catch(function (err) {
                        busy(del, false);
                        window.alert(err.message);
                    });
                });
                ul.appendChild(li);
            });
        };

        $('tpl-new').addEventListener('click', function () { openEditor(null, false); });
        $('tpl-cancel').addEventListener('click', closeEditor);
        $('tpl-from-send').addEventListener('click', function () {
            if (!text.value.trim()) {
                say($('send-msg'), 'Write the message first, then save it.', 'err');
                text.focus();
                return;
            }
            openEditor(null, true);
        });
        tplForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var button = $('tpl-save');
            busy(button, true, 'Saving…');
            post('template_save', { id: editing, title: $('tpl-title').value, audience: $('tpl-audience').value, text: $('tpl-text').value }).then(function (t) {
                closeEditor();
                say($('send-msg'), 'Saved \u201c' + t.title + '\u201d. It is now one click away here and in the Inbox.', 'ok');
                return loadAudiences();
            }).catch(function (err) {
                say($('tpl-msg'), err.message, 'err');
            }).then(function () { busy(button, false); });
        });

        var loadAudiences = function () {
            return post('audiences').then(function (data) {
                counts = data;
                showTemplates(data.templates || []);
                describe();
            }).catch(function (err) {
                say($('send-msg'), err.message, 'err');
            });
        };

        var progress = function (p) {
            $('send-progress').hidden = false;
            var done = p.sent + p.failed;
            $('send-bar').style.width = (p.total ? Math.round(done * 100 / p.total) : 100) + '%';
            $('send-progress-text').textContent = 'Telegram: ' + done + ' of ' + p.total + ' handled' + (p.failed ? ' · ' + p.failed + ' could not be delivered (blocked the bot)' : '')
                + (p.done ? ' · done ✅' : ' · keep this page open, or the rest is sent within 5 minutes');
        };

        var sendMore = function (batch) {
            return post('send_more', { batch: batch }).then(function (p) {
                progress(p);
                if (!p.done) return sendMore(batch);
                return p;
            });
        };

        form.addEventListener('change', refreshForm);
        text.addEventListener('input', function () { $('send-count').textContent = String(text.value.length); });

        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var a = audience();
            var payload = {
                audience: a,
                username: $('send-user').value.trim(),
                text: text.value,
                panel: $('send-panel').checked,
                telegram: $('send-telegram').checked,
                days: Number($('send-days').value)
            };
            var msg = $('send-msg');
            msg.hidden = true;
            if (a === 'user' && !payload.username) {
                say(msg, 'Type the customer\u2019s username.', 'err');
                $('send-user').focus();
                return;
            }
            if (!payload.text.trim()) {
                say(msg, 'Write the message first.', 'err');
                return;
            }
            var who = {
                user: 'customer ' + payload.username,
                all: counts ? (payload.panel ? plural(counts.all.panel, 'customer') + ' (panel)' : '') + (payload.panel && payload.telegram ? ' and ' : '') + (payload.telegram ? plural(counts.all.telegram, 'Telegram chat') : '') : 'all customers',
                low: counts ? plural(counts.low.panel, 'customer') + ' with low balance' : 'customers with low balance',
                bot: counts ? plural(counts.bot.telegram, 'Telegram chat') : 'every bot user'
            }[a];
            if (!confirmText('Send this message to ' + who + '?')) return;
            var button = $('send-btn');
            busy(button, true, 'Sending…');
            $('send-progress').hidden = true;
            post('send', payload).then(function (r) {
                var parts = [];
                if (a === 'user') parts.push('Sent to ' + payload.username + (r.telegram ? ' (panel and Telegram).' : ' (panel; Telegram is not connected).'));
                else {
                    if (r.notice) parts.push('Announcement is up for ' + r.panel.toLocaleString() + ' customers.');
                    else if (r.panel) parts.push('In the panel of ' + plural(r.panel, 'customer') + '.');
                    if (r.batch) parts.push('Telegram: sending to ' + plural(r.telegram, 'chat') + '…');
                }
                say(msg, parts.join(' '), 'ok');
                text.value = '';
                $('send-count').textContent = '0';
                if (r.batch && r.progress) {
                    progress(r.progress);
                    if (!r.progress.done) return sendMore(r.batch);
                }
                return null;
            }).catch(function (err) {
                say(msg, err.message, 'err');
            }).then(function () {
                busy(button, false);
                loadAudiences();
            });
        });

        if (cfg.user) {
            $('send-user').value = cfg.user;
        }
        refreshForm();
        loadAudiences();
    }
}());
