<?php

declare(strict_types=1);

namespace App\Services\Hnr;

use App\Services\Operations\OperationsTelemetry;
use Illuminate\Support\Carbon;

/**
 * Read-only HnR runtime evidence. A schedule definition alone is not proof
 * that cron or the HnR evaluator actually executed.
 */
final class HnrOperationsStatus
{
    public function __construct(private readonly OperationsTelemetry $telemetry) {}

    /**
     * @return array{scheduler: string, review: string, scheduler_last_at: ?string, review_last_at: ?string}
     */
    public function inspect(bool $enabled): array
    {
        $jobs = $this->telemetry->jobs();
        $scheduler = $jobs['scheduler.tick'] ?? [];
        // Old scheduler telemetry for hnr:evaluate could record disabled
        // zero-exit no-ops. Only the new enabled-run key is trusted.
        $review = $jobs['hnr:evaluate.enabled'] ?? [];

        $schedulerAt = $this->timestamp($scheduler['last_success_at'] ?? null);
        $reviewAt = $this->timestamp($review['last_success_at'] ?? null);

        $schedulerState = match (true) {
            $schedulerAt === null => 'not_recorded',
            $schedulerAt->lt(now()->subMinutes(10)) => 'stale',
            default => 'recent',
        };

        $reviewState = match (true) {
            ! $enabled => 'disabled',
            ($review['state'] ?? null) === 'failed' => 'failed',
            ($review['state'] ?? null) === 'started' => 'incomplete',
            $reviewAt === null => 'not_recorded',
            $reviewAt->lt(now()->subHours(2)) => 'stale',
            default => 'recent',
        };

        return [
            'scheduler' => $schedulerState,
            'review' => $reviewState,
            'scheduler_last_at' => $schedulerAt?->toDateTimeString(),
            'review_last_at' => $reviewAt?->toDateTimeString(),
        ];
    }

    private function timestamp(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
