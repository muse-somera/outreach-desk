/* Outreach Desk — Legislative Overturn Desk app.
   Renders the [overturn_desk] mount: matters sorted by method of attack
   (tabs), each tab topped with that method's brief (what the method is,
   our attack plan, what we expect to change), then the pipeline stages
   (Research / Your verify / Outreach). Each matter carries its lead plan
   (most aggressive first) and a fallback for the dead end. Editors
   additionally get Add / Edit / Delete, Import / Export, and the method
   brief editor. The server enforces the write routes regardless of what
   this file shows. */
(function () {
	'use strict';
	var cfg = window.OVERTURN_DESK || {};
	var STAGES = [
		{ key: 'research', label: 'Research' },
		{ key: 'verify', label: 'Your verify' },
		{ key: 'outreach', label: 'Outreach' }
	];
	var METHODS = [
		{ key: 'caption_frame', label: 'Frame / Caption (§17)' },
		{ key: 'quorum_process', label: 'Process / Quorum defect' },
		{ key: 'content_provision', label: 'Content / Provision' },
		{ key: 'exposure', label: 'Exposure / Sunlight' },
		{ key: 'repeal_lever', label: 'Repeal / AG lever' },
		{ key: 'unassigned', label: 'Method not yet chosen' }
	];
	var FTYPES = [
		{ key: 'misleading_summary', label: 'Misleading summary' },
		{ key: 'omission', label: 'Omitted information' },
		{ key: 'constitutional_conflict', label: 'Constitutional conflict' },
		{ key: 'other', label: 'Other' }
	];
	var VERDICTS = [
		{ key: 'verified', label: 'Verified' },
		{ key: 'verified_with_notes', label: 'Verified, with notes' },
		{ key: 'concerns', label: 'Concerns raised' }
	];
	var CREDIT = 'Desk app created by Claude Sonnet 5.5; edits and maintenance by Muse. Concept and layout inspired by Grok\u2019s Overturn Desk \u2014 built with Claude Sonnet and hosted on Cursor \u2014 adapted for this site.';

	var S = { can: false, matters: [], methods: {}, tab: 'all', editing: null, confirmDelete: null, importing: false, briefsOpen: false, msg: '' };

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function nl(s) { return esc(s).replace(/\n/g, '<br>'); }
	function ftypeLabel(k) {
		for (var i = 0; i < FTYPES.length; i++) if (FTYPES[i].key === k) return FTYPES[i].label;
		return 'Other';
	}
	function verdictLabel(k) {
		for (var i = 0; i < VERDICTS.length; i++) if (VERDICTS[i].key === k) return VERDICTS[i].label;
		return 'Verified';
	}
	function methodLabel(k) {
		for (var i = 0; i < METHODS.length; i++) if (METHODS[i].key === k) return METHODS[i].label;
		return 'Method not yet chosen';
	}
	function uid() { return 'f' + Math.random().toString(36).slice(2, 10); }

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
		return api('matters').then(function (res) {
			if (!res.ok) throw new Error('load');
			S.can = !!res.j.can_edit;
			S.matters = res.j.matters || [];
			S.methods = res.j.methods || {};
			render(root);
		}).catch(function () {
			root.innerHTML = '<p class="ot-empty">Could not load the desk right now.</p>';
		});
	}

	function inTab(m) { return S.tab === 'all' || (m.method || 'unassigned') === S.tab; }
	function countTab(key) {
		return S.matters.filter(function (m) { return key === 'all' || (m.method || 'unassigned') === key; }).length;
	}

	function briefHtml(key) {
		var b = S.methods[key];
		if (!b) return '';
		var h = '<div class="ot-brief"><h3 class="ot-brief-title">' + esc(methodLabel(key)) + ' \u2014 the plan</h3>';
		if (b.summary) h += '<p><strong>How it works:</strong> ' + nl(b.summary) + '</p>';
		if (b.plan) h += '<p><strong>Our attack plan:</strong> ' + nl(b.plan) + '</p>';
		if (b.change) h += '<p><strong>What we expect to change:</strong> ' + nl(b.change) + '</p>';
		h += '</div>';
		return h;
	}

	function briefsEditorHtml() {
		var h = '<div class="ot-briefs"><h4>Method briefs</h4><p class="ot-sync-warn">These boxes sit at the top of each method tab. The lanes themselves are fixed; the words are yours to sharpen.</p>';
		METHODS.forEach(function (md) {
			var b = S.methods[md.key] || {};
			h += '<div class="ot-fedit"><h5>' + esc(md.label) + '</h5>'
				+ '<label class="ot-field"><span>How it works (plain language)</span><textarea data-bf="' + md.key + ':summary" rows="3">' + esc(b.summary || '') + '</textarea></label>'
				+ '<label class="ot-field"><span>Our attack plan</span><textarea data-bf="' + md.key + ':plan" rows="3">' + esc(b.plan || '') + '</textarea></label>'
				+ '<label class="ot-field"><span>What we expect to change</span><textarea data-bf="' + md.key + ':change" rows="2">' + esc(b.change || '') + '</textarea></label></div>';
		});
		h += '<p class="ot-actions"><button type="button" class="od-btn od-btn-primary" data-act="briefs-save">Save briefs</button> '
			+ '<button type="button" class="od-btn" data-act="briefs-close">Close</button> '
			+ '<span class="ot-sync-msg" data-briefs-msg></span></p></div>';
		return h;
	}

	function render(root) {
		var title = root.getAttribute('data-title') || 'Legislative Overturn Desk';
		var intro = root.getAttribute('data-intro') || '';
		var h = '<h2 class="od-title">' + esc(title) + '</h2>';
		if (intro) h += '<p class="od-intro">' + esc(intro) + '</p>';
		h += '<p class="ot-mirror-note">Bills under research for repeal or overturn, sorted by method of attack: what their summaries claim, what the text actually says, and the constitutional basis for the challenge. The most aggressive plan leads; the fallback is noted for the dead end. Nothing is marked verified until it has been checked by hand.</p>';
		if (S.msg) h += '<p class="ot-msg" role="status">' + esc(S.msg) + '</p>';

		if (S.can) {
			h += '<div class="od-adminbar"><div class="od-group"><button type="button" class="od-btn od-btn-primary" data-act="add">Add matter</button>'
				+ '<button type="button" class="od-btn" data-act="briefs">Method briefs</button>'
				+ '<button type="button" class="od-btn" data-act="import">Import JSON</button>'
				+ '<button type="button" class="od-btn" data-act="export">Export JSON</button></div>'
				+ '<div class="od-group"><span>' + S.matters.length + (S.matters.length === 1 ? ' matter' : ' matters') + '</span></div></div>';
			if (S.briefsOpen) h += briefsEditorHtml();
			if (S.importing) {
				h += '<div class="ot-sync-panel"><label class="ot-sync-label" for="ot-import-text">Paste desk JSON ({"matters":[...]}) \u2014 Grok\u2019s export shape works as-is</label>'
					+ '<textarea id="ot-import-text" class="ot-sync-text" rows="8" spellcheck="false"></textarea>'
					+ '<div class="od-group"><button type="button" class="od-btn od-btn-primary" data-act="import-go">Replace all matters with this JSON</button>'
					+ '<button type="button" class="od-btn" data-act="import-cancel">Cancel</button>'
					+ '<span class="ot-sync-msg" data-import-msg></span></div>'
					+ '<p class="ot-sync-warn">Import replaces every matter on this desk. Deleted matters go to the WordPress trash for 30 days. Export first if you want a backup.</p></div>';
			}
			if (S.editing && !S.editing.id) h += editorHtml(S.editing);
		}

		h += '<div class="gz-filters" role="tablist">';
		h += '<button type="button" class="gz-filter' + (S.tab === 'all' ? ' gz-filter-on' : '') + '" data-act="tab" data-t="all">All methods <span class="ot-stage-count">' + countTab('all') + '</span></button>';
		METHODS.forEach(function (md) {
			h += '<button type="button" class="gz-filter' + (S.tab === md.key ? ' gz-filter-on' : '') + '" data-act="tab" data-t="' + md.key + '">' + esc(md.label) + ' <span class="ot-stage-count">' + countTab(md.key) + '</span></button>';
		});
		h += '</div>';

		if (S.tab !== 'all') h += briefHtml(S.tab);

		var rows = S.matters.filter(inTab);
		if (!rows.length && !S.editing) {
			h += '<p class="ot-empty">No matters under this method yet.</p>';
		}
		STAGES.forEach(function (st) {
			var srows = rows.filter(function (m) { return m.stage === st.key; });
			if (!srows.length && !(S.editing && !S.editing.id && S.editing.stage === st.key)) return;
			h += '<section class="ot-stage"><h3 class="ot-stage-title">' + esc(st.label) + ' <span class="ot-stage-count">' + srows.length + '</span></h3>';
			srows.forEach(function (m) { h += (S.editing && S.editing.id === m.id) ? editorHtml(S.editing) : cardHtml(m); });
			h += '</section>';
		});
		if (S.editing && S.editing.id) {
			var em = S.matters.filter(function (m) { return m.id === S.editing.id; })[0];
			if (em && !inTab(em)) h += editorHtml(S.editing);
		}

		h += '<p class="ot-credit">' + esc(CREDIT) + '</p>';
		root.innerHTML = h;
	}

	function cardHtml(m) {
		var h = '<article class="ot-card">';
		h += '<h4 class="ot-card-title">' + esc(m.title || m.billId) + '</h4>';
		h += '<p class="ot-chips">';
		if (m.billId) h += '<span class="ot-chip">' + esc(m.billId) + '</span>';
		if (m.jurisdiction) h += '<span class="ot-chip">' + esc(m.jurisdiction) + '</span>';
		h += '<span class="ot-chip ot-chip-method">' + esc(methodLabel(m.method || 'unassigned')) + '</span>';
		h += m.verified
			? '<span class="ot-chip ot-chip-verified">Verified</span>'
			: '<span class="ot-chip ot-chip-unverified">Unverified \u2014 pending review</span>';
		var sc = m.second_check || { status: 'none' };
		if (sc.status === 'verified') h += '<span class="ot-chip ot-chip-verified">Second-verified by ' + esc(sc.by) + '</span>';
		else if (sc.status === 'notes') h += '<span class="ot-chip ot-chip-second">Second-checked by ' + esc(sc.by) + ' \u2014 with notes</span>';
		else if (sc.status === 'concerns') h += '<span class="ot-chip ot-chip-concern">Second-checked by ' + esc(sc.by) + ' \u2014 concerns raised</span>';
		else h += '<span class="ot-chip">Not yet second-checked</span>';
		h += '</p>';
		if (m.officialSummary) h += '<p class="ot-summary">' + nl(m.officialSummary) + '</p>';
		if (m.plan) h += '<div class="gz-block"><h5>Attack plan (lead)</h5><p>' + nl(m.plan) + '</p></div>';
		if (m.expected_change) h += '<p class="gz-expect"><strong>What we expect to change:</strong> ' + nl(m.expected_change) + '</p>';
		if (m.fallback_method || m.fallback_note) {
			h += '<p class="gz-fallback"><strong>If this dead-ends, we shift to:</strong> '
				+ (m.fallback_method ? esc(methodLabel(m.fallback_method)) : '')
				+ (m.fallback_note ? (m.fallback_method ? ' \u2014 ' : '') + nl(m.fallback_note) : '') + '</p>';
		}
		if (m.findings && m.findings.length) {
			h += '<div class="ot-findings">';
			m.findings.forEach(function (f) {
				h += '<details class="ot-finding"><summary><span class="ot-ftype">' + esc(ftypeLabel(f.type)) + '</span> ' + esc(f.claim) + '</summary><div class="ot-finding-body">';
				h += '<p><strong>Claimed:</strong> ' + nl(f.claim) + '</p>';
				if (f.reality) h += '<p><strong>In the bill:</strong> ' + nl(f.reality) + '</p>';
				if (f.constitutionalBasis) h += '<p><strong>Constitutional basis:</strong> ' + nl(f.constitutionalBasis) + '</p>';
				h += '</div></details>';
			});
			h += '</div>';
		}
		if (m.researchNotes) {
			h += '<details class="ot-notes"><summary>Research notes</summary><div class="ot-finding-body"><p>' + nl(m.researchNotes) + '</p></div></details>';
		}
		if (m.verifications && m.verifications.length) {
			h += '<div class="gz-block"><h5>Second verification \u2014 who checked this work</h5>';
			m.verifications.forEach(function (v) {
				h += '<p class="ot-verif' + (v.voided ? ' ot-verif-voided' : '') + '"><strong>' + esc(v.verifier) + '</strong>'
					+ (v.date ? ' \u00b7 ' + esc(v.date) : '') + ' \u00b7 ' + esc(verdictLabel(v.verdict))
					+ (v.notes ? '<br>' + nl(v.notes) : '')
					+ (v.voided && v.void_reason ? '<br>Voided: ' + nl(v.void_reason) : '') + '</p>';
			});
			h += '</div>';
		}
		if (m.sourceUrl) {
			h += '<p class="ot-source"><a href="' + esc(m.sourceUrl) + '" target="_blank" rel="noopener noreferrer">Official source</a></p>';
		}
		if (S.can) {
			h += '<p class="ot-actions"><button type="button" class="od-btn" data-act="edit" data-id="' + m.id + '">Edit</button> '
				+ '<button type="button" class="od-btn od-btn-danger" data-act="del" data-id="' + m.id + '">Delete</button></p>';
			if (S.confirmDelete === m.id) {
				h += '<p class="ot-confirm">Delete this matter? It goes to the WordPress trash for 30 days. '
					+ '<button type="button" class="od-btn od-btn-danger" data-act="del-go" data-id="' + m.id + '">Yes, delete</button> '
					+ '<button type="button" class="od-btn" data-act="del-cancel">Cancel</button></p>';
			}
		}
		h += '</article>';
		return h;
	}

	function opts(list, cur, allowBlank) {
		var h = allowBlank ? '<option value="">\u2014 none \u2014</option>' : '';
		return h + list.map(function (o) {
			return '<option value="' + o.key + '"' + (cur === o.key ? ' selected' : '') + '>' + esc(o.label) + '</option>';
		}).join('');
	}
	function field(label, input) {
		return '<label class="ot-field"><span>' + esc(label) + '</span>' + input + '</label>';
	}
	function findingRow(f) {
		return '<div class="ot-frow" data-fid="' + esc(f.id || uid()) + '">'
			+ field('Type', '<select data-ff="type">' + opts(FTYPES, f.type || 'other') + '</select>')
			+ field('Claimed', '<textarea data-ff="claim" rows="2">' + esc(f.claim || '') + '</textarea>')
			+ field('In the bill', '<textarea data-ff="reality" rows="2">' + esc(f.reality || '') + '</textarea>')
			+ field('Constitutional basis', '<textarea data-ff="constitutionalBasis" rows="2">' + esc(f.constitutionalBasis || '') + '</textarea>')
			+ '<button type="button" class="od-btn od-btn-quiet" data-act="f-del">Remove finding</button></div>';
	}

	function verifRow(v) {
		if (v._new) {
			return '<div class="ot-vrow" data-vid="' + esc(v.id || uid()) + '" data-vnew="1">'
				+ field('Verifier (name or AI)', '<input type="text" data-vf="verifier" value="' + esc(v.verifier || '') + '">')
				+ field('Date', '<input type="date" data-vf="date" value="' + esc(v.date || '') + '">')
				+ field('Verdict', '<select data-vf="verdict">' + opts(VERDICTS, v.verdict || 'verified') + '</select>')
				+ field('What they checked / notes', '<textarea data-vf="notes" rows="2">' + esc(v.notes || '') + '</textarea>')
				+ '<button type="button" class="od-btn od-btn-quiet" data-act="v-del">Remove verification</button></div>';
		}
		return '<div class="ot-vrow" data-vid="' + esc(v.id || '') + '">'
			+ '<p class="ot-vstatic"><strong>' + esc(v.verifier) + '</strong>'
			+ (v.date ? ' \u00b7 ' + esc(v.date) : '') + ' \u00b7 ' + esc(verdictLabel(v.verdict))
			+ (v.notes ? '<br>' + nl(v.notes) : '') + '</p>'
			+ '<label class="ot-check"><input type="checkbox" data-vv="voided"' + (v.voided ? ' checked' : '') + '> Void this entry (it stays on the record, struck through)</label>'
			+ field('Void reason', '<input type="text" data-vv="void_reason" value="' + esc(v.void_reason || '') + '">')
			+ '</div>';
	}

	function editorHtml(m) {
		var h = '<div class="ot-editor"><h4>' + (m.id ? 'Edit matter' : 'New matter') + '</h4>';
		h += field('Bill ID', '<input type="text" data-f="billId" value="' + esc(m.billId || '') + '">');
		h += field('Title', '<input type="text" data-f="title" value="' + esc(m.title || '') + '">');
		h += field('Jurisdiction', '<input type="text" data-f="jurisdiction" value="' + esc(m.jurisdiction || '') + '">');
		h += field('Prepared by (who wrote this matter)', '<input type="text" data-f="prepared_by" value="' + esc(m.prepared_by || '') + '">');
		h += field('Stage', '<select data-f="stage">' + opts(STAGES, m.stage || 'verify') + '</select>');
		h += field('Method of attack (lead)', '<select data-f="method">' + opts(METHODS, m.method || 'unassigned') + '</select>');
		h += field('Attack plan \u2014 most aggressive first', '<textarea data-f="plan" rows="3">' + esc(m.plan || '') + '</textarea>');
		h += field('What we expect to change', '<textarea data-f="expected_change" rows="2">' + esc(m.expected_change || '') + '</textarea>');
		h += field('Fallback method (if the lead dead-ends)', '<select data-f="fallback_method">' + opts(METHODS, m.fallback_method || '', true) + '</select>');
		h += field('Fallback note', '<textarea data-f="fallback_note" rows="2">' + esc(m.fallback_note || '') + '</textarea>');
		h += '<label class="ot-check"><input type="checkbox" data-f="verified"' + (m.verified ? ' checked' : '') + '> Verified (checked by hand)</label>';
		h += field('Official summary', '<textarea data-f="officialSummary" rows="3">' + esc(m.officialSummary || '') + '</textarea>');
		h += field('Research notes', '<textarea data-f="researchNotes" rows="3">' + esc(m.researchNotes || '') + '</textarea>');
		h += field('Source URL', '<input type="url" data-f="sourceUrl" value="' + esc(m.sourceUrl || '') + '">');
		h += '<div class="ot-fedit"><h5>Findings</h5><div data-findings>';
		(m.findings || []).forEach(function (f) { h += findingRow(f); });
		h += '</div><button type="button" class="od-btn" data-act="f-add">Add finding</button></div>';
		h += '<div class="ot-fedit"><h5>Second verification</h5>'
			+ '<p class="ot-sync-warn">Who else checked this matter, what they checked, and what they found. Entries are append-only: they can be voided with a reason, never edited or deleted. The \u201csecond-verified\u201d marker lights up on its own when a checker who is not the preparer has a live entry.</p>'
			+ '<div data-verifs>';
		(m.verifications || []).forEach(function (v) { h += verifRow(v); });
		h += '</div><button type="button" class="od-btn" data-act="v-add">Add verification</button></div>';
		h += '<p class="ot-actions"><button type="button" class="od-btn od-btn-primary" data-act="save">Save matter</button> '
			+ '<button type="button" class="od-btn" data-act="cancel">Cancel</button> '
			+ '<span class="ot-sync-msg" data-save-msg></span></p></div>';
		return h;
	}

	function readEditor(root) {
		var ed = root.querySelector('.ot-editor');
		if (!ed) return null;
		var get = function (name) { var el = ed.querySelector('[data-f="' + name + '"]'); return el ? el.value : ''; };
		var out = {
			billId: get('billId'), title: get('title'), jurisdiction: get('jurisdiction'),
			prepared_by: get('prepared_by'),
			stage: get('stage'), method: get('method'), plan: get('plan'),
			expected_change: get('expected_change'), fallback_method: get('fallback_method'),
			fallback_note: get('fallback_note'),
			verified: !!ed.querySelector('[data-f="verified"]').checked,
			officialSummary: get('officialSummary'), researchNotes: get('researchNotes'),
			sourceUrl: get('sourceUrl'), findings: [], verifications: []
		};
		ed.querySelectorAll('[data-findings] .ot-frow').forEach(function (row) {
			var g = function (name) { var el = row.querySelector('[data-ff="' + name + '"]'); return el ? el.value : ''; };
			out.findings.push({
				id: row.getAttribute('data-fid'), type: g('type'), claim: g('claim'),
				reality: g('reality'), constitutionalBasis: g('constitutionalBasis')
			});
		});
		var prevVerifs = {};
		((S.editing && S.editing.verifications) || []).forEach(function (v) { if (v.id) prevVerifs[v.id] = v; });
		var seenV = {};
		ed.querySelectorAll('[data-verifs] .ot-vrow').forEach(function (row) {
			var vid = row.getAttribute('data-vid');
			if (row.getAttribute('data-vnew') === '1') {
				var g = function (name) { var el = row.querySelector('[data-vf="' + name + '"]'); return el ? el.value : ''; };
				var verifier = g('verifier').trim();
				if (!verifier) return; // a blank new row is not an entry
				out.verifications.push({ id: vid, verifier: verifier, date: g('date'), verdict: g('verdict'), notes: g('notes'), voided: false, void_reason: '', _new: true });
				seenV[vid] = true;
			} else if (vid && prevVerifs[vid]) {
				var p = prevVerifs[vid];
				var voidBox = row.querySelector('[data-vv="voided"]');
				var reasonEl = row.querySelector('[data-vv="void_reason"]');
				out.verifications.push({
					id: p.id, verifier: p.verifier, date: p.date, verdict: p.verdict, notes: p.notes,
					voided: !!(voidBox && voidBox.checked),
					void_reason: (voidBox && voidBox.checked && reasonEl) ? reasonEl.value : (p.void_reason || '')
				});
				seenV[vid] = true;
			}
		});
		Object.keys(prevVerifs).forEach(function (vid) {
			if (!seenV[vid]) out.verifications.push(prevVerifs[vid]); // append-only: never dropped by the editor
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
		var root = btn.closest('.otdesk');
		if (!root) return;
		var act = btn.getAttribute('data-act');
		var id = btn.getAttribute('data-id') ? parseInt(btn.getAttribute('data-id'), 10) : null;

		if (act === 'tab') {
			S.tab = btn.getAttribute('data-t'); S.editing = null; render(root);
		} else if (act === 'briefs') {
			S.briefsOpen = true; S.importing = false; S.editing = null; render(root);
		} else if (act === 'briefs-close') {
			S.briefsOpen = false; render(root);
		} else if (act === 'briefs-save') {
			var out = { methods: {} };
			root.querySelectorAll('[data-bf]').forEach(function (el) {
				var parts = el.getAttribute('data-bf').split(':');
				if (!out.methods[parts[0]]) out.methods[parts[0]] = {};
				out.methods[parts[0]][parts[1]] = el.value;
			});
			var bm = root.querySelector('[data-briefs-msg]');
			if (bm) bm.textContent = 'Saving\u2026';
			api('methods', { method: 'POST', body: out }).then(function (res) {
				if (res.ok) { S.methods = res.j.methods || S.methods; S.briefsOpen = false; S.msg = 'Method briefs saved.'; render(root); }
				else if (bm) bm.textContent = 'Save failed.';
			}).catch(function () { if (bm) bm.textContent = 'Save failed \u2014 network error.'; });
		} else if (act === 'add') {
			S.editing = { stage: 'verify', method: S.tab !== 'all' ? S.tab : 'unassigned', verified: false, findings: [], prepared_by: '', verifications: [] };
			S.importing = false; S.briefsOpen = false; S.msg = '';
			render(root);
		} else if (act === 'edit') {
			var m = S.matters.filter(function (x) { return x.id === id; })[0];
			if (m) { S.editing = JSON.parse(JSON.stringify(m)); S.confirmDelete = null; S.briefsOpen = false; S.msg = ''; render(root); }
		} else if (act === 'cancel') {
			S.editing = null; S.msg = ''; render(root);
		} else if (act === 'f-add') {
			var data = readEditor(root);
			if (data) { data.findings.push({ id: uid(), type: 'other', claim: '', reality: '', constitutionalBasis: '' }); S.editing = Object.assign({}, S.editing, data); render(root); }
		} else if (act === 'f-del') {
			var d2 = readEditor(root);
			if (d2) {
				var row = btn.closest('.ot-frow');
				var fid = row.getAttribute('data-fid');
				d2.findings = d2.findings.filter(function (f) { return f.id !== fid; });
				S.editing = Object.assign({}, S.editing, d2); render(root);
			}
		} else if (act === 'v-add') {
			var vdata = readEditor(root);
			if (vdata) {
				vdata.verifications.push({ id: uid(), verifier: '', date: new Date().toISOString().slice(0, 10), verdict: 'verified', notes: '', voided: false, void_reason: '', _new: true });
				S.editing = Object.assign({}, S.editing, vdata); render(root);
			}
		} else if (act === 'v-del') {
			var vd = readEditor(root);
			if (vd) {
				var vrow = btn.closest('.ot-vrow');
				var vid2 = vrow.getAttribute('data-vid');
				vd.verifications = vd.verifications.filter(function (v) { return v.id !== vid2; });
				S.editing = Object.assign({}, S.editing, vd); render(root);
			}
		} else if (act === 'save') {
			var body = readEditor(root);
			if (!body) return;
			var msg = root.querySelector('[data-save-msg]');
			var isNew = !(S.editing && S.editing.id);
			if (!isNew) body.rev = S.editing.rev;
			if (msg) msg.textContent = 'Saving\u2026';
			api(isNew ? 'matters' : 'matters/' + S.editing.id, { method: 'POST', body: body }).then(function (res) {
				if (res.ok) {
					S.editing = null; S.msg = 'Saved.';
					load(root);
				} else if (res.status === 409) {
					S.editing = null; S.msg = 'That matter changed somewhere else \u2014 reloaded the latest version.';
					load(root);
				} else if (msg) {
					msg.textContent = (res.j && res.j.message) ? res.j.message : 'Save failed.';
				}
			}).catch(function () { if (msg) msg.textContent = 'Save failed \u2014 network error.'; });
		} else if (act === 'del') {
			S.confirmDelete = id; render(root);
		} else if (act === 'del-cancel') {
			S.confirmDelete = null; render(root);
		} else if (act === 'del-go') {
			api('matters/' + id, { method: 'DELETE' }).then(function (res) {
				S.confirmDelete = null;
				S.msg = res.ok ? 'Matter deleted (in the WordPress trash for 30 days).' : 'Delete failed.';
				load(root);
			});
		} else if (act === 'import') {
			S.importing = true; S.editing = null; S.briefsOpen = false; S.msg = ''; render(root);
		} else if (act === 'import-cancel') {
			S.importing = false; render(root);
		} else if (act === 'import-go') {
			var ta = root.querySelector('#ot-import-text');
			var im = root.querySelector('[data-import-msg]');
			var data;
			try { data = JSON.parse(ta.value.trim()); } catch (e) { if (im) im.textContent = 'That is not valid JSON.'; return; }
			if (!data || !Array.isArray(data.matters)) { if (im) im.textContent = 'Expected {"matters":[...]}.'; return; }
			if (im) im.textContent = 'Importing\u2026';
			api('matters/import', { method: 'POST', body: data }).then(function (res) {
				if (res.ok) {
					S.importing = false; S.msg = 'Imported ' + res.j.count + ' matters.';
					load(root);
				} else if (im) {
					im.textContent = (res.j && res.j.message) ? res.j.message : 'Import failed.';
				}
			}).catch(function () { if (im) im.textContent = 'Import failed \u2014 network error.'; });
		} else if (act === 'export') {
			api('matters/export').then(function (res) {
				if (res.ok) download('overturn-desk-export.json', JSON.stringify(res.j, null, 2));
			});
		}
	});

	document.querySelectorAll('.otdesk').forEach(function (root) { load(root); });
})();
