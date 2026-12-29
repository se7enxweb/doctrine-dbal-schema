<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\Tests\DoctrineSchema\Doctrine;

use Doctrine\Bundle\DoctrineBundle\ConnectionFactory;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\Driver\PDO\SQLite\Driver as PdoSqliteDriver;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\Type;
use EzSystems\DoctrineSchema\Database\Sqlite\SqliteSettings;
use EzSystems\DoctrineSchema\Driver\Sqlite\Connection as SqliteConnection;
use EzSystems\DoctrineSchema\Driver\Sqlite\DbalConnection;
use EzSystems\DoctrineSchema\Driver\Sqlite\Driver;
use EzSystems\DoctrineSchemaBundle\Doctrine\SqliteConnectionFactory;
use EzSystems\DoctrineSchemaBundle\DoctrineSchemaBundle;
use EzSystems\Tests\DoctrineSchema\Driver\Sqlite\TemporaryDirectoryTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel;

final class SqliteConnectionFactoryTest extends TestCase
{
    use TemporaryDirectoryTrait;

    protected function tearDown(): void
    {
        unset($_SERVER[SqliteSettings::ENV_SWITCH]);
    }

    /**
     * @dataProvider provideOtherConnections
     *
     * @param array<string, mixed> $params
     */
    public function testOtherConnectionsAreTheOnesOfTheDecoratedFactory(array $params): void
    {
        $inner = $this->createRecordingFactory();
        $connection = (new SqliteConnectionFactory($inner, new SqliteSettings()))->createConnection($params);

        self::assertSame($inner->created, $connection);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideOtherConnections(): iterable
    {
        yield 'MySQL' => [['url' => 'mysql://user@localhost/db?serverVersion=8.0']];
        yield 'MariaDB' => [['driver' => 'pdo_mysql', 'dbname' => 'db', 'serverVersion' => 'mariadb-10.6.0']];
        yield 'PostgreSQL' => [['url' => 'postgresql://user@localhost/db?serverVersion=16']];
        yield 'SQLite in memory' => [['url' => 'sqlite:///:memory:']];
        yield 'SQLite in memory, by parameter' => [['driver' => 'pdo_sqlite', 'memory' => true]];
    }

    public function testSwitchedOffTheConnectionIsTheOneOfTheDecoratedFactory(): void
    {
        $inner = $this->createRecordingFactory();
        $params = ['driver' => 'pdo_sqlite', 'path' => $this->createTemporaryDirectory() . '/data.db'];

        $connection = (new SqliteConnectionFactory($inner, new SqliteSettings(false)))->createConnection($params);
        self::assertSame($inner->created, $connection);

        $_SERVER[SqliteSettings::ENV_SWITCH] = 'off';
        $connection = (new SqliteConnectionFactory($inner, new SqliteSettings()))->createConnection($params);
        self::assertSame($inner->created, $connection);
        self::assertSame(PdoSqliteDriver::class, get_class($connection->getDriver()));
        self::assertNotInstanceOf(SqliteConnection::class, $connection->getWrappedConnection());
    }

    public function testWithoutAutocommitTheConnectionIsTheOneOfTheDecoratedFactory(): void
    {
        $inner = $this->createRecordingFactory();
        $config = new Configuration();
        $config->setAutoCommit(false);

        $connection = (new SqliteConnectionFactory($inner, new SqliteSettings()))->createConnection(
            ['driver' => 'pdo_sqlite', 'path' => $this->createTemporaryDirectory() . '/data.db'],
            $config
        );
        self::assertSame($inner->created, $connection);
    }

    public function testSqliteFileGetsTheDriver(): void
    {
        $path = $this->createTemporaryDirectory() . '/data.db';
        $config = new Configuration();
        $connection = (new SqliteConnectionFactory(new ConnectionFactory([]), new SqliteSettings()))->createConnection(
            ['url' => 'sqlite:///' . $path],
            $config,
            null,
            ['enum' => 'string']
        );

        self::assertInstanceOf(DbalConnection::class, $connection);
        self::assertInstanceOf(Driver::class, $connection->getDriver());
        self::assertInstanceOf(SqliteConnection::class, $connection->getWrappedConnection());
        self::assertSame($config, $connection->getConfiguration());
        self::assertSame('string', $connection->getDatabasePlatform()->getDoctrineTypeMapping('enum'));
        self::assertSame('1', (string)$connection->fetchOne('SELECT MOD(7, 2)'));
    }

    /**
     * DoctrineBundle 1 has columns of a project's own types commented, also when the type itself does not ask for it.
     */
    public function testCommentedTypesAreKept(): void
    {
        $inner = new ConnectionFactory(['project_type' => ['class' => IntegerType::class, 'commented' => null]]);
        $path = $this->createTemporaryDirectory() . '/data.db';
        $connection = (new SqliteConnectionFactory($inner, new SqliteSettings()))->createConnection(
            ['driver' => 'pdo_sqlite', 'path' => $path]
        );

        self::assertInstanceOf(DbalConnection::class, $connection);
        $platform = $connection->getDatabasePlatform();
        self::assertTrue($platform->isCommentedDoctrineType(Type::getType('project_type')));
        self::assertFalse($platform->isCommentedDoctrineType(Type::getType('string')));
    }

    public function testConnectionClassOfTheProjectIsKept(): void
    {
        $path = $this->createTemporaryDirectory() . '/data.db';
        $connection = (new SqliteConnectionFactory(new ConnectionFactory([]), new SqliteSettings()))->createConnection([
            'driver' => 'pdo_sqlite',
            'path' => $path,
            'wrapperClass' => PrimaryReadReplicaConnection::class,
            'primary' => ['path' => $path],
            'replica' => [['path' => $path]],
        ]);

        self::assertInstanceOf(PrimaryReadReplicaConnection::class, $connection);
        self::assertInstanceOf(Driver::class, $connection->getDriver());
        $connection->executeStatement('CREATE TABLE a (b INT)');
        self::assertInstanceOf(SqliteConnection::class, $connection->getWrappedConnection());
    }

    public function testAProjectNeedsNoConfiguration(): void
    {
        $connection = $this->bootKernel([]);

        self::assertInstanceOf(DbalConnection::class, $connection);
        self::assertInstanceOf(SqliteConnection::class, $connection->getWrappedConnection());
    }

    public function testAProjectCanSwitchTheDriverOff(): void
    {
        $connection = $this->bootKernel(['sqlite' => ['enabled' => false]]);

        self::assertSame(Connection::class, get_class($connection));
        self::assertSame(PdoSqliteDriver::class, get_class($connection->getDriver()));
    }

    /**
     * @param array<string, mixed> $schemaConfig
     */
    private function bootKernel(array $schemaConfig): Connection
    {
        $kernel = new class($this->createTemporaryDirectory(), $schemaConfig) extends Kernel {
            /** @var string */
            private $directory;

            /** @var array<string, mixed> */
            private $schemaConfig;

            /**
             * @param array<string, mixed> $schemaConfig
             */
            public function __construct(
                string $directory,
                array $schemaConfig
            ) {
                $this->directory = $directory;
                $this->schemaConfig = $schemaConfig;

                parent::__construct('test' . substr(md5($directory), 0, 8), false);
            }

            public function registerBundles(): iterable
            {
                return [new FrameworkBundle(), new DoctrineBundle(), new DoctrineSchemaBundle()];
            }

            public function registerContainerConfiguration(LoaderInterface $loader): void
            {
                $loader->load(function (ContainerBuilder $container): void {
                    $container->loadFromExtension('framework', ['secret' => 'test', 'http_method_override' => false]);
                    // as in a project: the address is only known at run time
                    $container->setParameter('env(TEST_SQLITE_URL)', 'sqlite:///' . $this->directory . '/data.db');
                    $container->loadFromExtension('doctrine', ['dbal' => ['url' => '%env(resolve:TEST_SQLITE_URL)%']]);
                    $container->loadFromExtension('ez_doctrine_schema', $this->schemaConfig);
                });
            }

            public function getProjectDir(): string
            {
                return $this->directory;
            }

            public function getCacheDir(): string
            {
                return $this->directory . '/cache';
            }

            public function getLogDir(): string
            {
                return $this->directory . '/log';
            }
        };
        $kernel->boot();
        $connection = $kernel->getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        // the kernel's error handler would outlive the test
        restore_exception_handler();

        return $connection;
    }

    /**
     * @return ConnectionFactory&object{created: Connection|null}
     */
    private function createRecordingFactory(): ConnectionFactory
    {
        return new class([]) extends ConnectionFactory {
            /** @var Connection|null */
            public $created;

            public function createConnection(
                array $params,
                ?Configuration $config = null,
                ?EventManager $eventManager = null,
                array $mappingTypes = []
            ) {
                return $this->created = parent::createConnection($params, $config, $eventManager, $mappingTypes);
            }
        };
    }
}
