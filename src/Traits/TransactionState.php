<?php

namespace ottimis\phplibs\Traits;

use ottimis\phplibs\DbQueryException;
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
 * Chi usa il trait fornisce le tre operazioni reali e chiama guardQuery()
 * prima di ogni query e markRollbackOnly() quando una query fallisce in
 * modalità gestita.
 */
trait TransactionState
{
    private bool $txOpen = false;
    private int $txManagedDepth = 0;
    private bool $txDoomed = false;
    private string $txDoomReason = '';

    /** BEGIN reale. */
    abstract protected function realBegin(): void;

    /** COMMIT reale: false se il driver segnala il fallimento senza eccezione. */
    abstract protected function realCommit(): bool;

    /** ROLLBACK reale. */
    abstract protected function realRollback(): void;

    /** Codice driver e SQLSTATE dell'ultima operazione. */
    abstract public function lastErrorCodes(): array;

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
        $this->realBegin();
        $this->txOpen = true;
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
        try {
            // Legacy: come prima, il false di un commit fallito non è un'eccezione
            $this->realCommit();
        } finally {
            $this->resetTransactionState();
        }
    }

    public function rollbackTransaction(): void
    {
        if ($this->txManagedDepth > 0) {
            $this->markRollbackOnly('rollbackTransaction() called inside transaction()');
            return;
        }
        try {
            $this->realRollback();
        } finally {
            $this->resetTransactionState();
        }
    }

    public function beginManaged(): bool
    {
        if ($this->txDoomed) {
            throw $this->abortedException('BEGIN');
        }
        if ($this->txOpen) {
            $this->txManagedDepth++;
            return false;
        }
        $this->realBegin();
        $this->txOpen = true;
        $this->txManagedDepth = 1;
        return true;
    }

    public function endManaged(bool $opened, ?Throwable $error = null): void
    {
        $this->txManagedDepth = max(0, $this->txManagedDepth - 1);

        if ($error !== null) {
            $this->markRollbackOnly('an exception was thrown inside transaction()');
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

        try {
            $ok = $this->realCommit();
        } catch (Throwable $e) {
            $this->rollbackQuietly();
            throw DbQueryException::fromThrowable($e, 'COMMIT');
        }
        if (!$ok) {
            [$code, $state] = $this->lastErrorCodes();
            $e = DbQueryException::fromError('', $code, $state, 'COMMIT');
            $this->rollbackQuietly();
            throw $e;
        }
        $this->resetTransactionState();
    }

    public function isManaged(): bool
    {
        return $this->txManagedDepth > 0;
    }

    public function inTransaction(): bool
    {
        return $this->txOpen;
    }

    public function markRollbackOnly(string $reason): void
    {
        if (!$this->txOpen || $this->txDoomed) {
            return;
        }
        $this->txDoomed = true;
        $this->txDoomReason = $reason;
    }

    /**
     * Da chiamare prima di ogni query: una transazione condannata non accetta
     * altre query (dopo un deadlock MySQL l'ha già annullata e le scritture
     * successive andrebbero in autocommit; PostgreSQL le rifiuterebbe comunque).
     */
    protected function guardQuery(string $sql): void
    {
        if ($this->txDoomed) {
            throw $this->abortedException(DbQueryException::describe($sql)[0]);
        }
    }

    private function abortedException(string $operation): DbQueryException
    {
        return new DbQueryException(
            $operation,
            driverMessage: 'transaction aborted (' . $this->txDoomReason . '): rolled back, no further queries until it ends'
        );
    }

    private function rollbackQuietly(): void
    {
        try {
            $this->realRollback();
        } catch (Throwable $e) {
            error_log(DbQueryException::fromThrowable($e, 'ROLLBACK')->getMessage());
        } finally {
            $this->resetTransactionState();
        }
    }

    private function resetTransactionState(): void
    {
        $this->txOpen = false;
        $this->txManagedDepth = 0;
        $this->txDoomed = false;
        $this->txDoomReason = '';
    }
}
