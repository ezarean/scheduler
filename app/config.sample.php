<?php
/**
 * Reference for app/config.php. You normally do not need this file: install.php creates
 * app/config.php for you, with a random app_key.
 *
 * To write it by hand, copy this file to app/config.php and fill it in.
 * Never commit app/config.php or share it: it holds your database password and app_key.
 */
declare(strict_types=1);

return [
    // Address of the scheduler, without a slash at the end.
    'base_url'     => 'https://example.com/scheduler',

    // Redirect http to https and send an HSTS header. Needs a working SSL certificate.
    'force_https'  => true,

    // true ONLY if every request passes through Cloudflare or another proxy that adds the visitor's
    // address to X-Forwarded-For. Otherwise visitors could fake their address and avoid rate limits.
    'trust_proxy'  => false,

    // false if links such as /book/30min give a 404 (no mod_rewrite).
    'clean_urls'   => true,

    // Shows error details to visitors. Never true on a live site.
    'debug'        => false,

    // Encrypts stored passwords, tokens and 2FA secrets. Exactly 32 random bytes in Base64, for example from:
    //   php -r "echo base64_encode(random_bytes(32));"
    // Changing it later makes everything encrypted before unreadable.
    'app_key'      => 'REPLACE_WITH_32_RANDOM_BYTES_IN_BASE64',

    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'cpaneluser_scheduler',
        'user' => 'cpaneluser_scheduler',
        'pass' => 'your-database-password',
    ],
];
