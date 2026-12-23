<!--
SPDX-FileCopyrightText: 2026-present Mauro Vallotti
SPDX-License-Identifier: GPL-2.0-or-later
-->

# Governance di Aktora

Come si prendono le decisioni in Aktora, chi ha quale ruolo e cosa deve fare.

## Modello

Aktora è sviluppato da una persona. Il **manutentore** decide sulla direzione del progetto, su cosa entra nel codice e su quando esce una versione. Le decisioni si prendono in pubblico, nelle issue e nelle pull request del repository, salvo le segnalazioni di sicurezza, che restano private finché la correzione non è pubblicata ([`SECURITY.md`](SECURITY.md)).

Quando le persone che contribuiscono con continuità diventeranno più di una, questo documento cambierà: il modello e i ruoli nuovi verranno scritti qui prima di essere applicati.

## Come si decide

- **Proposte e problemi**: si aprono come issue. Il manutentore risponde, chiede chiarimenti e decide se e quando farle; la decisione e il motivo restano scritti nella issue.
- **Modifiche al codice**: arrivano come pull request, con la firma DCO ([`CONTRIBUTING.md`](CONTRIBUTING.md)) e tutti i controlli automatici verdi. Il manutentore le rivede e le unisce, chiede modifiche o le chiude spiegando perché.
- **Cambiamenti grandi** (una funzione nuova, un cambio di comportamento, una dipendenza nuova): prima si discutono in una issue, poi si scrive il codice.
- **Direzione del progetto**: è scritta in [`ROADMAP.md`](ROADMAP.md), che dice anche cosa il progetto non farà.
- **Sicurezza**: le segnalazioni seguono la procedura e i tempi di [`SECURITY.md`](SECURITY.md).

## Ruoli e responsabilità

| Ruolo | Chi | Cosa fa |
|---|---|---|
| Manutentore | Mauro Vallotti ([@CoolKitz](https://github.com/CoolKitz)) | Decide su direzione, modifiche e versioni; rivede e unisce le pull request; risponde alle segnalazioni di sicurezza nei tempi di `SECURITY.md`; pubblica le versioni e firma gli aggiornamenti; tiene aggiornati documentazione, `CHANGELOG.md` e i controlli automatici; applica il codice di condotta. |
| Sostituto per la continuità | da nominare | Se il manutentore non può più seguire il progetto, gestisce issue, pull request e versioni con accessi e chiave di firma propri, secondo il piano di continuità. |
| Chi contribuisce | chiunque | Propone modifiche con pull request firmate DCO, segue lo stile e le regole sulle prove di `CONTRIBUTING.md`. |
| Chi segnala una vulnerabilità | chiunque | Segue `SECURITY.md`; se lo desidera viene ringraziato per nome nell'avviso. |

## Assistenti AI

Parte del codice e delle prove è scritta con l'aiuto di assistenti AI. Non hanno un ruolo nel progetto: ogni loro modifica è rivista, provata e firmata dal manutentore, che ne risponde ([`CONTRIBUTING.md`](CONTRIBUTING.md)).

## Codice di condotta

Vale per tutti gli spazi del progetto: [`CODE_OF_CONDUCT.md`](CODE_OF_CONDUCT.md).
