# Dati trattati e servizi esterni

Cosa conserva un sito Aktora, cosa manda a servizi di altri e quando. Serve a chi installa Aktora per scrivere la propria informativa privacy e il registro dei trattamenti. Non è un'informativa pronta né una consulenza legale.

Ogni voce indica il file di codice da cui è ricavata. I nomi delle tabelle sono scritti senza prefisso (`users` = `aktora_users` in un'installazione normale). I punti non chiari sono segnati con **Da verificare**.

## 1. Dati conservati sul server del sito

### Persone che usano il pannello
| Dato | Dove | Note | Fonte |
|---|---|---|---|
| Email, nome utente, ruolo, stato, date di creazione e ultimo accesso | tabella `users` | | `migrations/001_initial.php` |
| Password | `users.password_hash` | solo l'impronta Argon2id | `src/Security/PasswordHasher.php` |
| Segreto e codici della verifica in due passaggi | `users.totp_secret`, `recovery_codes` | il segreto è cifrato con la chiave dell'installazione | `migrations/001_initial.php`, `src/Http/Controllers/AuthController.php` |
| Passkey | tabella `passkeys` | chiave pubblica e impronta della credenziale, nome scelto dalla persona, dominio | `migrations/029_passkeys.php`, `035_passkey_rp.php` |
| Account Google collegato | `users.google_sub`, `google_email` | solo se si usa l'accesso con Google | `migrations/020_google_login.php` |
| Preferenze del pannello | `users.theme`, `appearance` | | `migrations/026_panel_theme.php` |
| Inviti, reimpostazioni della password, link di accesso | tabelle `user_invites`, `password_resets`, `login_links` | solo impronte dei codici, con scadenza | `migrations/013_password_resets.php`, `020_google_login.php`, `031_login_links.php` |
| Sessioni | file in `storage/sessions/` | cookie di sessione solo per il pannello | `src/Security/SessionManager.php` |
| Token per l'AI e app collegate (OAuth) | tabelle `api_tokens`, `oauth_*` | token salvati solo come impronta; nome, permessi, ultimo uso | `migrations/005_ai_access.php`, `006_oauth.php` |

### Registro attività (`audit_log`)
Ogni azione nel pannello e via MCP: chi, cosa, quando, **IP** e **browser** (user agent).
- Gli eventi di sicurezza (accessi, OAuth, MCP, reimpostazioni) tengono l'IP completo.
- Con «Anonimizza l'IP» acceso (predefinito), l'invio di un modulo nel registro ha l'IP ridotto e nessun browser.
- Il registro si cancella dopo **365 giorni** (`audit_retention_days`, modificabile; 0 = mai).

Fonte: `migrations/001_initial.php`, `src/Audit/AuditLog.php`, `src/Core/Maintenance.php`, `migrations/030_anonymize_form_audit.php`.

### Visitatori del sito
| Dato | Dove | Note | Fonte |
|---|---|---|---|
| Messaggi dei moduli di contatto | `form_submissions` | i campi del modulo, IP, browser; con «Anonimizza l'IP» (predefinito) IP ridotto e nessun browser; cancellazione automatica dopo i giorni scelti (`form_retention_days`, predefinito: mai) | `migrations/002_forms.php`, `src/Forms/`, `src/Core/Maintenance.php` |
| Statistiche | `stats_days`, `stats_pages`, `stats_dims`, `stats_visits`, `stats_views` | **senza cookie**. Le visite della stessa persona nello stesso giorno sono collegate da un'impronta di IP e browser calcolata con un sale che cambia ogni giorno; IP e browser non sono salvati. Le singole visite si cancellano dopo 7 giorni (`Stats::VISIT_DAYS`); restano i totali | `src/Tools/Stats.php` |
| Limiti di frequenza (accessi, moduli, ricerche) | `rate_limits` | impronte HMAC dell'IP (un IPv6 conta come il suo blocco /64), non reversibili; cancellate dopo 24 ore | `src/Security/RateLimiter.php`, `src/Core/Maintenance.php` |
| Indirizzi non trovati (404) | `not_found` | percorso richiesto, pagina di provenienza, numero e date | `migrations/012_redirects.php` |
| Segnalazioni della Content-Security-Policy | `csp_reports` | tipo di blocco, indirizzo bloccato, pagina, date | `migrations/025_csp_reports.php` |
| Visite dei crawler | `crawler_hits` | nome del bot, giorno, ultima pagina | `migrations/017_crawlers.php`, `src/Seo/Crawlers.php` |
| Pagine protette da password | cookie firmato sul browser del visitatore, 30 giorni | solo per chi apre una pagina protetta | `src/Tools/PageAccess.php` |

Le pagine pubbliche di Aktora **non impostano cookie per le visite**. Gli strumenti di monitoraggio e marketing possono farlo dopo il consenso (punto 3). Fonte: `src/Http/Controllers/PublicController.php`, `src/Tracking/Tracking.php`.

### Altro
- **Contenuti e file** (pagine, revisioni, media, frammenti, moduli, impostazioni): tabelle del database e `storage/media/`.
- **Backup**: database e file, cifrati con libsodium (chiave dell'installazione, o password per quelli scaricabili), in `storage/backups/`. Fonte: `src/Backup/`.
- **Registro degli errori**: `storage/logs/`, con messaggi d'errore e indirizzi delle pagine richieste. Fonte: `src/Core/Logger.php`, `src/Core/App.php`. **Da verificare**: non ho trovato IP nelle voci del registro, ma il controllo non copre ogni messaggio.

### Diritti delle persone
Il pannello cerca i dati di una persona (per email), li esporta in JSON (diritto di accesso) e li cancella (diritto all'oblio). Fonte: `src/Http/Controllers/PrivacyController.php`.

## 2. Chiamate del server verso servizi esterni

Aktora non chiama nessun servizio esterno finché non viene configurato, salvo quelli segnati come «attivo di serie».

| Servizio | Quando | Cosa manda | Fonte |
|---|---|---|---|
| **Server degli aggiornamenti** (predefinito `Brand::UPDATE_SERVER`, cambiabile in `config.php`) | **attivo di serie** con una chiave di aggiornamento: controllo ogni 12 ore e scaricamento dei pacchetti | chiave del sito e versione (intestazioni `X-Aktora-Key`, `X-Aktora-Version`) | `src/Update/UpdateClient.php`, `src/Update/Updater.php` |
| | stesso controllo, con «Manda lo stato del sito» acceso (predefinito; si spegne in Aggiornamenti → Impostazioni) | rapporto: versione, PHP (senza l'ultimo numero), tipo e versione del database, **nome e indirizzo del sito**, canale, aggiornamenti automatici e loro orario, data dell'ultimo backup e dell'ultimo cron, esito dell'ultimo aggiornamento. Niente utenti, contenuti o email | `src/Update/Updater.php` (`report()`) |
| | ogni mezz'ora al massimo, se il sito accetta i comandi (predefinito) | richiesta dei comandi «Aggiorna ora» | `src/Update/Updater.php` (`commands()`) |
| **Hub** (solo nell'installazione di chi pubblica le versioni) | apertura della pagina «Siti collegati» e azioni sulle chiavi | richieste firmate al server degli aggiornamenti | `src/Update/Hub.php` |
| **Cloudflare Turnstile** (`challenges.cloudflare.com`) | solo se configurato (chiave del sito e segreta) | verifica anti-bot: il segreto e il codice del widget. Per **accesso, password dimenticata e link di accesso al pannello** anche **l'IP** di chi entra; per i **moduli pubblici** l'IP **non** viene mandato | `src/Forms/Turnstile.php`, `src/Http/Controllers/AuthController.php`, `LoginLinkController.php`, `FormSubmitController.php` |
| **Google** (`accounts.google.com`, `oauth2.googleapis.com`) | solo se l'accesso con Google è configurato e una persona lo usa | lo scambio del codice OAuth; Aktora riceve identificativo ed email dell'account | `src/Auth/GoogleLogin.php` |
| **Google Places API** (`places.googleapis.com`) | solo con lo strumento Recensioni Google acceso | chiave API, identificativo dell'attività o testo cercato, lingua | `src/Tools/Reviews.php` |
| **IndexNow** (`api.indexnow.org`) | spento di serie; acceso, a ogni pubblicazione | indirizzi delle pagine cambiate, chiave IndexNow | `src/Seo/IndexNow.php` |
| **Siti collegati dalle pagine** | strumento «Link rotti», controllo settimanale (acceso dall'amministratore) | richieste ai link esterni presenti nelle pagine, solo verso IP pubblici, con user agent `… link checker` | `src/Tools/LinkProbe.php`, `src/Tools/LinkChecker.php` |
| **Sito WordPress da importare** | solo durante un'importazione avviata da un amministratore | richieste all'API del sito indicato, con la password per le applicazioni se fornita (tenuta solo nella sessione, cifrata) | `src/Import/WpRestImport.php`, `src/Import/SafeFetcher.php` |
| **Server SMTP** | se configurato, per ogni email (notifiche, inviti, moduli, avvisi) | i messaggi e i loro destinatari | `src/Forms/Mailer.php`, `src/Core/App.php` |
| **Domini approvati per i plugin** | solo se un plugin installato ha il permesso «rete esterna» | ciò che il plugin manda, verso i soli domini approvati dall'amministratore | `src/Wp/functions.php` (`wp_remote_*`), `src/Wp/Permissions.php` |
| **Assistenti AI** (client MCP) | sono loro a collegarsi al sito, con un token o OAuth | ricevono i contenuti richiesti nei limiti dei permessi; Aktora non chiama servizi di AI | `src/Mcp/`, `src/OAuth/` |

## 3. Servizi caricati nel browser del visitatore

Non passano dal server di Aktora: è il browser del visitatore a collegarsi.

| Servizio | Quando | Fonte |
|---|---|---|
| Cloudflare Turnstile (script) | nei moduli e nelle pagine di accesso, se configurato | `src/Forms/FormFields.php`, `src/Core/App.php` |
| Google Analytics 4, Google Tag Manager, Meta Pixel, LinkedIn Insight, Microsoft Clarity | solo se configurati in «Monitoraggio e pixel», **dopo il consenso** della categoria scelta | `src/Tracking/Tracking.php` |
| iubenda | se scelto come gestore del consenso | `src/Tracking/Tracking.php` |
| YouTube (`youtube-nocookie.com`), Vimeo, Google Maps | negli strumenti video e mappe, **dopo il consenso** (prima un riquadro segnaposto) | `src/Tools/Tools.php`, `src/Security/PublicCsp.php` |
| Contenuti scritti dagli autori del sito | qualsiasi script, font o immagine esterna inseriti in pagine e frammenti: dipendono da chi gestisce il sito | — |

## Punti da verificare

- **Registro degli errori**: verificare che nessun messaggio contenga dati personali (punto 1).
- **Server degli aggiornamenti**: conserva i rapporti dei siti. Quanto a lungo dipende da chi gestisce il server (`update-server/index.php` tiene l'ultimo rapporto per chiave); va scritto nell'informativa del servizio di aggiornamento.
