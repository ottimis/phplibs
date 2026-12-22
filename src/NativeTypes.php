<?php

namespace ottimis\phplibs;

/**
 * Tipi nativi dai metadati del risultato (flag DB_NATIVE_TYPES, v9.2.0+).
 *
 * Un'istanza per result set, creata dagli adapter (dataBase, dataBasePgsql) alla
 * prima fetch e legata al singolo result (WeakMap), così funziona anche con il
 * result passato esplicitamente nelle query annidate.
 *
 * Il tipo lo decide la colonna, il valore decide solo la forma del numero:
 *  - interi → int (string se fuori dal range PHP, es. BIGINT UNSIGNED);
 *  - DECIMAL/NUMERIC → la stessa regola di forma di RouteController::numerify()
 *    (int se senza decimali, float se con decimali, string se intero fuori range
 *    o non numerico): il JSON delle colonne numeriche resta identico byte per
 *    byte a quello prodotto a flag spento;
 *  - FLOAT/DOUBLE → float (json_encode scrive 5.0 come 5, quindi stesso JSON;
 *    "1e20", che json() lasciava stringa, diventa numero);
 *  - tutto il resto resta com'è (stringa), qualunque sia il contenuto.
 *
 * MySQL: i metadati (mysqli_fetch_fields) sono già nel client, la mappa si
 * calcola una volta per result. PostgreSQL: PDO restituisce già int/float/bool
 * nativi, resta stringa solo NUMERIC; getColumnMeta() costa una query di
 * catalogo per colonna, quindi il tipo si chiede solo per le colonne in cui
 * compare una stringa di forma numerica, una volta per result.
 */
final class NativeTypes
{
    public const int NONE = 0;
    public const int INT = 1;
    public const int DECIMAL = 2;
    public const int FLOAT = 3;

    /** Stringhe non numeriche che una colonna NUMERIC PostgreSQL può restituire. */
    private const array PG_SPECIAL = ['NaN' => true, 'Infinity' => true, '-Infinity' => true];

    /** @var array<int|string, int> chiave della riga assoc/oggetto → tipo (solo colonne da castare) */
    private array $assoc = [];
    /** @var array<int|string, int> chiave della riga FETCH_BOTH → tipo */
    private array $both = [];

    // --- stato lazy PostgreSQL ---
    private bool $lazy = false;
    private int $columns = 0;
    /** @var array<int, int> indice colonna → tipo, per le colonne già classificate */
    private array $kinds = [];
    /** @var array<string, array<int|string, int>|null> forma della riga → (chiave → indice colonna) */
    private array $keyIndex = ['assoc' => null, 'both' => null];
    /** @var array<int, array> getColumnMeta() già lette */
    private array $meta = [];
    /** @var array{assoc: bool, both: bool} mappa definitiva pronta per la forma */
    private array $ready = ['assoc' => false, 'both' => false];

    public static function enabled(): bool
    {
        return Env::flag('DB_NATIVE_TYPES');
    }

    /** Tipo mysqli (mysqli_fetch_fields()->type) → categoria di cast. */
    public static function mysqlKind(int $type): int
    {
        return match ($type) {
            1, 2, 3, 8, 9, 13, 16 => self::INT,   // TINY, SHORT, LONG, LONGLONG, INT24, YEAR, BIT
            0, 246 => self::DECIMAL,              // DECIMAL, NEWDECIMAL
            4, 5 => self::FLOAT,                  // FLOAT, DOUBLE
            default => self::NONE,
        };
    }

    /** native_type di PDO pgsql (getColumnMeta) → categoria di cast. */
    public static function pgsqlKind(?string $nativeType): int
    {
        return match ($nativeType) {
            'int2', 'int4', 'int8', 'oid' => self::INT,
            'numeric' => self::DECIMAL,
            'float4', 'float8' => self::FLOAT,
            default => self::NONE,
        };
    }

    /** Cast di un singolo valore; i valori non stringa (null, int, float, bool) passano invariati. */
    public static function castValue(int $kind, mixed $value): mixed
    {
        if (!is_string($value) || $kind === self::NONE) {
            return $value;
        }
        if ($kind === self::INT) {
            $int = (int)$value;
            return (string)$int === $value ? $int : $value;
        }
        if ($kind === self::FLOAT) {
            return is_numeric($value) ? (float)$value : $value;
        }
        // DECIMAL/NUMERIC: stessa regola di forma di RouteController::numerify()
        if (str_contains($value, '.')) {
            return preg_match('/^-?(0|[1-9]\d*)\.\d+$/', $value) === 1 ? (float)$value : $value;
        }
        if (preg_match('/^-?(0|[1-9]\d*)$/', $value) === 1) {
            $int = (int)$value;
            return (string)$int === $value ? $int : $value;
        }
        return $value;
    }

    /**
     * MySQL: mappa calcolata una volta dai metadati del result.
     *
     * @param list<array{name: string, type: int}> $fields nell'ordine delle colonne
     */
    public static function forMysql(array $fields): self
    {
        $self = new self();
        $assoc = [];
        $both = [];
        foreach (array_values($fields) as $i => $field) {
            $kind = self::mysqlKind((int)$field['type']);
            // stesso ordine di inserimento di mysqli: a parità di chiave vince l'ultima colonna
            $assoc[$field['name']] = $kind;
            $both[$i] = $kind;
            $both[$field['name']] = $kind;
        }
        $self->assoc = array_filter($assoc);
        $self->both = array_filter($both);
        return $self;
    }

