@extends('layouts.app')
@section('title', 'Forum — NEXTGN')
@section('content')
<div class="min-w-0 space-y-6 break-words">
    <header class="flex flex-wrap items-start justify-between gap-4 rounded-2xl border border-slate-800 bg-slate-900/70 p-5">
        <div><h1 class="text-3xl font-bold">Community forum</h1><p class="mt-2 text-sm text-slate-400">Discuss releases, requests and community life.</p></div>
        @can('create', \App\Models\Forum::class)
            <details class="w-full" @if ($errors->any() && old('access_form') === 'create') open @endif>
                <summary class="cursor-pointer font-semibold text-brand">Create forum</summary>
                <form method="POST" action="{{ route('forums.store') }}" class="mt-3 flex flex-wrap items-end gap-3">
                    @csrf
                    <label>Forum name
                        <input required name="name" minlength="2" maxlength="100" value="{{ old('name') }}" class="mt-1 block rounded-xl border border-slate-700 bg-slate-950 px-3 py-2">
                    </label>
                    @if (auth()->user()->isSysop())
                        @include('forum.access-fields', ['currentForum' => null])
                    @else
                        <p class="w-full text-sm text-slate-400">New forums use existing forum permissions without additional role limits. Only Sysop can change these limits.</p>
                    @endif
                    <button class="rounded-xl bg-brand px-4 py-2 font-semibold text-slate-950" type="submit">Create forum</button>
                </form>
            </details>
        @endcan
    </header>
    @if ($errors->any())
        <p role="alert" class="text-red-300">{{ $errors->first() }}</p>
    @endif
    @if ($forum && auth()->user()->isSysop())
        <details class="rounded-2xl border border-slate-800 bg-slate-900 p-5" @if ($errors->any() && old('access_form') === 'edit') open @endif>
            <summary class="cursor-pointer font-semibold text-brand">Edit access for {{ $forum->name }}</summary>
            <form method="POST" action="{{ route('forums.access.update', $forum) }}" class="mt-4 space-y-4">
                @csrf
                @method('PATCH')
                @include('forum.access-fields', ['currentForum' => $forum])
                <button class="rounded-xl bg-brand px-4 py-2 font-semibold text-slate-950">Save access</button>
            </form>
        </details>
    @endif
    <nav aria-label="Forums" class="flex flex-wrap gap-3 text-sm">
        <a href="{{ route('topics.index') }}" @if (!$forum) aria-current="page" @endif class="rounded-xl bg-slate-800 px-4 py-2 text-brand">All topics</a>
        @foreach ($forums as $section)
            <a href="{{ route('forums.show', $section) }}" @if ($forum?->is($section)) aria-current="page" @endif class="rounded-xl bg-slate-800 px-4 py-2 text-brand">{{ $section->name }}</a>
        @endforeach
    </nav>
    @if (!auth()->user()->hasVerifiedEmail())
        <form method="POST" action="{{ route('verification.send') }}" class="rounded-xl bg-slate-900 p-4">
            @csrf
            Verify your email to start a topic.
            <button type="submit" class="text-brand underline">Send verification link</button>
        </form>
    @elseif ($forum)
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-xl font-semibold">{{ $forum->name }}</h2>
            @can("startThread", $forum)
            <a href="{{ route('forums.topics.create', $forum) }}" class="rounded-xl bg-brand px-4 py-2 font-semibold text-slate-950">Start a topic</a>
            @endcan
        </div>
    @else
        <p class="text-sm text-slate-300">Choose a forum above to start a topic.</p>
    @endif
    <section class="space-y-4" aria-label="Forum topics">
        @forelse ($topics as $topic)
            <article class="min-w-0 rounded-2xl border border-slate-800 bg-slate-900/70 p-5">
                <div class="mb-2 flex flex-wrap gap-2 text-xs text-brand">@if ($topic->forum_id && !$forum)<a href="{{ route('forums.show', $topic->forum_id) }}">{{ $forums->get($topic->forum_id)?->name }}</a>@endif @if ($topic->is_pinned)<span>Pinned</span>@endif @if ($topic->is_locked)<span>Locked</span>@endif</div>
                <h2 class="text-xl font-semibold"><a href="{{ route('topics.show', ['topic' => $topic->slug]) }}" class="hover:text-brand">{{ $topic->title }}</a></h2>
                <p class="mt-3 text-sm text-slate-400">By @if ($topic->author)<a href="{{ route('users.show', $topic->author->publicProfileRouteKey()) }}" class="text-slate-200">{{ $topic->author->name }}</a>@else Former member @endif · {{ max(0, $topic->posts_count - 1) }} replies · {{ $topic->created_at?->toFormattedDateString() }}</p>
                @if ($topic->latestPost)<p class="mt-2 text-xs text-slate-400">Latest post by {{ $topic->latestPost->author?->name ?? 'Former member' }} · {{ $topic->latestPost->created_at?->toDayDateTimeString() }}</p>@endif
            </article>
        @empty
            <div class="rounded-2xl border border-dashed border-slate-700 p-8 text-center"><h2 class="text-xl font-semibold">No topics yet</h2><p class="mt-2 text-sm text-slate-400">New discussions will appear here.</p></div>
        @endforelse
    </section>
    {{ $topics->links() }}
</div>
@endsection
