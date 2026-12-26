# Scheduler: administrator's guide

Installation and upgrades are in the [README](../README.md).

## Install it as an app

Needs `https://`. Open `https://your-address/admin/` on the phone and sign in first.

- **iPhone / iPad:** Safari → Share → **Add to Home Screen** → Add. Then open it from the icon and
  sign in once more (iOS keeps app and Safari logins separate).
- **Android:** Chrome → tap **Install** in the banner, or ⋮ → **Install app** / Add to Home screen.
- **Desktop:** Chrome or Edge → install icon in the address bar.

Tick **Keep me signed in on this device for 30 days** so the app does not ask every time.
Name under the icon: Settings → Branding → "App name on the home screen". To use your own icon,
replace the PNG files in `assets/icons/` with images of the same size and name.
The app needs a connection for bookings and calendars; offline it shows a short notice. Admin pages
and client data are never stored on the device by the service worker.

## Two-way sync: Google

One-time setup by the Super Admin (Settings → Google Calendar shows the same steps and your redirect address):

1. Google Cloud: create a project and enable the **Google Calendar API**.
2. Google Auth Platform: fill in app name and email. Audience: *Internal* (Google Workspace) or *External*.
3. External only: click **Publish app** ("In production"). While it says "Testing", Google ends every
   connection after 7 days.
4. Clients → create an **OAuth client ID**, type *Web application*, add the redirect address
   `https://your-address/admin/oauth-google.php`. Paste Client ID and Secret into Settings.

Then everyone clicks **Connect with Google** in Connected calendars. Google may warn that the app is not
verified: choose *Advanced → Go to …*. That is expected for your own private app.
For Meet links, choose **Google Meet** under **Video meeting link** in the event type.

## Two-way sync: Microsoft 365 / Outlook

One-time setup by the Super Admin (Settings → Microsoft 365 shows the same steps and your redirect address):

