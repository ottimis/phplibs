<?php

namespace ottimis\phplibs;

use Exception;
use JsonException;
use ottimis\phplibs\Interfaces\DatabaseInterface;
use ottimis\phplibs\Interfaces\TransactionAwareInterface;
use ottimis\phplibs\schemas\UPSERT_MODE;
use RuntimeException;
use Throwable;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;

class Utils
{
    private static array $instances = [];
    public DatabaseInterface $dataBase;
    public LoggerPdo|Logger $Log;
    private string $driver;
    private ?array $mysqlServer = null;

    public function __construct($dbName = "default", $singleton = true)
    {
        if ($singleton) {
            $this->dataBase = dataBase::getInstance($dbName);
        } else {
            $this->dataBase = dataBase::createNew($dbName);
        }
        $this->driver = $this->dataBase->getDriver();
        $this->Log = getenv('LOG_DB_TYPE') === 'mssql' ? new LoggerPdo() : Logger::getInstance();
    }

    private function isPgsql(): bool
    {
        return $this->driver === 'pgsql';
    }

    /**
     * Get the singleton instance of the class if it exists, otherwise create it
     *
     * @param string $dbName
     * @return self
     */
    public static function getInstance(string $dbName = "default"): self
    {
        if (empty(self::$instances[$dbName])) {
            self::$instances[$dbName] = new self($dbName);
        }

        return self::$instances[$dbName];
    }

    /**
     * Create new instance of the class
     *
     * @param string $dbName
     * @return self
     */
    public static function createNew(string $dbName = "default"): self
    {
        return new self($dbName, false);
    }

    /*
     * I tre metodi storici delegano alla connessione, che tiene lo stato della
     * transazione (Traits\TransactionState): fuori da transaction() fanno quello
     * che hanno sempre fatto; dentro, startTransaction()/commitTransaction() si
     * uniscono alla transazione gestita e rollbackTransaction() la condanna.
     */
    public function startTransaction(): void
    {
        $this->dataBase->startTransaction();
    }

    public function commitTransaction(): void
    {
        $this->dataBase->commitTransaction();
    }

    public function rollbackTransaction(): void
    {
        $this->dataBase->rollbackTransaction();
    }

    /**
     * Esegue $fn in una transazione: commit e valore di $fn se va tutto bene,
     * rollback e rilancio su qualsiasi Throwable.
     *
     * Dentro $fn ogni query fallita sulla connessione (upsert, upsertMany,
     * select, query raw) lancia DbQueryException e condanna la transazione: da
     * lì ogni altra query viene rifiutata e alla fine si fa rollback, anche se
     * $fn cattura l'eccezione.
     *
     * Dentro un'altra transaction() o una transazione aperta con
     * startTransaction() si unisce a quella, senza BEGIN; un'eccezione la
     * condanna e la decisione finale spetta a chi l'ha aperta.
     *
     * @template T
     * @param callable(Utils): T $fn riceve questa istanza
     * @return T
     * @throws DbQueryException se una query fallisce o la transazione è stata condannata
     * @throws \LogicException se la connessione non implementa TransactionAwareInterface
     */
    public function transaction(callable $fn): mixed
    {
        $db = $this->dataBase;
        if (!$db instanceof TransactionAwareInterface) {
            throw new \LogicException(get_class($db) . ' does not implement ' . TransactionAwareInterface::class . ': transaction() is not available');
        }

        $opened = $db->txBegin();
        try {
            $result = $fn($this);
        } catch (Throwable $e) {
            $db->txEnd($opened, $e);
            throw $e;
        }

        try {
            $db->txEnd($opened);
        } catch (DbQueryException $e) {
            $this->Log->error($e->getMessage(), "DBTRX");
            throw $e;
        }

        return $result;
    }

    /**
     * Le query fallite lanciano invece di restituire success => 0?
     * Sempre dentro transaction(); per le scritture anche con DB_STRICT_WRITES.
     */
    private function throwsOnFailure(bool $write): bool
    {
        return $this->inManagedTransaction()
            || ($write && Env::flag('DB_STRICT_WRITES'));
    }

    private function inManagedTransaction(): bool
    {
        return $this->dataBase instanceof TransactionAwareInterface && $this->dataBase->txIsManaged();
    }

    /** Condanna la transazione gestita dopo un errore rilevato da Utils (no-op fuori). */
    private function doomManaged(): void
    {
        if ($this->inManagedTransaction()) {
            $this->dataBase->txMarkRollbackOnly('a query failed');
        }
    }

    /**
     * Logga una query fallita SENZA valori (operazione, tabella, colonne,
     * codici e descrizione fissa dai codici) e restituisce l'eccezione.
     *
     * Usa solo la diagnostica interna (l'eccezione del driver, o quella
     * catturata dalla connessione al momento dell'errore): il valore di
     * error() dell'API storica non viene letto né trasformato qui, così il
     * campo `error` restituito al chiamante resta quello di sempre (anche un
     * array, per gli adapter che lo restituiscono).
     * Messaggio originale del driver e query completa solo con Env::isLocal().
     *
     * @param Throwable|null $exception eccezione del driver; null = errore riportato con false
     * @param list<string> $columns
     */
    private function queryFailure(?Throwable $exception, string $operation, string $table, array $columns, string $sql, string $code, string $level = 'error', array $extra = []): DbQueryException
    {
        $failure = $this->dataBase instanceof TransactionAwareInterface ? $this->dataBase->txLastFailure() : null;
        if ($exception !== null) {
            $e = DbQueryException::fromThrowable($exception, $operation, $table, $columns, $sql);
        } else {
            $e = DbQueryException::fromCodes($failure['code'] ?? '', $failure['state'] ?? '', $operation, $table, $columns, $sql);
        }

        $data = [
            'operation' => $e->getOperation(),
            'table' => $e->getTable(),
            'columns' => $e->getColumns(),
            'driverCode' => $e->getDriverCode(),
            'sqlState' => $e->getSqlState(),
        ] + $extra;
        // Solo in locale: messaggio originale del driver e query completa, nel
        // testo (il driver local di Logger scrive solo il testo, non $data)
        $note = $e->getMessage();
        if (Env::isLocal()) {
            $raw = match (true) {
                $exception instanceof DbQueryException => '',
                $exception !== null => $exception->getMessage(),
                default => (string)($failure['message'] ?? ''),
            };
            if ($raw !== '') {
                $note .= ' Driver: ' . $raw;
            }
            if ($sql !== '') {
                $note .= ' Query: ' . $sql;
            }
        }
        $this->Log->$level($note, $code, $data);

        return $e;
    }

    /** Nome della tabella principale da "from" ("users u" → "users"). */
    private static function tableOf(mixed $from): string
    {
        return is_string($from) ? (preg_split('/\s+/', trim($from))[0] ?? '') : '';
    }

    /**
     * Wrapper deprecato su upsert(): mappa i parametri posizionali storici
     * ($bInsert, $idfield/$idvalue) sulla firma di upsert(), che resta l'unica
     * implementazione. Rispetto alle versioni <= 8.0.0 il valore della WHERE
     * viene escapato e gli identificatori quotati, e vale il supporto
     * PostgreSQL di upsert().
     *
     * @deprecated Use upsert instead
     */
    public function dbSql($bInsert, $table, $ar, $idfield = "", $idvalue = "", $noUpdate = false): array
    {
        return $this->upsert(
            $bInsert ? UPSERT_MODE::INSERT : UPSERT_MODE::UPDATE,
            (string) $table,
            $ar,
            $idfield !== "" && $idfield !== null ? [$idfield => $idvalue] : [],
            $noUpdate
        );
    }

