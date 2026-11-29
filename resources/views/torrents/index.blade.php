@php
    // Test/view safety: ensure these always exist regardless of controller flow.
    $filters = $filters ?? [];
    $types = $types ?? [];
    $resolutions = $resolutions ?? [];
    $sources = $sources ?? [];
    $categories = $categories ?? collect();
    $torrentMetadata = $torrentMetadata ?? [];
    $torrentMetadataQuality = $torrentMetadataQuality ?? [];
    $torrentBrowseRows = $torrentBrowseRows ?? [];
    $groupedBrowse = $groupedBrowse ?? true;
    $releaseFamilies = $releaseFamilies ?? [];
    $browseUser = auth()->user();
    $canDownload = $canDownload ?? \App\Services\PermissionService::allow($browseUser, 'torrent.download');
    $canRss = $canRss ?? \App\Services\PermissionService::allow($browseUser, 'rss.access');
    $canWatch = $canWatch ?? \App\Services\PermissionService::allow($browseUser, 'watch.access');
    $rssQuery = collect($filters)->only(['q', 'type', 'resolution', 'source', 'release_group', 'language', 'audio_language', 'subtitle_language', 'year'])
        ->merge(request()->only(['subtitles', 'freeleech']))
        ->filter(static fn ($value): bool => filled($value))->all();
    if (filled($filters['category_id'] ?? null)) {
        $rssQuery['category'] = $filters['category_id'];
    }
    $rssUrl = $browseUser?->rss_token !== null
        ? route('rss.feed', ['token' => $browseUser->rss_token, ...$rssQuery])
        : null;
@endphp

@extends('layouts.app')

@section('title', 'Browse Torrents — '.config('app.name'))

@section('meta')
    <meta name="robots" content="noindex, nofollow">
    <link rel="stylesheet" href="{{ asset('css/nextgn-browse.css') }}">
@endsection

