<?php

namespace ottimis\phplibs;

use mysqli;
use mysqli_result;
use ottimis\phplibs\Interfaces\DatabaseInterface;
use ottimis\phplibs\Interfaces\TransactionAwareInterface;
use ottimis\phplibs\schemas\TX_FAILURE;
use ottimis\phplibs\Traits\SessionTimezone;
use ottimis\phplibs\Traits\TransactionState;
use RuntimeException;

class dataBase implements DatabaseInterface, TransactionAwareInterface
{
    use SessionTimezone;
    use TransactionState;

    private static array $instances = [];
    protected string $host = '';
    protected string $user = '';
    protected string $password = '';
    protected string $database = '';
    protected int $port = 3306;
    protected bool $persistent = false;
    protected mysqli|null $conn = NULL;
    protected mysqli_result|bool $result;
    /** @var \WeakMap<mysqli_result, NativeTypes|false>|null tipi nativi per result (DB_NATIVE_TYPES) */
    private ?\WeakMap $ntResults = null;


    public function __construct($dbname = "default")
    {
        if ($dbname === "") {
            $dbname = "default";
        }
        $this->host = ($dbname === "default" ? getenv('DB_HOST') : getenv('DB_HOST_' . $dbname));
        $this->user = ($dbname === "default" ? getenv('DB_USER') : getenv('DB_USER_' . $dbname));
        $this->password = ($dbname === "default" ? getenv('DB_PASSWORD') : getenv('DB_PASSWORD_' . $dbname));
        $this->database = ($dbname === "default" ? getenv('DB_NAME') : getenv('DB_NAME_' . $dbname));
        $portValue = $dbname === "default"
            ? (getenv('DB_PORT') !== false ? getenv('DB_PORT') : 3306)
            : (getenv('DB_PORT_' . $dbname) !== false ? getenv('DB_PORT_' . $dbname) : 3306);
        $this->port = (int) $portValue;

        try {
            $this->conn = mysqli_connect($this->host, $this->user, $this->password, $this->database, $this->port);
        } catch (\mysqli_sql_exception $e) {
            error_log("Database connection failed ($dbname): " . $e->getMessage());
            throw new RuntimeException("Database connection failed");
        }
        if (!$this->conn) {
            error_log("Database connection failed ($dbname): " . mysqli_connect_error());
            throw new RuntimeException("Database connection failed");
        }
        // Charset esplicito: l'escaping di real_escape_string dipende dal charset
        // della connessione; senza set_charset si usa il default del server.
        $this->conn->set_charset(getenv('DB_CHARSET') ?: 'utf8mb4');
        if (getenv("SQL_MODE_LEGACY") === "true") {
            $this->query("SET sql_mode = '';");
        } elseif (getenv("SQL_MODE") !== false) {
            $this->query("SET sql_mode = '" . getenv("SQL_MODE") . "';");
        }
        $this->applySessionTimezone($dbname);
    }

    /**
     * MySQL: i nomi IANA funzionano solo se il server ha le tz tables caricate,
     * l'offset fisso ('+02:00') sempre. Vedi SessionTimezone.
     */
    protected function timezoneSql(string $tz): string
    {
        return "SET time_zone = '" . $tz . "'";
    }

    /**
     * Factory: returns MySQL or PostgreSQL adapter based on DB_DRIVER env var.
     *
     * @param string $dbname
     * @return DatabaseInterface
     */
    public static function getInstance(string $dbname = "default"): DatabaseInterface
    {
        if (empty(self::$instances[$dbname])) {
            $driver = $dbname === "default"
                ? (getenv('DB_DRIVER') ?: 'mysql')
                : (getenv('DB_DRIVER_' . $dbname) ?: (getenv('DB_DRIVER') ?: 'mysql'));

            if ($driver === 'pgsql') {
                self::$instances[$dbname] = new dataBasePgsql($dbname);
            } else {
                self::$instances[$dbname] = new self($dbname);
            }
        }

        return self::$instances[$dbname];
    }

