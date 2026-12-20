<?php

namespace Webrek\DataRetention\Tests\Feature;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Webrek\DataRetention\DataRetention;
use Webrek\DataRetention\Models\RetentionLog;
use Webrek\DataRetention\RetentionRunner;
use Webrek\DataRetention\Tests\Support\Customer;
use Webrek\DataRetention\Tests\Support\EventLog;
use Webrek\DataRetention\Tests\TestCase;

class CancelledOperationTest extends TestCase
{
    public function test_a_vetoed_delete_is_reported_as_cancelled_without_a_success_log(): void
    {
        $row = EventLog::create(['message' => 'old', 'created_at' => now()->subDays(60)]);
        EventLog::deleting(fn () => false);
        $result = $this->runner()->run($this->app->make(DataRetention::class)->policyFor(EventLog::class));

        $this->assertDatabaseHas('event_logs', ['id' => $row->id]);
        $this->assertSame(0, $result->affected);
        $this->assertSame(1, $result->cancelled);
        $this->assertSame(0, DB::table('data_retention_log')->count());
    }

    public function test_a_vetoed_save_preserves_fields_and_does_not_record_anonymization(): void
    {
        $row = Customer::create(['name' => 'Fixture', 'email' => 'fixture@example.test', 'last_seen_at' => now()->subYears(2)]);
        Customer::saving(fn () => false);
        $result = $this->runner()->run($this->app->make(DataRetention::class)->policyFor(Customer::class));

        $this->assertSame('Fixture', $row->fresh()->name);
        $this->assertNull($row->fresh()->redacted_at);
        $this->assertSame(0, $result->affected);
        $this->assertSame(1, $result->cancelled);
        $this->assertSame(0, DB::table('data_retention_log')->count());
    }

    public function test_an_audit_failure_rolls_back_a_mutation_on_the_same_connection(): void
    {
        $row = EventLog::create(['message' => 'old', 'created_at' => now()->subDays(60)]);
        RetentionLog::creating(fn () => false);

        try {
            $this->runner()->run($this->app->make(DataRetention::class)->policyFor(EventLog::class));
            $this->fail('A cancelled audit entry must fail the operation.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The retention audit entry was cancelled.', $exception->getMessage());
        }

        $this->assertDatabaseHas('event_logs', ['id' => $row->id]);
        $this->assertSame(0, DB::table('data_retention_log')->count());
    }

    public function test_a_throwing_observer_does_not_leave_a_success_log(): void
    {
        $row = EventLog::create(['message' => 'old', 'created_at' => now()->subDays(60)]);
        EventLog::deleting(fn () => throw new RuntimeException('Operation failed'));

        try {
            $this->runner()->run($this->app->make(DataRetention::class)->policyFor(EventLog::class));
            $this->fail('The observer exception should propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Operation failed', $exception->getMessage());
        }

        $this->assertDatabaseHas('event_logs', ['id' => $row->id]);
        $this->assertSame(0, DB::table('data_retention_log')->count());
    }

    private function runner(): RetentionRunner
    {
        return new RetentionRunner($this->app['events'], true, 500);
    }
}