@section('content')
<div class="nextgn-browse-page">
    <div class="nextgn-browse-layout">
        <header class="nextgn-browse-header flex flex-wrap items-center gap-3">
            <h1 class="text-2xl font-semibold text-white">Browse</h1>
            <div class="nextgn-browse-search flex gap-2">
                <label for="browse-query" class="sr-only">Search releases</label>
                <input id="browse-query" form="browse-filters" type="search" name="q" maxlength="255" value="{{ $filters['q'] ?? '' }}" class="min-w-0 flex-1 rounded-xl border border-slate-700 bg-slate-900 px-4 py-2 text-sm text-white focus:border-brand" placeholder="Search releases">
                <button form="browse-filters" type="submit" class="rounded-xl bg-brand px-4 py-2 text-sm font-semibold text-slate-950">Search</button>
            </div>
            <p id="browse-search-status" role="status" class="sr-only"></p>
        </header>

        <aside class="nextgn-browse-filters min-w-0 space-y-4">
            <details id="browse-filter-panel" open class="rounded-xl border border-slate-800 bg-slate-900/75 p-4 shadow-lg shadow-slate-900/20">
                <summary class="cursor-pointer text-sm font-semibold text-white">Filters</summary>

                <form id="browse-filters" method="GET" action="{{ route('torrents.index') }}" class="mt-3 space-y-3">
                    @if ($types === [] && $resolutions === [] && $sources === [])
                        <p class="text-xs text-slate-400">Filter choices appear when approved torrents contain metadata.</p>
                    @endif
                    <div class="grid gap-3 rounded-lg border border-slate-800 bg-slate-950/20 p-3">
                        <div class="flex items-center justify-between gap-3">
                            <span class="text-xs font-semibold uppercase tracking-wide text-slate-400">Core filters</span>
                            <span class="text-[11px] text-slate-500">Primary browse controls</span>
                        </div>
                        <label class="text-sm font-semibold text-slate-300">
                            <span class="mb-1 block text-xs uppercase tracking-wide text-slate-500">Type</span>
                            <select name="type" class="w-full rounded-lg border border-slate-700 bg-slate-950/50 px-3 py-2 text-sm text-white">
                                <option value="">All types</option>
                                @foreach ($types as $type)
                                    <option value="{{ $type }}" @selected(($filters['type'] ?? '') === $type)>{{ ucfirst($type) }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="text-sm font-semibold text-slate-300">
                            <span class="mb-1 block text-xs uppercase tracking-wide text-slate-500">Resolution</span>
                            <select name="resolution" class="w-full rounded-lg border border-slate-700 bg-slate-950/50 px-3 py-2 text-sm text-white">
                                <option value="">All resolutions</option>
                                @foreach ($resolutions as $resolution)
                                    <option value="{{ $resolution }}" @selected(($filters['resolution'] ?? '') === $resolution)>{{ $resolution }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="text-sm font-semibold text-slate-300">
                            <span class="mb-1 block text-xs uppercase tracking-wide text-slate-500">Source</span>
                            <select name="source" class="w-full rounded-lg border border-slate-700 bg-slate-950/50 px-3 py-2 text-sm text-white">
                                <option value="">All sources</option>
                                @foreach ($sources as $source)
                                    <option value="{{ $source }}" @selected(($filters['source'] ?? '') === $source)>{{ $source }}</option>
                                @endforeach
                            </select>
                        </label>
                        @php
                            $subtitleValue = (string) ($filters['subtitle_language'] ?? '');
                            $subtitleOptions = [];
                            foreach (\App\Support\Languages\LanguageMetadataOptions::labels() as $language) {
                                $code = \App\Support\Languages\SubtitleLanguageMatcher::codes($language)[0] ?? $language;
                                $subtitleOptions[$code] = $language;
                            }
                            foreach (\App\Support\Languages\SubtitleLanguageMatcher::codes($subtitleValue) as $code) {
                                $subtitleOptions[$code] ??= $code;
                            }
                            asort($subtitleOptions, SORT_NATURAL | SORT_FLAG_CASE);
                        @endphp
                        <div id="browse-subtitle-filter" class="min-w-0 text-sm text-slate-300">
                            <label for="browse-subtitle-value" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Subtitle languages</label>
                            <input id="browse-subtitle-value" name="subtitle_language" maxlength="255" value="{{ $subtitleValue }}" placeholder="Danish, Swedish, …" class="w-full rounded-lg border border-slate-700 bg-slate-950/50 px-3 py-2 text-sm text-white">
                            <details id="browse-subtitle-choices" hidden class="rounded-lg border border-slate-700 bg-slate-950/50">
                                <summary class="cursor-pointer break-words px-3 py-2 text-sm text-white" id="browse-subtitle-summary">All subtitle languages</summary>
                                <div class="space-y-2 border-t border-slate-700 p-2">
                                    <p class="text-xs text-slate-400">Match any selected language.</p>
                                    <label for="browse-subtitle-search" class="sr-only">Find a language</label>
                                    <input id="browse-subtitle-search" type="search" placeholder="Find a language…" class="w-full rounded border border-slate-700 bg-slate-950 px-2 py-2 text-sm">
                                    <div class="max-h-56 space-y-1 overflow-y-auto">
                                        @foreach ($subtitleOptions as $code => $label)
                                            <label data-subtitle-option class="flex cursor-pointer items-center gap-2 rounded px-2 py-1.5 text-sm hover:bg-slate-800">
                                                <input type="checkbox" data-subtitle-choice value="{{ $code }}" data-label="{{ $label }}" data-aliases="{{ implode(',', \App\Support\Languages\SubtitleLanguageMatcher::variants((string) $code)) }}" @checked(in_array((string) $code, \App\Support\Languages\SubtitleLanguageMatcher::codes($subtitleValue), true))>
                                                <span>{{ $label }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                    <div class="flex flex-wrap justify-between gap-2">
                                        <button type="button" id="browse-subtitle-clear" class="text-sm text-brand">Clear all</button>
                                        <button type="button" id="browse-subtitle-done" class="rounded bg-brand px-3 py-1 text-sm font-semibold text-slate-950">Done</button>
                                    </div>
                                    <div id="browse-subtitle-manual" class="space-y-1">
                                        <p class="text-xs text-slate-400">Or enter language names or codes, separated by commas.</p>
                                    </div>
                                    <p id="browse-subtitle-status" role="status" class="text-xs text-amber-300"></p>
                                </div>
                            </details>
                        </div>
                        <label class="text-sm font-semibold text-slate-300">
                            <span class="mb-1 block text-xs uppercase tracking-wide text-slate-500">View</span>
                            <select name="grouped" class="w-full rounded-lg border border-slate-700 bg-slate-950/50 px-3 py-2 text-sm text-white">
                                <option value="1" @selected(($filters['grouped'] ?? '1') !== '0')>Grouped</option>
                                <option value="0" @selected(($filters['grouped'] ?? '1') === '0')>Flat</option>
                            </select>
                        </label>
                    </div>

                    <details class="rounded-lg border border-slate-800 bg-slate-950/20 p-3">
                        <summary class="cursor-pointer text-xs font-semibold uppercase tracking-wide text-slate-400 focus:outline-none focus:ring-2 focus:ring-brand/60">Metadata filters</summary>
                        <p class="mt-2 text-xs leading-5 text-slate-500">Use metadata to narrow discovery without adding extra row clutter.</p>
                        <div class="mt-3 grid gap-3">
                            @foreach (['language' => 'Language', 'audio_language' => 'Audio language'] as $field => $label)
                                <label class="text-sm font-semibold text-slate-300">
                                    <span class="mb-1 block text-xs uppercase tracking-wide text-slate-500">{{ $label }}</span>
                                    <input name="{{ $field }}" maxlength="80" value="{{ $filters[$field] ?? '' }}" class="w-full rounded-lg border border-slate-700 bg-slate-950/50 px-3 py-2 text-sm text-white">
                                </label>
                            @endforeach
                            @if ($categories->isNotEmpty())
                                <label class="text-sm font-semibold text-slate-300">
                                    <span class="mb-1 block text-xs uppercase tracking-wide text-slate-500">Category</span>
                                    <select name="category_id" class="w-full rounded-lg border border-slate-700 bg-slate-950/50 px-3 py-2 text-sm text-white">
                                        <option value="">All categories</option>
                                        @foreach ($categories as $category)
                                            <option value="{{ $category->id }}" @selected((string) ($filters['category_id'] ?? '') === (string) $category->id)>{{ $category->name }}</option>
                                        @endforeach
                                    </select>
                                </label>
                            @endif
                            <label class="text-sm font-semibold text-slate-300">
                                <span class="mb-1 block text-xs uppercase tracking-wide text-slate-500">Order by</span>
                                <select name="order" class="w-full rounded-lg border border-slate-700 bg-slate-950/50 px-3 py-2 text-sm text-white">
                                    <option value="created" @selected(($filters['order'] ?? 'created') === 'created')>Added</option>
                                    <option value="size" @selected(($filters['order'] ?? '') === 'size')>Size</option>
                                    <option value="seeders" @selected(($filters['order'] ?? '') === 'seeders')>Seeders</option>
                                    <option value="leechers" @selected(($filters['order'] ?? '') === 'leechers')>Leechers</option>
                                    <option value="completed" @selected(($filters['order'] ?? '') === 'completed')>Completed</option>
                                </select>
                            </label>
                            <label class="text-sm font-semibold text-slate-300">
                                <span class="mb-1 block text-xs uppercase tracking-wide text-slate-500">Direction</span>
                                <select name="direction" class="w-full rounded-lg border border-slate-700 bg-slate-950/50 px-3 py-2 text-sm text-white">
                                    <option value="desc" @selected(($filters['direction'] ?? 'desc') === 'desc')>Desc</option>
                                    <option value="asc" @selected(($filters['direction'] ?? 'desc') === 'asc')>Asc</option>
                                </select>
                            </label>
                            <p class="text-xs leading-5 text-slate-500">Language, audio, subtitle, and related metadata continue to drive filters, RSS, saved views, and automation.</p>
                        </div>
                    </details>

                    <div class="flex flex-wrap gap-3 pt-1">
                        <button type="submit" class="rounded-lg bg-brand px-5 py-2 text-sm font-semibold text-white">Apply</button>
                        <a href="{{ route('torrents.index') }}" class="rounded-lg border border-slate-700 px-5 py-2 text-sm font-semibold text-slate-200">Reset</a>
                    </div>
                </form>

                <details class="mt-4 border-t border-slate-800 pt-3">
                    <summary class="cursor-pointer text-sm font-semibold text-slate-300">Saved views</summary>
                    <form method="POST" action="{{ route('account.saved-intents.store') }}" class="mt-3">
                        @csrf
                        <div data-browse-saved-filters>
                            @foreach (['q', 'type', 'resolution', 'source', 'category_id', 'language', 'audio_language', 'subtitle_language', 'year', 'order', 'direction', 'grouped'] as $key)
                                @if (($filters[$key] ?? '') !== '' && ($filters[$key] ?? null) !== null)
                                    <input type="hidden" name="{{ $key }}" value="{{ $filters[$key] }}">
                                @endif
                            @endforeach
                        </div>
                        <label class="block text-sm font-semibold text-slate-300">
                            <span class="mb-1 block text-xs uppercase tracking-wide text-slate-400">Saved view name</span>
                            <input
                                type="text"
                                name="name"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950/50 px-3 py-2 text-sm text-white placeholder:text-slate-500 focus:border-brand focus:outline-none"
                                placeholder="Browse view"
                                required
                            >
                        </label>
                        <div class="mt-3 flex flex-col gap-1">
                            <button type="submit" class="rounded-lg border border-brand/70 px-5 py-2 text-sm font-semibold text-brand hover:bg-brand/10">Save current view</button>
                            <span class="text-xs text-slate-500">Save these filters as a reusable view.</span>
                        </div>
                    </form>

                    <div class="mt-4 flex flex-wrap items-center gap-3 border-t border-slate-800 pt-4">
                        <a href="{{ route('account.saved-intents.index') }}" class="inline-flex justify-center rounded-lg border border-slate-700 px-4 py-2 text-sm font-semibold text-slate-200">Saved views</a>
                    </div>
                </details>
                @if ($canRss)
                <p class="mt-3 text-xs leading-5 text-slate-500">RSS uses your current filters. Tip: @include('partials.search-alias-guidance', ['variant' => 'examples'])</p>
                @endif
            </details>
        </aside>

        <section id="browse-results" aria-label="Search results" class="nextgn-browse-results min-w-0 overflow-hidden rounded-xl border border-slate-800 bg-slate-900/60 shadow-lg shadow-slate-900/20">
            @php
                $categoryQuery = request()->except(['page', 'category', 'category_id', 'type']);
                $activeCategory = (string) ($filters['category_id'] ?? '');
            @endphp
            <div class="nextgn-browse-actions flex flex-wrap items-center justify-between gap-3 border-b border-slate-800 px-3 py-2">
                <nav class="nextgn-browse-categories flex max-w-full flex-wrap gap-1" aria-label="Browse categories">
                    <a href="{{ route('torrents.index', $categoryQuery) }}" @if ($activeCategory === '') aria-current="page" @endif class="shrink-0 rounded-lg px-3 py-1.5 text-sm text-slate-300 hover:bg-slate-800 aria-[current=page]:bg-brand/20 aria-[current=page]:text-white">All</a>
                    @foreach ($categories as $category)
                        <a href="{{ route('torrents.index', [...$categoryQuery, 'category_id' => $category->id]) }}" @if ($activeCategory === (string) $category->id) aria-current="page" @endif class="shrink-0 rounded-lg px-3 py-1.5 text-sm text-slate-300 hover:bg-slate-800 aria-[current=page]:bg-brand/20 aria-[current=page]:text-white">{{ $category->name }}</a>
                    @endforeach
                </nav>
                @if ($canWatch)
                <a href="{{ route('account.watch-presets.create', $rssQuery) }}" class="rounded-lg px-3 py-2 text-sm text-brand">Watch this search</a>
                @endif
                @if ($canRss)
                <a href="{{ route('account.rss.presets.create', $rssQuery) }}" class="rounded-lg px-3 py-2 text-sm font-semibold text-brand hover:text-brand/80">Save this search as RSS feed</a>
                <details id="search-feed" class="text-sm" @if (request()->boolean('rss_ready')) open @endif>
                    <summary class="cursor-pointer rounded-lg px-3 py-2 text-brand">RSS for this search</summary>
                    @if ($rssUrl)
                        <label class="block py-2">Copy feed URL
                            <input readonly value="{{ $rssUrl }}" class="block w-full rounded border border-slate-700 bg-slate-950 p-2">
                        </label>
                        <a href="{{ $rssUrl }}" class="text-brand">Open feed</a>
                    @else
                        <form method="POST" action="{{ route('account.rss.enable', $rssQuery) }}" class="py-2">
                            @csrf
                            <button type="submit" class="text-brand">Create my feed URL</button>
                        </form>
                    @endif
                </details>
                @endif
                <p data-browse-result-count class="shrink-0 text-xs tabular-nums text-slate-400">{{ $torrents->total() }} results</p>
            </div>

            @if ($groupedBrowse)
                <div class="nextgn-results-viewport overflow-x-auto" aria-label="Release versions">
                    <table class="nextgn-results-table w-full text-sm">
                        <thead class="bg-slate-950/60 text-[11px] uppercase tracking-wide text-slate-500">
                            <tr>
                                <th scope="col" class="px-3 py-2 text-left font-semibold">Name / release title</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Size</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Seed</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Leech</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Snatches</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Added</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Download</th>
                            </tr>
                        </thead>
                        @forelse ($releaseFamilies as $family)
                            @php
                                $primary = $family['primary'];
                                $familyRows = $family['torrents'] ?? collect([$primary])->merge($family['alternatives']);
                            @endphp
                            <tbody class="nextgn-release-family divide-y divide-slate-800/80 text-slate-100">
                                @foreach ($familyRows as $torrent)
                                    @php
                                        $row = $torrentBrowseRows[$torrent->id] ?? [];
                                        $isPrimary = $torrent->is($primary);
                                        $isFreeleech = (bool) ($row['is_freeleech'] ?? false);
                                        $seedersFormatted = $row['seeders_formatted'] ?? '0';
                                        $leechersFormatted = $row['leechers_formatted'] ?? '0';
                                        $completedFormatted = $row['completed_formatted'] ?? number_format((int) $torrent->completed);
                                        $uploadedDate = $row['uploaded_date'] ?? '—';
                                        $rowTone = $isPrimary ? 'bg-emerald-500/[0.04] ring-1 ring-inset ring-emerald-500/10' : 'hover:bg-slate-800/35';
                                    @endphp
                                    <tr class="{{ $rowTone }}">
                                        <td class="nextgn-release-name px-3 py-1.5 align-top">
                                            <div class="flex items-start gap-2">
                                                <span class="mt-1 h-2.5 w-2.5 rounded-full {{ $isPrimary ? 'bg-emerald-400' : 'bg-slate-600' }}" aria-hidden="true"></span>
                                                <div class="min-w-0 space-y-1">
                                                    <div class="flex flex-wrap items-center gap-1.5">
                                                        @if ($isFreeleech)
                                                            <span class="rounded border border-cyan-500/50 bg-cyan-950/40 px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wide text-cyan-200">FL</span>
                                                        @endif
                                                        <a href="{{ route('torrents.show', $torrent) }}" class="break-words [overflow-wrap:anywhere] font-semibold leading-5 text-white hover:text-brand">{{ $torrent->name }}</a>
                                                    </div>
                                                    @php
                                                        $rowContext = collect([$row['type_label'] ?? null, $row['resolution_label'] ?? null, $row['release_group'] ?? null, $row['category_label'] ?? null, $row['year'] ?? null, $row['source_label'] ?? null, $row['codec_label'] ?? null, ...($row['language_badges'] ?? [])])->reject(fn ($value) => blank($value) || $value === '—')->implode(' · ');
                                                    @endphp
                                                    @if ($rowContext !== '')
                                                        <p class="text-xs leading-4 text-slate-400">{{ $rowContext }}</p>
                                                    @endif

                                                </div>
                                            </div>
                                        </td>
                                        <td data-label="Size" class="px-3 py-1.5 text-right align-top font-mono text-xs text-slate-200">{{ $torrent->formatted_size }}</td>
                                        <td data-label="Seed" class="px-3 py-1.5 text-right align-top font-mono text-sm font-bold text-rose-300" aria-label="{{ $seedersFormatted }} seeders">{{ $seedersFormatted }}</td>
                                        <td data-label="Leech" class="px-3 py-1.5 text-right align-top font-mono text-sm text-amber-300" aria-label="{{ $leechersFormatted }} leechers">{{ $leechersFormatted }}</td>
                                        <td data-label="Snatches" class="px-3 py-1.5 text-right align-top font-mono text-sm text-slate-300" aria-label="{{ $completedFormatted }} snatches">{{ $completedFormatted }}</td>
                                        <td data-label="Added" class="whitespace-nowrap px-3 py-1.5 text-right align-top font-mono text-[11px] text-slate-400">{{ $uploadedDate }}</td>
                                        <td data-label="Download" class="px-3 py-1.5 text-right align-top">
                                            @if ($canDownload)
                                                <a href="{{ route('torrents.download', $torrent) }}" class="inline-flex rounded-md border border-slate-700 px-2 py-0.5 text-xs font-semibold text-cyan-100 hover:border-brand" aria-label="Download {{ $torrent->name }}">Download</a>
                                            @else
                                                <span class="text-xs text-slate-500">Restricted</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        @empty
                            <tbody>
                                <tr>
                                    <td colspan="7">
                                        <div class="px-4 py-10 text-center">
                                            <p class="text-base font-semibold text-white">No torrents matched your filters.</p>
                                            <p class="mx-auto mt-2 max-w-md text-sm leading-6 text-slate-400">This can happen with a narrow search or before matching uploads are approved. Clear filters, broaden metadata terms, inspect the latest releases, or save this view and check back later.</p>
                                            <div class="mt-4 flex flex-col justify-center gap-3 sm:flex-row">
                                                <a href="{{ route('torrents.index') }}" class="inline-flex justify-center rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-slate-950">Clear filters</a>
                                                @if (\App\Services\PermissionService::allow(auth()->user(), 'torrent.upload'))
                                                    <a href="{{ route('torrents.upload') }}" class="inline-flex justify-center rounded-lg border border-slate-700 px-4 py-2 text-sm font-semibold text-slate-200">Upload a release</a>
                                                @endif
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        @endforelse
                    </table>
                </div>
            @else
                <div class="nextgn-results-viewport overflow-x-auto" aria-label="Torrent results">
                    <table class="nextgn-results-table w-full divide-y divide-slate-800 text-sm">
                        <thead class="bg-slate-900/80 text-[11px] uppercase tracking-wide text-slate-500">
                            <tr>
                                <th scope="col" class="px-3 py-2 text-left">Name / release title</th>
                                <th scope="col" class="px-3 py-2 text-right">Size</th>
                                <th scope="col" class="px-3 py-2 text-right">Seed</th>
                                <th scope="col" class="px-3 py-2 text-right">Leech</th>
                                <th scope="col" class="px-3 py-2 text-right">Snatches</th>
                                <th scope="col" class="px-3 py-2 text-right">Added</th>
                                <th scope="col" class="px-3 py-2 text-right">Download</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-800 text-slate-100">
                            @forelse ($torrents as $torrent)
                                @php
                                    $row = $torrentBrowseRows[$torrent->id] ?? [];
                                    $isFreeleech = (bool) ($row['is_freeleech'] ?? false);
                                    $seedersFormatted = $row['seeders_formatted'] ?? '0';
                                    $leechersFormatted = $row['leechers_formatted'] ?? '0';
                                    $completedFormatted = $row['completed_formatted'] ?? number_format((int) $torrent->completed);
                                    $uploadedDate = $row['uploaded_date'] ?? '—';
                                @endphp
                                <tr class="hover:bg-slate-800/35">
                                    <td class="nextgn-release-name px-3 py-1.5 align-top">
                                        <div class="flex items-start gap-2">
                                            <span class="mt-1 h-2.5 w-2.5 rounded-full bg-slate-600" aria-hidden="true"></span>
                                            <div class="min-w-0 space-y-1">
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    @if ($isFreeleech)
                                                        <span class="rounded border border-cyan-500/50 bg-cyan-950/40 px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wide text-cyan-200">FL</span>
                                                    @endif
                                                    <a href="{{ route('torrents.show', $torrent) }}" class="break-words [overflow-wrap:anywhere] font-semibold leading-5 text-white hover:text-brand">{{ $torrent->name }}</a>
                                                </div>
                                                @php
                                                    $rowContext = collect([$row['type_label'] ?? null, $row['resolution_label'] ?? null, $row['release_group'] ?? null, $row['category_label'] ?? null, $row['year'] ?? null, $row['source_label'] ?? null, $row['codec_label'] ?? null, ...($row['language_badges'] ?? [])])->reject(fn ($value) => blank($value) || $value === '—')->implode(' · ');
                                                @endphp
                                                @if ($rowContext !== '')
                                                    <p class="text-xs leading-4 text-slate-400">{{ $rowContext }}</p>
                                                @endif

                                            </div>
                                        </div>
                                    </td>
                                    <td data-label="Size" class="px-3 py-1.5 text-right align-top font-mono text-xs text-slate-200">{{ $torrent->formatted_size }}</td>
                                    <td data-label="Seed" class="px-3 py-1.5 text-right align-top font-mono text-sm font-bold text-rose-300" aria-label="{{ $seedersFormatted }} seeders">{{ $seedersFormatted }}</td>
                                    <td data-label="Leech" class="px-3 py-1.5 text-right align-top font-mono text-sm text-amber-300" aria-label="{{ $leechersFormatted }} leechers">{{ $leechersFormatted }}</td>
                                    <td data-label="Snatches" class="px-3 py-1.5 text-right align-top font-mono text-sm text-slate-300" aria-label="{{ $completedFormatted }} snatches">{{ $completedFormatted }}</td>
                                    <td data-label="Added" class="whitespace-nowrap px-3 py-1.5 text-right align-top font-mono text-[11px] text-slate-400">{{ $uploadedDate }}</td>
                                    <td data-label="Download" class="px-3 py-1.5 text-right align-top">
                                        @if ($canDownload)
                                                    <a href="{{ route('torrents.download', $torrent) }}" class="inline-flex rounded-md border border-slate-700 px-2 py-0.5 text-xs font-semibold text-cyan-100 hover:border-brand" aria-label="Download {{ $torrent->name }}">Download</a>
                                                    @else
                                                        <span class="text-xs text-slate-500">Restricted</span>
                                                    @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="px-4 py-10 text-center">
                                            <p class="text-base font-semibold text-white">No torrents matched your filters.</p>
                                            <p class="mx-auto mt-2 max-w-md text-sm leading-6 text-slate-400">This can happen with a narrow search or before matching uploads are approved. Clear filters, broaden metadata terms, inspect the latest releases, or save this view and check back later.</p>
                                            <div class="mt-4 flex flex-col justify-center gap-3 sm:flex-row">
                                                <a href="{{ route('torrents.index') }}" class="inline-flex justify-center rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-slate-950">Clear filters</a>
                                                @if (\App\Services\PermissionService::allow(auth()->user(), 'torrent.upload'))
                                    <a href="{{ route('torrents.upload') }}" class="inline-flex justify-center rounded-lg border border-slate-700 px-4 py-2 text-sm font-semibold text-slate-200">Upload a release</a>
                                @endif
                                            </div>
                                        </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif
            <div class="border-t border-slate-800 bg-slate-900/70 px-4 py-3">
                {{ $torrents->links() }}
            </div>
        </section>
    </div>
</div>
@endsection

@push('scripts')
    <script src="{{ asset('js/nextgn-browse-search.js') }}" defer></script>
@endpush
