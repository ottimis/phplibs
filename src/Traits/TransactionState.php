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
 * errore registra SUBITO la diagnostica (codice, SQLSTATE, messaggio: prima
 * di qualsiasi altra operazione, che la cancellerebbe) e la classifica dai
 * soli codici (TX_FAILURE):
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
 * Chi usa il trait fornisce le tre operazioni reali, la lettura della
 * diagnostica del driver, la classificazione (classifyFailure()) e fa passare
 * OGNI statement da runStatement().
 */
trait TransactionState
{
    private bool $txOpen = false;
    private int $txManagedDepth = 0;
    private bool $txDoomed = false;
    private string $txDoomReason = '';
    /** Transazione legacy forse chiusa dal server: codice dell'errore che l'ha resa incerta. */
    private ?string $txUncertainAfter = null;
    /** Diagnostica dell'ultimo statement fallito, catturata al momento dell'errore. */
    private ?array $lastFailure = null;

    /** BEGIN reale. */
    abstract protected function realBegin(): void;

    /** COMMIT reale: false se il driver segnala il fallimento senza eccezione. */
    abstract protected function realCommit(): bool;

    /** ROLLBACK reale. */
    abstract protected function realRollback(): void;

    /** [codice driver, SQLSTATE] correnti del driver ('' se nessun errore). */
    abstract protected function driverErrorCodes(): array;

    /** Messaggio d'errore corrente del driver ('' se nessun errore). */
    abstract protected function driverErrorMessage(): string;

    /** Effetto dell'errore sulla transazione aperta, dai soli codici, senza interrogare il server. */
    abstract protected function classifyFailure(string $driverCode, string $sqlState): TX_FAILURE;

    /**
     * Messaggio d'errore dell'ultimo statement fallito, catturato al momento
     * dell'errore (nessuna operazione successiva della libreria lo altera);
     * fuori dagli statement quello corrente del driver.
     */
    public function error(): string
    {
        return $this->lastFailure['message'] ?? $this->driverErrorMessage();
    }

    /**
     * [codice driver, SQLSTATE] dell'ultimo statement fallito, catturati al
     * momento dell'errore; fuori dagli statement quelli correnti del driver.
     *
     * @return array{0: string, 1: string}
     */
    public function lastErrorCodes(): array
    {
        return $this->lastFailure !== null
            ? [$this->lastFailure['code'], $this->lastFailure['state']]
            : $this->driverErrorCodes();
    }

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
        $this->lastFailure = null;
        try {
            $result = $exec();
        } catch (\mysqli_sql_exception|\PDOException $e) {
            // Diagnostica catturata prima di qualsiasi altra operazione
            [$code, $state] = DbQueryException::codesOf($e);
            $this->lastFailure = ['code' => $code, 'state' => $state, 'message' => $e->getMessage()];
            $this->statementFailed($code, $state);
            if ($this->txManagedDepth > 0) {
                throw DbQueryException::fromCodes($code, $state, sql: $sql);
            }
            throw $e;
        }
        if ($result === false) {
            [$code, $state] = $this->driverErrorCodes();
            $this->lastFailure = ['code' => $code, 'state' => $state, 'message' => $this->driverErrorMessage()];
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
        $effect = $this->classifyFailure($code, $state);
        if ($this->txManagedDepth > 0) {
            $this->markRollbackOnly(match ($effect) {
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
        $this->lastFailure = null;
        // Legacy: il BEGIN annidato resta quello di sempre; dopo, sul server
        // c'è certamente una transazione aperta
        $this->realBegin();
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
        $this->lastFailure = null;   // da qui error() torna a riflettere il driver, come prima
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
        $this->lastFailure = null;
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
        if ($this->txOpen && $this->txUncertainAfter !== null) {
            // Né BEGIN (commit implicito se è ancora aperta) né join (autocommit se è chiusa)
            throw new DbQueryException(
                'BEGIN',
                detail: 'the previous transaction may still be open after error ' . $this->txUncertainAfter
                    . ': end it with commitTransaction() or rollbackTransaction() before transaction()'
            );
        }
        $this->lastFailure = null;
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

        $this->lastFailure = null;
        try {
            $ok = $this->realCommit();
        } catch (Throwable $e) {
            $this->rollbackQuietly();
            throw DbQueryException::fromThrowable($e, 'COMMIT');
        }
        if (!$ok) {
            [$code, $state] = $this->driverErrorCodes();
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
        $this->txUncertainAfter = null;
        $this->txOpen = false;
        $this->txManagedDepth = 0;
        $this->txDoomed = false;
        $this->txDoomReason = '';
    }
}
