<!--
SPDX-FileCopyrightText: 2026-present Mauro Vallotti
SPDX-License-Identifier: GPL-2.0-or-later
-->

# Assurance case di Aktora

Perché si può ragionevolmente contare sulla sicurezza di Aktora, e dove no. Il documento descrive il modello delle minacce, i confini di fiducia, i principi di progettazione applicati e le debolezze comuni con le loro contromisure, sempre con il rimando al codice e alle prove automatiche che le verificano.

Aggiornato al 22/12/2026, versione 0.63.0. I percorsi sono relativi alla radice del repository.

## 1. Perimetro

Il software prodotto dal progetto: il CMS (cartelle `src/`, `templates/`, `public/`, `bin/`, `migrations/`), il server degli aggiornamenti (`update-server/`) e gli strumenti di rilascio (`tools/release.php`). Fuori dal perimetro: l'hosting e la sua configurazione, il sistema operativo, PHP, il database, il browser di chi visita il sito.

Aktora gira tipicamente su un hosting condiviso (Apache e `.htaccess`, PHP 8.2+, MySQL/MariaDB o SQLite), senza processi in background oltre a un cron facoltativo.

## 2. Cosa va protetto

| Bene | Perché conta |
|---|---|
| Contenuto pubblicato | Chi controlla le pagine può ingannare i visitatori o eseguire codice nel loro browser. |
| Account del pannello e sessioni | Danno accesso a contenuti, utenti, impostazioni, backup e aggiornamenti. |
| Token degli assistenti AI e collegamenti OAuth | Agiscono sul sito senza una persona davanti. |
| Dati personali | Risposte dei moduli, utenti, registro delle attività (`docs/data-processed.md`). |
| Segreti del sito | `config/config.php` (`app_key`), credenziali SMTP, chiavi di Google e Turnstile, salvate cifrate. |
| Catena degli aggiornamenti | Un aggiornamento falso arriverebbe a tutti i siti. |
| Backup | Contengono tutto il sito. |

## 3. Chi può attaccare

| Attore | Cosa può fare normalmente | Cosa tenterebbe |
|---|---|---|
| Visitatore anonimo | Leggere le pagine, inviare moduli, cercare. | Iniettare codice, accedere al pannello, esaurire le risorse, far contattare al server indirizzi interni. |
| Utente con ruolo Autore o Visualizzatore | Scrivere bozze e proposte, leggere. | Far eseguire codice a chi approva, ottenere permessi più alti, leggere dati altrui. |
| Editor o amministratore | Pubblicare, anche JavaScript. | Fuori dal modello: sono ruoli di fiducia (vedi §8). |
| Assistente AI con token o OAuth | Le azioni dei permessi del token. | Andare oltre i permessi, pubblicare senza approvazione, essere manipolato da contenuti del sito (prompt injection). |
| Plugin WordPress installato | Girare nella sandbox con i permessi approvati. | Uscire dalla sandbox: sessioni, file, database, rete. |
| Chi controlla la rete o un server esterno | Rispondere alle richieste in uscita del sito. | Servire aggiornamenti falsi, reindirizzare verso indirizzi interni. |
| Chi ottiene un backup | Leggerlo o ripristinarlo altrove. | Leggerne i dati, ripristinarlo manomesso. |

## 4. Confini di fiducia

