<!--
SPDX-FileCopyrightText: 2026-present Mauro Vallotti
SPDX-License-Identifier: GPL-2.0-or-later
-->

# OpenSSF Best Practices: risposte per il livello «silver»

Bozza delle risposte al questionario di <https://www.bestpractices.dev> per il livello **silver**, da copiare nel modulo a mano (progetto [18295](https://www.bestpractices.dev/projects/18295)). Il modulo lo compila il responsabile del progetto: questo file serve solo a prepararlo. Criteri presi da <https://www.bestpractices.dev/en/criteria/1>.

- **Aggiornato al**: 23/12/2026, versione 0.64.0.
- **Legenda**: *MUST* = obbligatorio, *SHOULD* = consigliato (se non soddisfatto va spiegato), *SUGGESTED* = facoltativo. Risposte: **Met**, **Unmet**, **N/A**.
- I percorsi sono relativi alla radice del repository.

## Riepilogo: cosa manca

| Criterio | Livello | Cosa manca |
|---|---|---|
| `access_continuity` | MUST | Nominare il sostituto e preparare gli accessi d'emergenza; poi `docs/continuita.md` (senza segreti) e la seconda chiave di firma in `src/Update/Signing.php`. |
| `bus_factor` | SHOULD | Un solo manutentore: motivazione qui sotto. |
| `crypto_algorithm_agility` | SHOULD | Algoritmi fissi (libsodium): motivazione qui sotto. |
| `version_tags_signed` | SUGGESTED | Tag annotati ma non firmati. |

## Basi

| Criterio | Livello | Risposta | Prova |
|---|---|---|---|
| `achieve_passing` | MUST | Met | Livello passing ottenuto il 17/12/2026, progetto 18295. |
| `contribution_requirements` | MUST | Met | `CONTRIBUTING.md`: stile del codice, DCO, prove, analisi statica, pull request. |
| `dco` | SHOULD | Met | `CONTRIBUTING.md`, sezione «Developer Certificate of Origin»; la CI controlla la firma di ogni commit. |
| `governance` | MUST | Met | `GOVERNANCE.md`: modello, come si decide. |
| `code_of_conduct` | MUST | Met | `CODE_OF_CONDUCT.md` nella radice. |
| `roles_responsibilities` | MUST | Met | `GOVERNANCE.md`, tabella «Ruoli e responsabilità»: chi ha quale ruolo e cosa deve fare. |
| `access_continuity` | MUST | Unmet | Vedi il riepilogo. |
| `bus_factor` | SHOULD | Unmet | Aktora ha un solo manutentore (`GOVERNANCE.md`). Il rischio è ridotto dal piano di continuità (`access_continuity`), dalla documentazione per chi riprende il codice (`docs/architettura.md`, `CONTRIBUTING.md`) e dalle prove automatiche; un secondo manutentore attivo non c'è. |
| `documentation_roadmap` | MUST | Met | `ROADMAP.md`: cosa farà e cosa non farà il progetto nel 2027, approvato dal manutentore il 23/12/2026. |
| `documentation_architecture` | MUST | Met | `docs/architettura.md`. |
| `documentation_security` | MUST | Met | `README.md`, sezione «Sicurezza» (limiti dichiarati); `SECURITY.md`; `docs/assurance-case.md`. |
| `documentation_quick_start` | MUST | Met | `README.md`, «Installazione (avvio rapido)», fino alla prima pagina pubblicata. |
| `documentation_current` | MUST | Met | La documentazione si aggiorna con ogni versione (`CHANGELOG.md`, `README.md`, `docs/`); le differenze trovate si correggono come difetti. |
| `documentation_achievements` | MUST | Met | `README.md` e `README.en.md`: badge OpenSSF Best Practices, Scorecard e CI in cima. Il badge silver va aggiunto entro 48 ore dall'assegnazione. |
| `accessibility_best_practices` | SHOULD | Met | `docs/accessibilita.md`: autovalutazione WCAG 2.2 AA del pannello e delle pagine generate, con correzioni fatte e limiti noti. |
| `internationalization` | SHOULD | Met | Pannello in italiano e in inglese (`src/I18n/PanelText.php`, dizionari in `src/I18n/lang/`), lingua per utente; i siti possono essere multilingua (`src/I18n/SiteText.php`). |
| `sites_password_security` | MUST | N/A | I siti del progetto (repository GitHub, bestpractices.dev) non hanno account di utenti esterni gestiti dal progetto. Il sito vetrina gira su Aktora, che salva le password con Argon2id (`src/Security/PasswordHasher.php`), ma non ha utenti esterni. |

