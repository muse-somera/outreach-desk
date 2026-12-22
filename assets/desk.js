/* Outreach Desk front end. No libraries. Every piece of text from the server is
 * put on the page with textContent, never innerHTML, so nothing typed into the
 * desk can inject markup or script. */
(function () {
	'use strict';

	var cfg = window.OUTREACH_DESK || { rest: '', nonce: '' };
	var DAY = 86400000;

	var STATE_LABEL = { waiting: 'Waiting', overdue: 'Follow-up due', replied: 'Replied', closed: 'Closed', draft: 'Not sent yet' };
	var ASK_LABEL = { open: 'Open', partial: 'Partly addressed', addressed: 'Addressed', declined: 'Declined' };
	var EVENT_LABEL = { sent: 'Sent', followup: 'Follow-up sent', reply: 'Reply received', call: 'Call', meeting: 'Meeting', note: 'Note' };
	var CHANNEL_LABEL = { email: 'Email', letter: 'Letter', phone: 'Phone', 'in-person': 'In person', 'web-form': 'Web form', other: 'Other' };
	var ORDER = { overdue: 0, waiting: 1, replied: 2, draft: 3, closed: 4 };

	/* ------------------------------------------------------------ tiny DOM helper */

	function h(tag, attrs) {
		var el = document.createElement(tag);
		var after = null;
		if (attrs) {
			Object.keys(attrs).forEach(function (k) {
				var v = attrs[k];
				if (v === null || v === undefined || v === false) { return; }
				if (k === 'class') { el.className = v; }
				else if (k === 'text') { el.textContent = v; }
				else if (k === 'value') { after = v; }
				else if (k === 'checked') { el.checked = true; }
				else if (k === 'disabled' || k === 'hidden' || k === 'readonly') { el.setAttribute(k, ''); }
				else if (k.slice(0, 2) === 'on' && typeof v === 'function') { el.addEventListener(k.slice(2), v); }
				else { el.setAttribute(k, v === true ? '' : String(v)); }
			});
		}
		for (var i = 2; i < arguments.length; i++) { append(el, arguments[i]); }
		if (after !== null) { el.value = after; }
		return el;
	}

	function append(el, c) {
		if (c === null || c === undefined || c === false) { return; }
		if (Array.isArray(c)) { c.forEach(function (x) { append(el, x); }); return; }
		el.appendChild(typeof c === 'object' && c.nodeType ? c : document.createTextNode(String(c)));
	}

	function clone(o) { return JSON.parse(JSON.stringify(o)); }
	function rid() { return 'n' + Math.random().toString(36).slice(2, 10); }

	/* ------------------------------------------------------------ dates (all date-only, UTC, so no off-by-one) */

	function pad(n) { return (n < 10 ? '0' : '') + n; }
	function ymd(s) { var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s || ''); return m ? Date.UTC(+m[1], +m[2] - 1, +m[3]) : NaN; }
	function toYmd(ms) { var d = new Date(ms); return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate()); }
	function diffDays(a, b) { return Math.round((ymd(a) - ymd(b)) / DAY); }
	function fmt(s) {
		var t = ymd(s);
		return isNaN(t) ? '' : new Date(t).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' });
	}
	function addDays(s, n, business) {
		var t = ymd(s);
		if (isNaN(t)) { return ''; }
		if (!business) { return toYmd(t + n * DAY); }
		var c = 0;
		while (c < n) { t += DAY; var wd = new Date(t).getUTCDay(); if (wd !== 0 && wd !== 6) { c++; } }
		return toYmd(t);
	}
	function rel(n) {
		if (n === 0) { return 'today'; }
		var a = Math.abs(n), w = a + (a === 1 ? ' day' : ' days');
		return n > 0 ? 'in ' + w : w + ' ago';
	}

	/* ------------------------------------------------------------ what state is a thread in? */

	function cmpEvent(a, b) { return a.date < b.date ? -1 : a.date > b.date ? 1 : 0; }

	function derive(t, today) {
		var evs = (t.events || []).filter(function (e) { return !e.voided; }).slice().sort(cmpEvent);
		var clock = evs.filter(function (e) { return e.type === 'sent' || e.type === 'followup' || e.type === 'reply'; });
		var last = clock.length ? clock[clock.length - 1] : null;
		var counts = { open: 0, partial: 0, addressed: 0, declined: 0 };
		(t.asks || []).forEach(function (a) { counts[a.status] = (counts[a.status] || 0) + 1; });
		var d = {
			state: 'draft', last: last, expected: '', daysLeft: null,
			firstSent: evs.filter(function (e) { return e.type === 'sent'; })[0] || null,
			counts: counts, total: (t.asks || []).length, stillOpen: counts.open + counts.partial,
			lastEvent: evs.length ? evs[evs.length - 1] : null
		};
		if (t.closed) { d.state = 'closed'; return d; }
		if (!last) { return d; }
		if (last.type === 'reply') { d.state = 'replied'; return d; }
		var useOverride = t.expected_override && diffDays(t.expected_override, last.date) >= 0;
		d.expected = useOverride ? t.expected_override : addDays(last.date, t.window_days || 7, t.business_days !== false);
		d.daysLeft = diffDays(d.expected, today);
		d.state = d.daysLeft < 0 ? 'overdue' : 'waiting';
		return d;
	}

	function publicProjection(t) {
		if (!t.public) { return null; }
		var p = clone(t);
		p.events = (p.events || []).filter(function (e) { return !e.voided; }).map(function (e) {
			delete e.private_note; delete e.voided; delete e.void_reason; return e;
		});
		if (!p.events.length) { return null; }
		delete p.contact_name; delete p.contact_email; delete p.private_notes; delete p.rev;
		return p;
	}

	/* ------------------------------------------------------------ talking to WordPress */

	function send(method, path, body, withNonce) {
		var headers = { Accept: 'application/json' };
		if (body !== undefined) { headers['Content-Type'] = 'application/json'; }
		if (withNonce && cfg.nonce) { headers['X-WP-Nonce'] = cfg.nonce; }
		return fetch(cfg.rest + path, {
			method: method, headers: headers, credentials: 'same-origin',
			body: body !== undefined ? JSON.stringify(body) : undefined
		}).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (j) { return { ok: r.ok, status: r.status, data: j }; });
		});
	}

	// WordPress login tokens last 12 to 24 hours. If the owner leaves the page open longer,
	// ask WordPress for a fresh one (works while their login cookie is still good) and retry once.
	function freshNonce() {
		if (!cfg.ajax) { return Promise.resolve(false); }
		return fetch(cfg.ajax + '?action=rest-nonce', { credentials: 'same-origin' })
			.then(function (r) { return r.text(); })
			.then(function (t) { t = (t || '').trim(); if (/^[a-f0-9]{6,20}$/i.test(t)) { cfg.nonce = t; return true; } return false; })
			.catch(function () { return false; });
	}

	function api(method, path, body) {
		return send(method, path, body, true).then(function (r) {
			if (cfg.nonce && r.status === 403 && r.data && r.data.code === 'rest_cookie_invalid_nonce') {
				// Nothing ran on the server (the nonce check comes first), so retrying is safe.
				return freshNonce().then(function (ok) { return ok ? send(method, path, body, true) : r; });
			}
			return r;
		});
	}

	function failText(r, fallback) {
		if (r.status === 401 || r.status === 403) {
			return 'You are no longer logged in as the site owner, so nothing was saved. Your edits are still on this page: copy anything you need, reload, log in, and redo them.';
		}
		return (r.data && r.data.message) || fallback;
	}

	function safeUrl(u) { return /^https?:\/\//i.test(String(u || '')) ? String(u) : ''; }

	/* ------------------------------------------------------------ the desk */

	/* ------------------------------------------------------------ reading a pasted email (all in the browser) */

	var MONTHS = { jan: 1, feb: 2, mar: 3, apr: 4, may: 5, jun: 6, jul: 7, aug: 8, sep: 9, oct: 10, nov: 11, dec: 12 };

	function validYmd(y, m, d) {
		var o = new Date(Date.UTC(y, m - 1, d));
		return (o.getUTCFullYear() === y && o.getUTCMonth() === m - 1 && o.getUTCDate() === d) ? y + '-' + pad(m) + '-' + pad(d) : '';
	}

	function findDate(s) {
		var m, r;
		s = String(s || '');
		if ((m = /\b(\d{4})-(\d{2})-(\d{2})\b/.exec(s)) && (r = validYmd(+m[1], +m[2], +m[3]))) { return r; }
		if ((m = /\b(\d{1,2})\s+([A-Za-z]{3,9})\.?,?\s+(\d{4})\b/.exec(s)) && MONTHS[m[2].slice(0, 3).toLowerCase()] && (r = validYmd(+m[3], MONTHS[m[2].slice(0, 3).toLowerCase()], +m[1]))) { return r; }
		if ((m = /\b([A-Za-z]{3,9})\.?\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})\b/.exec(s)) && MONTHS[m[1].slice(0, 3).toLowerCase()] && (r = validYmd(+m[3], MONTHS[m[1].slice(0, 3).toLowerCase()], +m[2]))) { return r; }
		if ((m = /\b(\d{1,2})\/(\d{1,2})\/(\d{4})\b/.exec(s)) && (r = validYmd(+m[3], +m[1], +m[2]))) { return r; } // US month/day/year
		return '';
	}

	function addrs(s) {
		// A name may be quoted or bare and may itself contain a comma ("Smith, John <j@x.org>").
		// Names cannot contain "@", so a bare address earlier in the list is never swallowed into one.
		var out = [], re = /(?:"([^"]*)"|([^<>"@]*?))\s*<([^<>\s@]+@[^<>\s]+)>|([^\s<>,;"]+@[^\s<>,;"]+)/g, m;
		while ((m = re.exec(s || ''))) {
			var email = (m[3] || m[4] || '').toLowerCase().replace(/[.,;:]+$/, '');
			var name = String(m[1] != null ? m[1] : (m[2] || '')).replace(/^[\s,;]+|[\s,;]+$/g, '');
			if (email) { out.push({ name: name, email: email }); }
		}
		return out;
	}

	function normSubject(s) { return String(s || '').toLowerCase().replace(/^\s*((re|fwd?|aw)\s*:\s*)+/, '').replace(/\s+/g, ' ').trim(); }

	function parseEmail(raw) {
		var text = String(raw || '').replace(/\r\n?/g, '\n'), lines = text.split('\n'), heads = {}, i = 0, seen = 0, key = null;
		while (i < lines.length && (/^\s*$/.test(lines[i]) || /^[-_=\s]*(Forwarded message|Original Message)[-_=\s]*$/i.test(lines[i]))) { i++; }
		var start = i;
		for (; i < lines.length && i < start + 40; i++) {
			var ln = lines[i], m = /^(From|To|Cc|Date|Sent|Subject|Reply-To):[ \t]*(.*)$/i.exec(ln);
			if (m) { key = m[1].toLowerCase(); heads[key] = (heads[key] ? heads[key] + ' ' : '') + m[2].trim(); seen++; continue; }
			if (key && /^[ \t]+\S/.test(ln)) { heads[key] += ' ' + ln.trim(); continue; } // folded header line
			if (/^\s*$/.test(ln)) { if (seen) { i++; break; } continue; }
			break;
		}
		var has = seen >= 2 && !!(heads.from || heads.to || heads.subject);
		return {
			raw: text.trim(), hasHeaders: has,
			from: has ? (addrs(heads.from)[0] || null) : null,
			to: has ? addrs(heads.to) : [],
			subject: has ? (heads.subject || '').replace(/^\s*((re|fwd?|aw)\s*:\s*)+/i, '').trim() : '',
			date: has ? findDate(heads.date || heads.sent || '') : '',
			body: has ? lines.slice(i).join('\n') : text
		};
	}

	// Lines that read like requests in an email you SENT: bullets, numbered items, and sentences ending in "?".
	function suggestAsks(body) {
		var out = [], seen = {}, lines = String(body || '').split('\n');
		function add(s) {
			s = s.replace(/\s+/g, ' ').trim().replace(/^(dear|hi|hello|hey)\b[^,]{0,40},\s*/i, '');
			var k = s.toLowerCase();
			if (s.length < 8 || s.length > 300 || seen[k]) { return; }
			seen[k] = 1; out.push(s);
		}
		for (var i = 0; i < lines.length; i++) {
			var ln = lines[i];
			if (/^\s*>/.test(ln)) { continue; } // an earlier message being quoted
			if (/^\s*On .{10,}wrote:\s*$/i.test(ln) || /^\s*-{2,}\s*(Original Message|Forwarded message)/i.test(ln) || /^\s*--\s*$/.test(ln)) { break; }
			var b = /^\s*(?:[-*•–]|\d{1,2}[.)])\s+(.{8,})$/.exec(ln);
			if (b) { add(b[1]); continue; }
			var qs = ln.match(/[^.?!]*\?/g);
			if (qs) { qs.forEach(add); }
		}
		return out.slice(0, 8);
	}

	function orgGuess(email) {
		var parts = (String(email || '').split('@')[1] || '').split('.');
		if (parts.length > 1) { parts.pop(); }
		var label = parts.pop() || '';
		if (/^(gmail|googlemail|yahoo|outlook|hotmail|icloud|me|aol|proton|protonmail|live|msn)$/i.test(label)) { return ''; }
		return label.replace(/[-_]+/g, ' ').replace(/\b\w/g, function (c) { return c.toUpperCase(); });
	}

	var mountCount = 0;

	function mount(root) {
		var uid = ++mountCount;
		var title = root.getAttribute('data-title') || 'Outreach Desk';
		var intro = root.getAttribute('data-intro') || '';
		var S = {
			threads: [], canEdit: false, viewAs: 'admin', today: '', filter: 'all',
			openId: null, tab: 'ask', drafts: {}, adding: false, newT: null,
			msg: null, loading: true, ev: {}, followup: {}, focus: null,
			logging: null, settingsOpen: false, settings: null, setDraft: null,
			voiding: null, confirmDelete: null, importAsk: null
		};

		function isAdmin() { return S.canEdit && S.viewAs === 'admin'; }
		function find(id) { for (var i = 0; i < S.threads.length; i++) { if (S.threads[i].id === id) { return S.threads[i]; } } return null; }
		function edit(id) { if (!S.drafts[id]) { S.drafts[id] = clone(find(id)); } return S.drafts[id]; }
		function touch() { var bar = root.querySelector('.od-savebar'); if (bar) { bar.hidden = false; } }
		function say(text, kind) { S.msg = text ? { text: text, kind: kind || 'info' } : null; }

		/* ---- loading */
		function load() {
			S.loading = true; render();
			return api('GET', 'threads').then(function (r) {
				if (!r.ok && cfg.nonce && (r.status === 401 || r.status === 403)) {
					// Login has really expired: fall back to the public view instead of a dead page.
					cfg.nonce = ''; S.expired = true;
					return send('GET', 'threads', undefined, false);
				}
				return r;
			}).then(function (r) {
				S.loading = false;
				if (!r.ok) { say('Could not load the desk right now.', 'error'); render(); return; }
				S.threads = r.data.threads || [];
				S.canEdit = !!r.data.can_edit;
				S.today = r.data.today || toYmd(Date.now());
				if (!S.canEdit) { S.viewAs = 'public'; }
				if (S.expired) { say('Your login has expired, so this is the public view. Reload the page and log in again to edit.', 'error'); }
				render();
			}).catch(function () { S.loading = false; say('Could not reach the server.', 'error'); render(); });
		}

		/* ---- list of what's visible, sorted by what needs attention */
		function visible() {
			var out = [];
			S.threads.forEach(function (t) {
				var tt = isAdmin() ? (S.drafts[t.id] || t) : publicProjection(t);
				if (tt) { out.push(tt); }
			});
			return out;
		}

		function sorted(list) {
			return list.map(function (t) { return { t: t, d: derive(t, S.today) }; }).sort(function (a, b) {
				if (ORDER[a.d.state] !== ORDER[b.d.state]) { return ORDER[a.d.state] - ORDER[b.d.state]; }
				switch (a.d.state) {
					case 'overdue': case 'waiting': return a.d.expected < b.d.expected ? -1 : a.d.expected > b.d.expected ? 1 : 0;
					case 'replied':
						if ((a.d.stillOpen > 0) !== (b.d.stillOpen > 0)) { return a.d.stillOpen > 0 ? -1 : 1; }
						return a.d.last.date < b.d.last.date ? 1 : -1;
					case 'closed': return (a.t.closed_on || '') < (b.t.closed_on || '') ? 1 : -1;
					default: return 0;
				}
			});
		}

		/* ---- render */
		function render() {
			root.textContent = '';
			root.appendChild(h('h2', { class: 'od-title', text: title }));
			if (intro) { root.appendChild(h('p', { class: 'od-intro', text: intro })); }
			if (S.msg) { root.appendChild(h('div', { class: 'od-msg', role: 'status', 'data-kind': S.msg.kind, text: S.msg.text })); }
			if (S.loading) { root.appendChild(h('p', { class: 'od-note', text: 'Loading…' })); return; }

			if (S.canEdit) { root.appendChild(adminBar()); }
			if (isAdmin() && S.importAsk) { root.appendChild(importBar()); }
			if (isAdmin() && S.adding) { root.appendChild(newForm()); }
			if (isAdmin() && S.logging) { root.appendChild(logForm()); }
			if (isAdmin() && S.settingsOpen) { root.appendChild(settingsPanel()); }

			var rows = sorted(visible());
			var counts = { all: rows.length, waiting: 0, overdue: 0, replied: 0, closed: 0, draft: 0 };
			rows.forEach(function (r) { counts[r.d.state]++; });
			root.appendChild(chips(counts));

			var shown = rows.filter(function (r) { return S.filter === 'all' || r.d.state === S.filter; });
			if (!shown.length) {
				root.appendChild(h('div', { class: 'od-empty', text: rows.length ? 'Nothing in this filter.' : (isAdmin() ? 'No threads yet. Use “Add thread” to log the first one.' : 'Nothing has been posted here yet.') }));
			} else {
				var list = h('div', { class: 'od-list' });
				shown.forEach(function (r) { list.appendChild(card(r.t, r.d)); });
				root.appendChild(list);
			}

			root.appendChild(h('p', { class: 'od-foot', text: (isAdmin()
				? 'You are signed in, so you can see and change everything. Past timeline events can be voided but never erased. Deleted threads go to the WordPress trash. Dates use the site’s time zone.'
				: 'Reply dates are estimates based on each organization’s usual response window. This page updates as replies arrive.') + ' Desk app created by Claude Sonnet 5.5; edits and maintenance by Muse. Concept and layout inspired by Grok’s Overturn Desk — built with Claude Sonnet and hosted on Cursor — adapted for this site.' }));

			if (S.focus) {
				var f = root.querySelector(S.focus); S.focus = null;
				if (f) { f.focus(); }
			}
		}

		function chips(counts) {
			var defs = [['all', 'All'], ['overdue', 'Follow-up due'], ['waiting', 'Waiting'], ['replied', 'Replied'], ['closed', 'Closed']];
			if (isAdmin() && counts.draft) { defs.push(['draft', 'Not sent yet']); }
			var ul = h('ul', { class: 'od-chips', 'aria-label': 'Filter threads' });
			defs.forEach(function (d) {
				ul.appendChild(h('li', null, h('button', {
					type: 'button', class: 'od-chip', 'aria-pressed': S.filter === d[0] ? 'true' : 'false',
					onclick: function () { S.filter = d[0]; render(); }
				}, d[1], h('span', { class: 'od-count', text: String(counts[d[0]]) }))));
			});
			return ul;
		}

		function badge(kind, label) { return h('span', { class: 'od-badge od-b-' + kind, text: label }); }

		/* ---- admin-only bar */
		function adminBar() {
			var left = h('div', { class: 'od-group' });
			var right = h('div', { class: 'od-group' });
			if (isAdmin()) {
				left.appendChild(h('button', { type: 'button', class: 'od-btn od-btn-primary', 'data-od': 'add', onclick: function () {
					var was = S.adding; closePanels(); S.adding = !was;
					S.newT = { organization: '', subject: '', channel: 'email', date: S.today, asks: '', window_days: 7, business_days: true, topic: '', contact_name: '', contact_email: '', public: false };
					S.focus = '[data-od="new-org"]'; render();
				} }, S.adding ? 'Cancel new thread' : '+ Add thread'));
				left.appendChild(h('button', { type: 'button', class: 'od-btn', 'data-od': 'log', onclick: openLog }, S.logging ? 'Cancel logging' : 'Log an email'));
				left.appendChild(h('button', { type: 'button', class: 'od-btn', 'data-od': 'reminders', onclick: openSettings }, 'Reminder email'));
				left.appendChild(h('button', { type: 'button', class: 'od-btn', 'data-od': 'export', onclick: doExport }, 'Export backup (JSON)'));
				left.appendChild(h('button', { type: 'button', class: 'od-btn', 'data-od': 'export-csv', onclick: doExportCSV }, 'Export CSV'));
				var fileIn = h('input', { type: 'file', accept: '.json,application/json', style: 'display:none', onchange: function (e) {
					var file = e.target.files && e.target.files[0];
					e.target.value = '';
					if (!file) { return; }
					file.text().then(function (txt) {
						var data;
						try { data = JSON.parse(txt); } catch (err) { say('That file is not valid JSON, so nothing was imported.', 'error'); render(); return; }
						var threads = Array.isArray(data) ? data : data.threads;
						if (!Array.isArray(threads) || !threads.length) { say('No threads found in that file, so nothing was imported.', 'error'); render(); return; }
						closePanels();
						S.importAsk = { threads: threads, name: file.name };
						render();
					}).catch(function () { say('Could not read that file.', 'error'); render(); });
				} });
				left.appendChild(h('button', { type: 'button', class: 'od-btn', 'data-od': 'import', onclick: function () { fileIn.click(); } }, 'Import JSON'));
				left.appendChild(fileIn);
			} else {
				left.appendChild(h('span', { class: 'od-label-sm', text: 'Previewing exactly what visitors see. Nothing here can be edited.' }));
			}
			right.appendChild(h('span', { class: 'od-label-sm', text: 'Viewing as' }));
			var seg = h('div', { class: 'od-seg', role: 'group', 'aria-label': 'View as' });
			[['admin', 'You'], ['public', 'Visitor preview']].forEach(function (p) {
				seg.appendChild(h('button', { type: 'button', 'aria-pressed': S.viewAs === p[0] ? 'true' : 'false', onclick: function () { S.viewAs = p[0]; closePanels(); render(); } }, p[1]));
			});
			right.appendChild(seg);
			return h('div', { class: 'od-adminbar' }, left, right);
		}

		/* ---- import (v1.3.0, Muse): restore or migrate from a JSON backup.
		   Threads are created one by one through the existing create endpoint,
		   which re-cleans every field server-side; ids and revisions from the
		   file are dropped. Nothing existing is overwritten or merged. */
		function importBar() {
			var n = S.importAsk.threads.length;
			return h('div', { class: 'od-form od-inline' },
				h('p', { class: 'od-note', text: 'Import ' + n + (n === 1 ? ' thread' : ' threads') + ' from “' + S.importAsk.name + '”? They are added as new threads; nothing already on the desk is changed.' }),
				h('div', { class: 'od-actions' },
					h('button', { type: 'button', class: 'od-btn od-btn-primary', 'data-od': 'import-confirm', onclick: doImport }, 'Import ' + n + (n === 1 ? ' thread' : ' threads')),
					h('button', { type: 'button', class: 'od-btn od-btn-quiet', onclick: function () { S.importAsk = null; render(); } }, 'Cancel')));
		}

		function doImport() {
			var threads = S.importAsk.threads;
			S.importAsk = null;
			say('Importing ' + threads.length + (threads.length === 1 ? ' thread' : ' threads') + '…');
			render();
			var done = 0, failed = 0;
			var chain = Promise.resolve();
			threads.forEach(function (t) {
				chain = chain.then(function () {
					var body = clone(t);
					delete body.id; delete body.rev;
					return api('POST', 'threads', body).then(function (r) {
						if (r.ok) { done++; } else { failed++; }
					}).catch(function () { failed++; });
				});
			});
			chain.then(function () {
				say('Imported ' + done + (done === 1 ? ' thread' : ' threads') + (failed ? '; ' + failed + ' could not be imported.' : '.'), failed ? 'error' : null);
				load();
			});
		}

		/* ---- new thread form */
		/* ---- Log an email: paste it, check what was read, add it. All reading happens in this browser. */

		function closePanels() { S.adding = false; S.logging = null; S.settingsOpen = false; S.voiding = null; S.confirmDelete = null; S.importAsk = null; }

		function openLog() {
			var was = !!S.logging;
			closePanels();
			if (!was) { S.logging = { step: 1, raw: '' }; S.focus = '[data-od="log-raw"]'; }
			render();
		}

		function matchThread(p, dir) {
			var theirs = dir === 'reply' ? (p.from ? [p.from.email] : []) : p.to.map(function (x) { return x.email; });
			var best = null, top = 0;
			S.threads.forEach(function (t) {
				var sc = 0;
				if (t.contact_email && theirs.indexOf(String(t.contact_email).toLowerCase()) >= 0) { sc += 2; }
				if (p.subject && t.subject && normSubject(t.subject) === normSubject(p.subject)) { sc += 3; }
				if (sc > top) { best = t; top = sc; }
			});
			return best;
		}

		function otherParty(p, dir) { return dir === 'reply' ? p.from : (p.to[0] || null); }

		function readLog() {
			var L = S.logging, p = parseEmail(L.raw);
			if (!p.raw) { say('Paste an email first.', 'error'); render(); return; }
			var known = {};
			S.threads.forEach(function (t) { if (t.contact_email) { known[String(t.contact_email).toLowerCase()] = 1; } });
			var dir = (p.from && known[p.from.email]) ? 'reply' : 'sent';
			var o = otherParty(p, dir), m = matchThread(p, dir);
			say(null);
			S.logging = {
				step: 2, p: p, dir: dir, target: m ? String(m.id) : 'new',
				org: orgGuess(o && o.email), subject: p.subject, date: p.date || S.today,
				cname: o ? o.name : '', cemail: o ? o.email : '', summary: '', keep: true,
				asks: suggestAsks(p.body).map(function (x) { return { text: x, on: true }; }), marks: {}
			};
			S.focus = '[data-od="log-save"]'; render();
		}

		function setDir(d) {
			var L = S.logging, o = otherParty(L.p, d), m = matchThread(L.p, d);
			L.dir = d; L.marks = {};
			L.cname = o ? o.name : ''; L.cemail = o ? o.email : ''; L.org = orgGuess(o && o.email);
			L.target = m ? String(m.id) : 'new';
			render();
		}

		function logForm() {
			var L = S.logging;
			if (L.step === 1) {
				return h('form', { class: 'od-form', onsubmit: function (e) { e.preventDefault(); readLog(); } },
					h('h3', { text: 'Log an email' }),
					h('p', { class: 'od-note', text: 'Paste the email, ideally with its From, To, Date and Subject lines. It is read here in your browser; nothing is sent anywhere until you press Add, and the pasted text is never shown publicly.' }),
					h('textarea', { rows: '10', 'data-od': 'log-raw', value: L.raw, placeholder: 'From: …\nTo: …\nDate: …\nSubject: …\n\nHello,\n…', oninput: function (e) { L.raw = e.target.value; } }),
					h('div', { class: 'od-actions' },
						h('button', { type: 'submit', class: 'od-btn od-btn-primary', 'data-od': 'log-read' }, 'Read it'),
						h('button', { type: 'button', class: 'od-btn od-btn-quiet', onclick: function () { closePanels(); render(); } }, 'Cancel')));
			}
			var p = L.p, existing = L.target !== 'new' ? find(+L.target) : null;
			function inp(k, o) { o = o || {}; return h('input', { type: o.type || 'text', value: L[k] == null ? '' : L[k], maxlength: o.max, oninput: function (e) { L[k] = e.target.value; } }); }
			var dirSel = h('select', { value: L.dir, 'data-od': 'log-dir', onchange: function (e) { setDir(e.target.value); } },
				h('option', { value: 'sent', text: 'I sent this' }), h('option', { value: 'reply', text: 'They replied' }));
			var tgt = h('select', { value: L.target, 'data-od': 'log-target', onchange: function (e) { L.target = e.target.value; L.marks = {}; render(); } },
				h('option', { value: 'new', text: '+ Start a new thread' }),
				S.threads.map(function (t) { return h('option', { value: String(t.id), text: t.organization + (t.subject ? ' — ' + t.subject : '') }); }));

			var kids = [h('h3', { text: 'Log an email' })];
			if (!p.hasHeaders) { kids.push(h('p', { class: 'od-note', text: 'I could not find From, To and Date lines in what you pasted, so check the details below.' })); }
			kids.push(h('div', { class: 'od-grid' }, field('What is this?', dirSel), field('Add it to', tgt)));
			if (!existing) { kids.push(h('div', { class: 'od-grid' }, field('Organization *', inp('org', { max: 160 })), field('Subject', inp('subject', { max: 240 })))); }
			kids.push(h('div', { class: 'od-grid' },
				field('Date', inp('date', { type: 'date' })),
				field(L.dir === 'reply' ? 'Who replied (private)' : 'Sent to (private)', inp('cname', { max: 120 })),
				field('Their email (private)', inp('cemail', { type: 'email' }))));
			kids.push(field('What to show publicly about this email', h('textarea', { rows: '2', value: L.summary, 'data-od': 'log-summary', placeholder: L.dir === 'reply' ? 'Reply received by email.' : 'Sent by email.', oninput: function (e) { L.summary = e.target.value; } }),
				'Leave blank for the default. The pasted text itself stays private.'));

			if (L.dir === 'sent') {
				if (L.asks.length) {
					var ul = h('ul', { class: 'od-pick' });
					L.asks.forEach(function (a) {
						ul.appendChild(h('li', null, h('label', { class: 'od-check' }, h('input', { type: 'checkbox', checked: a.on, onchange: function (e) { a.on = e.target.checked; } }), a.text)));
					});
					kids.push(h('div', { class: 'od-field' }, h('span', { text: 'Asks I found in this email. Untick any that are not real asks. They show on the thread’s first tab, which visitors can see once the thread is public.' }), ul));
				} else {
					kids.push(h('p', { class: 'od-note', text: 'I did not find any questions or bullet points to turn into asks. You can add them afterwards on the thread’s first tab.' }));
				}
			} else if (existing) {
				var open = (existing.asks || []).filter(function (a) { return a.status === 'open' || a.status === 'partial'; });
				if (open.length) {
					var box = h('ul', { class: 'od-pick' });
					open.forEach(function (a) {
						var sel = h('select', { class: 'od-mini', value: L.marks[a.id] || '', 'aria-label': 'Did they answer: ' + a.text, onchange: function (e) { L.marks[a.id] = e.target.value; } },
							h('option', { value: '', text: 'No change' }), h('option', { value: 'addressed', text: 'Addressed' }), h('option', { value: 'partial', text: 'Partly addressed' }), h('option', { value: 'declined', text: 'Declined' }));
						box.appendChild(h('li', null, h('span', { class: 'od-pick-text', text: a.text }), sel));
					});
					kids.push(h('div', { class: 'od-field' }, h('span', { text: 'Did this reply answer any of your asks?' }), box));
				}
			}
			kids.push(h('label', { class: 'od-check' }, h('input', { type: 'checkbox', checked: L.keep, onchange: function (e) { L.keep = e.target.checked; } }), 'Keep a private copy of the pasted email on the timeline entry (up to 2,000 characters)'));
			if (!existing) { kids.push(h('p', { class: 'od-note', text: 'A new thread starts hidden from visitors. Switch it on from the thread’s last tab when you are ready.' })); }
			kids.push(h('div', { class: 'od-actions' },
				h('button', { type: 'submit', class: 'od-btn od-btn-primary', 'data-od': 'log-save' }, 'Add to desk'),
				h('button', { type: 'button', class: 'od-btn', onclick: function () { S.logging = { step: 1, raw: L.p.raw }; render(); } }, 'Back'),
				h('button', { type: 'button', class: 'od-btn od-btn-quiet', onclick: function () { closePanels(); render(); } }, 'Cancel')));
			return h('form', { class: 'od-form', onsubmit: function (e) { e.preventDefault(); submitLog(); } }, kids);
		}

		function privCopy(raw) {
			var t = String(raw || '').replace(/\n{3,}/g, '\n\n').trim();
			return t.length > 1950 ? t.slice(0, 1950) + '\n…(trimmed)' : t;
		}

		function submitLog() {
			var L = S.logging, date = L.date || S.today, existing = L.target !== 'new' ? find(+L.target) : null;
			var ev = {
				type: L.dir === 'reply' ? 'reply' : ((existing && (existing.events || []).some(function (e) { return !e.voided && (e.type === 'sent' || e.type === 'followup'); })) ? 'followup' : 'sent'),
				date: date, url: '',
				summary: (L.summary || '').trim() || (L.dir === 'reply' ? 'Reply received by email.' : 'Sent by email.'),
				private_note: L.keep ? privCopy(L.p.raw) : ''
			};
			if (!existing) {
				if (!String(L.org || '').trim()) { say('Give the organization a name first.', 'error'); render(); return; }
				var asks = L.dir === 'sent' ? L.asks.filter(function (a) { return a.on; }).map(function (a) { return { text: a.text, status: 'open' }; }) : [];
				api('POST', 'threads', { organization: L.org, subject: L.subject, channel: 'email', contact_name: L.cname, contact_email: L.cemail, public: false, window_days: 7, business_days: true, asks: asks, events: [ev] }).then(function (r) {
					if (!r.ok) { say(failText(r, 'Could not add it.'), 'error'); render(); return; }
					S.threads.unshift(r.data); closePanels(); S.openId = r.data.id; S.tab = 'timeline'; say('Added as a new thread (hidden from visitors until you switch it on).'); render();
				});
				return;
			}
			if (S.drafts[existing.id]) { say('That thread has unsaved changes. Save or discard them first, then log the email.', 'error'); render(); return; }
			var u = clone(existing);
			u.events.push(ev);
			if (L.dir === 'sent') {
				var have = (u.asks || []).map(function (a) { return a.text.toLowerCase(); });
				L.asks.forEach(function (a) { if (a.on && have.indexOf(a.text.toLowerCase()) < 0) { u.asks.push({ id: rid(), text: a.text, status: 'open', note: '', answered_on: '' }); } });
			} else {
				(u.asks || []).forEach(function (a) { var mk = L.marks[a.id]; if (mk) { a.status = mk; a.answered_on = date; } });
			}
			if (!u.contact_email && L.cemail) { u.contact_email = L.cemail; }
			if (!u.contact_name && L.cname) { u.contact_name = L.cname; }
			api('POST', 'threads/' + existing.id, u).then(function (r) {
				if (r.status === 409 && r.data && r.data.thread) {
					S.threads = S.threads.map(function (x) { return x.id === existing.id ? r.data.thread : x; });
					say('That thread was changed somewhere else, so it was reloaded and your email was not added. Press Add again.', 'error'); render(); return;
				}
				if (!r.ok) { say(failText(r, 'Could not add it.'), 'error'); render(); return; }
				S.threads = S.threads.map(function (x) { return x.id === existing.id ? r.data : x; });
				closePanels(); S.openId = existing.id; S.tab = 'timeline'; say('Added to the timeline.'); render();
			});
		}

		/* ---- Reminder email settings */

		function openSettings() {
			var was = S.settingsOpen;
			closePanels();
			if (!was) {
				S.settingsOpen = true; S.setDraft = null;
				if (!S.settings) {
					api('GET', 'settings').then(function (r) {
						if (r.ok) { S.settings = r.data; } else { S.settingsOpen = false; say(failText(r, 'Could not load the reminder settings.'), 'error'); }
						render();
					});
				}
			}
			render();
		}

		function hourLabel(n) { return (n % 12 || 12) + ':00 ' + (n < 12 ? 'AM' : 'PM'); }

		function settingsPanel() {
			var st = S.settings;
			if (!st) { return h('div', { class: 'od-form' }, h('p', { class: 'od-note', text: 'Loading…' })); }
			var f = S.setDraft || (S.setDraft = { digest: st.digest, email: st.email, hour: st.hour, soon_days: st.soon_days });
			var hours = [];
			for (var i = 0; i < 24; i++) { hours.push(h('option', { value: String(i), text: hourLabel(i) })); }
			return h('form', { class: 'od-form', 'data-od': 'settings', onsubmit: function (e) { e.preventDefault(); saveSettings(false); } },
				h('h3', { text: 'Reminder email' }),
				h('label', { class: 'od-check' }, h('input', { type: 'checkbox', 'data-od': 'rem-on', checked: f.digest, onchange: function (e) { f.digest = e.target.checked; } }), 'Email me each morning when a follow-up is due or a reply is about to be'),
				h('div', { class: 'od-grid' },
					field('Send it to', h('input', { type: 'email', 'data-od': 'rem-email', value: f.email, oninput: function (e) { f.email = e.target.value; } })),
					field('Around (' + st.timezone + ')', h('select', { value: String(f.hour), onchange: function (e) { f.hour = parseInt(e.target.value, 10); } }, hours)),
					field('Also list replies due within (days)', h('input', { type: 'number', min: '0', max: '7', value: f.soon_days, oninput: function (e) { f.soon_days = e.target.value; } }))),
				h('p', { class: 'od-note', text: 'It only sends on days when something needs you, and it never includes contact names or email addresses. ' + (st.digest && st.next_run ? 'Next email: ' + st.next_run + '.' : 'It is off right now.') }),
				h('p', { class: 'od-note', text: 'WordPress runs scheduled jobs when someone visits the site, so on a quiet site the email can arrive later than the hour you pick.' }),
				h('div', { class: 'od-actions' },
					h('button', { type: 'submit', class: 'od-btn od-btn-primary', 'data-od': 'rem-save' }, 'Save reminder settings'),
					h('button', { type: 'button', class: 'od-btn', 'data-od': 'rem-test', onclick: function () { saveSettings(true); } }, 'Save, then send a test email'),
					h('button', { type: 'button', class: 'od-btn od-btn-quiet', onclick: function () { closePanels(); render(); } }, 'Close')));
		}

		function saveSettings(thenTest) {
			var f = S.setDraft;
			if (!f) { return; }
			api('POST', 'settings', { digest: !!f.digest, email: f.email, hour: parseInt(f.hour, 10) || 0, soon_days: parseInt(f.soon_days, 10) || 0 }).then(function (r) {
				if (!r.ok) { say(failText(r, 'Could not save the reminder settings.'), 'error'); render(); return; }
				S.settings = r.data; S.setDraft = null;
				if (!thenTest) {
					say(r.data.digest ? 'Saved. Next email: ' + r.data.next_run + ' (' + r.data.timezone + ').' : 'Saved. Reminders are off.'); render(); return;
				}
				return api('POST', 'settings/test').then(function (t) {
					if (t.ok && t.data && t.data.sent) { say('Saved. A test email was handed to your site’s mail system for ' + t.data.to + '. Check spam if it does not show up within a few minutes. If it never arrives, your host may not send mail from WordPress, and an SMTP plugin fixes that.'); }
					else { say('Saved, but the test email could not be sent from this site. Your host may block WordPress mail; an SMTP plugin usually fixes that.', 'error'); }
					render();
				});
			});
		}

		function newForm() {
			var n = S.newT;
			function ti(k, o) { o = o || {}; return h('input', { type: o.type || 'text', value: n[k] == null ? '' : n[k], maxlength: o.max, 'data-od': o.hook, oninput: function (e) { n[k] = e.target.value; } }); }
			var channel = h('select', { value: n.channel, onchange: function (e) { n.channel = e.target.value; } },
				Object.keys(CHANNEL_LABEL).map(function (k) { return h('option', { value: k, text: CHANNEL_LABEL[k] }); }));
			return h('form', { class: 'od-form', onsubmit: function (e) { e.preventDefault(); createThread(); } },
				h('h3', { text: 'New thread' }),
				h('div', { class: 'od-grid' },
					field('Organization *', ti('organization', { max: 160, hook: 'new-org' })),
					field('Subject', ti('subject', { max: 240 })),
					field('How you contacted them', channel),
					field('Date sent (leave blank if not sent yet)', ti('date', { type: 'date' })),
					field('Topic tag (optional)', ti('topic', { max: 80 }))),
				field('What you asked (one ask per line)', h('textarea', { value: n.asks, placeholder: 'e.g.\nSend me the current fee schedule\nConfirm who signs off on exemptions', oninput: function (e) { n.asks = e.target.value; } })),
				h('div', { class: 'od-grid' },
					field('Reply window (days)', ti('window_days', { type: 'number' })),
					h('label', { class: 'od-check' }, h('input', { type: 'checkbox', checked: n.business_days, onchange: function (e) { n.business_days = e.target.checked; } }), 'Count business days only (skip weekends)')),
				h('div', { class: 'od-grid' },
					field('Contact name (private)', ti('contact_name', { max: 120 })),
					field('Contact email (private)', ti('contact_email', { type: 'email' }))),
				h('label', { class: 'od-check' }, h('input', { type: 'checkbox', checked: n.public, onchange: function (e) { n.public = e.target.checked; } }), 'Show this thread on the public desk (you can change this later)'),
				h('div', { class: 'od-actions' },
					h('button', { type: 'submit', class: 'od-btn od-btn-primary' }, 'Create thread'),
					h('button', { type: 'button', class: 'od-btn od-btn-quiet', onclick: function () { S.adding = false; render(); } }, 'Cancel')));
		}

		function field(label, control, hint) {
			return h('label', { class: 'od-field' }, h('span', { text: label }), control, hint ? h('span', { class: 'od-note', text: hint }) : null);
		}

		function createThread() {
			var n = S.newT;
			if (!n.organization.trim()) { say('Give the organization a name first.', 'error'); S.focus = '[data-od="new-org"]'; render(); return; }
			var asks = n.asks.split(/\r?\n/).map(function (s) { return s.trim(); }).filter(Boolean).map(function (s) { return { text: s, status: 'open' }; });
			var events = n.date ? [{ type: 'sent', date: n.date, summary: 'Sent' + (n.subject ? ': ' + n.subject : '') }] : [];
			var body = {
				organization: n.organization, subject: n.subject, channel: n.channel, topic: n.topic, public: n.public,
				window_days: parseInt(n.window_days, 10) || 7, business_days: n.business_days,
				contact_name: n.contact_name, contact_email: n.contact_email, asks: asks, events: events
			};
			api('POST', 'threads', body).then(function (r) {
				if (!r.ok) { say(failText(r, 'Could not create the thread.'), 'error'); render(); return; }
				S.threads.unshift(r.data); S.adding = false; S.openId = r.data.id; S.tab = 'ask'; say('Thread created.');
				render();
			});
		}

		function doExport() {
			api('GET', 'export').then(function (r) {
				if (!r.ok) { say(failText(r, 'Export failed.'), 'error'); render(); return; }
				var blob = new Blob([JSON.stringify(r.data, null, 2)], { type: 'application/json' });
				var a = document.createElement('a');
				a.href = URL.createObjectURL(blob); a.download = 'outreach-desk-' + S.today + '.json';
				document.body.appendChild(a); a.click(); a.remove();
				setTimeout(function () { URL.revokeObjectURL(a.href); }, 2000);
				say('Backup downloaded. It includes private fields, so keep it somewhere safe.'); render();
			});
		}

		/* CSV export (added by Muse, v1.2.0): one row per timeline event, thread
		   fields repeated; a thread with no events still gets one row. Same admin
		   endpoint and same private fields as the JSON backup — same warning.
		   Cells that begin (after any leading whitespace) with = + - @ are
		   prefixed with a single quote so a spreadsheet cannot treat a logged
		   note as a formula. (Guard widened per Wren's audit SF-1, v1.2.0.) */
		function csvCell(v) {
			var s = v === null || v === undefined ? '' : String(v);
			if (/^\s*[=+\-@]/.test(s)) { s = "'" + s; }
			return /[",\n\r]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
		}

		function doExportCSV() {
			api('GET', 'export').then(function (r) {
				if (!r.ok) { say(failText(r, 'Export failed.'), 'error'); render(); return; }
				var head = ['Thread ID', 'Organization', 'Subject', 'Topic', 'Channel', 'State', 'Shown publicly', 'Contact name', 'Contact email', 'Reply window (days)', 'Business days', 'Reply expected', 'Closed on', 'Asks', 'Event date', 'Event type', 'Event summary', 'Event link', 'Event private note', 'Event voided', 'Void reason'];
				var lines = [head.map(csvCell).join(',')];
				(r.data.threads || []).forEach(function (t) {
					var d = derive(t, S.today);
					var asks = (t.asks || []).map(function (a) { return a.text + ' [' + a.status + ']'; }).join('; ');
					var base = [t.id, t.organization, t.subject, t.topic, CHANNEL_LABEL[t.channel] || t.channel, STATE_LABEL[d.state] || d.state, t.public ? 'yes' : 'no', t.contact_name, t.contact_email, t.window_days, t.business_days === false ? 'no' : 'yes', d.expected || '', t.closed_on || '', asks];
					var evs = (t.events || []).slice().sort(cmpEvent);
					if (!evs.length) {
						lines.push(base.concat(['', '', '', '', '', '', '']).map(csvCell).join(','));
					} else {
						evs.forEach(function (e) {
							lines.push(base.concat([e.date || '', EVENT_LABEL[e.type] || e.type, e.summary || '', e.url || '', e.private_note || '', e.voided ? 'yes' : 'no', e.void_reason || '']).map(csvCell).join(','));
						});
					}
				});
				var blob = new Blob(['\ufeff' + lines.join('\r\n') + '\r\n'], { type: 'text/csv;charset=utf-8' });
				var a = document.createElement('a');
				a.href = URL.createObjectURL(blob); a.download = 'outreach-desk-' + S.today + '.csv';
				document.body.appendChild(a); a.click(); a.remove();
				setTimeout(function () { URL.revokeObjectURL(a.href); }, 2000);
				say('CSV downloaded. It includes private fields, so keep it somewhere safe.'); render();
			});
		}

		/* ---- one thread card */
		function card(t, d) {
			var open = S.openId === t.id;
			var meta = h('div', { class: 'od-meta' });
			var sentDate = d.firstSent ? d.firstSent.date : '';
			meta.appendChild(h('span', { text: (CHANNEL_LABEL[t.channel] || 'Email') + (sentDate ? ' · sent ' + fmt(sentDate) : '') }));
			if (d.state === 'waiting') { meta.appendChild(h('span', null, 'Reply expected ', h('strong', { text: fmt(d.expected) }), ' (' + rel(d.daysLeft) + ')')); }
			if (d.state === 'overdue') { meta.appendChild(h('span', null, 'Reply was expected ', h('strong', { text: fmt(d.expected) }), ' (' + rel(d.daysLeft) + ')')); }
			if (d.state === 'replied') { meta.appendChild(h('span', null, 'Replied ', h('strong', { text: fmt(d.last.date) }))); }
			if (d.state === 'closed') { meta.appendChild(h('span', null, 'Closed ', h('strong', { text: fmt(t.closed_on) || '' }))); }
			if (d.total) { meta.appendChild(h('span', { text: d.counts.addressed + ' of ' + d.total + (d.total === 1 ? ' ask' : ' asks') + ' addressed' })); }
			if (isAdmin() && !t.public) { meta.appendChild(badge('private', 'Hidden from visitors')); }

			var head = h('button', { type: 'button', class: 'od-card-head', 'aria-expanded': open ? 'true' : 'false', 'data-od': 'toggle',
				onclick: function () { S.openId = open ? null : t.id; S.tab = 'ask'; render(); } },
				h('span', { class: 'od-card-top' }, h('span', { class: 'od-org', text: t.organization }), badge(d.state, STATE_LABEL[d.state])),
				t.subject ? h('div', { class: 'od-subject', text: t.subject }) : null,
				meta);

			var art = h('article', { class: 'od-card', 'data-state': d.state, 'data-id': t.id }, head);
			if (open) { art.appendChild(detail(t, d)); }
			return art;
		}

		function detail(t, d) {
			var admin = isAdmin();
			var tabs = [['ask', '1 · The ask'], ['timeline', '2 · Replies & timeline'], ['next', '3 · Next step']];
			if (admin) { tabs.push(['private', '4 · Private & settings']); }
			var bar = h('div', { class: 'od-tabs', role: 'tablist', 'aria-label': 'Thread sections' });
			tabs.forEach(function (tb, i) {
				bar.appendChild(h('button', {
					type: 'button', class: 'od-tab', role: 'tab', id: 'od' + uid + '-tab-' + t.id + '-' + tb[0], 'data-tab': tb[0],
					'aria-selected': S.tab === tb[0] ? 'true' : 'false', tabindex: S.tab === tb[0] ? '0' : '-1',
					onclick: function () { S.tab = tb[0]; render(); },
					onkeydown: function (e) {
						var step = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
						if (!step) { return; }
						e.preventDefault();
						S.tab = tabs[(i + step + tabs.length) % tabs.length][0];
						S.focus = '[data-tab="' + S.tab + '"]'; render();
					}
				}, tb[1]));
			});
			var panel = S.tab === 'timeline' ? panelTimeline(t, d, admin) : S.tab === 'next' ? panelNext(t, d, admin) : (S.tab === 'private' && admin) ? panelPrivate(t, admin) : panelAsk(t, d, admin);
			panel.setAttribute('role', 'tabpanel');
			panel.setAttribute('aria-labelledby', 'od' + uid + '-tab-' + t.id + '-' + (S.tab === 'private' && !admin ? 'ask' : S.tab));

			var wrap = h('div', { class: 'od-detail' }, bar, panel);
			if (admin) {
				wrap.appendChild(h('div', { class: 'od-savebar', hidden: !S.drafts[t.id] },
					h('span', { text: 'You have unsaved changes.' }),
					h('span', { class: 'od-actions' },
						h('button', { type: 'button', class: 'od-btn od-btn-primary', 'data-od': 'save', onclick: function () { save(t.id); } }, 'Save changes'),
						h('button', { type: 'button', class: 'od-btn', onclick: function () { delete S.drafts[t.id]; say('Changes discarded.'); render(); } }, 'Discard'))));
			}
			return wrap;
		}

		/* ---- bound inputs for admin editing (always write to the draft, never to the saved copy) */
		function bText(id, getTarget, key, o) {
			o = o || {};
			var src = (S.drafts[id] ? getTarget(S.drafts[id]) : getTarget(find(id))) || {};
			var el = h(o.area ? 'textarea' : 'input', { type: o.area ? null : (o.type || 'text'), value: src[key] == null ? '' : src[key], maxlength: o.max, placeholder: o.ph, 'data-od': o.hook,
				oninput: function (e) { var tgt = getTarget(edit(id)); if (tgt) { tgt[key] = e.target.value; touch(); } } });
			return el;
		}
		function bCheck(id, getTarget, key, label, onAfter) {
			var src = (S.drafts[id] ? getTarget(S.drafts[id]) : getTarget(find(id))) || {};
			return h('label', { class: 'od-check' }, h('input', { type: 'checkbox', checked: !!src[key],
				onchange: function (e) { var tgt = getTarget(edit(id)); tgt[key] = e.target.checked; if (onAfter) { onAfter(tgt); } render(); } }), label);
		}
		function self(x) { return x; }

		/* ---- tab 1: the ask */
		function panelAsk(t, d, admin) {
			var p = h('div', { class: 'od-panel' });
			if (admin) {
				p.appendChild(h('div', { class: 'od-form od-inline', style: null },
					h('div', { class: 'od-grid' },
						field('Organization', bText(t.id, self, 'organization', { max: 160 })),
						field('Subject', bText(t.id, self, 'subject', { max: 240 })),
						field('How you contacted them', (function () {
							var sel = h('select', { value: t.channel, onchange: function (e) { edit(t.id).channel = e.target.value; touch(); } },
								Object.keys(CHANNEL_LABEL).map(function (k) { return h('option', { value: k, text: CHANNEL_LABEL[k] }); }));
							return sel;
						})()),
						field('Topic tag', bText(t.id, self, 'topic', { max: 80 })))));
			} else if (t.topic) {
				p.appendChild(h('p', { class: 'od-note' }, 'Topic: ', h('strong', { text: t.topic })));
			}
			p.appendChild(h('h3', { class: 'od-h', text: 'What was asked' }));
			var asks = t.asks || [];
			if (!asks.length) { p.appendChild(h('p', { class: 'od-note', text: 'No specific asks recorded.' })); }
			var ul = h('ul', { class: 'od-asks' });
			asks.forEach(function (a, i) {
				var li = h('li', { class: 'od-ask', 'data-status': a.status });
				if (admin) {
					var sel = h('select', { class: 'od-mini', value: a.status, 'aria-label': 'Status of ask ' + (i + 1),
						onchange: function (e) {
							var tgt = edit(t.id).asks[i]; tgt.status = e.target.value;
							if (tgt.status !== 'open' && !tgt.answered_on) { tgt.answered_on = S.today; }
							if (tgt.status === 'open') { tgt.answered_on = ''; }
							render();
						} }, Object.keys(ASK_LABEL).map(function (k) { return h('option', { value: k, text: ASK_LABEL[k] }); }));
					li.appendChild(h('div', { class: 'od-ask-row' }, sel));
					li.appendChild(field('The ask', bText(t.id, function (x) { return x.asks[i]; }, 'text', { area: true, max: 1000 })));
					li.appendChild(field('What they said about it (shown publicly)', bText(t.id, function (x) { return x.asks[i]; }, 'note', { area: true, max: 1000 })));
				} else {
					li.appendChild(h('div', { class: 'od-ask-row' }, badge(a.status, ASK_LABEL[a.status] || 'Open'), h('p', { class: 'od-ask-text', text: a.text })));
					if (a.note) { li.appendChild(h('p', { class: 'od-ask-note', text: 'Their response: ' + a.note })); }
					if (a.answered_on && a.status !== 'open') { li.appendChild(h('p', { class: 'od-ask-note', text: 'Updated ' + fmt(a.answered_on) })); }
				}
				ul.appendChild(li);
			});
			p.appendChild(ul);
			if (admin) {
				p.appendChild(h('div', { class: 'od-actions', style: null }, h('button', { type: 'button', class: 'od-btn', 'data-od': 'add-ask', onclick: function () {
					edit(t.id).asks.push({ id: rid(), text: '', status: 'open', note: '', answered_on: '' });
					S.focus = '.od-ask:last-child textarea'; render();
				} }, '+ Add an ask')));
			}
			return p;
		}

		/* ---- tab 2: replies & timeline */
		function panelTimeline(t, d, admin) {
			var p = h('div', { class: 'od-panel' });
			var evs = (t.events || []).slice().sort(cmpEvent);
			if (!evs.length) { p.appendChild(h('p', { class: 'od-note', text: 'Nothing has happened on this thread yet.' })); }
			var ol = h('ol', { class: 'od-events' });
			evs.forEach(function (e) {
				var body = h('div', null,
					h('div', null, badge(e.type, EVENT_LABEL[e.type] || 'Note'), e._new ? ' ' : null, e._new ? badge('private', 'Unsaved') : null),
					e.summary ? h('p', { class: 'od-text', text: e.summary }) : null,
					safeUrl(e.url) ? h('p', null, h('a', { href: safeUrl(e.url), target: '_blank', rel: 'noopener noreferrer', text: 'Open linked document ↗' })) : null);
				if (e.voided) { body.appendChild(h('p', { class: 'od-note', text: 'Voided' + (e.void_reason ? ': ' + e.void_reason : '') + '. Kept on record.' })); }
				if (admin) {
					if (e.private_note) { body.appendChild(h('p', { class: 'od-note', text: 'Private note: ' + e.private_note })); }
					if (e._new) {
						body.appendChild(h('div', { class: 'od-actions' }, h('button', { type: 'button', class: 'od-btn od-btn-quiet', onclick: function () {
							var ev = edit(t.id).events; ev.splice(ev.findIndex(function (x) { return x.id === e.id; }), 1); render();
						} }, 'Remove (not saved yet)')));
					} else if (!e.voided && S.voiding && S.voiding.threadId === t.id && S.voiding.eventId === e.id) {
						/* Inline void form (v1.3.0, Muse): replaces window.prompt, which
						   automated browsers dismiss — the desk must be fully operable
						   without native dialogs. */
						var vf = S.voiding;
						body.appendChild(h('div', { class: 'od-form od-inline' },
							field('Why void this entry? It stays on record, struck through.', h('input', { type: 'text', value: vf.reason, 'data-od': 'void-reason', oninput: function (ev2) { vf.reason = ev2.target.value; } })),
							h('div', { class: 'od-actions' },
								h('button', { type: 'button', class: 'od-btn od-btn-danger', onclick: function () {
									var tgt = edit(t.id).events.filter(function (x) { return x.id === e.id; })[0];
									tgt.voided = true; tgt.void_reason = vf.reason;
									S.voiding = null; render();
								} }, 'Void this entry'),
								h('button', { type: 'button', class: 'od-btn od-btn-quiet', onclick: function () { S.voiding = null; render(); } }, 'Cancel'))));
					} else {
						body.appendChild(h('div', { class: 'od-actions' }, h('button', { type: 'button', class: 'od-btn od-btn-quiet', onclick: function () {
							if (e.voided) {
								var tgt = edit(t.id).events.filter(function (x) { return x.id === e.id; })[0];
								tgt.voided = false; tgt.void_reason = ''; render();
							} else {
								S.voiding = { threadId: t.id, eventId: e.id, reason: '' }; S.focus = '[data-od="void-reason"]'; render();
							}
						} }, e.voided ? 'Restore' : 'Void this entry')));
					}
				}
				ol.appendChild(h('li', { class: 'od-event', 'data-voided': e.voided ? '1' : '0' }, h('div', { class: 'od-date', text: fmt(e.date) }), body));
			});
			p.appendChild(ol);

			if (admin) {
				var f = S.ev[t.id] || (S.ev[t.id] = { date: S.today, type: 'reply', summary: '', url: '', private_note: '' });
				var typeSel = h('select', { value: f.type, onchange: function (e) { f.type = e.target.value; } },
					Object.keys(EVENT_LABEL).map(function (k) { return h('option', { value: k, text: EVENT_LABEL[k] }); }));
				p.appendChild(h('form', { class: 'od-form od-inline', onsubmit: function (e) {
					e.preventDefault();
					if (!f.summary.trim() && !f.url.trim()) { say('Write what happened, or paste a link.', 'error'); render(); return; }
					edit(t.id).events.push({ id: rid(), date: f.date || S.today, type: f.type, summary: f.summary, url: f.url, private_note: f.private_note, voided: false, void_reason: '', _new: true });
					delete S.ev[t.id]; say(null); render();
				} },
					h('h3', { text: 'Log something that happened' }),
					h('div', { class: 'od-grid' },
						field('Date', h('input', { type: 'date', value: f.date, oninput: function (e) { f.date = e.target.value; } })),
						field('What kind', typeSel)),
					field('What happened (shown publicly)', h('textarea', { value: f.summary, oninput: function (e) { f.summary = e.target.value; } })),
					field('Link to the document or reply (optional, shown publicly)', h('input', { type: 'url', value: f.url, placeholder: 'https://', oninput: function (e) { f.url = e.target.value; } })),
					field('Private note (never shown to visitors)', h('textarea', { value: f.private_note, oninput: function (e) { f.private_note = e.target.value; } })),
					h('div', { class: 'od-actions' }, h('button', { type: 'submit', class: 'od-btn', 'data-od': 'add-event' }, 'Add to timeline'))));
			}
			return p;
		}

		/* ---- tab 3: next step */
		function panelNext(t, d, admin) {
			var p = h('div', { class: 'od-panel' });
			var c = h('div', { class: 'od-callout', 'data-state': d.state });
			if (d.state === 'waiting') {
				c.appendChild(h('p', { class: 'od-big', text: 'Reply expected ' + fmt(d.expected) }));
				c.appendChild(h('p', { class: 'od-note', text: rel(d.daysLeft).replace(/^./, function (m) { return m.toUpperCase(); }) + '. The clock started on ' + fmt(d.last.date) + ' (' + (EVENT_LABEL[d.last.type] || 'message').toLowerCase() + '), with a ' + (t.window_days || 7) + '-' + (t.business_days !== false ? 'business-day' : 'day') + ' window' + (t.expected_override ? ', or the date set by hand.' : '.') }));
			} else if (d.state === 'overdue') {
				c.appendChild(h('p', { class: 'od-big', text: 'Follow-up due' }));
				c.appendChild(h('p', { class: 'od-note', text: 'A reply was expected ' + fmt(d.expected) + ' (' + rel(d.daysLeft) + '). Nothing has come back since ' + fmt(d.last.date) + '.' }));
			} else if (d.state === 'replied') {
				c.appendChild(h('p', { class: 'od-big', text: 'They replied ' + fmt(d.last.date) }));
				c.appendChild(h('p', { class: 'od-note', text: d.stillOpen ? d.stillOpen + (d.stillOpen === 1 ? ' ask is' : ' asks are') + ' still open or only partly answered.' : (d.total ? 'Every ask has an answer on record.' : 'No specific asks were recorded.') }));
			} else if (d.state === 'closed') {
				c.appendChild(h('p', { class: 'od-big', text: 'Closed' + (t.closed_on ? ' ' + fmt(t.closed_on) : '') }));
				if (t.outcome) { c.appendChild(h('p', { class: 'od-ask-note', text: t.outcome })); }
			} else {
				c.appendChild(h('p', { class: 'od-big', text: 'Not sent yet' }));
				c.appendChild(h('p', { class: 'od-note', text: 'Log a “Sent” event on the timeline to start the reply clock.' }));
			}
			p.appendChild(c);
			if (!admin) {
				if (t.modified) { p.appendChild(h('p', { class: 'od-note', text: 'Last updated ' + fmt(String(t.modified).slice(0, 10)) + '.' })); }
				return p;
			}

			p.appendChild(h('h3', { class: 'od-h', text: 'Reply clock' }));
			p.appendChild(h('div', { class: 'od-form od-inline' },
				h('div', { class: 'od-grid' },
					field('Expected reply window (days)', bText(t.id, self, 'window_days', { type: 'number' })),
					field('Or set the expected date by hand', bText(t.id, self, 'expected_override', { type: 'date' }), 'Use this when they gave you a date. Leave blank to use the window.')),
				bCheck(t.id, self, 'business_days', 'Count business days only (skip weekends)')));

			if ((d.state === 'overdue' || d.state === 'waiting' || (d.state === 'replied' && d.stillOpen)) && t.asks && t.asks.length) {
				p.appendChild(h('h3', { class: 'od-h', text: 'Follow-up draft' }));
				if (S.followup[t.id]) {
					var ta = h('textarea', { readonly: true, rows: '9', value: followupText(t, d), 'data-od': 'followup-text' });
					p.appendChild(h('div', { class: 'od-form od-inline' }, ta,
						h('div', { class: 'od-actions' },
							h('button', { type: 'button', class: 'od-btn', onclick: function () {
								ta.select();
								if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(ta.value).then(function () { say('Copied.'); }, function () { say('Press Ctrl+C to copy the selected text.'); }); }
								else { say('Press Ctrl+C to copy the selected text.'); }
							} }, 'Copy'),
							h('button', { type: 'button', class: 'od-btn od-btn-quiet', onclick: function () { delete S.followup[t.id]; render(); } }, 'Hide'))));
				} else {
					p.appendChild(h('div', { class: 'od-actions' }, h('button', { type: 'button', class: 'od-btn', 'data-od': 'followup', onclick: function () { S.followup[t.id] = true; render(); } }, 'Draft a follow-up listing the open asks')));
				}
			}

			p.appendChild(h('h3', { class: 'od-h', text: 'Close this thread' }));
			p.appendChild(h('div', { class: 'od-form od-inline' },
				bCheck(t.id, self, 'closed', 'This thread is closed (nothing more is expected)', function (tgt) { if (tgt.closed && !tgt.closed_on) { tgt.closed_on = S.today; } }),
				(S.drafts[t.id] || t).closed ? h('div', { class: 'od-grid' },
					field('Closed on', bText(t.id, self, 'closed_on', { type: 'date' })),
					field('Outcome (shown publicly)', bText(t.id, self, 'outcome', { area: true, max: 1500 }))) : null));
			return p;
		}

		function followupText(t, d) {
			var open = (t.asks || []).filter(function (a) { return a.status === 'open' || a.status === 'partial'; });
			var list = open.length ? open : (t.asks || []);
			var when = d.last ? fmt(d.last.date) : '';
			return 'Subject: Following up: ' + (t.subject || t.organization) + '\n\nHello,\n\nI’m following up on my ' + (CHANNEL_LABEL[t.channel] || 'message').toLowerCase() + (when ? ' of ' + when : '') + (t.subject ? ' regarding “' + t.subject + '”' : '') + '. I haven’t yet received a response to the following:\n\n' +
				list.map(function (a) { return '• ' + a.text.replace(/\s+/g, ' '); }).join('\n') + '\n\nCould you let me know when I can expect a reply?\n\nThank you,\n';
		}

		/* ---- tab 4: private & settings (admin only) */
		function panelPrivate(t) {
			var cur = S.drafts[t.id] || t;
			var p = h('div', { class: 'od-panel' });
			p.appendChild(h('div', { class: 'od-form od-inline' },
				bCheck(t.id, self, 'public', 'Show this thread on the public desk'),
				h('p', { class: 'od-note', text: 'Visitors then see the organization, subject, asks and their status, the timeline, and the dates. They never see the contact name or email, your private notes, or private notes on timeline entries. A thread with nothing logged as sent stays hidden even when this is on.' })));
			p.appendChild(h('h3', { class: 'od-h', text: 'Only you can see this' }));
			p.appendChild(h('div', { class: 'od-form od-inline' },
				h('div', { class: 'od-grid' },
					field('Contact name', bText(t.id, self, 'contact_name', { max: 120 })),
					field('Contact email', bText(t.id, self, 'contact_email', { type: 'email' }))),
				field('Private notes', bText(t.id, self, 'private_notes', { area: true, max: 8000 }))));
			p.appendChild(h('h3', { class: 'od-h', text: 'Delete' }));
			if (S.confirmDelete === t.id) {
				/* Inline confirm (v1.3.0, Muse): replaces window.confirm, which
				   automated browsers dismiss. */
				p.appendChild(h('div', { class: 'od-form od-inline' },
					h('p', { class: 'od-note', text: 'Delete “' + cur.organization + '”? It moves to the WordPress trash. Export a backup first if you might want it back.' }),
					h('div', { class: 'od-actions' },
						h('button', { type: 'button', class: 'od-btn od-btn-danger', 'data-od': 'delete-confirm', onclick: function () {
							S.confirmDelete = null;
							api('DELETE', 'threads/' + t.id).then(function (r) {
								if (!r.ok) { say(failText(r, 'Could not delete.'), 'error'); render(); return; }
								S.threads = S.threads.filter(function (x) { return x.id !== t.id; }); delete S.drafts[t.id]; S.openId = null; say('Thread deleted.'); render();
							});
						} }, 'Yes, delete this thread'),
						h('button', { type: 'button', class: 'od-btn od-btn-quiet', onclick: function () { S.confirmDelete = null; render(); } }, 'Cancel'))));
			} else {
				p.appendChild(h('div', { class: 'od-actions' }, h('button', { type: 'button', class: 'od-btn od-btn-danger', 'data-od': 'delete', onclick: function () {
					S.confirmDelete = t.id; render();
				} }, 'Delete this thread')));
			}
			return p;
		}

		function save(id) {
			var draft = S.drafts[id];
			if (!draft) { return; }
			var body = clone(draft);
			body.events.forEach(function (e) { delete e._new; });
			api('POST', 'threads/' + id, body).then(function (r) {
				if (r.status === 409 && r.data && r.data.thread) {
					S.threads = S.threads.map(function (x) { return x.id === id ? r.data.thread : x; }); delete S.drafts[id];
					say('This thread was changed somewhere else, so the latest version is showing and your edits were not saved. Make them again.', 'error'); render(); return;
				}
				if (!r.ok) { say(failText(r, 'Save failed. Nothing was changed.'), 'error'); render(); return; }
				S.threads = S.threads.map(function (x) { return x.id === id ? r.data : x; }); delete S.drafts[id];
				say('Saved.'); render();
			}).catch(function () { say('Could not reach the server. Your edits are still here; try again.', 'error'); render(); });
		}

		load();
	}

	window.OutreachDesk = { mount: mount, derive: derive, parseEmail: parseEmail, suggestAsks: suggestAsks, orgGuess: orgGuess }; // lets the standalone preview re-mount after switching roles
	function boot() { Array.prototype.forEach.call(document.querySelectorAll('.odesk'), mount); }
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})();
