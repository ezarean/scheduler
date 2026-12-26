# Security policy

## Reporting a vulnerability

Please **do not open a public issue**. Use GitHub's private reporting instead: *Security* tab →
**Report a vulnerability**. Describe the version, the steps and the impact. Please test only on your own installation.

## Supported versions

Only the latest release receives security fixes.

## For site owners

- Run `install.php` right after uploading, and check that it is gone afterwards.
- Use HTTPS, turn on two-factor authentication, and keep PHP up to date.
- Keep `app/config.php` private. Its `app_key` decrypts stored passwords and tokens. If the file ever leaks, change the
  database password, reconnect calendars, and replace the SMTP password, API secrets and 2FA setups.
- Set `trust_proxy` only when all traffic passes through your proxy. Otherwise visitors could fake their address.
