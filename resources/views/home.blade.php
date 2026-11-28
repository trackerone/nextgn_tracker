@extends('layouts.app')

@section('title', 'Home — '.config('app.name'))

@section('meta')
    <meta name="robots" content="noindex, nofollow">
@endsection

@section('content')
<div class="min-w-0 space-y-6 [overflow-wrap:anywhere]">
    <section aria-labelledby="home-title" class="rounded-2xl border border-slate-800 bg-slate-900/75 px-5 py-6 sm:px-8 sm:py-9">
        <div class="max-w-4xl">
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-brand">NEXTGN · Discover</p>
            <h1 id="home-title" class="mt-2 text-2xl font-semibold tracking-tight text-white sm:text-4xl">Find your next release</h1>
            <p class="mt-3 max-w-2xl text-sm leading-6 text-slate-300">Search the library or see what has just been added. Use Browse for filters, release details and downloads.</p>
            @if ($canBrowse)
                <form method="GET" action="{{ route('torrents.index') }}" role="search" class="mt-6 flex min-w-0 flex-col gap-2 sm:flex-row sm:items-end">
                    <div class="min-w-0 flex-1">
                        <label for="home-search" class="mb-2 block text-xs font-semibold uppercase tracking-wide text-slate-400">Search releases</label>
                        <input id="home-search" name="q" type="search" maxlength="255" placeholder="Title, year or release name"
                               class="w-full min-w-0 rounded-xl border border-slate-700 bg-slate-950/80 px-4 py-3 text-sm text-white placeholder:text-slate-500 focus:border-brand focus:outline-none focus:ring-1 focus:ring-brand">
                    </div>
                    <button type="submit" class="rounded-xl bg-brand px-6 py-3 text-sm font-semibold text-slate-950 hover:opacity-90">Search</button>
                </form>
                <a href="{{ route('torrents.index') }}" class="mt-4 inline-flex text-sm font-semibold text-brand hover:text-brand/80">Browse all releases →</a>
            @else
                <p class="mt-5 text-sm text-slate-400">Library browsing is not available for your account.</p>
                <a href="{{ route('account.index') }}" class="mt-3 inline-flex text-sm font-semibold text-brand hover:text-brand/80">Open my account →</a>
            @endif
        </div>
    </section>

    @if ($followNewCount > 0 || $myOpenUploads > 0 || ($pendingModerationCount !== null && $pendingModerationCount > 0))
        <section aria-labelledby="home-attention-title" class="rounded-2xl border border-slate-800 bg-slate-900/50 p-4 sm:p-5">
            <h2 id="home-attention-title" class="text-base font-semibold text-white">Needs your attention</h2>
            <div class="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                @if ($followNewCount > 0)
                    <a href="{{ route('my.follows') }}" class="flex items-center justify-between gap-3 rounded-xl border border-slate-700 bg-slate-950/50 px-4 py-3 text-sm text-slate-200 hover:border-brand/60">
                        <span>New matches for followed titles</span><strong class="shrink-0 text-emerald-300">{{ $followNewCount }}</strong>
                    </a>
                @endif
                @if ($myOpenUploads > 0)
                    <a href="{{ route('my.uploads') }}" class="flex items-center justify-between gap-3 rounded-xl border border-slate-700 bg-slate-950/50 px-4 py-3 text-sm text-slate-200 hover:border-brand/60">
                        <span>My uploads awaiting review</span><strong class="shrink-0 text-amber-300">{{ $myOpenUploads }}</strong>
                    </a>
                @endif
                @if ($pendingModerationCount !== null && $pendingModerationCount > 0)
                    <a href="{{ route('moderation.uploads') }}" class="flex items-center justify-between gap-3 rounded-xl border border-slate-700 bg-slate-950/50 px-4 py-3 text-sm text-slate-200 hover:border-brand/60">
                        <span>Uploads awaiting moderation</span><strong class="shrink-0 text-brand">{{ $pendingModerationCount }}</strong>
                    </a>
                @endif
            </div>
        </section>
    @endif

    @if ($canBrowse)
        <section aria-labelledby="home-new-title" class="overflow-hidden rounded-2xl border border-slate-800 bg-slate-900/60">
            <header class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-800 px-4 py-4 sm:px-5">
                <div>
                    <h2 id="home-new-title" class="text-lg font-semibold text-white">New in the library</h2>
                    <p class="mt-1 text-xs text-slate-400">Six latest visible releases. Browse has the full catalog and filters.</p>
                </div>
                <a href="{{ route('torrents.index') }}" class="shrink-0 text-sm font-semibold text-brand hover:text-brand/80">See all →</a>
            </header>
            <div class="divide-y divide-slate-800">
                @forelse ($recentTorrents as $torrent)
                    <a href="{{ route('torrents.show', $torrent) }}" class="flex min-w-0 flex-col gap-2 px-4 py-3 transition hover:bg-slate-800/40 sm:flex-row sm:items-center sm:justify-between sm:gap-5 sm:px-5">
                        <div class="min-w-0 flex-1">
                            <h3 class="break-words text-sm font-semibold leading-5 text-white">{{ $torrent->name }}</h3>
                            <p class="mt-1 text-xs text-slate-400">
                                {{ $torrent->category?->name ?? 'Uncategorized' }}
                                @if (($recentMetadata[(int) $torrent->id]['year'] ?? null) !== null)
                                    · {{ $recentMetadata[(int) $torrent->id]['year'] }}
                                @endif
                                · {{ \Illuminate\Support\Number::fileSize((int) $torrent->size_bytes) }}
                            </p>
                        </div>
                        <div class="flex shrink-0 flex-wrap items-center gap-x-3 gap-y-1 text-xs sm:justify-end">
                            <span class="text-emerald-300">{{ number_format($torrent->seeders) }} seed</span>
                            <span class="text-amber-300">{{ number_format($torrent->leechers) }} leech</span>
                            @if ((bool) $torrent->is_freeleech)
                                <span class="rounded-full border border-emerald-500/40 bg-emerald-500/10 px-2 py-0.5 font-semibold text-emerald-200">Freeleech</span>
                            @endif
                        </div>
                    </a>
                @empty
                    <div class="px-5 py-8 text-sm text-slate-400">No approved releases yet. New additions will appear here as they are published.</div>
                @endforelse
            </div>
        </section>
    @endif
</div>
@endsection
