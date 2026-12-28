<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\DoctrineSchema\Driver\Sqlite;

use Doctrine\DBAL\Driver\PDO\Statement as DoctrineStatement;
use EzSystems\DoctrineSchema\Database\Sqlite\StatementKind;
use ReturnTypeWillChange;

/**
 * A prepared statement that queues for the write lock when it writes outside a transaction.
 *
 * @internal
 */
final class Statement extends DoctrineStatement
{
    /** @var Connection|null */
    private $connection;

    /** @var string|null */
    private $kind;

    /**
     * The connection does not keep its statements, so both are freed when nobody uses them any more.
     */
    public function setConnection(Connection $connection): void
    {
        $this->connection = $connection;
    }

    /**
     * @param mixed[]|null $params
     *
     * @return bool
     */
    #[ReturnTypeWillChange]
    public function execute($params = null)
    {
        if ($this->connection === null) {
            return parent::execute($params);
        }

        if ($this->kind === null) {
            $this->kind = StatementKind::of($this->queryString);
        }

        return (bool)$this->connection->run($this->kind, function () use ($params): bool {
            return parent::execute($params);
        }, $this->queryString);
    }
}
