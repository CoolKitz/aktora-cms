# Aggiornamenti

Un sito Aktora si aggiorna dal pannello (Sistema → Aggiornamenti), senza FTP. Il codice è in `src/Update/`; il server è `update-server/index.php`.

## Chiave e canali

- **Chiave di aggiornamento**: ogni sito ha la sua, data da chi gestisce il server degli aggiornamenti. Il server consegna elenchi e pacchetti solo alle chiavi attive, salvate come impronte SHA-256.
  - Senza chiave, o con una chiave disattivata, il sito continua a funzionare: si fermano solo gli aggiornamenti.
  - Il codice si può sempre aggiornare a mano via FTP, o puntare a un altro server (`update_server` in `config.php`).
- **Canali**:
  - **Anteprima**: le versioni nuove arrivano qui per prime, per le prove;
  - **Stabile**: arrivano dopo essere state provate.

## Firma e controlli

- L'elenco delle versioni di un canale è firmato **Ed25519** da chi pubblica. Il sito lo verifica con le chiavi pubbliche contenute nel suo codice (`src/Update/Signing.php`).
  - Un elenco scaduto, più vecchio di uno già visto o di un altro canale viene rifiutato.
  - Non si installa mai una versione più vecchia di quella presente.
- Il pacchetto deve avere l'impronta SHA-256 scritta nell'elenco firmato. Così chi controllasse il server non potrebbe far installare codice diverso.
- Il pacchetto contiene solo le cartelle del codice: `bin`, `migrations`, `src`, `templates`, `vendor`, `public/assets`, `public/index.php`, i `.htaccess`, `composer.*`.
  - Niente `..`, collegamenti simbolici, file per `config/` o `storage/`; dimensioni limitate.
  - I file aggiunti a `public/` dal proprietario del sito restano.

Fonte: `src/Update/Manifest.php`, `src/Update/Package.php`.

## Rilasci su GitHub e firme

Ci sono due firme diverse, con due scopi diversi.

- **Firma degli aggiornamenti (Ed25519)**: è quella di cui si fidano i siti. Chi la possiede può far installare codice a ogni sito collegato. Per questo la chiave privata resta sul computer di chi pubblica (`tools/release.php publish`) e **non entra mai nella CI**: chiunque potesse avviare o modificare un workflow potrebbe firmare un aggiornamento.
- **Firma Sigstore dei rilasci su GitHub (senza chiavi)**: per ogni tag `v*`, `.github/workflows/release.yml` costruisce il pacchetto (`tools/release.php build`), calcola le impronte SHA-256 (`SHA256SUMS`), genera gli SBOM CycloneDX e firma ogni file con l'identità del workflow (certificato a breve scadenza di Sigstore, registrato nel registro pubblico Rekor). Dimostra solo che quei file sono stati costruiti da quel workflow a partire da quel tag. I siti non la usano.

Il pacchetto del rilascio su GitHub e quello firmato per gli aggiornamenti sono costruiti dallo stesso commit ma in due posti diversi: la loro impronta può differire (date dei file nell'archivio). Per installare a mano vanno bene entrambi.

Verifica di un file del rilascio:

```sh
cosign verify-blob --bundle aktora-X.Y.Z.zip.sigstore.json \
  --certificate-identity "https://github.com/CoolKitz/aktora-cms/.github/workflows/release.yml@refs/tags/vX.Y.Z" \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com aktora-X.Y.Z.zip
sha256sum -c SHA256SUMS
```

## I passi

Un passo per richiesta, per stare nei limiti di tempo degli hosting condivisi, e mai due insieme:

1. scaricamento e controllo dell'impronta;
2. controllo del pacchetto;
3. backup di database e file, con la struttura delle tabelle;
4. sostituzione del codice: per qualche secondo i visitatori vedono «aggiornamento in corso» (503);
5. verifica sulla nuova versione: versione giusta, migrazioni applicate, template e database funzionanti;
6. pulizia.

**Ritorno indietro**:
- Prima della sostituzione il codice attuale scrive uno script di soccorso con un segreto, valido due ore.
- Se la verifica fallisce, la pagina lo usa: rimette il codice precedente e poi il database com'era.
- Dopo un aggiornamento riuscito, «Torna alla versione precedente» fa lo stesso. Le modifiche fatte dopo l'aggiornamento vanno perse e i collegamenti dell'AI vengono revocati.

## Aggiornamenti automatici

- Ogni 12 ore il sito controlla l'elenco e manda un'email per ogni versione nuova.
- **Versioni di correzione** (0.34.0 → 0.34.x): possono installarsi da sole nella finestra notturna scelta. Sul canale Stabile solo 48 ore dopo la loro uscita.
- **Versioni nuove** (0.35…): mai da sole.
- **Se qualcosa va storto:**
  - se la verifica fallisce, il sito torna da solo alla versione precedente e lo comunica via email;
  - se la nuova versione non riesce nemmeno ad avviarsi, è `public/index.php` a rimettere quella precedente.
- **Cosa fa avanzare il lavoro:**
  - un **cron via web** (indirizzo con una chiave segreta, in Aggiornamenti);
  - oppure `php bin/aktora cron` ogni 15 minuti;
  - oppure, senza cron, le visite al sito.

Fonte: `src/Update/AutoUpdater.php`, `src/Http/Controllers/CronController.php`.

## Protocollo del server

| Richiesta | Cosa fa |
|---|---|
| `GET /v1/manifest?channel=…` (con `X-Aktora-Key`) | elenco firmato del canale |
| `GET /v1/package?version=…` | il pacchetto, solo se elencato in un canale permesso alla chiave |
| `POST /v1/report` | stato del sito (vedi `data-processed.md`); si spegne dalle impostazioni |
| `GET /v1/commands` | comandi «Aggiorna ora» per il sito |
| `GET /v1/hub/sites`, `POST /v1/hub/action` | solo per la modalità Hub, con richieste firmate HMAC-SHA256 (ora e codice monouso) |

Fonte: `update-server/index.php`, `src/Update/UpdateClient.php`, `src/Update/Hub.php`.

## Modalità Hub

Nell'installazione di chi pubblica le versioni, la pagina **Siti collegati** mostra lo stato dei siti che usano il server. Da lì si possono:
- creare, sospendere o disattivare le chiavi;
- chiedere «Aggiorna ora» a un sito o a tutti.

L'Hub non firma versioni: la chiave di firma resta sul computer di chi pubblica.

## Pubblicare una versione

`tools/release.php` gira sul computer di chi pubblica e non è nei pacchetti. Comandi:
- `keygen`: crea la chiave di firma, una volta;
- `publish preview "Novità"`: costruisce il pacchetto da `HEAD` e lo elenca nel canale Anteprima;
- `promote <versione>`: porta la versione nel canale Stabile;
- `refresh`: firma di nuovo gli elenchi, che scadono dopo 180 giorni;
- `withdraw <versione>`: ritira la versione dagli elenchi;
- `hub:secret`: crea il segreto della modalità Hub.

La build si ferma se il pacchetto non genera un QR valido o se contiene file con una licenza incompatibile con la GPL-2.0.
