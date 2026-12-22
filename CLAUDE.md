# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Importante

Il dettaglio di ogni modifica si documenta qui (o nel README/CHANGELOG). La sezione `phplibs` di `/Users/mmoriani/CLAUDE.md` si aggiorna **solo se cambia una regola, un default o una versione che quel file cita**, sostituendo la riga esistente invece di aggiungerne: non è un changelog.

## Project Overview

**ottimis/phplibs** is a PHP library (v9.3.0) providing tools for building RESTful APIs with Slim Framework. It includes database abstraction (MySQL + PostgreSQL), routing, validation, logging, email, HTTP utilities, and pgvector support.

- **Namespace**: `ottimis\phplibs`
- **PHP Version**: 8.4+
- **Framework**: Slim 4.x

## Commands

```bash
composer install          # Install dependencies
composer update           # Update dependencies
composer dump-autoload    # Regenerate autoloader
```

## Architecture

### Database Layer (Four Options)

1. **`dataBase`** - MySQL/MariaDB via mysqli (singleton pattern). Also acts as factory: `dataBase::getInstance()` returns MySQL or PostgreSQL adapter based on `DB_DRIVER` env var.
2. **`dataBasePgsql`** - PostgreSQL via PDO (singleton pattern). Same interface as `dataBase` via `DatabaseInterface`.
3. **`OGPdo`** - Multi-database PDO wrapper (MySQL, PostgreSQL, SQL Server, SQLite, Oracle)
4. **`PdoConnect`** - SQL Server specific PDO wrapper

#### Nested Queries (result-passing)

