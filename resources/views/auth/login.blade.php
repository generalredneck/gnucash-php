<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Log in · gnucash-php</title>
    <link rel="stylesheet" href="{{ asset('css/ledger.css') }}">
</head>
<body class="auth-page">
<main class="auth-card">
    <h1>gnucash-php</h1>
    @if (session('status'))<div class="banner ok">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="banner err" role="alert">{{ $errors->first() }}</div>@endif
    <form method="post" action="{{ route('login.attempt') }}">
        @csrf
        <label for="password">Password</label>
        <input id="password" name="password" type="password" autocomplete="current-password" autofocus required maxlength="200">
        <button type="submit" class="primary">Log in</button>
    </form>
</main>
</body>
</html>
