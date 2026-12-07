<?php

declare(strict_types=1);

namespace Test\Listener;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use SimpleAsFuck\PerformanceLog\Listener\DatabaseListener;
use SimpleAsFuck\PerformanceLog\Service\PerformanceLogConfig;
use SimpleAsFuck\PerformanceLog\Service\Stopwatch;

#[CoversClass(DatabaseListener::class)]
final class DatabaseListenerTest extends TestCase
{
    /** @var non-empty-array<\PDO> */
    private static array $pdos;

    public static function setUpBeforeClass(): void
    {
        self::$pdos = [
            'sqlite' => new \PDO('sqlite::memory:'),
            'mysql' => new \PDO('mysql:host=mysql;dbname=database', 'root', 'password'),
            'mariadb' => new \PDO('mysql:host=mariadb;dbname=database', 'root', 'password'),
            'pgsql' => new \PDO('pgsql:host=postgres;dbname=database', 'postgres', 'password'),
        ];

        foreach (self::$pdos as $pdo) {
            $pdo->exec('
                create table users (
                    email varchar(255) not null
                )
            ');

            $pdo->exec('insert into users (email) values (\'secret@example.com\')');
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$pdos as $pdo) {
            $pdo->exec('drop table users');
        }
    }

    /**
     * @param array<int|string> $bindings
     */
    #[DataProvider('dataOnSqlQuery')]
    public function testOnSqlQuery(
        string $database,
        string $expectedLogMessage,
        bool $expectedExplain,
        string $sql,
        array $bindings,
        ?float $slowSqlQueryThreshold = 0,
    ): void {
        $pdo = self::$pdos[$database];

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($expectedLogMessage === '' ? self::never() : self::once())
            ->method($expectedLogMessage === '' ? self::anything() : ($slowSqlQueryThreshold > 0 ? 'warning' : 'debug'))
            ->with(
                self::matchesRegularExpression($expectedLogMessage),
                self::callback(static function (array $context) use ($expectedExplain, $bindings): bool {
                    self::assertArrayHasKey('explain', $context);
                    if (is_array($context['explain'])) {
                        foreach ($context['explain'] as $explainRow) {
                            self::assertIsObject($explainRow);
                            foreach (\get_object_vars($explainRow) as $key => $value) {
                                $value ??= '';
                                foreach ($bindings as $binding) {
                                    self::assertStringNotContainsString((string) $binding, (string) $key);
                                    self::assertIsScalar($value);
                                    self::assertStringNotContainsString((string) $binding, (string) $value);
                                }
                            }
                        }

                        return true;
                    }

                    self::assertIsString($context['explain']);
                    foreach ($bindings as $binding) {
                        self::assertStringNotContainsString((string) $binding, $context['explain']);
                    }

                    return ! $expectedExplain;
                })
            )
        ;

        $config = $this
            ->getMockBuilder(PerformanceLogConfig::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConfigSlowSqlQueryThreshold'])
            ->getMock()
        ;
        $config
            ->expects(self::once())
            ->method('getConfigSlowSqlQueryThreshold')
            ->willReturn($slowSqlQueryThreshold)
        ;

        $listener = new DatabaseListener(
            $logger,
            $config,
            self::createStub(Stopwatch::class),
        );

        $listener->onSqlQuery($sql, $bindings, 50, null, $pdo);

        $users = $pdo->query('select * from users');
        self::assertIsNotBool($users);
        $users = $users->fetchAll(\PDO::FETCH_ASSOC);
        self::assertSame([['email' => 'secret@example.com']], $users);
    }

    /**
     * @return non-empty-array<non-empty-array<mixed>>
     */
    public static function dataOnSqlQuery(): array
    {
        $databases = ['sqlite', 'mysql', 'mariadb', 'pgsql'];

        $testData = [
            [
                '',
                false,
                'select * from users where email = ? limit ?', ['secret@example.com', 1000], null,
            ],
            [
                '/^Database query is too slow: 50ms sql: "select \* from users where email = \? limit \?" threshold: 49ms connection: "" pid: [0-9]+$/',
                true,
                'select * from users where email = ? limit ?', ['secret@example.com', 1000], 49,
            ],
            [
                '/^Database query time: 50ms sql: "select \* from users where email = :email limit :limit" connection: "" pid: [0-9]+/',
                true,
                'select * from users where email = :email limit :limit', ['email' => 'secret@example.com', 'limit' => 1000],
            ],
            [
                '/^Database query time: 50ms sql: "insert into users \(email\) values \(\?\)" connection: "" pid: [0-9]+/',
                false,
                'insert into users (email) values (?)', ['secret@example.com'],
            ],
            [
                '/^Database query time: 50ms sql: "update users set email = :new where email = :old" connection: "" pid: [0-9]+/',
                false,
                'update users set email = :new where email = :old', ['new' => 'new@example.com', 'old' => 'secret@example.com'],
            ],
            [
                '/^Database query time: 50ms sql: "delete from users where email = \?" connection: "" pid: [0-9]+/',
                false,
                'delete from users where email = ?', ['secret@example.com'],
            ],
            [
                '/^Database query time: 50ms sql: "alter table users add column login varchar\(255\) null" connection: "" pid: [0-9]+/',
                false,
                'alter table users add column login varchar(255) null', [],
            ],
            [
                '/^Database query time: 50ms sql: "drop table users" connection: "" pid: [0-9]+/',
                false,
                'drop table users', [],
            ],
        ];

        $databasesTestData = [];
        foreach ($databases as $database) {
            foreach ($testData as $testParams) {
                $databasesTestData[] = [$database, ...$testParams];
            }
        }

        return $databasesTestData;
    }
}
