=== Simple Event RSVP ===
Contributors: flynn1973
Tags: rsvp, events, registration, waitlist, the events calendar
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.9.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

RSVPs for The Events Calendar: capacity, waitlist, extra attendee fields, email confirmation, cancel links, attendee list and CSV export.

== Description ==

Simple Event RSVP adds a registration form to the events of [The Events Calendar](https://wordpress.org/plugins/the-events-calendar/). It is for free events and events paid on site: no tickets, no checkout, no account needed for attendees.

= Features =

* Capacity per event, with an optional waitlist. When someone cancels, people move up from the waitlist automatically, strictly first come, first served, and get an email.
* Several people per registration (you set the maximum).
* Extra attendee fields per event: text, long text, checkbox, dropdown, and info lines.
* Email confirmation (double opt-in): a registration only counts once the attendee clicks the link in the confirmation email.
* Every confirmation email contains a personal link to cancel the registration.
* Optional registration window, closing hours before the event, and a price per person shown on the event page.
* Attendee list in the dashboard: filter, search, change status, delete, export as CSV.
* Check-in at the door: a "Check in" button for each attendee, usable on a phone, and a printable check-in list.
* "Email attendees": send a message to everyone going, waiting or cancelled, for example when an event is cancelled. Sent in the background, so large lists don't time out.
* Notification to the event's organizer on every new, changed or cancelled registration.
* Editable email templates with formatting (bold, italic, colors, links), and your own sender name and address.
* Spam protection: honeypot, form token, one registration per address and event, limit per IP address.
* Works with page caching plugins and CDNs.
* Privacy: integrates with the WordPress personal data export and erasure tools and adds text to the privacy policy guide.
* English and German (Germany, Austria, Switzerland).

= Requirements =

[The Events Calendar](https://wordpress.org/plugins/the-events-calendar/) 6.0.2 or newer must be installed and active.

= Email templates =

RSVP → Settings: edit the subject and text of every automatic email (confirm your address, registration confirmed, waitlist, moved up, cancelled, already registered, organizer notification). The text is edited in the WordPress editor: bold, italic, underline, colors, headings, lists, quotes, alignment and links. Placeholders such as {name}, {event}, {date}, {people}, {price}, {details} and {cancel_link} are filled in for each attendee; to link to a placeholder, enter it as the link address, for example {cancel_link}. Images, tables and scripts are removed; bare web addresses become links. "Reset to the default text" restores the built-in text, which follows the site language. "Save and send test to me" sends a sample to your own address.

Emails are sent as HTML in a simple card layout with the site name, with a plain-text version for mail apps that don't show HTML. Under Sender you can set the sender name and email address of all RSVP emails (other WordPress emails are not changed).

= Emailing attendees =

At the bottom of RSVP → Attendees, "Email attendees" sends a message to the selected groups (Going / Waitlist / Cancelled). Each attendee gets their own email; addresses are never shown to other attendees. Messages are sent in the background (Action Scheduler if installed, otherwise WP-Cron), and "Sent messages" shows the progress. Tick "Also close RSVPs" when the event is cancelled.

= Check-in at the door =

Open RSVP → Attendees on a phone or tablet, pick the event, search for the name and tap "Check in" (it shows how many people the registration is for). "Undo" reverses a mistake. The line above the list shows how many people are checked in, the "Checked in" filter lists them, and several registrations can be checked in at once with the bulk actions. Only people who are going can be checked in; moving someone to the waitlist or cancelling removes the check-in.

"Print check-in list" opens a list of everyone going, sorted by name, with the number of people, the extra details and a box to tick: for helpers without a login, or in case the Wi-Fi fails. People already checked in are ticked. Helpers at the door who use the button need a login that may edit the event (see "Who can see the attendee list?" below).

= Email confirmation =

By default a new registration only counts after the person clicks the link in a "Please confirm your registration" email and then "Confirm registration" on the event page. Until then it takes no spot and is not listed; it is discarded after 24 hours. The form always shows the same "check your inbox" message, so it does not reveal who is registered. Users who can manage events skip the confirmation. Turn this off under RSVP → Settings.

= Cancelling =

Registration is a plain sign-up. The cancel link in every confirmation email opens a confirmation box on the event page; the attendee clicks "Yes, cancel my registration" to confirm. (The second click is deliberate: mail security scanners open links automatically.) Cancelling marks the registration as "Cancelled" (it stays visible in the attendee list), frees the spots and moves waitlisted people up. Someone who cancelled can register again with the same email address.

= Spam protection =

* Hidden honeypot field and a time-limited form token.
* One registration per email address per event.
* Limit per IP address (RSVP → Settings → Spam protection): by default 5 attempts in 10 minutes; 0 turns it off. IPv6 is counted per /64 network. Users who can manage events are never limited. Only a hash of the address is kept, and only for the time window.

= Privacy =

The plugin stores what attendees enter in the form (name, email address, number of people, answers to extra fields) in its own database table, together with the registration status and dates, including the check-in time if guests are checked in at the door. Registrations that are not confirmed yet are kept for at most 24 hours. It is used only to manage the registration and to send the emails described above. The plugin sends no data to external services. Registrations can be exported and erased with Tools → Export Personal Data and Tools → Erase Personal Data; a suggested text for your privacy policy is added to Settings → Privacy.

= Languages =

English (default) and German are included (de_DE, de_AT and de_CH, formal "Sie"). The plugin follows the site language; admin screens follow each user's profile language, and emails to attendees and organizers are always sent in the site language. With a German site language the CSV export uses ";" so Excel opens it directly.

= For developers =

* `[event_rsvp]` or `[event_rsvp id="123"]` shortcode to place the form yourself.
* `serv_auto_insert` (bool): add the form to single event pages automatically, default true.
* `serv_capability` (string): capability for the attendee screen, default edit_tribe_events.
* `serv_settings_capability` (string): capability for RSVP Settings, default manage_options.
* `serv_csv_delimiter` (string): default ","; ";" with a German site language.
* `serv_mail` (array): to, subject, body (HTML), text (plain-text version) and headers of every email.
* `serv_html_mail` (bool): default true; false sends plain-text emails.
* `serv_mail_accent_color` (string): color of the top bar and links, default #2271b1.
* `serv_show_price` (bool), `serv_live_refresh` (bool), `serv_require_confirmation` (bool), `serv_clean_url` (bool), `serv_lock_method` (string), `serv_admin_events_limit` (int).

Development happens on [GitHub](https://github.com/flynn1973/simple-event-rsvp).

== Installation ==

1. Install and activate The Events Calendar (6.0.2 or newer).
2. Install Simple Event RSVP from Plugins → Add New, or upload the zip under Plugins → Add New → Upload Plugin, and activate it.
3. Edit an event, open the "RSVP" box and tick "Enable RSVP for this event".
4. Set the capacity (0 = unlimited), waitlist, people per registration, an optional registration window, extra fields and an optional organizer notification address.
5. The form appears on the event page. Registrations are listed under RSVP → Attendees; settings and email templates are under RSVP → Settings.

== Frequently Asked Questions ==

= Does it work with page caching? =

Yes, no configuration needed. Works with WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest Cache, Cache Enabler and similar, and with CDNs. Event pages can stay cached: a small script loads the current form (live spot count, open/full state, fresh form token) from the site's REST API, which is never cached. Personal pages (links from attendee emails) are never cached. Without JavaScript the cached form still works while its token is valid (12–24 hours). If WP Rocket's "Delay JavaScript execution" is on, the refresh runs at the first interaction; you can add simple-event-rsvp/assets/rsvp.js to its exclusions.

= Emails don't arrive or land in spam =

Emails are sent with the standard WordPress mail function. For reliable delivery use an SMTP plugin, and set a sender address on your own domain under RSVP → Settings → Sender. SMTP plugins that force their own sender always win.

= My site is behind Cloudflare or a reverse proxy =

Tick "Reverse proxy / CDN" under RSVP → Settings → Spam protection; otherwise all visitors share the proxy's address and hit the limit per IP address together. The settings page shows which address is detected for you. Only turn it on if it is true: otherwise visitors could fake their address.

= Who can see the attendee list? =

An event's attendee list, CSV export and "Email attendees" need the edit_tribe_events capability plus permission to edit that event. RSVP Settings need manage_options. Both can be changed with filters (see For developers).

= Can I put the form somewhere else on the page? =

Use the shortcode `[event_rsvp]` (or `[event_rsvp id="123"]`) and turn off the automatic form with `add_filter( 'serv_auto_insert', '__return_false' );`.

= Does it need WP-Cron? =

"Email attendees" messages are sent in the background with Action Scheduler (if installed) or WP-Cron. If WP-Cron is disabled (DISABLE_WP_CRON), make sure a real cron job calls wp-cron.php.

= What happens to the data when I delete the plugin? =

Deleting the plugin removes the attendee table and all settings. To keep them, define SERV_KEEP_DATA as true in wp-config.php before deleting.

== Changelog ==

= 1.9.0 =
* New: check-in at the door. RSVP → Attendees has a "Check in" button for everyone who
  is going (also on a phone), with the number of people, "Undo", a "Checked in" filter,
  bulk actions and a "Checked in" count. Moving someone off "Going" removes the check-in.
* New: "Print check-in list": everyone going, A–Z, with the number of people, the extra
  details and a box to tick.
* The CSV export and the personal data export include the check-in time; the privacy
  policy text mentions it.
* Database: new column for the check-in time (DB version 3), added automatically.

= 1.8.5 =
* Changed: the plugin has its own "RSVP" menu in the admin sidebar, with Attendees and
  Settings. They were under the Events menu before; old links and bookmarks are
  redirected to the new place.
* New: the RSVP Settings page links to the WordPress privacy tools: privacy settings,
  the privacy policy guide with the suggested text for this plugin, and the personal
  data export and erasure tools.

= 1.8.4 =
* Prepared for the WordPress.org plugin directory: readme in the directory format
  (description, installation, FAQ, privacy), plugin and author links.
* Changed: code adjusted to pass the WordPress.org Plugin Check (no heredoc in the email
  layout, one more prepared query). Emails look exactly the same.
* Development: the WordPress.org Plugin Check runs in CI on the plugin as it ships.

= 1.8.3 =
* New: formatted emails. The email templates and "Email attendees" are edited in the
  WordPress editor: bold, italic, underline, colors, headings, lists, quotes, alignment
  and links. To link to a placeholder, enter it as the link address (e.g. {cancel_link}).
  Images, tables and scripts are removed. Templates saved as plain text keep working
  unchanged; the plain-text version of each email is built from the formatted one.
* New: sender name and email address for RSVP emails (RSVP Settings → Sender). Only
  this plugin's emails use it; empty fields keep the WordPress default. SMTP plugins
  that force their own sender still win.
* Changed: the serv_mail filter gets HTML from the editor; placeholder values in it are
  HTML-escaped.

= 1.8.2 =
* Fixed: with The Events Calendar before 6.17 on a block theme (such as WordPress 7.2's
  default theme), events made in the classic editor showed no RSVP form and no price.
  Block-editor events were not affected.
* New: requires The Events Calendar 6.0.2 or newer. With an older version the plugin
  can't be activated; if TEC is downgraded later, the plugin stays off and shows a notice.
* Development: the compatibility check also runs against the oldest supported TEC.

= 1.8.1 =
* New: info lines in the extra attendee fields. A line like
  "Please bring your own cup. | info" shows that text at that place in the RSVP form,
  with no input. Plain text only; nothing is stored or exported.

= 1.8.0 =
* New: emails are sent as HTML: a simple card layout with the site name, paragraphs and
  clickable links, plus a plain-text version for mail apps that don't show HTML. The
  templates are still edited as plain text. Filters: serv_html_mail (false = plain-text
  emails as before) and serv_mail_accent_color.
* Changed: the serv_mail filter gets the HTML in "body" and the plain text in the new
  "text" key. Code that changed "body" now receives HTML.

= 1.7.0 =
* New: price per event, in the RSVP box (per person). The currency is set once under
  RSVP Settings (default €). Events without a price, or with a price of 0, show as
  "free" ("kostenlos"). The price appears after the event details, above the form
  (filter: serv_show_price). New email placeholder {price}.
* New: "Close registration X hours before the event starts" in the RSVP box.
* Changed: the RSVP window takes the time in 24-hour format (HH:MM), whatever the
  browser's language. A date without a time opens at 00:00 and closes at 23:59.
  Existing windows are kept.
* Removed: the attendee page for viewing and changing a registration. The secret link
  in the emails only opens the "cancel your registration" box now, which no longer
  shows the attendee's name. To register again after cancelling, use the normal form.
  {manage_link} is no longer offered; in customised email templates it now gives the
  event page, so remove it there. Links in emails sent earlier open the plain event page.
* New: logged-in event managers see a note above the form that their registrations
  skip the email confirmation.

= 1.6.1 =
* Fixed: the RSVP form did not appear on events created with the block editor. The Events
  Calendar renders those with its own template, outside the WordPress loop; the form is
  now added after TEC's event content block. Found by the new weekly compatibility check.
* Development: weekly compatibility check against the latest The Events Calendar
  (see README.md).

= 1.6.0 =
* Changed: "Move to waitlist" in the attendee list puts the person at the back of the
  queue and gives their seats to the next people waiting. (Database update: the waitlist
  is now ordered by when someone joined it.)
* New: one-time notice for sites updating from 1.4 that email confirmation is now on.
* New: when fewer spots are left than a group may have, the form says that larger groups
  join the waitlist (or, without a waitlist, offers only the group sizes that still fit).
* New: works where MySQL named locks (GET_LOCK) are unavailable, e.g. some Galera
  clusters, by falling back to a lock row in the options table (filter: serv_lock_method).
* Fixed: re-registering through a manage link is no longer possible while RSVP is
  switched off for the event.
* Fixed: [event_rsvp id="…"] shows no form for events that are not published.
* Fixed: two extra fields with the same label no longer overwrite each other's answers.
* Fixed: GDPR erasure deletes registrations under the event lock.
* Fixed: uninstalling on multisite removes the data of every site.
* Fixed: the attendee screen can show events beyond the newest 500 when opened by link
  (filter: serv_admin_events_limit).
* Development: unit and database tests (php tests/run.php), PHPStan, PHPCS and GitHub
  Actions CI.

= 1.5.0 =
* New: email confirmation (double opt-in). A registration only takes a spot once the
  link in the confirmation email is used; unconfirmed ones are discarded after 24 hours.
  The form no longer reveals whether an address is already registered. On by default;
  see Events → RSVP Settings.
* New: "Email attendees" messages are sent in the background, with progress shown under
  "Sent messages", so large lists no longer time out or get sent twice.
* Changed: the waitlist is strictly first come, first served. A group waiting for seats
  is no longer overtaken by smaller groups, and new sign-ups join the waitlist while
  anyone is waiting.
* Changed: "People per RSVP" can no longer exceed the capacity. Groups larger than the
  capacity (e.g. after it was lowered) no longer block the waitlist.
* Security: RSVP Settings need manage_options. Attendee lists, export and "Email
  attendees" need permission to edit that particular event.
* Privacy: personal pages send no referrer and remove the personal link from the
  address bar after loading (filter: serv_clean_url).

== Upgrade Notice ==

= 1.9.0 =
Check-in at the door and a printable check-in list. Adds one column to the attendee table automatically; existing registrations are kept.

= 1.8.5 =
Attendees and Settings move from the Events menu to their own RSVP menu. No database changes.

= 1.8.4 =
Readme and plugin information for the WordPress.org directory. No database changes.

= 1.8.3 =
Formatted email templates and your own sender name and address. No database changes; templates saved earlier keep working.