    public function upsert(UPSERT_MODE $mode, string $table, array $ar, array $fieldWhere = [], $noUpdate = false, array $conflictKeys = ['id']): array
    {
        $db = $this->dataBase;
        $isPgsql = $this->isPgsql();

        // Filter special keys like "now()" and null
        $ar = array_map($this->sqlValue(...), $ar);

        // Merge $key + "=" + $value
        $mergedAr = array();
        foreach ($ar as $k => $v) {
            $mergedAr[] = "$k=$v";
        }
        $mergedValues = implode(", ", $mergedAr);

        // v9.3.0+: Utils::in([...]) nel where di UPDATE diventa IN (...). Un array
        // nudo no: può arrivare dall'input (body JSON, ?id[]=...) e non deve poter
        // trasformare un "=" in un IN.
        if ($mode === UPSERT_MODE::UPDATE) {
            $hasIn = false;
            foreach ($fieldWhere as $k => $v) {
                if (is_array($v)) {
                    return $this->invalidWhere($table, array_keys($ar), "where '$k': array not allowed, use Utils::in() for IN");
                }
                $hasIn = $hasIn || $v instanceof WhereIn;
            }
            if ($hasIn) {
                return $this->updateIn($table, array_keys($ar), $mergedValues, $fieldWhere);
            }
        }

        try {
            if ($mode === UPSERT_MODE::INSERT) {
                $columns = implode(", ", array_keys($ar));
                $values = implode(", ", $ar);
                $sql = "INSERT INTO $table ($columns) VALUES ($values)";
                if (!$noUpdate) {
                    if ($isPgsql) {
                        $conflictCols = implode(", ", $conflictKeys);
                        // PG ON CONFLICT uses EXCLUDED.column to reference the new values
                        $excludedAr = array_map(static fn($k) => "$k=EXCLUDED.$k", array_keys($ar));
                        $sql .= " ON CONFLICT ($conflictCols) DO UPDATE SET " . implode(", ", $excludedAr);
                    } else {
                        $sql .= " ON DUPLICATE KEY UPDATE $mergedValues";
                    }
                } elseif ($isPgsql) {
                    $conflictCols = implode(", ", $conflictKeys);
                    $sql .= " ON CONFLICT ($conflictCols) DO NOTHING";
                }
                if ($isPgsql) {
                    $sql .= " RETURNING id";
                }
            } else {
                $where = implode(" AND ", array_map(static function ($v, $k) use ($db) {
                    return "$k = '" . $db->real_escape_string($v) . "'";
                }, $fieldWhere, array_keys($fieldWhere)));
                $sql = sprintf("UPDATE %s SET %s WHERE %s", $table, $mergedValues, $where);
            }

            $ret['sql'] = $sql;
            $r = $db->query($sql);

            if ($r) {
                $ret['affectedRows'] = $db->affectedRows();
                $ret['id'] = $db->insert_id();
                $ret['success'] = 1;
                return $ret;
            }
            // Formato storico: quello che restituisce error() dell'adapter, senza conversioni
            $exception = null;
            $publicError = $db->error();
        } catch (Exception $exception) {
            $publicError = $exception->getMessage();
        }

        // Log senza valori; il valore di ritorno resta quello storico (sql ed error inclusi)
        $e = $this->queryFailure($exception, $mode === UPSERT_MODE::INSERT ? 'INSERT' : 'UPDATE', $table, array_keys($ar), $sql ?? '', "DBSQL");
        if ($this->throwsOnFailure(true)) {
            $this->doomManaged();
            throw $e;
        }
        $ret['success'] = 0;
        $ret['error'] = $publicError;
        return $ret;
    }

    /**
     * Lista di valori per IN (...) nel where di upsert(UPSERT_MODE::UPDATE, ...)
     * (v9.3.0+): ['id' => Utils::in([3, 7, 9])] → WHERE id IN ('3', '7', '9').
     * Vale solo lì: select() usa ["operator" => "IN", "value" => [...]].
     */
    public static function in(array $values): WhereIn
    {
        return new WhereIn($values);
    }

    /**
     * Where di UPDATE non valido: errore senza query. Lancia dentro
     * transaction() o con DB_STRICT_WRITES, altrimenti success 0. Il messaggio
     * contiene solo nomi (tabella, colonne, chiave del where), mai valori.
     *
     * @param list<string> $columns colonne del SET
     */
    private function invalidWhere(string $table, array $columns, string $detail): array
    {
        $e = new DbQueryException('UPDATE', $table, $columns, detail: $detail);
        $this->Log->error($e->getMessage(), "DBSQL");
        if ($this->throwsOnFailure(true)) {
            $this->doomManaged();
            throw $e;
        }
        return ['success' => 0, 'error' => $e->getMessage(), 'sql' => '', 'affectedRows' => 0, 'id' => 0];
    }

    /** Valori al massimo per ogni IN (...) di upsert() UPDATE; oltre si va a blocchi. */
    private const UPDATE_IN_CHUNK = 1000;

    /**
     * UPDATE di upsert() con almeno un Utils::in() nel where: la lista diventa
     * IN (...), gli scalari restano "=" con lo stesso escaping.
     *
     * - Elementi: solo scalari non null (stesso escaping degli scalari del
     *   where), duplicati rimossi; altrimenti errore senza query.
     * - Lista vuota: nessuna riga da aggiornare, nessuna query, successo con
     *   affectedRows 0. Mai IN () né un UPDATE senza filtro.
     * - Più di UPDATE_IN_CHUNK valori: una query per blocco (con più liste, una
     *   per combinazione di blocchi), affectedRows sommati. I blocchi sono
     *   query separate: l'atomicità è quella di transaction(); fuori, su errore
     *   i blocchi precedenti restano scritti (failedChunk).
     *
     * @param list<string> $columns colonne del SET (solo per il log)
     */
    private function updateIn(string $table, array $columns, string $mergedValues, array $fieldWhere): array
    {
        $db = $this->dataBase;
        $ret = ['sql' => '', 'affectedRows' => 0, 'id' => 0, 'success' => 1];

        $conds = [];
        $lists = [];
        $empty = false;
        foreach ($fieldWhere as $k => $v) {
            if (!$v instanceof WhereIn) {
                $conds[$k] = "$k = '" . $db->real_escape_string($v) . "'";
                continue;
            }
            $quoted = [];
            foreach ($v->values as $item) {
                if ($item === null || !is_scalar($item)) {
                    return $this->invalidWhere($table, $columns, "where '$k': IN accepts only non-null scalar values");
                }
                $quoted["'" . $db->real_escape_string((string)$item) . "'"] = true;
            }
            $empty = $empty || $quoted === [];
            $lists[$k] = array_chunk(array_keys($quoted), self::UPDATE_IN_CHUNK);
        }
        if ($empty) {
            return $ret;
        }

        // Combinazioni dei blocchi: ogni riga corrisponde a una sola combinazione
        $blocks = [[]];
        foreach ($lists as $k => $chunks) {
            $next = [];
            foreach ($blocks as $block) {
                foreach ($chunks as $chunk) {
                    $next[] = $block + [$k => "$k IN (" . implode(', ', $chunk) . ")"];
                }
            }
            $blocks = $next;
        }

        $chunked = count($blocks) > 1;
        foreach ($blocks as $i => $block) {
            $where = [];
            foreach (array_keys($fieldWhere) as $k) {
                $where[] = $conds[$k] ?? $block[$k];
            }
            $sql = sprintf("UPDATE %s SET %s WHERE %s", $table, $mergedValues, implode(" AND ", $where));
            $ret['sql'] = $sql;

            $exception = null;
            $failed = false;
            try {
                if (!$db->query($sql)) {
                    $failed = true;
                    // Formato storico: quello che restituisce error() dell'adapter, senza conversioni
                    $publicError = $db->error();
                }
            } catch (Exception $exception) {
                $failed = true;
                $publicError = $exception->getMessage();
            }
            if ($failed) {
                $e = $this->queryFailure($exception, 'UPDATE', $table, $columns, $sql, "DBSQL", extra: $chunked ? ['chunk' => $i] : []);
                if ($this->throwsOnFailure(true)) {
                    $this->doomManaged();
                    throw $e;
                }
                $ret['success'] = 0;
                $ret['error'] = $publicError;
                if ($chunked) {
                    $ret['failedChunk'] = $i;
                }
                return $ret;
            }

            $ret['affectedRows'] += (int)$db->affectedRows();
            $ret['id'] = $db->insert_id();
        }

        return $ret;
    }

    /**
     * Literal SQL di un valore, con le conversioni di upsert(): 'now()' → now(),
     * bool → 1/0, null → NULL, array/object → JSON, altro → stringa escapata.
     *
     * @throws JsonException
     */
    private function sqlValue(mixed $value): string|int
    {
        $db = $this->dataBase;
        return match (true) {
            $value === 'now()' => "now()",
            $value === true => 1,
            $value === false => 0,
            $value === null => "NULL",
            is_array($value), is_object($value) => "'" . $db->real_escape_string(json_encode($value, JSON_THROW_ON_ERROR)) . "'",
            default => "'" . $db->real_escape_string($value) . "'",
        };
    }

