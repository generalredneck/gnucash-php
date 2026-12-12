<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Set a password · gnucash-php</title>
    <link rel="stylesheet" href="{{ asset('css/ledger.css') }}">
</head>
<body class="auth-page">
<main class="auth-card">
    <h1>gnucash-php</h1>
    <div class="banner err" role="alert">No password is set, so the book is locked.</div>
    <p>On the machine that runs this app, set one:</p>
    <pre class="auth-cmd">docker compose run --rm app php artisan gnucash:set-password</pre>
    <p class="muted small">Then reload this page. Nothing else needs restarting.</p>
</main>
</body>
</html>
