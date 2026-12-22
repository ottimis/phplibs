<?php

namespace ottimis\phplibs;

/**
 * Marcatore di una lista di valori per IN (...) nel where di
 * upsert(UPSERT_MODE::UPDATE, ...) (v9.3.0+). Si crea con Utils::in().
 *
 * È un oggetto, non un array, di proposito: da un body JSON o da una query
 * string può arrivare un array ma mai un'istanza di questa classe, quindi un
 * valore di input non può trasformare un "=" in un IN.
 */
final readonly class WhereIn
{
    public function __construct(public array $values) {}
}