    /**
     * INSERT di più righe con una query per blocco di $chunkSize righe, invece
     * di una query per riga. Stesse conversioni dei valori e stessa gestione
     * dei duplicati di upsert(): ON DUPLICATE KEY UPDATE su MySQL/MariaDB,
     * ON CONFLICT ($conflictKeys) DO UPDATE su PostgreSQL; con $noUpdate
     * INSERT semplice su MySQL, DO NOTHING su PostgreSQL.
     *
     * - Tutte le righe devono avere le stesse chiavi: una colonna mancante
     *   finirebbe a DEFAULT e, sul ramo update, sovrascriverebbe il valore esistente.
     * - I blocchi sono query separate: per l'atomicità avvolgere la chiamata in
     *   startTransaction()/commitTransaction(). Su errore si ferma al blocco
     *   fallito (failedChunk); quelli precedenti restano scritti.
     * - 'id' è l'id dell'ultima riga inserita, o null se non è determinabile:
     *   su MySQL solo con $noUpdate e senza colonna 'id' esplicita (LAST_INSERT_ID
     *   restituisce il primo id del blocco, l'ultimo si ricava dal passo
     *   auto_increment_increment); su PostgreSQL dall'ultima riga di RETURNING id.
     * - PostgreSQL: righe con le stesse $conflictKeys nella stessa chiamata
     *   vengono ridotte all'ultima (ON CONFLICT DO UPDATE non accetta due volte
     *   la stessa chiave nello stesso statement).
     *
     * @return array{success: int, affectedRows: int, id: int|null, chunks: int, error?: string, failedChunk?: int}
     */
    public function upsertMany(string $table, array $rows, bool $noUpdate = false, array $conflictKeys = ['id'], int $chunkSize = 500): array
    {
        $ret = ['success' => 1, 'affectedRows' => 0, 'id' => null, 'chunks' => 0];
        if ($rows === []) {
            return $ret;
        }

        $columns = $this->upsertManyColumns($rows, $chunkSize);
        if (is_string($columns)) {
            $e = new DbQueryException('UPSERT_MANY', $table, detail: $columns);
            $this->Log->error($e->getMessage(), "DBSQL");
            if ($this->throwsOnFailure(true)) {
                $this->doomManaged();
                throw $e;
            }
            return ['success' => 0, 'error' => $columns] + $ret;
        }

        $isPgsql = $this->isPgsql();
        if ($isPgsql && !$noUpdate) {
            $rows = $this->dedupeByConflictKeys($rows, $columns, $conflictKeys);
        }
        $mysql = $isPgsql ? null : $this->mysqlServer();
        $db = $this->dataBase;

        foreach (array_chunk($rows, $chunkSize) as $i => $chunk) {
            $sql = '';
            $exception = null;
            $failed = false;
            try {
                $sql = $this->buildUpsertManySql($table, $columns, $chunk, $noUpdate, $conflictKeys, $mysql['rowAlias'] ?? false);
                $r = $db->query($sql);
                if (!$r) {
                    $failed = true;
                    // Formato storico: quello che restituisce error() dell'adapter, senza conversioni
                    $publicError = $db->error();
                }
            } catch (Exception $exception) {
                $failed = true;
                $publicError = $exception->getMessage();
            }
            if ($failed) {
                $e = $this->queryFailure($exception, 'UPSERT_MANY', $table, $columns, $sql, "DBSQL", extra: ['chunk' => $i]);
                if ($this->throwsOnFailure(true)) {
                    $this->doomManaged();
                    throw $e;
                }
                return ['success' => 0, 'error' => $publicError, 'failedChunk' => $i] + $ret;
            }

            $affected = (int)$db->affectedRows();
            $ret['affectedRows'] += $affected;
            $ret['chunks']++;

            if ($isPgsql) {
                if ($affected > 0) {
                    $last = $db->insert_id();
                    while ($row = $db->fetchassoc($r)) {
                        $last = reset($row);
                    }
                    $ret['id'] = (int)$last;
                }
            } elseif ($noUpdate && !in_array('id', $columns, true) && (int)$db->insert_id() > 0) {
                $ret['id'] = (int)$db->insert_id() + ($affected - 1) * $mysql['increment'];
            } else {
                $ret['id'] = null;
            }
        }

        return $ret;
    }

    /**
     * Colonne comuni a tutte le righe di upsertMany(), o il messaggio d'errore.
     */
    private function upsertManyColumns(array $rows, int $chunkSize): array|string
    {
        if ($chunkSize < 1) {
            return 'chunkSize deve essere >= 1';
        }
        $first = reset($rows);
        if (!is_array($first) || $first === []) {
            return 'ogni riga deve essere un array associativo non vuoto';
        }
        $columns = array_keys($first);
        foreach ($columns as $c) {
            if (!is_string($c)) {
                return 'le chiavi delle righe devono essere nomi di colonna';
            }
        }
        $expected = $columns;
        sort($expected);
        foreach ($rows as $i => $row) {
            if (!is_array($row)) {
                return "la riga $i non è un array";
            }
            $keys = array_keys($row);
            sort($keys);
            if ($keys !== $expected) {
                return "la riga $i ha colonne diverse dalla prima: tutte le righe devono avere le stesse chiavi";
            }
        }
        return $columns;
    }

    /**
     * Tiene l'ultima riga per ogni combinazione di $conflictKeys. Le righe con
     * una chiave NULL non confliggono (NULL è sempre distinto) e restano tutte.
     */
    private function dedupeByConflictKeys(array $rows, array $columns, array $conflictKeys): array
    {
        if ($conflictKeys === [] || array_diff($conflictKeys, $columns) !== []) {
            return array_values($rows);
        }
        $unique = [];
        foreach (array_values($rows) as $i => $row) {
            $parts = [];
            foreach ($conflictKeys as $k) {
                if ($row[$k] === null) {
                    $unique["\0$i"] = $row;
                    continue 2;
                }
                $parts[] = is_scalar($row[$k]) ? (string)(is_bool($row[$k]) ? (int)$row[$k] : $row[$k]) : json_encode($row[$k]);
            }
            $unique[implode("\x1F", $parts)] = $row;
        }
        return array_values($unique);
    }

    /**
     * SQL di un blocco di upsertMany(). Su MySQL >= 8.0.19 il ramo update usa
     * il row alias (`AS og_new` ... `col = og_new.col`), perché VALUES(col) è
     * deprecato; MariaDB non supporta il row alias e lì VALUES(col) è corretto.
     */
    private function buildUpsertManySql(string $table, array $columns, array $rows, bool $noUpdate, array $conflictKeys, bool $mysqlRowAlias): string
    {
        $tuples = array_map(
            fn(array $row) => '(' . implode(', ', array_map(fn($c) => $this->sqlValue($row[$c]), $columns)) . ')',
            $rows
        );
        $sql = "INSERT INTO $table (" . implode(', ', $columns) . ") VALUES " . implode(', ', $tuples);

        if ($this->isPgsql()) {
            $sql .= " ON CONFLICT (" . implode(', ', $conflictKeys) . ")";
            $sql .= $noUpdate
                ? " DO NOTHING"
                : " DO UPDATE SET " . implode(', ', array_map(static fn($c) => "$c=EXCLUDED.$c", $columns));
            return $sql . " RETURNING id";
        }
        if ($noUpdate) {
            return $sql;
        }
        if ($mysqlRowAlias) {
            return $sql . " AS og_new ON DUPLICATE KEY UPDATE " . implode(', ', array_map(static fn($c) => "$c=og_new.$c", $columns));
        }
        return $sql . " ON DUPLICATE KEY UPDATE " . implode(', ', array_map(static fn($c) => "$c=VALUES($c)", $columns));
    }

    /**
     * Versione e passo auto_increment del server MySQL/MariaDB, letti una
     * volta per istanza. Se la lettura fallisce si ripiega su VALUES(col),
     * che funziona ovunque (su MySQL 8 è solo deprecato).
     *
     * @return array{rowAlias: bool, increment: int}
     */
    private function mysqlServer(): array
    {
        if ($this->mysqlServer === null) {
            $row = null;
            try {
                $r = $this->dataBase->query("SELECT VERSION() AS v, @@auto_increment_increment AS inc");
                $row = $r ? $this->dataBase->fetchassoc($r) : null;
            } catch (Exception) {
            }
            $version = (string)($row['v'] ?? '');
            $this->mysqlServer = [
                'rowAlias' => !str_contains(strtolower($version), 'mariadb')
                    && preg_match('/^(\d+\.\d+\.\d+)/', $version, $m) === 1
                    && version_compare($m[1], '8.0.19', '>='),
                'increment' => max(1, (int)($row['inc'] ?? 1)),
            ];
        }
        return $this->mysqlServer;
    }

