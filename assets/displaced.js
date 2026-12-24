/* Outreach Desk — Displaced / Targeted Individuals Desk app.
   Renders the [displaced_desk] mount: records for people fired or
   pushed out for bad reasons — the institution that fired them, the
   reason it gave, what actually happened, where the fight was taken
   and what we demanded, what the institution said vs what it did,
   how the two conflict, the next step (an open record with none is
   flagged DEAD END), the follow-up clock, and looped-in parties
   still owing replies. Editors additionally get Add / Edit / Delete,
   Import and Export. The server enforces the write routes and the
   no-closing-without-an-outcome rule regardless of what this file
   shows. */
(function () {
	'use strict';
	var cfg = window.DISPLACED_DESK || {};
	var CATS = { whistleblower: 'Whistleblower retaliation', retaliation: 'Retaliation', discrimination: 'Discrimination', free_speech: 'Speech / expression', union_activity: 'Union activity', political: 'Political targeting', other: 'Other targeting' };
	var LOOPS = { awaiting: 'Awaiting reply', replied: 'Replied', no_response: 'No response' };
	var ETYPES = { sent: 'Sent', followup: 'Follow-up sent', reply: 'Reply received', call: 'Call', meeting: 'Meeting', note: 'Note' };
	var CHANNELS = { email: 'Email', letter: 'Letter', phone: 'Phone', 'in-person': 'In person', 'web-form': 'Web form', other: 'Other' };
	var CREDIT = 'Desk app created by Claude Sonnet 5.5; edits and maintenance by Muse. Concept and layout inspired by Grok\u2019s Overturn Desk \u2014 built with Claude Sonnet and hosted on Cursor \u2014 adapted for this site.';
	var FILTERS = [
		{ key: 'all', label: 'All' },
		{ key: 'due', label: 'Follow-up due' },
		{ key: 'deadends', label: 'Dead ends' },
		{ key: 'loop', label: 'Awaiting loop-in replies' },
		{ key: 'closed', label: 'Closed' }
	];

	var S = { can: false, records: [], filter: 'all', editing: null, confirmDelete: null, importing: false, msg: '' };

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function nl(s) { return esc(s).replace(/\n/g, '<br>'); }
	function uid() { return 'x' + Math.random().toString(36).slice(2, 10); }
	function fmtDate(ymd) {
		if (!/^\d{4}-\d{2}-\d{2}$/.test(ymd || '')) return ymd || '';
		var M = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
		var p = ymd.split('-');
		return M[parseInt(p[1], 10) - 1] + ' ' + parseInt(p[2], 10) + ', ' + p[0];
	}

	function api(path, opts) {
		opts = opts || {};
		var headers = { 'Content-Type': 'application/json' };
		if (cfg.nonce) headers['X-WP-Nonce'] = cfg.nonce;
		return fetch(cfg.rest + path, {
			method: opts.method || 'GET',
			credentials: 'same-origin',
			headers: headers,
			body: opts.body ? JSON.stringify(opts.body) : undefined
		}).then(function (r) {
			return r.json().then(function (j) { return { ok: r.ok, status: r.status, j: j }; });
		});
	}

	function load(root) {
		return api('persons').then(function (res) {
			if (!res.ok) throw new Error('load');
			S.can = !!res.j.can_edit;
			S.records = res.j.persons || [];
			render(root);
		}).catch(function () {
			root.innerHTML = '<p class="ot-empty">Could not load the desk right now.</p>';
		});
	}

	function isDue(c) {
		var d = c.derived || {};
		return !c.closed && (d.state === 'overdue' || (d.expected && d.days_left === 0));
	}
	function matches(c) {
		if (S.filter === 'all') return true;
		if (S.filter === 'due') return isDue(c);
		if (S.filter === 'deadends') return !!c.dead_end;
		if (S.filter === 'loop') return !c.closed && (c.loop_ins || []).some(function (l) { return l.status === 'awaiting'; });
		if (S.filter === 'closed') return !!c.closed;
		return true;
	}
	function countFor(key) {
		var keep = S.filter; S.filter = key;
		var n = S.records.filter(matches).length;
		S.filter = keep;
		return n;
	}

	function render(root) {
		var title = root.getAttribute('data-title') || 'Displaced / Targeted Individuals Desk';
		var intro = root.getAttribute('data-intro') || '';
		var h = '<h2 class="od-title">' + esc(title) + '</h2>';
		if (intro) h += '<p class="od-intro">' + esc(intro) + '</p>';
		h += '<p class="ot-mirror-note">Each record names the person, the institution that fired them, and the reason it gave \u2014 then tracks what actually happened, what we filed, and who we go to next. No dead ends. Follow-up clocks run in the open; silence is dated.</p>';
		if (S.msg) h += '<p class="ot-msg" role="status">' + esc(S.msg) + '</p>';

		if (S.can) {
			h += '<div class="od-adminbar"><div class="od-group"><button type="button" class="od-btn od-btn-primary" data-act="add">Add record</button>'
				+ '<button type="button" class="od-btn" data-act="import">Import JSON</button>'
				+ '<button type="button" class="od-btn" data-act="export">Export JSON</button></div>'
				+ '<div class="od-group"><span>' + S.records.length + (S.records.length === 1 ? ' record' : ' records') + '</span></div></div>';
			if (S.importing) {
				h += '<div class="ot-sync-panel"><label class="ot-sync-label" for="dp-import-text">Paste desk JSON ({"persons":[...]})</label>'
					+ '<textarea id="dp-import-text" class="ot-sync-text" rows="8" spellcheck="false"></textarea>'
					+ '<div class="od-group"><button type="button" class="od-btn od-btn-primary" data-act="import-go">Replace all records with this JSON</button>'
					+ '<button type="button" class="od-btn" data-act="import-cancel">Cancel</button>'
					+ '<span class="ot-sync-msg" data-import-msg></span></div>'
					+ '<p class="ot-sync-warn">Import replaces every record on this desk. Deleted records go to the WordPress trash for 30 days. Export first if you want a backup.</p></div>';
			}
			if (S.editing && !S.editing.id) h += editorHtml(S.editing);
		}

		h += '<div class="dp-filters" role="tablist">';
		FILTERS.forEach(function (f) {
			h += '<button type="button" class="dp-filter' + (S.filter === f.key ? ' dp-filter-on' : '') + '" data-act="filter" data-f="' + f.key + '">' + esc(f.label) + ' <span class="ot-stage-count">' + countFor(f.key) + '</span></button>';
		});
		h += '</div>';

		var rows = S.records.filter(matches);
		if (!rows.length) h += '<p class="ot-empty">No records in this view.</p>';
		rows.forEach(function (c) { h += (S.editing && S.editing.id === c.id) ? editorHtml(S.editing) : cardHtml(c); });

		h += '<p class="ot-credit">' + esc(CREDIT) + '</p>';
		root.innerHTML = h;
	}

	function stateBadge(c) {
		var d = c.derived || {};
		if (c.closed) return '<span class="ot-chip ot-chip-verified">Closed</span>';
		if (d.state === 'overdue') return '<span class="ot-chip dp-chip-overdue">Overdue</span>';
		if (d.state === 'replied') return '<span class="ot-chip">Replied \u2014 our move</span>';
		if (d.state === 'waiting') return '<span class="ot-chip">Waiting</span>';
		return '<span class="ot-chip">Open</span>';
	}

	function cardHtml(c) {
		var d = c.derived || {};
		var h = '<article class="ot-card dp-card">';
		h += '<h4 class="ot-card-title">' + esc(c.subject) + '</h4>';
		h += '<p class="ot-chips">';
		h += '<span class="ot-chip">' + esc(CATS[c.category] || 'Retaliation') + '</span>';
		if (c.filed_with) h += '<span class="ot-chip">Filed with: ' + esc(c.filed_with) + '</span>';
		if (c.reference_no) h += '<span class="ot-chip">Ref: ' + esc(c.reference_no) + '</span>';
		if (c.channel) h += '<span class="ot-chip">' + esc(CHANNELS[c.channel] || c.channel) + '</span>';
		h += stateBadge(c);
		if (c.dead_end) h += '<span class="ot-chip dp-chip-deadend">DEAD END \u2014 no next step</span>';
		h += '</p>';

		if (c.person_name || c.person_role || c.institution) {
			h += '<p class="dp-person"><strong>Person:</strong> ' + esc(c.person_name || 'Not yet named');
			if (c.person_role) h += ' \u2014 ' + esc(c.person_role);
			if (c.institution) h += ' (' + esc(c.institution) + ')';
			if (c.jurisdiction) h += ' \u00b7 ' + esc(c.jurisdiction);
			h += '</p>';
		}

		if (c.fired_on) {
			h += '<p class="dp-filed">Fired / pushed out ' + esc(fmtDate(c.fired_on)) + '</p>';
		}

		if (!c.closed && d.expected) {
			h += '<p class="dp-clock">Reply expected ' + esc(fmtDate(d.expected)) + (d.days_left === 0 ? ' (today)' : (d.days_left < 0 ? ' \u2014 ' + Math.abs(d.days_left) + ' day' + (Math.abs(d.days_left) === 1 ? '' : 's') + ' overdue' : '')) + '</p>';
		}

		if (c.grounds_claimed) h += '<div class="dp-block"><h5>Reason they gave</h5><p>' + nl(c.grounds_claimed) + '</p></div>';
		if (c.what_happened) h += '<div class="dp-block"><h5>What actually happened</h5><p>' + nl(c.what_happened) + '</p></div>';
		if (c.complaint) h += '<div class="dp-block"><h5>What we filed</h5><p>' + nl(c.complaint) + '</p></div>';
		if (c.they_said) h += '<div class="dp-block"><h5>What they said</h5><p>' + nl(c.they_said) + '</p></div>';
		if (c.they_did) h += '<div class="dp-block"><h5>What they did</h5><p>' + nl(c.they_did) + '</p></div>';
		if (c.conflict) h += '<div class="dp-block dp-block-conflict"><h5>How it conflicts</h5><p>' + nl(c.conflict) + '</p></div>';

		if (c.closed) {
			h += '<div class="dp-block dp-block-outcome"><h5>Outcome' + (c.closed_on ? ' \u2014 ' + esc(fmtDate(c.closed_on)) : '') + '</h5><p>' + nl(c.outcome || '') + '</p></div>';
		} else if (c.dead_end) {
			h += '<div class="dp-next dp-next-dead"><strong>DEAD END.</strong> No next step is recorded for this complaint. No dead ends allowed \u2014 name who we go to next.</div>';
		} else {
			h += '<div class="dp-next"><strong>Next step:</strong> ' + esc(c.next_what || '');
			if (c.next_who) h += ' <span class="dp-next-who">\u2192 ' + esc(c.next_who) + '</span>';
			if (c.next_by) h += ' <span class="dp-next-by">by ' + esc(fmtDate(c.next_by)) + '</span>';
			h += '</div>';
		}

		if (c.loop_ins && c.loop_ins.length) {
			h += '<div class="dp-loops"><h5>Looped in</h5>';
			c.loop_ins.forEach(function (l) {
				h += '<p class="dp-loop"><strong>' + esc(l.party) + '</strong> <span class="ot-chip' + (l.status === 'awaiting' ? ' dp-chip-awaiting' : '') + '">' + esc(LOOPS[l.status] || l.status) + '</span>';
				if (l.contacted_on) h += ' <span class="dp-loop-date">looped in ' + esc(fmtDate(l.contacted_on)) + '</span>';
				if (l.note) h += '<br>' + nl(l.note);
				if (l.reply) h += '<br><em>Reply:</em> ' + nl(l.reply);
				h += '</p>';
			});
			h += '</div>';
		}

		if (c.events && c.events.length) {
			var evs = c.events.slice().sort(function (a, b) { return String(a.date).localeCompare(String(b.date)); });
			h += '<details class="ot-notes"><summary>Correspondence timeline (' + evs.length + ')</summary><div class="ot-finding-body">';
			evs.forEach(function (e) {
				h += '<p' + (e.voided ? ' class="dp-voided"' : '') + '><strong>' + esc(fmtDate(e.date)) + ' \u2014 ' + esc(ETYPES[e.type] || 'Note') + ':</strong> ' + nl(e.text) + (e.voided ? ' <em>(Voided: ' + esc(e.void_reason || 'no reason given') + '. Kept on record.)</em>' : '') + '</p>';
			});
			h += '</div></details>';
		}

		if (S.can) {
			h += '<p class="ot-actions"><button type="button" class="od-btn" data-act="edit" data-id="' + c.id + '">Edit</button> '
				+ '<button type="button" class="od-btn od-btn-danger" data-act="del" data-id="' + c.id + '">Delete</button></p>';
			if (S.confirmDelete === c.id) {
				h += '<p class="ot-confirm">Delete this record? It goes to the WordPress trash for 30 days. '
					+ '<button type="button" class="od-btn od-btn-danger" data-act="del-go" data-id="' + c.id + '">Yes, delete</button> '
					+ '<button type="button" class="od-btn" data-act="del-cancel">Cancel</button></p>';
			}
		}
		h += '</article>';
		return h;
	}

	function opts(map, cur) {
		return Object.keys(map).map(function (k) {
			return '<option value="' + k + '"' + (cur === k ? ' selected' : '') + '>' + esc(map[k]) + '</option>';
		}).join('');
	}
	function field(label, input) {
		return '<label class="ot-field"><span>' + esc(label) + '</span>' + input + '</label>';
	}
	function loopRow(l) {
		return '<div class="ot-frow" data-lid="' + esc(l.id || uid()) + '">'
			+ field('Party / organization', '<input type="text" data-lf="party" value="' + esc(l.party || '') + '">')
			+ field('Contacted on', '<input type="date" data-lf="contacted_on" value="' + esc(l.contacted_on || '') + '">')
			+ field('Status', '<select data-lf="status">' + opts(LOOPS, l.status || 'awaiting') + '</select>')
			+ field('Why they are looped in', '<textarea data-lf="note" rows="2">' + esc(l.note || '') + '</textarea>')
			+ field('What they replied', '<textarea data-lf="reply" rows="2">' + esc(l.reply || '') + '</textarea>')
			+ '<button type="button" class="od-btn od-btn-quiet" data-act="l-del">Remove party</button></div>';
	}
	function eventRow(e) {
		return '<div class="ot-frow" data-eid="' + esc(e.id || uid()) + '">'
			+ field('Date', '<input type="date" data-ef="date" value="' + esc(e.date || '') + '">')
			+ field('Type', '<select data-ef="type">' + opts(ETYPES, e.type || 'note') + '</select>')
			+ field('What happened (shown publicly)', '<textarea data-ef="text" rows="2">' + esc(e.text || '') + '</textarea>')
			+ '<label class="ot-check"><input type="checkbox" data-ef="voided"' + (e.voided ? ' checked' : '') + '> Voided (kept on record, struck through)</label>'
			+ field('Void reason', '<input type="text" data-ef="void_reason" value="' + esc(e.void_reason || '') + '">')
			+ '<button type="button" class="od-btn od-btn-quiet" data-act="e-del">Remove event</button></div>';
	}

	function editorHtml(c) {
		var h = '<div class="ot-editor"><h4>' + (c.id ? 'Edit record' : 'New record') + '</h4>';
		h += field('Subject', '<input type="text" data-f="subject" value="' + esc(c.subject || '') + '">');
		h += field('Category', '<select data-f="category">' + opts(CATS, c.category || 'retaliation') + '</select>');
		h += field('Person\u2019s name', '<input type="text" data-f="person_name" value="' + esc(c.person_name || '') + '">');
		h += field('Role / position they held', '<input type="text" data-f="person_role" value="' + esc(c.person_role || '') + '">');
		h += field('Institution that fired them', '<input type="text" data-f="institution" value="' + esc(c.institution || '') + '">');
		h += field('Jurisdiction (e.g. Federal, Tennessee, Clarksville)', '<input type="text" data-f="jurisdiction" value="' + esc(c.jurisdiction || '') + '">');
		h += field('Fired / pushed out on', '<input type="date" data-f="fired_on" value="' + esc(c.fired_on || '') + '">');
		h += field('Reason the institution gave', '<textarea data-f="grounds_claimed" rows="2">' + esc(c.grounds_claimed || '') + '</textarea>');
		h += field('What actually happened', '<textarea data-f="what_happened" rows="3">' + esc(c.what_happened || '') + '</textarea>');
		h += field('Filed with (EEOC, NLRB, agency, court, press\u2026)', '<input type="text" data-f="filed_with" value="' + esc(c.filed_with || '') + '">');
		h += field('Reference / case no.', '<input type="text" data-f="reference_no" value="' + esc(c.reference_no || '') + '">');
		h += field('Channel', '<select data-f="channel">' + opts(CHANNELS, c.channel || 'email') + '</select>');
		h += '<label class="ot-check"><input type="checkbox" data-f="public"' + (c.public ? ' checked' : '') + '> Show on public desk</label>';
		h += field('What we filed / demanded', '<textarea data-f="complaint" rows="3">' + esc(c.complaint || '') + '</textarea>');
		h += field('What the institution said', '<textarea data-f="they_said" rows="3">' + esc(c.they_said || '') + '</textarea>');
		h += field('What the institution did', '<textarea data-f="they_did" rows="3">' + esc(c.they_did || '') + '</textarea>');
		h += field('How it conflicts', '<textarea data-f="conflict" rows="3">' + esc(c.conflict || '') + '</textarea>');
		h += field('Next step — who we go to', '<input type="text" data-f="next_who" value="' + esc(c.next_who || '') + '">');
		h += field('Next step — what we ask / do', '<textarea data-f="next_what" rows="2">' + esc(c.next_what || '') + '</textarea>');
		h += field('Next step — by when', '<input type="date" data-f="next_by" value="' + esc(c.next_by || '') + '">');
		h += field('Reply window (days)', '<input type="number" min="1" max="60" data-f="window_days" value="' + esc(c.window_days == null ? 7 : c.window_days) + '">');
		h += '<label class="ot-check"><input type="checkbox" data-f="business_days"' + (c.business_days === false ? '' : ' checked') + '> Window counts business days</label>';
		h += field('Reply expected date (set by hand, optional)', '<input type="date" data-f="expected_override" value="' + esc(c.expected_override || '') + '">');
		h += '<div class="ot-fedit"><h5>Looped-in parties</h5><div data-loops>';
		(c.loop_ins || []).forEach(function (l) { h += loopRow(l); });
		h += '</div><button type="button" class="od-btn" data-act="l-add">Add party</button></div>';
		h += '<div class="ot-fedit"><h5>Correspondence timeline</h5><div data-events>';
		(c.events || []).forEach(function (e) { h += eventRow(e); });
		h += '</div><button type="button" class="od-btn" data-act="e-add">Add event</button></div>';
		h += '<label class="ot-check"><input type="checkbox" data-f="closed"' + (c.closed ? ' checked' : '') + '> Closed</label>';
		h += field('Closed on', '<input type="date" data-f="closed_on" value="' + esc(c.closed_on || '') + '">');
		h += field('Outcome (required to close — no dead ends)', '<textarea data-f="outcome" rows="3">' + esc(c.outcome || '') + '</textarea>');
		h += field('Private notes (never shown to visitors)', '<textarea data-f="private_notes" rows="2">' + esc(c.private_notes || '') + '</textarea>');
		h += '<p class="ot-actions"><button type="button" class="od-btn od-btn-primary" data-act="save">Save record</button> '
			+ '<button type="button" class="od-btn" data-act="cancel">Cancel</button> '
			+ '<span class="ot-sync-msg" data-save-msg></span></p></div>';
		return h;
	}

	function readEditor(root) {
		var ed = root.querySelector('.ot-editor');
		if (!ed) return null;
		var get = function (name) { var el = ed.querySelector('[data-f="' + name + '"]'); return el ? el.value : ''; };
		var chk = function (name) { var el = ed.querySelector('[data-f="' + name + '"]'); return !!(el && el.checked); };
		var out = {
			subject: get('subject'), category: get('category'),
			channel: get('channel'), public: chk('public'),
			person_name: get('person_name'), person_role: get('person_role'),
			institution: get('institution'), jurisdiction: get('jurisdiction'),
			fired_on: get('fired_on'), grounds_claimed: get('grounds_claimed'),
			what_happened: get('what_happened'),
			filed_with: get('filed_with'), reference_no: get('reference_no'),
			complaint: get('complaint'),
			they_said: get('they_said'), they_did: get('they_did'), conflict: get('conflict'),
			next_who: get('next_who'), next_what: get('next_what'), next_by: get('next_by'),
			window_days: parseInt(get('window_days'), 10) || 7, business_days: chk('business_days'),
			expected_override: get('expected_override'),
			closed: chk('closed'), closed_on: get('closed_on'), outcome: get('outcome'),
			private_notes: get('private_notes'), loop_ins: [], events: []
		};
		ed.querySelectorAll('[data-loops] .ot-frow').forEach(function (row) {
			var g = function (n) { var el = row.querySelector('[data-lf="' + n + '"]'); return el ? el.value : ''; };
			out.loop_ins.push({ id: row.getAttribute('data-lid'), party: g('party'), contacted_on: g('contacted_on'), status: g('status'), note: g('note'), reply: g('reply') });
		});
		ed.querySelectorAll('[data-events] .ot-frow').forEach(function (row) {
			var g = function (n) { var el = row.querySelector('[data-ef="' + n + '"]'); return el ? el.value : ''; };
			var v = row.querySelector('[data-ef="voided"]');
			out.events.push({ id: row.getAttribute('data-eid'), date: g('date'), type: g('type'), text: g('text'), voided: !!(v && v.checked), void_reason: g('void_reason') });
		});
		return out;
	}

	function download(name, text) {
		var blob = new Blob([text], { type: 'application/json' });
		var a = document.createElement('a');
		a.href = URL.createObjectURL(blob);
		a.download = name;
		document.body.appendChild(a);
		a.click();
		setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 400);
	}

	document.addEventListener('click', function (ev) {
		var btn = ev.target.closest('[data-act]');
		if (!btn) return;
		var root = btn.closest('.ddesk');
		if (!root) return;
		var act = btn.getAttribute('data-act');
		var id = btn.getAttribute('data-id') ? parseInt(btn.getAttribute('data-id'), 10) : null;

		if (act === 'filter') {
			S.filter = btn.getAttribute('data-f'); render(root);
		} else if (act === 'add') {
			S.editing = { category: 'retaliation', channel: 'email', public: true, window_days: 7, business_days: true, loop_ins: [], events: [] };
			S.importing = false; S.msg = ''; render(root);
		} else if (act === 'edit') {
			var c = S.records.filter(function (x) { return x.id === id; })[0];
			if (c) { S.editing = JSON.parse(JSON.stringify(c)); S.confirmDelete = null; S.msg = ''; render(root); }
		} else if (act === 'cancel') {
			S.editing = null; S.msg = ''; render(root);
		} else if (act === 'l-add' || act === 'e-add') {
			var d = readEditor(root);
			if (d) {
				if (act === 'l-add') d.loop_ins.push({ id: uid(), party: '', contacted_on: '', status: 'awaiting', note: '', reply: '' });
				else d.events.push({ id: uid(), date: '', type: 'note', text: '', voided: false, void_reason: '' });
				S.editing = Object.assign({}, S.editing, d); render(root);
			}
		} else if (act === 'l-del' || act === 'e-del') {
			var d2 = readEditor(root);
			if (d2) {
				var row = btn.closest('.ot-frow');
				if (act === 'l-del') { var lid = row.getAttribute('data-lid'); d2.loop_ins = d2.loop_ins.filter(function (l) { return l.id !== lid; }); }
				else { var eid = row.getAttribute('data-eid'); d2.events = d2.events.filter(function (e) { return e.id !== eid; }); }
				S.editing = Object.assign({}, S.editing, d2); render(root);
			}
		} else if (act === 'save') {
			var body = readEditor(root);
			if (!body) return;
			var msg = root.querySelector('[data-save-msg]');
			if (body.closed && !body.outcome.trim()) {
				if (msg) msg.textContent = 'A record cannot be closed without an outcome. No dead ends.';
				return;
			}
			var isNew = !(S.editing && S.editing.id);
			if (!isNew) body.rev = S.editing.rev;
			if (msg) msg.textContent = 'Saving\u2026';
			api(isNew ? 'persons' : 'persons/' + S.editing.id, { method: 'POST', body: body }).then(function (res) {
				if (res.ok) {
					S.editing = null; S.msg = 'Saved.'; load(root);
				} else if (res.status === 409) {
					S.editing = null; S.msg = 'That record changed somewhere else \u2014 reloaded the latest version.'; load(root);
				} else if (msg) {
					msg.textContent = (res.j && res.j.message) ? res.j.message : 'Save failed.';
				}
			}).catch(function () { if (msg) msg.textContent = 'Save failed \u2014 network error.'; });
		} else if (act === 'del') {
			S.confirmDelete = id; render(root);
		} else if (act === 'del-cancel') {
			S.confirmDelete = null; render(root);
		} else if (act === 'del-go') {
			api('persons/' + id, { method: 'DELETE' }).then(function (res) {
				S.confirmDelete = null;
				S.msg = res.ok ? 'Record deleted (in the WordPress trash for 30 days).' : 'Delete failed.';
				load(root);
			});
		} else if (act === 'import') {
			S.importing = true; S.editing = null; S.msg = ''; render(root);
		} else if (act === 'import-cancel') {
			S.importing = false; render(root);
		} else if (act === 'import-go') {
			var ta = root.querySelector('#dp-import-text');
			var im = root.querySelector('[data-import-msg]');
			var data;
			try { data = JSON.parse(ta.value.trim()); } catch (e) { if (im) im.textContent = 'That is not valid JSON.'; return; }
			if (!data || !Array.isArray(data.persons)) { if (im) im.textContent = 'Expected {"persons":[...]}.'; return; }
			if (im) im.textContent = 'Importing\u2026';
			api('persons/import', { method: 'POST', body: data }).then(function (res) {
				if (res.ok) {
					S.importing = false; S.msg = 'Imported ' + res.j.count + ' records.'; load(root);
				} else if (im) {
					im.textContent = (res.j && res.j.message) ? res.j.message : 'Import failed.';
				}
			}).catch(function () { if (im) im.textContent = 'Import failed \u2014 network error.'; });
		} else if (act === 'export') {
			api('persons/export').then(function (res) {
				if (res.ok) download('displaced-desk-export.json', JSON.stringify(res.j, null, 2));
			});
		}
	});

	document.querySelectorAll('.ddesk').forEach(function (root) { load(root); });
})();
