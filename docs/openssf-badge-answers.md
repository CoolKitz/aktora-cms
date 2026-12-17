<!--
SPDX-FileCopyrightText: 2026-present Mauro Vallotti
SPDX-License-Identifier: GPL-2.0-or-later
-->

# OpenSSF Best Practices: risposte per il livello «passing»

Bozza delle risposte al questionario di <https://www.bestpractices.dev> per il livello **passing**, da copiare nel modulo a mano. Il modulo lo compila il responsabile del progetto: questo file serve solo a prepararlo.

- **Repository**: <https://github.com/CoolKitz/aktora-cms> (oggi **privato**: diversi criteri si soddisfano solo quando diventa pubblico, segnati qui sotto).
- **Aggiornato al**: 16/12/2026, versione 0.56.0.
- **Legenda**: *MUST* = obbligatorio, *SHOULD* = consigliato (se non soddisfatto va spiegato), *SUGGESTED* = facoltativo. Risposte: **Met**, **Unmet**, **N/A**.
- I percorsi sono relativi alla radice del repository.

## Riepilogo: cosa manca

| Criterio | Livello | Cosa manca |
|---|---|---|
| `repo_public` | MUST | Rendere pubblico il repository. |
| `discussion` | MUST | Con il repository pubblico bastano le issue di GitHub (ricercabili, con un indirizzo per ogni discussione). |
| `report_archive` | MUST | Come sopra: l'archivio pubblico delle segnalazioni sono le issue. |
| `english` | SHOULD | La documentazione è in italiano. Le segnalazioni in inglese sono già accettate (`CONTRIBUTING.md`, `SECURITY.md`); serve almeno un README e una guida all'installazione in inglese, oppure spiegare nel modulo perché no. |
| `version_tags` | SUGGESTED | Nessun tag di versione nel repository nuovo: il primo `v0.56.0` (o successivo) avvia anche `release.yml`. |
| `vulnerability_report_response` | MUST | Oggi soddisfatto (nessuna segnalazione). Attenzione: `SECURITY.md` promette la prima risposta entro **14 giorni lavorativi**, mentre il criterio chiede **14 giorni di calendario** in media sugli ultimi 6 mesi. Va rispettato nei fatti (o accorciato il tempo scritto). |
| `dynamic_analysis` | SUGGESTED | Nessuno strumento di analisi dinamica automatico (fuzzer, scanner web). Ci sono prove nel browser vero e giri d'attacco manuali con un agente: da descrivere nel modulo. |
| `crypto_weaknesses` | SHOULD | SHA-1 e MD5 restano dove li impongono standard o compatibilità (TOTP RFC 6238, `wp_hash()` di WordPress, impronte non di sicurezza): da spiegare nel modulo, vedi sotto. |

Con il repository pubblico, gli unici punti ancora aperti sono `english` (SHOULD), `version_tags` e `dynamic_analysis` (SUGGESTED): il livello passing si può ottenere anche senza, perché per SHOULD basta una giustificazione e i SUGGESTED non sono richiesti.

## Basi

