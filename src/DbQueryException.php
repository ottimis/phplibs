<?php

namespace ottimis\phplibs;

use RuntimeException;
use Throwable;

/**
 * Query fallita, lanciata dentro Utils::transaction() (e, con DB_STRICT_WRITES,
 * da upsert()/upsertMany() anche fuori).
 *
 * Il messaggio contiene operazione, tabella, nomi delle colonne e codice del
 * driver, MAI i valori: finisce in Sentry e nei log. Per lo stesso motivo non
 * concatena l'eccezione originale del driver (`previous`): il suo messaggio
 * contiene i valori (`Duplicate entry 'mario@example.com' ...`) e Sentry invia
 * anche le eccezioni concatenate.
 */
class DbQueryException extends RuntimeException
{


    /**
     * @param list<string> $columns
     */
    public function __construct(
        private readonly string $operation,
        private readonly string $table = '',
        private readonly array $columns = [],
        private readonly string $driverCode = '',
        private readonly string $sqlState = '',
        private readonly string $driverMessage = '',
    ) {
        parent::__construct(self::buildMessage($operation, $table, $columns, $driverCode, $sqlState, $driverMessage));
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

    /** Messaggio del driver già ripulito dai valori. */
    public function getDriverMessage(): string
    {
        return $this->driverMessage;
    }

    /**
     * Da un'eccezione del driver (mysqli_sql_exception, PDOException, ...).
     * Se $operation/$table sono vuoti vengono dedotti da $sql con describe()
     * (solo dall'inizio della query, mai da dove possono stare valori).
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
                $e->driverMessage,
            );
        }

        [$code, $state] = self::codesOf($e);
        [$op, $tbl] = self::describe($sql);

        return new self(
            $operation !== '' ? $operation : $op,
            $table !== '' ? $table : $tbl,
            $columns,
            $code,
            $state,
            self::sanitize($e->getMessage(), $state, $code),
        );
    }

    /**
     * Da un errore riportato senza eccezione (query() che restituisce false,
     * es. con mysqli_report(MYSQLI_REPORT_OFF)).
     *
     * @param list<string> $columns
     */
    public static function fromError(string $rawMessage, string $driverCode = '', string $sqlState = '', string $operation = '', string $table = '', array $columns = [], string $sql = ''): self
    {
        [$op, $tbl] = self::describe($sql);

        return new self(
            $operation !== '' ? $operation : $op,
            $table !== '' ? $table : $tbl,
            $columns,
            $driverCode,
            $sqlState,
            self::sanitize($rawMessage, $sqlState, $driverCode),
        );
    }

    /**
     * Descrizione SENZA valori di un messaggio d'errore del driver.
     *
     * Allow-list, non pulizia: il testo del driver non viene mai copiato. Se il
     * messaggio corrisponde per intero a un modello noto (MySQL/MariaDB,
     * PostgreSQL) si restituisce un testo fisso con i soli identificatori
     * (chiave, colonna, vincolo, tabella) estratti da posizioni che precedono i
     * valori o che il server scrive per ultime; altrimenti la descrizione dello
     * SQLSTATE. Un valore nel messaggio non può quindi finire nell'output,
     * qualunque cosa contenga (apici, a capo, testo che imita il formato).
     *
     * $sqlState/$driverCode servono solo al fallback; se mancano lo SQLSTATE
     * si legge dal prefisso PDO `SQLSTATE[xxxxx]`.
     */
    public static function sanitize(string $message, string $sqlState = '', string $driverCode = ''): string
    {
        $text = $message;
        // Prefisso PDO: "SQLSTATE[23505]: Unique violation: 7 ERROR:  testo"
        //               "SQLSTATE[23000]: Integrity constraint violation: 1062 testo"
        if (preg_match('/^SQLSTATE\[(\w{5})\]: [^:\n]{1,80}: (\d+) /', $text, $m)) {
            $sqlState = $sqlState !== '' ? $sqlState : $m[1];
            $text = substr($text, strlen($m[0]));
        }
        if (preg_match('/^\s*(?:ERROR|FATAL):\s+/', $text, $m)) {
            // PostgreSQL: il messaggio primario è la prima riga; DETAIL/LINE seguono
            $first = strtok(substr($text, strlen($m[0])), "\n");
            $described = self::matchTemplates(self::PG_TEMPLATES, $first === false ? '' : rtrim($first));
        } else {
            $described = self::matchTemplates(self::MYSQL_TEMPLATES, $text);
        }

        return $described ?? self::sqlStateText($sqlState);
    }

    /** Identificatore SQL semplice (niente spazi, apici, punteggiatura). */
    private const string ID = '[A-Za-z_$][\w$]{0,63}';
    /** Identificatore eventualmente qualificato (schema.tabella, tabella.indice). */
    private const string QID = '[A-Za-z_$][\w$]{0,63}(?:\.[\w$]{1,64}){0,2}';

    /**
     * MySQL/MariaDB: messaggio intero, ancorato. Dove c'è un valore ('.*') il
     * gruppo catturato viene DOPO ed è l'ultimo testo scritto dal server: il
     * match greedy prende l'ultima occorrenza, cioè quella reale.
     * Formato: regex => testo con %1, %2 per i gruppi.
     */
    private const array MYSQL_TEMPLATES = [
        "/^Duplicate entry '.*' for key '(" . self::QID . ")'$/s" => "duplicate entry for key '%1'",
        "/^Column '(" . self::ID . ")' cannot be null$/" => "column '%1' cannot be null",
        "/^Unknown column '(" . self::QID . ")' in '[\w ]{1,32}'$/" => "unknown column '%1'",
        "/^Table '(" . self::QID . ")' doesn't exist$/" => "table '%1' doesn't exist",
        "/^Data too long for column '(" . self::ID . ")' at row \d+$/" => "data too long for column '%1'",
        "/^Out of range value for column '(" . self::ID . ")' at row \d+$/" => "out of range value for column '%1'",
        "/^Incorrect \w{1,20} value: '.*' for column (?:'|(?:`[\w$]{1,64}`\.){0,2}`)(" . self::ID . ")['`] at row \d+$/s" => "incorrect value for column '%1'",
        "/^Field '(" . self::ID . ")' doesn't have a default value$/" => "field '%1' doesn't have a default value",
        "/^Cannot add or update a child row: a foreign key constraint fails \(`[\w$]{1,64}`\.`[\w$]{1,64}`, CONSTRAINT `(" . self::ID . ")`/" => "foreign key constraint '%1' fails (child row)",
        "/^Cannot delete or update a parent row: a foreign key constraint fails \(`[\w$]{1,64}`\.`[\w$]{1,64}`, CONSTRAINT `(" . self::ID . ")`/" => "foreign key constraint '%1' fails (parent row)",
        "/^Check constraint '(" . self::ID . ")' is violated\.?$/" => "check constraint '%1' violated",
        "/^Deadlock found when trying to get lock/" => "deadlock found, transaction rolled back by the server",
        "/^Lock wait timeout exceeded/" => "lock wait timeout exceeded",
        "/^You have an error in your SQL syntax/" => "SQL syntax error",
        "/^MySQL server has gone away$/" => "server has gone away",
        "/^Lost connection to (?:MySQL )?server/" => "lost connection to server",
    ];

    /**
     * PostgreSQL: prima riga del messaggio. Ancorati per intero quando la riga
     * non contiene valori; dove la riga contiene un valore si cattura solo ciò
     * che lo precede e il testo restituito è fisso.
     */
    private const array PG_TEMPLATES = [
        '/^duplicate key value violates unique constraint "(' . self::QID . ')"$/' => "duplicate key violates unique constraint '%1'",
        '/^null value in column "(' . self::ID . ')" of relation "(' . self::QID . ')" violates not-null constraint$/' => "null value in column '%1' of '%2' violates not-null constraint",
        '/^null value in column "(' . self::ID . ')" violates not-null constraint$/' => "null value in column '%1' violates not-null constraint",
        '/^insert or update on table "(' . self::QID . ')" violates foreign key constraint "(' . self::QID . ')"$/' => "insert or update on '%1' violates foreign key constraint '%2'",
        '/^update or delete on table "(' . self::QID . ')" violates foreign key constraint "(' . self::QID . ')" on table "(' . self::QID . ')"$/' => "update or delete on '%1' violates foreign key constraint '%2' on '%3'",
        '/^new row for relation "(' . self::QID . ')" violates check constraint "(' . self::QID . ')"$/' => "new row for '%1' violates check constraint '%2'",
        '/^column "(' . self::ID . ')" of relation "(' . self::QID . ')" does not exist$/' => "column '%1' of '%2' does not exist",
        '/^column "(' . self::QID . ')" does not exist$/' => "column '%1' does not exist",
        '/^relation "(' . self::QID . ')" does not exist$/' => "relation '%1' does not exist",
        '/^value too long for type ([a-z ]{1,40}\(\d{1,6}\))$/' => 'value too long for type %1',
        '/^invalid input syntax for type ([a-z ]{1,40}):/' => 'invalid input syntax for type %1',
        '/^invalid input value for enum (' . self::QID . '):/' => "invalid input value for enum '%1'",
        '/^value ".*" is out of range for type ([a-z ]{1,40})$/' => 'value out of range for type %1',
        '/^numeric field overflow$/' => 'numeric field overflow',
        '/^division by zero$/' => 'division by zero',
        '/^syntax error at or near /' => 'syntax error',
        '/^syntax error at end of input$/' => 'syntax error at end of input',
        '/^deadlock detected$/' => 'deadlock detected, transaction rolled back by the server',
        '/^could not serialize access due to (concurrent update|concurrent delete|read\/write dependencies among transactions)$/' => 'could not serialize access due to %1',
        '/^current transaction is aborted, commands ignored until end of transaction block$/' => 'current transaction is aborted',
        '/^canceling statement due to (statement timeout|lock timeout|user request)$/' => 'canceling statement due to %1',
    ];

    /** Descrizioni SQLSTATE (prima il codice esatto, poi la classe). */
    private const array SQLSTATE_TEXT = [
        '23505' => 'unique violation', '23502' => 'not-null violation', '23503' => 'foreign key violation',
        '23514' => 'check violation', '40001' => 'serialization failure', '40P01' => 'deadlock detected',
        '42S02' => 'table not found', '42S22' => 'column not found', '42601' => 'syntax error',
        '42703' => 'undefined column', '42P01' => 'undefined table', '22001' => 'string data right truncation',
        '22P02' => 'invalid text representation', '22003' => 'numeric value out of range',
        '22007' => 'invalid datetime format', '25P02' => 'transaction aborted',
        '08' => 'connection exception', '0A' => 'feature not supported', '21' => 'cardinality violation',
        '22' => 'data exception', '23' => 'integrity constraint violation', '25' => 'invalid transaction state',
        '28' => 'invalid authorization', '3D' => 'invalid catalog name', '3F' => 'invalid schema name',
        '40' => 'transaction rollback', '42' => 'syntax error or access rule violation',
        '53' => 'insufficient resources', '54' => 'program limit exceeded',
        '55' => 'object not in prerequisite state', '57' => 'operator intervention',
        '58' => 'system error', 'HY' => 'general error', 'XX' => 'internal error',
    ];

    private static function matchTemplates(array $templates, string $text): ?string
    {
        foreach ($templates as $regex => $format) {
            if (preg_match($regex, $text, $m)) {
                $out = $format;
                for ($i = count($m) - 1; $i >= 1; $i--) {
                    $out = str_replace('%' . $i, $m[$i], $out);
                }
                return $out;
            }
        }
        return null;
    }

    private static function sqlStateText(string $sqlState): string
    {
        return self::SQLSTATE_TEXT[$sqlState]
            ?? self::SQLSTATE_TEXT[substr($sqlState, 0, 2)]
            ?? 'database error';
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

    /** Prime parole ammesse come operazione: qualsiasi altra diventa QUERY. */
    private const array VERBS = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'MERGE', 'CREATE', 'ALTER',
        'DROP', 'TRUNCATE', 'CALL', 'SET', 'LOCK', 'UNLOCK', 'GRANT', 'REVOKE', 'SHOW', 'EXPLAIN', 'BEGIN',
        'START', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'RELEASE', 'COPY', 'VACUUM', 'ANALYZE', 'DO'];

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

    /**
     * @return array{0: string, 1: string} [codice driver, SQLSTATE]
     */
    private static function codesOf(Throwable $e): array
    {
        if ($e instanceof \mysqli_sql_exception) {
            $state = (string)$e->getSqlState();
            return [(string)$e->getCode(), $state === '00000' ? '' : $state];
        }
        if ($e instanceof \PDOException) {
            $info = $e->errorInfo ?? null;
            if (is_array($info)) {
                return [(string)($info[1] ?? ''), (string)($info[0] ?? '')];
            }
            return ['', is_string($e->getCode()) ? $e->getCode() : (string)$e->getCode()];
        }
        return [$e->getCode() ? (string)$e->getCode() : '', ''];
    }

    /** @param list<string> $columns */
    private static function buildMessage(string $operation, string $table, array $columns, string $driverCode, string $sqlState, string $driverMessage): string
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
        if ($driverMessage !== '') {
            $msg .= ($codes !== '' ? ' ' : ': ') . $driverMessage;
        }

        return $msg;
    }
}
