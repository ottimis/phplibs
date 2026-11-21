<?php

namespace ottimis\phplibs\Traits;

use ottimis\phplibs\DbQueryException;
use ottimis\phplibs\schemas\TX_FAILURE;
use Throwable;

/**
 * Stato della transazione di una connessione (vedi TransactionAwareInterface).
 *
 * Unico proprietario dello stato è la connessione: le transazioni aperte con
 * startTransaction() (legacy) e con Utils::transaction() passano tutte da
 * qui, quindi una transaction() dentro una transazione legacy la riconosce e
 * vi si unisce invece di fare un BEGIN (che su MySQL committerebbe la
 * transazione in corso).
 *
 * Senza transaction() di mezzo i tre metodi storici fanno esattamente quello
 * che facevano prima (anche un BEGIN annidato legacy resta un BEGIN). Lo
 * stato "condannata" nasce solo da una transaction().
 *
 * Lo stato segue quello che è successo davvero nel database, distinguendo
 * il certo dall'incerto. Ogni statement passa da runStatement(), che su
 * errore registra SUBITO la diagnostica interna (codice, SQLSTATE, messaggio:
 * prima di qualsiasi altra operazione) e la classifica dai soli codici
 * (TX_FAILURE):
 *  - STATEMENT: la transazione è ancora aperta;
 *  - TRANSACTION_ENDED (deadlock, connessione persa): una transazione legacy
 *    risulta chiusa, una transaction() successiva fa il suo BEGIN;
 *  - UNCERTAIN (es. MySQL 1205): può essere aperta o chiusa. Né un BEGIN
 *    (committerebbe le scritture precedenti se è aperta) né unirsi (si
 *    lavorerebbe in autocommit se è chiusa) sono sicuri: transaction() si
 *    rifiuta finché il codice che l'ha aperta non la chiude con
 *    commitTransaction()/rollbackTransaction().
 * In una transazione gestita ogni errore la condanna e il rollback finale è
 * corretto in tutti e tre i casi.
 *
 * Compatibilità con le sottoclassi dei driver: il trait aggiunge alla classe
 * solo i metodi pubblici dell'interfaccia (prefisso `tx`) e i tre metodi
 * storici start/commit/rollbackTransaction() con la firma di sempre. Tutto il
 * resto è private, quindi invisibile a una sottoclasse di progetto (che può
 * avere metodi con lo stesso nome senza conflitti). La diagnostica interna è
 * separata dall'API storica: error() resta quella del driver, con firma e
 * formato invariati.
 *
 * Chi usa il trait implementa (private) le tre operazioni reali, la lettura
 * della diagnostica del driver e la classificazione, e fa passare OGNI
 * statement da runStatement().
 */
trait TransactionState
{
    private bool $txOpen = false;
    private int $txManagedDepth = 0;
    private bool $txDoomed = false;
    private string $txDoomReason = '';
    /** Transazione legacy forse chiusa dal server: codice dell'errore che l'ha resa incerta. */
    private ?string $txUncertainAfter = null;
    /** Diagnostica interna dell'ultimo statement fallito, catturata al momento dell'errore. */
    private ?array $txFailure = null;

    /** BEGIN reale. */
    abstract private function txRealBegin(): void;

    /** COMMIT reale: false se il driver segnala il fallimento senza eccezione. */
    abstract private function txRealCommit(): bool;

    /** ROLLBACK reale. */
    abstract private function txRealRollback(): void;

    /** [codice driver, SQLSTATE] correnti del driver ('' se nessun errore). */
    abstract private function txDriverErrorCodes(): array;

    /** Messaggio d'errore corrente del driver, come stringa ('' se nessun errore). */
    abstract private function txDriverErrorMessage(): string;

    /** Effetto dell'errore sulla transazione aperta, dai soli codici, senza interrogare il server. */
    abstract private function txClassifyFailure(string $driverCode, string $sqlState): TX_FAILURE;

    /*
     * --- API storica: firme e comportamento di 9.0.1 fuori da transaction() ---
     */

    public function startTransaction(): void
    {
        // Servizio esistente chiamato dentro una transaction(): si unisce
        if ($this->txManagedDepth > 0) {
            return;
        }
        if ($this->txDoomed) {
            // Un BEGIN su MySQL committerebbe la transazione condannata
            throw $this->abortedException('BEGIN');
        }
        $this->txFailure = null;
        // Legacy: il BEGIN annidato resta quello di sempre; dopo, sul server
        // c'è certamente una transazione aperta
        $this->txRealBegin();
        $this->txOpen = true;
        $this->txUncertainAfter = null;
    }

    public function commitTransaction(): void
    {
        if ($this->txManagedDepth > 0) {
            return;
        }
        if ($this->txDoomed) {
            $e = $this->abortedException('COMMIT');
            $this->rollbackQuietly();
            throw $e;
        }
        $this->txFailure = null;
        try {
            // Legacy: come prima, il false di un commit fallito non è un'eccezione
            $this->txRealCommit();
        } finally {
            $this->resetTransactionState();
        }
    }

    public function rollbackTransaction(): void
    {
        if ($this->txManagedDepth > 0) {
            $this->txMarkRollbackOnly('rollbackTransaction() called inside transaction()');
            return;
        }
        $this->txFailure = null;
        try {
            $this->txRealRollback();
        } finally {
            $this->resetTransactionState();
        }
    }

    /*
     * --- TransactionAwareInterface ---
     */