## Controllo delle modifiche

| Criterio | Livello | Risposta | Prova |
|---|---|---|---|
| `maintenance_or_update` | MUST | Met | Aggiornamento dal pannello con migrazioni automatiche, backup e ritorno indietro (`docs/aggiornamenti.md`); `CHANGELOG.md` per ogni versione. |
| `report_tracker` | MUST | Met | Issue di GitHub. |
| `vulnerability_report_credit` | MUST | Met | `SECURITY.md`: chi segnala, se lo desidera, è ringraziato per nome nell'avviso. Finora nessuna segnalazione. |
| `vulnerability_response_process` | MUST | Met | `SECURITY.md`: come segnalare, tempi di risposta e di correzione, divulgazione coordinata. |

## Qualità

| Criterio | Livello | Risposta | Prova |
|---|---|---|---|
| `coding_standards` | MUST | Met | `CONTRIBUTING.md`, «Stile del codice»: PSR-12 con cinque eccezioni dichiarate e motivate, regole in `phpcs.xml`. |
| `coding_standards_enforced` | MUST | Met | PHP_CodeSniffer a ogni push e pull request, la CI si ferma se fallisce (`.github/workflows/ci.yml`, step «Stile del codice»). |
| `build_standard_variables` | MUST | N/A | Nessuna compilazione di codice nativo: PHP è interpretato. |
| `build_preserve_debug` | SHOULD | N/A | Come sopra. |
| `build_non_recursive` | MUST | N/A | Nessun sistema di build ricorsivo: le dipendenze si installano con Composer, il pacchetto si genera con `tools/release.php`. |
| `build_repeatable` | MUST | Met | `tools/release.php build`: file in ordine fisso, permessi fissi, date dei file fissate a quella del commit; due build dello stesso commit danno lo stesso SHA-256 (provato il 23/12/2026; la CI lo controlla a ogni modifica, job «Pacchetto riproducibile»). |
| `installation_common` | MUST | Met | `README.md`: installazione (pacchetto o `composer install`) e «Disinstallazione». |
| `installation_standard_variables` | MUST | N/A | Aktora non si installa nel sistema operativo: si carica una cartella nello spazio web. |
| `installation_development_quick` | MUST | Met | `CONTRIBUTING.md`: `composer install`, server PHP integrato, prove. |
| `external_dependencies` | MUST | Met | `composer.json` e `composer.lock`; `resources/editor/package.json` e `package-lock.json`. |
| `dependency_monitoring` | MUST | Met | Dependabot per Composer, npm e GitHub Actions (`.github/dependabot.yml`); `composer audit` in CI (`.github/workflows/ci.yml`). |
| `updateable_reused_components` | MUST | Met | Dipendenze gestite da Composer e npm, versioni nei file di lock. |
| `interfaces_current` | SHOULD | Met | PHP 8.2+; la CI fa girare le prove con `--display-deprecations` su PHP 8.2–8.5; PHPStan e Psalm. |
| `automated_integration_testing` | MUST | Met | PHPUnit a ogni push e pull request, su PHP 8.2–8.5 con SQLite e MariaDB (`.github/workflows/ci.yml`); la CI segnala esito e prove fallite. |
| `regression_tests_added50` | MUST | Met | `CONTRIBUTING.md`: ogni correzione arriva con una prova che, senza la correzione, fallisce; prove di regressione dei giri d'attacco in `tests/Integration/Attack*Test.php`. |
| `test_statement_coverage80` | MUST | Met | 89,48% delle istruzioni (25.089 su 28.039), misurato con PCOV il 23/12/2026; la CI si ferma sotto l'80% (`tools/coverage-check.php`, job «Copertura delle prove»). |
| `test_policy_mandated` | MUST | Met | `CONTRIBUTING.md`: una funzione nuova arriva con le sue prove, comprese quelle di sicurezza. |
| `tests_documented_added` | MUST | Met | Come sopra, nelle istruzioni per le pull request. |
| `warnings_strict` | MUST | Met | PHPUnit con `failOnWarning`; PHPStan livello 6; Psalm con analisi dei flussi di dati. I livelli più alti di PHPStan e Psalm producono soprattutto segnalazioni sui tipi degli array dinamici: non sono pratici per questo codice. |

