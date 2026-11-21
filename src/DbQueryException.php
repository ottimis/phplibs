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
    private const int MAX_DRIVER_MESSAGE = 300;

    /**
     * Parole dopo le quali una stringa tra apici è un identificatore (nome di
     * chiave, colonna, vincolo...), non un valore: si tiene.
     */
    private const string IDENTIFIER_KEYWORDS = 'key|column|constraint|relation|table|index|database|schema|function|sequence|trigger|view|type|field|procedure';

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
     * Se $operation/$table sono vuoti vengono dedotti da $sql (solo la parola
     * chiave e il nome della tabella, mai il resto).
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
            self::sanitize($e->getMessage()),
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
            self::sanitize($rawMessage),
        );
    }

    /**
     * Toglie i valori da un messaggio d'errore del driver. Best effort: copre
     * i formati di MySQL/MariaDB e PostgreSQL, non è una garanzia formale.
     *
     * - stringhe tra apici singoli o doppi → '?' (si tengono gli
     *   identificatori preceduti da key/column/constraint/relation/...)
     * - PostgreSQL: righe DETAIL/LINE/HINT/CONTEXT/WHERE e la riga del caret
     *   rimosse (contengono valori e pezzi di query)
     * - `=(...)` e `contains (...)` → `(?)`
     * - spazi compattati, max 300 caratteri
     */
    public static function sanitize(string $message): string
    {
        // PDO: "SQLSTATE[23505]: Unique violation: 7 ERROR:  ..." → tengo il testo,
        // SQLSTATE e codice sono già campi separati.
        $lines = preg_split('/\R/', $message) ?: [$message];
        $kept = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*(DETAIL|LINE \d+|HINT|CONTEXT|WHERE|QUERY|STATEMENT)\b/i', $line)) {
                continue;
            }
            if (preg_match('/^\s*\^\s*$/', $line)) {
                continue;
            }
            $kept[] = $line;
        }
        $message = implode(' ', $kept);
        // Prefisso PDO ridondante (SQLSTATE e codice sono campi separati)
        $message = preg_replace('/^\s*SQLSTATE\[\w+\]:\s*([^:]+):\s*\d+\s+(?:ERROR|FATAL):\s*/', '$1: ', $message) ?? '';

        $message = preg_replace('/(=|\bcontains)\s*\((?:[^()]|\([^()]*\))*\)?/i', '$1(?)', $message) ?? '';

        $message = preg_replace_callback(
            '/(?<kw>\b(?:' . self::IDENTIFIER_KEYWORDS . ')\s+)?(?<q>[\'"])(?<body>(?:\\\\.|(?!\k<q>).|\k<q>\k<q>)*)(?:\k<q>|$)/isu',
            static function (array $m): string {
                $kw = $m['kw'] ?? '';
                if ($kw !== '' && preg_match('/^[\w.$]{1,128}$/u', $m['body'])) {
                    return $m[0];
                }
                return $kw . $m['q'] . '?' . $m['q'];
            },
            $message
        ) ?? '';

        $message = trim(preg_replace('/\s+/', ' ', $message) ?? '');
        if (mb_strlen($message) > self::MAX_DRIVER_MESSAGE) {
            $message = mb_substr($message, 0, self::MAX_DRIVER_MESSAGE) . '…';
        }

        return $message;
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
     * Operazione (prima parola chiave) e tabella di una query, senza valori.
     *
     * @return array{0: string, 1: string}
     */
    public static function describe(string $sql): array
    {
        $sql = ltrim($sql);
        if ($sql === '') {
            return ['QUERY', ''];
        }
        $op = preg_match('/^(\w+)/', $sql, $m) ? strtoupper($m[1]) : 'QUERY';
        if ($op === 'WITH') {
            $op = 'SELECT';
        }
        $pattern = match ($op) {
            'INSERT', 'REPLACE' => '/\bINTO\s+([`"\w.]+)/i',
            'UPDATE' => '/^UPDATE\s+(?:LOW_PRIORITY\s+|IGNORE\s+)*([`"\w.]+)/i',
            default => '/\bFROM\s+([`"\w.]+)/i',
        };
        $table = preg_match($pattern, $sql, $t) ? trim($t[1], '`"') : '';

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
