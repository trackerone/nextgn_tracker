<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Hnr\HnrSettings;
use App\Services\Operations\OperationsProbe;
use App\Services\Operations\OperationsTelemetry;
use App\Services\Settings\SiteSettingsRepository;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

final class HnrOperationsStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_sysop_sees_passive_unverified_status_without_writes(): void
    {
        $sysop = User::factory()->create(['role' => User::ROLE_SYSOP]);

        $this->actingAs($sysop)->get(route('sysop.hnr.edit'))
            ->assertOk()
            ->assertSeeText('No scheduler heartbeat recorded')
            ->assertSeeText('HnR enforcement is disabled');
        $this->assertDatabaseCount('ops_job_status', 0);
    }

    public function test_enabled_policy_reports_missing_recent_failed_and_stale_evidence(): void
    {
        $sysop = User::factory()->create(['role' => User::ROLE_SYSOP]);
        app(SiteSettingsRepository::class)->set('hnr.enabled', true, 'bool');
        $this->assertTrue(app(HnrSettings::class)->enabled());
        $this->actingAs($sysop)->get(route('sysop.hnr.edit'))
            ->assertOk()
            ->assertSeeText('No successful HnR evaluation recorded')
            ->assertSeeText('recent scheduled execution cannot be fully confirmed');

        $telemetry = app(OperationsTelemetry::class);
        $telemetry->job('scheduler.tick', 'succeeded');

        // Historical scheduler telemetry must not be mistaken for a real
        // enabled HnR review after upgrading the application.
        $telemetry->job('hnr:evaluate', 'succeeded');
        $this->get(route('sysop.hnr.edit'))
            ->assertOk()
            ->assertSeeText('No successful HnR evaluation recorded');

        $telemetry->job('hnr:evaluate.enabled', 'failed', null, 'Testing a failed evaluation');

        $this->get(route('sysop.hnr.edit'))
            ->assertOk()
            ->assertSeeText('Recorded within the past 10 minutes')
            ->assertSeeText('Latest evaluation failed');

        $scheduled = app(Schedule::class)->command('hnr:evaluate');
        $scheduled->exitCode = 0;
        Event::dispatch(new ScheduledTaskStarting($scheduled));
        $this->artisan('hnr:evaluate')->assertSuccessful();
        Event::dispatch(new ScheduledTaskFinished($scheduled, 0.01));

        $this->get(route('sysop.hnr.edit'))
            ->assertOk()
            ->assertSeeText('Successful evaluation within the past 2 hours')
            ->assertDontSeeText('recent scheduled execution cannot be fully confirmed');

        $this->travel(3)->hours();
        $this->get(route('sysop.hnr.edit'))
            ->assertOk()
            ->assertSeeText('Last recorded heartbeat is older than 10 minutes')
            ->assertSeeText('Last successful evaluation is older than 2 hours');
    }

    public function test_disabled_noop_does_not_claim_a_successful_hnr_review(): void
    {
        $this->artisan('hnr:evaluate')->assertSuccessful();
        $this->assertDatabaseMissing('ops_job_status', ['job_key' => 'hnr:evaluate.enabled']);
    }

    public function test_scheduler_success_events_do_not_mark_disabled_hnr_noops_as_completed_evaluations(): void
    {
        // Simulate the scheduler's event pipeline around an actual disabled
        // invocation; the generic listener must not write a false success.
        $scheduled = app(Schedule::class)->command('hnr:evaluate');
        $scheduled->exitCode = 0;

        Event::dispatch(new ScheduledTaskStarting($scheduled));
        $this->artisan('hnr:evaluate')->assertSuccessful();
        Event::dispatch(new ScheduledTaskFinished($scheduled, 0.01));

        $this->assertDatabaseMissing('ops_job_status', ['job_key' => 'hnr:evaluate.enabled']);
    }

    public function test_operations_dashboard_reads_enabled_hnr_evaluation_and_keeps_incident_identity(): void
    {
        $telemetry = app(OperationsTelemetry::class);
        $probe = app(OperationsProbe::class);
        $initial = collect($probe->collect()['checks'])->keyBy('id');
        $this->assertSame('healthy', $initial['job:hnr:evaluate']['status']);
        $this->assertStringContainsString('disabled', $initial['job:hnr:evaluate']['details']);

        app(SiteSettingsRepository::class)->set('hnr.enabled', true, 'bool');

        // Pre-upgrade scheduler successes must not hide current review failure.
        $telemetry->job('hnr:evaluate', 'succeeded');
        $telemetry->job('hnr:evaluate.enabled', 'failed', null, 'Simulated evaluation failure');
        $failed = collect($probe->collect()['checks'])->keyBy('id');
        $this->assertSame('critical', $failed['job:hnr:evaluate']['status']);

        $telemetry->job('hnr:evaluate.enabled', 'succeeded');
        $recovered = collect($probe->collect()['checks'])->keyBy('id');
        $this->assertSame('healthy', $recovered['job:hnr:evaluate']['status']);
    }

    public function test_hnr_status_is_not_visible_to_admin_or_regular_members(): void
    {
        foreach ([User::ROLE_USER, User::ROLE_MODERATOR, User::ROLE_ADMIN] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->get(route('sysop.hnr.edit'))->assertForbidden();
        }
    }
}
