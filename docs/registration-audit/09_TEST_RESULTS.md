# 09 — Risultati dei test

Aggiornamento: 2 dicembre 2026. Branch `feature/iscrizioni-complete`.

## Stato delle verifiche

Le verifiche locali sotto elencate sono state eseguite. Le ulteriori prove sono **rinviate su richiesta del gestore**, fino alla configurazione di Daybreak. Questo documento registra i risultati osservati; non attesta un rilascio sull’hosting di destinazione.

Il resoconto del 4 novembre è conservato in [09_TEST_RESULTS_20261104.md](09_TEST_RESULTS_20261104.md). I vecchi stati BLOCKED si riferiscono a quella fotografia storica.

## Requisiti aggiornati

- Genitori: modulo cartaceo scaricabile e inviato via email, ricevibile anche tramite WhatsApp e validato dallo staff. Link genitore con OTP e raccolta online dei suoi dati sono stati sostituiti da questa procedura: non sono verifiche pendenti.
- Inviti squadra dopo la chiusura: consentiti dall’amministrazione, sempre entro il limite configurato.
- Partecipanti: capitano incluso nella rosa di 8–10 persone; sostituzioni con conservazione dello storico.
- Cancellazione a fine torneo: manuale a cura del gestore. Non è previsto un processo automatico da testare.
- L’hosting indicato è probabilmente Netsons; la destinazione definitiva non è ancora verificata.

## Ambiente e isolamento

PHP CLI 8.5.11 e 8.4.12, MySQL 8.0.30, Chrome in modalità headless con profilo temporaneo. MySQL di prova usa `127.0.0.1:13307` e una cartella dati dedicata sotto `storage/registration-test/mysql-identity`; non usa la cartella dati di Laragon. HTTP locale su `127.0.0.1:18765`, SMTP di cattura su `127.0.0.1:13308`.

I dati sono sintetici e i destinatari terminano con `@example.invalid`. Nessuna email reale è stata inviata, nessuna migrazione o cancellazione ha interessato il database applicativo. I servizi temporanei vengono chiusi al termine dell’esecuzione.

## Risultati eseguiti

| Verifica | Esito | Evidenza |
|---|---|---|
| Dati persona, CF ed età | PASS — 13 controlli | `tests/registration/validation_test.php`: soglie 16/18, compleanni, date invalide/future, email e checksum CF. |
| Identità e recupero verifica | PASS — 19 controlli | `tests/registration/identity_test.php`: richieste pendenti distinte da duplicati reali, esclusione del proprio giocatore, recupero senza duplicare account/squadra, token monouso, errore e retry simulati, rate limit con fusi differenti. |
| Flusso integrato | PASS — 54 controlli | `tests/registration/workflow_test.php`: signup, verifica email, adulti/minori, firma cartacea, quota e approvazione separate, sostituzioni, limiti, chiusura/riapertura, inviti eccezionali e outbox. Eseguito anche su PHP 8.4.12, oltre a 8.5.11. |
| Migrazioni | PASS — 341 controlli | `tests/registration/migration_test.php`: upgrade dallo schema unificato precedente e dagli schemi modulari; conservati record sintetici di account, rose, consensi e pagamenti. Controllati colonne, vincoli pertinenti e trigger aggiornati. |
| Autenticazione staff | PASS — 51 controlli | `tests/auth/staff_auth_test.php`, su database isolato ammesso dall’allowlist e percorso sessioni dedicato. |
| Autorizzazioni staff | PASS — 272 controlli per variante | `tests/auth/authorization_matrix_test.php`, eseguito sia su schema pulito sia su schema legacy aggiornato. |
| HTTP, SMTP e concorrenza | PASS — 101 controlli | `tests/registration/http_test.py`: endpoint reali, sessioni e ruoli, CSRF, IDOR, signup e verifica via POST, ricezione SMTP locale, allegati PDF, rifiuto SMTP e reinvio dello staff, input ostili e richieste simultanee. Otto messaggi accettati dal solo server di cattura locale. |
| HTTP negativi aggiuntivi | PASS — 31 controlli | `tests/registration/security_http_test.py`: token scaduti/invalidati/di tipo errato, login da origine esterna, revoche e approvazioni senza CSRF, tentativi di modificare altre squadre, vecchia conferma digitale disabilitata e modulo riferito a documenti diversi. |
| Browser e layout | PASS — 35 controlli automatici | `tests/registration/browser_test.py`: viewport 1440/768/390, nessuno scorrimento orizzontale, campi e pulsanti allineati, checkbox/colore compatti, mostra/nascondi password, modulo minorenne e schermate staff. Nessuna eccezione JavaScript osservata. |
| PDF | PASS sul campione sintetico | PDF renderizzato e ispezionato: una pagina leggibile, QR decodificabile verso l’area staff tramite riferimento opaco. Il codice non contiene anagrafica o token di accesso del partecipante. Gli allegati SMTP sono PDF validi. |
| Numeri e impostazioni squadra | PASS — 35 controlli | `tests/teams/settings_test.php`, con fixture aggiornate alla membership del capitano: numerazione coerente, nessun falso duplicato sul proprio numero e ritirati esclusi dalle assegnazioni attive. |
| Regressione POS | PASS — 42 controlli | `tests/pos/staff_orders_test.php` su copie temporanee delle tabelle nel database isolato. |
| Sintassi PHP | PASS — 47 file | `php -l` su file PHP modificati e nuovi, inclusi gli script di test presenti al momento del controllo. |
| Dipendenze | PASS con avvisi dello strumento | Composer validate/check-platform-reqs completati; audit del 2 dicembre: `advisories: []`. Composer 2.4.1 emette deprecazioni su PHP 8.5 e avvisi sui metadati di pubblicazione mancanti, non errori applicativi. |

