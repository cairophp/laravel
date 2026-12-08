<?php

declare(strict_types=1);

namespace Cairo\Laravel\Database;

use PDO;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * What a request left on a pooled SQLite connection. The pool rolls back a
 * transaction left open and SQLiteSettings sets the config's settings again,
 * but a SQLite connection holds more that the next request would find:
 * temporary tables, views and triggers, attached databases, the SQL functions
 * and collations that PHP code added, every other setting (query_only), and
 * PDO's own attributes (which errors throw). Not all of it can be taken back
 * (PDO removes no function), so nothing is: a connection that is not as the
 * pool opened it is refused, the pool closes it, and the next request opens a
 * new one, as it would without a pool.
 *
 * SQLite itself is asked, so nothing depends on how a request reached the
 * connection, with one exception: a SQLitePdo says itself whether a function
 * was added, because SQLite's answer is the list of all its functions. Not
 * seen: what last_insert_rowid() and changes() return, as with any pool, and
 * on a connection that is no SQLitePdo a function that replaces one of
 * SQLite's own extension functions (FTS, R-Tree) under the same name and
 * argument count.
 */
final class SQLiteLeftovers
{
    /**
     * The settings of a connection that Laravel's config need not name: what statements
     * may do, what they return, how the file is held and written, memory and speed.
     */
    private const SETTINGS = [
        'query_only', 'foreign_keys', 'defer_foreign_keys', 'ignore_check_constraints', 'recursive_triggers',
        'trusted_schema', 'writable_schema', 'legacy_alter_table', 'cell_size_check',
        'reverse_unordered_selects', 'full_column_names', 'short_column_names', 'count_changes',
        'locking_mode', 'journal_mode', 'synchronous', 'secure_delete', 'journal_size_limit', 'max_page_count',
        'fullfsync', 'checkpoint_fullfsync', 'wal_autocheckpoint', 'busy_timeout',
        'cache_size', 'cache_spill', 'temp_store', 'mmap_size', 'automatic_index', 'threads', 'analysis_limit',
    ];

    private const ATTRIBUTES = [
        'PDO::ATTR_ERRMODE' => PDO::ATTR_ERRMODE,
        'PDO::ATTR_CASE' => PDO::ATTR_CASE,
        'PDO::ATTR_ORACLE_NULLS' => PDO::ATTR_ORACLE_NULLS,
        'PDO::ATTR_STRINGIFY_FETCHES' => PDO::ATTR_STRINGIFY_FETCHES,
        'PDO::ATTR_DEFAULT_FETCH_MODE' => PDO::ATTR_DEFAULT_FETCH_MODE,
        'PDO::ATTR_STATEMENT_CLASS' => PDO::ATTR_STATEMENT_CLASS,
    ];

    /** @var WeakMap<PDO, array<string, string>|string> how each connection was when opened, or why SQLite did not say */
    private WeakMap $opened;

    public function __construct()
    {
        $this->opened = new WeakMap();
    }

    /** A connection the pool has just opened, as Laravel's connector left it. */
    public function opened(PDO $pdo): PDO
    {
        try {
            $this->opened[$pdo] = $this->state($pdo);
        } catch (Throwable $e) {
            $this->opened[$pdo] = $e->getMessage();   // refuse() then has the pool close it after its first request
        }
        return $pdo;
    }

    /**
     * Throws for a connection that is not as it was opened, which has its pool close it.
     *
     * @throws RuntimeException
     */
    public function refuse(PDO $pdo): void
    {
        if (method_exists($pdo, 'setAuthorizer')) {
            $pdo->setAuthorizer(null);   // PDO does not say whether a request set one
        }
        $opened = $this->opened[$pdo] ?? 'the pool did not open it';
        if (is_string($opened)) {
            throw new RuntimeException("SQLite does not say what a request left on its connection ({$opened})");
        }
        $left = array_keys(array_diff_assoc($this->state($pdo), $opened));
        if ($left !== []) {
            throw new RuntimeException('a request left its SQLite connection changed: ' . implode(', ', $left));
        }
    }

    /**
     * @return array<string, string> by the name of what a request can leave
     * @throws Throwable when SQLite or PDO does not say
     */
    private function state(PDO $pdo): array
    {
        $state = [];
        foreach (self::ATTRIBUTES as $name => $attribute) {
            $value = $pdo->getAttribute($attribute);
            $state[$name] = (string) (is_array($value) ? $value[0] : $value);
        }
        // SQLite lists the temporary database, always the second, from the first statement that named it.
        $databases = $this->answer($pdo, 'pragma database_list');
        $state['attached databases'] = str_replace(';1,temp,', '', $databases);
        $state['temporary tables'] = $databases === $state['attached databases']
            ? '0'
            : $this->answer($pdo, 'select count(*) from sqlite_temp_master');
        $state['SQL functions'] = $pdo instanceof SQLitePdo
            ? ($pdo->added() ? 'added' : '')
            : $this->answer($pdo, 'select count(*), total(narg), total(flags) from pragma_function_list where builtin = 0');
        $state['collations'] = $this->answer($pdo, 'pragma collation_list');
        // "pragma case_sensitive_like", which has no value to ask for, replaces like().
        $state['case_sensitive_like'] = $this->answer($pdo, "select 'a' like 'A'");
        foreach (self::SETTINGS as $setting) {
            $state[$setting] = $this->answer($pdo, "pragma {$setting}");
        }
        return $state;
    }

    /** What SQLite answers, as one string. */
    private function answer(PDO $pdo, string $sql): string
    {
        $statement = $pdo->query($sql);
        if ($statement === false) {   // a request turned PDO's exceptions off
            throw new RuntimeException("it does not answer \"{$sql}\"");
        }
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as $row) {
            $rows[] = implode(',', $row);
        }
        return implode(';', $rows);
    }
}
