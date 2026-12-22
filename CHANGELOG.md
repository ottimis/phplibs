# Changelog

## [9.3.2] - 2026-12-22

Nessuna modifica al codice della libreria: completa la 9.3.1 sulle dipendenze indirette.

### Security

- **Versioni vulnerabili delle dipendenze indirette escluse con `conflict`** in `composer.json`. La libreria non le richiede direttamente (arrivano da `aws/aws-sdk-php` e `zircote/swagger-php`), quindi il minimo si alza vietando gli intervalli con advisory aperte:
  - `guzzlehttp/guzzle` `<7.19.1` e `8.0.0`–`8.8.0` (12 advisory: header `Proxy` usato come proxy HTTP, aggiramento dei controlli sull'host, credenziali del proxy inviate all'origine, cookie)
  - `guzzlehttp/psr7` `<2.13.4` (host confusion)
  - `mtdowling/jmespath.php` `<2.9.4` (esecuzione di codice locale dalla cache condivisa)
  - `symfony/yaml` e `symfony/filesystem` sotto `5.4.56`, `6.4.50`, `7.4.23`, `8.1.11` (DoS del parser YAML, path che escono dalla directory base)

### Cosa cambia per i progetti

- Aggiornando la libreria, Composer porta anche questi pacchetti a una versione corretta; se un progetto li blocca a una versione vulnerabile con un proprio vincolo, `composer update` si ferma con un conflitto invece di installarla.
- Nessun salto di major imposto: Guzzle 7 resta ammesso (da `7.19.1`).
- Quando esce una nuova advisory su uno di questi pacchetti si aggiorna l'intervallo qui; verifica: `composer audit` (oggi senza segnalazioni sul lock della libreria).

## [9.3.1] - 2026-12-22

Nessuna modifica al codice della libreria: solo vincoli delle dipendenze, per portare i progetti su versioni corrette dal punto di vista della sicurezza.

### Security

- **`slim/slim` da `4.15.2` (versione esatta) a `^4.16.3`**. La versione esatta obbligava ogni progetto a restare su una Slim con quattro advisory aperte: DoS dal parsing dei body XML (GHSA-jjw6-p6v3-7mc7, GHSA-h797-3cr3-pc3x, high), aggiramento dei vincoli di rotta con doppia percent-decodifica (GHSA-h377-p8x2-prf9), override `_METHOD` verso metodi sicuri. Con il vincolo `^` le prossime patch di Slim 4 arrivano con un `composer update` del progetto, senza aspettare una release della libreria.
- **`slim/psr7` da `^1.7.0` a `^1.9.0`** (normalizzazione dei nomi degli header, host confusion in `Uri`, CPU esponenziale sugli upload annidati, attributi iniettabili in `Set-Cookie`).
- **`smarty/smarty` da `>=v5.4.3` a `^5.9.5`** (iniezione di codice PHP nei file di cache e via `$smarty.const`, bypass di `{strip}`, uscita dalla sandbox). Il vincolo ora ha anche un limite superiore: niente Smarty 6 senza una release della libreria.

### Cosa cambia per i progetti

- Gli argomenti di rotta non vengono più decodificati due volte: `/items/%2532` non corrisponde più a `{id:[0-9]+}`. Un progetto che contava sulla doppia decodifica (valori con `%` letterale nel path) va verificato.
- `_METHOD` nel body non può più trasformare una POST in GET/HEAD/OPTIONS (solo con `MethodOverrideMiddleware`).
- I body XML con DOCTYPE che dichiara entità o default di attributi vengono rifiutati (`getParsedBody()` = `null`); il parsing XML richiede `ext-dom`.
- Restano a carico del `composer update` di ogni progetto le dipendenze indirette con advisory aperte, che la libreria non vincola: `guzzlehttp/guzzle`, `guzzlehttp/psr7`, `mtdowling/jmespath.php`, `symfony/filesystem` (da `aws/aws-sdk-php`) e `symfony/yaml` (da `zircote/swagger-php`). Verifica: `composer audit`.

## [9.3.0] - 2026-12-22

Nessun breaking change: con soli scalari nel `$where` `upsert()` genera la stessa SQL di prima; nessuna firma cambia. Contratto: `_shared/api/phplibs-9.3.0-upsert-update-in.md`.

### Added

- **`upsert(UPSERT_MODE::UPDATE, …)`: `Utils::in([...])` nel `$where` diventa `IN (…)`** (`['id' => Utils::in([3, 7, 9])]` → `WHERE id IN ('3', '7', '9')`), anche insieme a scalari (`=`). Aggiorna un insieme di righe con una query, senza `upsert()` in ciclo e senza `upsertMany()` su righe esistenti (che su MySQL/MariaDB in strict mode fallisce con 1364 sulle colonne `NOT NULL` non passate).
  - `Utils::in(array $values)` restituisce un `ottimis\phplibs\WhereIn` (final). **Un array nudo nel `$where` non diventa mai `IN`**: è un errore senza query (prima era un `TypeError`). Un array può arrivare dall'input (body JSON, `?id[]=1&id[]=2`), un `WhereIn` no: un valore di input non può trasformare un `=` in un `IN`.
  - Elementi: solo scalari non null, stesso escaping degli scalari, duplicati rimossi; `null`/array/oggetti → errore senza query (`success: 0`, o `DbQueryException` dentro `transaction()`/con `DB_STRICT_WRITES`).
  - Lista vuota → nessuna query, `success: 1`, `affectedRows: 0`, `sql: ''`. Mai `IN ()` né UPDATE senza filtro.
  - Oltre 1000 valori: una query per blocco (con più liste lunghe, per combinazione di blocchi), `affectedRows` sommato, `sql` = ultima query. Atomicità tra blocchi solo dentro `transaction()`; fuori, su errore i blocchi precedenti restano scritti e il risultato ha `failedChunk`.
  - Errori e log come l'UPDATE esistente (log senza valori, `sql`/`error` nel risultato). MySQL/MariaDB e PostgreSQL.
- Test: `php tests/UpdateInTest.php` (senza DB), `php tests/UpdateInIntegrationTest.php` (MySQL 8.4, MariaDB 11, PostgreSQL 17 via `IT_MYSQL`/`IT_PGSQL`).

## [9.2.0] - 2026-12-02

Mai taggata da sola: rilasciata insieme alla 9.3.0 (il primo tag che la contiene è `9.3.0`).

Nessun breaking change: tutto dietro il flag `DB_NATIVE_TYPES`, spento di default. A flag spento i fetch restituiscono gli stessi tipi della 9.1.0 e `json()` converte come prima. Nessuna firma pubblica o protetta esistente cambia (`php tests/CompatibilityTest.php`). Contratto: `_shared/api/phplibs-9.2.0-db-native-types.md`.

### Added

