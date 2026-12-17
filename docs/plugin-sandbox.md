# Plugin WordPress in ambiente chiuso

Aktora può eseguire plugin WordPress **semplici** dentro uno strato di compatibilità che imita le API di WordPress con codice proprio: Aktora non contiene codice di WordPress.

**Supportati:**
- hook e filtri, shortcode;
- opzioni e Settings API;
- pagine nel pannello e pagine su indirizzi propri (`add_rewrite_rule`);
- `$wpdb`, solo sulle tabelle dei plugin;
- `wp_remote_*`, `wp_mail`;
- script e stili accodati.

**Non supportati:** articoli e tassonomie, widget, blocchi, API REST, cron di WordPress, multisite.

I plugin si caricano come zip dal pannello (Plugin) o via FTP in `storage/plugins/`.

## Negazione predefinita

Il codice del plugin viene analizzato a token e **riscritto** prima di ogni esecuzione (`src/Wp/PluginScanner.php`, `src/Wp/Policy.php`):

- **Funzioni e classi interne di PHP** si usano solo se sono nell'elenco di quelle sicure: stringhe, array, date, JSON, hash…
  - le altre danno errore;
  - quelle chiaramente pericolose (shell, `eval`, rete a basso livello, accesso diretto al database, Reflection, file arbitrari…) impediscono l'attivazione.
- **Chiamate a funzioni scelte durante l'esecuzione** (`$f()`, `call_user_func`, callback) passano dallo stesso controllo.
- **File e richieste:**
  - `include` solo dentro la cartella del plugin, sempre dalla copia riscritta;
  - scrittura di file solo in `storage/plugins-data/{slug}/`;
  - richieste HTTP solo verso IP pubblici;
  - il cookie di sessione del pannello è invisibile ai plugin.
- **Conferma della password**: caricare e attivare un plugin la richiedono. Se i file cambiano, la scansione va ripetuta.

## Permessi

La scansione elenca cosa il plugin chiede di fare oltre a eseguire il proprio codice:

- codice nelle pagine pubbliche;
- richieste dai visitatori;
- pagine e azioni nel pannello;
- rete esterna, verso domini da approvare;
- invio di email;
- database;
- file propri;
- dati degli utenti;
- intestazioni e reindirizzamenti verso altri siti;
- pagine su indirizzi propri.

Un amministratore li approva tutti insieme all'attivazione. Mentre il plugin gira, Aktora sa quale plugin sta eseguendo il codice e **blocca ciò che non è approvato**. Ogni blocco finisce nel registro e nella scheda del plugin. Se i file cambiano, il plugin resta attivo con i permessi già approvati e quelli nuovi restano bloccati finché non vengono approvati. Fonte: `src/Wp/Permissions.php`, `src/Wp/Runtime.php`.

## Database

- Le tabelle dei plugin stanno dentro il prefisso del sito, dopo `wp_`: `$wpdb->prefix` vale `aktora_wp_` in un'installazione normale, e `$wpdb->options` è la tabella delle opzioni dei plugin.
- Ogni query di un plugin viene controllata: si possono nominare solo tabelle con quel prefisso, mai quelle di Aktora, di altre applicazioni o di altri database. Le istruzioni che creano o cambiano tabelle valgono solo su nomi validi.
- Le query dei plugin passano da `Database::raw()`: i segnaposti `{nome}` dell'SQL di Aktora lì restano testo.
- Aktora registra quali tabelle crea ogni plugin. Eliminando il plugin si possono eliminare anche le sue opzioni e le sue tabelle.
- Ogni opzione appartiene al plugin che l'ha creata: le opzioni degli altri plugin si leggono e si cambiano solo con il permesso «database».

Fonte: `src/Wp/Wpdb.php`, `src/Wp/Options.php`, `src/Wp/PluginManager.php`.

## Pagine dei plugin

- **Indirizzi propri** (`add_rewrite_rule`):
  - il plugin risponde solo dove Aktora darebbe «pagina non trovata», solo in GET e HEAD;
  - le risposte non vanno in cache e non vengono indicizzate;
  - alcuni percorsi non sono mai dei plugin: `/admin`, `/install`, `/oauth`, `/mcp`, `/media`, `/assets`, `/cerca`, `/.well-known` e altri.
- **Pannello**: le pagine ricevono il nome della schermata come in WordPress (`toplevel_page_{slug}`…), così i plugin che caricano CSS e JavaScript solo sulla propria pagina funzionano.
- **`exit` e `die`** nel codice di un plugin chiudono solo la parte del plugin, non la risposta di Aktora.