| Criterio | Livello | Risposta | Prova |
|---|---|---|---|
| `description_good` | MUST | Met | `README.md`, primo paragrafo: cos'è e a cosa serve. |
| `interact` | MUST | Met | `README.md` (installazione), `CONTRIBUTING.md` (come contribuire e segnalare), `SECURITY.md`. |
| `contribution` | MUST | Met | `CONTRIBUTING.md`. |
| `contribution_requirements` | SHOULD | Met | `CONTRIBUTING.md`: stile del codice, DCO, prove automatiche, migrazioni, pull request. |
| `floss_license` | MUST | Met | GPL-2.0-or-later, `LICENSE`. |
| `floss_license_osi` | SUGGESTED | Met | GPL-2.0-or-later è approvata dall'OSI. |
| `license_location` | MUST | Met | `LICENSE` nella radice; `LICENSES/` e `REUSE.toml` per le altre licenze (REUSE 3.3). |
| `documentation_basics` | MUST | Met | `README.md` (requisiti, installazione, aggiornamenti), `docs/`. |
| `documentation_interface` | MUST | Met | Interfacce esterne: `docs/mcp.md` (strumenti per l'AI), `docs/aggiornamenti.md` (protocollo degli aggiornamenti), `docs/plugin-sandbox.md` (API WordPress disponibili ai plugin), `php bin/aktora` (riga di comando). |
| `sites_https` | MUST | Met | Repository e rilasci su GitHub (https). |
| `discussion` | MUST | **Unmet** | Le issue di GitHub, quando il repository sarà pubblico. |
| `english` | SHOULD | **Unmet** | Documentazione in italiano; identificatori e commenti nel codice in inglese; segnalazioni accettate in inglese (`CONTRIBUTING.md`, `SECURITY.md`). |
| `maintained` | MUST | Met | Sviluppo attivo: `CHANGELOG.md`, commit recenti. |

## Controllo delle modifiche

| Criterio | Livello | Risposta | Prova |
|---|---|---|---|
| `repo_public` | MUST | **Unmet** | Repository privato fino al rilascio pubblico. |
| `repo_track` | MUST | Met | git, con autore e data di ogni modifica. |
| `repo_interim` | MUST | Met | Tutte le modifiche passano dal repository (pull request), non solo le versioni finali. |
| `repo_distributed` | SUGGESTED | Met | git. |
| `version_unique` | MUST | Met | `App::VERSION` in `src/Core/App.php`, tag `vX.Y.Z`. |
| `version_semver` | SUGGESTED | Met | Versioni `MAJOR.MINOR.PATCH` (0.x durante la beta), vedi `CHANGELOG.md`. |
| `version_tags` | SUGGESTED | **Unmet** | Nessun tag ancora; `release.yml` parte dai tag `v*`. |
| `release_notes` | MUST | Met | `CHANGELOG.md` (formato Keep a Changelog), note di ogni rilascio su GitHub. |
| `release_notes_vulns` | MUST | N/A | Nessuna vulnerabilità con CVE corretta finora. Le correzioni di sicurezza trovate prima del rilascio sono descritte in `CHANGELOG.md`. |

## Segnalazioni

| Criterio | Livello | Risposta | Prova |
|---|---|---|---|
| `report_process` | MUST | Met | Issue di GitHub, `CONTRIBUTING.md`. |
| `report_tracker` | SHOULD | Met | Issue di GitHub. |
| `report_responses` | MUST | Met | Nessuna segnalazione ricevuta finora: da tenere aggiornato. |
| `enhancement_responses` | SHOULD | Met | Come sopra. |
| `report_archive` | MUST | **Unmet** | Le issue diventano un archivio pubblico con il repository pubblico. |
| `vulnerability_report_process` | MUST | Met | `SECURITY.md`. |
| `vulnerability_report_private` | MUST | Met | `SECURITY.md`: Private Vulnerability Reporting di GitHub (da attivare quando il repository è pubblico) ed email. |
| `vulnerability_report_response` | MUST | Met | Nessuna segnalazione negli ultimi 6 mesi. Vedi l'attenzione sui 14 giorni nel riepilogo. |

## Qualità

| Criterio | Livello | Risposta | Prova |
|---|---|---|---|
| `build` | MUST | Met | `composer install`; pacchetto con `tools/release.php build`; editor con `npm run build` in `resources/editor`. |
| `build_common_tools` | SUGGESTED | Met | Composer, npm. |
| `build_floss_tools` | SHOULD | Met | PHP, Composer, Node.js, esbuild: tutti liberi. |
| `test` | MUST | Met | PHPUnit, `tests/` (oltre 740 prove); come lanciarle in `CONTRIBUTING.md`. |
| `test_invocation` | SHOULD | Met | `composer test` / `vendor/bin/phpunit`. |
| `test_most` | SUGGESTED | Met | Prove unitarie e di integrazione su quasi tutte le parti (`tests/Unit`, `tests/Integration`). |
| `test_continuous_integration` | SUGGESTED | Met | `.github/workflows/ci.yml`: PHP 8.2–8.5, SQLite e MariaDB, su ogni push e pull request. |
| `test_policy` | MUST | Met | `CONTRIBUTING.md`, «Pull request»: ogni funzione nuova e ogni correzione arriva con le sue prove. |
| `tests_are_added` | MUST | Met | Esempi recenti: `tests/Integration/TablePrefixTest.php`, `tests/Integration/Attack056Test.php` (0.56). |
| `tests_documented_added` | SUGGESTED | Met | `CONTRIBUTING.md`, «Pull request». |
| `warnings` | MUST | Met | `php -l`, PHPStan, Psalm in `ci.yml`; PHPUnit con `failOnWarning` (`phpunit.xml`). |
| `warnings_fixed` | MUST | Met | La CI è bloccante: nessun avviso aperto. |
| `warnings_strict` | SUGGESTED | Met | PHPStan livello 6 (`phpstan.neon`), Psalm con analisi taint. Non il livello massimo di PHPStan. |

## Sicurezza

| Criterio | Livello | Risposta | Prova |
|---|---|---|---|
| `know_secure_design` | MUST | Met | `docs/architettura.md`, `docs/plugin-sandbox.md`: minimo privilegio (ruoli, permessi dei token per l'AI e dei plugin), negazione predefinita, difesa a livelli. |
| `know_common_errors` | MUST | Met | Prove contro XSS, CSRF, SQL injection, IDOR, SSRF, path traversal (`tests/Integration/Attack*Test.php`); analisi taint di Psalm. |
| `crypto_published` | MUST | Met | Argon2id (password), bcrypt (codici di recupero), Ed25519 (firma degli aggiornamenti), XChaCha20-Poly1305 e XSalsa20-Poly1305 di libsodium (backup e segreti), HMAC-SHA256, WebAuthn/passkey. |
| `crypto_call` | SHOULD | Met | libsodium e le funzioni di PHP (`password_hash`, `hash_hmac`, `random_bytes`): nessun algoritmo scritto a mano. |
| `crypto_floss` | MUST | Met | libsodium, OpenSSL (via PHP): liberi. |
| `crypto_keylength` | MUST | Met | Chiavi a 256 bit (libsodium), Ed25519, HMAC-SHA256. |
| `crypto_working` | MUST | Met | Nessun algoritmo rotto usato per la sicurezza. MD5 e SHA-1 solo dove non proteggono nulla o dove lo standard li impone (vedi sotto). |
| `crypto_weaknesses` | SHOULD | **Unmet (giustificato)** | SHA-1 in HMAC per i codici TOTP (`src/Security/Totp.php`): lo richiede RFC 6238 e lo usano tutte le app di autenticazione; HMAC-SHA1 non è indebolito come SHA-1. HMAC-MD5 in `wp_hash()` (`src/Wp/functions.php`) per compatibilità con i plugin WordPress, nel loro ambiente chiuso. MD5 e SHA-1 come impronte non di sicurezza (indice di ricerca, doppioni nel rapporto di migrazione). |
| `crypto_pfs` | SHOULD | N/A | TLS lo gestisce il server web dell'hosting, non Aktora. |
| `crypto_password_storage` | MUST | Met | `password_hash(..., PASSWORD_ARGON2ID)` per le password, bcrypt per i codici di recupero (`src/Security/RecoveryCodes.php`). |
| `crypto_random` | MUST | Met | `random_bytes()` / libsodium per token, chiavi e codici. |
| `delivery_mitm` | MUST | Met | Download via https; aggiornamenti dal pannello con elenco firmato Ed25519 e impronta SHA-256 del pacchetto (`docs/aggiornamenti.md`); rilasci su GitHub con firma Sigstore e `SHA256SUMS`. |
| `delivery_unsigned` | MUST | Met | Nessuna impronta scaricata via http. |
| `vulnerabilities_fixed_60_days` | MUST | Met | `composer audit` pulito (controllato in CI); nessuna vulnerabilità pubblica aperta. |
| `vulnerabilities_critical_fixed` | SHOULD | Met | Le correzioni dei giri d'attacco escono prima del rilascio. |
| `no_leaked_credentials` | MUST | Met | Nessuna credenziale nel repository (controllato prima del primo commit); `.gitignore` esclude `config/config.php` e le chiavi. Da attivare: secret scanning e push protection di GitHub. |

## Analisi

| Criterio | Livello | Risposta | Prova |
|---|---|---|---|
| `static_analysis` | MUST | Met | PHPStan e Psalm in `ci.yml`. |
| `static_analysis_common_vulnerabilities` | SUGGESTED | Met | Psalm `--taint-analysis` (iniezioni SQL, HTML, header, percorsi). |
| `static_analysis_fixed` | MUST | Met | La CI è bloccante. |
| `static_analysis_often` | SUGGESTED | Met | A ogni push e pull request. |
| `dynamic_analysis` | SUGGESTED | **Unmet** | Nessun fuzzer o scanner automatico. Prove end-to-end in un Chrome vero (`tests/e2e/`) e giri d'attacco manuali prima di ogni rilascio. |
| `dynamic_analysis_unsafe` | SUGGESTED | N/A | PHP è un linguaggio con gestione sicura della memoria. |
| `dynamic_analysis_enable_assertions` | SUGGESTED | N/A | Nessuna analisi dinamica automatica (vedi sopra). |
| `dynamic_analysis_fixed` | MUST | Met | I problemi trovati nei giri d'attacco e nelle prove nel browser vengono corretti prima del rilascio (`CHANGELOG.md`). |