    public function txBegin(): bool
    {
        if ($this->txDoomed) {
            throw $this->abortedException('BEGIN');
        }
        if ($this->txOpen && $this->txUncertainAfter !== null) {
            // Né BEGIN (commit implicito se è ancora aperta) né join (autocommit se è chiusa)
            throw new DbQueryException(
                'BEGIN',
                detail: 'the previous transaction may still be open after error ' . $this->txUncertainAfter
                    . ': end it with commitTransaction() or rollbackTransaction() before transaction()'
            );
        }
        $this->txFailure = null;
        if ($this->txOpen) {
            $this->txManagedDepth++;
            return false;
        }
        $this->txRealBegin();
        $this->txOpen = true;
        $this->txManagedDepth = 1;
        return true;
    }

    public function txEnd(bool $opened, ?Throwable $error = null): void
    {
        $this->txManagedDepth = max(0, $this->txManagedDepth - 1);

        if ($error !== null) {
            $this->txMarkRollbackOnly('an exception was thrown inside transaction()');
            if ($opened) {
                $this->rollbackQuietly();
            }
            return;
        }
        if (!$opened) {
            // Unita a una transazione esterna (gestita o legacy): decide quella
            return;
        }
        if ($this->txDoomed) {
            $e = $this->abortedException('COMMIT');
            $this->rollbackQuietly();
            throw $e;
        }

        $this->txFailure = null;
        try {
            $ok = $this->txRealCommit();
        } catch (Throwable $e) {
            $this->rollbackQuietly();
            throw DbQueryException::fromThrowable($e, 'COMMIT');
        }
        if (!$ok) {
            [$code, $state] = $this->txDriverErrorCodes();
            $e = DbQueryException::fromCodes($code, $state, 'COMMIT');
            $this->rollbackQuietly();
            throw $e;
        }
        $this->resetTransactionState();
    }

    public function txIsManaged(): bool
    {
        return $this->txManagedDepth > 0;
    }

    public function txIsOpen(): bool
    {
        return $this->txOpen;
    }

    public function txMarkRollbackOnly(string $reason): void
    {
        if (!$this->txOpen || $this->txDoomed) {
            return;
        }
        $this->txDoomed = true;
        $this->txDoomReason = $reason;
    }

    public function txLastFailure(): ?array
    {
        return $this->txFailure;
    }

    /*
     * --- Interni ---
     */

    /**
     * Unico percorso di esecuzione degli statement: rifiuta le query su una
     * transazione condannata, registra la diagnostica e aggiorna lo stato su
     * ogni errore (anche fuori da transaction()) e, in modalità gestita,
     * trasforma l'errore in DbQueryException. Fuori da transaction() l'esito
     * resta quello del driver (eccezione originale o false).
     *
     * @param callable(): mixed $exec chiamata al driver; false = errore senza eccezione
     */
    private function runStatement(string $sql, callable $exec): mixed
    {
        if ($this->txDoomed) {
            // Dopo un deadlock MySQL ha già annullato la transazione: le scritture
            // successive andrebbero in autocommit (PostgreSQL le rifiuterebbe comunque)
            throw $this->abortedException(DbQueryException::describe($sql)[0]);
        }
        $this->txFailure = null;
        try {
            $result = $exec();
        } catch (\mysqli_sql_exception|\PDOException $e) {
            // Diagnostica catturata prima di qualsiasi altra operazione
            [$code, $state] = DbQueryException::codesOf($e);
            $this->txFailure = ['code' => $code, 'state' => $state, 'message' => $e->getMessage()];
            $this->statementFailed($code, $state);
            if ($this->txManagedDepth > 0) {
                throw DbQueryException::fromCodes($code, $state, sql: $sql);
            }
            throw $e;
        }
        if ($result === false) {
            [$code, $state] = $this->txDriverErrorCodes();
            $this->txFailure = ['code' => $code, 'state' => $state, 'message' => $this->txDriverErrorMessage()];
            $this->statementFailed($code, $state);
            if ($this->txManagedDepth > 0) {
                throw DbQueryException::fromCodes($code, $state, sql: $sql);
            }
        }
        return $result;
    }

    private function statementFailed(string $code, string $state): void
    {
        if (!$this->txOpen) {
            return;
        }
        $effect = $this->txClassifyFailure($code, $state);
        if ($this->txManagedDepth > 0) {
            $this->txMarkRollbackOnly(match ($effect) {
                TX_FAILURE::TRANSACTION_ENDED => 'the server rolled back the transaction',
                TX_FAILURE::UNCERTAIN => 'the transaction may have been rolled back by the server',
                TX_FAILURE::STATEMENT => 'a query failed',
            });
            return;
        }
        // Legacy: il codice esistente continua esattamente come prima; cambia
        // solo ciò che la libreria sa della transazione.
        match ($effect) {
            TX_FAILURE::TRANSACTION_ENDED => $this->resetTransactionState(),
            TX_FAILURE::UNCERTAIN => $this->txUncertainAfter = $code !== '' ? $code : ($state !== '' ? $state : 'unknown error'),
            TX_FAILURE::STATEMENT => null,
        };
    }

    private function abortedException(string $operation): DbQueryException
    {
        return new DbQueryException(
            $operation,
            detail: 'transaction aborted (' . $this->txDoomReason . '): rolled back, no further queries until it ends'
        );
    }

    private function rollbackQuietly(): void
    {
        try {
            $this->txRealRollback();
        } catch (Throwable $e) {
            error_log(DbQueryException::fromThrowable($e, 'ROLLBACK')->getMessage());
        } finally {
            $this->resetTransactionState();
        }
    }

    private function resetTransactionState(): void
    {
        $this->txUncertainAfter = null;
        $this->txOpen = false;
        $this->txManagedDepth = 0;
        $this->txDoomed = false;
        $this->txDoomReason = '';
    }
}
