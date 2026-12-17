=== Simple Event RSVP ===
Requires at least: 6.5
Requires PHP: 8.1
Requires Plugins: the-events-calendar
Stable tag: 1.8.3
License: GPLv2 or later

RSVPs for The Events Calendar: capacity, waitlist, custom attendee fields, cancellation links, attendee admin and CSV export.

== Usage ==

1. Activate the plugin (The Events Calendar 6.0.2 or newer must be active).
2. Edit an event, open the "RSVP" box and tick "Enable RSVP for this event".
3. Set capacity (0 = unlimited), waitlist, people per RSVP, an optional RSVP window,
   extra fields and an optional organizer notification address.
4. The RSVP form appears automatically on the single event page. To place it
   yourself, add the shortcode [event_rsvp] (or [event_rsvp id="123"]) and disable
   auto insertion with: add_filter( 'serv_auto_insert', '__return_false' );

Attendees: Events → RSVP Attendees (filter, search, bulk change status, delete, Export CSV).

== Emailing attendees ==

At the bottom of Events → RSVP Attendees, "Email attendees" sends a message to the
selected groups (Going / Waitlist / Cancelled). Each attendee gets an individual email.
Messages are sent in the background (Action Scheduler if installed, otherwise WP-Cron),
so large lists don't time out; "Sent messages" shows the progress. If WP-Cron is
disabled (DISABLE_WP_CRON), make sure a real cron job calls wp-cron.php.
The message uses the same editor as the email templates (bold, colors, links, …).
Placeholders: {name} {event} {date} {people} {status} {event_link} {cancel_link}
"Send test to me" sends a sample to your own address first. Tick "Also close RSVPs"
when the event is cancelled. Sent messages are logged per event (date, subject, groups,
count, sender).

== Email confirmation ==

By default a new registration only counts after the person clicks the link in a
"Please confirm your registration" email and then "Confirm registration" on the event
page. Until then it takes no spot and is not listed; it is discarded after 24 hours.
The form always shows the same "check your inbox" message, so it does not reveal who is
registered. Turn this off under Events → RSVP Settings, or with the
serv_require_confirmation filter. Users who can manage events skip the confirmation.

== Permissions ==

Events → RSVP Settings needs manage_options (filter: serv_settings_capability).
An event's attendee list, export and "Email attendees" need edit_tribe_events
(filter: serv_capability) plus permission to edit that event.

== Attendee emails ==

Registration is a plain sign-up (no "can't go" option). Every confirmation email contains:
* a "Cancel your registration" link. It opens a confirmation box on the event page;
  the attendee clicks "Yes, cancel my registration" to confirm. (A second click is
  deliberate: mail security scanners open links automatically.)

Cancelling marks the registration as "Cancelled" (it stays visible in the admin list),
frees the spots and moves waitlisted people up automatically; they get an email.
Someone who cancelled can register again with the same email address.

== Email templates ==

Events → RSVP Settings: edit subject and text of every automatic email (confirmation,
waitlist, moved up, cancelled, already registered, organizer notification), with
placeholders such as {name}, {event}, {date}, {people}, {details},
{cancel_link}. The text is edited in the WordPress editor:
bold, italic, underline, colors, headings, lists, quotes, alignment and links. To link
to a placeholder, enter it as the link address (e.g. {cancel_link}). Images, tables and
scripts are removed; bare URLs become links. Templates saved with earlier versions
(plain text) keep working unchanged. "Reset to the default text" restores the built-in text, which follows
the site language. "Save and send test to me" sends a sample to your own address.

Sender: under Events → RSVP Settings → Sender you can set the sender name and email
address of all RSVP emails (only these; other WordPress emails are not changed). Empty
fields keep the WordPress default. Use an address on your own domain, or the emails may
land in spam. SMTP plugins that force their own sender still win.

== Hooks ==

* serv_auto_insert (bool)       – auto-append form to single event pages
* serv_capability (string)      – capability for the admin screen, default edit_tribe_events
* serv_csv_delimiter (string)   – default ','; use ';' for German-locale Excel
* serv_mail (array)             – filter to, subject, body (HTML), text (plain-text
                                  version), headers of every email
* serv_html_mail (bool)         – default true; false sends plain-text emails as before
* serv_mail_accent_color (string) – color of the top bar and links, default #2271b1

== Notes ==

* Page caching: supported, no configuration needed (see below).
* Emails go through wp_mail(); use an SMTP plugin for reliable delivery.
* GDPR: integrates with Tools → Export/Erase Personal Data and adds privacy policy text.
* Uninstall (deleting the plugin) removes the attendee table and settings, unless
  SERV_KEEP_DATA is defined as true in wp-config.php.

== Languages ==

English (default) and German are included: languages/ has de_DE, de_AT and de_CH
(Swiss spelling: ss instead of ß). The German uses the formal "Sie".
The plugin follows the site language (Settings → General → Site Language). Admin
screens follow each user's own profile language; emails to attendees and organizers
are always sent in the site language.
To change wording or add a language, open languages/simple-event-rsvp.pot in Poedit
or use the Loco Translate plugin. Files placed in wp-content/languages/plugins/
override the bundled ones and survive plugin updates.
With a German site language the CSV export uses ";" so Excel opens it directly.

== Page caching ==

Works with WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest Cache,
Cache Enabler and similar, and with CDNs:
* Event pages can stay cached. A small script (assets/rsvp.js) loads the current form
  from GET /wp-json/serv/v1/form/{event_id}: live spot count, open/full state and a
  fresh form token. The REST response is sent with no-store headers.
* If the visitor has already started typing, only the token is refreshed.
* Personal pages (links from attendee emails, the page after submitting) are never
  cached: DONOTCACHEPAGE, LiteSpeed no-cache and no-store headers are sent.
* Without JavaScript the cached form still works while its token is valid (12–24 h).
* If WP Rocket "Delay JavaScript execution" is on, the refresh runs at the first
  interaction; you can add "simple-event-rsvp/assets/rsvp.js" to its exclusions.
* Disable the live refresh with: add_filter( 'serv_live_refresh', '__return_false' );

== Spam protection ==

* Hidden honeypot field and a time-limited form token.
* One registration per email address per event.
* Limit per IP address (Events → RSVP Settings → Spam protection): default 5 attempts
  in 10 minutes; 0 turns it off. IPv6 is counted per /64 network. Users who can manage
  events are never limited. Only a hash of the address is kept, for the time window.
* Behind Cloudflare, a load balancer or reverse proxy, tick "Reverse proxy / CDN" —
  otherwise all visitors share the proxy's address and hit the limit together. The
  settings page shows which address is detected for you.

== Changelog ==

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