    private function buildWhere($req): array
    {
        $db = $this->dataBase;
        $ar = array();
        foreach ($req as $key => $value) {
            if (isset($value)) {
                switch ($key) {
                    case 'where':
                        foreach ($value as $k => $v) {
                            if (!isset($ar[$key])) {
                                $ar[$key] = '';
                            }
                            if (isset($v['custom'])) {
                                $ar[$key] .= $v['custom'];
                                if (isset($v['operatorAfter']) || isset($value[$k + 1])) {
                                    if (isset($value[$k + 1], $v['operatorAfter'])) {
                                        $ar[$key] .= sprintf(" %s ", $v['operatorAfter']);
                                    } else if (isset($value[$k + 1]) && !isset($v['operatorAfter'])) {
                                        $ar[$key] .= " AND ";
                                    }
                                }
                                continue;
                            }
                            if (!isset($v['operator'])) {
                                $ar[$key] .= sprintf("%s='%s'", $v['field'], $db->real_escape_string($v['value']));
                            } elseif ($v['operator'] === 'IN') {
                                $inValues = array();
                                foreach ($v['value'] as $kIN => $vIN) {
                                    $inValues[] = "'" . $db->real_escape_string($vIN) . "'";
                                }
                                $ar[$key] .= sprintf("%s IN(%s)", $v['field'], implode(',', $inValues));
                            } elseif ($v['operator'] === 'BETWEEN')   {
                                $ar[$key] .= sprintf("%s BETWEEN '%s' AND '%s'", $v['field'], $db->real_escape_string($v['value'][0]), $db->real_escape_string($v['value'][1]));
                            } else {
                                $ar[$key] .= sprintf("%s %s %s '%s' %s", $v['before'] ?? "", $v['field'], $v['operator'], $db->real_escape_string($v['value']), $v['end'] ?? "");
                            }
                            if (isset($v['operatorAfter']) || isset($value[$k + 1])) {
                                if (isset($value[$k + 1], $v['operatorAfter'])) {
                                    $ar[$key] .= sprintf(" %s ", $v['operatorAfter']);
                                } else if (isset($value[$k + 1]) && !isset($v['operatorAfter'])) {
                                    $ar[$key] .= " AND ";
                                }
                            }
                        }
                        break;
                    case 'join':
                        if (!isset($ar[$key])) {
                            $ar[$key] = '';
                        }
                        foreach ($value as $v) {
                            $ar[$key] .= sprintf("LEFT JOIN %s ON %s ", $v[0], $v[1]);
                        }
                        break;
                    case 'rightJoin':
                        if (!isset($ar[$key])) {
                            $ar[$key] = '';
                        }
                        foreach ($value as $v) {
                            $ar[$key] .= sprintf("RIGHT JOIN %s ON %s ", $v[0], $v[1]);
                        }
                        break;
                    case 'innerJoin':
                        if (!isset($ar[$key])) {
                            $ar[$key] = '';
                        }
                        foreach ($value as $v) {
                            $ar[$key] .= sprintf("INNER JOIN %s ON %s ", $v[0], $v[1]);
                        }
                        break;
                    case 'limit':
                        if (!isset($ar[$key])) {
                            $ar[$key] = '';
                        }
                        if ($this->isPgsql()) {
                            $ar[$key] .= sprintf("%d OFFSET %d", $value[1], $value[0]);
                        } else {
                            $ar[$key] .= sprintf("%d, %d", $value[0], $value[1]);
                        }
                        break;

                    default:
                        if (is_array($value)) {
                            if (!isset($ar[$key])) {
                                $ar[$key] = '';
                            }
                            foreach ($value as $v) {
                                $ar[$key] .= $v .= ', ';
                            }
                            $ar[$key] = substr($ar[$key], 0, -2);
                        } else {
                            $ar[$key] = $value;
                        }
                        break;
                }
            } else {
                $ar[$key] = '';
            }
        }
        return $ar;
    }

    /**
     * @throws Exception
     */
    private function buildSql($req): array
    {
        $db = $this->dataBase;
        $ar = array();
        // I "fields" dei join vengono accumulati qui e appesi al select a fine
        // loop, così il risultato non dipende dall'ordine delle chiavi di $req
        $joinFields = [];
        foreach ($req as $key => $value) {
            if (isset($value)) {
                switch ($key) {
                    case 'select':
                        if (!is_array($value)) {
                            throw new RuntimeException("Select must be an array");
                        }
                        if (!isset($ar[$key])) {
                            $ar[$key] = '';
                        }
                        foreach ($value as $v) {
                            if (!str_contains($v, '.') && !str_contains($v, '(')) {
                                $ar[$key] .= "{$req['from']}.$v, ";
                            } else {
                                $ar[$key] .= "$v, ";
                            }
                        }
                        $ar[$key] = substr($ar[$key], 0, -2);
                        break;
                    case 'where':
                        if (!isset($ar[$key])) {
                            $ar[$key] = '';
                        }
                        foreach ($value as $k => $v) {
                            if (!empty($v["field"]) && !str_contains($v['field'], '.') && !str_contains($v['field'], '(')) {
                                $v['field'] = "{$req['from']}.$v[field]";
                            }

                            if (isset($v['custom'])) {
                                $ar[$key] .= $v['custom'];
                                if (isset($v['operatorAfter']) || isset($value[$k + 1])) {
                                    if (isset($value[$k + 1], $v['operatorAfter'])) {
                                        $ar[$key] .= sprintf(" %s ", $v['operatorAfter']);
                                    } else if (isset($value[$k + 1]) && !isset($v['operatorAfter'])) {
                                        $ar[$key] .= " AND ";
                                    }
                                }
                                continue;
                            }
                            if (!isset($v['operator'])) {
                                $ar[$key] .= sprintf("%s='%s'", $v['field'], $db->real_escape_string($v['value']));
                            } elseif ($v['operator'] === 'IN') {
                                $inValues = array();
                                foreach ($v['value'] as $kIN => $vIN) {
                                    $inValues[] = "'" . $db->real_escape_string($vIN) . "'";
                                }
                                $ar[$key] .= sprintf("%s IN(%s)", $v['field'], implode(',', $inValues));
                            } elseif ($v['operator'] === 'BETWEEN')   {
                                $ar[$key] .= sprintf("%s BETWEEN '%s' AND '%s'", $v['field'], $db->real_escape_string($v['value'][0]), $db->real_escape_string($v['value'][1]));
                            } else {
                                $ar[$key] .= sprintf("%s %s %s '%s' %s", $v['before'] ?? "", $v['field'], $v['operator'], $db->real_escape_string($v['value']), $v['end'] ?? "");
                            }
                            if (isset($v['operatorAfter']) || isset($value[$k + 1])) {
                                if (isset($value[$k + 1], $v['operatorAfter'])) {
                                    $ar[$key] .= sprintf(" %s ", $v['operatorAfter']);
                                } else if (isset($value[$k + 1]) && !isset($v['operatorAfter'])) {
                                    $ar[$key] .= " AND ";
                                }
                            }
                        }
                        break;
                    case 'join':
                    case 'leftJoin':
                    case 'rightJoin':
                    case 'innerJoin':
                        if (!isset($ar[$key])) {
                            $ar[$key] = '';
                        }
                        # Get join type
                        $joinType = match ($key) {
                            'join' => 'JOIN',
                            'leftJoin' => 'LEFT JOIN',
                            'rightJoin' => 'RIGHT JOIN',
                            'innerJoin' => 'INNER JOIN',
                        };
                        # Build join
                        foreach ($value as $v) {
                            $onArray = is_array($v['on']) ? $v['on'] : [$v['on']];
                            $fromField = $onArray[0];
                            $destinationField = $onArray[1] ?? 'id';
                            $table = $v['table'] . (isset($v['alias']) ? " " . $v['alias'] : "");
                            $alias = $v['alias'] ?? $v['table'];
                            // $req['from'], non $ar['from']: l'ordine delle chiavi in $req non è
                            // garantito (con le options v7 i join possono precedere "from")
                            $onClause = sprintf("%s=%s",
                                (!str_contains($fromField, ".") && !str_contains($fromField, "(")) ? "{$req['from']}.{$fromField}" : $fromField,
                                "{$alias}.$destinationField");
                            // on[2]: condizione aggiuntiva sulla clausola ON (es. "lang = 'en'")
                            if (!empty($onArray[2])) {
                                $onClause .= " AND " . (str_contains($onArray[2], '.') ? $onArray[2] : "{$alias}.{$onArray[2]}");
                            }
                            $ar[$key] .= sprintf("%s %s ON %s ", $joinType, $table, $onClause);
                            if (!empty($v['fields']))  {
                                foreach ($v['fields'] as $f) {
                                    $joinFields[] = "{$alias}.{$f}";
                                }
                            }
                        }
                        break;
                    case 'limit':
                        if (!isset($ar[$key])) {
                            $ar[$key] = '';
                        }
                        if ($this->isPgsql()) {
                            $ar[$key] .= sprintf("%d OFFSET %d", $value[1], $value[0]);
                        } else {
                            $ar[$key] .= sprintf("%d, %d", $value[0], $value[1]);
                        }
                        break;

                    default:
                        if (is_array($value)) {
                            if (!isset($ar[$key])) {
                                $ar[$key] = '';
                            }
                            foreach ($value as $v) {
                                $ar[$key] .= $v .= ', ';
                            }
                            $ar[$key] = substr($ar[$key], 0, -2);
                        } else {
                            $ar[$key] = $value;
                        }
                        break;
                }
            }
        }
        if (!empty($joinFields) && !empty($ar['select'])) {
            $ar['select'] .= ", " . implode(", ", $joinFields);
        }
        return $ar;
    }

