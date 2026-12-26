# Scheduler

Self-hosted appointment booking for you and your team, in plain PHP. Clients pick a free time, everyone gets
a calendar invite, and your Google, Outlook or iCloud calendar stays in sync.

Made for ordinary shared hosting: **no Composer, no Node.js, no build step, no terminal.** Upload, open the
installer, done.

**PHP 8.1+** · **MySQL 5.7.8+ / MariaDB 10.3+** · Apache or LiteSpeed · [MIT license](LICENSE)

## Features

**Booking**
- Any number of event types with their own length, buffers, notice period, hours, questions and approval step
- Times shown in the visitor's timezone, daylight saving included
- Double bookings are prevented by row locks and a unique database key, also under simultaneous requests
- Clients reschedule or cancel through a private link; embed any booking page with an `<iframe>`

**Team**
- One booking page per member (`/u/name`); hosts only ever see their own data
- Super Admins manage members, branding, email and all bookings

**Calendars**

| | Connection | Busy times block bookings | Bookings written to it | Video links |
|---|---|:-:|:-:|:-:|
| Google Calendar | OAuth | ✓ | ✓ | Google Meet |
| Microsoft 365 / Outlook.com | OAuth (Graph) | ✓ | ✓ | Microsoft Teams (work accounts) |
| Apple iCloud | CalDAV, app-specific password | ✓ | ✓ | |
| Any iCal / `webcal://` link | Read-only | ✓ | | |
| `.ics` file | One-time import | ✓ | | |

Private iCal feed for each member, "Add to calendar" buttons everywhere.

**Notifications**
- Emails with calendar invites, reminders at any interval, editable texts
- In-app bell, Telegram, and webhooks for Slack, Discord, Zapier, Make or n8n

**Installable app (PWA)**
- Home-screen app for iPhone, Android and desktop with a phone-friendly admin and booking flow
- The service worker never stores admin pages, API answers or client data

## Install on cPanel in 3 steps

1. **Create a database.** cPanel → *MySQL Databases*: create a database and a user, and add the user to the
   database with **All Privileges**.
2. **Upload.** *File Manager* → an empty folder or subdomain → upload the ZIP → **Extract**, then delete the ZIP.
   In *MultiPHP Manager* choose **PHP 8.1 or newer**, and make sure SSL is active (*SSL/TLS Status*).
3. **Run the installer** right away: open `https://example.com/your-folder/install.php` and follow the wizard.
   It locks and deletes itself, then shows a cron command. Add it in *Cron Jobs*, once per 15 minutes:

       php -q /home/USER/public_html/your-folder/cron.php >/dev/null 2>&1

Then set up two things in the admin panel: **Settings → Email delivery** (SMTP, with a built-in test) and
**Security → Set up 2FA**.

More: [administrator's guide](docs/ADMIN_GUIDE.md) (Google, Microsoft and Apple setup, email, phone app, roles).

## Upgrade

1. Back up `app/config.php` and your database.
2. Extract the new version over the existing folder. It contains no `config.php` and no uploads.
3. Open `upgrade_v3.php`, sign in as Super Admin and click **Back up & upgrade now**.

This works from every earlier version and only adds columns, tables and settings. Prefer phpMyAdmin? Run these
in order, starting after your version: `migrate_v2.sql` (from v1), `migrate_v3.sql` (v2), `migrate_v3_1.sql`
(v3.0), `migrate_v3_2.sql` (v3.1), `migrate_2fa.sql` (v3.2). From v1, prefer `upgrade_v3.php`.

## Security

- **Two-factor authentication** (TOTP) with any authenticator app. Optional for everyone; Super Admins can be
  required to use it. The QR code is drawn on your server, and 8 single-use recovery codes cover a lost phone.
- **Sign-in protection:** limits per network and per account for passwords and 2FA codes, new session ID at each
  step, `HttpOnly` / `SameSite` / `Secure` cookies. Changing the password or 2FA signs out all other devices.
- **Secrets at rest:** SMTP passwords, OAuth tokens, calendar addresses and 2FA secrets are encrypted with
  AES-256-GCM. Private-link tokens are looked up by SHA-256 hash. Passwords and recovery codes use bcrypt.
- **Requests:** prepared statements only, CSRF tokens on every change, escaped output, strict ownership checks.
- **Outgoing connections** to user-supplied addresses are limited to public servers, pinned to the checked IP
  address, and re-checked at every redirect.
- **Uploads:** real image types only, re-encoded, random names, no SVG, script execution disabled.

Please report vulnerabilities privately: see [SECURITY.md](SECURITY.md).

**Good to know:** styles come from the Tailwind CDN and Google Fonts, so browsers load files from those services.
That is the price of having no build step. If your policy forbids it, host those files yourself.

### Other web servers

The `.htaccess` files protect private folders on Apache and LiteSpeed. **nginx ignores them.** There, add at least:

```nginx
location ~ ^/(app|sql|docs)/            { deny all; }
location ~ /\.(?!well-known/)           { deny all; }
location ~ \.(sql|log|lock|md|sample)$  { deny all; }
location ~ ^/uploads/.*\.(php|phar|phtml)$ { deny all; }

rewrite ^/book/([a-z0-9-]+)/?$          /book.php?slug=$1 last;
rewrite ^/u/([a-z0-9-]+)/?$             /u.php?username=$1 last;
rewrite ^/manage/([a-f0-9]{64})/?$      /manage.php?token=$1 last;
rewrite ^/feed/([A-Za-z0-9_-]{43})\.ics$ /feed.php?token=$1 last;
```

Settings → System health warns you if private files can be reached.

## Development

There is nothing to build. Clone the repository into a web root with PHP 8.1+, create an empty database and open
`install.php`. `app/config.php`, uploads, logs, sessions and backups are ignored by Git.

```
admin/   admin pages            api/     JSON endpoints for the booking page
app/     classes, views, config sql/     full schema and migrations
assets/  CSS, JS, icons         uploads/ logos and photos
```

Pull requests are welcome. Please keep the ground rules: no Composer or npm dependencies, PDO prepared statements,
`e()` around every dynamic value, `Csrf::validate()` first in every POST handler, and an ownership check on every record.

## License

[MIT](LICENSE)
---

## Author & Maintainer

Built and maintained by **Erfan (Esmaeil Zarean)** at **[RadTech Solutions](https://radtechus.com)**.

- 🌐 Website: [radtechus.com](https://radtechus.com)
- 🐛 Bug Reports & Feature Requests: [Open an Issue](https://github.com/ezarean/scheduler/issues)
- 
