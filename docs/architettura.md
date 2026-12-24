# Architettura

Aktora è un'applicazione PHP senza framework. Gira su hosting condiviso (Apache con `mod_rewrite`, o Nginx) con MySQL/MariaDB oppure SQLite, e non richiede riga di comando né Node.js in produzione.

## Cartelle

```
public/      radice web: index.php (unico punto d'ingresso), asset del pannello
src/         codice (PSR-4, namespace Aktora\, il nome storico del progetto: vedi TRADEMARK.md)
templates/   template del pannello e delle pagine di sistema
migrations/  modifiche al database, numerate
bin/aktora    riga di comando: migrate, user:create, user:reset-2fa, cache:clear, backup:*, cron…
config/      config.php, scritto dall'installazione (esempio: config/config.example.php)
storage/     media, cache, log, sessioni, backup, plugin: mai serviti direttamente dal web
resources/   sorgenti dell'editor di codice (CodeMirror), compilati in public/assets/editor.js
update-server/  il server degli aggiornamenti (un file PHP)
tools/       strumenti per chi pubblica le versioni
tests/       prove automatiche (PHPUnit) e prova dell'aggiornamento in un browser vero
```

Se il pannello dell'hosting non permette di puntare il dominio su `public/`, il `.htaccess` della radice reindirizza lì e blocca `src/`, `config/`, `storage/` e le altre cartelle.

## Come risponde a una richiesta

1. `public/index.php` controlla se è in corso un aggiornamento (pagina «aggiornamento in corso» con risposta 503, ritorno indietro automatico se la nuova versione non parte) e poi crea `Core\App`.
2. `App::handle()`:
   - applica le migrazioni in attesa (`ensureSchema`);
   - controlla l'isolamento tra pagine pubbliche e pannello (`isolationGuard`);
   - instrada con `Core\Router` verso un controller di `src/Http/Controllers/`.
3. Le pagine pubbliche (`PublicController`) passano da cache, redirect e pagine dei plugin. Sono composte da `Pages\PageRenderer`: HTML, CSS, JS e head della pagina, più frammenti, moduli, stile del sito e strumenti.
4. Il pannello (`/admin/…`) richiede sessione, verifica in due passaggi per i ruoli che la prevedono, token CSRF e permessi del ruolo (`Users\Roles`).

## Database

- `Core\Database` avvolge PDO. Nelle query le tabelle si scrivono come segnaposti, `{pages}`, sostituiti con il nome completo del prefisso dell'installazione (`aktora_pages`). Una prova automatica fallisce se nell'SQL resta un nome senza segnaposto.
- Il prefisso si sceglie all'installazione. Più siti Aktora, o altre applicazioni, possono condividere un database.
- `Database::raw()` esegue l'SQL così com'è: lo usa solo il `$wpdb` dei plugin, dove `{users}` deve restare testo.
- Backup e aggiornamenti toccano solo le tabelle dell'installazione (`Core\Migrator::ownTables`).

## Sicurezza: dove si trova

| Cosa | Dove |
|---|---|
| Password (Argon2id), verifica in due passaggi, passkey, accesso con Google o con un link | `src/Auth/`, `src/Security/` |
| Sessione, CSRF, Content-Security-Policy con nonce del pannello, limiti di frequenza | `src/Security/`, `src/Core/App.php` |
| Ruoli e permessi | `src/Users/Roles.php` |
| Conferma della password per le operazioni delicate | `AuthService::hasSudo` e i controller |
| Isolamento pagine/pannello (Fetch Metadata, COOP, indirizzo separato facoltativo) | `App::isolationGuard`, `src/Security/PanelAddress.php` |
| Content-Security-Policy delle pagine pubbliche | `src/Security/PublicCsp.php` |
| Caricamento e ricodifica dei media | `src/Media/` |
| Plugin WordPress in ambiente chiuso | `src/Wp/` (vedi `plugin-sandbox.md`) |
| Accesso per l'AI | `src/Mcp/`, `src/OAuth/` (vedi `mcp.md`) |
| Aggiornamenti firmati | `src/Update/` (vedi `aggiornamenti.md`) |

**Limite dichiarato**: chi ha il ruolo di editor o amministratore può scrivere JavaScript nelle pagine pubbliche. Aktora lo tiene lontano dal pannello (solo in https), ma quei ruoli vanno dati a persone di fiducia.

## Lingue del pannello

I testi del pannello sono scritti in italiano, e l'italiano è la chiave: `$e($t('Pagina salvata.'))` nei template, `PanelText::t('…', ['nome' => $v])` nel codice, `T('…')` nel JavaScript del pannello (`src/I18n/PanelText.php`). Le traduzioni stanno in `src/I18n/lang/en/*.php` (dentro `src/`, perché gli aggiornamenti dal pannello sostituiscono solo le cartelle del codice), quelle del JavaScript in `src/I18n/lang/en/js.php`, che la pagina riceve in `#aktora-text`. Una traduzione mancante mostra l'italiano, mai un codice. `tests/Unit/PanelTextTest.php` fallisce se un testo non ha la traduzione, se i segnaposto non coincidono o se una traduzione non è più usata.

La lingua di una richiesta è quella dell'utente collegato (Profilo), altrimenti quella del sito (Impostazioni, scelta all'installazione); l'MCP usa sempre quella del sito. Le email si scrivono nella lingua di chi le riceve (`PanelText::inLanguage()`). I testi per i visitatori del sito pubblico sono un'altra cosa: `src/I18n/SiteText.php` e lo strumento Multilingua.

## Identità del prodotto

Nome, cartella del marchio, server degli aggiornamenti predefinito e User-Agent stanno in `src/Core/Brand.php`. Lo stesso file elenca i valori che non si possono cambiare senza una migrazione: namespace, prefissi, cookie, intestazioni del protocollo. Vedi anche `TRADEMARK.md`.

## Riga di comando

`php bin/aktora` senza argomenti elenca i comandi. I principali:
- `migrate` applica le migrazioni;
- `user:create` crea un utente;
- `user:reset-2fa` azzera la verifica in due passaggi di un utente;
- `backup:create`, `backup:restore`;
- `maintenance:run` esegue subito la manutenzione giornaliera (il backup automatico solo se oggi non è ancora stato fatto);
- `cron`, per i lavori periodici e gli aggiornamenti automatici.

**Manutenzione giornaliera** (`src/Core/Maintenance.php`: conservazione dei dati, pulizie, email dell'Hub, backup automatico). Gira al massimo **una volta per giorno di calendario, nel fuso orario del sito**, non ogni 24 ore piene: la fa partire la prima occasione del giorno, cioè una visita al pannello, `bin/aktora cron` o il cron web. Così un cron dell'hosting che chiama una volta al giorno (per esempio alle 3) non salta un giorno se il giorno prima la manutenzione è partita da una visita alle 15, se arriva qualche secondo in anticipo o se il giorno ha 23 ore (ora legale). La presa è atomica (`maintenance_last`, confronto e scrittura in una sola istruzione): due richieste contemporanee non la fanno partire due volte. Il backup automatico segue la stessa regola con un'impostazione sua (`backup_auto_last`): i backup manuali e quelli fatti prima di un aggiornamento aggiornano solo «Ultimo backup» (`backup_last`) e non lo sostituiscono. Nei siti aggiornati da una versione precedente, che non hanno ancora `backup_auto_last`, il valore si ricava una volta dall'archivio automatico più recente, così il giorno dell'aggiornamento non si aggiunge un secondo backup automatico. Le rotazioni non cambiano: si conservano `backup_keep` backup automatici e gli ultimi 5 fatti prima di un aggiornamento.