    /**
     * Create new instance based on DB_DRIVER env var.
     *
     * @param string $dbname
     * @return DatabaseInterface
     */
    public static function createNew(string $dbname = "default"): DatabaseInterface
    {
        $driver = $dbname === "default"
            ? (getenv('DB_DRIVER') ?: 'mysql')
            : (getenv('DB_DRIVER_' . $dbname) ?: (getenv('DB_DRIVER') ?: 'mysql'));

        if ($driver === 'pgsql') {
            return new dataBasePgsql($dbname);
        }
        return new self($dbname);
    }


    /**
     * Close db connection and return mysqli_close() result
     *
     * @return bool
     */
    public function close(): bool
    {
        return (mysqli_close($this->conn));
    }

    /**
     * String description of the last error and return mysqli_error() result
     *
     * @return string
     */
    public function error(): string
    {
        return (mysqli_error($this->conn));
    }

    /*
     * Diagnostica per Traits\TransactionState, letta direttamente dal driver
     * (non da error(), che una sottoclasse può ridefinire).
     */
    private function txDriverErrorMessage(): string
    {
        return mysqli_error($this->conn);
    }

    /** @return array{0: string, 1: string} */
    private function txDriverErrorCodes(): array
    {
        $errno = mysqli_errno($this->conn);
        return $errno ? [(string)$errno, (string)mysqli_sqlstate($this->conn)] : ['', ''];
    }

    /*
     * startTransaction() / commitTransaction() / rollbackTransaction() vengono
     * da Traits\TransactionState: fuori da Utils::transaction() fanno quello che
     * hanno sempre fatto; dentro, si uniscono alla transazione gestita.
     */

    private function txRealBegin(): void
    {
        mysqli_begin_transaction($this->conn);
    }

    private function txRealCommit(): bool
    {
        return mysqli_commit($this->conn);
    }

    private function txRealRollback(): void
    {
        mysqli_rollback($this->conn);
    }

    /**
     * Effetto di un errore sulla transazione, dai soli codici (nessuna query:
     * cancellerebbe la diagnostica dello statement fallito).
     *  - deadlock (1213, SQLSTATE 40001): InnoDB annulla sempre l'intera transazione;
     *  - connessione persa/chiusa (classe 08, 2006, 2013, 2055, 4031, 1927): la
     *    sessione e la sua transazione non esistono più;
     *  - lock wait timeout (1205): annulla tutto solo con innodb_rollback_on_timeout
     *    e solo per i lock di riga (un timeout sui metadata lock lascia la
     *    transazione aperta) → incerto;
     *  - tutto il resto: annullato solo lo statement.
     */
    private function txClassifyFailure(string $driverCode, string $sqlState): TX_FAILURE
    {
        if ($driverCode === '1213' || $sqlState === '40001' || str_starts_with($sqlState, '08')
            || in_array($driverCode, ['1927', '2006', '2013', '2055', '4031'], true)) {
            return TX_FAILURE::TRANSACTION_ENDED;
        }
        if ($driverCode === '1205') {
            return TX_FAILURE::UNCERTAIN;
        }
        return TX_FAILURE::STATEMENT;
    }

    /**
     * Performs a query on the database and return mysqli_query() result
     *
     * Passa da runStatement(): dentro Utils::transaction() un errore lancia
     * DbQueryException e condanna la transazione; fuori, esito invariato.
     *
     * @param string $sql
     * @return mysqli_result|bool
     */
    public function query(string $sql): mysqli_result|bool
    {
        try {
            return $this->result = $this->runStatement($sql, fn() => mysqli_query($this->conn, $sql));
        } catch (\Throwable $e) {
            $this->result = false;
            throw $e;
        }
    }

    /**
     * Performs a multi query on the database and return mysqli_multi_query() result
     *
     * Passa da runStatement() come query(). Dentro Utils::transaction() legge
     * tutti i risultati e controlla OGNI statement (mysqli segnala nel valore
     * di ritorno solo l'errore del primo): uno statement fallito lancia e
     * condanna la transazione. Fuori da transaction() comportamento invariato.
     *
     * @param string $sql
     * @return bool
     */
    public function multi_query(string $sql): mysqli_result|bool
    {
        return $this->runStatement($sql, function () use ($sql) {
            $ok = mysqli_multi_query($this->conn, $sql);
            if ($ok === false || !$this->txIsManaged()) {
                return $ok;
            }
            do {
                $r = mysqli_store_result($this->conn);
                if ($r instanceof mysqli_result) {
                    mysqli_free_result($r);
                }
            } while (mysqli_more_results($this->conn) && mysqli_next_result($this->conn));
            // con mysqli_report spento next_result() restituisce false senza eccezione
            return mysqli_errno($this->conn) === 0;
        });
    }