| Confine | Da dove a dove | Cosa lo protegge |
|---|---|---|
| Visitatore → sito pubblico | Richieste anonime | Router con percorsi esatti e separazione dal pannello (`src/Core/Router.php`, `src/Security/PanelAddress.php`); limiti di frequenza (`src/Security/RateLimiter.php`); CSP pubblica facoltativa (`src/Security/PublicCsp.php`). |
| Browser → pannello | Sessione dell'utente | Autenticazione e verifica in due passaggi (`src/Auth/AuthService.php`, `src/Security/Totp.php`, `src/Auth/Passkeys.php`); cookie `__Host-` con `SameSite=Strict` (`src/Security/SessionManager.php`); token CSRF e controllo dell'origine (`src/Security/Csrf.php`); CSP con nonce e intestazioni (`src/Security/SecurityHeaders.php`); conferma della password per le azioni delicate. |
| Ruolo → azione | Ogni rotta del pannello | Permessi per ruolo controllati dal router per ogni rotta (`src/Users/Roles.php`, `src/Core/App.php`). |
| Contenuto di un autore → browser di chi approva | HTML e codice salvati | Controllo del codice attivo (`src/Pages/ActiveContent.php`, `src/Pages/HtmlScan.php`, `src/Security/ScriptScan.php`); anteprime in iframe `sandbox` senza `allow-same-origin`. |
| Assistente AI → sito | Endpoint `/mcp` | Token con permessi (`src/Mcp/TokenRepository.php`), OAuth 2.1 (`src/OAuth/OAuthServer.php`); le modifiche alle pagine pubblicate diventano proposte; i contenuti restituiti sono marcati come dati (`src/Mcp/Tools.php`). |
| Plugin → nucleo | Codice di terzi nello stesso processo | Sandbox con politica «vietato salvo ammesso» e riscrittura del codice (`src/Wp/Policy.php`, `src/Wp/PluginScanner.php`, `src/Wp/Runtime.php`), tabelle con prefisso proprio (`src/Wp/Wpdb.php`), permessi approvati all'attivazione (`src/Wp/Permissions.php`); `docs/plugin-sandbox.md`. |
| Sito → rete esterna | Richieste in uscita | Filtro degli indirizzi interni e dei redirect (`src/Tools/LinkProbe.php`), verifica TLS esplicita (`CURLOPT_SSL_VERIFYPEER`, `CURLOPT_SSL_VERIFYHOST`). |
| Server degli aggiornamenti → sito | Elenchi e pacchetti | Firma Ed25519 degli elenchi (`src/Update/Signing.php`, `src/Update/Manifest.php`), controllo del pacchetto (`src/Update/Package.php`), backup e ritorno indietro (`src/Update/Updater.php`); `docs/aggiornamenti.md`. |
| Backup → sito | File di backup | Cifratura autenticata (`src/Backup/`), archivi non cifrati rifiutati. |

## 5. Principi di progettazione sicura

Principi di Saltzer e Schroeder, e come sono applicati.

| Principio | Applicazione |
|---|---|
| Economia dei meccanismi | Nessun framework: router, sessioni, CSRF e template sono piccoli e propri, quindi leggibili per intero. Poche dipendenze (`composer.json`). |
| Impostazioni sicure di partenza | Pagine nuove in bozza; modifiche dell'AI come proposte; verifica in due passaggi obbligatoria per gli amministratori; accesso con link via email spento di serie e mai per gli amministratori; sandbox dei plugin con politica «vietato salvo ammesso»; HTML ambiguo di un autore rifiutato invece che interpretato. |
| Mediazione completa | Ogni rotta dichiara se serve l'accesso, quale permesso, se serve il CSRF e la conferma della password: il router lo controlla prima del controller (`src/Core/App.php`). |
| Progettazione aperta | Codice pubblico (GPL-2.0-or-later); la sicurezza non dipende dal segreto dell'algoritmo ma da chiavi (`app_key`, chiave di firma). |
| Separazione dei privilegi | Password più secondo fattore; conferma della password per le azioni delicate; un autore propone e un'altra persona approva. |
| Minimo privilegio | Quattro ruoli con permessi distinti (`src/Users/Roles.php`); token AI con i soli permessi scelti, mai oltre quelli del ruolo; plugin con i soli permessi approvati e gli host dichiarati. |
| Minimo meccanismo comune | Il pannello può stare su un indirizzo proprio, separato dalle pagine del sito; le pagine dei plugin nel pannello hanno un token proprio, valido solo per le azioni dei plugin. |
| Accettabilità psicologica | Messaggi d'errore che spiegano cosa fare; avvisi in dashboard sullo stato di sicurezza (https, 2FA, debug, permessi dei file). |

