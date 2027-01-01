<fieldset class="grid w-full gap-3 sm:grid-cols-2">
    <legend class="mb-2 font-semibold text-slate-100">Forum access</legend>
    @php($form = $currentForum ? 'edit' : 'create')
    <input type="hidden" name="access_form" value="{{ $form }}">
    @foreach (['min_read_role' => 'Minimum role to read', 'min_write_role' => 'Minimum role to write'] as $field => $label)
        @php($selectedRank = old('access_form') === $form ? old($field) : $currentForum?->getAttribute($field))
        <label class="text-sm text-slate-200">{{ $label }}
            <select name="{{ $field }}" class="mt-1 block w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2">
                <option value="">No limit</option>
                @foreach (\App\Models\User::ROLES as $rank)
                    <option value="{{ $rank }}" @selected($selectedRank === $rank)>{{ ucwords(str_replace('_', ' ', $rank)) }}</option>
                @endforeach
            </select>
        </label>
    @endforeach
    <p class="text-sm text-slate-400 sm:col-span-2">No limit keeps existing permissions. Limits use account roles. Earned classes do not affect access. Writing requires at least the reading role.</p>
    <label class="text-sm text-slate-200 sm:col-span-2">Audit reason {{ $currentForum ? '(required)' : '(required for restricted access)' }}
        <input name="audit_reason" maxlength="1000" @required($currentForum !== null) class="mt-1 block w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2">
    </label>
</fieldset>
