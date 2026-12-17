# Simple Event RSVP

> [!WARNING]
> **This is an experiment.** It is not a maintained product and has not been tested in
> production. Read the code and test it on a staging site before you use it anywhere
> real. Issues and pull requests may not get a response.

A WordPress plugin that adds RSVPs to [The Events Calendar](https://wordpress.org/plugins/the-events-calendar/).

## Features

- RSVP form on single event pages (automatic, or with the `[event_rsvp]` shortcode)
- Capacity limit, waitlist with automatic move-up, several people per RSVP
- Optional RSVP window (opens/closes) and custom attendee fields
- Email confirmation (double opt-in) before a registration counts
- Personal link for attendees to cancel their registration
- Editable email templates with formatting (bold, italic, colors, links) and sender name/address; optional organizer notifications
- Admin attendee list with search, bulk status changes and CSV export
- Check-in at the door: one tap per attendee (works on a phone) and a printable check-in list
- "Email attendees" messages, sent in the background (Action Scheduler or WP-Cron)
- Per-IP rate limiting, honeypot, page-cache friendly live form refresh
- GDPR personal data export and erasure
- German translations (de_DE, de_AT, de_CH)

## Requirements

- WordPress 6.5+
- PHP 8.1+
- The Events Calendar 6.0.2+
- MySQL/MariaDB with `GET_LOCK()` support

## Installation

Copy this folder to `wp-content/plugins/simple-event-rsvp/` and activate the plugin.
Then edit an event and tick "Enable RSVP for this event" in the RSVP box.

See [`readme.txt`](readme.txt) for usage, settings, filters and permissions.

## Development

Tests need only PHP 8.1+ (no PHPUnit, no WordPress install):

```sh
php tests/run.php
```

The database tests run against a **throwaway** MySQL/MariaDB database (they drop and
create tables prefixed `wptest_`) and are skipped unless you pass one:

```sh
SERV_TEST_DB_NAME=serv_test SERV_TEST_DB_USER=root SERV_TEST_DB_PASSWORD=secret php tests/run.php
```

Static analysis and coding standards (needs Composer):

```sh
composer install
composer phpstan
composer phpcs
```

GitHub Actions runs all of these on every push and pull request.

### Compatibility with The Events Calendar

The plugin relies on a few parts of The Events Calendar (its post type, capability,
single-event template hook, event date meta and `tribe_get_start_date()`). The
**TEC compatibility** workflow installs WordPress with TEC, installs this plugin as it ships,
checks each of those, and then opens the test events' pages and submits a real registration
over HTTP. It runs twice: with the latest TEC and with the oldest supported one.

The oldest supported TEC is `MIN_TEC_VERSION` in `simple-event-rsvp.php` (the workflow
reads it from there). With an older TEC the plugin can't be activated, and if TEC is
downgraded later, the plugin stays off and shows a notice in the admin. There is no upper
limit: newer TEC versions are covered by the weekly run below.

It runs on every push, can be started by hand for a specific TEC version (*Actions →
TEC compatibility → Run workflow*), and runs **every Monday**, so new TEC releases are
caught even when nothing changes here. If the weekly run fails, it opens an issue
labelled `tec-compat`.

## License

GPL-2.0-or-later. See [`LICENSE`](LICENSE) for the full text of the GNU General Public
License, version 2.