1. [entra.microsoft.com](https://entra.microsoft.com) → App registrations → **New registration**. Account types:
   *any organizational directory and personal Microsoft accounts*.
2. Redirect URI, platform **Web**: `https://your-address/admin/oauth-microsoft.php`.
3. API permissions → Microsoft Graph → Delegated: `Calendars.ReadWrite`, `offline_access`.
4. Certificates & secrets → New client secret. Paste its **Value** (not the Secret ID) and the
   Application (client) ID into Settings. Leave Tenant on `common`, or enter your tenant ID to allow
   only your organization.

Then everyone clicks **Connect with Microsoft**. For Teams links choose **Microsoft Teams** under
**Video meeting link** in the event type.

- **Client secrets expire** (24 months at most). Renew it in time and paste the new Value.
- "Need admin approval": the organization's Microsoft 365 administrator must approve the app once.
- Teams links need a work or school account with Teams. Outlook.com and Hotmail accounts sync, but cannot create them.
- `OnlineMeetings.ReadWrite` is not requested: Teams links are part of the calendar event itself.
- "Add feed to Outlook" uses an Outlook address that Microsoft does not document. If it ever stops working:
  Outlook → Add calendar → Subscribe from web, and paste the feed URL.

## Two-way sync: Apple iCloud

1. account.apple.com → Sign-In and Security → **App-Specific Passwords** → + (needs two-factor authentication).
2. Connected calendars → **Apple iCloud**: enter your Apple ID email and that password.
3. Choose which calendars block time and which one receives bookings.

## How two-way sync behaves

- Confirmed bookings are written right away; pending requests only after you approve them.
- If Google, Microsoft or iCloud is down, the booking still works. The cron job writes it later, and if the Meet/Teams
  link was missing from the confirmation, the client gets a second email with it.
- Before a booking is saved, connected Google, Microsoft and iCloud calendars are asked directly whether the time is free.
- Changes made inside Google, Outlook or Apple Calendar do not change the booking. If you drag an event, its new
  time is blocked, but the client is not told. Reschedule in the scheduler instead.
- Disconnecting deletes the saved sign-in; events already in your calendar stay.

## Read-only: iCal links

Admin → **Connected calendars** has step-by-step guides. In short:

| Provider | Where to find the link |
|---|---|
| Google | Calendar → ⚙ Settings → your calendar → Integrate calendar → **Secret address in iCal format** |
| Outlook / Microsoft 365 | Outlook on the web → ⚙ Settings → Calendar → Shared calendars → **Publish a calendar** → ICS link |
| iCloud | Calendar app → calendar ⓘ / Share → **Public Calendar** → copy the `webcal://` link |

- Read-only: nothing is ever written to your calendars. Events marked *Free* never block.
- Links are encrypted in the database. Only `http(s)`/`webcal` links to public servers on
  ports 80/443 are accepted (no `localhost`, private or reserved IP addresses, redirects re-checked).
- If a feed is temporarily unreachable, the last good copy keeps blocking your busy times
  and you get a bell notification.
- Other team members' events appear as "Busy" for Super Admins: titles stay private.

## Email (do this first)

PHP `mail()` often fails silently on shared hosting. Use SMTP:

1. cPanel → **Email Accounts** → create e.g. `no-reply@example.com` → **Connect Devices**.
2. Admin → Settings → Email delivery: Outgoing server (e.g. `mail.example.com`),
   **port 465 + SSL/TLS** (or 587 + STARTTLS), username = full email address.
3. Click **Send test & diagnose**. Each step is shown with a plain-English fix when it fails.
4. cPanel → **Email Deliverability**: make sure SPF and DKIM are valid.

## Notifications

- **Bell:** new bookings, cancellations, reschedules and calendar sync errors.
- **My alerts:** each person chooses which events email them and/or push to their own
  Telegram bot or webhook ("Send test notification" checks the setup).
- **Super Admin:** client emails per event, reminder times (up to 6), a team-wide
  Telegram/webhook, and the subject + intro text of every client email. Placeholders:
  `{client_name}` `{event_title}` `{date_time}` `{timezone}` `{location}` `{manage_url}`.

## Two-factor authentication

- **Turn it on:** Security → **Set up 2FA** → scan the QR code → enter one code and your password. Save the
  8 recovery codes; they are shown once and each works once.
- **Lost phone:** sign in with a recovery code ("Use a recovery code" on the sign-in page). No codes left? A Super
  Admin can turn 2FA off for you: Team members → ⋯ → **Turn off 2FA**.
- **Only Super Admin, no phone and no codes:** in phpMyAdmin, run this with your own email address:

      UPDATE users SET totp_secret_enc = NULL, totp_enabled_at = NULL, totp_last_step = NULL WHERE email = 'you@example.com';

- **Codes are always refused:** the server clock may be wrong. Codes only work when phone and server agree on the
  time within about 30 seconds. Ask your host to correct it.
- **Require it for Super Admins:** Settings → Security (off by default).

## Embedding on your website

Event types → **Share / embed** → copy the code into any HTML page (WordPress "Custom HTML"
block, Wix, Squarespace). The frame grows to fit its content. Switch off in Settings → General
→ "Allow embedding". The admin area can never be framed.

## Roles

| | Super Admin | Host / staff |
|---|---|---|
| Own profile, event types, hours, overrides, bookings, calendar, connected calendars, alerts | ✓ | ✓ |
| Everyone's bookings, event types, hours, calendar (others' external events as "Busy") | ✓ | — |
| Team members, branding, email, reminders, templates, team push, spam settings | ✓ | — |

Hosts can never see or change another member's records (requests return 404).

## Settings in `app/config.php`

All options are explained in [`app/config.sample.php`](../app/config.sample.php). The two you may need:
`clean_urls` (`false` if `/book/...` links give 404) and `trust_proxy` (`true` behind Cloudflare or a reverse proxy).
`app_key` encrypts stored secrets, calendar links and 2FA secrets: back it up and never change it.

## Logs and backups

`app/storage/logs/` (php-error, mail, cron, sync, upgrade, security; each rotates at 2 MB) and
`app/storage/backups/`. Neither folder is web-accessible. Upgrade backups contain all your data: download the one
you need, then delete it from the server.
