<?php

namespace ottimis\phplibs;

use RuntimeException;
use Throwable;

/**
 * Query fallita, lanciata dentro Utils::transaction() (e, con DB_STRICT_WRITES,
 * da upsert()/upsertMany() anche fuori).
 *
 * Il messaggio è costruito SOLO da metadati affidabili: operazione, tabella e
 * colonne (dal chiamante, o dall'inizio della query), SQLSTATE e codice del
 * driver, e una descrizione presa da tabelle fisse indicizzate da quei codici.
 * Il testo dell'errore del driver non viene mai letto né copiato: contiene i
 * valori (`Duplicate entry 'mario@example.com'`, `Key (email)=(...)`) e
 * nessuna analisi del testo libero è affidabile (a capo, apici, testo che
 * imita il formato). Per lo stesso motivo nessuna `previous`: Sentry invia
 * anche le eccezioni concatenate.
 */
class DbQueryException extends RuntimeException
{
    /** Errno MySQL/MariaDB → descrizione fissa. */
    private const array MYSQL_ERRNO_TEXT = [
        1048 => 'column cannot be null',
        1054 => 'unknown column',
        1062 => 'duplicate entry',
        1064 => 'SQL syntax error',
        1146 => 'table does not exist',
        1205 => 'lock wait timeout exceeded',
        1213 => 'deadlock found, transaction rolled back by the server',
        1264 => 'out of range value',
        1292 => 'incorrect value',
        1364 => 'field has no default value',
        1366 => 'incorrect value',
        1406 => 'data too long for column',
        1451 => 'foreign key constraint fails (parent row)',
        1452 => 'foreign key constraint fails (child row)',
        1690 => 'value out of range',
        1927 => 'connection was killed',
        2006 => 'server has gone away',
        2013 => 'lost connection to server',
        3819 => 'check constraint violated',
        4025 => 'check constraint violated',
        4031 => 'disconnected by the server (inactivity)',
    ];

    /** SQLSTATE → descrizione fissa (prima il codice esatto, poi la classe). */
    private const array SQLSTATE_TEXT = [
        '23505' => 'unique violation', '23502' => 'not-null violation', '23503' => 'foreign key violation',
        '23514' => 'check violation', '40001' => 'serialization failure', '40P01' => 'deadlock detected',
        '42S02' => 'table not found', '42S22' => 'column not found', '42601' => 'syntax error',
        '42703' => 'undefined column', '42P01' => 'undefined table', '22001' => 'string data right truncation',
        '22P02' => 'invalid text representation', '22003' => 'numeric value out of range',
        '22007' => 'invalid datetime format', '22012' => 'division by zero', '25P02' => 'transaction aborted',
        '57014' => 'query canceled', '57P01' => 'server shutdown',
        '08' => 'connection exception', '0A' => 'feature not supported', '21' => 'cardinality violation',
        '22' => 'data exception', '23' => 'integrity constraint violation', '25' => 'invalid transaction state',
        '28' => 'invalid authorization', '3D' => 'invalid catalog name', '3F' => 'invalid schema name',
        '40' => 'transaction rollback', '42' => 'syntax error or access rule violation',
        '53' => 'insufficient resources', '54' => 'program limit exceeded',
        '55' => 'object not in prerequisite state', '57' => 'operator intervention',
        '58' => 'system error', 'HY' => 'general error', 'XX' => 'internal error',
    ];

