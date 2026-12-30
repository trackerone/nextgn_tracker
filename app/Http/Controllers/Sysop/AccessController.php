<?php

declare(strict_types=1);

namespace App\Http\Controllers\Sysop;

use App\Actions\ChangeAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class AccessController
{
    public function __invoke(Request $request, ChangeAccess $action): RedirectResponse
    {
        $action->handle($request->only(['kind', 'id', 'operation', 'reason']));

        return back()->with('access_result', 'Access change recorded.');
    }
}
