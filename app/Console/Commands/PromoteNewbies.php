<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserStat;
use App\Services\Logging\AuditLogger;
use App\Services\Settings\SiteSettingsRepository;
use App\Services\Tracker\UserRatioBalance;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PromoteNewbies extends Command
{
    protected $signature = 'users:promote-newbies';

    protected $description = 'Promote eligible newbies using recorded traffic only';

    public function handle(SiteSettingsRepository $settings, AuditLogger $audit): int
    {
        $limits = $settings->getJson('roles.newbie_promotion');
        if (($limits['enabled'] ?? false) !== true || ! isset($limits['upload_gb'], $limits['ratio'])) {
            return self::SUCCESS;
        }

        // Keep the stored phase-one key so existing settings survive deployment.
        if ($limits['upload_gb'] > 8_589_934_591) {
            return self::SUCCESS;
        }
        $minimum = UserRatioBalance::toBytes((float) $limits['upload_gb']);
        $eligible = User::query()->where('role', User::ROLE_NEWBIE)
            ->where('is_banned', false)->where('is_disabled', false)->where('promotion_blocked', false);
        if ($minimum > 0) {
            $eligible->whereIn('id', UserStat::query()->select('user_id')->where('uploaded_bytes', '>=', $minimum));
        }

        foreach ($eligible->select('id')->lazyById(250) as $candidate) {
            DB::transaction(function () use ($candidate, $minimum, $limits, $audit): void {
                $user = User::query()->lockForUpdate()->find($candidate->id);
                if (! $user || $user->role !== User::ROLE_NEWBIE || $user->isBanned()
                    || $user->isDisabled() || $user->getAttribute('promotion_blocked')) {
                    return;
                }

                $traffic = UserStat::query()->where('user_id', $user->id)->lockForUpdate()->first();
                $up = (int) ($traffic->uploaded_bytes ?? 0);
                $down = (int) ($traffic->downloaded_bytes ?? 0);
                if ($up < $minimum || ($down > 0 && $up / $down < $limits['ratio'])) {
                    return;
                }

                $user->forceFill(['role' => User::ROLE_USER])->save();
                $audit->log('user.role_changed', $user, [
                    'target_user_id' => $user->id,
                    'old_role' => User::ROLE_NEWBIE,
                    'new_role' => User::ROLE_USER,
                    'audit_reason' => 'Automatic promotion: recorded traffic meets both configured thresholds.',
                    'uploaded_bytes' => $up,
                    'downloaded_bytes' => $down,
                    'thresholds' => $limits,
                ]);
            }, 3);
        }

        return self::SUCCESS;
    }
}
