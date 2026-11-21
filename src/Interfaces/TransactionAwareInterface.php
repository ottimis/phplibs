<?php

namespace ottimis\phplibs\Interfaces;

use Throwable;

/**
 * Connessione che conosce lo stato della propria transazione: serve a
 * Utils::transaction(). La implementano dataBase e dataBasePgsql (via
 * Traits\TransactionState); un adapter che non la implementa funziona con i
 * metodi storici ma non con transaction().
 *
 * Stato, per connessione:
 *  - chiusa: nessuna transazione aperta dalla libreria;
 *  - aperta: BEGIN fatto da startTransaction() (legacy) o da transaction();
 *  - gestita: almeno una transaction() in corso (depth > 0), anche dentro una
 *    transazione legacy;
 *  - condannata: una query è fallita in modalità gestita, o c'è stato un
 *    rollback interno. Da qui ogni query viene rifiutata finché la
 *    transazione non si chiude: dopo un deadlock MySQL ha già annullato la
 *    transazione e le scritture successive andrebbero in autocommit.
 */
interface TransactionAwareInterface
{
    /**
     * Entra in una transaction(): BEGIN reale se non c'è una transazione
     * aperta, altrimenti si unisce a quella in corso (gestita o legacy).
     *
     * @return bool true se questa chiamata ha fatto il BEGIN (e dovrà chiudere)
     */
    public function beginManaged(): bool;

    /**
     * Esce da una transaction(). Con $error condanna la transazione (e, se
     * $opened, fa rollback); senza errore, se $opened, fa commit — o rollback
     * e DbQueryException se la transazione è condannata o il commit fallisce.
     *
     * @throws \ottimis\phplibs\DbQueryException
     */
    public function endManaged(bool $opened, ?Throwable $error = null): void;

    /** Almeno una transaction() in corso su questa connessione. */
    public function isManaged(): bool;

    /** Transazione aperta dalla libreria (legacy o gestita). */
    public function inTransaction(): bool;

    /** Condanna la transazione aperta (no-op se non ce n'è una). */
    public function markRollbackOnly(string $reason): void;
}
