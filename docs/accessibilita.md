<!--
SPDX-FileCopyrightText: 2026-present Mauro Vallotti
SPDX-License-Identifier: GPL-2.0-or-later
-->

# Accessibilità del pannello di Aktora: autovalutazione

Questa è un'**autovalutazione** fatta dal progetto, non una certificazione e non una dichiarazione di conformità. Dice cosa è stato verificato, come, con quale esito, e cosa non è stato verificato.

- **Data**: 23/12/2026.
- **Versione**: 0.64.0.
- **Riferimenti**: WCAG 2.2 livelli A e AA; EN 301 549 v3.2.1, capitolo 9 (contenuti web, che riprende le WCAG) e clausola 11.8 (strumenti di authoring).
- **Chi l'ha fatta**: il manutentore, con l'aiuto di un assistente AI. Nessuna persona con disabilità ha partecipato alle prove; nessun audit esterno.

## Perimetro

- **Pannello**: le 42 schermate principali, comprese l'editor delle pagine, l'editor dei frammenti, il costruttore dei moduli, le pagine di accesso (accesso, password dimenticata).
- **Pagine pubbliche generate da Aktora**: una pagina con un modulo di contatto e il campo di ricerca, la pagina dei risultati della ricerca, la pagina di esito dell'invio di un modulo.
- **Fuori perimetro**: il contenuto e lo stile delle pagine scritte da chi usa Aktora (sono responsabilità di chi le scrive); i plugin; le email.

## Metodo

Installazione locale con dati di prova (le pagine del sito vetrina, due moduli con risposte, tre redirect, tre utenti con ruoli diversi), Google Chrome 159 su macOS 26.6.

