# Contribuire ad Aktora

Grazie per il tuo interesse. Aktora è un progetto piccolo, sviluppato da una persona, e ogni aiuto conta: segnalazioni, prove, documentazione, codice.

- **Vulnerabilità**: non aprire issue pubbliche, segui `SECURITY.md`.
- **Comportamento**: chi partecipa accetta il `CODE_OF_CONDUCT.md`.
- **Lingua**: issue, discussioni e messaggi dei commit in italiano o in inglese. Nel codice identificatori e commenti sono in inglese; i testi che leggono le persone (pannello, email, messaggi d'errore) sono in italiano.

## Prima di scrivere codice

Per una modifica grande, o una funzione nuova, apri prima una issue e descrivi cosa vuoi fare: si evita lavoro che poi non entra. Alcune scelte del progetto sono fisse e non vengono riaperte:

- niente temi né costruttori visuali di pagina;
- niente commenti sul sito ed e-commerce;
- niente framework PHP;
- l'AI si collega solo tramite MCP, senza chiavi API nel CMS.

## Developer Certificate of Origin (DCO)

Ogni commit deve essere **firmato** con il [Developer Certificate of Origin 1.1](https://developercertificate.org/). Con la firma dichiari che hai il diritto di inviare quel codice con la licenza del progetto (GPL-2.0-or-later). Non serve firmare un contratto (CLA).

La firma è una riga in fondo al messaggio del commit:

```
Signed-off-by: Nome Cognome <tua@email.example>
```

Git la aggiunge da solo con l'opzione `-s`:

```sh
git commit -s -m "Descrizione della modifica"
```

Nome ed email sono quelli di `git config user.name` e `git config user.email`: usa il tuo nome reale e un indirizzo a cui rispondi. Se hai dimenticato la firma, rimedia così:

- **sull'ultimo commit**: `git commit --amend -s --no-edit`;
- **su più commit**: `git rebase --signoff main`.

Le pull request senza la firma su tutti i commit non possono essere accettate.

## Codice scritto con assistenti AI

Parte del codice di Aktora, comprese molte prove automatiche, è stata scritta con l'aiuto di assistenti AI. Questi commit hanno una riga `Co-Authored-By` che lo dichiara. L'autore del progetto rivede ogni modifica, la prova e ne risponde.

Anche tu puoi usare un assistente, alle stesse condizioni:

- capisci e rivedi tutto quello che invii;
- la firma DCO vale anche per quel codice;
- dichiaralo nella pull request.

## Preparare l'ambiente

Servono PHP 8.2 o successivo (con `pdo`, `mbstring`, `fileinfo`, `gd`, `sodium`) e Composer. Per alcune prove servono anche Docker, Node.js 22 e Google Chrome.

```sh
composer install
```

Per provare il pannello in locale con SQLite:

```sh
php -S localhost:8000 -t public public/index.php
```

Poi apri `http://localhost:8000/install`. Il codice di installazione si trova in `storage/install.key`.

## Prove e analisi statica

Prima di aprire una pull request tutto deve essere verde:

```sh
vendor/bin/phpunit                          # tutte le prove, su SQLite
tests/mariadb.sh                            # le stesse prove su MariaDB (serve Docker)
vendor/bin/phpstan analyse                  # analisi statica (livello 6)
vendor/bin/psalm                            # analisi statica e dei flussi di dati (taint)
vendor/bin/phpcs                            # stile del codice (PSR-12, regole in phpcs.xml)
reuse lint                                  # licenze e copyright di ogni file (https://reuse.software)
```

La CI misura anche la copertura delle prove con PCOV e si ferma sotto l'80% delle istruzioni. In locale, con PCOV installato:

```sh
vendor/bin/phpunit --coverage-clover build/clover.xml && php tools/coverage-check.php build/clover.xml 80
```

Altre prove:

- **Aggiornamento dal pannello**: `tests/e2e/update.sh <versione di partenza>` prova un aggiornamento completo in un Chrome vero. Serve chi pubblica le versioni, perché richiede la chiave di firma: non serve per una pull request normale.
- **Pacchetto riproducibile**: `php tools/release.php build` costruisce lo zip del commit corrente con le date dei file fissate a quella del commit; due build dello stesso commit, con le stesse versioni di Composer e libzip, danno lo stesso SHA-256. La CI lo controlla a ogni modifica (job «Pacchetto riproducibile»).
- **Editor di codice del pannello**: se tocchi `resources/editor/`, ricostruisci `public/assets/editor.js` con `npm ci && npm run build` dentro `resources/editor`. La build riporta in fondo al file gli avvisi di licenza dei pacchetti inclusi.

Una correzione arriva con la prova che, senza la correzione, fallisce. Una funzione nuova arriva con le sue prove, comprese quelle di sicurezza: permessi per ruolo, input ostili, CSRF.

## Stile del codice

Lo standard è **[PSR-12](https://www.php-fig.org/psr/psr-12/)**, controllato da PHP_CodeSniffer con le regole di `phpcs.xml`; la CI si ferma se il controllo non passa. `vendor/bin/phpcbf` corregge da solo quasi tutto. Le eccezioni a PSR-12 sono cinque:

- nessuna riga vuota tra il tag `<?php` e l'intestazione SPDX (`PSR12.Files.FileHeader`);
- nessun limite di lunghezza delle righe, che in PSR-12 è solo un consiglio: HTML, SQL e messaggi restano su una riga (`Generic.Files.LineLength`);
- nomi dei metodi liberi nelle prove (`PSR1.Methods.CamelCapsMethodName`);
- più classi nello stesso file, per le classi di supporto delle prove (`PSR1.Classes.ClassDeclaration`);
- punti d'ingresso e strumenti che dichiarano ed eseguono nello stesso file (`PSR1.Files.SideEffects`).

Restano fuori dal controllo i template (`templates/`, HTML con PHP) e i plugin di prova in `tests/fixtures/`, che imitano plugin WordPress veri. `WP_Error` e `WP_User` in `src/Wp/functions.php` hanno i nomi delle classi di WordPress.

Oltre allo standard:

- `declare(strict_types=1);` e intestazione SPDX in ogni file PHP:
  ```php
  <?php
  // SPDX-FileCopyrightText: 2026-present Mauro Vallotti
  // SPDX-License-Identifier: GPL-2.0-or-later
  declare(strict_types=1);
  ```
  Nei file nuovi scritti da te, aggiungi una riga `SPDX-FileCopyrightText` con il tuo nome.
- **Classi**: `final` dove possibile, tipi espliciti, nessuna dipendenza nuova senza discuterne prima.
- **SQL**: solo con parametri (`?`), mai con valori concatenati. Le tabelle si scrivono come segnaposti (`{pages}`), che `Database` sostituisce con il nome con il prefisso; una prova fallisce se nell'SQL resta un nome senza segnaposto.
- **Template**: ogni valore stampato passa da `$e(...)`; niente `onclick=` o script in linea, perché il pannello ha una Content-Security-Policy rigorosa.
- **Nome del prodotto**: viene da `Aktora\Core\Brand`, mai scritto a mano nei testi.
- **Dati derivati** (copie di immagini, cache, righe di supporto): si eliminano insieme all'oggetto da cui nascono, senza lasciare righe o file orfani.

## Scrivere una migrazione

Le modifiche al database sono file in `migrations/`, con un numero progressivo: `038_nome_breve.php`. Ogni file restituisce una funzione:

```php
<?php
// SPDX-FileCopyrightText: 2026-present Nome Cognome
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $columns = $mysql
        ? array_column($db->fetchAll("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{pages}'"), 'name')
        : array_column($db->fetchAll('PRAGMA table_info({pages})'), 'name');
    if (!in_array('summary', $columns, true)) {
        $db->exec('ALTER TABLE {pages} ADD COLUMN summary TEXT NULL');
    }
};
```

Le regole:

- **Funziona su MySQL/MariaDB e su SQLite**: le prove girano su entrambi.
- **Si può eseguire più volte senza danni**: controlla prima che colonne, indici o tabelle non esistano già. Le migrazioni ripartono dopo il ripristino di un backup vecchio o dopo un aggiornamento annullato.
- **Tabelle e indici con i segnaposti**: `CREATE TABLE IF NOT EXISTS {nome}`, `CREATE INDEX {idx_nome} ON {nome} (...)`.
- **Mai modificare una migrazione già pubblicata**: per correggerla se ne scrive una nuova.
- **Gli aggiornamenti dal pannello sono reversibili**: una migrazione che rinomina o elimina dati va discussa prima.

Le migrazioni si applicano da sole alla prima richiesta dopo l'aggiornamento, oppure con `php bin/aktora migrate`.

## Pull request

- Una modifica per pull request, con una descrizione di cosa cambia e perché.
- **Prove automatiche**: ogni funzione nuova e ogni correzione arriva con le sue prove in `tests/` (una correzione, con una prova che fallisce senza di essa).
- Prove e analisi statica verdi, `reuse lint` compreso: la CI (`.github/workflows/ci.yml`) le ripete su PHP 8.2–8.5, SQLite e MariaDB, e controlla la firma DCO di ogni commit.
- Commit firmati (`git commit -s`).
- Se la modifica cambia qualcosa che le persone vedono o usano, aggiorna la sezione «Non ancora pubblicato» del `CHANGELOG.md`.

I contributi vengono distribuiti con la licenza del progetto, GPL-2.0-or-later.
