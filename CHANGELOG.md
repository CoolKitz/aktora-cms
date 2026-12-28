# Novità

Tutte le modifiche importanti di Aktora, dalla più recente. Il formato segue [Keep a Changelog](https://keepachangelog.com/it/1.1.0/) e i numeri di versione seguono il [Versionamento Semantico](https://semver.org/lang/it/). Finché la versione è 0.x, Aktora è in beta: anche una versione minore può cambiare il comportamento.

La data è quella in cui la versione è stata completata nel codice. Le versioni arrivano ai siti dai canali di aggiornamento, Anteprima prima e Stabile poi, anche giorni dopo.

## [Non ancora pubblicato]

## [0.64.4] - 2026-12-28

### Corretto
- Installazione dal pacchetto di rilascio: l'installer crea da solo le cartelle `config/` e `storage/`, che il pacchetto non contiene. Prima la procedura si fermava sul controllo «Cartella config/ scrivibile» e il codice d'installazione non veniva creato.

### Cambiato
- Server degli aggiornamenti: quando la chiave di un sito viene disattivata dall'Hub, il suo rapporto tecnico viene cancellato.

## [0.64.3] - 2026-12-28

### Sicurezza
- Email delle modifiche fatte da un assistente AI: nella spiegazione dell'assistente, nel titolo della pagina o del frammento e nel nome dell'assistente nessun indirizzo resta cliccabile, nemmeno un dominio scritto senza `https://`, che i programmi di posta trasformano comunque in link.

## [0.64.2] - 2026-12-25

### Corretto
- Autorizzazione di un'applicazione AI (OAuth): il permesso `snippets:publish`, che applica subito le proposte ai frammenti usati da pagine pubblicate, non è più preselezionato. Come `pages:publish`, va acceso a mano; la nota sotto l'elenco ora vale per pagine e frammenti.

## [0.64.1] - 2026-12-24

### Corretto
- Manutenzione giornaliera e backup automatico: girano una volta per giorno di calendario, nel fuso orario del sito, invece che ogni 24 ore piene. Con un cron dell'hosting che chiama il sito una volta al giorno (come Ionos) non saltano più un giorno quando il giorno prima sono partiti da una visita al pannello, quando il cron arriva con qualche secondo d'anticipo o nel giorno del passaggio all'ora legale.
- Un backup manuale, o quello fatto prima di un aggiornamento, non impedisce più il backup automatico del giorno.

## [0.64.0] - 2026-12-23

### Cambiato
- Pannello più accessibile (WCAG 2.2 AA, autovalutazione in `docs/accessibilita.md`): contrasti dei testi secondari e dei colori principali corretti nei temi; bordi dei campi più visibili; link «Vai al contenuto» come primo elemento della pagina; etichette sui campi di caricamento (Media, Backup, Plugin) e sulla visibilità in Media; sotto gli editor di codice una nota su come uscirne da tastiera (Esc, poi Tab); pagine leggibili anche su schermi larghi 320 px; messaggi di conferma e d'errore annunciati dai lettori di schermo; link nelle note sottolineati.
- Moduli dei siti: i messaggi d'errore nominano il campo da correggere.
- La freccia del menu si anima due volte e poi si ferma.

### Corretto
- Un campo raggiunto con Tab non resta più nascosto dietro la barra del pulsante Salva.
- Tema Vetro: la barra del pulsante Salva non è più trasparente e il testo bianco del pulsante principale si legge su tutta la sfumatura.
- Media: il minuto di tempo in più per elaborare un'immagine non mette più un limite quando non ce n'era uno (riga di comando, importazioni lunghe).

## [0.63.0] - 2026-12-22

### Cambiato
- Pannello più ordinato: la stessa distanza tra tutte le card, i pulsanti in fondo alla card a cui si riferiscono, le card affiancate con la stessa altezza e i pulsanti allineati, i pulsanti accanto a un campo alti come il campo, i testi secondari tutti della stessa misura.
- Impostazioni, SEO e Stile del sito: il pulsante Salva sta in una barra che resta visibile mentre si scorre; le card con un'azione propria (email di prova, indirizzo del pannello, anteprime) stanno sotto un titolo separato.
- Backup e Redirect: caricamento, esportazione e importazione su righe ordinate, con un titolo ciascuna.

### Rimosso
- Dalle Impostazioni la card «Istruzioni per l'AI», che ripeteva il pulsante già presente in Accesso AI.

## [0.62.0] - 2026-12-21

### Aggiunto
- Email di conferma quando un assistente AI pubblica qualcosa: proposta applicata, bozza pubblicata, frammento applicato, redirect salvato o eliminato, programmazione andata online. Dice cosa è cambiato, campo per campo con le righe aggiunte e tolte, e porta al confronto con la versione precedente, da cui si torna indietro.
- Gli strumenti MCP `update_page`, `update_snippet`, `publish_page` e `publish_snippet` accettano un `summary` facoltativo: la spiegazione della modifica scritta dall'assistente, mostrata nelle email come testo semplice, con gli indirizzi resi non cliccabili e i caratteri invisibili resi visibili.

### Cambiato
- Se l'assistente può pubblicare, l'email «Proposta di modifica» aspetta 10 minuti: se nel frattempo la modifica va online arriva solo la conferma, altrimenti la proposta come prima. Per gli assistenti che non possono pubblicare non cambia nulla.

## [0.61.1] - 2026-12-21

### Sicurezza
- Il controllo del codice per chi non può scrivere JavaScript (ruolo Autore) copre anche le trasformazioni che il sito applica dopo: i tag degli strumenti si sostituiscono solo dove sono veri commenti, la riscrittura degli indirizzi dei media non cambia più il significato di un attributo senza virgolette, e i riferimenti numerici scritti con molti zeri si leggono come li legge il browser. Trovato con un confronto automatico contro Chrome su decine di migliaia di casi.
- Pagine dei plugin nel pannello: il loro codice riceve un token proprio, valido solo per le azioni dei plugin, e non può più agire nel resto del pannello con la sessione dell'amministratore. Trovato provando plugin WordPress veri.

### Corretto
- Un attributo con un nome fatto di sole cifre non causa più un errore nel salvataggio.
- La scansione settimanale con OWASP ZAP non fallisce più alla pulizia finale.

### Aggiunto
- La scansione dei plugin avvisa quando un plugin usa la sessione PHP: in Aktora non ne vede i dati e non può cambiarla, quindi può non funzionare come su WordPress.

## [0.61.0] - 2026-12-20

### Sicurezza
Correzioni del giro d'attacco globale (gravità media e bassa; le alte sono nella 0.60.1, tranne la prima qui sotto).
- Plugin WordPress in sandbox: mentre gira il loro codice non possono più leggere né cambiare la sessione di chi visita la loro pagina. Trovato nel giro d'attacco globale (combinazioni fra aree).
- Accesso: il blocco dopo troppi tentativi conta i tentativi sull'account, comunque sia scritto il nome.
- Le pubblicazioni programmate dall'assistente AI collegato con OAuth decadono quando cambiano le credenziali, come già succedeva per i token.
- L'assistente AI riceve indirizzi non trovati, titoli e nomi dei file marcati come dati del sito, con i caratteri invisibili resi visibili.
- Il filtro di rete dei plugin blocca le stesse reti private dell'importazione da WordPress.
- Pagine e frammenti salvati prima della 0.60.1 vengono ricontrollati: le proposte con codice non ammesso si fermano e gli amministratori ne vedono l'elenco.
- Dopo un ripristino da backup tutti rifanno l'accesso al pannello, non solo chi l'ha fatto.
- Backup: il ripristino decomprime a pezzi con un tetto, pulisce le cartelle temporanee e non lascia archivi in chiaro.
- L'aggiornamento automatico segue i redirect solo sullo stesso sito.
- MCP: le richieste molto grandi vengono rifiutate prima di essere lette per intero.
- Pagine protette da password: i tentativi da IPv6 si contano per rete.
- Plugin: il tetto di dimensione dello zip vale sui byte estratti; le capacità di WordPress (pubblicazione, HTML non filtrato) seguono i ruoli di Aktora.
- Media: un file privato può renderlo pubblico solo chi può pubblicare.
- Pannello su un indirizzo proprio: in http rimanda a https; intestazioni più strette (CORP nel pannello, HSTS anche sui file statici).
- Installazione: prima del codice di verifica non mostra percorsi del server né nomi dei backup.
- La cartella `update-server/` non risponde sui siti dei clienti, anche se caricata per sbaglio.
- Moduli pubblici: controllo dell'origine più preciso (schema e porta) e del nome del sito restituito da Turnstile.
- OAuth: gli indirizzi di ritorno accettano solo caratteri ASCII stampabili.

### Rimosso
- I vecchi prefissi dei token del nome precedente del prodotto (`aeg_`, `aegc_`, `aegr_`) non sono più accettati: i token vanno rigenerati dal pannello.

### Corretto
- Il registro delle attività e i messaggi dei moduli non danno più errore con un numero di pagina troppo alto.
- Chi azzera la propria verifica in due passaggi resta registrato come autore dell'azione.
- Link rotti: i domini scritti con lettere accentate si controllano nella forma ASCII (punycode).
- Gli strumenti MCP dichiarano tutte e quattro le indicazioni per l'assistente (sola lettura, distruttivo, ripetibile, mondo esterno). «Elimina un redirect» ora risulta davvero distruttivo: prima veniva dichiarato non distruttivo per un errore nell'ordine delle impostazioni.

## [0.60.1] - 2026-12-19

### Sicurezza
- Gli indirizzi del pannello e dell'installazione si riconoscono solo scritti esattamente: un carattere invisibile in fondo all'indirizzo non fa più passare le pagine del pannello per pagine diverse. Trovato nel giro d'attacco globale.
- Il controllo dei link rotti non contatta più indirizzi scritti in forme che lo strumento di rete riscrive a modo suo (caratteri codificati, lettere Unicode al posto di quelle normali, indirizzi numerici abbreviati): quei link vengono segnalati come «non controllato». Trovato nel giro d'attacco globale.
- Il controllo del codice per chi non può scrivere JavaScript (ruolo Autore) legge l'HTML come il browser anche nei casi meno comuni (SVG e MathML, HTML lasciato aperto alla fine, frammenti richiamati dentro un attributo o uno stile): l'HTML ambiguo viene rifiutato, e un frammento lasciato aperto non viene inserito nella pagina. Trovato nel giro d'attacco globale.

### Corretto
- Le visite al sito pubblico non aprono più una sessione (dalla 0.58 ogni visitatore riceveva un cookie, un file di sessione sul server e pagine non memorizzabili nella cache del browser).
- Con il sito installato in una sottocartella e in https, le richieste del pannello venivano rifiutate: tra l'altro non si poteva creare la passkey obbligatoria per gli amministratori.

## [0.60.0] - 2026-12-18

### Aggiunto
- Pannello in inglese, terza parte: le email arrivano nella lingua di chi le riceve (reset della password, inviti, link di accesso, avvisi di sicurezza, proposte dell'AI, aggiornamenti, riepilogo dei siti collegati, link rotti, statistiche mensili, moduli inviati); se i destinatari parlano lingue diverse parte un'email per lingua. PDF e CSV delle statistiche e rapporto della migrazione da WordPress nella lingua di chi li scarica (CSV separato da virgole in inglese).
- L'assistente AI (MCP) e la sua guida parlano la lingua del sito: descrizioni degli strumenti, risultati, errori e istruzioni.
- Audit log e attività recente mostrano una descrizione leggibile di ogni azione («Pagina creata»), con il codice accanto; una prova automatica controlla che ogni azione nuova abbia la sua descrizione.
- README e documentazione: come si sceglie la lingua e come funzionano le traduzioni.

## [0.59.0] - 2026-12-18

### Aggiunto
- Pannello in inglese, seconda parte: messaggi di conferma e di errore, controlli dell'installazione, stato della sicurezza, requisiti e passi degli aggiornamenti, problemi trovati dal controllo SEO, rapporto dell'importazione da WordPress, permessi dei plugin e dei token AI, testi del JavaScript (caricamento dei media, costruttore dei moduli, passkey, aggiornamenti).
- Numeri e dimensioni nel formato della lingua del pannello (1,234.5 in inglese).
- Le parole di conferma (ELIMINA, RIPRISTINA, TORNA INDIETRO) si possono scrivere anche in inglese (DELETE, RESTORE, ROLL BACK) e in minuscolo.

### Modificato
- I campi nuovi di un modulo partono con etichette nella lingua principale del sito, non in quella di chi lo modifica; anche i testi d'esempio degli strumenti mostrano il testo che vedranno i visitatori.
- Corrette due frasi italiane («sono cambiati i frammenti», «immagine predefinita non valida», «icona del sito non valida»).

## [0.58.0] - 2026-12-17

### Aggiunto
- Pannello in inglese, prima parte: tutte le pagine del pannello (menu, titoli, moduli, pulsanti, aiuti, conferme) in italiano o in inglese. La lingua del sito si sceglie all'installazione e in Impostazioni; ognuno può sceglierne un'altra nel Profilo. Date del pannello nella lingua scelta. Messaggi di conferma ed errore, testi di JavaScript, email, PDF e guida per l'AI restano in italiano fino alle prossime versioni (0.59 e 0.60).
- Prova automatica delle traduzioni: ogni testo del pannello ha la sua traduzione inglese con gli stessi segnaposto.

## [0.57.2] - 2026-12-17

### Corretto
- Dopo un cambio di dominio la passkey del vecchio indirizzo si può togliere: il pannello rifiutava qualunque rimozione quando restava una sola passkey valida sul nuovo indirizzo, anche se quella da togliere non funzionava più. Resta il blocco sull'ultima passkey che funziona.
- Il pulsante di conferma a due passaggi va a capo dentro i suoi bordi anche con un indirizzo lungo (pagina Cambio di dominio), su computer e telefono.

### Modificato
- La pagina che risponde a un modulo inviato senza JavaScript è una pagina del sito, come la ricerca: stile del sito, frammenti automatici, una scheda con i colori e i font del sito e il pulsante per tornare indietro. Non viene indicizzata né salvata in cache.

## [0.57.1] - 2026-12-17

### Sicurezza
- Il nome di un plugin viene controllato anche dove diventa un percorso (`PluginManager::header()`), non solo da chi lo chiama: un nome con `../` arrivato nella tabella dei plugin per altre vie non legge più file fuori dalla cartella dei plugin. Trovato nel giro di verifica dei 229 avvisi di Psalm 7.39 (gli altri sono falsi allarmi, controllati uno per uno).

### Modificato
- Editor di codice del pannello con CodeMirror commands 6.11.2 e view 6.44.3.
- README in inglese; la prima risposta alle segnalazioni di sicurezza arriva entro 7 giorni di calendario.
- I rilasci su GitHub hanno anche l'attestazione di provenienza SLSA del pacchetto; CodeQL controlla i workflow di GitHub Actions.

## [0.57.0] - 2026-12-16

### Modificato
- **Il prodotto si chiama Aktora**, ovunque: pannello, email, namespace PHP `Aktora\`, tabelle `aktora_…` (le tabelle senza prefisso delle installazioni precedenti e quelle dei plugin vengono rinominate alla prima richiesta), comando `bin/aktora`, intestazioni `X-Aktora-…`, indirizzi `/aktora/…`, classi CSS `.aktora-…`, file del marchio, formato dei backup (`AKTORABK1`, `.aktorabak`), token per l'AI `akt_…`.
- Dalla versione precedente si passa a questa **via FTP**, non dal pannello: vedi le note di aggiornamento. I backup fatti con le versioni precedenti si ripristinano con quelle.
- I token per l'AI e i client OAuth già emessi restano validi fino alla 0.58.0.

### Aggiunto
- Licenza GPL-2.0-or-later (`LICENSE`); regole sul marchio (`TRADEMARK.md`); file `SECURITY.md`, `CONTRIBUTING.md` con DCO, `CODE_OF_CONDUCT.md`, `THIRD-PARTY-NOTICES.md`.
- Conformità REUSE: ogni file dichiara copyright e licenza; logo, icone e mascotte hanno una licenza riservata.
- Integrazione continua su GitHub Actions (PHP 8.2–8.5, SQLite e MariaDB, PHPStan, Psalm con analisi taint, editor, REUSE, DCO); rilasci con pacchetto, SHA-256, SBOM CycloneDX e firma Sigstore; OpenSSF Scorecard e Dependabot.
- `tools/release.php build`: il pacchetto di una versione senza firma né elenco (per la CI).
- Generatore di codici QR scritto per Aktora per la verifica in due passaggi: il pacchetto non contiene più una libreria esterna per i QR.
- Identità del prodotto (nome, cartella del marchio, server degli aggiornamenti) in un punto solo del codice.

### Modificato
- L'editor di codice del pannello riporta gli avvisi di licenza dei pacchetti che contiene.
- Documentazione pubblica in `docs/`.

## [0.56.0] - 2026-12-15

### Aggiunto
- Prefisso per tutte le tabelle di Aktora, scelto all'installazione (predefinito `aktora_`): più siti Aktora, o altre applicazioni, possono condividere lo stesso database.
- Le tabelle dei plugin stanno dentro il prefisso del sito.
- I backup si ripristinano anche in un'installazione con un prefisso diverso.

### Modificato
- Le installazioni esistenti prendono il prefisso da sole all'aggiornamento.

### Sicurezza
- Correzioni da una revisione interna della nuova funzione, prima del rilascio.
- Aggiornata la libreria per l'invio delle email.

## [0.55.0] - 2026-12-15

### Aggiunto
- Migrazione guidata: installazione da un backup su un altro hosting e cambio di dominio guidato, con i link aggiornati e i redirect per il vecchio dominio.

### Sicurezza
- Un sito spostato su un nuovo dominio resta sempre raggiungibile per l'accesso e il cambio di dominio.
- Correzioni da una revisione interna.

## [0.54.0] - 2026-12-14

### Aggiunto
- Tabelle dei plugin con un prefisso proprio, separate da quelle di Aktora e di altre applicazioni.
- Eliminando un plugin si possono eliminare anche i suoi dati.

### Sicurezza
- Correzioni da una revisione interna.

## [0.53.2] - 2026-12-14
### Corretto
- Un aggiornamento dal pannello poteva fermarsi a metà dopo un tentativo precedente non concluso.

## [0.53.1] - 2026-12-14
### Corretto
- Il cambio del nome del cookie di sessione interrompeva l'aggiornamento in corso.

## [0.53.0] - 2026-12-14
### Aggiunto
- Isolamento tra pagine pubbliche e pannello: il pannello rifiuta le richieste che non arrivano da una persona (Fetch Metadata) e può avere un indirizzo tutto suo.
### Sicurezza
- Correzioni da una revisione interna.

## [0.52.1] - 2026-12-14
### Modificato
- Le istruzioni per l'AI hanno una scheda propria in Accesso AI.

## [0.52.0] - 2026-12-13
### Aggiunto
- Istruzioni pronte per gli assistenti AI (strumento MCP `get_guide`, file scaricabile), con le regole del sito scritte dall'amministratore.
### Sicurezza
- Correzioni da una revisione interna.

## [0.51.0] - 2026-12-10
### Aggiunto
- I plugin possono avere pagine su indirizzi propri (regole di riscrittura, permesso dedicato).
### Corretto
- `exit` e `die` di un plugin non chiudono più la risposta di Aktora.
### Sicurezza
- Correzioni da una revisione interna.

## [0.50.2] - 2026-12-10
### Corretto
- Le pagine dei plugin nel pannello caricano il loro CSS e JavaScript.

## [0.50.1] - 2026-12-10
### Corretto
- La scansione dei plugin non scambia più font e immagini per codice.

## [0.50.0] - 2026-12-10
### Aggiunto
- Permessi dei plugin in ambiente chiuso (rete, email, database, pagine pubbliche…), mostrati e approvati all'attivazione e fatti rispettare mentre il plugin gira.
### Sicurezza
- Correzioni da una revisione interna.

## [0.49.0] - 2026-12-09
### Aggiunto
- Ricerca a testo completo nel database (FULLTEXT su MySQL/MariaDB, FTS5 su SQLite), senza limiti di dimensione.

## [0.48.0] - 2026-12-08
### Aggiunto
- Importazione da WordPress collegandosi al sito (API REST, anche con una password per le applicazioni).
- Rapporto di migrazione in PDF: plugin e loro equivalenti, codice personalizzato, tag di verifica, statistiche, redirect.

## [0.47.0] - 2026-12-07
### Aggiunto
- Ruolo Autore: propone modifiche senza pubblicarle.
### Modificato
- Solo amministratori ed editor possono scrivere JavaScript nelle pagine.

## [0.46.1] - 2026-12-07
### Aggiunto
- Diagnosi degli errori della verifica anti-bot (Turnstile).

## [0.46.0] - 2026-12-07
### Aggiunto
- Accesso con un link via email, facoltativo e mai per gli amministratori.

## [0.45.0] - 2026-12-06
### Aggiunto
- Copie ridotte delle immagini per ogni dispositivo, cache lunga per i file statici e altre ottimizzazioni della velocità delle pagine.

## [0.44.1] - 2026-12-04
### Sicurezza
- Correzioni da una revisione interna sulle proposte e sui frammenti.

## [0.44.0] - 2026-12-04
### Aggiunto
- Una proposta non si applica se i frammenti che usa sono cambiati nel frattempo.
- Anteprime nel pannello con la vista telefono/computer e il tema.

## [0.43.2] - 2026-12-03
### Corretto
- Messaggio chiaro quando un file supera il limite di caricamento del server.

## [0.43.1] - 2026-12-03
### Aggiunto
- Caricamento di più file insieme e trascinamento nei media.

## [0.43.0] - 2026-12-03
### Aggiunto
- Pannello pensato anche per il telefono: menu compatto, campi e pulsanti più grandi, editor adattato.

## [0.42.1] - 2026-12-03
### Sicurezza
- Correzioni da una revisione interna sulle email.

## [0.42.0] - 2026-12-03
### Aggiunto
- Email in HTML con tema chiaro e scuro automatico.

## [0.41.2] - 2026-12-03
### Modificato
- Con l'IP anonimizzato, l'indirizzo di chi invia un modulo è ridotto anche nelle email e nel registro.

## [0.41.1] - 2026-12-02
### Corretto
- Le pagine degli aggiornamenti restano raggiungibili anche prima di aggiungere una passkey.

## [0.41.0] - 2026-12-01
### Aggiunto
- Passkey: obbligatorie per gli amministratori, facoltative per gli altri; più passkey per persona, recupero.

## [0.40.0] - 2026-12-01
### Aggiunto
- «Dove è usato» per ogni file dei media e sostituzione di un file mantenendo l'indirizzo.

## [0.39.0] - 2026-11-30
### Aggiunto
- Cartelle dei media.

## [0.38.0] - 2026-11-30
### Aggiunto
- Anteprima dal vivo nell'editor di pagine e frammenti.

## [0.37.0] - 2026-11-30
### Modificato
- Pannello a tutta larghezza sugli schermi grandi.

## [0.36.1] - 2026-11-30
### Corretto
- La modalità Hub mostra la versione aggiornata subito dopo un aggiornamento.

## [0.36.0] - 2026-11-30
### Aggiunto
- Modalità Hub, seconda parte: gestione delle chiavi dei siti e «Aggiorna ora» per sito o per tutti.

## [0.35.5] - 2026-11-30
### Modificato
- Mascotte più visibile sul tema scuro.

## [0.35.4] - 2026-11-30
### Modificato
- Mascotte rifatta; compressione e cache dei file statici.

## [0.35.3] - 2026-11-30
### Aggiunto
- Mascotte nella pagina di accesso.
### Corretto
- Recensioni Google: motivo dei rifiuti e attività senza indirizzo pubblico.

## [0.35.2] - 2026-11-29
### Corretto
- La modalità Hub mostra la versione comunicata per ultima.

## [0.35.1] - 2026-11-29
### Modificato
- Pagina «Siti collegati» più leggibile.

## [0.35.0] - 2026-11-28
### Aggiunto
- Modalità Hub, prima parte: rapporti dei siti, pagina «Siti collegati», email giornaliera dei problemi.
### Sicurezza
- Correzioni da una revisione interna.

## [0.34.3] - 2026-11-28
### Aggiunto
- Avviso di nuova versione nella dashboard e nel menu.

## [0.34.2] - 2026-11-27
### Modificato
- Versione di prova degli aggiornamenti automatici notturni.

## [0.34.1] - 2026-11-27
### Aggiunto
- Cron via web per gli hosting senza riga di comando.

## [0.34.0] - 2026-11-26
### Aggiunto
- Aggiornamenti automatici delle versioni di correzione di notte, con avvisi email e ritorno indietro automatico.

## [0.33.2] - 2026-11-26
### Corretto
- Dopo la conferma della password l'aggiornamento parte da solo.

## [0.33.1] - 2026-11-26
### Modificato
- Versione di prova degli aggiornamenti dal pannello.

## [0.33.0] - 2026-11-26
### Aggiunto
- Aggiornamenti dal pannello: elenchi firmati (Ed25519), pacchetti controllati, backup prima di ogni aggiornamento, ritorno indietro automatico.

## [0.32.3] - 2026-11-26
### Corretto
- Stili in linea rimossi dai template: ora rispettano la Content-Security-Policy del pannello.

## [0.32.2] - 2026-11-26
### Modificato
- Tema Vetro: menu e verifica in due passaggi più comodi.

## [0.32.1] - 2026-11-26
### Modificato
- Tema Vetro: barre di scorrimento nei colori del tema.

## [0.32.0] - 2026-11-26
### Aggiunto
- Temi del pannello Vetro e Lavanda, chiari e scuri, scelti da ogni utente.

## [0.31.0] - 2026-11-26
### Aggiunto
- Esportazione delle statistiche in CSV e PDF ed email mensile.

## [0.30.0] - 2026-11-25
### Aggiunto
- Content-Security-Policy delle pagine pubbliche costruita da Aktora, con impronte degli script e siti ammessi.

## [0.29.2] - 2026-11-25
### Corretto
- La pagina Privacy non funzionava su MySQL/MariaDB. Le prove ora girano anche su MariaDB.

## [0.29.1] - 2026-11-25
### Corretto
- Nelle anteprime i link e i moduli non escono più dalla cornice.

## [0.29.0] - 2026-11-25
### Aggiunto
- Anteprima dal vivo per il pulsante WhatsApp e la barra avvisi.

## [0.28.3] - 2026-11-25
### Modificato
- Menu a tendina del pannello con la loro freccia.

## [0.28.2] - 2026-11-25
### Corretto
- Barra di scorrimento superflua nelle schede.

## [0.28.1] - 2026-11-25
### Corretto
- Errore su MariaDB nella pagina Strumenti.

## [0.28.0] - 2026-11-25
### Aggiunto
- Catalogo degli strumenti con ricerca e filtri, e una pagina per ogni strumento.

## [0.27.0] - 2026-11-24
### Aggiunto
- Multilingua: testi per i visitatori in più lingue, home e selettore della lingua, frammenti e moduli per lingua.

## [0.26.1] - 2026-11-24
### Modificato
- Menu laterale con i gruppi in schede.

## [0.26.0] - 2026-11-24
### Aggiunto
- Controllo dei link rotti e recensioni Google.

## [0.25.2] - 2026-11-24
### Modificato
- Nuovo logo e font Outfit.

## [0.25.1] - 2026-11-24
### Modificato
- Dopo la conferma della password il modulo si reinvia da solo; le ricerche nel sito entrano nelle statistiche.

## [0.25.0] - 2026-11-24
### Aggiunto
- Ricerca nel sito, pagine protette da password, statistiche senza cookie.

## [0.24.0] - 2026-11-24
### Aggiunto
- Indice dei contenuti, galleria, slider, video e mappe caricati solo con il consenso.

## [0.23.1] - 2026-11-24
### Aggiunto
- Opzioni di aspetto per i pulsanti di contatto e la barra avvisi.

## [0.23.0] - 2026-11-24
### Aggiunto
- Pagina Strumenti: duplica pagina, modalità manutenzione, pulsante WhatsApp o chiamata, barra avvisi.
### Modificato
- Menu del pannello in gruppi; nuovo logo.

## [0.22.2] - 2026-11-23
### Corretto
- I pulsanti di Google nei moduli del pannello.

## [0.22.1] - 2026-11-23
### Corretto
- Link di invito e di reimpostazione della password aperti da una webmail.

## [0.22.0] - 2026-11-23
### Aggiunto
- Accesso con Google e inviti via email.

## [0.21.0] - 2026-11-23
### Aggiunto
- Monitoraggio e pixel (GA4, GTM, Meta, LinkedIn, Clarity) con categorie di consenso.

## [0.20.0] - 2026-11-23
### Aggiunto
- Stile del sito: colori e font come variabili CSS, CSS e JavaScript globali, versioni.

## [0.19.1] - 2026-11-23
### Modificato
- Pagina Media più comoda.

## [0.19.0] - 2026-11-23
### Aggiunto
- Ottimizzazione delle foto, foto HEIC dell'iPhone, cruscotto dello spazio risparmiato.

## [0.18.0] - 2026-11-20
### Aggiunto
- Importazione da WordPress dal file di esportazione; elenchi di pagine, blog e feed RSS.

## [0.17.3] - 2026-11-20
### Corretto
- La pagina iniziale segue la home quando ne cambia l'indirizzo.

## [0.17.2] - 2026-11-20
### Corretto
- I dati di un modulo respinto per la conferma della password ricompaiono dopo la conferma.

## [0.17.1] - 2026-11-20
### Modificato
- Conferma della password più diretta.

## [0.17.0] - 2026-11-19
### Aggiunto
- Crawler e AI: blocco dei bot AI, `robots.txt` personalizzabile, `llms.txt`, registro dei crawler.

## [0.16.1] - 2026-11-19
### Modificato
- Pannello chiaro.

## [0.16.0] - 2026-11-19
### Aggiunto
- Sitemap avanzata e IndexNow.

## [0.15.0] - 2026-11-18
### Aggiunto
- Esclusione delle pagine dai motori di ricerca e controllo delle pagine (titoli, descrizioni, H1, testi alternativi).

## [0.14.0] - 2026-11-18
### Aggiunto
- Gestione della cache delle pagine dal pannello.

## [0.13.1] - 2026-11-18
### Modificato
- Pagina Utenti e verifica anti-bot più ordinate.

## [0.13.0] - 2026-11-18
### Aggiunto
- Password dimenticata via email.

## [0.12.1] - 2026-11-18
### Modificato
- Identità visiva del pannello.

## [0.12.0] - 2026-11-18
### Aggiunto
- Redirect e registro degli indirizzi non trovati.

## [0.11.0] - 2026-11-18
### Aggiunto
- Condivisione e dati strutturati: canonical, Open Graph, dati JSON-LD della pagina e del sito.

## [0.10.0] - 2026-11-17
### Aggiunto
- Pubblicazione e ritiro programmati, fuso orario del sito.

## [0.9.2] - 2026-11-17
### Modificato
- Messaggi dei moduli più leggibili.

## [0.9.1] - 2026-11-17
### Sicurezza
- Correzioni da una revisione interna.

## [0.9.0] - 2026-11-17
### Aggiunto
- Moduli con editor visuale e inserimento automatico.

## [0.8.0] - 2026-11-17
### Aggiunto
- Notifica email delle proposte dell'AI.

## [0.7.1] - 2026-11-17
### Aggiunto
- Permessi modificabili per le app collegate.

## [0.7.0] - 2026-11-17
### Aggiunto
- Inserimento automatico dei frammenti.

## [0.6.0] - 2026-11-17
### Aggiunto
- Confronto fra revisioni.

## [0.5.1] - 2026-11-17
### Aggiunto
- Permessi dei token modificabili.

## [0.5.0] - 2026-11-17
### Aggiunto
- Frammenti riusabili (intestazione, footer, menu).

## [0.4.0] - 2026-11-16
### Aggiunto
- OAuth 2.1 per gli assistenti AI collegati da remoto.

## [0.3.1] - 2026-11-16
### Modificato
- Nuova grafica del pannello e versione per telefono.

## [0.3.0] - 2026-11-16
### Aggiunto
- Accesso per l'AI via MCP, token personali, limiti giornalieri.

## [0.2.0] - 2026-11-16
### Aggiunto
- Prima versione: pagine HTML/CSS/JS, moduli, plugin WordPress in ambiente chiuso, backup, privacy, lingue, email, verifica in due passaggi, editor.

