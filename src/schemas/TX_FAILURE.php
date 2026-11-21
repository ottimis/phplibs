<?php

namespace ottimis\phplibs\schemas;

/**
 * Effetto di uno statement fallito sulla transazione aperta, deciso solo da
 * codice del driver e SQLSTATE (vedi txClassifyFailure() dei driver e Traits\TransactionState).
 */
enum TX_FAILURE
{
    /** Annullato solo lo statement: la transazione è certamente ancora aperta. */
    case STATEMENT;

    /** Il server ha certamente chiuso la transazione (deadlock, connessione persa). */
    case TRANSACTION_ENDED;

    /**
     * Non determinabile dai codici: la transazione può essere aperta o chiusa
     * (es. MySQL 1205: dipende da innodb_rollback_on_timeout e dal tipo di lock).
     */
    case UNCERTAIN;
}
