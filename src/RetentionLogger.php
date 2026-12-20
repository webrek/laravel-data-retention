<?php

namespace Webrek\DataRetention;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use RuntimeException;
use Webrek\DataRetention\Models\RetentionLog;

/**
 * Records each row a policy touches into the audit log. Stays silent on a dry
 * run or when logging is disabled, so actions can call record() unconditionally.
 */
class RetentionLogger
{
    private int $cancelled = 0;

    public function __construct(
        private bool $enabled,
        private bool $dryRun,
        private string $policyLabel,
        private string $action,
    ) {}

    /**
     * Commit a successful mutation with its audit entry when both use the
     * same connection. A separate audit connection cannot share that commit.
     *
     * @param  Closure(): (bool|null)  $operation
     * @param  list<string>  $columns
     */
    public function execute(Model $model, Closure $operation, array $columns = []): bool
    {
        $connection = $model->getConnection();
        $atomic = ! $this->enabled || $this->dryRun
            || $connection === (new RetentionLog)->getConnection();

        $changed = $connection->transaction(function () use ($model, $operation, $columns, $atomic): bool {
            if ($operation() !== true) {
                $this->cancelled++;

                return false;
            }

            if ($atomic) {
                $this->record($model, $columns);
            }

            return true;
        });

        if ($changed && ! $atomic) {
            $this->record($model, $columns);
        }

        return $changed;
    }

    public function cancelled(): int
    {
        return $this->cancelled;
    }

    /**
     * @param  list<string>  $columns
     */
    public function record(Model $model, array $columns = []): void
    {
        if ($this->dryRun || ! $this->enabled) {
            return;
        }

        $entry = new RetentionLog([
            'policy' => $this->policyLabel,
            'action' => $this->action,
            'model_type' => $model->getMorphClass(),
            'model_key' => (string) $model->getKey(),
            'columns' => $columns === [] ? null : $columns,
            'performed_at' => Carbon::now(),
        ]);

        if (! $entry->save()) {
            throw new RuntimeException('The retention audit entry was cancelled.');
        }
    }
}