I metodi `fetchassoc()`, `fetcharray()`, `fetchobject()`, `numrows()` e `freeresult()` accettano un parametro opzionale `$result`. Senza parametro funzionano come prima (usano l'ultimo result della query). Passando il result si evita la sovrascrittura in query annidate:

```php
$db = dataBase::getInstance();

// ❌ SBAGLIATO: la query interna sovrascrive $this->result, il while esterno si rompe
$db->query("SELECT * FROM users");
while ($row = $db->fetchassoc()) {
    $db->query("SELECT * FROM orders WHERE user_id = '{$row['id']}'");
    $order = $db->fetchassoc();
}

// ✅ CORRETTO: ogni query usa il proprio result handle
$res1 = $db->query("SELECT * FROM users");
while ($row = $db->fetchassoc($res1)) {
    $res2 = $db->query("SELECT * FROM orders WHERE user_id = '{$row['id']}'");
    $order = $db->fetchassoc($res2);
}
```

### Core Classes

- **`Utils`** - Main query builder with `select()`, `upsert()`, pagination, and search. Wraps `dataBase` singleton.
- **`RouteController`** - Base controller with attribute-based routing for Slim
- **`Validator`** - PHP attribute for property validation
- **`Logger`** - Multi-driver logging (db, logstash, AWS CloudWatch, GELF/Graylog)
- **`Auth`** - JWT authentication with Firebase JWT library
- **`OGMail`** - Email via SMTP (PHPMailer) or AWS SES. v9.0.0+: ogni invio passa da `MailGuard` (vedi sezione OGMail / MailGuard)
- **`ClientIp`** - v9.1.0+: IP del client dietro proxy (vedi sezione ClientIp). Unico modo ammesso per rate limit/allowlist per IP
- **`DbQueryException`** - v9.1.0+: query fallita dentro `transaction()` (o con `DB_STRICT_WRITES`); messaggio senza valori
- **`NativeTypes`** - v9.2.0+: cast dai metadati del risultato per `DB_NATIVE_TYPES` (vedi sezione `json()`)

### Environment Variables

Ambiente (`Env`, v8.0.0+):
- `ENV` — nome dell'ambiente, variabile **canonica** (`local`, `staging`, `production`/`prod`, ...)
- `ENVIRONMENT` — fallback storico: usata solo se `ENV` non è definita (`?:`, la prima definita vince — NON è un OR)
- Tutta la libreria legge l'ambiente SOLO via `ottimis\phplibs\Env`: `name()`, `is(...)`, `isProduction()` (`production` o `prod`), `isLocal()`, `flag($name)`. Mai `getenv('ENV')` diretto nel codice nuovo.
- `local` attiva le credenziali AWS SSO (`AWS_PROFILE_NAME`) in `OGMail`/`OGStorage`/`Logger` driver aws; fuori da local si usa la default credential chain (IAM role EC2 / pod identity)
- Nessuna delle due definita = non-produzione e non-local (degrado permissivo deliberato: le superfici di disclosure sono comunque dietro flag)

Timezone (v8.2.0+) — `TIMEZONE` è la variabile unica, condivisa tra PHP e DB. Catena, la prima definita vince: `DB_TIMEZONE_{name}` → `DB_TIMEZONE` → `TIMEZONE`; nessuna definita = default del server e default PHP invariato.
- Lato DB: applicata alla connessione (`SET time_zone` su MySQL, `SET TIME ZONE` su PostgreSQL), validata prima di finire nel literal SQL
- Lato PHP: `Env::timezone()` legge, `Env::applyTimezone()` imposta il default PHP — **va chiamata esplicitamente in `index.php`**, la libreria non lo fa da sola
- **Attrito di formato**: MySQL senza tz tables (`mysql_tzinfo_to_sql`, assenti nelle immagini `mysql` ufficiali) accetta solo l'offset `+02:00`, che NON è un identificatore PHP valido (come `SYSTEM`/`Local`) → `applyTimezone()` ritorna `false`. In quel caso `TIMEZONE=Europe/Rome` per l'app e `DB_TIMEZONE=+02:00` solo per il DB: è il motivo per cui esiste il livello intermedio

Disclosure (v8.0.0+) — flag espliciti, default spento, doppia cintura (`flag && !isProduction()`: in produzione restano chiuse anche col flag acceso):
- `ERROR_DETAILS_ENABLED` — abilita `?debug=1` in `Utils::slimErrorHandler()` (messaggio dell'eccezione in response)
- `LOGS_UI_ENABLED` — abilita le rotte `/logs` di `Logger::api()` (altrimenti 404)

Documentazione API (v8.1.0+) — **gate con semantica opposta** a quelli sopra (i docs non sono disclosure di interni): fuori produzione aperti, in produzione chiusi salvo flag.
- `DOCS_ENABLED` — `true` riapre in produzione la spec (`Utils::serveOpenApi()`) e la Swagger UI (`getSwaggerPage()`/`serveSwaggerPage()`); senza flag, in produzione rispondono 404

Database:
- `DB_DRIVER` — `mysql` (default) or `pgsql`. Controls which adapter `dataBase::getInstance()` returns
- `DB_DRIVER_{name}` — Per-database driver override for named connections
- `DB_HOST`, `DB_USER`, `DB_PASSWORD`, `DB_NAME`, `DB_PORT`
- `DB_CHARSET` — charset connessione mysqli (default: `utf8mb4`, v7.0.0+)
- `DB_TIMEZONE` / `DB_TIMEZONE_{name}` — override DB del timezone di sessione (v8.2.0+); senza di essi vale `TIMEZONE` (vedi sezione Ambiente). Non impostato nulla = default del server. Un timezone rifiutato dal server è un errore fatale alla connessione, non un warning
- `SQL_MODE` / `SQL_MODE_LEGACY` — `sql_mode` di sessione (solo MySQL); `SQL_MODE_LEGACY=true` azzera il sql_mode
- Multi-db: `DB_HOST_{name}`, `DB_USER_{name}`, etc.
- `DB_STRICT_WRITES` — `true`: `upsert()`/`upsertMany()` lanciano `DbQueryException` anche fuori da `transaction()` (v9.1.0+, default spento)
- `DB_NATIVE_TYPES` — `true`: i fetch di `dataBase`/`dataBasePgsql` restituiscono il tipo della colonna e `json()` non converte (v9.2.0+, default spento; vedi sezione `json()`)

Rete:
- `TRUSTED_PROXIES` — CIDR/IP (virgola, IPv4/IPv6) dei proxy fidati per `ClientIp`; **sostituisce** il default (loopback, privati, `100.64.0.0/10`, link-local); vuota = nessuno fidato (v9.1.0+)

Mail (`MailGuard`, v9.0.0+) — fuori produzione nessuna mail raggiunge i destinatari reali:
- `MAIL_REDIRECT_TO` — indirizzi (virgola) su cui dirottare ogni mail fuori produzione; senza indirizzi validi la mail non parte (fail-closed). Ignorata in produzione
- `MAIL_GUARD_DISABLED` — `true` spegne la guard fuori produzione (invio reale ai destinatari): scelta consapevole, solo per progetti che devono davvero inviare da staging

Logging:
- `LOG_DRIVER` (db, logstash, aws, gelf, gelf-tcp, local)
- `LOG_REDACT_KEYS` — chiavi aggiuntive da oscurare nei log (v8.3.0+, vedi `Redactor`)
- `LOG_SERVICE_NAME`, `GELF_HOST`, `GELF_PORT`

CORS (`RouteController::addGlobalMiddlewares()`, v7.0.1+) — tutte opzionali, default = comportamento storico aperto:
- `CORS_ALLOW_ORIGIN` (default `*`) — origin singola o allowlist separata da virgola (con echo dell'`Origin` in lista + `Vary: Origin`). Le voci supportano wildcard (v7.4.0+): `https://*.example.com` matcha qualsiasi sottodominio (anche annidato, `*` → `.+` con suffisso letterale ancorato), non l'apex `https://example.com`. Se nessuna voce matcha: fallback sulla prima voce letterale; se la lista è composta solo da pattern, l'header `Allow-Origin` non viene emesso (richiesta bloccata dal browser)
- `CORS_ALLOW_HEADERS`, `CORS_ALLOW_METHODS` — override degli header ammessi (default sensati)
- `CORS_MAX_AGE` (default `86400`) — cache della preflight lato browser
- `CORS_ALLOW_CREDENTIALS` (`true` per attivare; emesso solo se origin ≠ `*`)

---

## Utils Class (Complete Reference)

### Instantiation

```php
// Singleton (recommended) - reuses same DB connection
$utils = new Utils();                    // default database
$utils = new Utils("secondary");         // named database (uses DB_HOST_secondary, etc.)
$utils = Utils::getInstance();           // explicit singleton
$utils = Utils::getInstance("secondary");

// New instance (separate connection)
$utils = Utils::createNew();
$utils = Utils::createNew("secondary");
```

### Transactions — `transaction()` (v9.1.0+)

**Per le scritture multiple usare SEMPRE `transaction()`**, mai `startTransaction()` + try/catch: `upsert()`/`upsertMany()` su errore restituiscono `success => 0` senza lanciare, quindi il catch non scatta e si committano dati parziali.

```php
$id = $utils->transaction(function (Utils $u) use ($order, $lines) {
    $id = $u->upsert(UPSERT_MODE::INSERT, 'orders', $order)['id'];
    $u->upsertMany('order_lines', $lines);
    return $id;                    // valore restituito da transaction() dopo il COMMIT
});                                // query fallita → ROLLBACK + DbQueryException
```

- Dentro `transaction()` ogni query fallita sulla stessa connessione lancia `DbQueryException` (`upsert`, `upsertMany`, `select`, `dataBase->query()` raw) e **condanna** la transazione: da lì la connessione rifiuta ogni altra query ("transaction aborted") e alla fine fa rollback, anche se `$fn` cattura l'eccezione (dopo un deadlock MySQL ha già annullato tutto: le scritture successive andrebbero in autocommit). Per gestire un errore atteso (es. duplicato) controllare prima con una `select()`, non catturare e proseguire.
- Lo stato della transazione è della **connessione** (`TransactionAwareInterface` + trait `TransactionState`, in `dataBase`/`dataBasePgsql`): `transaction()` dentro `transaction()` o dentro una transazione aperta con `startTransaction()` si unisce a quella, senza BEGIN; chiude chi ha aperto. Dentro, `startTransaction()`/`commitTransaction()` non fanno nulla e `rollbackTransaction()` condanna. Una transazione legacy condannata da una `transaction()` interna non committa: `commitTransaction()` fa rollback e lancia. `Utils::createNew()` = connessione separata = transazione separata. Ogni statement passa da `runStatement()` del trait (anche `multi_query()`, che dentro `transaction()` controlla tutti gli statement): su errore la diagnostica interna viene registrata subito (`txLastFailure()`) e l'effetto si classifica dai soli codici con `txClassifyFailure()` → `TX_FAILURE`: `STATEMENT`, `TRANSACTION_ENDED` (deadlock, connessione persa: la transazione legacy non risulta più aperta) o `UNCERTAIN` (1205: `transaction()` rifiuta, né BEGIN né join, finché il codice legacy non fa commit/rollback). Mai interrogare il server per classificare (cancellerebbe la diagnostica); nel dubbio `UNCERTAIN`, mai una scelta ottimistica. Un adapter senza l'interfaccia → `transaction()` lancia `LogicException`. Fuori dalle garanzie: BEGIN con SQL raw e `dataBasePgsql::getPdo()`.
- **Compatibilità delle classi estendibili** (`dataBase`, `dataBasePgsql` non sono `final` e i progetti le estendono): mai cambiare firme esistenti; i metodi nuovi pubblici solo con prefisso dedicato (`tx…`), tutto il resto `private` (anche gli hook astratti del trait). L'API storica (`error()` e il campo `error` dei risultati, che per adapter custom può essere un array) non si tocca: la diagnostica interna sta in `txLastFailure()`. Verifica: `php tests/CompatibilityTest.php`.
- `DbQueryException`: `getOperation()`, `getTable()`, `getColumns()`, `getDriverCode()`, `getSqlState()`, `getDescription()` (testo fisso dai codici). Mai i valori, mai `previous`.
- Fuori da `transaction()` e senza `DB_STRICT_WRITES` tutto come prima, inclusi `startTransaction()`/`commitTransaction()`/`rollbackTransaction()`.
- Driver: entrambi **lanciano già** su query fallita (mysqli: `mysqli_report` default PHP 8.1+ → `mysqli_sql_exception`; PDO: `ERRMODE_EXCEPTION` → `PDOException`). Fuori da `transaction()` `select()` e le query raw fanno risalire quelle eccezioni; solo `upsert()`/`upsertMany()` le catturano e restituiscono `success => 0`.
- Test: `php tests/TransactionTest.php`; driver reali `IT_MYSQL=host:port:user:pass:db IT_PGSQL=... php tests/TransactionIntegrationTest.php`.

---

### select() Method - Main Query Builder

**Signature**: `select(array $req, array $paging = [], bool $sqlOnly = false): array|string`

#### Basic Structure

```php
$result = $utils->select([
    "select" => ["id", "name", "email"],  // REQUIRED: array of fields
    "from" => "users",                     // REQUIRED: table name (with optional alias)
    "where" => [...],                      // conditions
    "join" => [...],                       // LEFT JOIN by default
    "leftJoin" => [...],                   // explicit LEFT JOIN
    "rightJoin" => [...],                  // RIGHT JOIN
    "innerJoin" => [...],                  // INNER JOIN
    "group" => "category_id",              // GROUP BY
    "order" => "name ASC",                 // ORDER BY
    "limit" => [0, 10],                    // LIMIT offset, count
    "other" => "FOR UPDATE",               // raw SQL appended at end
    "distinct" => true,                    // SELECT DISTINCT
    "count" => true,                       // return total count
    "decode" => ["json_field"],            // auto json_decode these fields
    "map" => fn($row) => $row,             // transform each row
    "log" => true,                         // log query to Logger
    "cte" => [...],                        // Common Table Expressions
]);
```

#### Select Fields

```php
"select" => ["*"]                          // all fields from main table
"select" => ["id", "name"]                 // auto-prefixed: users.id, users.name
"select" => ["u.id", "p.name"]             // explicit table prefix (not modified)
"select" => ["COUNT(*) as total"]          // functions (not modified)
"select" => ["id", "name AS full_name"]    // aliases
```

**Important**: Fields without `.` or `(` are auto-prefixed with the `from` table name.

#### Where Conditions

```php
"where" => [
    // Simple equality (no operator = equals)
    ["field" => "id", "value" => 1],

    // With operator
    ["field" => "age", "operator" => ">=", "value" => 18],
    ["field" => "name", "operator" => "LIKE", "value" => "%john%"],
    ["field" => "status", "operator" => "!=", "value" => "deleted"],

    // IN operator
    ["field" => "id", "operator" => "IN", "value" => [1, 2, 3]],

    // BETWEEN operator
    ["field" => "date", "operator" => "BETWEEN", "value" => ["2024-01-01", "2024-12-31"]],

    // IS NULL / IS NOT NULL
    ["field" => "deleted_at", "operator" => "IS", "value" => "NULL"],
    ["field" => "email", "operator" => "IS NOT", "value" => "NULL"],

    // Custom raw SQL
    ["custom" => "(status = 1 OR role = 'admin')"],

    // Logical operators between conditions (default is AND)
    ["field" => "a", "value" => 1, "operatorAfter" => "OR"],
    ["field" => "b", "value" => 2],  // a = 1 OR b = 2

    // Parentheses with before/end
    ["field" => "x", "value" => 1, "before" => "(", "operatorAfter" => "OR"],
    ["field" => "y", "value" => 2, "end" => ")"],
]
```

**Auto-prefixing**: Fields without `.` are prefixed with the `from` table.

#### Joins (New Syntax for select())

```php
"join" => [  // or "leftJoin", "rightJoin", "innerJoin"
    [
        "table" => "profiles",           // REQUIRED
        "alias" => "p",                  // optional, defaults to table name
        "on" => ["id_profile"],          // simple: main.id_profile = profiles.id
        "on" => ["id_profile", "id"],    // explicit: main.id_profile = profiles.id
        "on" => ["p.id", "id_product", "lang = 'en'"],  // with extra ON condition
        "fields" => ["name", "bio"],     // auto-added to SELECT with alias prefix
    ],
    [
        "table" => "roles",
        "alias" => "r",
        "on" => ["id_role", "role_id"],  // main.id_role = r.role_id
        "fields" => ["name AS role_name"],
    ]
]
```

**Join builds**: `{joinType} {table} {alias} ON {from}.{on[0]} = {alias}.{on[1] ?? 'id'}` + optional `AND {on[2]}`

**on[2] — Extra ON condition**: Adds `AND condition` to the JOIN clause. If the condition doesn't contain `.`, it's auto-prefixed with the join alias. Useful for filtering translations or scoped joins:
```php
// Translation join: only match specific language
"on" => ["p.id", "id_product", "lang = 'en'"]
// → ON p.id = ptr.id_product AND ptr.lang = 'en'

// With explicit table prefix (not auto-prefixed)
"on" => ["p.id", "id_product", "ptr.lang = 'en'"]
// → ON p.id = ptr.id_product AND ptr.lang = 'en'
```

#### Return Values

**Without paging/count**:
```php
[
    "success" => true,
    "data" => [
        ["id" => 1, "name" => "John"],
        ["id" => 2, "name" => "Jane"],
    ]
]
```

**With paging or count**:
```php
[
    "success" => true,
    "rows" => [...],      // data array
    "total" => 100,       // total records (SQL_CALC_FOUND_ROWS)
    "count" => 10,        // records in this page
]
```

**On error**:
```php
[
    "success" => false,
    "error" => "MySQL error message"
]
```

#### Data Transformation

```php
// Auto JSON decode specific fields
"decode" => ["settings", "metadata"],

// Transform each row with callback
"map" => function($row) {
    $row['full_name'] = $row['first_name'] . ' ' . $row['last_name'];
    return $row;  // return null to exclude row from results
},
```

#### Get SQL Only

```php
$sql = $utils->select([...], [], true);  // third param = sqlOnly
// Returns: "SELECT ... FROM ... WHERE ..."
```

---

### Pagination System

```php
$paging = [
    "p" => 1,                              // page number (1-based)
    "c" => 20,                             // count per page (default 20)
    "s" => "john",                         // search term (min 2 chars)
    "srt" => "name",                       // sort field
    "o" => "ASC",                          // order: ASC or DESC

    // Define searchable fields (OR search with LIKE %term%)
    "searchableFields" => ["name", "email", "p.description"],

    // Define filterable fields (exact match)
    "filterableFields" => ["status", "category_id"],

    // Pass filter values directly in paging array
    "status" => "active",                  // adds: status = 'active'
    "category_id" => 5,                    // adds: category_id = '5'

    "noTotal" => true,                     // skip SQL_CALC_FOUND_ROWS (performance)
];

$result = $utils->select($arSql, $paging);
// Returns: rows, total, count
```

**How it works**:
1. `searchableFields` + `s`: Creates `(field1 LIKE '%s%' OR field2 LIKE '%s%')`
2. `filterableFields` + values: Creates `field = 'value' AND ...`
3. `srt` + `o`: Sets ORDER BY (validated, see below)
4. `p` + `c`: Calculates LIMIT offset
5. Adds `SQL_CALC_FOUND_ROWS` for total count (unless `noTotal`)

#### ORDER BY Safety (`srt` / `o`) — v6.0.3+

Since `srt`/`o` usually come straight from the HTTP query string, they are validated before being concatenated into the `ORDER BY` clause (SQL injection hardening, applied to both `select()` and `dbSelect()` via the shared `buildSafeOrderBy()` helper):

- **`o` (direction)**: normalized to `ASC`/`DESC` (case-insensitive). Any other value falls back to `DESC`. Payloads like `o = "ASC, (SELECT pg_sleep(5))"` become a plain `DESC`.
- **`srt` (field)**: validated (on the raw value, before auto-prefix) against `^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$` — i.e. a simple column name or `table.column` / `alias.column`. If it doesn't match (e.g. `id;DROP`, `(SELECT 1)`), **no user-derived `ORDER BY` is applied** and a warning is logged with code `PAGING_SRT_INVALID`. Legitimate values keep working, including the `{from}.srt` auto-prefix of `select()`.

> Note: `searchableFields`/`filterableFields` are unaffected — their field **names** come from developer code, and the corresponding **values** (`s` and filters) are already escaped.

---

### upsert() Method

**Signature**: `upsert(UPSERT_MODE $mode, string $table, array $ar, array $fieldWhere = [], bool $noUpdate = false): array`

```php
use ottimis\phplibs\schemas\UPSERT_MODE;

// INSERT (with ON DUPLICATE KEY UPDATE by default)
$result = $utils->upsert(UPSERT_MODE::INSERT, "users", [
    "name" => "John",
    "email" => "john@example.com",
    "created_at" => "now()",        // Special: MySQL NOW()
    "is_active" => true,            // Converted to 1
    "deleted_at" => null,           // Converted to NULL
    "settings" => ["theme" => "dark"], // Arrays/objects auto JSON encoded
]);

// INSERT without ON DUPLICATE KEY UPDATE
$result = $utils->upsert(UPSERT_MODE::INSERT, "users", $data, [], true);

// UPDATE
$result = $utils->upsert(UPSERT_MODE::UPDATE, "users",
    ["name" => "John Updated"],     // fields to update
    ["id" => 1]                     // WHERE conditions
);

// UPDATE with multiple WHERE conditions
$result = $utils->upsert(UPSERT_MODE::UPDATE, "users",
    ["status" => "inactive"],
    ["id" => 1, "tenant_id" => 5]   // WHERE id = 1 AND tenant_id = 5
);

// UPDATE di più righe (v9.3.0+): Utils::in() diventa IN (...)
$result = $utils->upsert(UPSERT_MODE::UPDATE, "users",
    ["status" => "inactive"],
    ["id" => Utils::in([3, 7, 9]), "tenant_id" => 5]   // WHERE id IN ('3', '7', '9') AND tenant_id = 5
);
```

**`IN` nel where di UPDATE (v9.3.0+)**: solo `=` (scalari) e `IN` (`Utils::in([...])`, che restituisce un `WhereIn`). **Un array nudo nel where è un errore senza query, mai un `IN`**: un array può arrivare dall'input (body JSON, `?id[]=…`), un `WhereIn` no, quindi non rimuovere mai questa distinzione. `Utils::in()` vale solo qui (`select()` usa `"operator" => "IN"`). Elementi solo scalari non null (altrimenti errore senza query). **Lista vuota = nessuna query**, `success: 1`, `affectedRows: 0`. Oltre 1000 valori una query per blocco, `affectedRows` sommato: atomicità solo dentro `transaction()`, fuori su errore c'è `failedChunk` e i blocchi precedenti restano scritti; con liste lunghe non aggiornare una colonna usata nell'`IN`. Per aggiornare righe esistenti usare questo, non `upsertMany()` (su MySQL strict fallisce con 1364 sulle `NOT NULL` non passate). Contratto: `_shared/api/phplibs-9.3.0-upsert-update-in.md`. Test: `php tests/UpdateInTest.php`, `php tests/UpdateInIntegrationTest.php`.

#### Special Values in upsert()

| Value | Converted To |
|-------|--------------|
| `'now()'` | `now()` (MySQL function) |
| `true` | `1` |
| `false` | `0` |
| `null` | `NULL` |
| `array` / `object` | JSON encoded string |
| other | Escaped string |

**Nomi di colonna non quotati**: chiavi di `$ar`, `$fieldWhere` e `$conflictKeys` finiscono nella SQL così come sono. Evitare le parole riservate (`key`, `group`, `order`, `rank`…); se proprio servono, passare la chiave già quotata (`` '`rank`' `` su MySQL, `'"rank"'` su PG). Il quoting automatico annunciato nella 8.0.1 non è mai stato attivo ed è stato ritirato nella 8.4.0.

#### Return Value

```php
[
    "success" => 1,              // or 0 on error
    "id" => 123,                 // last insert ID
    "affectedRows" => 1,
    "sql" => "INSERT INTO ...",  // generated SQL
    "error" => "..."             // only on error
]
```

---

### upsertMany() - INSERT di più righe (v8.4.0+)

**Signature**: `upsertMany(string $table, array $rows, bool $noUpdate = false, array $conflictKeys = ['id'], int $chunkSize = 500): array`

Una query per blocco di `$chunkSize` righe invece di una per riga (misurato: ~13-20x più veloce di `upsert()` in loop su 1200 righe). Stesse conversioni dei valori e stessa gestione dei duplicati di `upsert()`: MySQL `ON DUPLICATE KEY UPDATE` (row alias `AS og_new` su MySQL >= 8.0.19, `VALUES(col)` su MariaDB, rilevato in automatico), PG `ON CONFLICT (...) DO UPDATE`; con `$noUpdate` INSERT semplice su MySQL (un duplicato fa fallire il blocco) e `DO NOTHING` su PG.

```php
$res = $utils->upsertMany('items', [
    ['code' => '001', 'name' => 'A'],
    ['code' => '002', 'name' => 'B'],
], false, ['code']);
// ['success' => 1, 'affectedRows' => 2, 'id' => 124|null, 'chunks' => 1]
// su errore: 'success' => 0, 'error', 'failedChunk' (indice del blocco fallito)
```

- **Tutte le righe con le stesse chiavi** (l'ordine non conta), altrimenti `success: 0` senza query: una colonna mancante andrebbe a DEFAULT e sul ramo update sovrascriverebbe il valore esistente.
- **Blocchi = query separate**: per l'atomicità avvolgere in `startTransaction()`/`commitTransaction()`. Su errore i blocchi precedenti restano scritti (`affectedRows`/`chunks` dicono quanti).
- **`id`** = id dell'ultima riga inserita. PG: ultima riga di `RETURNING id`. MySQL: solo con `$noUpdate` e senza colonna `id` esplicita (calcolato da `LAST_INSERT_ID()` + passo `auto_increment_increment`), altrimenti `null`.
- **PG**: righe con le stesse `$conflictKeys` nella stessa chiamata vengono ridotte all'ultima (`ON CONFLICT DO UPDATE` non accetta due volte la stessa chiave). Su MySQL l'ultima vince nativamente.
- **MySQL**: `affectedRows` conta 1 per riga inserita e 2 per riga aggiornata. `$chunkSize` limita la dimensione della query (`max_allowed_packet`).

---

### Deprecated Methods

| Deprecato | Sostituto |
|---|---|
| `dbSelect()` | `select()` |
| `dbSql()` | `upsert()` |
| `_combo_list()` | `comboList()` |

### dbSelect() - Legacy Method

Similar to `select()` but uses older join syntax:

```php
$utils->dbSelect([
    "select" => ["u.id", "p.name"],
    "from" => "users u",
    "join" => [
        ["profiles p", "p.user_id = u.id"],  // [table, condition]
    ],
    "where" => [...],
]);
```

**Prefer `select()` for new code** - it has better auto-prefixing and join syntax.

---

### Helper Methods

#### comboList() - Dropdown Data

Supports both single and batch mode. Detects mode by presence of `table` key.

```php
// Single combo
$options = $utils->comboList([
    "table" => "categories",
    "value" => "id",           // default: "id"
    "text" => "name",          // default: "text"
    "other_field" => "code",   // additional field
    "order" => "name ASC",     // default: "text ASC"
    "where" => "active = 1",   // raw WHERE clause
]);
// Returns: [["id" => 1, "text" => "Category 1"], ...]

// Batch: multiple combos in one call
$lists = $utils->comboList([
    'category_list' => ["table" => "categories", "text" => "name", "order" => "name"],
    'status_list' => ["table" => "statuses", "text" => "label"],
    'zones_list' => ["table" => "zones", "text" => "zone_name", "where" => "idstatus=1"],
]);
// Returns: ['category_list' => [...], 'status_list' => [...], 'zones_list' => [...]]
```

> **`_combo_list()` is deprecated** — use `comboList()` instead.

#### slimErrorHandler() - Slim Error Middleware

```php
// In index.php after AppFactory::create()
$app->addRoutingMiddleware();  // REQUIRED before error handler
Utils::slimErrorHandler($app, "Errore personalizzato");
```

Handles:
- 404/405 errors → custom HTML page
- Other exceptions → logs to Logger, returns 500
- `?debug=1` query param shows exception message (v8.0.0+: solo se `ERROR_DETAILS_ENABLED=true` E non in produzione — senza flag il debug non funziona nemmeno in locale)
- Log dell'eccezione (v8.3.0+): `RequestParams` è il body **decodificato e oscurato** via `Redactor::requestBody()` (mai la stringa grezza: se non è JSON/form si loggano solo content-type e lunghezza), `QueryParams` oscurati, `RequestHeaders` solo in allowlist (niente `Authorization`/`Cookie`)

#### serveOpenApi() - Spec OpenAPI (v8.1.0+)

**MAI rigenerare la spec dentro l'handler HTTP**: `OpenApi\Generator` costa secondi di CPU e centinaia di KB per richiesta — su `/docs`, pubblico, è un DoS gratuito. La spec si genera a build-time e si serve statica.

```php
// Dockerfile del progetto (dopo composer install e COPY src)
// RUN php vendor/bin/og-openapi-build routes classes schemas public/openapi.json

$app->get('/api/openapi.json', fn($request, $response) => Utils::serveOpenApi(
    $response,
    __DIR__ . '/public/openapi.json',   // spec buildata: streaming + Cache-Control 1h
    [__DIR__ . '/routes', __DIR__ . '/schemas'], // fallback live SOLO in Env::isLocal()
));
```

Ordine di risoluzione: gate chiuso → 404 `{"error":"docs_disabled"}`; `$staticPath` leggibile → file servito con `Cache-Control: public, max-age=3600`; `Env::isLocal()` + `$scanDirs` → generazione live (`no-store`, in dev `src` è montato e la spec statica non c'è); altrimenti → stesso 404 (non rivela se la spec sia stata buildata).

`Utils::buildOpenApi(array $dirs, string $out): int` è l'equivalente programmatico del comando. Se la spec esce senza path, le classi annotate non sono autoloadabili (swagger-php le salta in silenzio): il comando lo segnala su stderr.

#### getSwaggerPage() / serveSwaggerPage() - Swagger UI

```php
// Preferire serveSwaggerPage(): applica il gate e sa rispondere 404
$app->get('/docs', fn($request, $response) => Utils::serveSwaggerPage($response, '/api/openapi.json', 'My API Docs'));

// getSwaggerPage() resta disponibile (ritorna string); a gate chiuso ritorna la
// pagina 404 della libreria, ma lo status lo imposta il chiamante
$app->get('/docs', function ($request, $response) {
    $html = Utils::getSwaggerPage('/api/openapi.json', 'My API Docs');
    $response->getBody()->write($html);
    return $response->withHeader('Content-Type', 'text/html');
});
```

Entrambe passano da `Utils::docsEnabled()` (`!Env::isProduction() || Env::flag('DOCS_ENABLED')`).

---

### Common Patterns

#### Soft Delete

```php
use ottimis\phplibs\schemas\STATUS;

// Select only active records
$utils->select([
    "select" => ["*"],
    "from" => "users",
    "where" => [
        ["field" => "id_status", "value" => STATUS::ACTIVE->value]
    ]
]);

// Soft delete
$utils->upsert(UPSERT_MODE::UPDATE, "users",
    ["id_status" => STATUS::CANCELLED->value],
    ["id" => $id]
);
```

#### Paginated API Endpoint

```php
public function _getList(Request $request, Response $response): Response {
    $q = $request->getQueryParams();

    $paging = [
        "p" => $q['page'] ?? 1,
        "c" => $q['per_page'] ?? 20,
        "s" => $q['search'] ?? "",
        "srt" => $q['sort'] ?? "created_at",
        "o" => $q['order'] ?? "DESC",
        "searchableFields" => ["name", "email"],
        "filterableFields" => ["status", "role"],
        "status" => $q['status'] ?? null,
        "role" => $q['role'] ?? null,
    ];

    $result = $this->Utils->select([
        "select" => ["*"],
        "from" => "users",
        "where" => [
            ["field" => "id_status", "value" => STATUS::ACTIVE->value]
        ]
    ], $paging);

    $response->getBody()->write(json_encode($result));
    return $response->withHeader('Content-Type', 'application/json');
}
```

---

## Logger Class (Complete Reference)

Sistema di logging multi-driver con supporto per database, Logstash, AWS CloudWatch e GELF/Graylog.

### Instantiation

```php
use ottimis\phplibs\Logger;

// Singleton (recommended)
$logger = Logger::getInstance();
$logger = Logger::getInstance("my-service");  // con service name

// Nuova istanza
$logger = Logger::createNew("my-service");
```

### Environment Variables

```env
LOG_DRIVER=local          # Driver: db, logstash, aws, gelf, gelf-tcp, local
LOG_SERVICE_NAME=my-app   # Nome servizio (usato in tutti i driver)
LOG_TAG_NAME=service_name # Nome tag per GELF (default: service_name)
LOG_ENDPOINT=logstash.logs:8080  # Endpoint Logstash

# Per GELF/Graylog
GELF_HOST=graylog.example.com
GELF_PORT=12201

# Per AWS CloudWatch
AWS_REGION=eu-central-1   # Region AWS (default: eu-central-1)
```

### Log Drivers

| Driver | Destinazione | Note |
|--------|--------------|------|
| `local` | `error_log()` | Default, scrive nei log PHP |
| `db` | Tabella `logs` | Richiede tabella MySQL |
| `logstash` | HTTP endpoint | Invia JSON via cURL |
| `aws` | CloudWatch Logs | Usa AWS SDK |
| `gelf` | Graylog (UDP) | Usa libreria gelf-php |
| `gelf-tcp` | Graylog (TCP) | Connessione TCP persistente |

### Metodi di Logging

```php
// INFO - Log informativo semplice
$logger->log("Operazione completata", "CODE_001");
$logger->log("User login", "AUTH", ["user_id" => 123]);

// WARNING - Include stacktrace automatico + notifica
$logger->warning("Parametri mancanti", "WARN_001");
$logger->warning("Rate limit quasi raggiunto", "RATE", ["current" => 95]);

// ERROR - Include stacktrace + notifica Notify::notify()
$logger->error("Connessione database fallita", "DB_ERR");
$logger->error("Payment failed", "PAY_ERR", ["order_id" => 456]);
```

### Signature dei metodi

```php
log(string $note, ?string $code = null, array $data = []): bool|void
warning(string $note, ?string $code = null, array $data = []): bool|void
error(string $note, ?string $code = null, array $data = []): bool|void
```

| Parametro | Descrizione |
|-----------|-------------|
| `$note` | Messaggio di log (obbligatorio) |
| `$code` | Codice identificativo (opzionale, per filtrare) |
| `$data` | Dati aggiuntivi come array (opzionale) |

### Livelli e comportamento

| Metodo | Type DB | Stacktrace | Notifica |
|--------|---------|------------|----------|
| `log()` | 1 | No | No |
| `warning()` | 2 | Sì | Sì |
| `error()` | 3 | Sì | Sì |

### Schema tabella `logs` (per driver db)

```sql
CREATE TABLE logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    type TINYINT NOT NULL,           -- 1=info, 2=warning, 3=error
    note TEXT,
    code VARCHAR(50),
    stacktrace TEXT,
    datetime TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

### Lettura Logs

```php
// Lista ultimi 1000 log (HTML)
$html = Logger::listLogs(["limit" => 1000]);

// Filtra per type
$html = Logger::listLogs(["type" => 3]);  // solo errori

// Filtra per code
$html = Logger::listLogs([
    "where" => [
        ["field" => "code", "value" => "AUTH"]
    ]
]);

// Ritorna array invece di HTML
$logs = Logger::listLogs(["limit" => 100], true);
```

### API Endpoint (Slim)

```php
// In index.php - aggiunge /logs e /logs/{code}
Logger::api($app);
```

Crea automaticamente:
- `GET /logs` → Lista ultimi 1000 log (HTML)
- `GET /logs/{code}` → Log filtrati per codice

**Nota**: v8.0.0+ risponde 404 a meno che `LOGS_UI_ENABLED=true` E non-produzione (doppia cintura: in produzione 404 anche col flag).

### Integrazione con Utils

`Utils` usa automaticamente `Logger` per errori nelle query:

```php
// Se una query fallisce, viene loggato automaticamente:
// "Errore query: SELECT ... DB message: ..." con code "DBSLC2"
```

### Pattern: Try-Catch con Logging

```php
$logger = Logger::getInstance();

try {
    // operazione rischiosa
    $result = $this->processPayment($order);
    $logger->log("Payment processed", "PAY_OK", ["order_id" => $order->id]);
} catch (PaymentException $e) {
    $logger->error("Payment failed: " . $e->getMessage(), "PAY_ERR", [
        "order_id" => $order->id,
        "amount" => $order->amount,
        "gateway_response" => $e->getGatewayResponse()
    ]);
    throw $e;
}
```

### Pattern: Log in Controller

```php
class OrderController extends RouteController
{
    public function _post(Request $request, Response $response): Response
    {
        $data = $request->getAttribute('validatedBody');
        $logger = Logger::getInstance();

        $result = $this->Utils->upsert(UPSERT_MODE::INSERT, "orders", $data);

        if ($result['success']) {
            $logger->log("Order created", "ORDER_NEW", ["id" => $result['id']]);
        } else {
            $logger->error("Order creation failed", "ORDER_ERR", $data);
        }

        $response->getBody()->write(json_encode($result));
        return $response->withHeader('Content-Type', 'application/json');
    }
}
```

### Output per Driver

**Driver `db`**: Inserisce nella tabella `logs`

**Driver `logstash`**: Invia JSON
```json
{
    "level": "error",
    "code": "PAY_ERR",
    "note": "Payment failed",
    "stacktrace": "[...]",
    "hostname": "server-01",
    "service": "my-service",
    "order_id": 456
}
```

**Driver `gelf`/`gelf-tcp`**: Invia a Graylog con:
- Messaggio: `$note`
- Additional fields: `$data` + `stacktrace`. Chiavi non ammesse da GELF rinominate, mai scartate (v8.4.3+): `id` → `ctx_id`, caratteri fuori da `[\w.-]` → `_`, chiavi intere `0` → `ctx_0`
- Tag: `service_name` (configurabile via `LOG_TAG_NAME`)

**Driver `aws`**: Invia a CloudWatch con:
- Log Group: `{serviceName}-log-group`
- Log Stream: `{serviceName}-log-stream`
- Messaggio: JSON completo

---

## Sentry Integration

Sentry error tracking runs **in parallel** with the configured `LOG_DRIVER`. Only `error()` calls are sent to Sentry.

### Environment Variables

```env
SENTRY_DSN=https://examplePublicKey@o0.ingest.sentry.io/0   # Required to activate Sentry
SENTRY_ENVIRONMENT=production    # Environment tag (default: production)
SENTRY_RELEASE=1.2.3             # Release/version tag (optional)
SENTRY_TRACES_SAMPLE_RATE=0.0    # Performance tracing rate (default: 0.0 = disabled)
```

### Behavior

| Condition | Result |
|-----------|--------|
| `SENTRY_DSN` not set | Sentry is completely disabled, no overhead |
| `SENTRY_DSN` set | Sentry initializes on Logger construction |
| `error()` called | Event sent to Sentry with `service` and `error_code` tags |
| `error()` with `$exception` | Full stack trace captured via `captureException()` |
| `error()` without `$exception` | Message captured via `captureMessage()` |
| Sentry unreachable | Silently fails, error logged to `error_log()` |

### Usage

```php
$logger = Logger::getInstance();

// Simple error message → captureMessage to Sentry
$logger->error("Database connection failed", "DB_ERR");

// With exception → captureException to Sentry (full stack trace)
try {
    riskyOperation();
} catch (\Exception $e) {
    $logger->error("Operation failed: " . $e->getMessage(), "OP_ERR", ["context" => "data"], $e);
}
```

### Slim Error Handler

`Utils::slimErrorHandler()` automatically passes the caught exception to Sentry via `Logger::error()`. If Logger itself fails, a direct Sentry fallback captures the exception.

### Valori SQL nei log (v9.1.0+)

I log di errore di `Utils` (codici `DBSQL`, `DBSLC2`, `DBTRX`) sono costruiti **solo da metadati affidabili**: operazione, tabella, colonne, SQLSTATE, codice del driver e una descrizione da tabelle fisse indicizzate dai codici (`DbQueryException::describeError()`, `MYSQL_ERRNO_TEXT`/`SQLSTATE_TEXT`). **Il testo dell'errore del driver non va mai letto, analizzato o copiato** (nessuna regex sul messaggio: i valori possono contenere a capo, apici, finti formati); per un errore nuovo si aggiunge il suo codice alle tabelle. Messaggio originale e query completa solo con `Env::isLocal()`. Stesso criterio in `slimErrorHandler()` per `mysqli_sql_exception`/`PDOException` e in Sentry (codici dall'eccezione originale dell'hint, o dal solo prefisso PDO `SQLSTATE[…]`; argomenti dei frame rimossi negli eventi DB). Restano con la query completa, per scelta: il valore di ritorno di `upsert()` (`sql`, `error`: mai restituirlo al client) e `select(['log' => true])` (opt-in di debug). Test: `php tests/SqlLogRedactionTest.php`.

### Redaction (v8.3.0+)

`ottimis\phplibs\Redactor` oscura i dati sensibili **prima** che escano verso un log. È applicato automaticamente a: `$data` di `log()`/`warning()`/`error()` (tutti i driver + context Sentry), log di `slimErrorHandler()`, `before_send` di Sentry (body/query/cookie/header della richiesta allegata, argomenti dei frame, extra e context).
- Chiavi sensibili: match **case-insensitive, per sottostringa, ignorando `_`/`-`** su `password`, `passwd`, `pwd`, `secret`, `token`, `authorization`, `cookie`, `apikey`, `privatekey`, `credential`, `sessionid`, `cvv` — a qualsiasi profondità. Valore → `[REDACTED]`
- Chiavi extra per progetto: env `LOG_REDACT_KEYS` (separate da virgola, stessa normalizzazione)
- API: `Redactor::redact($data)`, `Redactor::requestBody($request)`, `Redactor::requestHeaders($request)` (allowlist), `Redactor::isSensitiveKey($key)`. Usarle anche nei log scritti a mano dai progetti invece di loggare `$request->getBody()`

---

## ClientIp (v9.1.0+)

```php
$ip = ClientIp::resolve($request);      // PSR-7
$ip = ClientIp::fromServer($_SERVER);   // senza PSR-7
```

**MAI usare il primo elemento di `X-Forwarded-For`**: dietro un ALB in modalità append (default AWS) lo scrive il client, e un rate limit per IP si aggira cambiando l'header. `ClientIp` parte da `REMOTE_ADDR` e solo se è un proxy fidato (`TRUSTED_PROXIES`) percorre `X-Forwarded-For` da destra scartando i proxy fidati: il primo non fidato è il client. Header assente/malformato/di soli proxy fidati → `REMOTE_ADDR`; senza `REMOTE_ADDR` → `''`. Con un CDN davanti all'ALB (es. Cloudflare) aggiungere i suoi range a `TRUSTED_PROXIES` (che sostituisce il default). Test: `php tests/ClientIpTest.php`.

---

## Route Mapping Convention

### Response JSON: `json()` (v7.3.0+)

**Usare SEMPRE `$this->json()` per scrivere le response — MAI `json_encode(..., JSON_NUMERIC_CHECK)`** (quel flag perde gli zeri iniziali dei codici: partita IVA `"01234567890"` → `1234567890`, CAP `"00100"`, `code`, `id_ext`, `zip`, in modo permanente).

```php
// json(ResponseInterface $response, mixed $data, int $status = 200): ResponseInterface
public function _getId(Request $request, Response $response, array $args): Response
{
    $res = $this->get($args['id']);
    return $this->json($response, $res, 200); // body + Content-Type: application/json + status
}
```

- **Flag spento (default)**: conversione stringa→numero **value-based** (mai sulle chiavi) e **lossless**, ricorsiva su array annidati (`numerify()`): `int` se matcha `^-?(0|[1-9]\d*)$` **e** round-trip esatto, `float` se matcha `^-?(0|[1-9]\d*)\.\d+$`, altrimenti stringa. Limite strutturale: guarda solo il valore, quindi un `VARCHAR` `"12345"` diventa numero e `"00100"` no (la stessa colonna cambia tipo da riga a riga).
- **`DB_NATIVE_TYPES=true` (v9.2.0+)**: il tipo lo dà il database. `dataBase`/`dataBasePgsql` restituiscono da `fetchassoc`/`fetcharray`/`fetchobject` il tipo della colonna del risultato (anche con result passato esplicitamente, quindi anche query raw, `dbSelect()`, `comboList()`) e `json()` serializza senza convertire. Interi → `int` (`BIGINT UNSIGNED` fuori range → stringa), `FLOAT`/`DOUBLE` → `float`, `DECIMAL`/`NUMERIC` → `float` (`int` se senza decimali), testo/date/`JSON` → stringa qualunque contenuto. JSON delle colonne numeriche identico a flag spento. Logica in `NativeTypes`: MySQL mappa da `mysqli_fetch_fields()` per result; PG solo `NUMERIC` (PDO dà già int/float/bool), `getColumnMeta()` chiamata solo per colonne con valori di forma numerica perché esegue query di catalogo. Con il flag acceso: confronti stretti `=== "1"` sui risultati vanno rivisti, valori in `OGCache` scritti prima restano stringhe fino al TTL, `OGPdo`/`PdoConnect`/`PSQL`/`PdoOA` non castano (e `json()` non li converte più). Contratto: `_shared/api/phplibs-9.2.0-db-native-types.md`. Test: `php tests/NativeTypesTest.php`; driver reali `IT_MYSQL=... IT_PGSQL=... php tests/NativeTypesIntegrationTest.php`.
- Niente whitelist di chiavi. Serializza con `JSON_THROW_ON_ERROR`.

### Controller method naming

Controller methods follow this pattern:
```php
public function _getUsers()    // GET /users
public function _postUser()    // POST /user
public function _putUser()     // PUT /user
public function _deleteUser()  // DELETE /user
```

Use `#[Path("/custom/path")]` to override, `#[Methods([Method::GET, Method::POST])]` for multiple methods.

### Helper CRUD: `get()` / `list()` (v7.0.0+)

I due helper protected accettano un array `$options` (prima erano parametri posizionali `joinTables`/`select`):

```php
// get(mixed $id, array $options = []): OGResponse
$this->get($id, [
    "join"   => [["table" => "profiles", "alias" => "p", "on" => ["id_profile"], "fields" => ["name"]]],
    "select" => ["id", "name"],
]);

// list(array $q, array $options = []): OGResponse  — $q = paging/search
$this->list($q, [
    "leftJoin" => [...],
    "where"    => [["field" => "category_id", "value" => $catId]],  // appeso ai filtri di base
]);
```

- `$options` inoltra a `Utils::select()` tutte le sue chiavi (`select`, `join`/`leftJoin`/`rightJoin`/`innerJoin`, `group`, `order`, `decode`, `map`, `distinct`, `cte`, …).
- **`where`**: i filtri extra vengono **appesi** al `where` di base — il soft-delete `id_status = ACTIVE` (e in `get()` il match su `id`) resta sempre applicato.
- **`withDeleted: true`**: salta il filtro `id_status = ACTIVE` (include i record cancellati).
- `from` e `where` sono forzati dopo il merge: `tableName` non è sovrascrivibile via `$options`.
- **Migrazione da <7.0.0**: `get($id, $joins, $select)` → `get($id, ["join" => $joins, "select" => $select])`.

---

## Validation Schema

```php
class UserSchema {
    #[Validator(required: true, minLength: 3)]
    public string $username;

    #[Validator(format: VALIDATOR_FORMAT::EMAIL)]
    public string $email;

    #[Validator(type: VALIDATOR_TYPE::INTEGER, min: 0)]
    public ?int $age;

    #[Validator(readOnly: true)]  // excluded from validated data
    public ?string $id;
}

// In controller
#[Schema(UserSchema::class)]
public function _post(Request $request, Response $response) {
    $validated = $request->getAttribute('validatedBody');
}
```

### Errori di validazione: 400 JSON strutturato (v8.0.0+)

Il `ValidationMiddleware` (agganciato automaticamente alle route con `#[Schema]`)
su errore risponde **JSON** — non più `text/plain` — con status 400:

```json
{
    "error": "VALIDATION_ERROR",
    "message": "Validation failed: 'username': Value must be at least 3 characters long; 'email': Value is required",
    "errors": [
        {"field": "username", "message": "Value must be at least 3 characters long"},
        {"field": "email", "message": "Value is required"}
    ]
}
```

- `errors` contiene **tutti** i campi non validi (non solo il primo):
  `validateRecord()` raccoglie ogni errore e lancia una `ValidationException`
  (`ottimis\phplibs\ValidationException`, estende `RuntimeException`) con la
  lista in `getErrors()` e il messaggio aggregato in `getMessage()`.
- **Body vuoto**: con uno schema dichiarato la validazione avviene SEMPRE — una
  `POST` senza body fallisce i campi `required` come qualsiasi payload
  incompleto (prima della v8.0.0 il body vuoto saltava del tutto la
  validazione). Senza schema il comportamento è invariato.
- **Body JSON malformato** (non decodificabile, nessun form param) → 400
  `{"error": "INVALID_JSON", "message": "Request body is not valid JSON"}`.

**Migrazione da <8.0.0**: nessuna modifica al codice dei controller. I client
che facevano parsing del 400 `text/plain` devono leggere `message` (o `errors`)
dal JSON. Endpoint con `#[Schema]` che accettavano `POST` a body vuoto ora
ricevono 400: se il body vuoto è legittimo, rendere i campi `required: false`
o togliere lo schema.

### Key Enums

- `UPSERT_MODE::INSERT` / `UPSERT_MODE::UPDATE`
- `STATUS::ACTIVE` (1) / `STATUS::CANCELLED` (2)
- `VALIDATOR_TYPE::STRING`, `INTEGER`, `FLOAT`, `BOOLEAN`, `ARRAY`
- `FLOAT` (v8.4.1+): accetta numero JSON o stringa col punto **o con la virgola decimale** (`"1,2"` → `1.2` float in `validatedBody`); rifiuta separatori delle migliaia (`"1.234,56"`) e stringhe non numeriche, mai troncate. `"1,234"` vale `1.234`
- `VALIDATOR_FORMAT::DATE`, `DATE_TIME`, `EMAIL`

---

## OGMail / MailGuard (v9.0.0+)

**Cambio di comportamento (major)**: fuori produzione OGMail non invia più ai destinatari reali. In produzione serve `ENV=production` (o `prod`): ambiente non impostato o diverso = non produzione = guard attiva, e senza `MAIL_REDIRECT_TO` **nessuna mail parte**.

| Ambiente | Effetto |
|---|---|
| `Env::isProduction()` o `MAIL_GUARD_DISABLED=true` | destinatari, oggetto e corpo invariati (`MAIL_REDIRECT_TO` ignorata) |
| non prod + `MAIL_REDIRECT_TO` valida | To = solo gli indirizzi di redirect, Cc/Bcc svuotati; oggetto `[TEST → a@x, b@x, c@x, +N] …` (max 3 indirizzi); banner in testa a html e testo con TUTTI i destinatari originali; header `X-Original-To` |
| non prod senza redirect valido | nessun invio, `success: true`, una riga `warning` (code `MAIL_GUARD_BLOCKED`, payload via `Redactor`) |

- In OGMail la guard si applica in `send()` (dopo le validazioni del contenuto, **prima** dei controlli di trasporto: una mail bloccata non richiede `SMTP_HOST`), `sendPHPMailer()` e `sendAWS()`; una sola volta per invio. Lo stato dell'oggetto non cambia: `send()` due volte dà lo stesso risultato. Reply-To, CID e allegati invariati.
- **Test senza rete**: sottoclassare OGMail e sovrascrivere `protected function deliver(array $envelope, string $channel): OGResponse` — riceve la busta effettiva (`to`, `cc`, `bcc`, `subject`, `html`, `text`, `headers`) e il canale (`smtp`/`ses`) al posto del trasporto.
- **Mailer custom** (es. Microsoft Graph) che non passano da OGMail DEVONO chiamare la guard, altrimenti la saltano:

```php
$route = MailGuard::route($to, $cc, $bcc, $subject, 'graph'); // null = non inviare (tratta come riuscito)
if ($route === null) { return; }
$html = MailGuard::htmlBanner($route) . $html;   // '' se non dirottata
$text = MailGuard::textBanner($route) . $text;   // '' se non dirottata
$headers = MailGuard::headers($route);           // ['X-Original-To' => ...] o []
// usare $route['to'] / ['cc'] / ['bcc'] / ['subject']
```

`MailGuard::setLogger(?callable)` serve solo ai test (intercetta la riga di log del blocco). Test: `php tests/MailGuardTest.php`.

---

## OGHttp Class (HTTP Client)

Wrapper cURL per chiamate HTTP. Dalla v8.0.0 supporta tutti i verbi, header
arbitrari di richiesta, header di risposta, encoding del body configurabile e
timeout configurabile.

### Instantiation

```php
use ottimis\phplibs\OGHttp;

$http = new OGHttp();          // timeout default 30s
$http = new OGHttp(10);        // timeout 10s dal costruttore
```

### Configurazione (Fluent)

```php
$http->withBasicAuth('user', 'pass');           // Basic Auth
$http->withJwt($token);                          // Bearer token (non sovrascrive un header Authorization esplicito)
$http->withTimeout(10);                          // timeout in secondi (v8.0.0+)
$http->withHeaders(['Prefer' => 'return=minimal']); // header di default per ogni richiesta (v8.0.0+)
$http->asForm();                                 // body array → application/x-www-form-urlencoded (v8.0.0+)
$http->asJson();                                 // torna al default JSON
```

### Methods

```php
// Metodo generico (v8.0.0+)
$response = $http->request('PATCH', $url, $body, ['If-Match' => $etag]);

// Helper per verbo — get/post/options invariati, put/patch/delete nuovi (v8.0.0+)
$response = $http->get($url, $headers = []);
$response = $http->post($url, $data, $headers = []);
$response = $http->put($url, $body, $headers = []);
$response = $http->patch($url, $body, $headers = []);
$response = $http->delete($url, $body = null, $headers = []);
$response = $http->options($url, $headers = []);
```

**Body** (`request`, `post`, `put`, `patch`, `delete`):
- `null` → nessun body;
- `string` → inviata **raw così com'è** (Content-Type a carico del chiamante via `$headers`);
- `array`/`object` → codificato secondo l'encoding dell'istanza: JSON (default, `Content-Type: application/json`) oppure form urlencoded dopo `asForm()`. Un `Content-Type` passato esplicitamente negli header vince sempre.

**Header di richiesta**: `withHeaders()` imposta i default dell'istanza, il parametro `$headers` per-richiesta li sovrascrive (match case-insensitive sul nome).

```php
// Esempio: endpoint token OAuth2 (Entra ID, Google, ...)
$res = new OGHttp()->asForm()->post($tokenUrl, [
    'grant_type' => 'client_credentials',
    'client_id' => $id,
    'client_secret' => $secret,
    'scope' => 'https://graph.microsoft.com/.default',
]);
```

### Return Value (IMPORTANT)

**Tutti i metodi** ritornano lo stesso formato array:

```php
[
    'body' => string,       // Raw response body (stringa, NON già decodificata; '' su errore di trasporto)
    'statusCode' => int,    // HTTP status code (0 su errore di trasporto)
    'timeout' => bool,      // true se la richiesta è andata in timeout
    'headers' => array,     // v8.0.0+: header di risposta, nomi minuscoli ('retry-after', 'etag', ...)
    'error' => ?string,     // v8.0.0+: messaggio cURL su errore di trasporto, null altrimenti
]
```

- `headers`: nomi **normalizzati in minuscolo**; duplicati uniti con `", "`; in caso di redirect/1xx si tengono solo gli header dell'ultima risposta. Utile per backoff su 429/503 (`$res['headers']['retry-after']`), `location`, `etag`, paginazione.
- `error`: distingue l'errore di trasporto cURL (DNS, connessione rifiutata, timeout...) dallo `statusCode = 0` nudo.

**⚠️ Errore comune**: `body` è una stringa raw. Per ottenere dati JSON, devi fare `json_decode()` manualmente:

```php
$response = $http->get('https://api.example.com/data');
$data = json_decode($response['body'], true);  // ✅ Corretto

// ❌ SBAGLIATO: $response NON è la risposta raw, è un array
// $data = json_decode($response, true);
```

---

## OGCache Class (Redis Cache)

Abstraction layer per Redis con prefix, singleton, e TTL.

### Instantiation

```php
use ottimis\phplibs\OGCache;

// ⚠️ IMPORTANTE: specificare SEMPRE un prefix per evitare collisioni tra app
$cache = new OGCache("myapp");           // prefix "myapp:"
$cache = OGCache::getInstance("myapp");  // singleton per prefix

// Nuova istanza (non singleton)
$cache = OGCache::createNew("myapp");
```

**⚠️ Errore comune**: `new OGCache()` senza prefix funziona ma le chiavi non hanno namespace, rischiando collisioni con altre app sullo stesso Redis.

### Environment Variables

```env
REDIS_HOST=127.0.0.1              # oppure REDIS_SERVICE_HOST
REDIS_PORT=6379                    # oppure REDIS_SERVICE_PORT
REDIS_PASSWORD=                    # opzionale
REDIS_DATABASE=0                   # opzionale, default 0
REDIS_SCHEME=tcp                   # oppure REDIS_SERVICE_SCHEME, "tls" per connessioni TLS
```

### Methods

```php
$cache->get('key');                          // mixed|null
$cache->set('key', $value, $ttl);           // bool, $ttl in secondi (0 = no scadenza)
$cache->has('key');                          // bool
$cache->delete('key1', 'key2');             // int (chiavi eliminate)
$cache->clear('pattern*');                   // int (usa SCAN, non blocca)
$cache->remember('key', $callback, $ttl);   // get or compute+cache
$cache->increment('key', $by);              // int
$cache->decrement('key', $by);              // int
$cache->expire('key', $ttl);               // bool
$cache->ttl('key');                          // int (-1 no scadenza, -2 non esiste)
$cache->raw();                               // OGCache con prefix vuoto (chiavi globali)
$cache->getRedis();                          // \Redis instance
```

> **`clear()` (v8.4.4 / v9.0.1+)**: scorre il cursore SCAN fino in fondo. Prima si fermava al primo blocco senza chiavi corrispondenti (`SCAN_NORETRY` di phpredis restituisce `false` anche a scansione non finita): su Redis condivisi con molte chiavi l'invalidazione per pattern non cancellava nulla, mentre in locale/staging sembrava funzionare. Test: `php tests/OGCacheClearTest.php` (serve un Redis, DB `REDIS_DATABASE` default 15).

> **Tipi (v8.0.1+)**: la serializzazione JSON usa `JSON_PRESERVE_ZERO_FRACTION`, quindi un `float` come `19.0` torna `float` dalla cache (prima diventava `int`). Un `int` resta `int` e una stringa `"19.00"` resta stringa: il tipo restituito è quello passato a `set()`/calcolato in `remember()`.

### Chiavi non prefissate: `raw()`

Di default ogni metodo antepone il prefix dell'istanza. `raw()` restituisce un clone leggero (stessa connessione Redis, prefix vuoto) per operare su chiavi esatte/globali — utile per chiavi condivise con altre app sullo stesso Redis. Tutti i metodi (`get`/`set`/`has`/`delete`/`clear`/`remember`/`increment`/`ttl`/...) funzionano sulla chiave così com'è.

```php
$cache = OGCache::getInstance("myapp");   // prefix "myapp:"

$cache->set('flag', 1, 60);               // chiave reale: myapp:flag
$cache->raw()->set('global:flag', 1, 60); // chiave reale: global:flag
$v = $cache->raw()->get('global:flag');
$cache->raw()->delete('global:flag');
```

> Il clone è memoizzato e condivide la connessione: `raw()` non apre una nuova connessione Redis. Chiamare `raw()` su un'istanza già senza prefix ritorna se stessa.

### ⚠️ Requisito: ext-redis

OGCache richiede l'estensione PHP `ext-redis` (`\Redis` class). Se non disponibile, il costruttore lancia un `Error` (non `Exception`).

**Pattern corretto** per ambienti dove Redis potrebbe non essere disponibile:

```php
try {
    $cache = new OGCache("myapp");
    $data = $cache->remember('key', fn() => expensiveCall(), 1800);
} catch (\Throwable $e) {  // ✅ \Throwable cattura sia Error che Exception
    // Fallback senza cache
    $data = expensiveCall();
}

// ❌ SBAGLIATO: catch (\Exception) NON cattura Error per classe mancante
```

### Pattern: Cache con fallback

```php
$instagram = new OGHttp();
try {
    $cache = new OGCache("myapp");
    $posts = $cache->remember('instagram_feed', function() use ($instagram, $token) {
        $response = $instagram->get("https://graph.instagram.com/me/media?access_token=$token");
        $data = json_decode($response['body'], true);
        return $data['data'] ?? [];
    }, 1800);  // 30 minuti
} catch (\Throwable $e) {
    $response = $instagram->get("https://graph.instagram.com/me/media?access_token=$token");
    $data = json_decode($response['body'], true);
    $posts = $data['data'] ?? [];
}
```

---

## PostgreSQL Support (v5.1.0+)

`Utils`, `RouteController` e tutto il query builder funzionano trasparentemente sia con MySQL che con PostgreSQL. Il driver si seleziona via env var.

### Attivazione

```env
DB_DRIVER=pgsql          # 'mysql' (default) o 'pgsql'
DB_DRIVER_secondary=pgsql # Per database multipli con nome
```

Se `DB_DRIVER` non è impostato, il comportamento è identico a prima (retrocompatibilità totale).

### Come funziona

- `dataBase::getInstance()` è una factory: restituisce `dataBase` (MySQL/mysqli) o `dataBasePgsql` (PostgreSQL/PDO) in base a `DB_DRIVER`
- Entrambi implementano `DatabaseInterface` con la stessa API
- `Utils` rileva il driver e adatta automaticamente la sintassi SQL:

| Aspetto | MySQL | PostgreSQL |
|---------|-------|------------|
| Paginazione | `LIMIT offset, count` | `LIMIT count OFFSET offset` |
| Conteggio totale | `SQL_CALC_FOUND_ROWS` + `FOUND_ROWS()` | Query `COUNT(*)` separata |
| Upsert | `ON DUPLICATE KEY UPDATE` | `ON CONFLICT (...) DO UPDATE SET` |
| Insert ID | `mysqli_insert_id()` | `RETURNING id` |
| Ricerca testo | `LIKE` | `ILIKE` (case-insensitive) |
| DELETE con JOIN | `DELETE alias FROM table JOIN...` | `DELETE FROM table USING ...` |

### Upsert con PostgreSQL

Per INSERT con `ON CONFLICT`, specificare le colonne di conflitto (default: `['id']`):

```php
// Default: conflict su 'id'
$utils->upsert(UPSERT_MODE::INSERT, 'users', $data);

// Conflict su colonna custom
$utils->upsert(UPSERT_MODE::INSERT, 'users', $data, [], false, ['email']);

// INSERT senza upsert (DO NOTHING su conflitto)
$utils->upsert(UPSERT_MODE::INSERT, 'users', $data, [], true, ['id']);
```

### Requisiti

- Estensione PHP `ext-pdo_pgsql`
- PostgreSQL 12+

---

## OGVector Class (pgvector)

Supporto per embedding vettoriali e ricerca per similarità con pgvector. Funziona solo con PostgreSQL.

### Requisiti

- PostgreSQL con estensione `pgvector` installata
- `DB_DRIVER=pgsql`

### Setup

```php
use ottimis\phplibs\OGVector;

$vector = new OGVector();              // usa connessione default
$vector = new OGVector("secondary");   // connessione named

// Abilita estensione pgvector
$vector->createExtension();

// Aggiungi colonna vector a tabella esistente
$vector->addVectorColumn('documents', 'embedding', 1536); // 1536 dimensioni (OpenAI)

// Crea indice per ricerca veloce
$vector->createIndex('documents', 'embedding', 'ivfflat', 'vector_cosine_ops', ['lists' => 100]);
// oppure HNSW (più veloce per query, più lento per build):
$vector->createIndex('documents', 'embedding', 'hnsw', 'vector_cosine_ops');
```

### Upsert con embedding

```php
$result = $vector->upsert(
    'documents',                          // tabella
    ['title' => 'My doc', 'content' => '...'], // dati
    'embedding',                          // colonna vector
    [0.1, 0.2, 0.3, ...],               // array di float
    ['id']                                // conflict keys
);
// $result['success'], $result['id']
```

### Ricerca per similarità

```php
// Cosine similarity (più usata per RAG)
$results = $vector->search(
    'documents',           // tabella
    'embedding',           // colonna vector
    $queryEmbedding,       // array di float
    10,                    // limit
    ['tenant_id' => $id], // filtri WHERE opzionali
    ['id', 'title', 'content'] // campi da selezionare
);
// $results['data'] = [['id' => 1, 'title' => '...', 'similarity' => 0.95], ...]

// Distanza L2 (Euclidea)
$results = $vector->searchL2('documents', 'embedding', $queryEmbedding, 10);

// Inner product
$results = $vector->searchInnerProduct('documents', 'embedding', $queryEmbedding, 10);