    /**
     * dbSelect
     *
     * @param mixed $req SELECT, FROM, JOIN(Array), WHERE(Array), ORDER, LIMIT, OTHER
     *
     * Example: $ar = array(
     * "select" => ["uid", "status"],
     * "from" => "pso_utenti pu",
     * "join" => [
     * [
     * "pso_status ps",
     * " ps.id=pu.idstatus"
     * ]
     * ],
     * "where" => [
     * [
     * "field" => "email",
     * "operator" => "=",
     * "value" => "mattymatty95@gmail.com",
     * "operatorAfter" => "AND"
     * ]
     * ],
     * "order" => "uid",
     * "limit" => [0, 1]
     * );
     *
     * print_r(dbSelect($ar));
     *
     * @return array|boolean
     */

    public function dbSelect($req, $paging = array(), $sqlOnly = false)
    {
        $db = $this->dataBase;
        // Pass req only for relevant keys: where, join, rightJoin, innerJoin, limit... Needed to prevent broken queries
        $ar = $this->buildWhere(
            array_intersect_key(
                $req,
                array_flip([
                    'select',
                    'from',
                    'join',
                    'rightJoin',
                    'innerJoin',
                    'where',
                    'group',
                    'order',
                    'limit',
                    'other'
                ])
            )
        );

        if (sizeof($paging) > 0) {
            $ar = $this->buildPaging($ar, $paging);
        }

        $ctes = [];
        if (isset($req['cte'])) {
            foreach ($req['cte'] as $v) {
                $ctePaging = empty($v['paging']) ? [] : $v['paging'];
                $ctePaging['noTotal'] = true;
                $ctes[] = [
                    "name" => $v['name'],
                    "sql" => $this->dbSelect($v, $ctePaging, true),
                ];
            }
        }

        if (isset($req['select'])) {
            $sql = sprintf(
                "%s SELECT %s FROM %s %s %s %s %s %s %s %s %s",
                !empty($ctes) ? implode(", ", array_map(function ($v) {
                    return "WITH " . $v['name'] . " AS (" . $v['sql'] . ")";
                }, $ctes)) : "",
                $ar['select'],
                $ar['from'],
                isset($ar['join']) ? $ar['join'] : '',
                isset($ar['rightJoin']) ? $ar['rightJoin'] : '',
                isset($ar['innerJoin']) ? $ar['innerJoin'] : '',
                isset($ar['where']) ? "WHERE " . $ar['where'] : '',
                isset($ar['group']) ? "GROUP BY " . $ar['group'] : '',
                isset($ar['order']) ? "ORDER BY " . $ar['order'] : '',
                isset($ar['limit']) ? "LIMIT " . $ar['limit'] : '',
                isset($ar['other']) ? $ar['other'] : ''
            );
        } elseif (isset($req['delete'])) {
            if ($this->isPgsql() && !empty($ar['join'])) {
                // PostgreSQL: DELETE FROM table USING join_table WHERE ...
                $sql = sprintf(
                    "DELETE FROM %s USING %s %s %s",
                    $ar['from'],
                    // Extract table references from JOIN clauses (strip "LEFT JOIN" prefix)
                    preg_replace('/(?:LEFT|RIGHT|INNER)?\s*JOIN\s+/i', '', $ar['join'] ?? ''),
                    isset($ar['where']) ? "WHERE " . $ar['where'] : '',
                    isset($ar['other']) ? $ar['other'] : ''
                );
            } else {
                $sql = sprintf(
                    "DELETE %s FROM %s %s %s %s",
                    gettype($req['delete']) == 'string' ? $req['delete'] : '',
                    $ar['from'],
                    isset($ar['join']) ? $ar['join'] : '',
                    isset($ar['where']) ? "WHERE " . $ar['where'] : '',
                    isset($ar['other']) ? $ar['other'] : ''
                );
            }
        }

        if (isset($req['log']) && $req['log']) {
            $this->Log->log("Query: " . $sql, "DBSLC1");
        }

        if ($sqlOnly) {
            return $sql;
        }

        // For PG with paging/count, store the count SQL before executing the main query
        $needsCount = isset($req['count']) || count($paging) > 0;
        $countSql = '';
        if ($needsCount && $this->isPgsql() && isset($req['select'])) {
            $countSql = sprintf(
                "SELECT COUNT(*) as total FROM %s %s %s %s %s",
                $ar['from'],
                isset($ar['join']) ? $ar['join'] : '',
                isset($ar['rightJoin']) ? $ar['rightJoin'] : '',
                isset($ar['innerJoin']) ? $ar['innerJoin'] : '',
                isset($ar['where']) ? "WHERE " . $ar['where'] : ''
            );
        }

        $res = $db->query($sql);
        if ($res) {
            if (isset($req['delete'])) {
                return array("success" => true);
            }
            $ret = array(
                "data" => []
            );
            while ($rec = $db->fetchassoc()) {
                if (isset($req['decode'])) {
                    foreach ($req['decode'] as $value) {
                        if (!empty($rec[$value])) {
                            $rec[$value] = json_decode($rec[$value], true);
                        }
                    }
                }
                if (isset($req['map'])) {
                    $rec = $req['map']($rec);
                }
                if ($rec) {
                    $ret['data'][] = $rec;
                }
            }
            if ($needsCount) {
                if ($this->isPgsql()) {
                    $db->query($countSql);
                    $row = $db->fetchassoc();
                    $ret['total'] = (int)($row['total'] ?? 0);
                } else {
                    $db->query("SELECT FOUND_ROWS()");
                    $ret['total'] = (int)$db->fetcharray()[0];
                }
                $ret['count'] = count($ret['data']);
                $ret['rows'] = $ret['data'];
                unset($ret['data']);
            }
            $db->freeresult();
            return $ret;
        } else {
            $this->queryFailure(null, isset($req['delete']) ? 'DELETE' : 'SELECT', self::tableOf($req['from'] ?? ''), [], $sql, "DBSLC2", 'warning');
            $db->freeresult();
            return false;
        }
    }

