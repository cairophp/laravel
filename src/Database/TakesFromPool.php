<?php

declare(strict_types=1);

namespace Cairo\Laravel\Database;

use Cairo\Context;
use Cairo\Pool;
use Closure;
use Illuminate\Database\DatabaseTransactionsManager;
use PDO;
use stdClass;

/**
 * A Laravel connection that owns no PDO: it takes one from a pool of the
 * thread when it needs it, as a query on Go's sql.DB does. The connection
 * object is what Laravel knows (its grammar, its events, its count of open
 * transactions), and it belongs to one app; the PDO under it is the
 * request's, from the pool, and goes back when the request ends, or with
 * $perStatement after each statement that no transaction holds.
 *
 * The tasks of a request share the connection object, and each has a PDO of
 * its own. So what the object knows of that PDO is each task's own too: with
 * one count of open transactions for all of them, the transaction of a task
 * began as a savepoint in another's, on a PDO that was in none, and what the
 * task then committed was not. While there is a pool the object has no such
 * properties, and Laravel's code, which reads and writes them between its
 * waits, finds those of the task that runs through __get() and __set().
 *
 * For the classes that extend Laravel's connections here; without a pool
 * (takeFrom() was not called, or a PDO was set by hand) it is Laravel's own.
 */
trait TakesFromPool
{
    private ?Pool $writePool = null;
    private ?Pool $readPool = null;
    private bool $perStatement = false;

    /**
     * With a pool, what each task's PDO is in: the properties of Laravel's connection that
     * tell of it, and `cursors`, those still read (their statement lives on the PDO).
     *
     * @var OfEachTask<stdClass>|null
     */
    private ?OfEachTask $tasks = null;

    /** With a pool, the app's record of transactions (db.transactions). */
    private ?DatabaseTransactionsManager $record = null;

    /** @internal */
    public function takeFrom(Pool $pool, bool $perStatement): static
    {
        $this->writePool = $pool;
        $this->perStatement = $perStatement;
        $this->record = $this->transactionsManager;
        unset($this->transactionsManager);
        $first = ['cursors' => 0];
        // The last two (which PDO a statement ran on, the id of a row) not in every Laravel or driver.
        foreach (['transactions', 'latestPdoTypeRetrieved', 'lastInsertId'] as $name) {
            if (property_exists($this, $name)) {
                $first[$name] = $this->{$name};
                unset($this->{$name});
            }
        }
        // By the pool, which has one PDO for a task: a time slice can end while Laravel makes the
        // connection, the task that runs then makes one too, and both are of the same PDO.
        $this->tasks = new OfEachTask(static fn (): stdClass => (object) $first, $pool);
        return $this;
    }

    /** @internal a property that takeFrom() took off the object */
    public function __get(string $name): mixed
    {
        if ($this->tasks === null) {
            return $this->{$name};
        }
        if ($name === 'transactionsManager') {
            return $this->record instanceof TransactionsOfTasks ? $this->record->ofTask() : $this->record;
        }
        return $this->tasks->mine()->{$name};
    }

    /** @internal */
    public function __set(string $name, mixed $value): void
    {
        if ($this->tasks === null) {
            $this->{$name} = $value;
        } elseif ($name === 'transactionsManager') {
            $this->record = $value;
        } else {
            $this->tasks->mine()->{$name} = $value;
        }
    }

    /** From here on the connection is Laravel's own, with the properties Laravel gave it. */
    private function leavePool(): void
    {
        $record = $this->record;
        $mine = (array) $this->tasks->mine();
        $this->writePool = $this->readPool = $this->tasks = $this->record = null;
        foreach (['transactionsManager' => $record] + $mine as $name => $value) {
            if (property_exists($this, $name)) {
                $this->{$name} = $value;
            }
        }
    }

    public function getPdo()
    {
        if ($this->writePool === null) {
            return parent::getPdo();
        }
        $this->tasks->mine()->latestPdoTypeRetrieved = 'write';
        return $this->writePool->get();
    }

    public function getReadPdo()
    {
        if ($this->writePool === null) {
            return parent::getReadPdo();
        }
        $mine = $this->tasks->mine();
        if ($this->readPool === null || $mine->transactions > 0 || $this->readOnWriteConnection
            || ($this->recordsModified && $this->getConfig('sticky'))) {
            return $this->getPdo();
        }
        $mine->latestPdoTypeRetrieved = 'read';
        return $this->readPool->get();
    }

    /** A PDO set by hand is the connection's own: the pool is left. */
    public function setPdo($pdo)
    {
        if ($pdo instanceof PDO && $this->writePool !== null) {
            $this->leavePool();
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

    /** Drops this task's connection; the next statement takes another from the pool. */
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

    public function commit()
    {
        parent::commit();
        $this->giveBack();
    }

    public function rollBack($toLevel = null)
    {
        parent::rollBack($toLevel);
        $this->giveBack();
    }

    /** Waits for the task's own transaction, or for one on a connection without a pool. */
    public function afterCommit($callback)
    {
        return $this->record === null ? parent::afterCommit($callback) : $this->record->addCallback($callback);
    }

    public function afterRollBack($callback)
    {
        return $this->record === null ? parent::afterRollBack($callback) : $this->record->addCallbackForRollback($callback);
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
        $mine = $this->tasks?->mine();
        if ($mine === null) {
            yield from parent::cursor($query, $bindings, $useReadPdo, $fetchUsing);
            return;
        }
        $mine->cursors++;
        try {
            yield from parent::cursor($query, $bindings, $useReadPdo, $fetchUsing);
        } finally {
            $mine->cursors--;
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
        if ($this->tasks === null || (!$this->perStatement && Context::current()->requestId !== 0)) {
            return;
        }
        $mine = $this->tasks->mine();
        if ($mine->transactions === 0 && $mine->cursors === 0) {
            $this->writePool->put();
            $this->readPool?->put();
        }
    }
}
