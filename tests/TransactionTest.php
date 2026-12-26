<?php

declare(strict_types=1);

namespace EKvedaras\SubscriptionEngineIlluminate\Tests;

use DateTimeImmutable;
use EKvedaras\SubscriptionEngineIlluminate\IlluminateSubscriptionStore;
use EKvedaras\SubscriptionEngineIlluminate\SubscriptionEngineServiceProvider;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\Process\PhpProcess;
use Wwwision\SubscriptionEngine\Store\SubscriptionCriteria;
use Wwwision\SubscriptionEngine\Subscription\Position;
use Wwwision\SubscriptionEngine\Subscription\RunMode;
use Wwwision\SubscriptionEngine\Subscription\Subscription;
use Wwwision\SubscriptionEngine\Subscription\SubscriptionStatus;

#[CoversClass(IlluminateSubscriptionStore::class)]
final class TransactionTest extends TestCase
{
    use DatabaseMigrations;

    private IlluminateSubscriptionStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->storeOn($this->app->make('db')->connection());
        $this->store->add($this->subscription('a', position: 5));
        $this->store->add($this->subscription('b', position: 3));
        $this->store->add($this->subscription('c', position: 3));
    }

    #[Test]
    public function it_discards_changes_on_rollback_and_can_start_a_new_transaction(): void
    {
        $this->store->beginTransaction();
        $this->store->update($this->subscription('a', position: 6));
        $this->store->rollback();
        self::assertSame(5, $this->positionOf('a'));

        $this->store->beginTransaction();
        $this->store->update($this->subscription('a', position: 7));
        $this->store->commit();
        self::assertSame(7, $this->positionOf('a'));
    }

    #[Test]
    public function it_claims_the_lowest_position_first_and_then_the_lowest_id(): void
    {
        $this->store->beginTransaction();

        self::assertSame('b', $this->store->claimNext(SubscriptionCriteria::noConstraints())?->id->value);
        self::assertSame('a', $this->store->claimNext(SubscriptionCriteria::create(ids: ['a']))?->id->value);
        self::assertNull($this->store->claimNext(SubscriptionCriteria::create(status: [SubscriptionStatus::ERROR])));

        $this->store->rollback();
    }

    #[Test]
    public function it_claims_only_one_subscription_and_skips_those_claimed_by_others(): void
    {
        $this->skipOnSQLite('SQLite workers run one after another');
        $criteria = SubscriptionCriteria::noConstraints();
        $workers = [$this->store, $this->storeOn($this->anotherConnection('second')), $this->storeOn($this->anotherConnection('third')), $this->storeOn($this->anotherConnection('fourth'))];

        $claimed = [];
        foreach ($workers as $worker) {
            $worker->beginTransaction();
            $claimed[] = $worker->claimNext($criteria)?->id->value;
        }
        foreach ($workers as $worker) {
            $worker->rollback();
        }

        self::assertSame(['b', 'c', 'a', null], $claimed);
    }

    #[Test]
    public function it_refuses_to_write_after_a_deadlock_ended_the_transaction(): void
    {
        $connection = $this->store->connection;
        if (!$connection instanceof MySqlConnection) {
            self::markTestSkipped('Only MySQL and MariaDB accept further writes after a deadlock');
        }

        $this->store->beginTransaction();
        $this->store->update($this->subscription('a', position: 6));
        $rival = $this->startRivalWaitingForSubscriptionA();

        try {
            $connection->table('subscriptions')->where('id', 'b')->update(['position' => 4]);
            self::fail('Expected a deadlock');
        } catch (QueryException $e) {
            self::assertStringContainsString('Deadlock', $e->getMessage());
        }

        $this->assertWritesAreRefused();
        $rival->wait();
        self::assertSame(5, $this->positionOf('a'));
    }

    #[Test]
    public function it_refuses_to_write_after_the_connection_was_lost(): void
    {
        $this->skipOnSQLite('SQLite has no connection to lose');
        $connection = $this->store->connection;
        $this->store->beginTransaction();
        $this->store->update($this->subscription('a', position: 6));

        try {
            $connection->transaction(function () use ($connection): void {
                $this->killConnection($connection);
                $connection->select('select 1');
            });
            self::fail('Expected the connection to be lost');
        } catch (QueryException | DeadlockException | \PDOException) {
        }

        $this->assertWritesAreRefused();
        self::assertSame(5, $this->positionOf('a'));
    }

    private function assertWritesAreRefused(): void
    {
        foreach ([
            fn () => $this->store->update($this->subscription('c', position: 9)),
            fn () => $this->store->add($this->subscription('d', position: 9)),
            fn () => $this->store->commit(),
        ] as $write) {
            try {
                $write();
            } catch (RuntimeException $e) {
                self::assertStringContainsString('transaction of the subscription store', $e->getMessage());
                continue;
            }
            self::fail('Expected the write to be refused');
        }

        $this->store->rollback();
        self::assertSame(3, $this->positionOf('c'));

        $this->store->beginTransaction();
        $this->store->update($this->subscription('c', position: 4));
        $this->store->commit();
        self::assertSame(4, $this->positionOf('c'));
    }

    /**
     * The rival writes more rows, so that MySQL picks the transaction of the store as the deadlock victim.
     */
    private function startRivalWaitingForSubscriptionA(): PhpProcess
    {
        $config = $this->store->connection->getConfig();
        $rival = new PhpProcess(sprintf(
            <<<'PHP'
            <?php
            $pdo = new PDO(%s, %s, %s, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->beginTransaction();
            for ($i = 0; $i < 100; $i++) {
                $pdo->exec("INSERT INTO subscriptions (id, run_mode, status, position, last_saved_at) VALUES ('rival-$i', 'FROM_NOW', 'NEW', 0, NOW())");
            }
            $pdo->exec("UPDATE subscriptions SET position = 100 WHERE id = 'b'");
            echo 'ready';
            $pdo->exec("UPDATE subscriptions SET position = 100 WHERE id = 'a'");
            $pdo->rollBack();
            PHP,
            var_export("mysql:host={$config['host']};port={$config['port']};dbname={$config['database']}", true),
            var_export($config['username'], true),
            var_export($config['password'], true),
        ));
        $rival->start();
        $rival->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'ready'));
        usleep(300_000);

        return $rival;
    }

    private function killConnection(Connection $connection): void
    {
        $killer = $this->anotherConnection('killer');

        if ($connection instanceof MySqlConnection) {
            $killer->statement('KILL ' . $connection->scalar('select connection_id()'));
        } else {
            $killer->select('select pg_terminate_backend(?)', [$connection->scalar('select pg_backend_pid()')]);
        }
        usleep(100_000);
    }

    private function anotherConnection(string $name): Connection
    {
        config()->set("database.connections.{$name}", $this->store->connection->getConfig());

        return $this->app->make('db')->connection($name);
    }

    private function skipOnSQLite(string $reason): void
    {
        if ($this->store->connection instanceof SQLiteConnection) {
            self::markTestSkipped($reason);
        }
    }

    private function positionOf(string $id): int
    {
        return (int)$this->store->connection->table('subscriptions')->where('id', $id)->value('position');
    }

    private function subscription(string $id, int $position): Subscription
    {
        return Subscription::create($id, RunMode::FROM_BEGINNING, SubscriptionStatus::ACTIVE)->with(position: Position::fromInteger($position));
    }

    private function storeOn(Connection $connection): IlluminateSubscriptionStore
    {
        return new IlluminateSubscriptionStore(
            connection: $connection,
            tableName: 'subscriptions',
            clock: new class implements ClockInterface {
                public function now(): DateTimeImmutable
                {
                    return new DateTimeImmutable('2025-01-01 00:00:00');
                }
            },
        );
    }

    /** @return array<int, class-string> */
    protected function getPackageProviders($app): array
    {
        return [SubscriptionEngineServiceProvider::class];
    }
}
