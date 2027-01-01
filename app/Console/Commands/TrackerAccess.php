<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ChangeAccess;
use App\Console\Commands\Concerns\AuthenticatesOperator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class TrackerAccess extends Command
{
    use AuthenticatesOperator;

    protected $signature = 'tracker:access {kind} {id} {operation} {--reason=}';

    protected $description = 'Sysop: ban, unban, disable or enable a user or torrent';

    public function handle(ChangeAccess $action): int
    {
        try {
            $permission = $this->argument('kind') === 'user' ? 'users.access' : 'torrent.block';
            if (! $this->authenticateOperator('Sysop email', $permission)) {
                return self::FAILURE;
            }
            $action->handle([
                'kind' => $this->argument('kind'), 'id' => $this->argument('id'),
                'operation' => $this->argument('operation'), 'reason' => trim((string) $this->option('reason')),
            ]);
            $this->info('Access change recorded.');

            return self::SUCCESS;
        } catch (ValidationException|HttpExceptionInterface) {
            $this->error('Invalid or protected target, action or reason.');

            return self::FAILURE;
        } finally {
            Auth::forgetGuards();
        }
    }
}
