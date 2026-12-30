# Doctrine Schema Bundle

This Symfony Bundle provides basic abstraction layer for cross-DBMS schema import.

It introduces custom Yaml format for schema definition and provides autowired APIs.

## Schema Builder

Provided by APIs defined on the `\EzSystems\DoctrineSchema\API\SchemaImporter` interface,
imports given Yaml source string or Yaml file into `\Doctrine\DBAL\Schema` object.

## Schema Exporter

Provided by APIs defined on the `\EzSystems\DoctrineSchema\API\SchemaExporter` interface,
exports given `\Doctrine\DBAL\Schema` object to the custom Yaml format.

## SchemaBuilder

Provided by APIs defined on the `\EzSystems\DoctrineSchema\API\Builder\SchemaBuilder` interface,
is an extensibility point to be used by Symfony-based projects.

The `SchemaBuilder` is event-driven. To hook into the process of building schema, a custom `EventSubscriber` is required, e.g.

```php
use EzSystems\DoctrineSchema\API\Event\SchemaBuilderEvent;
use EzSystems\DoctrineSchema\API\Event\SchemaBuilderEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class BuildSchemaSubscriber implements EventSubscriberInterface
{
    /**
     * @var string
     */
    private $schemaFilePath;

    public function __construct(string $schemaFilePath)
    {
        $this->schemaFilePath = $schemaFilePath;
    }

    /**
     * Returns an array of events this subscriber wants to listen to.
     *
     * @return string[]
     */
    public static function getSubscribedEvents()
    {
        return [
            SchemaBuilderEvents::BUILD_SCHEMA => ['onBuildSchema', 200],
        ];
    }

    /**
     * @param \EzSystems\DoctrineSchema\API\Builder\SchemaBuilderEvent $event
     */
    public function onBuildSchema(SchemaBuilderEvent $event)
    {
        $event
            ->getSchemaBuilder()
            ->importSchemaFromFile($this->schemaFilePath);
    }
}
```

Schema provided in this way can be imported into Schema object by e.g.:

```php
    public function __construct(SchemaBuilder $schemaBuilder)
    {
        $this->schemaBuilder = $schemaBuilder;
    }

    public function importSchema()
    {
        $schema = $this->schemaBuilder->buildSchema();
        // ...
    }
```

## SQLite with several people saving at the same time

A connection to a SQLite file gets a driver of this package. Nothing has to be configured, and connections to MySQL,
MariaDB and PostgreSQL are not touched.

**Why.** SQLite allows one writer at a time. With Doctrine's own driver a transaction asks for the write lock only at
its first write. When another process has written in the meantime, SQLite refuses that write at once with
"database is locked", and the save is lost, however long the busy timeout is.

**What the driver does**

- The outermost transaction starts with `BEGIN IMMEDIATE`: it waits for its turn at the start, before anything is read.
  The driver sends it together with the first statement of the transaction. A transaction that has not done anything yet
  holds up nobody, and one that ends without a statement never reaches the database. The error after the waiting time
  therefore comes from the first statement, not from `beginTransaction()`.
- The writers of one server stand in a queue, by two small files beside the database (`<database>.writer-lock` and
  `<database>.writer-queue`). Exponential uses the same two files, so both can work on one database. A process that dies
  leaves the queue by itself. SQLite's own locks still decide; the files only keep the order.
- When the waiting time is over, the error is a `LockWaitTimeoutException`, and nothing of the transaction was written.
- A `COMMIT` that fails gives the write lock back.
- A database on a local disk is changed to WAL mode once, so that readers and the writer do not block each other. On a
  network or FUSE file system, and wherever the kind of disk is not known, the mode is left alone.

**Settings**, with their defaults:

```yaml
ez_doctrine_schema:
    sqlite:
        enabled: true             # false: Doctrine's own driver
        wal: auto                 # auto: on local disks; on: everywhere; off: never change the mode
        lock_directory: ''        # absolute path; empty: beside the database
        transaction_wait: 25      # seconds the start of a transaction waits, in a web request
        cli_transaction_wait: 300 # the same on the command line
        statement_wait: 5000      # milliseconds a single statement waits, in a web request
        cli_statement_wait: 30000 # the same on the command line
```

**Switching it off.** `enabled: false`, or the environment variable `EXP_SQLITE_DRIVER=off`, gives Doctrine's own driver
back, exactly as before. A database that is in WAL mode stays in it; `PRAGMA journal_mode = DELETE` changes it back while
nobody else uses the database.

**How it gets there.** The package decorates the connection factory of DoctrineBundle and puts its driver in the place of
Doctrine's own. A connection to another database, one in memory, one with a driver of the project's own and one without
autocommit stay exactly as they were. Without autocommit Doctrine has a transaction open all the time, so every process
would keep the others waiting.

**Good to know**

- In WAL mode the files `<database>-wal` and `<database>-shm` belong to the database. Make a backup with
  `sqlite3 <database> ".backup <copy>"`, not by copying the one file. Before a database file is replaced, stop the site
  and move away the old `-wal` and `-shm` files as well.
- Every user that opens the database needs write access to its directory, also for the lock files.
- When Exponential uses the same database and its setting `SQLiteLockDirectory` names a directory, set `lock_directory`
  to the same directory as an absolute path.
- An Exponential before 6.0.15 does not wait for other writers at all: while the Platform saves, a save there can end with
  an error. Nothing is lost silently, and the Platform itself is not affected. Later versions stand in the same queue.
- Two connections of one process cannot both write: one waits for the other, which cannot go on. The driver reports that
  at once instead of waiting.
- From its first statement on, even one that only reads, a transaction holds up all other writers until it ends. Keep
  slow work, for example a call to another server or a question to the user, outside.

### Lock files of another user

New lock files get the rights of the database, and its owner and group when root creates them. A file that exists
already is never changed. When a process cannot open one, for example because an Exponential command created it as root,
PHP's error log says so once per process: "the lock file ... cannot be opened". Saves still work, but this process does
not wait in the queue. Give the files the owner and the rights of the database:

```sh
chown --reference=<database> <database>.writer-lock <database>.writer-queue
chmod --reference=<database> <database>.writer-lock <database>.writer-queue
```

Do not delete them while the site is in use: writers that have the old file open would then stand in another queue.

## COPYRIGHT
Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.

Copyright (C) 1999-2021 Ibexa AS (formerly eZ Systems AS). All rights reserved.

## LICENSE
This source code is available separately under the following licenses:

A - Ibexa Business Use License Agreement (Ibexa BUL),
version 2.4 or later versions (as license terms may be updated from time to time)
Ibexa BUL is granted by having a valid Ibexa DXP (formerly eZ Platform Enterprise) subscription,
as described at: https://www.ibexa.co/product
For the full Ibexa BUL license text, please see:
https://www.ibexa.co/software-information/licenses-and-agreements (latest version applies)

AND

B - GNU General Public License, version 2
Grants an copyleft open source license with ABSOLUTELY NO WARRANTY. For the full GPL license text, please see:
https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