    /**
     * Gets the number of affected rows in a previous MySQL operation
     *
     * @return string|int
     */
    public function affectedRows(): int|string
    {
        return (mysqli_affected_rows($this->conn));
    }

    /**
     * Gets the number of rows in the result set.
     * Pass $result for safe nested queries, otherwise uses the last query result.
     *
     * @param mysqli_result|null $result
     * @return string|int
     */
    public function numrows(mixed $result = null): int|string
    {
        $r = $result ?? $this->result;
        return (mysqli_num_rows($r));
    }

    /**
     * Fetch the next row as an object.
     * Pass $result for safe nested queries, otherwise uses the last query result.
     *
     * @param mysqli_result|null $result
     * @return object|null|false
     */
    public function fetchobject(mixed $result = null): object|false|null
    {
        $r = $result ?? $this->result;
        return $this->ntRow($r, mysqli_fetch_object($r));
    }

    /**
     * Fetch the next row as an associative + numeric array.
     * Pass $result for safe nested queries, otherwise uses the last query result.
     *
     * @param mysqli_result|null $result
     * @return array|null|false
     */
    public function fetcharray(mixed $result = null): false|array|null
    {
        $r = $result ?? $this->result;
        return $this->ntRow($r, mysqli_fetch_array($r), true);
    }

    /**
     * Fetch the next row as an associative array.
     * Pass $result for safe nested queries, otherwise uses the last query result.
     *
     * @param mysqli_result|null $result
     * @return string[]|null|false
     */
    public function fetchassoc(mixed $result = null): array|false|null
    {
        $r = $result ?? $this->result;
        return $this->ntRow($r, mysqli_fetch_assoc($r));
    }

    /**
     * DB_NATIVE_TYPES: valori con il tipo della colonna del risultato. La mappa
     * dei tipi si calcola alla prima fetch di ogni result e resta legata a quel
     * result (vale anche con il result passato esplicitamente). Flag spento:
     * riga invariata.
     */
    private function ntRow(mixed $r, mixed $row, bool $both = false): mixed
    {
        if (!$row || !($r instanceof mysqli_result)) {
            return $row;
        }
        $this->ntResults ??= new \WeakMap();
        if (!isset($this->ntResults[$r])) {
            $this->ntResults[$r] = NativeTypes::enabled()
                ? NativeTypes::forMysql(array_map(
                    static fn(object $f) => ['name' => $f->name, 'type' => $f->type],
                    mysqli_fetch_fields($r)
                ))
                : false;
        }
        $types = $this->ntResults[$r];
        return $types === false ? $row : $types->castRow($row, $both);
    }

    /**
     * Frees the memory associated with a result.
     * Pass $result for safe nested queries, otherwise frees the last query result.
     *
     * @param mysqli_result|null $result
     * @return void
     */
    public function freeresult(mixed $result = null): void
    {
        $r = $result ?? $this->result;
        if (!empty($r) && $r instanceof mysqli_result) {
            $r->free();
        }
    }

    /**
     * Escapes special characters in a string for use in an SQL statement
     *
     * @param string $param
     * @return string
     */
    public function real_escape_string(string $param): string
    {
        return mysqli_real_escape_string($this->conn, $param);
    }

    /**
     * Returns the value generated for an AUTO_INCREMENT column by the last query
     *
     * @return int|string
     */
    public function insert_id(): int|string
    {
        return mysqli_insert_id($this->conn);
    }

    public function getDriver(): string
    {
        return 'mysql';
    }

    /**
     * Prevent the instance from being cloned
     */
    private function __clone() {}

    /**
     * Prevent from being unserialized
     * @throws RuntimeException
     */
    public function __wakeup()
    {
        throw new RuntimeException("Cannot unserialize a singleton.");
    }
}