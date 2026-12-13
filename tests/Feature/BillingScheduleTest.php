<?php

namespace Modules\Billing\Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * When billing's commands run is deployment wiring, set in `config('billing.schedule')` by
 * whoever runs the app. Each run is single: never on top of the last one, never once per replica.
 */
class BillingScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_commands_run_on_their_default_schedule(): void
    {
        $this->assertSame('*/30 * * * *', $this->scheduled('billing:expire-checkout-sessions')->expression);
        $this->assertSame('0 * * * *', $this->scheduled('billing:end-grace-periods')->expression);
        // Off midnight, where the other modules' daily commands used to run.
        $this->assertSame('0 2 * * *', $this->scheduled('billing:sync-catalog')->expression);
    }

    public function test_the_app_sets_when_a_command_runs_and_drops_one_by_removing_it(): void
    {
        config(['billing.schedule' => [
            'billing:end-grace-periods' => '15 * * * *',
            'billing:sync-catalog' => '30 5 * * *',
        ]]);

        $this->assertSame('15 * * * *', $this->scheduled('billing:end-grace-periods')->expression);
        $this->assertSame('30 5 * * *', $this->scheduled('billing:sync-catalog')->expression);
        $this->assertNull($this->find('billing:expire-checkout-sessions'));
    }

    public function test_a_run_never_overlaps_the_last_one_nor_repeats_on_another_replica(): void
    {
        foreach (['billing:expire-checkout-sessions', 'billing:end-grace-periods', 'billing:sync-catalog'] as $command) {
            $event = $this->scheduled($command);

            $this->assertTrue($event->withoutOverlapping, "{$command} can overlap.");
            $this->assertTrue($event->onOneServer, "{$command} runs on every replica.");
            // A run killed mid-way (out of memory) must not hold the lock for the default day.
            $this->assertSame(60, $event->expiresAt, "{$command} keeps a dead run's lock too long.");
        }
    }

    private function scheduled(string $command): Event
    {
        $event = $this->find($command);
        $this->assertNotNull($event, "{$command} is not scheduled.");

        return $event;
    }

    private function find(string $command): ?Event
    {
        return collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, $command));
    }
}