## 6. Debolezze comuni e contromisure

| Debolezza (CWE) | Contromisura | Codice | Prove |
|---|---|---|---|
| Cross-site scripting (CWE-79) | Escape di ogni valore nei template; controllo del codice attivo degli autori, anche dopo le trasformazioni del sito; CSP con nonce nel pannello. | `src/Core/View.php`, `src/Pages/ActiveContent.php`, `src/Pages/HtmlScan.php`, `src/Security/SecurityHeaders.php` | `tests/Integration/AttackGlobalContentTest.php`, `tests/Unit/TemplateStylesTest.php`; fuzzing settimanale contro Chrome (`.github/workflows/fuzz.yml`, `tools/fuzz-active-content/`) |
| SQL injection (CWE-89) | Solo query con parametri; nomi delle tabelle come segnaposti sostituiti da `Database`. | `src/Core/Database.php` | `tests/Integration/TablePrefixTest.php`, `tests/Integration/Attack056Test.php`; analisi dei flussi di dati di Psalm |
| CSRF (CWE-352) | Token per sessione, controllo dell'origine, cookie `SameSite=Strict`. | `src/Security/Csrf.php`, `src/Security/SessionManager.php` | `tests/Integration/CsrfAndHeadersTest.php`, `tests/Integration/AttackGlobalAuthzTest.php` |
| Controllo degli accessi mancante e IDOR (CWE-862, CWE-639) | Permesso per rotta; controlli di proprietà nei controller. | `src/Core/App.php`, `src/Users/Roles.php` | `tests/Integration/AttackGlobalAuthzTest.php` (matrice di rotte, ruoli e CSRF) |
| Autenticazione debole e forza bruta (CWE-287, CWE-307) | Argon2id; verifica in due passaggi e passkey; limiti di tentativi per account e per rete. | `src/Security/PasswordHasher.php`, `src/Security/Totp.php`, `src/Auth/Passkeys.php`, `src/Security/RateLimiter.php` | `tests/Integration/AttackGlobalAuthTest.php`, `tests/Unit/TotpTest.php`, `tests/Unit/RateLimiterTest.php` |
| Gestione delle sessioni (CWE-384, CWE-613) | ID rigenerato all'accesso; sessioni annullate al cambio di credenziali e dopo un ripristino; i plugin non vedono né il cookie né i dati di sessione. | `src/Security/SessionManager.php`, `src/Auth/AuthService.php`, `src/Wp/Runtime.php` | `tests/Integration/AttackGlobalChainsTest.php` |
| SSRF (CWE-918) | Blocco degli indirizzi interni, anche scritti in forme alternative; redirect seguiti solo dopo un nuovo controllo. | `src/Tools/LinkProbe.php`, `src/Wp/Permissions.php` | `tests/Integration/AttackGlobalSsrfDosTest.php` |
| Upload pericolosi e path traversal (CWE-434, CWE-22) | Estensioni ammesse in elenco; immagini ricodificate; nomi dei file generati dal sito. | `src/Media/MediaService.php` | `tests/Integration/AttackGlobalMediaPluginTest.php`, `tests/Integration/MediaAndUsersTest.php` |
| Iniezione di codice tramite plugin (CWE-94) | Codice dei plugin riscritto e confrontato con la politica «vietato salvo ammesso». | `src/Wp/PluginScanner.php`, `src/Wp/Policy.php` | `tests/Integration/PluginsTest.php`, `tests/Integration/AttackGlobalMediaPluginTest.php`, `tests/Unit/PluginPermissionsScanTest.php` |
| Download di codice senza verifica (CWE-494) | Elenchi delle versioni firmati Ed25519, pacchetto controllato prima dell'installazione, ritorno indietro automatico. | `src/Update/Signing.php`, `src/Update/Manifest.php`, `src/Update/Package.php`, `src/Update/Updater.php` | `tests/Integration/UpdateTest.php`, `tests/Integration/AutoUpdateTest.php`, `tests/Integration/AttackGlobalSystemTest.php`, `tests/e2e/update.sh` |
| Istruzioni nascoste per l'AI (prompt injection) | I contenuti restituiti all'assistente sono marcati come dati; caratteri invisibili resi visibili; le modifiche alle pagine pubblicate diventano proposte. | `src/Mcp/Tools.php`, `src/Mcp/Server.php` | `tests/Integration/AttackGlobalAiTest.php`, `tests/Integration/McpTest.php` |
| Esposizione di informazioni (CWE-200) | Debug spento di serie; errori generici; cartelle interne chiuse dai `.htaccess`. | `public/.htaccess`, `.htaccess` | `tests/Integration/AttackGlobalProductionTest.php`, `tests/Integration/HardeningTest.php` |
| Esaurimento delle risorse (CWE-400) | Limiti di dimensione e di frequenza; tetti giornalieri per i token AI. | `src/Security/RateLimiter.php`, `src/Mcp/Tools.php` | `tests/Integration/AttackGlobalSsrfDosTest.php` |
| Crittografia debole (CWE-327) | libsodium per cifratura e firme; Argon2id per le password. HMAC-SHA1 resta solo nel TOTP, come impone RFC 6238. | `src/Security/Crypto.php`, `src/Update/Signing.php`, `src/Security/Totp.php` | `tests/Unit/SecurityPrimitivesTest.php` |