- **`DB_NATIVE_TYPES=true`** (letta con `Env::flag()`, un solo flag globale): `dataBase` (MySQL/MariaDB) e `dataBasePgsql` restituiscono da `fetchassoc()`/`fetcharray()`/`fetchobject()` valori con il tipo della colonna del risultato (alias, join, aggregati, espressioni), anche con il result passato esplicitamente; vale quindi per `select()`, `dbSelect()`, `comboList()` e per le query raw. Interi (`TINYINT`…`BIGINT`, `YEAR`, `BIT`, PG `int2/4/8`, `oid`) → `int`, `BIGINT UNSIGNED` fuori range → `string`; `FLOAT`/`DOUBLE` → `float`; `DECIMAL`/`NUMERIC` → `float` (`int` senza parte decimale, `string` se intero fuori range o `NaN`); testo, date, `JSON` e tutto il resto → `string` qualunque sia il contenuto; `NULL` → `null`; `boolean` PG → `bool`.
- Con il flag acceso **`RouteController::json()` non converte più**: serializza i tipi come arrivano, quindi una colonna `VARCHAR` con `"12345"`/`"20100"` resta stringa (prima diventava numero, mentre `"00100"` restava stringa: la stessa colonna cambiava tipo da riga a riga). Per le colonne numeriche il JSON è identico byte per byte a quello a flag spento (`DECIMAL` `10.00` → `10`, `19.90` → `19.9`, `SUM`/`COUNT`, `BIGINT` ai limiti); unica differenza: un `DOUBLE` MySQL scritto dal server in notazione esponenziale (`1e20`) esce come numero invece che come stringa.
- **`ottimis\phplibs\NativeTypes`** (final): la logica di cast dai metadati, un'istanza per result. MySQL: mappa da `mysqli_fetch_fields()` una volta per result (non si usa `MYSQLI_OPT_INT_AND_FLOAT_NATIVE`: lascia `YEAR` stringa e restituisce i `DOUBLE` interi come `5.0`). PostgreSQL: PDO dà già `int`/`float`/`bool`, resta da castare solo `NUMERIC`; dato che `getColumnMeta()` esegue query di catalogo (`pg_class`/`pg_type`) per ogni colonna, il tipo si chiede solo per le colonne in cui compare una stringa di forma numerica, una volta per result.
- Test: `php tests/NativeTypesTest.php` (senza DB), `php tests/NativeTypesIntegrationTest.php` (MySQL/MariaDB/PostgreSQL reali via `IT_MYSQL`/`IT_PGSQL`, altrimenti skip).

### Limiti noti

- `OGPdo`, `PdoConnect`, `PSQL`, `PdoOA` (es. SQL Server) non castano: con il flag acceso `json()` non converte più nemmeno i loro risultati. Chi li usa per dati serviti con `json()` tiene il flag spento o casta i campi numerici.
- Costo misurato (PHP 8.5, 50k righe, 4 colonne da castare): ~30 ms in più per il cast.
- La 10.0.0 accenderà il flag di default e rimuoverà la conversione per valore di `json()`.

## [9.1.0] - 2026-11-21

Nessun breaking change: senza `transaction()` e senza `DB_STRICT_WRITES` il comportamento e il valore di ritorno di `upsert()`/`upsertMany()`/`select()` e dei metodi `startTransaction()`/`commitTransaction()`/`rollbackTransaction()` non cambiano (anche un BEGIN legacy annidato resta un BEGIN). Nessuna firma pubblica o protetta esistente cambia (verificato per riflessione su tutte le classi rispetto alla 9.0.1): le sottoclassi di `dataBase`/`dataBasePgsql` scritte per la 9.0.1 continuano a caricarsi, anche se hanno metodi con gli stessi nomi degli interni nuovi (che sono `private`), e il campo `error` dei risultati ha lo stesso formato di prima, array compresi per gli adapter che lo restituiscono. Origine: review di sicurezza di un progetto che usa la libreria (scritture fallite in silenzio dentro le transazioni, valori SQL nei log, IP del client falsificabile).

### Added

