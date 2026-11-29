@extends('layouts.app')

@section('title', 'Correct torrent metadata — '.config('app.name'))

@section('meta')
    <meta name="robots" content="noindex, nofollow">
@endsection

@section('content')
    <div class="mx-auto max-w-5xl space-y-6">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-amber-400">Staff / Published torrent</p>
            <h1 class="mt-2 text-2xl font-semibold text-white">Correct release metadata</h1>
            <p class="mt-2 break-words text-sm text-slate-300">{{ $torrent->name }}</p>
            <p class="mt-2 text-sm text-slate-400">Edits take effect on Browse, torrent details and RSS without deleting, reuploading or changing the .torrent file, infohash, slug, uploader, publication time, or download history.</p>
            <a href="{{ route('torrents.show', $torrent) }}" class="mt-3 inline-block text-sm font-semibold text-cyan-200 hover:text-cyan-100">Back to torrent details</a>
        </div>

        @if ($errors->any())
            <div role="alert" class="rounded-xl border border-rose-500/60 bg-rose-950/30 p-4 text-sm text-rose-100">
                <p class="font-semibold">Correct these fields:</p>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form action="{{ route('staff.torrents.metadata.update', $torrent) }}" method="POST" class="space-y-6 [&_label]:block [&_label]:text-sm [&_label]:font-semibold [&_label]:text-slate-300 [&_input]:mt-1 [&_input]:w-full [&_input]:rounded-xl [&_input]:border [&_input]:border-slate-700 [&_input]:bg-slate-950/60 [&_input]:px-3 [&_input]:py-2.5 [&_input]:text-sm [&_input]:text-slate-100 [&_select]:mt-1 [&_select]:w-full [&_select]:rounded-xl [&_select]:border [&_select]:border-slate-700 [&_select]:bg-slate-950/60 [&_select]:px-3 [&_select]:py-2.5 [&_select]:text-sm [&_select]:text-slate-100">
            @csrf
            @method('PATCH')
            <input type="hidden" name="metadata_revision" value="{{ old('metadata_revision', $metadataRevision) }}">

            <section class="rounded-2xl border border-slate-800 bg-slate-900/60 p-5">
                <h2 class="font-semibold text-white">Languages and subtitles</h2>
                <p class="mt-1 text-sm text-slate-400">For example: Danish or da, Swedish or sv, Norwegian or no. Multiple subtitles: da, sv, no. These values are normalized for Browse and RSS.</p>
                <div class="mt-4 grid gap-4 md:grid-cols-2">
                    <div><label for="subtitles">Subtitles (list)</label><input id="subtitles" name="subtitles" type="text" value="{{ old('subtitles', $metadata['subtitles'] ?? '') }}" placeholder="da, sv, no"></div>
                    <div><label for="subtitle_language">Subtitle language</label><input id="subtitle_language" name="subtitle_language" type="text" value="{{ old('subtitle_language', $metadata['subtitle_language'] ?? '') }}" placeholder="da"></div>
                    <div><label for="language">Language</label><input id="language" name="language" type="text" value="{{ old('language', $metadata['language'] ?? '') }}" placeholder="English"></div>
                    <div><label for="audio_language">Audio language</label><input id="audio_language" name="audio_language" type="text" value="{{ old('audio_language', $metadata['audio_language'] ?? '') }}" placeholder="en"></div>
                </div>
            </section>

            <section class="rounded-2xl border border-slate-800 bg-slate-900/60 p-5">
                <h2 class="font-semibold text-white">Release metadata</h2>
                <div class="mt-4 grid gap-4 md:grid-cols-2">
                    <div><label for="title">Title</label><input id="title" name="title" type="text" value="{{ old('title', $metadata['title'] ?? '') }}"></div>
                    <div><label for="year">Year</label><input id="year" name="year" type="number" min="1900" max="{{ now()->year + 2 }}" value="{{ old('year', $metadata['year'] ?? '') }}"></div>
                    <div>
                        <label for="type">Type</label>
                        <select id="type" name="type">
                            <option value="">Not specified</option>
                            @foreach ($types as $value => $label)
                                <option value="{{ $value }}" @selected(old('type', $metadata['type'] ?? '') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div><label for="resolution">Resolution</label><input id="resolution" name="resolution" type="text" value="{{ old('resolution', $metadata['resolution'] ?? '') }}" placeholder="1080p"></div>
                    <div><label for="source">Source</label><input id="source" name="source" type="text" value="{{ old('source', $metadata['source'] ?? '') }}" placeholder="BluRay"></div>
                    <div><label for="release_group">Release group</label><input id="release_group" name="release_group" type="text" value="{{ old('release_group', $metadata['release_group'] ?? '') }}"></div>
                    <div><label for="imdb_id">IMDb ID</label><input id="imdb_id" name="imdb_id" type="text" value="{{ old('imdb_id', $metadata['imdb_id'] ?? '') }}" placeholder="tt1234567"></div>
                    <div><label for="tmdb_id">TMDB ID</label><input id="tmdb_id" name="tmdb_id" type="number" min="1" value="{{ old('tmdb_id', $metadata['tmdb_id'] ?? '') }}"></div>
                </div>
            </section>

            <section class="rounded-2xl border border-amber-600/40 bg-slate-900/60 p-5">
                <label for="reason">Reason for correction <span class="text-amber-200">(required, audit logged)</span></label>
                <input id="reason" name="reason" type="text" maxlength="500" minlength="8" required value="{{ old('reason') }}" placeholder="Missing Danish subtitles in original approved metadata">
                <p class="mt-2 text-xs text-slate-400">Every changed field is recorded with its previous value, new value, reason and staff account. File contents, NFO and torrent identity cannot be changed here.</p>
                <div class="mt-4 flex flex-wrap gap-3">
                    <button type="submit" class="rounded-xl bg-brand px-5 py-3 text-sm font-semibold text-slate-950">Save metadata correction</button>
                    <a href="{{ route('torrents.show', $torrent) }}" class="rounded-xl border border-slate-600 px-5 py-3 text-sm font-semibold text-slate-200">Cancel</a>
                </div>
            </section>
        </form>
    </div>
@endsection
