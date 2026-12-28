# Aktora

[![CI](https://github.com/CoolKitz/aktora-cms/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/CoolKitz/aktora-cms/actions/workflows/ci.yml)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/18295/badge)](https://www.bestpractices.dev/projects/18295)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/CoolKitz/aktora-cms/badge)](https://scorecard.dev/viewer/?uri=github.com/CoolKitz/aktora-cms)
[![REUSE status](https://api.reuse.software/badge/github.com/CoolKitz/aktora-cms)](https://api.reuse.software/info/github.com/CoolKitz/aktora-cms)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

*[Italiano](README.md)*

> [!NOTE]
> **Private beta, 15 February – 12 April 2027**: 4 places, free, for people who build websites; held in Italian. [Apply here](https://aktora.maurovallotti.it/beta).

A lightweight, security-minded CMS for websites written in HTML, CSS and JavaScript, also with the help of an AI assistant. It installs over FTP on ordinary shared hosting.

- **Pages made of code**, with no themes or visual builders: every page has its own HTML, CSS, JavaScript and head. Shared parts are reusable snippets.
- **AI connected, under control**: assistants work through MCP with the permissions you choose. Changes to published content become proposals to approve.
- **Baseline security**:
  - two-step verification required for administrators, passkeys;
  - password confirmation for sensitive operations;
  - Content-Security-Policy;
  - encrypted backups, signed updates with automatic rollback.
- **Built-in tools**: contact forms, redirects, SEO and structured data, cookie-free statistics, search, multiple languages, import from WordPress, simple WordPress plugins in a closed sandbox.

> **Status: beta (0.x).** Aktora is under active development and any version may change its behaviour. Use it on non-critical sites and keep backups.

The panel speaks Italian and English: the site's language is chosen at installation (and in Settings), and each user can choose another one in their profile. Emails and PDFs follow the language of whoever receives them; the AI assistant (MCP) and its guide follow the site's language. The public site has its own languages (Tools → Multilingual). Most of the documentation is in Italian. Identifiers and comments in the code are in English, and issues, pull requests and security reports are welcome in English.

## Requirements

- PHP 8.2 or later, with `pdo` (`pdo_mysql` or `pdo_sqlite`), `mbstring`, `fileinfo`, `gd`, `sodium`; for updates from the panel also `zip` and `curl`.
- MySQL/MariaDB or SQLite.
- Apache with `mod_rewrite` (the usual case on shared hosting) or Nginx; https recommended, and required by some protections.

## Installation (quick start)

1. Prepare the files: `composer install --no-dev --optimize-autoloader`, or use a release package (the `aktora-X.Y.Z.zip` of a [release](../../releases), which already contains `vendor/`).
2. Upload the whole folder to the web space, `vendor/` included. If you can, point the domain to `public/`; otherwise the top-level `.htaccess` takes care of it.
3. Open `https://yourdomain.example/install`. To prove that the web space is yours, paste the code found in the file `storage/install.key`.
4. Choose the language of the panel at the top of the page (Italiano · English), the database and the table prefix (default `aktora_`), then create the administrator. At the first sign-in you will set up two-step verification.
5. Create the first page: **Content → Pages → New page**, write the HTML and publish it. It is at `https://yourdomain.example/` followed by its address.

Already running Aktora on another host? On the same page choose «Restore it from a backup».

## Updates

The site updates itself from **Sistema → Aggiornamenti** (System → Updates):
- **version lists** signed with Ed25519 and checked by the site;
- a **backup** before every update;
- automatic **rollback** if something goes wrong.

There are two channels: **Anteprima** (preview), with new versions first, and **Stabile** (stable), with versions already tested. The update service uses a key of the site; without a key you update by hand over FTP. Details (in Italian) in [`docs/aggiornamenti.md`](docs/aggiornamenti.md).

Release packages on GitHub come with SHA-256 sums, CycloneDX SBOMs, Sigstore signatures and a SLSA build provenance attestation (`gh attestation verify aktora-X.Y.Z.zip -R CoolKitz/aktora-cms`).

## Uninstalling

Aktora installs nothing outside its folder and its database. To remove it:

1. To keep the site, first download a backup with a password: **System → Backups → Downloadable**.
2. Delete the whole Aktora folder via FTP. `storage/` holds the media, backups, sessions and, with SQLite, the database (`storage/aktora.sqlite`); `config/config.php` holds the site's keys.
3. With MySQL/MariaDB delete the tables with the prefix chosen at installation (default `aktora_`), plugin tables included (`aktora_wp_`), or the whole database if it was only for Aktora.
4. Remove the cron job, if you set one in the hosting panel, and the panel's subdomain, if you used one.
5. Revoke the external connections you created: the AI assistant's connector (for example in claude.ai), the Google OAuth client, the Cloudflare Turnstile keys.

## Security

Sensitive features are attacked, with the help of an AI assistant, on an isolated copy before every release. Fixes get automated tests that run on SQLite and on MariaDB.

Known limits:
- **no independent audit**: there has been no external security audit so far;
- **a single developer**: Aktora is a one-person project;
- **JavaScript in pages**: users with the editor or administrator role can publish it. Aktora keeps it apart from the panel only over https; give those roles to people you trust.

To report a vulnerability follow [`SECURITY.md`](SECURITY.md) (reports in English are welcome); do not open public issues. The first reply comes within 7 calendar days.

## Documentation

In [`docs/`](docs/README.md) (Italian):
- architecture and migrations;
- plugins in the closed sandbox;
- updates;
- access for AI assistants (MCP);
- data processed and external services.

## Contributing

Read [`CONTRIBUTING.md`](CONTRIBUTING.md): commits are signed off with the DCO (`git commit -s`). Participants accept the [Code of Conduct](CODE_OF_CONDUCT.md). What changes in each version is in [`CHANGELOG.md`](CHANGELOG.md).

## License and trademark

- **Code**: [GPL-2.0-or-later](LICENSE). Copyright 2026-present Mauro Vallotti.
- **Third-party components**: [`THIRD-PARTY-NOTICES.md`](THIRD-PARTY-NOTICES.md).
- **Name, logo and mascot**: they are a trademark and are not covered by the license of the code. The rules for their use are in [`TRADEMARK.md`](TRADEMARK.md).
