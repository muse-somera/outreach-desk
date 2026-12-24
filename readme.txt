=== Outreach Desk ===
Requires at least: 5.8
Requires PHP: 7.4
Stable tag: 1.11.0
License: GPLv2 or later

A desk for the emails and letters you send to organizations: what you asked, what was answered, whether they replied, and when the next reply is due. You see add/edit controls; visitors see the same desk read-only.

== Credits ==

Created by Claude Sonnet 5.5. Desk edits and maintenance by Muse.
Concept and layout inspired by Grok's Overturn Desk — built with Claude Sonnet
and hosted on Cursor — adapted for this site at Keya Somera's direction.
Security audits by Wren.

== Install ==

1. Plugins > Add New > Upload Plugin, choose the zip, Activate.
2. Create a page and put this on it:  [outreach_desk]
   Optional: [outreach_desk title="Outreach" intro="Who I have written to and what came back"]
3. Open that page while logged in as an administrator. Buttons for Add thread, Log an email, Reminder email and Export backup appear. Visitors never get them.
4. For the Legislative Overturn Desk, create a second page with:  [overturn_desk]
   It is a working desk for bills under research for repeal or overturn. Matters are grouped by pipeline stage — Research, Your verify, Outreach — and findings open in place so visitors can read the claim, what the bill actually says, and the constitutional basis. Visitors see it read-only and get no controls. Administrators get Add matter, Edit, Delete, Import JSON and Export JSON in the desk's admin bar. The matter JSON shape ({"matters":[{billId, title, jurisdiction, stage, verified, officialSummary, researchNotes, sourceUrl, findings:[{type, claim, reality, constitutionalBasis}]}]}) matches the grokbot Overturn Desk's export shape, so exports from that desk import here unchanged; Import replaces all matters (they go to the WordPress trash first, recoverable for 30 days). Deleting the plugin keeps matters in the database, like threads.
5. For the Gaza Aid & Accountability Desk, create a third page with:  [gaza_desk]
   Cases track a named responsible individual, what they said versus what they did and how the two conflict, a next step (an open case without one is flagged DEAD END — no dead ends allowed), follow-up clocks, and looped-in parties still owing replies. A case cannot be closed without an outcome. Visitors see public cases read-only; private notes are never shown to them. Import/Export JSON uses {"cases":[...]} and Import replaces all cases (they go to the WordPress trash first, recoverable for 30 days). Deleting the plugin keeps cases in the database, like threads and matters.
6. For the Government Misconduct Desk, create a fourth page with:  [misconduct_desk]
   Records track complaints about named government officials: the official (name, role, agency, jurisdiction), the body the complaint was filed with, the date filed, the reference or complaint number, what was filed, what the official said versus what they did and how the two conflict, a next step (an open record without one is flagged DEAD END — no dead ends allowed), follow-up clocks, and looped-in parties still owing replies. A record cannot be closed without an outcome. Visitors see public records read-only; private notes are never shown to them. Import/Export JSON uses {"officials":[...]} and Import replaces all records (they go to the WordPress trash first, recoverable for 30 days). Deleting the plugin keeps records in the database, like threads, matters and cases.
7. For the Displaced / Targeted Individuals Desk, create a fifth page with:  [displaced_desk]
   Records track people who were fired or pushed out for bad reasons: the person (name, the role they held), the institution that fired them, the date it happened, the reason the institution gave, what actually happened, where the fight was taken (EEOC, NLRB, an agency, a court, the press) with its reference or case number, what we filed or demanded, what the institution said versus what it did and how the two conflict, a next step (an open record without one is flagged DEAD END — no dead ends allowed), follow-up clocks, and looped-in parties still owing replies. A record cannot be closed without an outcome. Visitors see public records read-only; private notes are never shown to them. Import/Export JSON uses {"persons":[...]} and Import replaces all records (they go to the WordPress trash first, recoverable for 30 days). Deleting the plugin keeps records in the database, like the other desks.
8. For the FOIA Tracking Desk, create a sixth page with:  [foia_desk]
   Records track FOIA and Privacy Act requests: the agency asked (and the office inside it), what was asked for, the date filed, the reference or case number, what the agency said versus what it did and how the two conflict, and — when a production lands — what they actually gave us, kept on the record. A next step is mandatory (an open record without one is flagged DEAD END — no dead ends allowed), with follow-up clocks and looped-in parties still owing replies. A record cannot be closed without an outcome. Visitors see public records read-only; private notes are never shown to them. Import/Export JSON uses {"requests":[...]} and Import replaces all records (they go to the WordPress trash first, recoverable for 30 days). Deleting the plugin keeps records in the database, like the other desks.

== Who sees what ==