    /**
     * @throws Exception
     */
    public function select($req, $paging = array(), $sqlOnly = false): array|string
    {
        $db = $this->dataBase;
        // Pass req only for relevant keys: where, join, rightJoin, innerJoin, limit... Needed to prevent broken queries
        $ar = $this->buildSql(
            array_intersect_key(
                $req,
                array_flip([
                    'select',
                    'from',
                    'join',
                    'leftJoin',
                    'rightJoin',
                    'innerJoin',
                    'where',
                    'group',
                    'order',
                    'limit',
                    'other'
                ])
            )
        );

        if (sizeof($paging) > 0) {
            $ar = $this->buildPagingV2($ar, $paging);
        }

        $ctes = [];
        if (isset($req['cte'])) {
            foreach ($req['cte'] as $v) {
                $ctePaging = empty($v['paging']) ? [] : $v['paging'];
                $ctePaging['noTotal'] = true;
                $ctes[] = [
                    "name" => $v['name'],
                    "sql" => $this->dbSelect($v, $ctePaging, true),
                ];
            }
        }

        $sql = "";
        if (isset($req['select'])) {
            $sql = sprintf(
                "%s SELECT %s %s FROM %s %s %s %s %s %s %s %s %s",
                !empty($ctes) ? implode(", ", array_map(static function ($v) {
                    return "WITH " . $v['name'] . " AS (" . $v['sql'] . ")";
                }, $ctes)) : "",
                !empty($req['distinct']) ? 'DISTINCT' : '',
                $ar['select'],
                $ar['from'],
                $ar['join'] ?? $ar['leftJoin'] ?? '',
                $ar['rightJoin'] ?? '',
                $ar['innerJoin'] ?? '',
                !empty($ar['where']) ? "WHERE " . $ar['where'] : '',
                !empty($ar['group']) ? "GROUP BY " . $ar['group'] : '',
                !empty($ar['order']) ? "ORDER BY " . $ar['order'] : '',
                !empty($ar['limit']) ? "LIMIT " . $ar['limit'] : '',
                $ar['other'] ?? ''
            );
        } elseif (isset($req['delete'])) {
            $joinClause = $ar['join'] ?? $ar['leftJoin'] ?? '';
            if (!empty($joinClause) && $this->isPgsql()) {
                $sql = sprintf(
                    "DELETE FROM %s USING %s %s %s",
                    $ar['from'],
                    preg_replace('/(?:LEFT|RIGHT|INNER)?\s*JOIN\s+/i', '', $joinClause),
                    !empty($ar['where']) ? "WHERE " . $ar['where'] : '',
                    $ar['other'] ?? ''
                );
            } else {
                $sql = sprintf(
                    "DELETE %s FROM %s %s %s %s",
                    is_string($req['delete']) ? $req['delete'] : '',
                    $ar['from'],
                    $joinClause,
                    !empty($ar['where']) ? "WHERE " . $ar['where'] : '',
                    $ar['other'] ?? ''
                );
            }
        }

        if (isset($req['log']) && $req['log']) {
            $this->Log->log("Query: " . $sql, "DBSLC1");
        }

        if ($sqlOnly) {
            return $sql;
        }

        // For PG with paging/count, prepare the count SQL
        $needsCount = isset($req['count']) || count($paging) > 0;
        $countSql = '';
        if ($needsCount && isset($req['select']) && $this->isPgsql()) {
            $countSql = sprintf(
                "SELECT COUNT(*) as total FROM %s %s %s %s %s %s",
                $ar['from'],
                $ar['join'] ?? $ar['leftJoin'] ?? '',
                $ar['rightJoin'] ?? '',
                $ar['innerJoin'] ?? '',
                !empty($ar['where']) ? "WHERE " . $ar['where'] : '',
                !empty($ar['group']) ? "GROUP BY " . $ar['group'] : ''
            );
        }

        $operation = isset($req['delete']) ? 'DELETE' : 'SELECT';
        try {
            $queryResult = $db->query($sql);
        } catch (Exception $e) {
            // Fuori da transaction() l'eccezione del driver risale come sempre
            if (!$this->inManagedTransaction()) {
                throw $e;
            }
            $this->doomManaged();
            throw $this->queryFailure($e, $operation, self::tableOf($req['from'] ?? ''), [], $sql, "DBSLC2");
        }
        if ($queryResult) {
            if (isset($req['delete'])) {
                return [
                    "success" => true
                ];
            }

            $ret = [
                "data" => []
            ];
            // First take all records using explicit result handle
            $records = [];
            while ($rec = $db->fetchassoc($queryResult)) {
                $records[] = $rec;
            }
            $db->freeresult($queryResult);
            // Then process them. -> This allows us to have nested queries
            foreach ($records as $rec)    {
                if (isset($req['decode'])) {
                    foreach ($req['decode'] as $value) {
                        if (!empty($rec[$value])) {
                            try {
                                $rec[$value] = json_decode($rec[$value], true, 512, JSON_THROW_ON_ERROR);
                            } catch (JsonException $e) {
                                // JSON malformato in colonna marcata 'decode': errore di dato
                                // non recuperabile → RuntimeException (unchecked), così i chiamanti
                                // di select() non ereditano una checked JsonException.
                                throw new RuntimeException("select(): decode del campo '$value' fallito: " . $e->getMessage(), 0, $e);
                            }
                        }
                    }
                }
                if (isset($req['map'])) {
                    $rec = $req['map']($rec);
                }
                if ($rec) {
                    $ret['data'][] = $rec;
                }
            }
            if ($needsCount) {
                if ($this->isPgsql()) {
                    $db->query($countSql);
                    $row = $db->fetchassoc();
                    $ret['total'] = (int)($row['total'] ?? 0);
                } else {
                    $db->query("SELECT FOUND_ROWS()");
                    $ret['total'] = (int)$db->fetcharray()[0];
                }
                $ret['count'] = count($ret['data']);
                $ret['rows'] = $ret['data'];
                unset($ret['data']);
            }
            $ret['success'] = true;
            return $ret;
        }

        // Formato storico: quello che restituisce error() dell'adapter, senza conversioni
        $dbError = $db->error();
        $e = $this->queryFailure(null, $operation, self::tableOf($req['from'] ?? ''), [], $sql, "DBSLC2");
        if ($this->throwsOnFailure(false)) {
            $this->doomManaged();
            throw $e;
        }
        $db->freeresult();
        return [
            "success" => false,
            "error" => $dbError
        ];
    }

