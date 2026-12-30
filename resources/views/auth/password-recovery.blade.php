<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Password recovery | NEXTGN</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-slate-950 text-slate-100">
<main class="mx-auto max-w-md space-y-5 px-6 py-20">
    <h1 class="text-2xl font-semibold">{{ $token ? 'Choose a new password' : 'Reset your password' }}</h1>
    @if (session('status')) <p role="status">{{ session('status') }}</p> @endif
    @if ($errors->any()) <p role="alert">{{ $errors->first() }}</p> @endif
    <form class="space-y-4" method="POST" action="{{ route($token ? 'password.update' : 'password.email') }}">
        @csrf
        <label class="block">Email address
            <input type="email" name="email" autocomplete="email" class="block w-full rounded bg-slate-800 p-3" required>
        </label>
        @if ($token)
            <input type="hidden" name="token" value="{{ $token }}">
            @foreach (['password' => 'New password', 'password_confirmation' => 'Confirm password'] as $name => $label)
                <label class="block">{{ $label }}
                    <input type="password" name="{{ $name }}" autocomplete="new-password" class="block w-full rounded bg-slate-800 p-3" required>
                </label>
            @endforeach
        @endif
        <button type="submit" class="rounded bg-indigo-600 px-4 py-3">{{ $token ? 'Update password' : 'Send reset link' }}</button>
    </form>
    <a class="block underline" href="{{ route('login') }}">Return to sign in</a>
</main>
</body>
</html>
