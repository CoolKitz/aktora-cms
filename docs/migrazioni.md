# Migrazioni del database

Le modifiche al database sono file PHP numerati in `migrations/` (`001_initial.php`, `002_forms.php`…). `Core\Migrator` li applica in ordine e annota quelli fatti nella tabella `{migrations}`.

## Quando si applicano

- **Installazione**: tutte.
- **Dopo un aggiornamento dal pannello**: nel passo di verifica, prima di dichiarare riuscito l'aggiornamento.
- **Dopo un aggiornamento via FTP**: da sole alla prima richiesta (`App::ensureSchema`). Un piccolo file in `storage/cache/` ricorda l'ultima migrazione applicata, così il controllo costa una lettura per richiesta.
- **Dopo il ripristino di un backup**: quelle più recenti del backup.
- **A mano**: `php bin/aktora migrate`.

## Come si scrive

Vedi l'esempio e le regole in `CONTRIBUTING.md`. In breve:

- il file restituisce `static function (Database $db): void`;
- funziona su MySQL/MariaDB e su SQLite: `$db->driver()` dice quale;
- si può eseguire più volte senza danni: controlla colonne, indici e tabelle prima di crearli;
- tabelle e indici si scrivono con i segnaposti: `{pages}`, `{idx_pages_slug}`;
- una migrazione già pubblicata non si modifica più.

## Installazioni precedenti alla 0.56

Prima della 0.56 le tabelle non avevano prefisso. Quando la configurazione non nomina un prefisso, `Migrator::adoptLegacy()` rinomina le tabelle dell'installazione con il prefisso `aktora_` prima di qualsiasi migrazione. Lo fa solo se la tabella `migrations` è davvero di Aktora, per non toccare quella di altre applicazioni come Laravel.

Se nel database ci sono già tabelle `aktora_` di un altro sito, si ferma senza toccare nulla: l'aggiornamento torna alla versione precedente e il pannello lo spiega.

## Backup e versioni

I backup salvano le tabelle con i nomi senza prefisso: si ripristinano anche in un'installazione con un prefisso diverso. Un backup fatto da una versione più recente del codice installato viene rifiutato: prima si aggiorna il codice.
