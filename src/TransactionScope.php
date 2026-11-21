<?php

namespace ottimis\phplibs;

use WeakMap;

/**
 * Stato delle transazioni gestite da Utils::transaction(), per connessione.
 *
 * Vive sulla connessione (l'oggetto dataBase/dataBasePgsql) e non
 * sull'istanza Utils: più istanze Utils condividono lo stesso
 * dataBase::getInstance(), e un contatore per istanza aprirebbe due BEGIN
 * (su MySQL il secondo fa commit implicito del primo).
 *
 * WeakMap: lo stato sparisce con la connessione, niente leak.
 *
 * @internal Usata da Utils, dataBase e dataBasePgsql; non è API pubblica.
 */
final class TransactionScope
{
    /** @var WeakMap<object, array{depth: int, rollbackOnly: bool}>|null */
    private static ?WeakMap $scopes = null;

    private static function map(): WeakMap
    {
        return self::$scopes ??= new WeakMap();
    }

    public static function isActive(object $connection): bool
    {
        return isset(self::map()[$connection]);
    }

    /** Prima transaction() sulla connessione: il BEGIN reale lo fa il chiamante. */
    public static function open(object $connection): void
    {
        self::map()[$connection] = ['depth' => 1, 'rollbackOnly' => false];
    }

    /** transaction() annidata: si unisce all'esterna. */
    public static function enter(object $connection): void
    {
        $state = self::map()[$connection];
        $state['depth']++;
        self::map()[$connection] = $state;
    }

    public static function leave(object $connection): void
    {
        $state = self::map()[$connection];
        $state['depth']--;
        self::map()[$connection] = $state;
    }

    public static function markRollbackOnly(object $connection): void
    {
        if (!self::isActive($connection)) {
            return;
        }
        $state = self::map()[$connection];
        $state['rollbackOnly'] = true;
        self::map()[$connection] = $state;
    }

    public static function isRollbackOnly(object $connection): bool
    {
        return self::isActive($connection) && self::map()[$connection]['rollbackOnly'];
    }

    /** Fine della transazione più esterna: il COMMIT/ROLLBACK reale lo fa il chiamante. */
    public static function close(object $connection): void
    {
        unset(self::map()[$connection]);
    }
}