1. **Controlli automatici**: axe-core 4.14.1, regole WCAG 2.0, 2.1 e 2.2 di livello A e AA, su 48 pagine in tema chiaro e scuro (96 controlli), prima e dopo le correzioni.
2. **Contrasto**: calcolato dai colori dei due temi del pannello (Vetro e Lavanda), in chiaro e in scuro, per testo, testo secondario, link, pulsanti e bordi dei campi. Serve perché axe non sa calcolare il contrasto sugli sfondi trasparenti e sfumati del tema Vetro.
3. **Tastiera**: sequenza di Tab registrata in modo automatico su più schermate e sulla pagina pubblica con il modulo (ordine, focus visibile, uscita dall'editor di codice, campi coperti dalla barra Salva).
4. **Riflusso e zoom**: tutte le 42 schermate a 320 px di larghezza (equivalente allo zoom al 400% su 1280 px) e a 640 px (zoom al 200%), con la ricerca degli elementi che sporgono.
5. **Spaziatura del testo**: interlinea, spazio fra lettere, parole e paragrafi ai valori di WCAG 1.4.12, su cinque schermate.
6. **Struttura**: titolo della pagina, lingua del documento, titoli e loro livelli, area principale (`<main>`), su tutte le schermate.
7. **Lettura del codice** per i criteri che non si misurano in automatico (animazioni, trascinamento, invii automatici, tempi, autenticazione).

Lo zoom è stato simulato cambiando la larghezza della finestra, non con lo zoom del browser; i due metodi danno lo stesso impaginato, ma la prova con lo zoom vero resta da fare (vedi «Da verificare»).

## Correzioni fatte durante la valutazione

- Contrasto: colore del testo «tenue» nei temi Lavanda e nel tema Vetro chiaro; colore principale nei temi scuri; evidenziazioni del confronto fra revisioni; testo bianco sul pulsante sfumato del tema Vetro; bordi dei campi portati a 3:1.
- Etichette mancanti: campi di caricamento di Media, Backup e Plugin; scelta della visibilità in Media; campo dell'indirizzo attuale nella pagina Dominio.
- Link «Vai al contenuto» come primo elemento di ogni schermata.
- Nota sotto gli editor di codice: «Tab inserisce un rientro: per uscire con la tastiera premi Esc e poi Tab».
- Riflusso a 320 px: riquadro dell'utente nel menu, menu a tendina nelle righe di controlli, codice lungo nelle note.
- Barra Salva: il campo raggiunto con Tab non resta mai dietro la barra; la barra non lascia più vedere il testo sotto di sé.
- Messaggi del pannello («Salvato», errori) annunciati ai lettori di schermo (`role="status"` e `role="alert"`).
- Errori dei moduli pubblici senza JavaScript: ogni errore porta l'etichetta del campo invece del suo nome interno (prova in `tests/Integration/FormsTest.php`).
- Titoli: ordine dei livelli nella pagina Plugin; titolo proprio per il rapporto di migrazione; area principale nella pagina di errore.
- Link nelle note sottolineati; spazio sufficiente per toccare i link della colonna «Usato da» dei frammenti; animazione della freccia del menu limitata a due ripetizioni.

## Esito criterio per criterio (WCAG 2.2, A e AA)

Legenda: **Sì** = verificato e soddisfatto nel perimetro; **Parziale** = soddisfatto solo in parte o verificato solo in parte; **No** = non soddisfatto; **N/A** = non applicabile; **Non valutato**.

| Criterio | Livello | Esito | Note |
|---|---|---|---|
| 1.1.1 Contenuti non testuali | A | Sì | Icone decorative nascoste agli strumenti di lettura; pulsanti con solo un simbolo hanno un nome accessibile. |
| 1.2.1–1.2.5 Audio e video | A/AA | N/A | Il pannello non contiene audio o video propri. |
| 1.3.1 Informazioni e correlazioni | A | Sì | Tabelle con intestazioni, campi con etichetta (axe, dopo le correzioni). |
| 1.3.2 Sequenza significativa | A | Sì | Ordine del codice uguale all'ordine visivo nelle schermate provate con Tab. |
| 1.3.3 Caratteristiche sensoriali | A | Parziale | Nessuna istruzione basata solo su forma o posizione trovata nelle schermate lette; non è stata fatta una revisione completa di tutti i testi. |
| 1.3.4 Orientamento | AA | Sì | Nessun blocco dell'orientamento; impaginato per telefono. |
| 1.3.5 Scopo degli input | AA | Sì | `autocomplete` su accesso, profilo, nuova password, codici monouso. |
| 1.4.1 Uso del colore | A | Sì | Stati con testo oltre al colore; link nelle note sottolineati. |
| 1.4.2 Controllo del sonoro | A | N/A | Nessun suono. |
| 1.4.3 Contrasto (minimo) | AA | Sì | Calcolato sui colori dei temi e controllato con axe; vedi «Limiti» per gli sfondi sfumati. |
| 1.4.4 Ridimensionamento del testo | AA | Sì | Nessuna perdita di contenuto a 640 px; zoom vero del browser da verificare. |
| 1.4.5 Immagini di testo | AA | Sì | Solo il logo. |
| 1.4.10 Riflusso | AA | Sì | 42 schermate su 42 senza scorrimento orizzontale a 320 px; tabelle ed editor di codice scorrono dentro il loro riquadro, come ammesso. |
| 1.4.11 Contrasto non testuale | AA | Sì | Bordi dei campi a 3:1; indicatore del focus nel colore principale. |
| 1.4.12 Spaziatura del testo | AA | Sì | Nessun testo tagliato nelle cinque schermate provate. |
| 1.4.13 Contenuto con hover o focus | AA | Parziale | Solo suggerimenti nativi del browser (`title`) trovati; nessuna verifica completa dei menu a comparsa. |
| 2.1.1 Tastiera | A | Parziale | Navigazione, moduli, editor di codice, costruttore dei moduli (pulsanti «Sposta su/giù») e spostamento dei media («Sposta i selezionati») usabili da tastiera; non tutte le azioni di tutte le schermate sono state provate. |
| 2.1.2 Nessuna trappola per la tastiera | A | Sì | Dall'editor di codice si esce con Esc e poi Tab; la nota lo dice. |
| 2.1.4 Scorciatoie da tastiera | A | Sì | Solo Ctrl/Cmd+S, con un tasto modificatore. |
| 2.2.1 Regolazione dei tempi | A | Parziale | La sessione scade per sicurezza senza preavviso; dopo la conferma della password il modulo inviato viene ripristinato, ma non c'è un avviso prima della scadenza. |
| 2.2.2 Pausa, stop, nascondi | A | Sì | L'unica animazione automatica dura meno di 5 secondi e si spegne con il movimento ridotto. |
| 2.3.1 Tre lampeggiamenti | A | Sì | Nessun lampeggiamento. |
| 2.4.1 Salto di blocchi | A | Sì | Link «Vai al contenuto», area principale e menu con etichetta. |
| 2.4.2 Titolo della pagina | A | Sì | Titoli diversi per ogni schermata. |
| 2.4.3 Ordine del focus | A | Sì | Nelle schermate provate. |
| 2.4.4 Scopo del link (nel contesto) | A | Sì | Le azioni ripetute nelle tabelle («Anteprima», «Elimina») prendono lo scopo dalla riga. |
| 2.4.5 Più modalità | AA | Parziale | Menu e collegamenti fra pagine correlate; nessuna ricerca nel pannello. |
| 2.4.6 Intestazioni ed etichette | AA | Sì | |
| 2.4.7 Focus visibile | AA | Sì | Ogni elemento raggiunto con Tab ha un contorno o un'ombra. |
| 2.4.11 Focus non oscurato (minimo) | AA | Parziale | Verificato sulla barra Salva (116 campi in Impostazioni, nessuno coperto); non verificato sulla barra superiore della versione per telefono. |
| 2.5.1 Gesti di puntamento | A | Sì | Nessun gesto con più dita o su un percorso. |
| 2.5.2 Annullamento del puntamento | A | Sì | Pulsanti e link nativi. |
| 2.5.3 Etichetta nel nome | A | Sì | I casi segnalati da axe sono pulsanti con solo un simbolo, che hanno un nome più descrittivo. |
| 2.5.4 Azionamento da movimento | A | N/A | |
| 2.5.7 Movimenti di trascinamento | AA | Sì | Ogni trascinamento ha un'alternativa (vedi 2.1.1). |
| 2.5.8 Dimensione dell'obiettivo (minimo) | AA | Sì | Dopo la correzione della colonna «Usato da» (axe). |
| 3.1.1 Lingua della pagina | A | Sì | `lang` del pannello (italiano o inglese). |
| 3.1.2 Lingua delle parti | AA | Sì | Restano in inglese solo termini tecnici e codice. |
| 3.2.1 Al focus | A | Sì | Nessun cambio di contesto al focus trovato. |
| 3.2.2 All'input | A | Sì | Il caricamento dei media parte alla scelta dei file ma non cambia pagina né sposta il focus. |
| 3.2.3 Navigazione coerente | AA | Sì | Stesso menu in tutte le schermate. |
| 3.2.4 Identificazione coerente | AA | Sì | |
| 3.2.6 Aiuto coerente | A | N/A | Il pannello non ha un meccanismo di aiuto ripetuto nelle pagine. |
| 3.3.1 Identificazione degli errori | A | Sì | Errori descritti nel testo; nei moduli pubblici con l'etichetta del campo. |
| 3.3.2 Etichette o istruzioni | A | Sì | |
| 3.3.3 Suggerimenti per gli errori | AA | Parziale | I messaggi letti spiegano cosa fare; non sono stati controllati tutti. |
| 3.3.4 Prevenzione degli errori | AA | Sì | Le azioni distruttive chiedono di scrivere una parola di conferma; i backup permettono di tornare indietro. |
| 3.3.7 Inserimento ridondante | A | Sì | Dopo una conferma della password il modulo viene ripristinato. |
| 3.3.8 Autenticazione accessibile (minimo) | AA | Sì | Passkey e gestori di password funzionano; il codice monouso si può incollare; la verifica anti-bot è invisibile. |
| 4.1.2 Nome, ruolo, valore | A | Parziale | Nessuna violazione di axe dopo le correzioni; le schede e gli interruttori personalizzati non sono stati provati con un lettore di schermo. |
| 4.1.3 Messaggi di stato | AA | Parziale | Messaggi del pannello e caricamenti annunciati; altri messaggi brevi scritti dal JavaScript («Copiato») da verificare. |

## EN 301 549, clausola 11.8 (strumenti di authoring)

| Clausola | Esito | Note |
|---|---|---|
| 11.8.1 Tecnologia dei contenuti | Sì | Aktora produce HTML; chi scrive può usare tutte le funzioni di accessibilità dell'HTML. |
| 11.8.2 Creazione di contenuti accessibili | Parziale | Chi scrive ha il controllo completo dell'HTML, dei testi alternativi e dei titoli; il modulo di contatto generato ha etichette e messaggi d'errore accessibili. Aktora però non impone un contenuto accessibile. |
| 11.8.3 Conservazione delle informazioni di accessibilità | Parziale | Le copie ridotte delle immagini (`src/Media/MediaMarkup.php`) riscrivono solo indirizzi, `srcset` e `style`: `alt`, ruoli e attributi `aria` restano come scritti (verificato leggendo il codice). L'inserimento di frammenti e strumenti non è stato verificato allo stesso modo. |
| 11.8.4 Assistenza alla correzione | Parziale | «Controllo pagine» segnala le immagini senza testo alternativo e i problemi di titoli; non segnala altri problemi di accessibilità (contrasto, etichette dei campi scritti a mano). |
| 11.8.5 Modelli | Parziale | Il modulo di contatto e i suoi stili di base sono accessibili; gli esempi per l'assistente AI non sono stati valutati. |

## Limiti noti

- **Lettori di schermo**: nessuna prova con VoiceOver, NVDA o JAWS (vedi sotto).
- **Sfondi del tema Vetro**: il contrasto è calcolato sulle card composte sopra lo sfondo; le sfumature colorate dietro le card possono cambiarlo di poco in alcuni punti.
- **Sito vetrina**: nella pagina «Funzioni» del sito vetrina un'etichetta in tema scuro ha un contrasto di 4,32:1. È il contenuto del sito, non il pannello: si corregge nel suo frammento di stile.
- **Editor di codice**: axe lo segnala come «area scorrevole senza accesso da tastiera». Con la tastiera ci si arriva (Tab) e si esce (Esc, poi Tab): è un falso positivo, perché l'area di testo dell'editor è modificabile ma axe non la conta come elemento attivabile.
- **Schermate non incluse**: le pagine dei plugin, gli strumenti diversi da «Contatti», gli stati d'errore di ogni modulo del pannello.

## Da verificare con un lettore di schermo (VoiceOver su Mac)

Non valutato. Passi per farlo:

1. Attiva VoiceOver con **Cmd+F5** (oppure tre pressioni di Touch ID). In Safari, in **Impostazioni → Avanzate**, attiva «Premi Tab per evidenziare ciascun elemento».
2. **Accesso** (`/admin/login`): con **Tab** e **VO+freccia destra** (VO = Ctrl+Opzione) controlla che VoiceOver legga l'etichetta di ogni campo, il pulsante «Accedi» e, dopo una password sbagliata, il messaggio d'errore.
3. **Salto al contenuto**: in una schermata qualsiasi premi **Tab** una volta: deve comparire e leggersi «Vai al contenuto»; premi **Invio**: il cursore deve passare al titolo della pagina.
4. **Rotore** (**VO+U**): scorri i titoli, i link, i campi dei moduli e i punti di riferimento; il titolo di livello 1 deve essere il nome della schermata, i punti di riferimento devono comprendere «Menu del pannello» e il contenuto principale.
5. **Messaggi**: salva le Impostazioni; VoiceOver deve annunciare il messaggio di esito senza che tu ci vada.
6. **Editor della pagina** (`/admin/pages/…/edit`): entra nell'editor HTML con **Tab**, scrivi del testo, poi esci con **Esc** e **Tab**; VoiceOver deve leggere il nome dell'editor («HTML») e la nota sotto.
7. **Schede e interruttori**: in Strumenti, apri uno strumento e passa fra le schede; accendi e spegni un interruttore. VoiceOver deve leggere la scheda selezionata e lo stato «attivo/non attivo».
8. **Costruttore dei moduli**: sposta un campo con «Sposta su»; VoiceOver deve leggere «Sposta su: nome del campo» e la nuova posizione deve essere chiara.
9. **Modulo pubblico** (una pagina con `<!--form:…-->`): compila e invia con un campo obbligatorio vuoto; verifica l'avviso del browser, poi invialo con JavaScript spento e controlla che la pagina di errore legga l'etichetta del campo.
10. **Zoom vero**: in Chrome e Safari, **Cmd+più** fino al 200% e al 400% su tre schermate (Impostazioni, Pagine, editor): nessun contenuto deve sparire o richiedere lo scorrimento laterale.

Annota per ogni passo cosa legge VoiceOver e se qualcosa manca: con quelle note si aggiorna questo documento.