    /** PostgreSQL: tipi chiesti a getColumnMeta() solo quando servono. */
    public static function forPgsql(int $columnCount): self
    {
        $self = new self();
        $self->lazy = true;
        $self->columns = $columnCount;
        return $self;
    }

    /**
     * @param array|object $row riga di fetch (assoc, both o stdClass)
     * @param bool $both riga FETCH_BOTH (chiavi numeriche + nomi)
     * @param object|null $statement PostgreSQL: lo statement, per getColumnMeta()
     */
    public function castRow(array|object $row, bool $both = false, ?object $statement = null): array|object
    {
        if ($this->lazy) {
            return $this->castLazy($row, $both, $statement);
        }
        return self::apply($row, is_object($row) ? $this->assoc : ($both ? $this->both : $this->assoc));
    }

    /** @param array<int|string, int> $map */
    private static function apply(array|object $row, array $map): array|object
    {
        if (is_object($row)) {
            foreach ($map as $key => $kind) {
                if (isset($row->{$key})) {
                    $row->{$key} = self::castValue($kind, $row->{$key});
                }
            }
            return $row;
        }
        foreach ($map as $key => $kind) {
            if (isset($row[$key])) {
                $row[$key] = self::castValue($kind, $row[$key]);
            }
        }
        return $row;
    }

    private function castLazy(array|object $row, bool $both, ?object $statement): array|object
    {
        $isObject = is_object($row);
        $shape = $both && !$isObject ? 'both' : 'assoc';
        if ($this->ready[$shape]) {
            return self::apply($row, $shape === 'both' ? $this->both : $this->assoc);
        }
        $values = $isObject ? get_object_vars($row) : $row;
        $keys = $this->keyIndex[$shape] ??= $this->resolveKeys($values, $shape === 'both', $statement);

        foreach ($values as $key => $value) {
            if ($value === null || !isset($keys[$key])) {
                continue;
            }
            $i = $keys[$key];
            $kind = $this->kinds[$i] ?? null;
            if ($kind === null) {
                if (!is_string($value)) {
                    $this->kinds[$i] = self::NONE;      // il driver lo dà già nativo
                    continue;
                }
                if (!self::looksNumeric($value)) {
                    if (!isset(self::PG_SPECIAL[$value])) {
                        $this->kinds[$i] = self::NONE;  // una colonna numerica non dà mai testo
                    }
                    continue;
                }
                $kind = $this->kinds[$i] = self::pgsqlKind($this->metaOf($i, $statement)['native_type'] ?? null);
            }
            if ($kind !== self::NONE) {
                $cast = self::castValue($kind, $value);
                if ($isObject) {
                    $row->{$key} = $cast;
                } else {
                    $row[$key] = $cast;
                }
            }
        }

        // tutte le colonne classificate: da qui in poi solo quelle da castare
        if (count($this->kinds) === $this->columns) {
            $map = [];
            foreach ($keys as $key => $i) {
                if (($this->kinds[$i] ?? self::NONE) !== self::NONE) {
                    $map[$key] = $this->kinds[$i];
                }
            }
            if ($shape === 'both') {
                $this->both = $map;
            } else {
                $this->assoc = $map;
            }
            $this->ready[$shape] = true;
        }
        return $row;
    }

    private static function looksNumeric(string $value): bool
    {
        return $value !== '' && ($value[0] === '-' || ($value[0] >= '0' && $value[0] <= '9')) && is_numeric($value);
    }

    /**
     * Chiave della riga → indice di colonna. Senza nomi duplicati (o numerici)
     * le chiavi seguono l'ordine delle colonne; altrimenti si leggono i nomi da
     * getColumnMeta() (a parità di nome vince l'ultima colonna, come in PDO).
     *
     * @return array<int|string, int>
     */
    private function resolveKeys(array $values, bool $both, ?object $statement): array
    {
        $n = $this->columns;
        if (!$both && count($values) === $n) {
            return array_flip(array_keys($values));
        }
        if ($both && count($values) === 2 * $n) {
            $map = [];
            $pos = 0;
            foreach (array_keys($values) as $key) {
                if (is_int($key)) {
                    if ($key >= $n) {
                        $map = null;
                        break;
                    }
                    $map[$key] = $key;
                } else {
                    $map[$key] = $pos++;
                }
            }
            if ($map !== null && $pos === $n) {
                return $map;
            }
        }
        $map = [];
        for ($i = 0; $i < $n; $i++) {
            $name = $this->metaOf($i, $statement)['name'] ?? null;
            if ($both) {
                $map[$i] = $i;
            }
            if ($name !== null) {
                $map[$name] = $i;
            }
        }
        return $map;
    }

    private function metaOf(int $i, ?object $statement): array
    {
        if (!isset($this->meta[$i])) {
            $meta = null;
            if ($statement !== null && method_exists($statement, 'getColumnMeta')) {
                try {
                    $meta = $statement->getColumnMeta($i);
                } catch (\Throwable) {
                    $meta = null;
                }
            }
            $this->meta[$i] = is_array($meta) ? $meta : [];
        }
        return $this->meta[$i];
    }
}
