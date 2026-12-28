<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\Tests\DoctrineSchema\Driver\Sqlite;

use PDO;

trait FetchValueTrait
{
    /**
     * @return mixed
     */
    private function fetchValue(
        PDO $pdo,
        string $sql
    ) {
        $statement = $pdo->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }
}
