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
 * Lo stato segue quello che è successo davvero nel database: ogni statement
 * passa da runStatement(), che su errore chiede al driver se il server ha
 * chiuso la transazione (deadlock, connessione persa, ...). Se sì, una
 * transazione legacy risulta chiusa (una transaction() successiva fa il suo
 * BEGIN invece di unirsi a una transazione che non esiste più e lavorare in
 * autocommit); una gestita resta condannata fino al rollback.
 *
 * Chi usa il trait fornisce le tre operazioni reali, la classificazione degli
 * errori (serverEndedTransaction()) e fa passare OGNI statement da
 * runStatement().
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

    /**
     * Il server ha chiuso la transazione in corso con questo errore? (es.
     * deadlock, connessione persa). Deciso solo da codice e SQLSTATE.
     */
    abstract protected function serverEndedTransaction(string $driverCode, string $sqlState): bool;

    /**
     * Unico percorso di esecuzione degli statement: rifiuta le query su una
     * transazione condannata, aggiorna lo stato su ogni errore (anche fuori da
     * transaction()) e, in modalità gestita, trasforma l'errore in
     * DbQueryException. Fuori da transaction() l'esito resta quello del driver
     * (eccezione originale o false).
     *
     * @param callable(): mixed $exec chiamata al driver; false = errore senza eccezione
     */
    protected function runStatement(string $sql, callable $exec): mixed
    {
        $this->guardQuery($sql);
        try {
            $result = $exec();
        } catch (\mysqli_sql_exception|\PDOException $e) {
            [$code, $state] = DbQueryException::codesOf($e);
            $this->statementFailed($code, $state);
            if ($this->txManagedDepth > 0) {
                throw DbQueryException::fromCodes($code, $state, sql: $sql);
            }
            throw $e;
        }
        if ($result === false) {
            [$code, $state] = $this->lastErrorCodes();
            $this->statementFailed($code, $state);
            if ($this->txManagedDepth > 0) {
                throw DbQueryException::fromCodes($code, $state, sql: $sql);
            }
        }
        return $result;
    }

    private function statementFailed(string $code, string $state): void
    {
        $ended = $this->txOpen && $this->serverEndedTransaction($code, $state);
        if ($this->txManagedDepth > 0) {
            $this->markRollbackOnly($ended ? 'the server rolled back the transaction' : 'a query failed');
            return;
        }
        if ($ended) {
            // Legacy: il server non ha più una transazione aperta. Il codice
            // esistente continua come prima (le sue scritture vanno in
            // autocommit, come sempre dopo un deadlock); la libreria smette di
            // considerarla aperta, così una transaction() successiva apre la sua.
            $this->resetTransactionState();
        }
    }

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
            $e = DbQueryException::fromCodes($code, $state, 'COMMIT');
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
     * Chiamata da runStatement() prima di ogni statement: una transazione condannata non accetta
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
            detail: 'transaction aborted (' . $this->txDoomReason . '): rolled back, no further queries until it ends'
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