- **`Utils::transaction(callable $fn): mixed`** — apre la transazione, esegue `$fn($utils)`, fa commit e restituisce il valore di `$fn`; su qualsiasi `Throwable` fa rollback e rilancia. Dentro `transaction()`:
  - ogni query fallita lancia **`ottimis\phplibs\DbQueryException`**: `upsert()`, `upsertMany()` (anche righe con colonne diverse), `select()`, query raw via `dataBase->query()`/`dataBasePgsql->query()` sulla stessa connessione, sia con `mysqli_report` attivo (default) sia spento;
  - una query fallita (o un'eccezione, o un `rollbackTransaction()` interno) **condanna** la transazione: da quel momento la connessione rifiuta ogni altra query con `DbQueryException` ("transaction aborted") finché la transazione non si chiude, e alla fine si fa rollback anche se `$fn` ha catturato l'eccezione. Serve perché dopo un deadlock (1213) MySQL ha già annullato la transazione e le scritture successive andrebbero in autocommit; PostgreSQL si comporta già così (25P02);
  - annidamento: una `transaction()` dentro un'altra (anche da un'altra istanza `Utils` sulla stessa connessione) **o dentro una transazione aperta con `startTransaction()`** si unisce a quella, senza BEGIN (che su MySQL committerebbe la transazione in corso); a chiudere è chi l'ha aperta. Se la transazione esterna legacy è stata condannata da una `transaction()` interna, il suo `commitTransaction()` fa rollback e lancia `DbQueryException` invece di committare dati parziali;
  - `startTransaction()`/`commitTransaction()` chiamati dentro (servizi esistenti) non fanno nulla; `rollbackTransaction()` dentro condanna la transazione;
  - commit fallito: anche quando il driver lo segnala con `false` (mysqli con `mysqli_report` spento, connessione caduta) `transaction()` fa rollback e lancia `DbQueryException` (`COMMIT`), mai un ritorno normale;
  - lo stato segue quello che è successo davvero nel database, distinguendo il certo dall'incerto: ogni statement (`query()`, `multi_query()`) passa da un unico percorso che su errore registra subito la diagnostica (codice, SQLSTATE, messaggio) e classifica l'effetto dai soli codici (`schemas\TX_FAILURE`): `STATEMENT` (transazione ancora aperta), `TRANSACTION_ENDED` (deadlock, connessione persa: una transazione legacy non risulta più aperta e una `transaction()` successiva fa il suo BEGIN), `UNCERTAIN` (lock wait timeout 1205: dipende da `innodb_rollback_on_timeout` e dal tipo di lock, un timeout sui metadata lock lascia la transazione aperta). Con stato incerto `transaction()` non fa BEGIN (committerebbe le scritture precedenti) né si unisce (scriverebbe in autocommit): lancia `DbQueryException` finché il codice che ha aperto la transazione non la chiude con `commitTransaction()`/`rollbackTransaction()`. Il codice legacy continua come prima;
  - la diagnostica interna (codice, SQLSTATE, messaggio dell'ultimo statement fallito) è catturata al momento dell'errore, separata dall'API storica: `txLastFailure()` per log e classificazione, mentre `error()` resta quella del driver con firma e formato di sempre. La classificazione non interroga mai il server;
  - `multi_query()` dentro `transaction()` legge e controlla ogni statement (mysqli segnala nel valore di ritorno solo il primo): uno statement fallito lancia e condanna la transazione. Fuori da `transaction()` invariata;
  - lo stato della transazione è della connessione: nuova interfaccia **`Interfaces\TransactionAwareInterface`** (`txBegin()`, `txEnd()`, `txIsManaged()`, `txIsOpen()`, `txMarkRollbackOnly()`, `txLastFailure()`: prefisso `tx` per non scontrarsi con metodi di sottoclassi esistenti; API per la libreria, non per il codice applicativo) implementata da `dataBase` e `dataBasePgsql` con il trait `Traits\TransactionState`, i cui interni sono tutti `private`. `transaction()` su un adapter che non la implementa lancia `LogicException`; i metodi storici restano disponibili per qualsiasi `DatabaseInterface`, che resta invariata.
- **`DbQueryException`** (estende `RuntimeException`): `getOperation()`, `getTable()`, `getColumns()`, `getDriverCode()`, `getSqlState()`, `getDescription()`; messaggio `"<OP> on <table> (<colonne>) failed: [<sqlstate>/<codice>] <descrizione>"`, mai i valori e nessuna `previous` (l'eccezione del driver contiene i valori e Sentry invia anche le eccezioni concatenate). Statici: `describeError(string $sqlState, string $driverCode)`, `fromThrowable()`, `fromCodes()`, `codesOf()`, `codesFromMessage()`, `describe(string $sql)`, `isDriverException()`. `describe()` legge solo l'inizio della query (prima parola in allow-list, tabella solo per INSERT/REPLACE/UPDATE/DELETE): un `FROM` dentro un letterale non diventa mai la tabella.
- **`DB_STRICT_WRITES`** (default spento, letta con `Env::flag()`): `upsert()`/`upsertMany()` lanciano `DbQueryException` anche fuori da `transaction()`. Le letture fuori da `transaction()` non cambiano.
- Test di compatibilità con la 9.0.1: `php tests/CompatibilityTest.php` (sottoclassi dei driver, adapter con `error()` array).
- **`ottimis\phplibs\ClientIp`**: `resolve(ServerRequestInterface): string`, `fromServer(array $server, ?string $forwardedFor = null): string`, `isTrusted(string): bool`. Parte da `REMOTE_ADDR`; solo se è un proxy fidato percorre `X-Forwarded-For` da destra a sinistra scartando i proxy fidati: il primo indirizzo non fidato è il client. Header assente, malformato o di soli proxy fidati → `REMOTE_ADDR`; `REMOTE_ADDR` assente → `''`. `Client-IP`/`X-Real-IP`/`Forwarded` ignorati. IPv4, IPv6, porte e IPv4-mapped gestiti; una voce IPv4-mapped di `TRUSTED_PROXIES` (`::ffff:10.0.1.10`, `::ffff:10.0.0.0/104`) diventa la rete IPv4 corrispondente convertendo insieme indirizzo e prefisso.
- **`TRUSTED_PROXIES`**: CIDR o IP separati da virgola, sostituisce il default `127.0.0.0/8, 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, 100.64.0.0/10, 169.254.0.0/16, ::1/128, fc00::/7, fe80::/10`. Vuota = nessun proxy fidato. Con un CDN davanti al load balancer vanno aggiunti i suoi range.
- Test: `php tests/TransactionTest.php`, `php tests/SqlLogRedactionTest.php`, `php tests/ClientIpTest.php`, `php tests/TransactionIntegrationTest.php` (MySQL/MariaDB/PostgreSQL reali via `IT_MYSQL`/`IT_PGSQL`, altrimenti skip).

### Security

- **I log di errore di `Utils` non contengono più i valori delle query.** `upsert()`, `upsertMany()`, `select()` e `dbSelect()` concatenavano la query completa (hash di password, token di reset, dati personali) nel messaggio, verso tutti i driver del Logger, Sentry e `error_log`. Ora il messaggio contiene operazione, tabella, nomi delle colonne, codice d'errore del driver e messaggio del driver ripulito; i dettagli strutturati vanno in `$data` (`operation`, `table`, `columns`, `driverCode`, `sqlState`, `chunk`). La query completa resta nel messaggio solo con `Env::isLocal()`. Codici invariati (`DBSQL`, `DBSLC2`); nuovo `DBTRX` per commit/rollback di `transaction()`.
- **Il testo dell'errore del driver non viene mai letto né copiato.** Il messaggio è costruito solo da metadati affidabili: operazione, tabella e colonne (dal chiamante o dall'inizio della query), SQLSTATE, codice del driver e una descrizione presa da tabelle fisse indicizzate da quei codici (`1062` → `duplicate entry`, `23505` → `unique violation`, classe `22` → `data exception`, …, altrimenti `database error`). Nessuna analisi del testo libero: valori con a capo, apici o che imitano il formato non hanno alcuna strada verso l'output. Senza l'eccezione originale (eventi Sentry) i codici si leggono solo dal prefisso `SQLSTATE[…]` che PDO antepone al messaggio. Con `Env::isLocal()` il log aggiunge il messaggio originale del driver e la query.
- **`slimErrorHandler()`**: per `mysqli_sql_exception` e `PDOException` non gestite il messaggio nel log è costruito dai soli codici dell'eccezione (prima `near '…'` o `Key (email)=(…)` finivano nei log). `?debug=1` (solo con `ERROR_DETAILS_ENABLED` fuori produzione) mostra ancora il messaggio originale.
- **Sentry** (`Redactor::sentryEvent`): il valore delle eccezioni DB (anche concatenate) è sostituito dal messaggio costruito dai codici dell'eccezione originale (hint di Sentry) e, negli eventi con un'eccezione DB, gli argomenti dei frame vengono rimossi (`$sql` e i dati passati a `upsert()` non hanno nomi di chiave riconoscibili).
- `LoggerPdo::api()`/`LoggerPSQL::api()`: l'allowlist IP usa `ClientIp::resolve()`. Prima chiamava `Logger::get_client_ip()`, che non esiste (errore fatale a ogni richiesta con allowlist), e la logica privata dava la precedenza a `Client-IP`/`X-Forwarded-For` scritti dal client.

### Invariato (da sapere)

- `upsert()` restituisce ancora `sql` (query completa) ed `error` (messaggio originale del driver): non restituire quell'array al client.
- `select(['log' => true])` (codice `DBSLC1`) e `comboList(['log' => true])` loggano ancora la query completa: è un opt-in esplicito per il debug, da non lasciare nel codice.
- Fuori da `transaction()` le eccezioni del driver di `select()` e delle query raw risalgono come prima (`mysqli_sql_exception`/`PDOException`).

## [9.0.0] - 2026-10-23

### ⚠️ Breaking — cambio di comportamento di OGMail

- **Fuori produzione OGMail non invia più ai destinatari reali.** Senza `MAIL_REDIRECT_TO` (o `MAIL_GUARD_DISABLED=true`) nessuna mail parte: `send()` ritorna `success: true` e scrive una riga `warning` (code `MAIL_GUARD_BLOCKED`).
- **In produzione serve `ENV=production` (o `prod`, oppure `ENVIRONMENT` come fallback).** Ambiente non impostato o con un altro nome = non produzione: senza `MAIL_REDIRECT_TO` nessuna mail parte. Verificare la variabile su ogni deploy di produzione prima di aggiornare.
- Una `send()` bloccata non richiede più `SMTP_HOST` (la guard viene prima dei controlli di trasporto).
- `send()` non scrive più il fallback `strip_tags()` nel testo dell'oggetto (`mailText`): il fallback è calcolato a ogni invio.

### Added

- **`ottimis\phplibs\MailGuard`** (solo metodi statici): `route($to, $cc, $bcc, $subject, $channel): ?array`, `htmlBanner($route)`, `textBanner($route)`, `headers($route)`, `setLogger(?callable)` (test). Fuori produzione con `MAIL_REDIRECT_TO` (indirizzi validati e deduplicati) la mail va solo a quegli indirizzi, Cc/Bcc svuotati, oggetto prefissato `[TEST → a@x.com, b@x.com, c@x.com, +N] ` (max 3 indirizzi, CR/LF rimossi), banner rosso in testa all'html e banner testo con tutti i destinatari originali, header `X-Original-To`. Senza redirect valido: fail-closed (`null`), log via `Logger::warning()` con payload passato da `Redactor`. Da usare anche nei mailer di progetto che non passano da OGMail (es. Microsoft Graph).
- OGMail applica la guard in `send()`, `sendPHPMailer()` e `sendAWS()` (una volta per invio, senza modificare lo stato dell'oggetto: `send()` due volte dà lo stesso risultato). `X-Original-To` aggiunto via `addCustomHeader()` (PHPMailer) o negli header MIME raw sanificati (SES). Reply-To, CID e allegati invariati.
- Punto di estensione `protected OGMail::deliver(array $envelope, string $channel): OGResponse`: una sottoclasse riceve la busta effettiva (`to`, `cc`, `bcc`, `subject`, `html`, `text`, `headers`) al posto del trasporto, per testare il dirottamento senza rete.
- Variabili `MAIL_REDIRECT_TO`, `MAIL_GUARD_DISABLED` (letta con `Env::flag()`; spegnerla fuori produzione è una scelta consapevole del progetto).
- Test: `php tests/MailGuardTest.php`.

## [8.4.3] - 2026-10-21

### Fixed

- **Con `LOG_DRIVER=gelf`/`gelf-tcp` le eccezioni non gestite non arrivavano mai a Graylog.** `Utils::slimErrorHandler()` loggava `$data` con la chiave `id`, che il driver gelf passa a gelf-php come campo aggiuntivo `_id`: la spec GELF lo vieta, `MessageValidator` rifiuta il messaggio e `Publisher` lancia `RuntimeException("Message is invalid: additional field 'id' is not allowed")`. Il catch dell'handler notificava "Error in logging" e l'eccezione spariva da Graylog. Due correzioni:
  - `slimErrorHandler()` usa la chiave **`errorId`** al posto di `id` (stesso valore `uniqid()`, ancora nel messaggio `Exception <errorId> Message: ...`);
  - `Logger::log()`/`warning()`/`error()` con driver `gelf`/`gelf-tcp` rendono valide le chiavi di `$data` prima di passarle a gelf-php, rinominandole invece di scartarle: `id` → `ctx_id`, caratteri fuori da `[\w.-]` (rifiutati dalla validazione GELF 1.1) → `_`, chiave vuota → `ctx_`, chiavi intere di un array lista (che facevano fallire `setAdditional(string)` con `TypeError`) → `ctx_0`, `ctx_1`, … In caso di collisione con una chiave esistente si antepone altro `ctx_`. La rinomina avviene dopo `Redactor::redact()`, che continua a lavorare sui nomi originali. Gli altri driver non cambiano.

### Changed

- Nel log di `slimErrorHandler()` il campo `id` diventa `errorId`, per tutti i driver (anche `error_log`, logstash, aws, Sentry `extra_data`). Chi cerca o fa parsing dei log su quel campo va adeguato.

## [8.4.1] - 2026-10-08

### Fixed

- **`#[Validator(type: VALIDATOR_TYPE::FLOAT)]` rifiutava qualsiasi valore.** Il controllo faceva `settype($value, 'float')` e poi confrontava `gettype($value)` con `'float'`, ma PHP riporta i float come `"double"`: il confronto falliva sempre, anche per `1.2` o `"1.2"`. Ora `FLOAT` ha un controllo dedicato che verifica il valore originale prima di convertirlo:
  - accetta numeri JSON (`1.2`, `5`) e stringhe numeriche col punto (`"1.2"`, `"1e3"`) **o con la virgola decimale** (`"1,2"`, `"-0,5"`, `",5"`); in `validatedBody` arriva un `float`;
  - rifiuta stringhe non numeriche (`"abc"`, `"12abc"`), separatori delle migliaia (`"1.234,56"`, ambiguo), `INF`/`NAN`, booleani e array, senza mai troncarli (prima `"1,2"` sarebbe diventato `1.0`);
  - la virgola è sempre decimale: `"1,234"` vale `1.234`, non `1234`;
  - `min`/`max` lavorano sul valore convertito.

  Gli altri tipi (`INTEGER`, `BOOLEAN`, …) restano invariati.

## [8.4.0] - 2026-10-05

### Added

- **`Utils::upsertMany($table, $rows, $noUpdate = false, $conflictKeys = ['id'], $chunkSize = 500)`** — INSERT di più righe con una query per blocco invece di una per riga (~13-20x più veloce di `upsert()` in loop, misurato su MySQL 8.4, MariaDB 11 e PostgreSQL 17). Stesse conversioni dei valori e stessa gestione dei duplicati di `upsert()`. Su MySQL >= 8.0.19 il ramo update usa il row alias (`AS og_new`, `col = og_new.col`) al posto di `VALUES(col)`, deprecato; su MariaDB resta `VALUES(col)`. Ritorna `success`, `affectedRows`, `id` (ultima riga inserita, `null` se non determinabile), `chunks` e, su errore, `error`/`failedChunk`. Tutte le righe devono avere le stesse chiavi. Su PG le righe con la stessa chiave di conflitto vengono ridotte all'ultima.

### Removed

- **Quoting automatico dei nomi di colonna in `upsert()`, annunciato nella 8.0.1: non è mai stato attivo.** La modifica della 8.0.1 era finita nel corpo di `dbSql()` (allora una copia di `upsert()`, e rotta dalla stessa modifica), e quel corpo è stato sostituito nella 8.2.1. `upsert()` ha sempre passato i nomi di colonna così come sono, e così resta: nessun cambiamento di comportamento. Rimosso il metodo privato inutilizzato `quoteIdentifier()`. Per una colonna con nome riservato, passare la chiave già quotata.

## [8.3.0] - 2026-09-23

### Security

- **I log non contengono più password, token e segreti del body della richiesta.** `Utils::slimErrorHandler()` metteva `RequestParams => $request->getBody()` nel log di ogni eccezione: su login, reset password e cambio password finivano in chiaro in `error_log`, nel driver del Logger e in Sentry password, nuove password e token di reset. Ora:
  - `RequestParams` è il body decodificato (JSON, form, parsed body multipart con i soli nomi/dimensioni dei file) con le chiavi sensibili oscurate; un body non decodificabile non viene mai loggato grezzo (solo `content_type` e `length`);
  - `QueryParams` oscurati; nuovo `RequestHeaders` con i soli header in allowlist (`content-type`, `user-agent`, `origin`, …: niente `Authorization`/`Cookie`);
  - `Logger::log()`/`warning()`/`error()` oscurano `$data` prima di qualsiasi driver e del context Sentry;
  - Sentry: `before_send` oscura body, query string, header e cookie della richiesta allegata all'evento (il body è allegato di default, `max_request_body_size=medium`), gli argomenti delle funzioni nei frame (catturati quando `zend.exception_ignore_args` è spento, come nell'immagine base) ed extra/context.

### Added

- **`Redactor`** (`ottimis\phplibs\Redactor`): `redact($data)`, `requestBody($request)`, `requestHeaders($request)`, `isSensitiveKey($key)`, `sentryEvent($event)`. Chiavi sensibili per sottostringa, case-insensitive, ignorando `_`/`-` (`password`, `pwd`, `secret`, `token`, `authorization`, `cookie`, `apikey`, `privatekey`, `credential`, `sessionid`, `cvv`), a qualsiasi profondità.
- **`LOG_REDACT_KEYS`** — env con chiavi aggiuntive da oscurare, separate da virgola.

### Changed

- Il formato di `RequestParams` nel log di `slimErrorHandler()` cambia da stringa grezza ad array (o `null` se il body è vuoto). Chi fa parsing dei log su quel campo va adeguato.

## [8.2.0] - 2026-08-28

### Added

- **`TIMEZONE` — timezone dell'applicazione, condivisa tra PHP e DB.** Una sola variabile per il default PHP e per il timezone di sessione della connessione DB, con override sempre più specifici dove i due devono divergere. Catena, la prima definita vince: `DB_TIMEZONE_{name}` → `DB_TIMEZONE` → `TIMEZONE`. Nessuna definita (o vuota) = nessuna `SET` e default PHP invariato: retrocompatibile.
  - **Lato DB** (`dataBase` → `SET time_zone = '...'`, `dataBasePgsql` → `SET TIME ZONE '...'`, subito dopo la connessione): stesso schema di `SQL_MODE` ma valido su entrambi i driver. Logica condivisa nel trait `ottimis\phplibs\Traits\SessionTimezone`, ogni classe fornisce solo la sintassi del proprio dialetto. Il valore è validato prima di finire nel literal SQL (nome IANA, `UTC`/`SYSTEM`/`Local`, offset `+02:00`; max 64 caratteri): un apice o un `;` nell'env viene rifiutato con `RuntimeException`. Un timezone che il server rifiuta fa fallire la connessione invece di proseguire: continuare significherebbe leggere e scrivere date sfasate in silenzio.
  - **Lato PHP**: `Env::timezone(): ?string` legge la variabile, `Env::applyTimezone(): bool` imposta il default PHP (`date()`, `strtotime()`, `DateTime`). Da chiamare esplicitamente in `index.php` — la libreria non lo fa da sola, è stato globale del processo.
  - **⚠️ Attrito di formato tra i due consumatori**: MySQL senza tz tables caricate (`mysql_tzinfo_to_sql`, **assenti nelle immagini `mysql` ufficiali**) accetta solo l'offset `+02:00`, che però **non è un identificatore PHP valido** (`date_default_timezone_set('+02:00') === false`, come `SYSTEM`/`Local`). In quel caso: `TIMEZONE=Europe/Rome` per l'app e `DB_TIMEZONE=+02:00` solo per la connessione — è esattamente il motivo per cui esiste il livello intermedio. `applyTimezone()` in quel caso ritorna `false` senza toccare nulla né emettere warning. PostgreSQL conosce sempre i nomi IANA.
  - Non tocca `OGPdo`/`PdoConnect`, che restano con la configurazione del server.

## [8.1.0] - 2026-08-26

### Added

- **`Utils::serveOpenApi($response, $staticPath, $scanDirs = [])`** — serve la spec OpenAPI senza rigenerarla ad ogni richiesta. Finora ogni progetto chiamava `OpenApi\Generator` dentro l'handler di `/docs`: ~7 s di CPU e ~700 KB per GET su un endpoint pubblico, cioè un DoS gratuito. Ordine di risoluzione: gate chiuso → 404; `$staticPath` leggibile → file servito in streaming con `Cache-Control: public, max-age=3600`; `Env::isLocal()` + `$scanDirs` → generazione live con `Cache-Control: no-store` (in dev `src` è montato e la spec statica non esiste); altrimenti 404 `{"error":"docs_disabled"}`. Il 404 è identico nei due casi: non rivela se la spec sia stata buildata.
- **`Utils::buildOpenApi(array $dirs, string $out): int`** e il comando **`vendor/bin/og-openapi-build <scanDirs...> <out.json>`** — generano la spec a build-time (da chiamare nel `Dockerfile` del progetto, es. `RUN php vendor/bin/og-openapi-build routes classes schemas public/openapi.json`). Il comando avvisa su stderr se la spec risulta senza path (sintomo tipico di classi non autoloadabili: swagger-php le salta in silenzio e produce una spec vuota ma valida).
- **`Utils::serveSwaggerPage($response, $jsonEndpoint, $title)`** — variante di `getSwaggerPage()` che applica il gate e sa rispondere con status 404.
- **`Utils::docsEnabled(): bool`** — gate delle superfici di documentazione.
- **`DOCS_ENABLED`** — nuova env var. **Semantica invertita rispetto a `ERROR_DETAILS_ENABLED`/`LOGS_UI_ENABLED`**: quelli sono `flag && !isProduction()` (il flag non riapre mai la produzione), qui fuori produzione i docs sono aperti di default e in produzione servono `DOCS_ENABLED=true`. La spec è documentazione d'API, non disclosure di interni: chiuderla in produzione è il default sensato, riaprirla su una API pubblica è legittimo.

### Changed

- **`Utils::getSwaggerPage()` ora rispetta il gate docs**: in produzione senza `DOCS_ENABLED=true` restituisce la pagina 404 della libreria invece della Swagger UI (nessun riferimento all'endpoint della spec). La firma resta `string` per retrocompatibilità, quindi lo status resta quello impostato dal chiamante: per rispondere con un 404 corretto usare `serveSwaggerPage()`.
  - **Migrazione**: se la Swagger UI deve restare visibile in produzione, settare `DOCS_ENABLED=true`.

## [8.0.1] - 2026-08-18

### Fixed

- **`Utils::upsert()` quota gli identificatori di colonna** (backtick su MySQL, doppi apici su PostgreSQL, anche in forma `alias.colonna`): le parole riservate (`key`, `group`, `order`, `rank`, ...) funzionano senza intervento. Il nome tabella non viene quotato (può contenere alias/schema); su PG il quoting rende il nome case-sensitive, usare colonne minuscole.
- **`OGCache` preserva la parte decimale dei float** (`JSON_PRESERVE_ZERO_FRACTION`): un `19.0` messo in cache torna `float`, non più `int`.

## [8.0.0] - 2026-08-18

### Breaking Changes

- **Errori di validazione → 400 JSON strutturato (non più `text/plain`).** Il `ValidationMiddleware` (agganciato automaticamente alle route con `#[Schema]`) su errore risponde `{"error": "VALIDATION_ERROR", "message": "...", "errors": [{"field", "message"}, ...]}` con **tutti** i campi non validi, non solo il primo: `RouteController::validateRecord()` raccoglie ogni errore e lancia una `ValidationException` (`ottimis\phplibs\ValidationException`, estende `RuntimeException` → i catch esistenti continuano a funzionare) con la lista in `getErrors()` e il messaggio aggregato (`Validation failed: 'campo': msg; ...` — formato diverso dal vecchio `There is an error validating '...'`).
  - **Migrazione**: nessuna modifica ai controller. I client che facevano parsing del 400 `text/plain` devono leggere `message` (o `errors`) dal JSON.
- **Body vuoto con `#[Schema]` dichiarato: ora viene validato SEMPRE.** Prima della 8.0.0 una richiesta a body vuoto saltava del tutto la validazione; ora i campi `required` falliscono come per qualsiasi payload incompleto. Senza schema il comportamento è invariato.
  - **Migrazione**: se il body vuoto è legittimo su un endpoint con schema, rendere i campi `required: false` o togliere lo schema.
- **Body JSON malformato → 400 `{"error": "INVALID_JSON", "message": "Request body is not valid JSON"}`** (se non ci sono form param). Prima veniva silenziosamente trattato come body vuoto.
- **`?debug=1` in `Utils::slimErrorHandler()` ora richiede il flag esplicito `ERROR_DETAILS_ENABLED` (default: spento).** Prima bastava `ENVIRONMENT !== "production"`: la disclosure era dedotta dal nome dell'ambiente, e uno staging esposto su internet mostrava messaggi d'eccezione (query SQL, path interni) a chiunque. Doppia cintura: anche col flag acceso, in produzione la risposta resta il messaggio generico.
  - **Migrazione**: negli ambienti di sviluppo dove si usa `?debug=1`, settare `ERROR_DETAILS_ENABLED=true`. Senza flag il debug **non funziona più nemmeno in locale**.
- **Le rotte `/logs` di `Logger::api()` ora richiedono il flag esplicito `LOGS_UI_ENABLED` (default: spento → 404).** Stessa logica e stessa doppia cintura di `ERROR_DETAILS_ENABLED`: in produzione 404 anche col flag acceso.
  - **Migrazione**: settare `LOGS_UI_ENABLED=true` negli ambienti non-produzione dove si consulta `/logs`.
- **`ENV`/`ENVIRONMENT` consolidate nel nuovo accessor `Env` — cambia la risoluzione quando le due divergono o se ne setta una sola.** `ENV` è la canonica, `ENVIRONMENT` il fallback per i progetti storici: la prima definita vince (`?:`), la divergenza tra le due smette di essere significativa. Conseguenze osservabili:
  - `OGPdo`/`PdoConnect` prima facevano OR (bastava una delle due a dire produzione): ora se `ENV` è definita, `ENVIRONMENT` viene ignorata.
  - I siti che leggevano solo `ENVIRONMENT` (`Utils::slimErrorHandler`, `Logger::api`) ora vedono anche `ENV`: un progetto con solo `ENV=production` prima risultava *non*-produzione (bug), ora produzione.
  - **`prod` ora conta come produzione** accanto a `production` (`Env::isProduction()`): un deploy con `ENVIRONMENT=prod` prima risultava non-produzione (con `?debug=1` e `/logs` aperti!), ora è correttamente chiuso. Verificare i ConfigMap che usano questo valore.
  - Il matching è case-insensitive e con trim; nessuna delle due definita = non-produzione e non-local (degrado permissivo storico, ora mitigato dai flag espliciti sopra).
  - I check `local` per le credenziali AWS SSO (`OGMail`, `OGStorage`, `Logger` driver aws) mantengono la stessa semantica: attivano l'SSO **solo** in locale; staging e produzione continuano a usare la default credential chain (IAM role della EC2 / pod identity).

### Added

- **`Env`** (`ottimis\phplibs\Env`) — accessor unico per il nome dell'ambiente: `name()`, `is(...$names)`, `isProduction()`, `isLocal()`, `flag($name)` (parser booleano per flag espliciti: `true`/`1`/`on`/`yes`). Tutti i `getenv('ENV')`/`getenv('ENVIRONMENT')` della libreria passano da qui.
- **`OGHttp` — client HTTP completo**:
  - `request(string $method, string $url, mixed $body = null, array $headers = [])` generico + helper `put()`, `patch()`, `delete()`; `get()`, `post()`, `options()` accettano ora `$headers` per-richiesta.
  - `withHeaders(array $headers)` — header di default dell'istanza (i per-richiesta vincono, match case-insensitive); `withTimeout(int $seconds)` e timeout nel costruttore (`new OGHttp(10)`).
  - `asForm()` / `asJson()` — encoding del body array/object (`application/x-www-form-urlencoded` o JSON, default). Una stringa passa raw; un `Content-Type` esplicito negli header vince sempre.
  - Response arricchita (retrocompatibile): `headers` (header di risposta, nomi minuscoli, duplicati uniti con `", "`, solo l'ultima risposta in caso di redirect) e `error` (messaggio cURL su errore di trasporto, `null` altrimenti).
- **`ValidationException`** — porta la lista completa dei campi non validi (`getErrors()`).

## [7.3.1] - 2026-06-30

### Changed

- **`RouteController::json()` — il bare `"0"` ora diventa l'intero `0`** (prima era lasciato stringa). Dai progetti i valori arrivano dal DB (mysqli) come stringhe e `"0"` è quasi sempre un flag/contatore numerico (`id_status`, conteggi): tenerlo stringa creava l'asimmetria `id_status: 1` (numero) vs `id_status: 0` (stringa) che rompe i confronti `=== 0` lato frontend. La conversione resta lossless (nessuna cifra persa). Gli altri casi sono invariati: `"00100"`/`"01234567890"`/`"-0"` restano stringa, gli interi fuori dal range PHP restano stringa.

## [7.3.0] - 2026-06-30

### Added

- **`RouteController::json()` — helper per response JSON con conversione numerica LOSSLESS.** Le route serializzavano spesso le response con `json_encode(..., JSON_NUMERIC_CHECK)`: il flag è globale e cieco, converte **ogni** stringa numerica in numero e corrompe in modo permanente i campi-codice con zeri iniziali (partita IVA `"01234567890"` → `1234567890`, CAP `"00100"`, `code`, `id_ext`, `zip`). Il nuovo metodo `protected function json(ResponseInterface $response, mixed $data, int $status = 200): ResponseInterface` scrive il body, imposta `Content-Type: application/json` e lo status, e ritorna la response.
  - La conversione stringa→numero è **value-based** (mai sulle chiavi) e **lossless**, applicata ricorsivamente: una stringa diventa `int` solo se matcha `^-?(0|[1-9]\d*)$` **e** il round-trip è esatto (`(string)(int)$v === $v`, quindi niente zeri iniziali né overflow oltre il range PHP), `float` solo se matcha `^-?(0|[1-9]\d*)\.\d+$`; in ogni altro caso resta **stringa**. Così `"01234567890"`, `"00100"`, `"0"` e gli interi fuori range restano intatti, mentre `id`/prezzi/percentuali diventano numeri.
  - Niente whitelist di chiavi: la protezione è puramente sul valore. Serializzazione con `JSON_THROW_ON_ERROR`.
  - **Additivo e retrocompatibile**: le route esistenti continuano a funzionare; adottare `$this->json()` al posto di `json_encode(..., JSON_NUMERIC_CHECK)`.

## [7.1.1] - 2026-06-24

### Security

- **`PdoConnect` e `OGPdo` — l'errore di connessione al DB non espone più i dettagli in produzione.** Il `new PDO(...)` nel costruttore non era protetto: una `PDOException` non gestita propagava il messaggio (DSN con host/porta/database, dettagli del driver) fino alla response, esponendolo in produzione. Ora la connessione è in `try/catch (PDOException)`:
  - l'errore **reale completo** viene loggato via `Logger::error()` (driver configurato + Sentry; fallback `error_log` se il Logger fallisce) → resta visibile nei log del container per il debug;
  - in produzione (`ENVIRONMENT=production` o `ENV=production`) al client viene rilanciata una `PDOException` generica (`"Errore di connessione al database"`), senza dettagli;
  - in locale/staging l'eccezione originale viene rilanciata invariata.

## [7.1.0] - 2026-06-12

### Added

- `RouteController::addGlobalMiddlewares()`: il middleware CORS ora aggiunge `Access-Control-Max-Age` alle risposte delle richieste preflight (`OPTIONS`), permettendo al browser di cachearne l'esito invece di ripetere una OPTIONS per ogni chiamata API (le raffiche di preflight saturavano i worker php-fpm).
- `RouteController::addGlobalMiddlewares()`: header CORS ora configurabili via env (default = comportamento storico, retrocompatibile):
  - `CORS_ALLOW_ORIGIN` (default `*`) — origin singola, oppure allowlist separata da virgola (`https://a.com, https://b.com`): in tal caso si risponde con l'`Origin` della richiesta se presente in lista (altrimenti la prima della lista) e si aggiunge `Vary: Origin`.
  - `CORS_ALLOW_HEADERS` (default `X-Requested-With, Content-Type, Accept, Origin, Authorization`).
  - `CORS_ALLOW_METHODS` (default `GET, POST, PUT, PATCH, DELETE, OPTIONS`).
  - `CORS_MAX_AGE` (default `86400`).
  - `CORS_ALLOW_CREDENTIALS` (default disattivo): se `true` emette `Access-Control-Allow-Credentials: true`, ma solo quando l'origin risolta non è `*` (incompatibilità da spec CORS).

### Fixed

- `Utils::buildSql()`: nel caso `join`/`leftJoin`/`rightJoin`/`innerJoin` la clausola ON veniva prefissata con `$ar['from']` (l'array di output in costruzione) invece di `$req['from']` (l'input). Se nelle chiavi dell'array richiesta i join precedevano `from` — l'ordine prodotto da `RouteController::get()`/`list()` con le `$options` v7.0.0 — si otteneva `Undefined array key "from"` e una ON malformata (prefisso vuoto). Ora il prefisso usa sempre `$req['from']`, indipendentemente dall'ordine delle chiavi.
- `Utils::buildSql()`: stessa classe di bug per i `fields` dei join — venivano appesi al SELECT durante l'elaborazione del join solo se la chiave `select` era già stata processata; con i join prima di `select` nell'array richiesta venivano **scartati in silenzio**. Ora i fields sono accumulati e appesi al SELECT a fine costruzione, indipendentemente dall'ordine delle chiavi (l'ordine dei campi nell'output resta quello dei join).

## [7.0.0] - 2026-06-11

### Security

- **`Utils::slimErrorHandler()` — `?debug=1` non espone più i dettagli dell'eccezione in produzione.** Il messaggio dell'eccezione (che può contenere query SQL fallite, path interni, ecc.) viene mostrato solo se `ENVIRONMENT !== "production"`, coerentemente con il gating già usato da `Logger::api()`. In produzione la risposta è sempre il messaggio generico.
- **`dataBase` (mysqli) — charset esplicito sulla connessione.** Dopo la connessione viene chiamato `set_charset()` (default `utf8mb4`, configurabile via env `DB_CHARSET`): l'escaping di `real_escape_string` è charset-dependent e senza charset esplicito dipendeva dal default del server (bypass teorico con charset multibyte). Inoltre il fallimento di connessione non usa più `or die(...)` (che stampava l'errore mysqli in output): ora logga il dettaglio via `error_log` e lancia `RuntimeException("Database connection failed")` generica.
- **`OGMail::sendAWS()` (branch SES) — header/MIME injection.** Il messaggio raw inviato a SES concatenava senza sanitizzazione subject, nome file allegati, Content-ID e Content-Type delle immagini inline: un valore contenente CRLF poteva iniettare header o parti MIME arbitrarie. Ora: il Subject è codificato RFC 2047 (`=?UTF-8?B?...?=`, che neutralizza l'injection e corregge anche i subject con caratteri non-ASCII, prima inviati raw); filename, Content-ID e Content-Type passano dal nuovo helper `sanitizeMimeValue()` (strip CR/LF/NUL), con le doppie virgolette nel filename sostituite da apici. Il branch PHPMailer era già protetto dalla libreria.

### Breaking Changes

- **`RouteController::get()` e `RouteController::list()` — firma cambiata da parametri posizionali a un array `$options`.** Prima `get($id, $joinTables = [], $select = null)` e `list(array $q)`; ora `get($id, array $options = [])` e `list(array $q, array $options = [])`. Le sottoclassi che chiamavano `parent::get($id, $joins, $select)` o passavano join/select posizionali vanno aggiornate.
  - **Migrazione**:
    - `get($id, $joins)` → `get($id, ["join" => $joins])`
    - `get($id, $joins, $select)` → `get($id, ["join" => $joins, "select" => $select])`
    - `list($q)` resta invariato (il 2° parametro è opzionale).
  - L'array `$options` viene inoltrato a `Utils::select()` e accetta tutte le sue chiavi (`select`, `join`/`leftJoin`/`rightJoin`/`innerJoin`, `group`, `order`, `decode`, `map`, `distinct`, `cte`, …), eliminando l'accumulo di parametri posizionali.
  - **Chiavi speciali** gestite dal controller (non passate a `select()` così com'è):
    - `where` — gli ulteriori filtri vengono **appesi** al `where` di base, così il filtro soft-delete `id_status = ACTIVE` (e in `get()` il match su `id`) resta sempre applicato.
    - `withDeleted` (bool) — se `true`, salta il filtro di default `id_status = ACTIVE` per includere anche i record cancellati.
  - `from` e `where` sono forzati dopo il merge: `tableName` resta autorevole e non è sovrascrivibile via `$options`.

## [6.0.2] - 2026-06-10

### Security

- **SQL injection via ORDER BY nei metodi di paginazione di `Utils`** — i parametri di paging `srt` (campo di ordinamento) e `o` (direzione), tipicamente inoltrati dalla query string HTTP, venivano concatenati nella clausola `ORDER BY` senza validazione né escaping. Era sfruttabile da qualunque endpoint paginato che inoltra `srt`/`o` dalla request (estrazione blind/error-based via subquery in ORDER BY).
  - **Fix**: nuovo helper privato `Utils::buildSafeOrderBy()` usato sia da `buildPaging()` (`dbSelect()`) sia da `buildPagingV2()` (`select()`):
    - `o` viene normalizzato a `ASC`/`DESC` (case-insensitive); qualsiasi altro valore → `DESC`.
    - `srt` viene validato (sul valore grezzo) contro il pattern identificatore sicuro `^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$` (colonna o `tabella.colonna`/`alias.colonna`). Se non matcha, l'ORDER BY derivato dall'utente non viene applicato e viene loggato un warning (`PAGING_SRT_INVALID`).
    - I valori legittimi (nomi colonna semplici e `tabella.colonna`) continuano a funzionare, mantenendo l'auto-prefix `{from}.srt` di `select()`.
  - Le logiche di `searchableFields`/`filterableFields` non sono toccate (i nomi campo arrivano dal codice sviluppatore, i valori sono già passati con escaping).

## [6.0.1] - 2026-06-03

### Fixed

- `RouteController::validateRecord()`: i valori validi ma "falsy" (`false`, `0`, `0.0`, `""`, `"0"`, `[]`) venivano scartati dal record a causa del check `!empty()`, quindi ad esempio un campo booleano impostato a `false` non veniva mai scritto in INSERT/UPDATE. Ora viene saltato solo `null` (campo assente / senza default), mentre tutti gli altri valori validati vengono inclusi.

## [6.0.0] - 2026-06-01

### Breaking Changes

- **zircote/swagger-php aggiornata da v4 a v6** — In swagger-php v6 il metodo statico `\OpenApi\Generator::scan()` è stato **rimosso** (era deprecato in 5.x). I progetti che generano lo spec OpenAPI (es. endpoint `/docs`) si rompono con `Call to undefined method OpenApi\Generator::scan()`.
  - **Migrazione**: sostituire `\OpenApi\Generator::scan([...])` con `(new \OpenApi\Generator())->generate([...])` — stesso array di sorgenti, stesso `->toJson()`. In alternativa usare il nuovo helper `Utils::generateOpenApi([...])`.
  - Eventuali opzioni passate come 2° argomento a `scan()` vanno spostate sui setter del `Generator` (`setVersion()`, `setLogger()`, `setProcessorPipeline()`) o sugli argomenti di `generate($sources, $analysis, $validate)`.
  - swagger-php v6 richiede PHP ≥ 8.2 (già soddisfatto: phplibs richiede `^8.4`).

### Added

- `Utils::generateOpenApi(iterable $sources, bool $validate = true): ?\OpenApi\Annotations\OpenApi` — helper statico che incapsula la generazione dello spec OpenAPI, offrendo ai progetti un punto d'ingresso stabile rispetto ai futuri cambi d'API di swagger-php.

## [5.3.1] - 2026-04-29

### Fixed

- `OGStorage`: l'ACL di default `'private'` causava errore `AccessControlListNotSupported` sui bucket AWS S3 moderni con object ownership `BucketOwnerEnforced` (impostazione di default dal 2023). Ora l'ACL è opzionale (`?string $acl = null`) in `upload()`, `put()`, `putBase64()`, `copy()` e `getSignedUploadUrl()`: se `null` (default) non viene incluso nei parametri della richiesta. Comportamento equivalente a `'private'` per bucket con ACL abilitato (S3 di default rende privati gli oggetti senza ACL esplicito). Chi passava un valore esplicito non è impattato.

## [5.3.0] - 2026-04-29

### Added

- `OGStorage`: nuovo parametro opzionale `cdnUrl` nel costruttore (con fallback all'env var `S3_CDN_URL`) e metodo `getCdnUrl(string $key)` per comporre l'URL CDN di un oggetto. Se il CDN non è configurato, `getCdnUrl()` ritorna l'URL S3 standard.
- `OGStorage`: i metodi `upload()`, `put()`, `putBase64()` e `copy()` ora includono `cdn_url` nel `data` di `OGResponse`, accanto a `key` e `url`. Permette ai chiamanti di salvare direttamente l'URL pubblico in DB.
- `OGStorage`: nuovo parametro opzionale `configOverride` nel costruttore, che bypassa la lettura delle env var (`S3_REGION`, `S3_ENDPOINT`, `S3_ACCESS_KEY`, ...) e usa la configurazione passata. Permette di istanziare client multipli verso bucket/cloud diversi nello stesso processo (utile ad esempio per script di migrazione cross-cloud).

## [5.2.3] - 2026-04-21

### Added

- Aggiunto supporto per la variabile d'ambiente `SQL_MODE` che permette di impostare flag SQL specifici per sessione. Utile per la migrazione graduale dalla modalità legacy (`SQL_MODE_LEGACY=true`) alla modalità strict di MariaDB/MySQL.

## [5.2.2] - 2026-04-10

### Fixed

- Risolto un bug per cui passare una stringa vuota `""` come `$dbname` in `dataBase::__construct()` e `Utils::__construct()` causava la ricerca di variabili d'ambiente inesistenti (`DB_HOST_`, `DB_USER_`, ecc.), risultando in una connessione fallita. Una stringa vuota viene ora normalizzata a `"default"`. Introdotto in v5.1.0.

## [5.2.1] - 2026-04-07

### Fixed

- Risolto un bug nel fallback della porta del database se le variabili d'ambiente personalizzate non sono definite (ora ritorna sempre `3306` di default).
- Aggiunto type casting esplicito a `int` per la porta in `dataBase.php` per evitare errori "Strict Type" in PHP 8.1+ con `mysqli_connect()`.

## [5.0.0] - 2026-03-11

### Breaking Changes

- **firebase/php-jwt aggiornata da v6 a v7.0.3** — La v7 risolve una CVE relativa alla mancata validazione della lunghezza della secret key. La libreria ora lancia un'eccezione se la chiave JWT (`JWT_SECRET`) è troppo corta rispetto all'algoritmo utilizzato. I progetti che usano chiavi corte devono aggiornarle prima di migrare alla v5.

### Migration Guide

1. Aggiornare `JWT_SECRET` in tutti gli ambienti con una chiave di lunghezza adeguata (minimo 256 bit / 32 caratteri per HS256).
2. Aggiornare `ottimis/phplibs` a `^5.0.0` in `composer.json`.
3. Eseguire `composer update ottimis/phplibs`.