## 7. Come si verifica

- **A ogni modifica**, in CI (`.github/workflows/ci.yml`): PHPUnit su PHP 8.2–8.5 con SQLite e MariaDB, PHPStan, Psalm con analisi dei flussi di dati (taint), controllo delle licenze (REUSE). CodeQL analizza i workflow (`.github/workflows/codeql.yml`); Scorecard valuta le pratiche del repository (`.github/workflows/scorecard.yml`).
- **Ogni settimana**: OWASP ZAP contro una copia del sito in un container come l'hosting condiviso (`.github/workflows/zap.yml`) e fuzzing del controllo del codice degli autori contro Chrome (`.github/workflows/fuzz.yml`).
- **Prima di ogni rilascio**: giro d'attacco sulle funzioni nuove, su una copia isolata; prima di promuovere una versione al canale Stabile, giro d'attacco su tutto Aktora. I dettagli restano privati finché le correzioni non sono pubblicate; nel repository restano le prove di regressione (`tests/Integration/Attack*Test.php`).
- **Ogni correzione** arriva con una prova che, senza la correzione, fallisce (`CONTRIBUTING.md`).

## 8. Rischi residui e ipotesi

- **Ruoli di fiducia**: editor e amministratori possono pubblicare JavaScript nelle pagine. Aktora lo tiene separato dal pannello solo in https, e meglio se il pannello ha un indirizzo proprio.
- **Sandbox nello stesso processo**: i plugin girano nello stesso processo PHP del sito. La sandbox è stata attaccata più volte, ma è più debole di un processo separato: vanno installati solo plugin di cui ci si fida.
- **Nessun audit indipendente**: tutti i giri d'attacco finora sono stati fatti dal manutentore con l'aiuto di assistenti AI.
- **Un solo manutentore**: vedi `GOVERNANCE.md`.
- **Ipotesi sull'ambiente**: l'hosting tiene separati i siti dei diversi clienti, PHP e il database sono aggiornati, la cartella `storage/` non è servita dal web (i `.htaccess` lo impediscono su Apache; su Nginx va configurato a mano).
- **Chiave di firma**: chi la ottiene può mandare aggiornamenti a tutti i siti. Resta solo sul computer di chi pubblica (`tools/release.php`).

## 9. Manutenzione

Il documento si aggiorna quando cambia un confine di fiducia (una funzione che accetta un nuovo tipo di input, un nuovo attore), quando un giro d'attacco trova una classe di debolezza nuova, o almeno a ogni versione minore.
