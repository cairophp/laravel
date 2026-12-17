<?php

declare(strict_types=1);

namespace Cairo\Laravel\Database;

use Cairo\Context;
use Cairo\Pool;
use Closure;
use PDO;

/**
 * A Laravel connection that owns no PDO: it takes one from a pool of the
 * thread when it needs it, as a query on Go's sql.DB does. The connection
 * object is what Laravel knows (its grammar, its events, its count of open
 * transactions), and it belongs to one app; the PDO under it is the
 * request's, from the pool, and goes back when the request ends, or with
 * $perStatement after each statement that no transaction holds.
 *
 * For the classes that extend Laravel's connections here; without a pool
 * (takeFrom() was not called, or a PDO was set by hand) it is Laravel's own.
 */
trait TakesFromPool
{
    private ?Pool $writePool = null;
    private ?Pool $readPool = null;
    private bool $perStatement = false;

    /** Cursors that are still read: their statement lives on the connection. */
    private int $cursors = 0;

    /** The request whose transactions the count is of. */
    private int $countsFor = 0;

    /** Whether this Laravel notes which PDO a statement ran on (for its query events). */
    private bool $notesPdoType = false;

    /** @internal */
    public function takeFrom(Pool $pool, bool $perStatement): static
    {
        $this->writePool = $pool;
        $this->perStatement = $perStatement;
        $this->notesPdoType = property_exists($this, 'latestPdoTypeRetrieved');
        return $this;
    }

    public function getPdo()
    {
        if ($this->writePool === null) {
            return parent::getPdo();
        }
        $this->newRequest();
        if ($this->notesPdoType) {
            $this->latestPdoTypeRetrieved = 'write';
        }
        return $this->writePool->get();
    }

    public function getReadPdo()
    {
        if ($this->writePool === null) {
            return parent::getReadPdo();
        }
        $this->newRequest();
        if ($this->readPool === null || $this->transactions > 0 || $this->readOnWriteConnection
            || ($this->recordsModified && $this->getConfig('sticky'))) {
            return $this->getPdo();
        }
        if ($this->notesPdoType) {
            $this->latestPdoTypeRetrieved = 'read';
        }
        return $this->readPool->get();
    }

    /** A PDO set by hand is the connection's own: the pool is left. */
    public function setPdo($pdo)
    {
        if ($pdo instanceof PDO) {
            $this->writePool = $this->readPool = null;
        }
        return parent::setPdo($pdo);
    }

    public function setReadPdo($pdo)
    {
        if ($this->writePool !== null && $pdo instanceof Closure) {
            $this->readPool = DatabasePools::of($this->getConfig() + ['cairo.read' => true], $pdo);
        }
        return parent::setReadPdo($pdo);
    }

    /** Drops this request's connection; the next statement takes another from the pool. */
    public function disconnect()
    {
        if ($this->writePool === null) {
            parent::disconnect();
            return;
        }
        // Only after a transaction, as Laravel itself tells its manager: one
        // that is told of a connection that never began any keeps an entry
        // for it, and Laravel 12's then fails for the next connection.
        if ($this->transactions > 0) {
            $this->transactionsManager?->rollback($this->getName(), 0);
            $this->transactions = 0;
        }
        $this->writePool->discard();
        $this->readPool?->discard();
    }

    public function reconnect()
    {
        if ($this->writePool === null) {
            return parent::reconnect();
        }
        $this->disconnect();
        return $this->getPdo();
    }

    public function reconnectIfMissingConnection()
    {
        if ($this->writePool === null) {
            parent::reconnectIfMissingConnection();
        }
    }

    public function beginTransaction()
    {
        $this->newRequest();
        parent::beginTransaction();
    }

    public function commit()
    {
        $this->newRequest();
        parent::commit();
        $this->giveBack();
    }

    public function rollBack($toLevel = null)
    {
        $this->newRequest();
        parent::rollBack($toLevel);
        $this->giveBack();
    }

    public function transactionLevel()
    {
        $this->newRequest();
        return parent::transactionLevel();
    }

    public function transaction(Closure $callback, $attempts = 1)
    {
        try {
            return parent::transaction($callback, $attempts);
        } finally {
            $this->giveBack();
        }
    }

    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        $this->cursors++;
        try {
            yield from parent::cursor($query, $bindings, $useReadPdo, $fetchUsing);
        } finally {
            $this->cursors--;
            $this->giveBack();
        }
    }

    protected function run($query, $bindings, Closure $callback)
    {
        try {
            return parent::run($query, $bindings, $callback);
        } finally {
            $this->giveBack();
        }
    }

    /**
     * The PDO goes back to the pool once nothing holds it: with
     * $perStatement, and outside every request (an app that boots), where
     * nothing would end to give it back.
     */
    private function giveBack(): void
    {
        if ($this->writePool !== null && $this->transactions === 0 && $this->cursors === 0
            && ($this->perStatement || Context::current()->requestId === 0)) {
            $this->writePool->put();
            $this->readPool?->put();
        }
    }

    /**
     * An app serves one request after another with the same connection
     * object, and each gets its PDO from the pool: a transaction the last
     * request left open was rolled back with its PDO, so its count ends here.
     */
    private function newRequest(): void
    {
        if ($this->writePool === null) {
            return;
        }
        $request = Context::current()->requestId;
        if ($request === $this->countsFor) {
            return;
        }
        $this->countsFor = $request;
        if ($this->transactions > 0) {
            $this->transactionsManager?->rollback($this->getName(), 0);
            $this->transactions = 0;
        }
    }
}