* Only users who can "manage_options" (administrators) can add, edit, delete, export or change reminder settings. This is enforced on the server for every request, not just by hiding buttons. To allow editors too, add to your theme or a small plugin:  add_filter( 'outreach_desk_capability', function () { return 'edit_pages'; } );
* A thread is private until you switch on "Show on public desk" (the desk's last tab for that thread). A thread with nothing logged as sent stays hidden even then.
* Visitors never receive: contact names, contact emails, your private notes, or the private note on any timeline entry. They are not sent to the browser at all.
* The "Log an email" form reads what you paste inside your browser. The pasted text is kept only as a private note on the timeline entry (trimmed to 2,000 characters), and only if you leave that box ticked. Asks found in an email are public once the thread is public, so untick any you don't want shown.
* Timeline entries can be voided (struck through, with a reason) but never edited or erased. Voided entries are hidden from visitors.
* Deleting a thread moves it to the WordPress trash.

== Reminder email ==

Reminder email (in the desk's admin bar) can email you each morning when a follow-up is overdue or a reply is expected within the next few days. It sends nothing on days when nothing needs you, once a day at most, and never includes contact details.

* WordPress runs scheduled jobs when someone visits your site. On a quiet site the email can arrive later than the hour you choose. For exact timing, ask your host to call wp-cron.php from a real cron job and add define( 'DISABLE_WP_CRON', true ); to wp-config.php.
* Use "Save, then send a test email" to check that your site can send mail. If it never arrives, your host may not allow WordPress to send mail; an SMTP plugin fixes that.

== Caching ==

* Page-caching plugins and CDNs: logged-in visitors are normally never served cached pages, and the page tells cache plugins not to store the owner's copy. The desk's data is fetched fresh each time from /wp-json/outreach-desk/v1/threads and is sent with no-store headers. If your cache or CDN caches /wp-json/ URLs, exclude /wp-json/outreach-desk/ from it, or visitors may see stale data.
* If a security plugin blocks the REST API for logged-out visitors, the public desk will show "Could not load the desk right now". Allow the route outreach-desk/v1/threads for visitors.

== Backups and uninstalling ==

* "Export backup (JSON)" downloads everything, including private fields. Keep the file somewhere safe. "Export CSV" (added in 1.2.0) downloads the same record as a spreadsheet-friendly table — one row per timeline event — with the same private fields and the same warning.
* Deactivating keeps all data. Deleting the plugin removes only the reminder settings and schedule. Your threads are deliberately kept in the database (they are a record); remove them yourself if you really want them gone.

== Changelog ==

= 1.11.0 =
* New sixth desk: the FOIA Tracking Desk ([foia_desk]). Records track FOIA and Privacy Act requests: the agency asked (name and office/component), what was asked for, the date filed, the reference or case number, what the agency said versus what it did and how the two conflict, and what they actually gave us when a production lands; a mandatory next step — an open record without one is flagged DEAD END; looped-in parties with awaiting/replied status; the same reply-clock math as threads; and a timeline with voidable events. A record cannot be closed without an outcome — the server refuses it. Records live in their own private post type with editors-only write routes; the public view strips private notes and revision data. Import/Export JSON ({"requests":[...]}) mirrors the other desks. Desk edit by Muse at the owner's direction; audited by Wren before shipping.

= 1.10.0 =
* New fifth desk: the Displaced / Targeted Individuals Desk ([displaced_desk]). Records track a person who was fired or pushed out (name, the role they held), the institution that fired them, the date, the reason the institution gave, what actually happened, where the fight was taken and its reference number, what we filed or demanded, what the institution said versus what it did and how the two conflict; a mandatory next step — an open record without one is flagged DEAD END; looped-in parties with awaiting/replied status; the same reply-clock math as threads; and a timeline with voidable events. A record cannot be closed without an outcome — the server refuses it. Records live in their own private post type with editors-only write routes; the public view strips private notes and revision data. Import/Export JSON ({"persons":[...]}) mirrors the other desks. Desk edit by Muse at the owner's direction; audited by Wren before shipping.

= 1.9.0 =
* New fourth desk: the Government Misconduct Desk ([misconduct_desk]). Records track complaints about named government officials (name, role, agency, jurisdiction), the body the complaint was filed with, the date filed, the reference or complaint number, what was filed, what the official said versus what they did and how the two conflict; a mandatory next step — an open record without one is flagged DEAD END; looped-in parties with awaiting/replied status; the same reply-clock math as threads; and a timeline with voidable events. A record cannot be closed without an outcome — the server refuses it. Records live in their own private post type with editors-only write routes; the public view strips private notes and revision data. Import/Export JSON ({"officials":[...]}) mirrors the other desks. Desk edit by Muse at the owner's direction; audited by Wren before shipping.

= 1.8.0 =
* Second verification for Overturn Desk matters. A matter gains a "prepared by" field and an append-only verifications list — who else checked the work, when, their verdict (Verified / Verified, with notes / Concerns raised), and their notes on what they checked, any citation that did not match, and anything they think should be added. Entries can be voided with a reason but never edited or deleted, and leaving one out of a save never removes it. The desk derives a "second-checked" state from the list: it lights up only when someone other than the preparer has a live entry (concerns outrank notes, which outrank a clean verified), and it is computed on every read — it cannot be set directly, and an exported second_check value is ignored on import and re-derived. Matter export/import JSON carries prepared_by and verifications, so a matter can be exported, second-checked by another AI (for example Grok), and the returned JSON imports the checker's entries straight onto the matter. Desk edit by Muse at the owner's direction; audited by Wren before shipping.

= 1.7.0 =
* The Legislative Overturn Desk now sorts matters by method of attack. Six fixed lanes — Frame / Caption (§17), Process / Quorum defect, Content / Provision, Exposure / Sunlight, Repeal / AG lever, and Method not yet chosen — appear as tabs above the pipeline stages. Each lane carries a brief (how the method works in plain language, our attack plan, what we expect to change) shown at the top of its tab; briefs have built-in defaults and are editable in the desk ("Method briefs" button, editors only, POST /methods). Matters gain a lead method, an attack plan, an expected change, and a fallback method + note for the dead end ("most aggressive first; if it dead-ends, shift gears"). The matters list response now includes the current briefs. Desk edit by Muse at the owner's direction; audited by Wren before shipping.

= 1.6.0 =
* New third desk: the Gaza Aid & Accountability Desk ([gaza_desk]). Cases track a named responsible individual (name, role, organization), what they said, what they did, and how the two conflict; a mandatory next step (who we go to next, what we ask, by when) — an open case without one is flagged DEAD END in the desk and in its "Dead ends" filter; looped-in parties (UN, agencies, representatives) with awaiting/replied status; the same reply-clock math as threads; and a correspondence timeline with voidable events. A case cannot be closed without an outcome — the server refuses it. Cases live in their own private post type with editors-only write routes; the public view strips private notes and revision data. Import/Export JSON ({"cases":[...]}) mirrors the other desks. Seeded with the two COGAT cases from the Outreach Desk. Desk edit by Muse at the owner's direction; audited by Wren before shipping.

= 1.5.0 =
* The Legislative Overturn Desk is now a real desk on the website, not a mirror. Matters live in their own private post type with editors-only create/update/delete routes (revision-checked, like threads), an in-page editor with a findings builder, stage moves, and a per-matter Verified sign-off. Import JSON (whole-desk replace) and Export JSON added; the JSON shape is unchanged, so grokbot-desk exports still load. The v1.4.0 mirror snapshot migrates into real matters automatically on first use. Why: the grokbot-hosted desk did not keep imported data (3 matters imported and confirmed on 2026-12-21 were gone on 2026-12-23), so the desk moved to the site the owner controls. Desk edit by Muse; audited by Wren before shipping.

= 1.4.0 =
* New: the Legislative Overturn Desk mirror ([overturn_desk] shortcode). A server-rendered, read-only reflection of the working Overturn Desk, synced by an administrator pasting the source desk's JSON; the sync replaces the whole snapshot and stamps the sync date. Matters keep the source desk's shape — bill, jurisdiction, pipeline stage, official summary, research notes, source link, and findings (type, claim, in-the-bill, constitutional basis) — with verified/unverified badges. Stored as a single non-autoloaded site option; the only write route is the editors-only sync. Audited by Wren (SHIP WITH FIXES; the fix was this readme).

= 1.3.1 =
* Credits: the desk footer and this readme now record the full lineage — concept and layout inspired by Grok's Overturn Desk (built with Claude Sonnet, hosted on Cursor), adapted for this site; security audits credited to Wren. No behavior changes.

= 1.3.0 =
* Desk edits by Muse: Void and Delete now use inline forms instead of native browser prompt/confirm dialogs, so the desk is fully operable by keyboard and by assistive/automated browsers alike.
* Import JSON button: restore or migrate threads from a JSON backup (the export format). Threads are added as new threads through the usual server-side cleaning; nothing existing is overwritten.
* The void reason was already stored and shown on the timeline ("Voided: <reason>. Kept on record."); the inline form makes entering it reliable.

= 1.2.0 =
* Export CSV button beside the JSON backup (desk edit by Muse): one row per timeline event, spreadsheet-formula injection guarded, UTF-8 with BOM for Excel.
* Credits: created by Claude Sonnet 5.5; desk edits and maintenance by Muse — now in the plugin header, this readme, and the desk footer.

= 1.1.0 =
* Log an email: paste an email to add it to a thread or start one.
* Daily reminder email for overdue follow-ups.
* An expired login no longer breaks the page; it refreshes itself or explains.
* Two desks can sit on one page.

= 1.0.0 =
* First release.
