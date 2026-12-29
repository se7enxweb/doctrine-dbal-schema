<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\DoctrineSchema\Driver\Sqlite;

use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\PDOSqlite\Driver as DoctrineDriver;
use Doctrine\DBAL\Exception;
use EzSystems\DoctrineSchema\Database\Sqlite\LocalDisk;
use EzSystems\DoctrineSchema\Database\Sqlite\LockFiles;
use EzSystems\DoctrineSchema\Database\Sqlite\SqliteSettings;
use PDOException;

/**
 * Doctrine's SQLite driver, with connections made for several processes that save at the same time.
 *
 * A database in memory gets Doctrine's own connection.
 */
final class Driver extends DoctrineDriver
{
    /** @var SqliteSettings */
    private $settings;

    /** @var LocalDisk */
    private $localDisk;

    public function __construct(
        ?SqliteSettings $settings = null,
        ?LocalDisk $localDisk = null
    ) {
        $this->settings = $settings ?? new SqliteSettings();
        $this->localDisk = $localDisk ?? new LocalDisk();
    }

    /**
     * @param array<string, mixed> $params
     * @param string|null $username
     * @param string|null $password
     * @param array<mixed> $driverOptions
     *
     * @return DriverConnection
     *
     * @throws Exception
     */
    public function connect(
        array $params,
        $username = null,
        $password = null,
        array $driverOptions = []
    ) {
        $database = isset($params['path']) ? LockFiles::resolve((string)$params['path']) : '';
        if ($database === '') {
            return parent::connect($params, $username, $password, $driverOptions);
        }

        $functions = $this->_userDefinedFunctions;
        if (isset($driverOptions['userDefinedFunctions'])) {
            $functions = array_merge($functions, $driverOptions['userDefinedFunctions']);
            unset($driverOptions['userDefinedFunctions']);
        }

        try {
            $connection = new Connection(
                $this->_constructPdoDsn($params),
                $username,
                $password,
                $driverOptions,
                $database,
                $this->settings,
                $this->localDisk
            );
        } catch (PDOException $e) {
            throw Exception::driverException($this, $e);
        }

        foreach ($functions as $name => $function) {
            $connection->sqliteCreateFunction($name, $function['callback'], $function['numArgs']);
        }

        return $connection;
    }
}
