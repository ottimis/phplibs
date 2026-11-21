<?php

namespace ottimis\phplibs;

use mysqli;
use mysqli_result;
use ottimis\phplibs\Interfaces\DatabaseInterface;
use ottimis\phplibs\Traits\SessionTimezone;
use RuntimeException;

class dataBase implements DatabaseInterface
{
    use SessionTimezone;

    private static array $instances = [];
    protected string $host = '';
    protected string $user = '';
    protected string $password = '';
    protected string $database = '';
    protected int $port = 3306;
    protected bool $persistent = false;
    protected mysqli|null $conn = NULL;
    protected mysqli_result|bool $result;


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

    /**
     * Start a db transaction and return mysqli_begin_transaction() result
     *
     * @return void
     */
    public function startTransaction(): void
    {
        // Dentro Utils::transaction() si unisce alla transazione aperta: un BEGIN
        // annidato su MySQL farebbe commit implicito di quella in corso.
        if (TransactionScope::isActive($this)) {
            return;
        }
        mysqli_begin_transaction($this->conn);
    }

    /**
     * Commits the current transaction and return mysqli_commit() result
     *
     * @return void
     */
    public function commitTransaction(): void
    {
        // Dentro Utils::transaction() il commit lo fa la transaction() più esterna.
        if (TransactionScope::isActive($this)) {
            return;
        }
        mysqli_commit($this->conn);
    }

    /**
     * Rolls back current transaction and return mysqli_rollback() result
     *
     * @return void
     */
    public function rollbackTransaction(): void
    {
        // Dentro Utils::transaction(): marca la transazione, la transaction()
        // più esterna farà rollback e lancerà.
        if (TransactionScope::isActive($this)) {
            TransactionScope::markRollbackOnly($this);
            return;
        }
        mysqli_rollback($this->conn);
    }

    /**
     * Performs a query on the database and return mysqli_query() result
     *
     * @param string $sql
     * @return mysqli_result|bool
     */
    public function query(string $sql): mysqli_result|bool
    {
        if (!TransactionScope::isActive($this)) {
            $this->result = mysqli_query($this->conn, $sql);
            return $this->result;
        }

        // Dentro Utils::transaction() ogni query fallita lancia DbQueryException
        // (senza valori nel messaggio), sia con mysqli_report attivo (default
        // PHP 8.1+, mysqli_sql_exception) sia con il report spento (false).
        try {
            $this->result = mysqli_query($this->conn, $sql);
        } catch (\mysqli_sql_exception $e) {
            $this->result = false;
            TransactionScope::markRollbackOnly($this);
            throw DbQueryException::fromThrowable($e, sql: $sql);
        }
        if ($this->result === false) {
            [$code, $state] = $this->lastErrorCodes();
            TransactionScope::markRollbackOnly($this);
            throw DbQueryException::fromError($this->error(), $code, $state, sql: $sql);
        }
        return $this->result;
    }

    /**
     * Codice d'errore e SQLSTATE dell'ultima operazione ('' se nessun errore).
     *
     * @return array{0: string, 1: string}
     */
    public function lastErrorCodes(): array
    {
        $errno = mysqli_errno($this->conn);
        return $errno ? [(string)$errno, (string)mysqli_sqlstate($this->conn)] : ['', ''];
    }

    /**
     * Performs a multi query on the database and return mysqli_multi_query() result
     *
     * @param string $sql
     * @return object|bool
     */
    public function multi_query(string $sql): mysqli_result|bool
    {
        return mysqli_multi_query($this->conn, $sql);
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
        return mysqli_fetch_object($r);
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
        return mysqli_fetch_array($r);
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
        return mysqli_fetch_assoc($r);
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