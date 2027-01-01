<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

final class PlaybackDiagnosticsScheduleTest extends TestCase
{
    public function test_retention_is_scheduled_daily_at_0420_utc_and_can_be_verified_without_waiting(): void
    {
        $events = app(Schedule::class)->events();
        $matchingEvents = array_values(array_filter(
            $events,
            static fn ($event): bool => str_contains((string) $event->command, 'playback-diagnostics:prune'),
        ));

        $this->assertCount(1, $matchingEvents);

        $event = $matchingEvents[0];
        $this->assertSame('20 4 * * *', $event->expression);
        $this->assertSame('UTC', $event->timezone);

        $previousTestNow = Carbon::getTestNow();

        try {
            Carbon::setTestNow(Carbon::parse('2027-01-02 04:20:00', 'UTC'));

            $this->assertTrue($event->isDue(app()));
        } finally {
            Carbon::setTestNow($previousTestNow);
        }
    }
}
