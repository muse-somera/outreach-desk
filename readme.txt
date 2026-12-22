=== Outreach Desk ===
Requires at least: 5.8
Requires PHP: 7.4
Stable tag: 1.3.1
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
