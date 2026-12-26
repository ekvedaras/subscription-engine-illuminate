<?php

declare(strict_types=1);

namespace EKvedaras\SubscriptionEngineIlluminate;

use DateTimeImmutable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Collection;
use Psr\Clock\ClockInterface;
use RuntimeException;
use stdClass;
use Webmozart\Assert\Assert;
use Wwwision\SubscriptionEngine\Store\SubscriptionCriteria;
use Wwwision\SubscriptionEngine\Store\SubscriptionStore;
use Wwwision\SubscriptionEngine\Subscription\Position;
use Wwwision\SubscriptionEngine\Subscription\RunMode;
use Wwwision\SubscriptionEngine\Subscription\Subscription;
use Wwwision\SubscriptionEngine\Subscription\SubscriptionError;
use Wwwision\SubscriptionEngine\Subscription\SubscriptionId;
use Wwwision\SubscriptionEngine\Subscription\SubscriptionIds;
use Wwwision\SubscriptionEngine\Subscription\Subscriptions;
use Wwwision\SubscriptionEngine\Subscription\SubscriptionStatus;
use Wwwision\SubscriptionEngine\Subscription\SubscriptionStatusFilter;

final class IlluminateSubscriptionStore implements SubscriptionStore
{
    private int $openTransactions = 0;

    public function __construct(
        public readonly Connection $connection,
        public readonly string $tableName,
        public readonly ClockInterface $clock,
    ) {
    }

    public function setup(): void
    {
        // see database/migrations
    }

    public function findByCriteria(SubscriptionCriteria $criteria): Subscriptions
    {
        return self::toSubscriptions($this->queryByCriteria($criteria)->orderBy('id')->get());
    }

    public function findByCriteriaForUpdate(SubscriptionCriteria $criteria): Subscriptions
    {
        return self::toSubscriptions($this->queryByCriteria($criteria)->orderBy('id')->lockForUpdate()->get());
    }

    /**
     * MySQL locks every row it reads before sorting, so ordering and locking in one query would claim all matching subscriptions.
     */
    public function claimNext(SubscriptionCriteria $criteria): ?Subscription
    {
        $candidateIds = $this->queryByCriteria($criteria)->orderBy('position')->orderBy('id')->pluck('id');

        foreach ($candidateIds as $candidateId) {
            $row = $this->queryByCriteria($criteria)
                ->where('id', $candidateId)
                ->lock('for update skip locked')
                ->first();

            if ($row !== null) {
                Assert::isInstanceOf($row, stdClass::class);

                return self::fromDatabase($row);
            }
        }

        return null;
    }

    private function queryByCriteria(SubscriptionCriteria $criteria): Builder
    {
        return $this->connection
            ->table($this->tableName)
            ->when($criteria->ids, function (Builder $query, SubscriptionIds $ids) {
                $query->whereIn('id', $ids->toStringArray());
            })
            ->when($criteria->status, function (Builder $query, SubscriptionStatusFilter $statuses) {
                $query->whereIn('status', $statuses->toStringArray());
            });
    }

    /** @param Collection<int, stdClass> $rows */
    private static function toSubscriptions(Collection $rows): Subscriptions
    {
        if ($rows->isEmpty()) {
            return Subscriptions::none();
        }

        return Subscriptions::fromArray($rows->map(self::fromDatabase(...))->all());
    }

    public function add(Subscription $subscription): void
    {
        $this->assertTransactionIsIntact();

        $row = self::toDatabase($subscription);

        $row['id'] = $subscription->id->value;
        $row['last_saved_at'] = $this->clock->now()->format('Y-m-d H:i:s');

        $this->connection->table($this->tableName)->insert($row);
    }

    public function update(Subscription $subscription): void
    {
        $this->assertTransactionIsIntact();

        $row = self::toDatabase($subscription);

        $row['last_saved_at'] = $this->clock->now()->format('Y-m-d H:i:s');

        $this->connection
            ->table($this->tableName)
            ->where(['id' => $subscription->id->value])
            ->update($row);
    }

    public function beginTransaction(): void
    {
        if ($this->connection instanceof SQLiteConnection) {
            $this->connection->statement('BEGIN EXCLUSIVE');
        } else {
            if ($this->connection instanceof MySqlConnection && $this->connection->transactionLevel() === 0) {
                // Under REPEATABLE READ, locking reads also lock gaps in the status index, so a worker changing a status deadlocks with waiting workers.
                $this->connection->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }
            $this->connection->beginTransaction();
        }

        $this->openTransactions++;
    }

    public function commit(): void
    {
        $this->assertTransactionIsIntact();

        if ($this->connection instanceof SQLiteConnection) {
            $this->connection->statement('COMMIT');
        } else {
            $this->connection->commit();
        }

        $this->openTransactions = max(0, $this->openTransactions - 1);
    }

    public function rollback(): void
    {
        $this->openTransactions = max(0, $this->openTransactions - 1);

        if ($this->connection instanceof SQLiteConnection) {
            $this->connection->statement('ROLLBACK');
        } else {
            $this->connection->rollBack();
        }
    }

    /**
     * Writing after the database has ended the transaction would persist a position without the events it stands for.
     */
    private function assertTransactionIsIntact(): void
    {
        if ($this->openTransactions === 0 || $this->connection instanceof SQLiteConnection) {
            return;
        }

        if ($this->connection->transactionLevel() === 0) {
            throw new RuntimeException('The database connection was lost during the transaction of the subscription store, all its changes are discarded', 1798310401);
        }

        if ($this->connection instanceof MySqlConnection) {
            // After a deadlock, PDO reports the transaction as active until the next successful statement.
            $this->connection->select('SELECT 1');
        }

        if (!$this->connection->getPdo()->inTransaction()) {
            throw new RuntimeException('The database has ended the transaction of the subscription store, probably because of a deadlock, all its changes are discarded', 1798310402);
        }
    }

    /** @return array<string, mixed> */
    private static function toDatabase(Subscription $subscription): array
    {
        return [
            'status' => $subscription->status->value,
            'run_mode' => $subscription->runMode->value,
            'position' => $subscription->position->value,
            'error_message' => $subscription->error?->errorMessage,
            'error_previous_status' => $subscription->error?->previousStatus?->value,
            'error_trace' => $subscription->error?->errorTrace,
        ];
    }

    private static function fromDatabase(stdClass $row): Subscription
    {
        Assert::string($row->id);
        Assert::string($row->run_mode);
        Assert::string($row->status);
        Assert::integer($row->position);
        Assert::string($row->last_saved_at);

        if (isset($row->error_message)) {
            Assert::string($row->error_message);
            Assert::string($row->error_previous_status);
            Assert::string($row->error_trace);

            $subscriptionError = new SubscriptionError(
                errorMessage:   $row->error_message,
                previousStatus: SubscriptionStatus::from($row->error_previous_status),
                errorTrace:     $row->error_trace,
            );
        } else {
            $subscriptionError = null;
        }

        $lastSavedAt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $row->last_saved_at);
        if ($lastSavedAt === false) {
            throw new RuntimeException(sprintf('last_saved_at %s is not a valid date', $row->last_saved_at), 1733602968);
        }

        return new Subscription(
            id:          SubscriptionId::fromString($row->id),
            runMode:     RunMode::from($row->run_mode),
            status:      SubscriptionStatus::from($row->status),
            position:    Position::fromInteger($row->position),
            error:       $subscriptionError,
            lastSavedAt: $lastSavedAt,
        );
    }
}
