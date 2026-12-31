    <div class="space-y-4 rounded-2xl border border-slate-700 bg-slate-950/40 p-4 sm:p-5">
        <div>
            <h3 class="text-base font-semibold text-white">Who can register?</h3>
            <p class="mt-1 text-sm leading-6 text-slate-400">This is your tracker's signup policy. It applies everywhere, including the registration form and server-side account creation, without editing code or restarting the server.</p>
        </div>
        <form method="POST" action="{{ route('sysop.registration.update') }}" class="space-y-4">
            @csrf
            @method('PATCH')
            @foreach ([
                'closed' => ['Closed', 'No public signup. Existing members can still log in.'],
                'invite' => ['Invitation only', 'New members must enter a valid, unused invitation.'],
                'open' => ['Open registration', 'Anyone can create an account. Invitation codes remain optional.'],
            ] as $mode => [$title, $description])
                <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-800 bg-slate-900/70 p-3 text-sm">
                    <input type="radio" name="registration_mode" value="{{ $mode }}" @checked(old('registration_mode', $registrationMode) === $mode) required class="mt-1 accent-emerald-500">
                    <span>
                        <span class="block font-semibold text-slate-100">{{ $title }}</span>
                        <span class="mt-1 block text-slate-400">{{ $description }}</span>
                    </span>
                </label>
            @endforeach
            <label class="block text-sm text-slate-200">
                Reason for change
                <input type="text" name="audit_reason" value="{{ old('audit_reason') }}" maxlength="1000" required placeholder="Why are you changing registration?" class="mt-2 block w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-white">
            </label>
            <button type="submit" class="rounded-xl bg-brand px-4 py-2 text-sm font-semibold text-slate-950">Save registration policy</button>
        </form>
    </div>
