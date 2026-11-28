<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\HnrAccount;
use App\Models\HnrObligation;
use App\Models\User;
use App\Services\Hnr\HnrService;
use App\Services\Hnr\HnrSettings;
use App\Services\Operations\OperationsTelemetry;
use Illuminate\Console\Command;
use Throwable;

final class EvaluateHnrCommand extends Command
{
    protected $signature = 'hnr:evaluate.enabled';

    protected $description = 'Review HnR obligations, warning expiry and reversible download restrictions.';

    public function handle(HnrService $hnr, HnrSettings $settings, OperationsTelemetry $telemetry): int
    {
        if ($settings->enabled() === false) {
            $this->info('HnR is disabled. No accounts changed.');

            return self::SUCCESS;
        }
        $started = microtime(true);
        $telemetry->job('hnr:evaluate.enabled', 'started');

        try {
            User::query()->whereIn('id', HnrObligation::query()->select('user_id'))
                ->orWhereIn('id', HnrAccount::query()->select('user_id'))
                ->eachById(fn (User $user) => $hnr->evaluate($user));
        } catch (Throwable $exception) {
            $telemetry->job('hnr:evaluate.enabled', 'failed', null, $exception->getMessage());

            throw $exception;
        }

        $telemetry->job('hnr:evaluate.enabled', 'succeeded', (int) round((microtime(true) - $started) * 1000));
        $this->info('HnR review completed.');

        return self::SUCCESS;
    }
}
