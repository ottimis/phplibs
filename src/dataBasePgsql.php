<?php

namespace ottimis\phplibs;

use ottimis\phplibs\Interfaces\DatabaseInterface;
use ottimis\phplibs\Interfaces\TransactionAwareInterface;
use ottimis\phplibs\schemas\TX_FAILURE;
use ottimis\phplibs\Traits\SessionTimezone;
use ottimis\phplibs\Traits\TransactionState;
use PDO;
use PDOStatement;
use RuntimeException;

class dataBasePgsql implements DatabaseInterface, TransactionAwareInterface
{
    use SessionTimezone;
    use TransactionState;

    private static array $instances = [];
    protected string $host = '';
    protected string $user = '';
    protected string $password = '';
    protected string $database = '';
    protected string $port = '';
    protected ?PDO $conn = null;
    protected PDOStatement|bool|null $result = null;
    protected ?int $lastInsertId = null;
    /** @var \WeakMap<PDOStatement, NativeTypes|false>|null tipi nativi per result (DB_NATIVE_TYPES) */
    private ?\WeakMap $ntResults = null;

    public function __construct(string $dbname = "default")
    {
        $this->host = ($dbname === "default" ? getenv('DB_HOST') : getenv('DB_HOST_' . $dbname));
        $this->user = ($dbname === "default" ? getenv('DB_USER') : getenv('DB_USER_' . $dbname));
        $this->password = ($dbname === "default" ? getenv('DB_PASSWORD') : getenv('DB_PASSWORD_' . $dbname));
        $this->database = ($dbname === "default" ? getenv('DB_NAME') : getenv('DB_NAME_' . $dbname));
        $this->port = ($dbname === "default" ? (getenv('DB_PORT') ?: '5432') : (getenv('DB_PORT_' . $dbname) ?: '5432'));

        try {
            $dsn = "pgsql:host={$this->host};port={$this->port};dbname={$this->database}";
            $this->conn = new PDO($dsn, $this->user, $this->password);
            $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            throw new RuntimeException("Could not connect to PostgreSQL: " . $e->getMessage());
        }

        $this->applySessionTimezone($dbname);
    }

    /**
     * PostgreSQL conosce sempre i nomi IANA (non servono tz tables).
     */
    protected function timezoneSql(string $tz): string
    {
        return "SET TIME ZONE '" . $tz . "'";
    }

    public static function getInstance(string $dbname = "default"): self
    {
        if (empty(self::$instances[$dbname])) {
            self::$instances[$dbname] = new self($dbname);
        }
        return self::$instances[$dbname];
    }

    public static function createNew(string $dbname = "default"): self
    {
        return new self($dbname);
    }

    /**
     * Passa da runStatement(): dentro Utils::transaction() un errore lancia
     * DbQueryException e condanna la transazione; fuori, esito invariato.
     */
    public function query(string $sql): PDOStatement|bool
    {
        $this->lastInsertId = null;
        try {
            $this->result = $this->runStatement($sql, fn() => $this->conn->query($sql));
        } catch (\Throwable $e) {
            $this->result = false;
            throw $e;
        }

        // If the query has RETURNING, capture the id from the first row
        if ($this->result && stripos($sql, 'RETURNING') !== false) {
            $row = $this->result->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                // Get the first column value as the insert id
                $this->lastInsertId = (int)reset($row);
            }
        }

