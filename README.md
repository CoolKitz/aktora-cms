# Aktora

[![CI](https://github.com/CoolKitz/aktora-cms/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/CoolKitz/aktora-cms/actions/workflows/ci.yml)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/18295/badge)](https://www.bestpractices.dev/projects/18295)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/CoolKitz/aktora-cms/badge)](https://scorecard.dev/viewer/?uri=github.com/CoolKitz/aktora-cms)
[![REUSE status](https://api.reuse.software/badge/github.com/CoolKitz/aktora-cms)](https://api.reuse.software/info/github.com/CoolKitz/aktora-cms)
[![Licenza: GPL-2.0-or-later](https://img.shields.io/badge/licenza-GPL--2.0--or--later-blue)](LICENSE)

*[English](README.en.md)*

> [!NOTE]
> **Beta privata dal 15 febbraio al 12 aprile 2027**: 4 posti, gratuita, per chi realizza siti. [Candidati qui](https://aktora.maurovallotti.it/beta).

CMS leggero e attento alla sicurezza per siti scritti in HTML, CSS e JavaScript, anche con l'aiuto di un assistente AI. Si installa via FTP su un normale hosting condiviso.

- **Pagine fatte di codice**, senza temi né costruttori visuali: ogni pagina ha il suo HTML, CSS, JavaScript e head. Le parti comuni sono frammenti riusabili.
- **AI collegata, sotto controllo**: gli assistenti lavorano tramite MCP con i permessi che decidi tu. Le modifiche ai contenuti online diventano proposte da approvare.
- **Sicurezza di base**:
  - verifica in due passaggi obbligatoria per gli amministratori, passkey;
  - conferma della password per le operazioni delicate;
  - Content-Security-Policy;
  - backup cifrati, aggiornamenti firmati con ritorno indietro automatico.
- **Strumenti inclusi**: moduli di contatto, redirect, SEO e dati strutturati, statistiche senza cookie, ricerca, multilingua, importazione da WordPress, plugin WordPress semplici in un ambiente chiuso.

Il pannello parla italiano e inglese: la lingua del sito si sceglie all'installazione (e in Impostazioni), e ognuno può sceglierne un'altra nel proprio profilo. Email e PDF seguono la lingua di chi li riceve; l'assistente AI (MCP) e la sua guida seguono la lingua del sito. Il sito pubblico ha le sue lingue (Strumenti → Multilingua).

> **Stato: beta (0.x).** Aktora è in sviluppo attivo e ogni versione può cambiare il comportamento. Usalo su siti non critici e tieni i backup.

## Requisiti

- PHP 8.2 o successivo, con `pdo` (`pdo_mysql` o `pdo_sqlite`), `mbstring`, `fileinfo`, `gd`, `sodium`; per gli aggiornamenti dal pannello anche `zip` e `curl`.
- MySQL/MariaDB oppure SQLite.
- Apache con `mod_rewrite` (il caso tipico dell'hosting condiviso) o Nginx; https consigliato, e necessario per alcune protezioni.

## Installazione (avvio rapido)

1. Prepara i file: `composer install --no-dev --optimize-autoloader`, oppure usa un pacchetto di rilascio.
2. Carica tutta la cartella nello spazio web, `vendor/` compresa. Se puoi, punta il dominio su `public/`; altrimenti il `.htaccess` principale fa da solo.
3. Apri `https://tuodominio.it/install`. Per provare che lo spazio web è tuo, incolla il codice che trovi nel file `storage/install.key`.
4. Scegli la lingua del pannello in cima alla pagina (Italiano · English), il database e il prefisso delle tabelle (predefinito `aktora_`), poi crea l'amministratore. Al primo accesso attiverai la verifica in due passaggi.
5. Crea la prima pagina: **Contenuti → Pagine → Nuova pagina**, scrivi l'HTML e pubblica. La trovi su `https://tuodominio.it/` seguito dal suo indirizzo.

Hai già un sito Aktora su un altro hosting? Nella stessa pagina scegli «Ripristinalo da un backup».

## Aggiornamenti

Il sito si aggiorna da **Sistema → Aggiornamenti**:
- **elenchi delle versioni** firmati Ed25519 e controllati dal sito;
- **backup** prima di ogni aggiornamento;
- **ritorno indietro** automatico se qualcosa non va.

Esistono due canali: **Anteprima**, con le versioni nuove per prime, e **Stabile**, con quelle già provate. Il servizio di aggiornamento usa una chiave del sito; senza chiave si aggiorna a mano via FTP. Dettagli in [`docs/aggiornamenti.md`](docs/aggiornamenti.md).

## Disinstallazione

Aktora non installa niente fuori dalla sua cartella e dal suo database. Per toglierlo:

1. Se vuoi conservare il sito, scarica prima un backup con password: **Sistema → Backup → Scaricabile**.
2. Cancella via FTP tutta la cartella di Aktora. Dentro `storage/` ci sono media, backup, sessioni e, con SQLite, il database (`storage/aktora.sqlite`); in `config/config.php` ci sono le chiavi del sito.
3. Con MySQL/MariaDB cancella le tabelle con il prefisso scelto all'installazione (predefinito `aktora_`), comprese quelle dei plugin (`aktora_wp_`), oppure l'intero database se era solo per Aktora.
4. Togli il cron, se l'avevi impostato nel pannello dell'hosting, e il sottodominio del pannello, se ne usavi uno.
5. Revoca i collegamenti esterni che avevi creato: il connettore dell'assistente AI (per esempio in claude.ai), il client OAuth di Google, le chiavi di Cloudflare Turnstile.

## Sicurezza

Le funzioni delicate vengono attaccate, con l'aiuto di un assistente AI, su una copia isolata prima di ogni rilascio. Le correzioni hanno prove automatiche che girano su SQLite e su MariaDB.

Limiti dichiarati:
- **nessun audit indipendente**: finora non c'è stato un audit di sicurezza esterno;
- **un solo sviluppatore**: Aktora è il progetto di una persona;
- **JavaScript nelle pagine**: chi ha il ruolo di editor o amministratore può pubblicarlo. Aktora lo tiene separato dal pannello solo in https; quei ruoli vanno dati a persone di fiducia.

Per segnalare una vulnerabilità segui [`SECURITY.md`](SECURITY.md); non aprire issue pubbliche.

## Documentazione

In [`docs/`](docs/README.md):
- architettura e migrazioni;
- plugin in ambiente chiuso;
- aggiornamenti;
- accesso per l'AI (MCP);
- dati trattati e servizi esterni.

## Contribuire

Leggi [`CONTRIBUTING.md`](CONTRIBUTING.md): i commit si firmano con il DCO (`git commit -s`). Chi partecipa accetta il [Codice di condotta](CODE_OF_CONDUCT.md). Le novità di ogni versione sono nel [`CHANGELOG.md`](CHANGELOG.md).

## Licenza e marchio

- **Codice**: [GPL-2.0-or-later](LICENSE). Copyright 2026-present Mauro Vallotti.
- **Componenti di terze parti**: [`THIRD-PARTY-NOTICES.md`](THIRD-PARTY-NOTICES.md).
- **Nome, logo e mascotte**: sono un marchio e non rientrano nella licenza del codice. Le regole d'uso sono in [`TRADEMARK.md`](TRADEMARK.md).
