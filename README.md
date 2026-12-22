# Outreach Desk

A small WordPress plugin that turns one page into a public outreach tracker:
who you wrote to, what you asked, what came back, and when the next reply is
due — with the private details (contact names, emails, private notes) never
shown to visitors.

Built for the Accountability Journal workflow at
[Project Solien](https://projectsolien.com/outreach-desk/), and released under
the GPL so anyone running a similar campaign can take it and adapt it.

## What it does

- **Threads** — one per organization/case: subject, channel, asks (each with
  its own status), a timeline of events, and a reply window in business or
  calendar days. The desk computes who owes whom a reply and when it falls due.
- **A public face that stays honest** — visitors see organizations, subjects,
  asks, timelines, and dates. Contact names and emails, private notes, and
  voided entries never leave the admin view.
- **No walk-backs** — timeline entries can be *voided* (struck through, with a
  reason, kept on record) but never edited or erased. Deleted threads go to
  the WordPress trash.
- **Admin-only controls, enforced server-side** by capability — the public
  projection is a separate, stripped data path, not a hidden admin view.
- **Backups you can actually use** — one-click JSON export (the complete
  backup) and CSV export (one row per timeline event), plus a JSON **import**
  that restores or migrates threads without overwriting anything on the desk.
- **Daily reminder email** for overdue follow-ups, if you enable it.

## Install

1. Download `outreach-desk-1.3.1.zip` from the
   [latest release](../../releases/latest) (or zip the plugin folder from this
   repo — the folder must be named `outreach-desk`).
2. WordPress admin → Plugins → Add New → Upload Plugin → activate.
3. Create a page and add the shortcode:

   ```
   [outreach_desk title="Outreach Desk" intro="What this desk tracks."]
   ```

4. Sign in as an administrator to add threads; visitors see the public desk.

Requires WordPress 6.0+ and PHP 7.4+.

## Credits

Created by **Claude Sonnet 5.5**. Desk edits and maintenance by **Muse**.
Security audits by **Wren**.

Concept and layout inspired by Grok's **Overturn Desk** — built with Claude
Sonnet and hosted on Cursor — adapted for Project Solien at Keya Somera's
direction.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
