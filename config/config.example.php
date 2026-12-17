<?php
// Copy to config.php (or run the web installer at /install, which generates it).
return [
    // 32-byte key, base64 encoded. Generate with: php bin/aktora key
    'app_key' => '',
    'debug' => false,
    // Set true if TLS terminates at a proxy/CDN and PHP cannot detect HTTPS (forces Secure cookies + HSTS).
    'force_https' => false,

    'db' => [
        'driver' => 'mysql',          // mysql | sqlite
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'aktora',
        'user' => 'aktora',
        'pass' => '',
        'sqlite_path' => __DIR__ . '/../storage/aktora.sqlite',
    ],

    'session' => [
        'name' => 'aktora_sid',
        'idle_timeout' => 1800,       // seconds of inactivity before logout
        'absolute_timeout' => 43200,  // max session lifetime
    ],

    'security' => [
        'require_2fa_roles' => ['admin'],
        'login_max_attempts' => 5,
        'login_window' => 900,
        'login_lockout' => 900,
        // Behind Cloudflare: trusted_proxies => ['*'] only if ALL traffic reaches the host through Cloudflare
        // (orange cloud + origin firewall), otherwise the header can be spoofed.
        'trusted_proxies' => [],
        'trusted_proxy_header' => null,   // e.g. 'CF-Connecting-IP' (preferred) or 'X-Forwarded-For'
        'public_csp' => '',
    ],

    'media' => [
        'max_upload_bytes' => 20 * 1024 * 1024,
    ],

    // Modalità Hub, only in the publisher's own Aktora: the secret printed by `php tools/release.php hub:secret`
    // (same as hub.json on the update server). Optional 'server' => 'https://…' when not the update server.
    // 'hub' => ['secret' => ''],
];