    /**
     * Builds a safe ORDER BY clause from user-supplied paging params (srt/o),
     * preventing SQL injection via the ORDER BY clause.
     *
     * - Direction ($o) is normalized to 'ASC'/'DESC' (case-insensitive); any
     *   other value defaults to 'DESC'.
     * - Field ($srt) is validated against a safe identifier pattern
     *   (column or table.column / alias.column). If it doesn't match, the
     *   user-derived ORDER BY is dropped and a warning is logged.
     * - When valid and missing a table prefix, it's auto-prefixed with $from.
     *
     * @return string|null The ORDER BY value, or null if the field is unsafe.
     */
    private function buildSafeOrderBy(string $srt, string $o, string $from, bool $autoPrefix): ?string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $srt)) {
            $this->Log->warning(
                "Tentativo di ordinamento con campo non valido (possibile SQL injection): " . $srt,
                "PAGING_SRT_INVALID",
                ["srt" => $srt, "o" => $o]
            );
            return null;
        }

        $direction = strtoupper(trim($o)) === 'ASC' ? 'ASC' : 'DESC';

        if ($autoPrefix && !str_contains($srt, '.')) {
            $srt = "$from.$srt";
        }

        return "$srt $direction";
    }

    private function buildPaging($ar, $paging)
    {
        $likeOp = $this->isPgsql() ? 'ILIKE' : 'like';

        // Foreach filterable fields, add to where with and condition and =
        if (!empty($paging['filterableFields']))    {
            $filterWhere = array();
            foreach ($paging['filterableFields'] as $v) {
                if (isset($paging[$v])) {
                    $filterWhere[] = sprintf("$v = '%s'", $this->dataBase->real_escape_string($paging[$v]));
                }
            }
            if (!empty($filterWhere)) {
                $stringFilter = implode(" AND ", $filterWhere);
                if (isset($ar['where'])) {
                    $ar['where'] .= " AND ($stringFilter)";
                } else {
                    $ar['where'] = "($stringFilter)";
                }
            }
        }
        if (isset($paging['s'], $paging['searchableFields']) && strlen($paging['s']) > 1) {
            $searchWhere = array();
            foreach ($paging['searchableFields'] as $v) {
                $searchWhere[] = sprintf("$v $likeOp '%%%s%%'", $this->dataBase->real_escape_string($paging['s']));
            }
            $stringSearch = implode(" OR ", $searchWhere);
            if (isset($ar['where'])) {
                $ar['where'] .= " AND ($stringSearch)";
            } else {
                $ar['where'] = "($stringSearch)";
            }
        }
        if (isset($paging['srt'], $paging['o'])) {
            $order = $this->buildSafeOrderBy((string) $paging['srt'], (string) $paging['o'], $ar['from'] ?? '', false);
            if ($order !== null) {
                $ar["order"] = $order;
            }
        }
        if (isset($paging['p'], $paging['c'])) {
            $count = $paging['c'] !== "" ? ($paging['c']) : 20;
            $start = $paging['p'] !== "" ? ($paging['p'] - 1) * $count : 0;
            if ($this->isPgsql()) {
                $ar["limit"] = "$count OFFSET $start";
            } else {
                $ar["limit"] = "$start, $count";
            }
        }
        if (empty($paging['noTotal']) && !$this->isPgsql()) {
            $ar["select"] = "SQL_CALC_FOUND_ROWS " . $ar["select"];
        }
        return $ar;
    }

    private function buildPagingV2($ar, $paging)
    {
        $likeOp = $this->isPgsql() ? 'ILIKE' : 'like';

        // Foreach filterable fields, add to where with and condition and =
        if (!empty($paging['filterableFields']))    {
            $filterWhere = array();
            foreach ($paging['filterableFields'] as $v) {
                $vv = !str_contains($v, '.') ? "{$ar['from']}.$v" : $v;

                if (isset($paging[$v])) {
                    $filterWhere[] = sprintf("$vv = '%s'", $this->dataBase->real_escape_string($paging[$v]));
                }
            }
            if (!empty($filterWhere)) {
                $stringFilter = implode(" AND ", $filterWhere);
                if (isset($ar['where'])) {
                    $ar['where'] .= " AND ($stringFilter)";
                } else {
                    $ar['where'] = "($stringFilter)";
                }
            }
        }
        if (isset($paging['s'], $paging['searchableFields']) && strlen($paging['s']) > 1) {
            $searchWhere = array();
            foreach ($paging['searchableFields'] as $k => $v) {
                $v = !str_contains($v, '.') ? "{$ar['from']}.$v" : $v;
                $searchWhere[] = sprintf("$v $likeOp '%%%s%%'", $this->dataBase->real_escape_string($paging['s']));
            }
            $stringSearch = implode(" OR ", $searchWhere);
            if (isset($ar['where'])) {
                $ar['where'] .= " AND ($stringSearch)";
            } else {
                $ar['where'] = "($stringSearch)";
            }
        }
        if (isset($paging['srt'], $paging['o'])) {
            $order = $this->buildSafeOrderBy((string) $paging['srt'], (string) $paging['o'], $ar['from'] ?? '', true);
            if ($order !== null) {
                $ar["order"] = $order;
            }
        }
        if (isset($paging['p'], $paging['c'])) {
            $count = $paging['c'] !== "" ? ($paging['c']) : 20;
            $start = $paging['p'] !== "" ? ($paging['p'] - 1) * $count : 0;
            if ($this->isPgsql()) {
                $ar["limit"] = "$count OFFSET $start";
            } else {
                $ar["limit"] = "$start, $count";
            }
        }
        if (empty($paging['noTotal']) && !$this->isPgsql()) {
            $ar["select"] = "SQL_CALC_FOUND_ROWS " . $ar["select"];
        }
        return $ar;
    }

    /**
     * @deprecated Use comboList() instead.
     */
    public function _combo_list(array $req, $where = "", $log = false): false|array
    {
        if (!isset($req['table'])) {
            return false;
        }
        return $this->fetchCombo($req);
    }

    /**
     * Fetch combo list data for dropdowns.
     *
     * Single mode:
     *   comboList(["table" => "types", "text" => "name"])
     *   Returns: [["id" => 1, "text" => "..."], ...]
     *
     * Batch mode:
     *   comboList([
     *       "types_list" => ["table" => "types", "text" => "name"],
     *       "zones_list" => ["table" => "zones", "text" => "zone_name", "where" => "idstatus=1"],
     *   ])
     *   Returns: ["types_list" => [...], "zones_list" => [...]]
     *
     * Config keys: table (required), value (default: "id"), text (default: "text"),
     *              other_field, order (default: "text ASC"), where, log.
     */
    public function comboList(array $req): array
    {
        if (isset($req['table'])) {
            return $this->fetchCombo($req);
        }

        $result = [];
        foreach ($req as $key => $config) {
            $result[$key] = $this->fetchCombo($config);
        }
        return $result;
    }

    private function fetchCombo(array $req): array
    {
        $value = $req['value'] ?? "id";
        $text = $req['text'] ?? "text";
        $otherField = isset($req['other_field']) ? ", " . $req['other_field'] : "";
        $order = $req['order'] ?? "text ASC";
        $whereClause = !empty($req['where']) ? " WHERE " . $req['where'] : "";

        $sql = sprintf(
            "SELECT %s as id, %s as text%s FROM %s%s ORDER BY %s",
            $value,
            $text,
            $otherField,
            $req['table'],
            $whereClause,
            $order
        );

        if (!empty($req['log'])) {
            $this->Log->log('Query: ' . $sql, "CL");
        }

        $db = $this->dataBase;
        $db->query($sql);
        $ar = [];
        while ($rec = $db->fetchassoc()) {
            $ar[] = $rec;
        }
        return $ar;
    }

    public function resizeAndSaveImage($imagePath, $newImagePath, $newWidth): void
    {
        // Ottieni l'estensione del file originale
        $extension = pathinfo($imagePath, PATHINFO_EXTENSION);

        // Carica l'immagine
        if ($extension === 'jpg' || $extension === 'jpeg') {
            $image = imagecreatefromjpeg($imagePath);
        } elseif ($extension === 'png') {
            $image = imagecreatefrompng($imagePath);

            // Imposta il colore trasparente e abilita l'alpha blending
            imagealphablending($image, true);
            imagesavealpha($image, true);
        } else {
            die('Formato immagine non supportato. Utilizza un file JPG o PNG.');
        }

        // Ottieni le dimensioni attuali dell'immagine
        $width = imagesx($image);
        $height = imagesy($image);

        // Calcola l'altezza proporzionale
        $newHeight = ($height / $width) * $newWidth;

        // Crea una nuova immagine con le nuove dimensioni, considerando la trasparenza per PNG
        $newImage = imagecreatetruecolor($newWidth, $newHeight);

        if ($extension === 'png') {
            // Imposta il colore trasparente per il nuovo PNG
            $transparent = imagecolorallocatealpha($newImage, 0, 0, 0, 127);
            imagefill($newImage, 0, 0, $transparent);
            imagesavealpha($newImage, true);
        }

        // Ridimensiona l'immagine originale alle nuove dimensioni
        imagecopyresampled($newImage, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        // Salva l'immagine ridimensionata nel formato corretto
        if ($extension === 'jpg' || $extension === 'jpeg') {
            imagejpeg($newImage, $newImagePath);
        } elseif ($extension === 'png') {
            imagepng($newImage, $newImagePath);
        }

        // Pulisci la memoria
        imagedestroy($image);
        imagedestroy($newImage);
    }


    /**
     * Messaggio di un'eccezione adatto ai log: per le eccezioni dei driver DB
     * (mysqli_sql_exception, PDOException) i valori vengono tolti; le
     * DbQueryException sono già pulite.
     */
    private static function loggableExceptionMessage(Throwable $e): string
    {
        if ($e instanceof DbQueryException) {
            return $e->getMessage();
        }
        if (DbQueryException::isDriverException($e)) {
            return DbQueryException::fromThrowable($e)->getMessage();
        }
        return $e->getMessage();
    }

    /**
     * @param $app
     * @param string $errorMessage
     * @return void
     * @throws Exception
     * Function to handle errors in Slim
     * IMPORTANT: Remember to add $app->addRoutingMiddleware(); after $app = AppFactory::create();
     */
    public static function slimErrorHandler($app, string $errorMessage = "Si è verificato un errore."): void
    {
        /*** ERROR HANDLER */

        // Define Custom Error Handler
        $customErrorHandler = function (
            $request,
            $exception,
            $displayErrorDetails,
            $logErrors,
            $logErrorDetails,
            $logger = null
        ) use ($app, $errorMessage) {
            if ($exception instanceof HttpNotFoundException || $exception instanceof HttpMethodNotAllowedException) {
                $response = $app->getResponseFactory()->createResponse();
                $response->getBody()->write(file_get_contents(__DIR__ . "/404/1.html"));
                return $response
                    ->withStatus(404)
                    ->withHeader('Content-Type', 'text/html');
            }

            $logData = [
                // Non "id": è un campo riservato GELF e Graylog rifiuterebbe il messaggio.
                "errorId" => uniqid('', false),
                // Le eccezioni dei driver DB hanno valori nel messaggio (Duplicate
                // entry 'mario@...', near '...', Key (email)=(...)): ripulito.
                "message" => self::loggableExceptionMessage($exception),
                "file" => $exception->getFile(),
                "line" => $exception->getLine(),
                "RequestURI" => $request->getUri()->getPath(),
                "RequestMethod" => $request->getMethod(),
                // Mai il body grezzo: password, token di reset e segreti finivano
                // in chiaro nei log. Body decodificato e oscurato (o solo i metadati
                // se non decodificabile), query oscurata, header in allowlist.
                "RequestParams" => Redactor::requestBody($request),
                "QueryParams" => Redactor::redact($request->getQueryParams()),
                "RequestHeaders" => Redactor::requestHeaders($request),
            ];
            $debugRequested = !empty($request->getQueryParams()['debug']);

            try {
                $Logger = Logger::getInstance();
                $Logger->error("Exception " . $logData['errorId'] . " Message: " . $logData['message'], "SLIM_ERROR", $logData, $exception);
            } catch (Exception $e) {
                Notify::notify("Error in logging: " . $e->getMessage());
                error_log("Error in logging: " . $e->getMessage());
                // Fallback: direct Sentry capture if Logger itself fails
                try {
                    if (!empty(getenv("SENTRY_DSN"))) {
                        \Sentry\captureException($exception);
                    }
                } catch (\Throwable $sentryError) {
                    error_log("Sentry fallback failed: " . $sentryError->getMessage());
                }
            }

            error_log(json_encode($logData, JSON_THROW_ON_ERROR), 0);

            $response = $app->getResponseFactory()->createResponse();
            // ?debug=1: il messaggio dell'eccezione può contenere query SQL, path e
            // altri dettagli interni. Serve il flag esplicito E non essere in
            // produzione (doppia cintura: il flag distingue gli ambienti
            // non-produzione tra loro, mai riapre la produzione).
            $debugAllowed = Env::flag('ERROR_DETAILS_ENABLED') && !Env::isProduction();
            if ($debugAllowed && $debugRequested) {
                $response->getBody()->write($exception->getMessage());
            } else {
                $response->getBody()->write($errorMessage);
            }

            return $response->withStatus(500);
        };

        // Add Error Handling Middleware
        $errorMiddleware = $app->addErrorMiddleware(true, true, true);
        $errorMiddleware->setDefaultErrorHandler($customErrorHandler);

        /** FINE ERROR HANDLER */
    }

    /**
     * Generate a Swagger page with configurable parameters
     *
     * @param string $jsonEndpoint The endpoint where the Swagger JSON file is served
     * @param string $title Optional title for the Swagger UI
     * @return string HTML content for the Swagger UI
     */
    public static function getSwaggerPage(string $jsonEndpoint, string $title = 'API Documentation'): string
    {
        // Stesso gate di serveOpenApi(): in produzione la UI è chiusa salvo DOCS_ENABLED.
        // La firma resta `string` per retrocompatibilità, quindi a gate chiuso si
        // restituisce la pagina 404 della libreria (nessun riferimento alla spec).
        // Per rispondere anche con lo status 404 corretto usare serveSwaggerPage().
        if (!self::docsEnabled()) {
            return file_get_contents(__DIR__ . "/404/1.html") ?: '';
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="it">
<head>
    <title>{$title}</title>
    <link rel="stylesheet" type="text/css" href="https://cdnjs.cloudflare.com/ajax/libs/swagger-ui/5.18.2/swagger-ui.css" />
    <style>
    html {
        box-sizing: border-box;
        overflow: -moz-scrollbars-vertical;
        overflow-y: scroll;
    }
    
    *,
    *:before,
    *:after {
        box-sizing: inherit;
    }
    
    body {
        margin: 0;
        background: #fafafa;
    }
</style>
</head>
<body>
    <div id="swagger-ui"></div>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/swagger-ui/5.18.2/swagger-ui-bundle.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/swagger-ui/5.18.2/swagger-ui-standalone-preset.js"></script>
    <script>
        window.onload = function() {
            const ui = SwaggerUIBundle({
                url: '{$jsonEndpoint}',
                dom_id: '#swagger-ui',
                deepLinking: true,
                presets: [
                    SwaggerUIBundle.presets.apis,
                    SwaggerUIStandalonePreset
                ],
                plugins: [
                    SwaggerUIBundle.plugins.DownloadUrl
                ],
                layout: 'StandaloneLayout',
            });
        };
    </script>
</body>
</html>
HTML;
    }

    /**
     * Generate the OpenAPI spec by scanning the given sources.
     *
     * Wraps swagger-php's Generator so projects have a single, stable entry point.
     * In swagger-php v6 the static `Generator::scan()` was removed in favour of the
     * instance method `generate()`: this helper keeps that detail inside the library.
     *
     * @param iterable $sources Files/directories to scan (string paths, \SplFileInfo or a Symfony Finder)
     * @param bool      $validate Whether to validate the resulting spec
     * @return \OpenApi\Annotations\OpenApi|null
     */
    public static function generateOpenApi(iterable $sources, bool $validate = true): ?\OpenApi\Annotations\OpenApi
    {
        return (new \OpenApi\Generator())->generate($sources, null, $validate);
    }

    /**
     * Gate delle superfici di documentazione (spec OpenAPI + Swagger UI).
     *
     * ATTENZIONE, semantica DIVERSA da ERROR_DETAILS_ENABLED/LOGS_UI_ENABLED:
     * quelli sono `flag && !isProduction()` (il flag non riapre mai la produzione),
     * qui il default è invertito — fuori produzione i docs sono APERTI, in
     * produzione servono il flag esplicito `DOCS_ENABLED=true`. La spec è
     * documentazione d'API, non disclosure di interni: chiuderla in produzione è
     * la scelta di default, riaprirla su una API pubblica è legittimo.
     */
    public static function docsEnabled(): bool
    {
        return !Env::isProduction() || Env::flag('DOCS_ENABLED');
    }

    /**
     * 404 JSON uniforme per tutte le superfici docs: non distingue "gate chiuso"
     * da "spec non buildata", così non rivela nulla sul deploy.
     */
    private static function docsDisabledResponse(\Psr\Http\Message\ResponseInterface $response): \Psr\Http\Message\ResponseInterface
    {
        $response->getBody()->write(json_encode(["error" => "docs_disabled"], JSON_THROW_ON_ERROR));

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus(404);
    }

    /**
     * Serve la spec OpenAPI in modo sicuro ed economico.
     *
     * Rigenerare la spec ad ogni GET con `OpenApi\Generator` costa secondi di CPU
     * e centinaia di KB per richiesta: su un endpoint pubblico è un DoS gratuito.
     * Qui la spec si serve dal file statico prodotto a build-time
     * (`vendor/bin/og-openapi-build`, vedi buildOpenApi()); la generazione live
     * resta solo in locale, dove `src` è montato e il file statico non esiste.
     *
     * Ordine di risoluzione:
     *  1. gate chiuso (produzione senza `DOCS_ENABLED`) → 404 `{"error":"docs_disabled"}`
     *  2. `$staticPath` leggibile → file servito in streaming, `Cache-Control: public, max-age=3600`
     *  3. `Env::isLocal()` e `$scanDirs` non vuoto → generazione live, `Cache-Control: no-store`
     *  4. altrimenti → 404 `{"error":"docs_disabled"}`
     *
     * @param \Psr\Http\Message\ResponseInterface $response Response su cui scrivere
     * @param string                              $staticPath Path della spec generata a build-time
     * @param array                               $scanDirs Sorgenti da scansionare per la generazione live (solo local)
     */
    public static function serveOpenApi(
        \Psr\Http\Message\ResponseInterface $response,
        string $staticPath,
        array $scanDirs = []
    ): \Psr\Http\Message\ResponseInterface {
        if (!self::docsEnabled()) {
            return self::docsDisabledResponse($response);
        }

        if (is_file($staticPath) && is_readable($staticPath)) {
            $handle = fopen($staticPath, 'rb');
            if ($handle !== false) {
                $response = $response->withBody(new \Slim\Psr7\Stream($handle));
                $size = filesize($staticPath);
                if ($size !== false) {
                    $response = $response->withHeader('Content-Length', (string) $size);
                }

                return $response
                    ->withHeader('Content-Type', 'application/json')
                    ->withHeader('Cache-Control', 'public, max-age=3600');
            }
        }

        // Solo in locale: in dev `src` è montato e la spec statica non c'è.
        if (Env::isLocal() && $scanDirs !== []) {
            $spec = self::generateOpenApi($scanDirs);
            if ($spec !== null) {
                $response->getBody()->write($spec->toJson());

                return $response
                    ->withHeader('Content-Type', 'application/json')
                    ->withHeader('Cache-Control', 'no-store');
            }
        }

        return self::docsDisabledResponse($response);
    }

    /**
     * Serve la Swagger UI applicando il gate docs (404 JSON quando chiuso).
     * Preferire questa a getSwaggerPage(), che non può impostare lo status.
     */
    public static function serveSwaggerPage(
        \Psr\Http\Message\ResponseInterface $response,
        string $jsonEndpoint,
        string $title = 'API Documentation'
    ): \Psr\Http\Message\ResponseInterface {
        if (!self::docsEnabled()) {
            return self::docsDisabledResponse($response);
        }

        $response->getBody()->write(self::getSwaggerPage($jsonEndpoint, $title));

        return $response->withHeader('Content-Type', 'text/html');
    }

    /**
     * Genera la spec OpenAPI e la scrive su file. Da chiamare a build-time
     * (Dockerfile) via `vendor/bin/og-openapi-build <scanDirs...> <out>`, così a
     * runtime serveOpenApi() serve solo un file statico.
     *
     * @param array  $dirs Sorgenti da scansionare
     * @param string $out  Path del file JSON da scrivere (la directory viene creata se manca)
     * @return int Byte scritti
     * @throws RuntimeException se la generazione o la scrittura falliscono
     */
    public static function buildOpenApi(array $dirs, string $out): int
    {
        $spec = self::generateOpenApi($dirs);
        if ($spec === null) {
            throw new RuntimeException("OpenAPI generation produced no spec for: " . implode(', ', $dirs));
        }

        $dir = dirname($out);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create output directory: " . $dir);
        }

        $bytes = file_put_contents($out, $spec->toJson());
        if ($bytes === false) {
            throw new RuntimeException("Cannot write OpenAPI spec to: " . $out);
        }

        return $bytes;
    }

    /**
     * Prevent the instance from being cloned
     */
    private function __clone() {}

    /**
     * Prevent from being unserialized
     * @throws Exception
     */
    public function __wakeup()
    {
        throw new RuntimeException("Cannot unserialize a singleton.");
    }
}
