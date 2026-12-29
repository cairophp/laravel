<?php

declare(strict_types=1);

namespace Cairo\Laravel\Database;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseTransactionsManager;

/**
 * Laravel's record of the transactions that are open (db.transactions),
 * which holds what waits for their commit: DB::afterCommit(), a job's or an
 * event's "after commit". A task's transactions on pooled connections are
 * its own, so the record of them is too (ofTask()): what one task has wait
 * for its commit is not lost when another rolls back. Connections without
 * a pool are the one session of all tasks, and share this record itself.
 */
final class TransactionsOfTasks extends DatabaseTransactionsManager
{
    /** @var OfEachTask<DatabaseTransactionsManager> */
    private readonly OfEachTask $tasks;

    public function __construct()
    {
        parent::__construct();
        $this->tasks = new OfEachTask(static fn () => new DatabaseTransactionsManager());
    }

    /** Has $laravel use it; a manager that the app named itself stays. */
    public static function install(Application $laravel): void
    {
        $laravel->extend('db.transactions', static fn (object $manager): object =>
            $manager::class === DatabaseTransactionsManager::class ? new self() : $manager);
    }

    /** The record of what the running task has open on pooled connections. */
    public function ofTask(): DatabaseTransactionsManager
    {
        return $this->tasks->mine();
    }

    /** What waits for a commit waits for the running task's own transaction, where it has one. */
    public function callbackApplicableTransactions()
    {
        $own = $this->ofTask()->callbackApplicableTransactions();
        return $own->isNotEmpty() ? $own : parent::callbackApplicableTransactions();
    }

    public function getPendingTransactions()
    {
        return parent::getPendingTransactions()->concat($this->ofTask()->getPendingTransactions());
    }

    public function getCommittedTransactions()
    {
        return parent::getCommittedTransactions()->concat($this->ofTask()->getCommittedTransactions());
    }
}