    /** Prime parole ammesse come operazione: qualsiasi altra diventa QUERY. */
    private const array VERBS = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'MERGE', 'CREATE', 'ALTER',
        'DROP', 'TRUNCATE', 'CALL', 'SET', 'LOCK', 'UNLOCK', 'GRANT', 'REVOKE', 'SHOW', 'EXPLAIN', 'BEGIN',
        'START', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'RELEASE', 'COPY', 'VACUUM', 'ANALYZE', 'DO'];

    private readonly string $description;

    /**
     * @param list<string> $columns nomi di colonna dal codice dell'applicazione
     * @param string $detail testo scritto dalla libreria (mai dal driver); vuoto = descrizione dai codici
     */
    public function __construct(
        private readonly string $operation,
        private readonly string $table = '',
        private readonly array $columns = [],
        private readonly string $driverCode = '',
        private readonly string $sqlState = '',
        string $detail = '',
    ) {
        $this->description = $detail !== '' ? $detail : self::describeError($sqlState, $driverCode);
        parent::__construct(self::buildMessage($operation, $table, $columns, $driverCode, $sqlState, $this->description));
    }

    public function getOperation(): string
    {
        return $this->operation;
    }

    public function getTable(): string
    {
        return $this->table;
    }

    /** @return list<string> */
    public function getColumns(): array
    {
        return $this->columns;
    }

    public function getDriverCode(): string
    {
        return $this->driverCode;
    }

    public function getSqlState(): string
    {
        return $this->sqlState;
    }

    /** Descrizione fissa dell'errore (dai codici) o testo della libreria. */
    public function getDescription(): string
    {
        return $this->description;
    }

    /**
     * Da un'eccezione del driver (mysqli_sql_exception, PDOException, ...): se
     * ne leggono solo i codici. Se $operation/$table sono vuoti vengono dedotti
     * da $sql con describe(). Una DbQueryException viene arricchita.
     *
     * @param list<string> $columns
     */
    public static function fromThrowable(Throwable $e, string $operation = '', string $table = '', array $columns = [], string $sql = ''): self
    {
        if ($e instanceof self) {
            return new self(
                $operation !== '' ? $operation : $e->operation,
                $table !== '' ? $table : $e->table,
                $columns !== [] ? $columns : $e->columns,
                $e->driverCode,
                $e->sqlState,
                $e->description,
            );
        }

        [$code, $state] = self::codesOf($e);

        return self::fromCodes($code, $state, $operation, $table, $columns, $sql);
    }

    /**
     * Da codici già noti (es. errore riportato con false invece che con
     * un'eccezione, mysqli_report spento).
     *
     * @param list<string> $columns
     */
    public static function fromCodes(string $driverCode, string $sqlState, string $operation = '', string $table = '', array $columns = [], string $sql = ''): self
    {
        [$op, $tbl] = self::describe($sql);

        return new self(
            $operation !== '' ? $operation : $op,
            $table !== '' ? $table : $tbl,
            $columns,
            $driverCode,
            $sqlState,
        );
    }

    /**
     * Descrizione fissa di un errore dai soli codici: errno MySQL/MariaDB,
     * poi SQLSTATE esatto, poi classe SQLSTATE, poi "database error".
     */
    public static function describeError(string $sqlState, string $driverCode): string
    {
        if (ctype_digit($driverCode) && isset(self::MYSQL_ERRNO_TEXT[(int)$driverCode])) {
            return self::MYSQL_ERRNO_TEXT[(int)$driverCode];
        }

        return self::SQLSTATE_TEXT[$sqlState]
            ?? self::SQLSTATE_TEXT[substr($sqlState, 0, 2)]
            ?? 'database error';
    }

    /**
     * [codice driver, SQLSTATE] di un'eccezione del driver.
     *
     * @return array{0: string, 1: string}
     */
    public static function codesOf(Throwable $e): array
    {
        if ($e instanceof self) {
            return [$e->driverCode, $e->sqlState];
        }
        if ($e instanceof \mysqli_sql_exception) {
            $state = (string)$e->getSqlState();
            return [(string)$e->getCode(), $state === '00000' ? '' : $state];
        }
        if ($e instanceof \PDOException) {
            if (is_array($e->errorInfo ?? null)) {
                return [(string)($e->errorInfo[1] ?? ''), (string)($e->errorInfo[0] ?? '')];
            }
            return self::codesFromMessage($e->getMessage());
        }
        return [$e->getCode() ? (string)$e->getCode() : '', ''];
    }

    /**
     * Codici dal prefisso che PDO antepone al messaggio
     * ("SQLSTATE[23505]: Unique violation: 7 ..."), quando l'eccezione non è
     * disponibile (es. evento Sentry). Si legge solo il prefisso ancorato,
     * scritto da PDO prima di qualsiasi valore, e solo cifre/lettere: il
     * risultato serve unicamente come chiave delle tabelle fisse.
     *
     * @return array{0: string, 1: string}
     */
    public static function codesFromMessage(string $message): array
    {
        if (preg_match('/^SQLSTATE\[([0-9A-Z]{5})\]: [^:\n]{1,80}: (\d{1,6}) /', $message, $m)) {
            return [$m[2], $m[1]];
        }
        if (preg_match('/^SQLSTATE\[([0-9A-Z]{5})\]/', $message, $m)) {
            return ['', $m[1]];
        }
        return ['', ''];
    }

    /**
     * True per le eccezioni che vengono da un driver DB (e quindi possono avere
     * valori nel messaggio).
     */
    public static function isDriverException(Throwable $e): bool
    {
        return $e instanceof \mysqli_sql_exception
            || $e instanceof \PDOException
            || $e instanceof self;
    }

    /**
     * Operazione e tabella di una query, senza valori.
     *
     * Si guarda solo l'inizio della query, dove la grammatica SQL non ammette
     * letterali: la prima parola (in allow-list, altrimenti QUERY) e, per
     * INSERT/REPLACE/UPDATE/DELETE, l'identificatore che segue la parola chiave
     * iniziale. Per SELECT e il resto la tabella resta '' (il FROM può stare
     * dopo espressioni e letterali): la indica il chiamante che la conosce.
     *
     * @return array{0: string, 1: string}
     */
    public static function describe(string $sql): array
    {
        $sql = ltrim($sql);
        $op = preg_match('/^([A-Za-z]+)\b/', $sql, $m) ? strtoupper($m[1]) : '';
        if ($op === 'WITH') {
            return ['SELECT', ''];
        }
        if (!in_array($op, self::VERBS, true)) {
            return ['QUERY', ''];
        }
        // Solo caratteri da identificatore, eventualmente quotati parte per parte
        $part = '[`"]?[A-Za-z_$][\w$]{0,63}[`"]?';
        $name = '(' . $part . '(?:\.' . $part . ')?)(?=[\s(;]|$)';
        $pattern = match ($op) {
            'INSERT', 'REPLACE' => '/^\w+\s+(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*INTO\s+' . $name . '/i',
            'UPDATE' => '/^UPDATE\s+(?:(?:LOW_PRIORITY|IGNORE|ONLY)\s+)*' . $name . '/i',
            'DELETE' => '/^DELETE\s+(?:(?:LOW_PRIORITY|QUICK|IGNORE)\s+)*FROM\s+(?:ONLY\s+)?' . $name . '/i',
            default => null,
        };
        $table = $pattern !== null && preg_match($pattern, $sql, $t) ? str_replace(['`', '"'], '', $t[1]) : '';

        return [$op, $table];
    }

    /** @param list<string> $columns */
    private static function buildMessage(string $operation, string $table, array $columns, string $driverCode, string $sqlState, string $description): string
    {
        $msg = $operation !== '' ? $operation : 'QUERY';
        if ($table !== '') {
            $msg .= ' on ' . $table;
        }
        if ($columns !== []) {
            $msg .= ' (' . implode(', ', $columns) . ')';
        }
        $msg .= ' failed';
        $codes = implode('/', array_filter([$sqlState, $driverCode], static fn($v) => $v !== ''));
        if ($codes !== '') {
            $msg .= ': [' . $codes . ']';
        }
        if ($description !== '') {
            $msg .= ($codes !== '' ? ' ' : ': ') . $description;
        }

        return $msg;
    }
}
