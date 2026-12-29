<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\DoctrineSchema\Database\Sqlite;

use const PHP_SAPI;

/**
 * How the SQLite driver waits and which journal mode it uses.
 *
 * The defaults are those of Exponential's own SQLite driver ([DatabaseSettings] SQLite* in its site.ini), so both
 * behave alike on a database they share.
 */
final class SqliteSettings
{
    /** Set to "off" (or 0, false, no, disabled), this environment variable gives back Doctrine's own driver. */
    public const ENV_SWITCH = 'EXP_SQLITE_DRIVER';

    public const WAL_AUTO = 'auto';
    public const WAL_ON = 'on';
    public const WAL_OFF = 'off';

    /** @var bool */
    private $enabled;

    /** @var string */
    private $wal;

    /** @var string */
    private $lockDirectory;

    /** @var int seconds */
    private $transactionWait;

    /** @var int seconds */
    private $cliTransactionWait;

    /** @var int milliseconds */
    private $statementWait;

    /** @var int milliseconds */
    private $cliStatementWait;

    public function __construct(
        bool $enabled = true,
        string $wal = self::WAL_AUTO,
        string $lockDirectory = '',
        int $transactionWait = 25,
        int $cliTransactionWait = 300,
        int $statementWait = 5000,
        int $cliStatementWait = 30000
    ) {
        $this->enabled = $enabled;
        $this->wal = $wal;
        $this->lockDirectory = $lockDirectory;
        $this->transactionWait = $transactionWait;
        $this->cliTransactionWait = $cliTransactionWait;
        $this->statementWait = $statementWait;
        $this->cliStatementWait = $cliStatementWait;
    }

    public function isEnabled(): bool
    {
        $switch = $_SERVER[self::ENV_SWITCH] ?? $_ENV[self::ENV_SWITCH] ?? getenv(self::ENV_SWITCH);
        if (is_string($switch) && in_array(strtolower(trim($switch)), ['off', '0', 'false', 'no', 'disabled'], true)) {
            return false;
        }

        return $this->enabled;
    }

    public function getWal(): string
    {
        return $this->wal;
    }

    public function getLockDirectory(): string
    {
        return $this->lockDirectory;
    }

    /**
     * How long the start of a transaction waits for the writers ahead of it, in seconds.
     */
    public function getTransactionWait(): float
    {
        return (float)max(1, self::isWebProcess() ? $this->transactionWait : $this->cliTransactionWait);
    }

    /**
     * How long a single statement waits for a lock, in seconds.
     */
    public function getStatementWait(): float
    {
        return max(0, self::isWebProcess() ? $this->statementWait : $this->cliStatementWait) / 1000;
    }

    /**
     * Whether this process answers web requests. A Velocity worker does, although it runs on PHP's command line.
     */
    public static function isWebProcess(): bool
    {
        return PHP_SAPI !== 'cli'
            || defined('QBIX_WEBSERVER')
            || isset($_SERVER['QBIX_WORKER'])
            || isset($_SERVER['VELOCITY'])
            || class_exists('Q_WebServer', false);
    }
}
