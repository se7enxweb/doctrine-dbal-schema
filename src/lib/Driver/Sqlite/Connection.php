<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\DoctrineSchema\Driver\Sqlite;

use Doctrine\DBAL\Driver\PDO\Connection as DoctrineConnection;
use Doctrine\DBAL\Driver\PDO\Exception;
use EzSystems\DoctrineSchema\Database\Sqlite\HeldBySameProcessException;
use EzSystems\DoctrineSchema\Database\Sqlite\LocalDisk;
use EzSystems\DoctrineSchema\Database\Sqlite\ProcessLocks;
use EzSystems\DoctrineSchema\Database\Sqlite\SqliteSettings;
use EzSystems\DoctrineSchema\Database\Sqlite\StatementKind;
use EzSystems\DoctrineSchema\Database\Sqlite\WriterGate;
use PDO;
use PDOException;
use PDOStatement;
use ReturnTypeWillChange;

use const PHP_VERSION_ID;

/**
 * A SQLite connection for several processes that save at the same time.
 *
 * PDO starts a transaction with a plain BEGIN, which takes the write lock only at the first write. When the transaction
 * has read before and another process has written since, SQLite refuses that write at once, however long the busy
 * timeout is. This connection starts with BEGIN IMMEDIATE: it waits at the start, where nothing is lost, and what has
 * started can be written to the end.
 *
 * The BEGIN IMMEDIATE is sent with the first statement of the transaction, whether that reads or writes. Until then the
 * transaction does not hold up anybody. It must not wait for the first write: what was read before could be out of date.
 *
 * BEGIN, COMMIT and ROLLBACK are sent as SQL because PDO before PHP 8.4 only knows the transactions it began itself.
 * Doctrine calls beginTransaction() for the outermost level only; the levels within are savepoints, which pass through.
 */
final class Connection extends DoctrineConnection
{
    private const SQLITE_BUSY = 5;
    private const SQLITE_READONLY = 8;
    private const SQLITE_CANTOPEN = 14;

    /** Another process has written since this connection's unfinished read began; waiting never ends it. */
    private const SQLITE_BUSY_SNAPSHOT = 517;

    /** PDO::SQLITE_ATTR_EXTENDED_RESULT_CODES, a constant deprecated since PHP 8.5 */
    private const ATTR_EXTENDED_RESULT_CODES = 1002;

    /** How long a writer waits before it looks for the reason, in seconds. */
    private const FIRST_WAIT = 0.05;

    /** How long the change to WAL mode may wait for the other connections, in seconds. */
    private const WAL_CHANGE_WAIT = 0.2;

    /** @var string */
    private $database;

    /** @var SqliteSettings */
    private $settings;

    /** @var WriterGate */
    private $gate;

    /** @var int */
    private $pid;

    /** @var bool whether the project asked for extended result codes itself */
    private $extendedCodes;

    /** @var float the busy timeout of single statements, in seconds */
    private $statementWait;

    /** @var int the busy timeout SQLite has now, in milliseconds */
    private $busyTimeout = -1;

    /** @var bool whether a transaction of beginTransaction() is open */
    private $active = false;

    /** @var bool whether that transaction has not had a statement yet, so that SQLite does not know of it */
    private $pending = false;

    /** @var string|null the savepoint that opened a transaction outside beginTransaction(), '' for a BEGIN sent as SQL */
    private $openedBySql;

    /** @var string|null why the transaction is over although the caller has not rolled it back yet */
    private $aborted;

    /**
     * @param string|null $user
     * @param string|null $password
     * @param array<int, mixed> $options
     * @param string $database the database file, all links resolved
     *
     * @throws Exception
     */
    public function __construct(
        string $dsn,
        $user,
        $password,
        array $options,
        string $database,
        SqliteSettings $settings,
        LocalDisk $localDisk
    ) {
        parent::__construct($dsn, $user, $password, $options);

        $this->database = $database;
        $this->settings = $settings;
        $this->gate = new WriterGate($database, $settings->getLockDirectory());
        $this->pid = (int)getmypid();
        $this->extendedCodes = !empty($options[self::ATTR_EXTENDED_RESULT_CODES]);
        $this->statementWait = isset($options[PDO::ATTR_TIMEOUT])
            ? (float)$options[PDO::ATTR_TIMEOUT]
            : $settings->getStatementWait();

        try {
            $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [Statement::class, []]);
            $this->setBusyTimeout($this->statementWait);
        } catch (PDOException $e) {
            throw Exception::new($e);
        }

