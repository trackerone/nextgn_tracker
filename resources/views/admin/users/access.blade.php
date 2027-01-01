@php
    $actor = auth()->user();
    $roles = \App\Services\PermissionService::assignableRoles($actor, $target);
    $features = \App\Services\PermissionService::editableFeatures($actor, $target);
@endphp
@if ($roles || $features)
    <section class="mt-6 space-y-5 rounded-2xl border border-slate-700 bg-slate-900 p-5 text-slate-100">
        <h2 class="text-lg font-semibold">Account access · {{ $target->role }}</h2>
        @if ($errors->any()) <p role="alert">{{ $errors->first() }}</p> @endif
        @if ($roles)
            <form method="POST" action="{{ route('admin.users.role.update', $target) }}" class="flex flex-wrap items-end gap-3">
                @csrf
                @method('PATCH')
                <label>Role
                    <select class="block rounded bg-slate-950" name="role" required>
                        @foreach ($roles as $role)
                            <option value="{{ $role }}" @selected($role === $target->role)>{{ $role }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Audit reason <input class="block rounded bg-slate-950" name="audit_reason" required maxlength="1000"></label>
                <button class="rounded bg-sky-700 px-4 py-2">Change role</button>
            </form>
        @endif
        @if ($features)
            @if ($target->role === 'newbie' && isset($features['messages']))
                <p class="text-sm text-amber-200"><code>messages.access</code> · Allow does not let newbies start conversations. They can reply only to the staff member who contacted them, in that conversation. Deny also blocks staff messages and replies.</p>
            @endif
            @php
                $overrides = \App\Models\UserPermissionOverride::where('user_id', $target->id)->pluck('allowed', 'permission');
            @endphp
            <form method="POST" action="{{ route('admin.users.permission.update', $target) }}" class="flex flex-wrap items-end gap-3">
                @csrf
                <label class="min-w-0">Individual permission
                    <select class="block max-w-full rounded bg-slate-950" name="feature" required>
                        <option value="">Select permission</option>
                        @foreach ($features as $feature => $key)
                            <option value="{{ $feature }}">{{ $key }} · {{ isset($overrides[$key]) ? ($overrides[$key] ? 'Allow' : 'Deny') : 'Inherit' }}</option>
                        @endforeach
                    </select>
                </label>
                <label>New setting
                    <select class="block rounded bg-slate-950" name="state" required>
                        <option value="">Select</option>
                        <option value="inherit">Inherit</option>
                        <option value="allow">Allow</option>
                        <option value="deny">Deny</option>
                    </select>
                </label>
                <label>Audit reason <input class="block rounded bg-slate-950" name="audit_reason" required maxlength="1000"></label>
                <button class="rounded bg-sky-700 px-4 py-2">Save permission</button>
            </form>
        @endif
        @if ($actor->isSysop() && $target?->role === 'newbie' && $target->promotion_blocked)
            <form method="POST" action="{{ route('sysop.permissions.release', $target) }}" class="flex flex-wrap items-center gap-3">
                @csrf
                @method('PATCH')
                <span>Automatic promotion blocked for {{ $target->name }}</span>
                <label>Audit reason <input class="rounded bg-slate-950" name="audit_reason" required maxlength="1000"></label>
                <button class="rounded bg-sky-700 px-4 py-2 text-white">Remove block</button>
            </form>
        @endif
    </section>
@endif