        return $this->result;
    }

    /**
     * Fetch the next row as an associative array.
     * Pass $result for safe nested queries, otherwise uses the last query result.
     *
     * @param PDOStatement|null $result
     * @return array|false|null
     */
    public function fetchassoc(mixed $result = null): array|false|null
    {
        $r = $result ?? $this->result;
        if (!$r) {
            return false;
        }
        return $this->ntRow($r, $r->fetch(PDO::FETCH_ASSOC) ?: null);
    }

    /**
     * Fetch the next row as an associative + numeric array.
     * Pass $result for safe nested queries, otherwise uses the last query result.
     *
     * @param PDOStatement|null $result
     * @return array|false|null
     */
    public function fetcharray(mixed $result = null): false|array|null
    {
        $r = $result ?? $this->result;
        if (!$r) {
            return false;
        }
        return $this->ntRow($r, $r->fetch(PDO::FETCH_BOTH) ?: null, true);
    }

    /**
     * Fetch the next row as an object.
     * Pass $result for safe nested queries, otherwise uses the last query result.
     *
     * @param PDOStatement|null $result
     * @return object|false|null
     */
    public function fetchobject(mixed $result = null): object|false|null
    {
        $r = $result ?? $this->result;
        if (!$r) {
            return false;
        }
        return $this->ntRow($r, $r->fetch(PDO::FETCH_OBJ) ?: null);
    }

    /**
     * DB_NATIVE_TYPES: PDO dà già int/float/bool nativi, resta stringa NUMERIC.
     * Lo stato dei tipi è legato al singolo result (anche passato esplicitamente);
     * getColumnMeta() (una query di catalogo per colonna) si chiama solo per le
     * colonne con valori di forma numerica. Flag spento: riga invariata.
     */
    private function ntRow(mixed $r, mixed $row, bool $both = false): mixed
    {
        if (!$row || !($r instanceof PDOStatement)) {
            return $row;
        }
        $this->ntResults ??= new \WeakMap();
        if (!isset($this->ntResults[$r])) {
            $this->ntResults[$r] = NativeTypes::enabled() ? NativeTypes::forPgsql($r->columnCount()) : false;
        }
        $types = $this->ntResults[$r];
        return $types === false ? $row : $types->castRow($row, $both, $r);
    }

    /**
     * Gets the number of rows in the result set.
     * Pass $result for safe nested queries, otherwise uses the last query result.
     *
     * @param PDOStatement|null $result
     * @return int|string
     */
    public function numrows(mixed $result = null): int|string
    {
        $r = $result ?? $this->result;
        if (!$r) {
            return 0;
        }
        return $r->rowCount();
    }

    public function affectedRows(): int|string
    {
        if (!$this->result) {
            return 0;
        }
        return $this->result->rowCount();
    }

    public function insert_id(): int|string
    {
        if ($this->lastInsertId !== null) {
            return $this->lastInsertId;
        }
        return $this->conn->lastInsertId();
    }

    public function real_escape_string(string $param): string
    {
        // PDO::quote() adds surrounding quotes, strip them for compatibility
        $quoted = $this->conn->quote($param);
        // Remove the outer single quotes added by PDO::quote
        return substr($quoted, 1, -1);
    }

    public function error(): string|array
    {
        $info = $this->conn->errorInfo();
        if ($info[0] === '00000' || $info[0] === null) {
            return '';
        }
        return $info[2] ?? '';
    }

    /*
     * Diagnostica per Traits\TransactionState, letta direttamente dal driver
     * (non da error(), che una sottoclasse può ridefinire).
     */
    private function txDriverErrorMessage(): string
    {
        $info = $this->conn->errorInfo();
        if ($info[0] === '00000' || $info[0] === null) {
            return '';
        }
        return (string)($info[2] ?? '');
    }

    /** @return array{0: string, 1: string} */
    private function txDriverErrorCodes(): array
    {
        $info = $this->conn->errorInfo();
        if (($info[0] ?? '00000') === '00000' || $info[0] === null) {
            return ['', ''];
        }
        return [(string)($info[1] ?? ''), (string)$info[0]];
    }

    /*
     * startTransaction() / commitTransaction() / rollbackTransaction() vengono
     * da Traits\TransactionState: fuori da Utils::transaction() fanno quello che
     * hanno sempre fatto; dentro, si uniscono alla transazione gestita.
     */

    private function txRealBegin(): void
    {
        $this->conn->beginTransaction();
    }

    private function txRealCommit(): bool
    {
        return $this->conn->commit();
    }

    private function txRealRollback(): void
    {
        $this->conn->rollBack();
    }

    /**
     * Su PostgreSQL un errore lascia la transazione aperta ma abortita (le
     * query successive falliscono con 25P02, mai in autocommit): la chiude
     * certamente solo la perdita della connessione o lo spegnimento del server.
     */
    private function txClassifyFailure(string $driverCode, string $sqlState): TX_FAILURE
    {
        return str_starts_with($sqlState, '08') || in_array($sqlState, ['57P01', '57P02', '57P03'], true)
            ? TX_FAILURE::TRANSACTION_ENDED
            : TX_FAILURE::STATEMENT;
    }

    public function close(): bool
    {
        $this->conn = null;
        return true;
    }

    /**
     * Frees the memory associated with a result.
     * Pass $result for safe nested queries, otherwise frees the last query result.
     *
     * @param PDOStatement|null $result
     * @return void
     */
    public function freeresult(mixed $result = null): void
    {
        $r = $result ?? $this->result;
        if ($r instanceof PDOStatement) {
            $r->closeCursor();
        }
    }

    public function getDriver(): string
    {
        return 'pgsql';
    }

    public function getPdo(): PDO
    {
        return $this->conn;
    }

    private function __clone() {}

    public function __wakeup()
    {
        throw new RuntimeException("Cannot unserialize a singleton.");
    }
}