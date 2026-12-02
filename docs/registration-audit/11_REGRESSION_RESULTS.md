# 11 — Risultati regressione

Aggiornamento: 2 dicembre 2026. Branch `feature/iscrizioni-complete`.

## Perimetro

Questo report riassume le prove già eseguite, documentate in [09_TEST_RESULTS.md](09_TEST_RESULTS.md). Le verifiche ulteriori sono rinviate, su richiesta del gestore, fino alla configurazione di Daybreak. L’aggiornamento del presente documento non comporta nuove esecuzioni.

La precedente versione è conservata in [11_REGRESSION_RESULTS_20261104.md](11_REGRESSION_RESULTS_20261104.md).

## Cambiamenti sottoposti a controllo

L’implementazione comprende schema completo e copia negli asset, nuova migrazione, helper di iscrizione/validazione/consensi, pagine pubbliche e del capitano, gestione staff, utility token, mailer con allegati e coda invii, integrazione con i pagamenti, numerazione e membership del capitano, moduli PDF e relativi stili.

Non è quindi più corretto descrivere il diff come limitato a schema, helper e test. Sono presenti anche modifiche applicative PHP e CSS e nuove dipendenze PDF/QR.

Nel working tree corrente compare inoltre una modifica a `shared/footer.php`, successiva alle prove qui registrate: resta da includere nella prossima regressione. Questo report non estende automaticamente i risultati a modifiche successive.

## Ambiente delle prove

- PHP 8.5.11 e 8.4.12; MySQL 8.0.30 in istanza separata su porta 13307.
- Dati sintetici, database e sessioni dedicati ai test; nessuna modifica al database applicativo.
- Server HTTP locale e cattura SMTP locale vincolata a destinatari `example.invalid`.
- Chrome headless con profilo temporaneo e viewport desktop, tablet e telefono.
- Servizi temporanei chiusi e database di test rimossi al termine. Nessun deploy o invio a caselle reali.

## Risultati

| Area | Prove eseguite | Esito | Limite dell’evidenza |
|---|---|---|---|
| Sintassi PHP | Lint di 47 file modificati/nuovi | PASS | Fotografia dei file presenti al momento del controllo, non delle modifiche successive. |
| Dati, età e identità | 13 controlli di validazione e 19 su identità/recupero verifica | PASS | CF verificato per formato/checksum; non costituisce verifica dell’identità della persona. |
| Login e autorizzazioni | 51 controlli staff; matrice di 272 controlli per ciascuna variante pulita/legacy; login capitano e staff via HTTP | PASS MIRATO | Non equivale alla verifica HTTP di ogni pagina dell’intero sito. |
| Squadre, inviti e rose | Suite integrata di 54 controlli e casi HTTP | PASS MIRATO | Comprende capitano nella rosa, minori con autorizzazione cartacea, inviti eccezionali, limiti, ritiri e sostituzioni. |
| Numeri di maglia | 35 controlli dedicati | PASS | Sincronizzazione numero del capitano, unicità attiva e conservazione dei ritirati. |
| Concorrenza | Richieste parallele per ultimo posto squadra, ultimo posto in rosa e consumo dello stesso token | PASS | Un solo successo per ciascun ultimo posto/token; prove a due richieste concorrenti, non test di carico prolungato. |
| Pagamenti e approvazione | Fixture DB, ricalcolo dello stato squadra e approvazione staff | PARZIALE | Verificato che la quota da sola non approva la squadra e che il mancato saldo impedisce l’approvazione. I form HTTP di inserimento/modifica/eliminazione dei pagamenti non sono stati provati in questo ciclo. |
| Schema fresco e upgrade | 341 controlli da schema unificato precedente e schemi modulari | PASS MIRATO | Conservati record sintetici e importi. Confronto della struttura iscrizioni e dei vincoli pertinenti; differenze storiche POS/audit restano fuori dal confronto di equivalenza. |
| Sicurezza delle nuove route | 101 controlli HTTP/SMTP/concorrenza e 31 negativi aggiuntivi | PASS MIRATO | Inclusi CSRF, IDOR, origine login, token errati/scaduti/invalidati, XSS in output, identificatori ostili e versioni documenti. Non è un penetration test esaustivo. |
| UI dei form | 35 controlli browser a 1440/768/390 pixel | PASS AUTOMATICO | Nessun overflow orizzontale o eccezione JS osservata. Risorse CDN escluse; navbar completa, font e controllo manuale finale restano da verificare. |
| PDF e QR | Rendering e ispezione del campione sintetico; decodifica QR | PASS SUL CAMPIONE | Una pagina leggibile e QR diretto all’area staff tramite riferimento opaco. Stampa fisica e casi con dati eccezionalmente lunghi non verificati. |
| Email | SMTP locale con otto messaggi catturati, cinque allegati PDF per il modulo minorenne, errore e reinvio | PASS LOCALE | Non verificati SMTP del dominio, recapito nelle caselle reali o configurazione del provider. |
| POS | 42 controlli della suite esistente su tabelle temporanee | PASS MIRATO | Regressione dei casi coperti dalla suite, non dell’intera interfaccia POS. |
| Calendario, risultati ed eventi partita | Nessuna suite dedicata eseguita in questo ciclo | RINVIATO | Non viene dedotta l’assenza di regressioni dal solo fatto che le route non siano state modificate. |
| Dipendenze | Composer validate, requisiti piattaforma e audit | PASS CON AVVISI | Nessun advisory segnalato il 2 dicembre. Il vecchio Composer locale emette deprecazioni su PHP 8.5 e avvisi sui metadati di pubblicazione. |

I conteggi delle suite includono controlli di preparazione fixture e assenza di errori PHP. Non vanno interpretati come altrettanti scenari indipendenti né come copertura completa del sito.

## Difetti emersi durante la regressione

Sono stati corretti e ricontrollati:

1. Il secondo signup di una richiesta pendente, quando il primo aveva occupato l’ultimo posto squadra, mostrava il limite raggiunto invece del recupero verifica.
2. Uno snapshot REPEATABLE READ precedente al blocco consentiva a due inviti concorrenti di superare il limite di dieci partecipanti. Le transazioni interessate usano ora READ COMMITTED insieme ai blocchi di torneo e squadra.
3. L’upgrade legacy aggiungeva `sostituisce_id` senza il relativo vincolo verso il giocatore precedente. La nuova migrazione aggiunge il vincolo quando assente.

Dettagli, script e limiti sono riportati nel documento dei risultati dei test.

## Verifiche rinviate

Dopo la configurazione di Daybreak restano da pianificare:

- smoke test dell’ambiente effettivo: HTTPS/cookie, URL, regole del web server, permessi file e download protetti;
- versioni PHP/DB ed estensioni dell’hosting scelto, con eventuale verifica Netsons;
- SMTP effettivo e recapito a caselle di prova concordate;
- backup/ripristino e preflight dello schema e dei dati esistenti prima della migrazione;
- flussi HTTP dei pagamenti manuali, calendario/eventi/risultati e modifica corrente al footer;
- controllo manuale finale di UI/navbar, font e stampa dei documenti definitivi.

Il percorso genitore tramite OTP è stato sostituito dal modulo cartaceo. La cancellazione a fine torneo è manuale a cura del gestore: non sono attività automatiche rimaste incompiute.

## Conclusione

Le prove locali documentate non hanno lasciato errori aperti nei casi effettivamente coperti, dopo le correzioni indicate. Le aree parziali o rinviate restano esplicite: non è attestata la regressione completa del sito o la compatibilità con l’ambiente di destinazione.