I conteggi sono quelli delle rispettive suite: includono controlli di fixture e assenza di errori PHP, oltre agli scenari funzionali. Non equivalgono a un audit esaustivo di sicurezza.

## Difetti trovati e corretti durante le prove

1. **Secondo signup sull’ultimo posto disponibile:** il controllo di capienza precedeva il riconoscimento di una richiesta già salvata. Ora un account pendente viene riconosciuto prima del limite e può recuperare la verifica senza creare una seconda squadra.
2. **Concorrenza sull’ultimo posto in rosa:** la lettura iniziale poteva fissare uno snapshot REPEATABLE READ precedente al rilascio del blocco. Due inviti simultanei potevano essere entrambi accettati. Le transazioni di iscrizioni e i relativi aggiornamenti staff/pagamenti usano ora READ COMMITTED, mantenendo i blocchi di torneo e squadra. La prova parallela accetta un solo invito e mantiene dieci partecipanti attivi.
3. **Migrazione legacy delle sostituzioni:** mancava il vincolo `giocatori.sostituisce_id → giocatori.id`. La migrazione lo aggiunge solo se assente, conservando i dati.

La suite HTTP verifica inoltre due signup simultanei per l’ultimo posto squadra e due consumi simultanei dello stesso token: un solo successo in entrambi i casi.

## Limiti delle prove completate

- Il confronto delle migrazioni riguarda la struttura delle iscrizioni e i vincoli pertinenti. Differenze storiche di POS e `staff_audit_log` non sono state modificate per ottenere un’equivalenza artificiale degli schemi.
- Il server HTTP è PHP integrato con un router che riproduce i blocchi dei percorsi interni; la configurazione reale di Apache/hosting non è stata provata.
- I test browser escludono risorse CDN esterne. Gli screenshot sono salvati; il controllo manuale finale dell’interfaccia, dei font e della navigazione nell’ambiente definitivo resta da fare.
- Il controllo visuale PDF riguarda il campione sintetico esaminato. Dati eccezionalmente lunghi, stampa fisica e revisione dei testi da parte del legale restano da verificare.
- La cattura SMTP locale prova l’invio applicativo e gli allegati, non la consegna nella casella reale, l’autenticazione del dominio o l’accettazione da parte del provider.
- Nessuna migrazione o bonifica dei dati reali è stata eseguita; i conflitti legacy devono essere valutati senza fusioni automatiche.

## Verifiche rinviate dopo la configurazione di Daybreak

Su indicazione del gestore, non vengono avviate ulteriori prove in questa fase:

- smoke test nell’ambiente configurato: URL, HTTPS/cookie, permessi file, download protetti e regole del web server;
- verifica delle versioni e delle estensioni PHP/DB dell’hosting scelto, inclusa l’eventuale destinazione Netsons;
- configurazione SMTP effettiva, invio a caselle di prova concordate, ricezione e apertura degli allegati;
- backup e ripristino dell’ambiente di destinazione, confronto con il suo schema e preflight dei dati esistenti prima della migrazione;
- controllo manuale finale desktop/telefono, navigazione e stampa dei moduli con i documenti definitivi.

Nessun deploy, merge o invio a destinatari reali è stato effettuato.

## Riproducibilità

Le suite di integrazione richiedono l’istanza MySQL isolata descritta sopra. Non usare il database applicativo per preparare le fixture. `tests/registration/test_support.php` verifica cartella dati e nomi dei database prima di crearli o ricrearli.

Per le suite che usano la configurazione applicativa, impostare `DB_HOST=127.0.0.1;port=13307` e il nome di un database isolato. Le suite auth richiedono anche `TB_AUTH_TEST_MODE=1`, `TB_AUTH_TEST_DB_HOST` e uno dei nomi previsti dalle rispettive allowlist. Usare un percorso sessioni scrivibile e dedicato.

Per HTTP/browser: generare le fixture con `TB_REGISTRATION_KEEP=1`, avviare PHP con `tests/registration/router.php` e le variabili del database di test, impostare `SITE_URL=http://127.0.0.1:18765` e SMTP locale su porta 13308. La suite HTTP avvia il proprio server di cattura, vincolato a destinatari `example.invalid`. Le prove browser usano Chrome e gli strumenti installati nella cartella di test, senza profili personali.

Output diagnostici, PDF e screenshot sintetici sono sotto `storage/registration-test/`, esclusa da Git. I dati dell’istanza temporanea possono essere ricreati per una futura esecuzione.