## Sicurezza

| Criterio | Livello | Risposta | Prova |
|---|---|---|---|
| `implement_secure_design` | MUST | Met | `docs/assurance-case.md`, §5. |
| `crypto_weaknesses` | MUST | Met | Cifratura e firme con libsodium, password con Argon2id. HMAC-SHA1 solo nel TOTP, come impone RFC 6238; MD5 e SHA-1 solo per impronte non di sicurezza e per la compatibilità con WordPress nella sandbox. |
| `crypto_algorithm_agility` | SHOULD | Unmet | Gli algoritmi sono fissi (libsodium: XSalsa20-Poly1305 per i segreti salvati, XChaCha20-Poly1305 per i backup, Ed25519 per le firme; Argon2id per le password). Le password si aggiornano da sole se cambiano i parametri (`password_needs_rehash`) e le chiavi di firma si possono ruotare (`src/Update/Signing.php` accetta più chiavi); cambiare algoritmo richiede una versione nuova. |
| `crypto_credential_agility` | MUST | Met | Le credenziali stanno nel database e in `config/config.php`, separate dal codice, e si cambiano dal pannello. |
| `crypto_used_network` | SHOULD | Met | Server degli aggiornamenti solo in https (http solo per `127.0.0.1` e `localhost`); il pannello avvisa se è servito in http e supporta HSTS. |
| `crypto_tls12` | SHOULD | Met | Le connessioni usano curl e OpenSSL del sistema, senza abilitare versioni vecchie di TLS. |
| `crypto_certificate_verification` | MUST | Met | `CURLOPT_SSL_VERIFYPEER` e `CURLOPT_SSL_VERIFYHOST` attivi (`src/Tools/LinkProbe.php`, `src/Tools/Reviews.php`, `src/Forms/Turnstile.php`). |
| `crypto_verification_private` | MUST | Met | La verifica avviene prima di inviare qualunque intestazione o token. |
| `signed_releases` | MUST | Met | Elenchi delle versioni firmati Ed25519 con l'impronta di ogni pacchetto (`src/Update/Manifest.php`); rilasci GitHub con provenienza SLSA (`.github/workflows/release.yml`). |
| `version_tags_signed` | SUGGESTED | Unmet | Tag annotati, non firmati. |
| `input_validation` | MUST | Met | `docs/assurance-case.md`, §6: validazione con elenchi ammessi per ogni input esterno. |
| `hardening` | SHOULD | Met | CSP con nonce, intestazioni di sicurezza, cookie `__Host-` con `SameSite=Strict`, sandbox dei plugin (`docs/assurance-case.md`). |
| `assurance_case` | MUST | Met | `docs/assurance-case.md`. |
| `static_analysis_common_vulnerabilities` | MUST | Met | Psalm con analisi dei flussi di dati (taint) a ogni modifica; CodeQL sui workflow. |
| `dynamic_analysis_unsafe` | MUST | N/A | PHP gestisce la memoria da solo: niente buffer overflow nel codice del progetto. |
