<?php

namespace ottimis\phplibs\Interfaces;

use Throwable;

/**
 * Connessione che conosce lo stato della propria transazione: serve a
 * Utils::transaction(). La implementano dataBase e dataBasePgsql (via
 * Traits\TransactionState); un adapter che non la implementa funziona con i
 * metodi storici ma non con transaction().
 *
 * I nomi hanno il prefisso `tx` per non scontrarsi con metodi di sottoclassi
 * esistenti dei driver. API per la libreria, non per il codice applicativo.
 *
 * Stato, per connessione:
 *  - chiusa: nessuna transazione aperta dalla libreria;
 *  - aperta: BEGIN fatto da startTransaction() (legacy) o da transaction();
 *  - gestita: almeno una transaction() in corso (depth > 0), anche dentro una
 *    transazione legacy;
 *  - condannata: una query è fallita in modalità gestita, o c'è stato un
 *    rollback interno. Da qui ogni query viene rifiutata finché la
 *    transazione non si chiude;
 *  - incerta: una transazione legacy dopo un errore che può averla chiusa o
 *    no (es. MySQL 1205). transaction() si rifiuta finché non viene chiusa.
 */
interface TransactionAwareInterface
{
    /**
     * Entra in una transaction(): BEGIN reale se non c'è una transazione
     * aperta, altrimenti si unisce a quella in corso (gestita o legacy).
     *
     * @return bool true se questa chiamata ha fatto il BEGIN (e dovrà chiudere)
     * @throws \ottimis\phplibs\DbQueryException transazione condannata o incerta
     */
    public function txBegin(): bool;

    /**
     * Esce da una transaction(). Con $error condanna la transazione (e, se
     * $opened, fa rollback); senza errore, se $opened, fa commit — o rollback
     * e DbQueryException se la transazione è condannata o il commit fallisce.
     *
     * @throws \ottimis\phplibs\DbQueryException
     */
    public function txEnd(bool $opened, ?Throwable $error = null): void;

    /** Almeno una transaction() in corso su questa connessione. */
    public function txIsManaged(): bool;

    /** Transazione aperta dalla libreria (legacy o gestita). */
    public function txIsOpen(): bool;

    /** Condanna la transazione aperta (no-op se non ce n'è una). */
    public function txMarkRollbackOnly(string $reason): void;

    /**
     * Diagnostica interna dell'ultimo statement fallito, catturata al momento
     * dell'errore e non alterata da operazioni successive: per log e
     * classificazione. Separata da error(), che resta l'API storica del driver.
     *
     * @return array{code: string, state: string, message: string}|null null se l'ultimo statement è riuscito
     */
    public function txLastFailure(): ?array;
}
