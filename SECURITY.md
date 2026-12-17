# Sicurezza

Grazie per aiutare a tenere sicuri Aktora e i siti che lo usano.

## Come segnalare una vulnerabilità

**Non aprire una issue pubblica, una discussione o una pull request** per una vulnerabilità. Usa un canale privato:

- **GitHub Private Vulnerability Reporting**: scheda *Security* del repository → *Report a vulnerability*;
- **email**: mauro.vallotti@gmail.com, con oggetto che inizia con `[Aktora sicurezza]`.

Scrivi in italiano o in inglese. Se puoi, includi:

- la versione di Aktora (Sistema → Aggiornamenti, o `src/Core/App.php`) e il database (MySQL/MariaDB o SQLite);
- i passi per riprodurre il problema e cosa permette di fare;
- il ruolo dell'utente necessario (nessuno, autore, editor, amministratore) o il permesso di un plugin o di un token per l'AI;
- una proposta di correzione, se ne hai una.

## Cosa succede dopo

Aktora è sviluppato da una sola persona. I tempi indicati sono obiettivi, non garanzie:

| Passo | Entro |
|---|---|
| Conferma di ricezione e prima valutazione (riproducibile? quanto è grave?) | 7 giorni di calendario |
| Correzione pubblicata, gravità alta o critica | 30 giorni dalla conferma |
| Correzione pubblicata, gravità media o bassa | nella versione successiva, di solito entro 90 giorni |

Ti terrò informato a ogni passo. Se il problema non viene accettato come vulnerabilità, ti spiegherò perché.

## Divulgazione coordinata

- Ti chiedo di non rendere pubblici i dettagli finché la correzione non è disponibile, e comunque per non più di **90 giorni** dalla segnalazione, salvo accordi diversi.
- Quando la correzione esce, la versione è annunciata nel `CHANGELOG.md` e, se serve, in un avviso di sicurezza del repository.
- Se lo desideri, sarai ringraziato per nome nell'avviso.
- Le ricerche fatte in buona fede, rispettando queste regole e senza danneggiare dati o persone, non saranno oggetto di azioni da parte del progetto.

## Versioni supportate

Aktora è in beta (versioni 0.x). Le correzioni di sicurezza escono come nuove versioni dei canali di aggiornamento:

| Versione | Supportata |
|---|---|
| Ultima versione del canale **Stabile** | sì |
| Ultima versione del canale **Anteprima** | sì |
| Versioni precedenti | no: aggiorna all'ultima |

## Perimetro

**Dentro il perimetro**: il codice di questo repository, per esempio:

- pannello, accesso, verifica in due passaggi e passkey, ruoli e permessi;
- pagine pubbliche, moduli, media, backup;
- ambiente chiuso dei plugin WordPress e i suoi permessi;
- accesso per l'AI (MCP, token, OAuth);
- aggiornamenti dal pannello e firma dei pacchetti;
- installazione, ripristino, cambio di dominio.

**Fuori dal perimetro**:

- i plugin di terze parti, salvo quando riescono a uscire dall'ambiente chiuso o ad andare oltre i permessi approvati: questo invece interessa molto;
- l'HTML e il JavaScript che un utente con il ruolo di editor o amministratore scrive nelle pagine (vedi i limiti dichiarati nella documentazione);
- configurazioni sbagliate dell'hosting, del server web o del database;
- attacchi di negazione del servizio basati sul volume, ingegneria sociale, accesso fisico ai dispositivi;
- vulnerabilità già note e pubblicate delle dipendenze: segnalale anche al loro progetto; a noi interessa se Aktora le rende sfruttabili;
- i servizi gestiti dal progetto, come il sito web e il server degli aggiornamenti: puoi segnalare problemi allo stesso indirizzo, ma non fare test invasivi né automatici su di essi.