        $this->useWal($database, $localDisk);
    }

    public function __destruct()
    {
        // A forked child has a copy of this object; the transaction belongs to the parent
        if ($this->active && !$this->pending && $this->pid === getmypid()) {
            try {
                PDO::exec('ROLLBACK');
            } catch (PDOException $e) {
                // closing the database rolls back as well
            }
        }

        $this->gate->release();
    }

    /**
     * @param string $sql
     *
     * @return int
     */
    #[ReturnTypeWillChange]
    public function exec($sql)
    {
        return (int)$this->run(StatementKind::of($sql), function () use ($sql): int {
            return (int)parent::exec($sql);
        }, $sql);
    }

    /**
     * @param string $sql
     * @param array<int, int> $driverOptions
     *
     * @return PDOStatement
     */
    #[ReturnTypeWillChange]
    public function prepare(
        $sql,
        $driverOptions = []
    ) {
        $statement = parent::prepare($sql, $driverOptions);
        if ($statement instanceof Statement) {
            $statement->setConnection($this);
        }

        return $statement;
    }

    /**
     * @param mixed ...$fetchModeArgs
     *
     * @return PDOStatement
     */
    #[ReturnTypeWillChange]
    public function query(
        ?string $query = null,
        ?int $fetchMode = null,
        ...$fetchModeArgs
    ) {
        $arguments = func_get_args();
        $statement = $this->run(StatementKind::of((string)$query), function () use ($arguments): PDOStatement {
            return parent::query(...$arguments);
        }, (string)$query);

        if (!$statement instanceof PDOStatement) {
            throw self::failure('the statement was not run: ' . $this->aborted, 0);
        }

        if ($statement instanceof Statement) {
            $statement->setConnection($this);
        }

        return $statement;
    }

    /**
     * @return bool
     */
    #[ReturnTypeWillChange]
    public function beginTransaction()
    {
        if ($this->active) {
            throw self::failure('There is already an active transaction', 0);
        }

        $this->aborted = null;
        $this->active = true;
        $this->pending = true;

        return true;
    }

    /**
     * @return bool
     */
    #[ReturnTypeWillChange]
    public function commit()
    {
        if ($this->aborted !== null) {
            throw $this->abortedFailure();
        }

        if (!$this->active) {
            throw self::failure('There is no active transaction', 0);
        }

        if ($this->pending) {
            $this->active = $this->pending = false;

            return true;
        }

        try {
            $this->retryWhileBusy(microtime(true) + $this->settings->getTransactionWait(), function (): void {
                parent::exec('COMMIT');
            });
        } catch (PDOException $e) {
            // SQLite keeps the transaction, and with it the write lock, open after a COMMIT that failed
            $this->aborted = $e->getMessage();
            $this->end();

            throw $e;
        }

        $this->active = false;
        $this->gate->release();

        return true;
    }

    /**
     * @return bool
     */
    #[ReturnTypeWillChange]
    public function rollBack()
    {
        if ($this->aborted !== null) {
            $this->aborted = null;

            return true;
        }

        if (!$this->active) {
            throw self::failure('There is no active transaction', 0);
        }

        if ($this->pending) {
            $this->active = $this->pending = false;

            return true;
        }

        $this->end();

        return true;
    }

    /**
     * @return bool
     */
    #[ReturnTypeWillChange]
    public function inTransaction()
    {
        return $this->active || $this->openedBySql !== null;
    }

    /**
     * Runs a statement the way its kind needs.
     *
     * @internal for this driver's statements
     *
     * @param string $kind one of the constants of {@see StatementKind}
     * @param callable(): mixed $execute
     *
     * @return mixed
     *
     * @throws Exception
     */
    public function run(
        string $kind,
        callable $execute,
        string $sql
    ) {
        if ($this->aborted !== null && $kind !== StatementKind::READ) {
            if ($kind === StatementKind::ROLLBACK_TO) {
                // rolled back already, together with the whole transaction
                return 0;
            }

            if ($kind === StatementKind::END && stripos($sql, 'ROLLBACK') !== false) {
                $this->aborted = null;

                return 0;
            }

            throw $this->abortedFailure();
        }

        if ($this->pending) {
            $this->startPending();
        }

        if ($kind === StatementKind::WRITE && !$this->inTransaction()) {
            return $this->runSingleWrite($execute);
        }

        try {
            $result = $execute();
        } catch (PDOException $e) {
            $this->noticeEndedTransaction($e);

            throw $e;
        }

        $this->noticeTransactionSql($kind, $sql);

        return $result;
    }

    /**
     * @throws Exception
     */
    private function startPending(): void
    {
        $this->pending = false;
        try {
            $this->start();
        } catch (PDOException $e) {
            // For Doctrine the transaction is open: what follows must not be written piece by piece
            $this->active = false;
            $this->aborted = $e->getMessage();
            $this->gate->release();

            throw $e;
        }
    }

    private function start(): void
    {
        $wait = $this->settings->getTransactionWait();
        $deadline = microtime(true) + $wait;
        $this->queueUp($deadline, sprintf('the transaction could not start within %s s', $wait));

        try {
            $this->takeWriteLock($deadline, function (): void {
                parent::exec('BEGIN IMMEDIATE');
            });
        } catch (PDOException $e) {
            $code = self::primaryCode($e);
            if ($code === self::SQLITE_READONLY || $code === self::SQLITE_CANTOPEN) {
                // A database this process may only read: a transaction that reads works as before
                $this->gate->release();
                parent::exec('BEGIN');

                return;
            }

            if ($code === self::SQLITE_BUSY && !$this->isExplained($e)) {
                throw self::failure(sprintf(
                    'database is locked: the transaction could not start within %s s, other writers were busy all '
                    . 'that time; nothing was written',
                    $wait
                ));
            }

            throw $e;
        }
    }

    /**
     * Ends the open transaction without keeping anything of it.
     */
    private function end(): void
    {
        $this->active = false;
        try {
            parent::exec('ROLLBACK');
        } catch (PDOException $e) {
            // SQLite ends a transaction itself after some errors, for example a full disk
            if (strpos($e->getMessage(), 'no transaction is active') === false) {
                throw $e;
            }
        } finally {
            $this->gate->release();
        }
    }

    /**
     * @param callable(): mixed $execute
     *
     * @return mixed
     */
    private function runSingleWrite(callable $execute)
    {
        $deadline = microtime(true) + $this->statementWait;
        $this->queueUp($deadline, sprintf('the statement waited %s s for other writers and was not run', $this->statementWait));

        try {
            return $this->takeWriteLock($deadline, $execute);
        } finally {
            $this->gate->release();
        }
    }

    /**
     * Tries for a moment first: an Exponential without a writer queue may have a transaction open in this same process.
     *
     * @param callable(): mixed $execute
     *
     * @return mixed
     */
    private function takeWriteLock(
        float $deadline,
        callable $execute
    ) {
        try {
            return $this->retryWhileBusy(min($deadline, microtime(true) + self::FIRST_WAIT), $execute);
        } catch (PDOException $e) {
            if (self::primaryCode($e) !== self::SQLITE_BUSY || $this->isExplained($e)) {
                throw $e;
            }

            if (ProcessLocks::hasWriterOn($this->database)) {
                throw $this->heldBySameProcessFailure();
            }
        }

        return $this->retryWhileBusy($deadline, $execute);
    }

    private function queueUp(
        float $deadline,
        string $timeoutMessage
    ): void {
        try {
            $mayGoOn = $this->gate->acquire($deadline);
        } catch (HeldBySameProcessException $e) {
            throw $this->heldBySameProcessFailure();
        }

        if (!$mayGoOn) {
            throw self::failure('database is locked: ' . $timeoutMessage . '; nothing was written');
        }
    }

    /**
     * SQLite's busy timeout does most of the waiting. It does not apply to every lock (the recovery of the WAL file for
     * example is reported at once), so a statement is tried again until $deadline.
     *
     * @param callable(): mixed $execute
     *
     * @return mixed
     */
    private function retryWhileBusy(
        float $deadline,
        callable $execute
    ) {
        $tries = $snapshots = 0;
        try {
            while (true) {
                $left = $deadline - microtime(true);
                // set only when it matters: right after the start the usual timeout is as good
                if ($left < 0.9 * $this->statementWait) {
                    $this->setBusyTimeout(max(0.001, $left));
                }

                try {
                    return $execute();
                } catch (PDOException $e) {
                    if (self::primaryCode($e) !== self::SQLITE_BUSY) {
                        throw $e;
                    }

                    $snapshots = PHP_VERSION_ID < 70400 && $this->isWriteLockFree() ? $snapshots + 1 : 0;
                    if (($e->errorInfo[1] ?? 0) === self::SQLITE_BUSY_SNAPSHOT || $snapshots === 3) {
                        throw self::failure(
                            'database is locked: this connection has not finished reading an earlier result, and '
                            . 'another process has written since; fetch all rows or free the result first. Nothing '
                            . 'was written',
                            self::SQLITE_BUSY_SNAPSHOT
                        );
                    }

                    if (microtime(true) >= $deadline) {
                        throw $e;
                    }

                    // Only the extended code tells a lock that ends from one that does not
                    $this->setAttribute(self::ATTR_EXTENDED_RESULT_CODES, true);
                    usleep((2 << min(4, $tries++)) * random_int(750, 1250));
                }
            }
        } finally {
            if ($tries > 0 && !$this->extendedCodes) {
                $this->setAttribute(self::ATTR_EXTENDED_RESULT_CODES, false);
            }

            $this->setBusyTimeout($this->statementWait);
        }
    }

    /**
     * PDO before PHP 7.4 has no extended result codes. When others can take the lock again and again and only this
     * connection cannot, its own unfinished read is the reason.
     */
    private function isWriteLockFree(): bool
    {
        try {
            $other = new PDO('sqlite:' . $this->database, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 0,
            ]);
            $other->exec('BEGIN IMMEDIATE');
            $other->exec('ROLLBACK');
        } catch (PDOException $e) {
            return false;
        }

        return true;
    }

    private function setBusyTimeout(float $seconds): void
    {
        $milliseconds = (int)round($seconds * 1000);
        if ($milliseconds !== $this->busyTimeout) {
            PDO::exec('PRAGMA busy_timeout = ' . $milliseconds);
            $this->busyTimeout = $milliseconds;
        }
    }

    /**
     * Follows the transactions that are begun and ended by SQL, not by beginTransaction().
     */
    private function noticeTransactionSql(
        string $kind,
        string $sql
    ): void {
        if ($kind === StatementKind::BEGIN) {
            $this->openedBySql = '';
        } elseif ($kind === StatementKind::END) {
            $this->openedBySql = null;
            $this->active = false;
            $this->gate->release();
        } elseif ($kind === StatementKind::SAVEPOINT && !$this->inTransaction()) {
            $this->openedBySql = self::savepointName($sql);
        } elseif ($kind === StatementKind::RELEASE && $this->openedBySql === self::savepointName($sql)) {
            $this->openedBySql = null;
        }
    }

    private static function savepointName(string $sql): string
    {
        return preg_match('/(\S+?)[\s;]*$/', $sql, $match) === 1 ? strtolower($match[1]) : '';
    }

    /**
     * SQLite ends the whole transaction itself after some errors, for example a full disk. The statements that follow
     * would then be written one by one, each for good.
     */
    private function noticeEndedTransaction(PDOException $e): void
    {
        if (!$this->active || $this->isTransactionOpen()) {
            return;
        }

        $this->active = false;
        $this->aborted = $e->getMessage();
        $this->gate->release();
    }

    private function isTransactionOpen(): bool
    {
        if (PHP_VERSION_ID >= 80400) {
            return PDO::inTransaction();
        }

        // Older versions of PDO do not ask SQLite; a second BEGIN is refused within a transaction and changes nothing
        try {
            PDO::exec('BEGIN');
        } catch (PDOException $e) {
            return true;
        }

        PDO::exec('ROLLBACK');

        return false;
    }

    /**
     * Changes a database that is still in the older rollback mode to WAL, once: the mode is kept in the file. Readers
     * and the writer then no longer block each other. Whatever stands against it leaves the database as it is.
     */
    private function useWal(
        string $database,
        LocalDisk $localDisk
    ): void {
        $setting = $this->settings->getWal();
        if ($setting === SqliteSettings::WAL_OFF) {
            return;
        }

        try {
            $result = PDO::query('PRAGMA journal_mode');
            $mode = $result !== false ? strtolower((string)$result->fetchColumn()) : '';
            $result = null;
            if (!in_array($mode, ['delete', 'truncate', 'persist'], true)) {
                return;
            }

            // An empty file is a database that is only being created
            clearstatcache(true, $database);
            if ((int)@filesize($database) === 0
                || !is_writable($database)
                || !is_writable(dirname($database))
                || ($setting === SqliteSettings::WAL_AUTO && !$localDisk->contains($database))
            ) {
                return;
            }

            if ($this->gate->acquire(microtime(true))) {
                $this->setBusyTimeout(self::WAL_CHANGE_WAIT);
                PDO::exec('PRAGMA journal_mode = WAL');
            }
        } catch (PDOException | HeldBySameProcessException $e) {
            // in use right now, or not a database: the next connection tries again
        } finally {
            $this->gate->release();
            $this->setBusyTimeout($this->statementWait);
        }
    }

    private static function primaryCode(PDOException $e): int
    {
        return (int)($e->errorInfo[1] ?? 0) & 0xff;
    }

    /**
     * Whether the message says more than SQLite's own "database is locked".
     */
    private function isExplained(PDOException $e): bool
    {
        return strpos($e->getMessage(), 'database is locked: ') !== false;
    }

    private function heldBySameProcessFailure(): Exception
    {
        return self::failure(
            'database is locked: another connection of this same process has a transaction open on this database, '
            . 'so waiting could never end; finish that transaction first. Nothing was written'
        );
    }

    private function abortedFailure(): Exception
    {
        return self::failure(
            'the transaction is over and must be rolled back before anything else is written; it ended with: '
            . $this->aborted,
            0
        );
    }

    private static function failure(
        string $message,
        int $code = self::SQLITE_BUSY
    ): Exception {
        $exception = new PDOException($message);
        $exception->errorInfo = ['HY000', $code, $message];

        return Exception::new($exception);
    }
}
