<?php

use App\Gnucash\Auth\Gatekeeper;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

const AUTH_PW = 'correct horse battery staple';

beforeEach(fn () => useBook(fixturePath()));

function authOn(?string $password = AUTH_PW): void
{
    config(['gnucash.auth.enabled' => true, 'gnucash.auth.password_hash' => $password === null ? null : Hash::driver('bcrypt')->make($password)]);
}

/** a POST (or other) request that passes the CSRF check, so what is tested is the login and not the token */
function authPost($t, string $method, string $uri, array $data = [])
{
    return $t->withSession(['_token' => 't'])->call($method, $uri, $data + ['_token' => 't'], [], [], ['HTTP_ACCEPT' => 'text/html']);
}

function authLogin($t, string $password = AUTH_PW)
{
    return $t->withSession(['_token' => 't'])->post('/login', ['password' => $password, '_token' => 't']);
}

function authPages(): array
{
    $guid = accountGuid('Assets:Current Assets:Checking');

    return ['/', '/accounts/manage', "/accounts/{$guid}", "/accounts/{$guid}/reconcile", '/receipts?f=x.pdf', '/health', '/reports/trial-balance',
        '/reports/income-statement', '/reports/balance-sheet', '/import', '/import/'.str_repeat('a', 32)];
}

// --- the switch -------------------------------------------------------------------------------------------------------

it('leaves the app open when login is turned off (the setting the rest of the suite runs under)', function () {
    config(['gnucash.auth.enabled' => false]);
    $this->get('/')->assertOk()->assertDontSee('Log out');
    $this->get('/login')->assertRedirect('/');
});

it('is on by default: nobody has to remember to enable it', function () {
    expect(config('gnucash.auth.enabled'))->toBeFalse();            // phpunit.xml turns it off for the suite...
    $src = file_get_contents(base_path('config/gnucash.php'));
    expect($src)->toContain("env('GNUCASH_AUTH', true)");           // ...and the shipped default is on
});

// --- fail closed --------------------------------------------------------------------------------------------------------

it('locks everything while no password is set, and says how to set one', function (?string $hash) {
    config(['gnucash.auth.enabled' => true, 'gnucash.auth.password_hash' => $hash]);
    foreach (authPages() as $url) {
        $this->get($url)->assertStatus(503)->assertSee('gnucash:set-password')->assertDontSee('Assets')->assertDontSee('Checking');
    }
    $this->get('/login')->assertSee('gnucash:set-password');
    authLogin($this)->assertRedirect('/login');                    // the login form cannot be used to get in
})->with(['unset' => [null], 'empty' => [''], 'plain text, not a hash' => ['hunter2'], 'truncated hash' => ['$2y$12$abc']]);

it('does not accept a hash from another algorithm', function () {
    config(['gnucash.auth.enabled' => true, 'gnucash.auth.password_hash' => password_hash(AUTH_PW, PASSWORD_ARGON2ID)]);
    expect(app(Gatekeeper::class)->configured())->toBeFalse();
    $this->get('/')->assertStatus(503);
});

// --- logged out ------------------------------------------------------------------------------------------------------------

it('sends every page to the login, shows no account data, and remembers where you were going', function () {
    authOn();
    foreach (authPages() as $url) {
        $this->get($url)->assertRedirect('/login');
    }
    $guid = accountGuid('Assets:Current Assets:Checking');
    $this->get("/accounts/{$guid}?page=3")->assertRedirect('/login');
    expect(session('url.intended'))->toBe("/accounts/{$guid}?page=3");
});

it('shows a login page with nothing from the book on it', function () {
    authOn();
    $this->get('/login')->assertOk()->assertSee('Password')->assertDontSee('Assets')->assertDontSee('Checking')->assertDontSee('Log out')
        ->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Referrer-Policy', 'same-origin');
});

it('refuses every write when logged out, and changes nothing', function () {
    $path = writableBook();
    authOn();
    $digest = bookDigest($path);
    $tx = str_repeat('a', 32);
    foreach ([['POST', "/transactions/{$tx}/receipt"], ['DELETE', "/transactions/{$tx}/receipt"], ['POST', '/import/file'], ['POST', '/import/presets'],
        ['POST', '/import/presets/delete'], ['POST', '/logout']] as [$method, $url]) {
        authPost($this, $method, $url)->assertRedirect('/login');
    }
    expect(bookDigest($path))->toBe($digest);
});

it('refuses a Livewire call from a logged-out browser with the page-expired status, not data', function () {
    authOn();
    $uri = collect(app('router')->getRoutes()->getRoutes())->first(fn ($r) => str_ends_with((string) $r->getName(), 'livewire.update'))->uri();
    $r = $this->withSession(['_token' => 't'])->postJson('/'.$uri, ['components' => []], ['X-Livewire' => 'true', 'X-CSRF-TOKEN' => 't']);
    $r->assertStatus(419)->assertSee('login has expired')->assertDontSee('Assets');
});

it('does not serve a receipt file to a logged-out browser', function () {
    authOn();
    $this->get('/receipts?f=anything.pdf')->assertRedirect('/login');
});

it('keeps the login and logout forms behind the CSRF check (Laravel skips the check itself while testing)', function () {
    foreach (['login.attempt', 'logout'] as $name) {
        $route = app('router')->getRoutes()->getByName($name);
        expect(app('router')->gatherRouteMiddleware($route))->toContain(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
    }
});

// --- logging in -------------------------------------------------------------------------------------------------------------

it('logs in with the right password and lands on the overview', function () {
    authOn();
    authLogin($this)->assertRedirect('/');
    $this->get('/')->assertOk()->assertSee('Log out')->assertHeader('Cache-Control', 'no-store, private');
    $this->get('/login')->assertRedirect('/');                     // already in
});

it('replaces the session id on login, so a session id planted beforehand is useless', function () {
    authOn();
    $store = app('session')->driver();
    $store->start();
    $store->put('planted', 'by an attacker who knew the old id');
    $before = $store->getId();
    app(Gatekeeper::class)->logIn($store);
    expect($store->getId())->not->toBe($before)->and(app(Gatekeeper::class)->isLoggedIn($store))->toBeTrue();
});

it('forgets the session on logout, so the old id and its data are dead', function () {
    authOn();
    $store = app('session')->driver();
    $store->start();
    app(Gatekeeper::class)->logIn($store);
    $id = $store->getId();
    app(Gatekeeper::class)->logOut($store);
    expect($store->getId())->not->toBe($id)->and(app(Gatekeeper::class)->isLoggedIn($store))->toBeFalse()->and($store->get('gnucash_auth'))->toBeNull();
});

it('goes back to the page you asked for, and only to a page on this site', function () {
    authOn();
    $guid = accountGuid('Assets:Current Assets:Checking');
    $this->withSession(['_token' => 't', 'url.intended' => "/accounts/{$guid}?page=2"])->post('/login', ['password' => AUTH_PW, '_token' => 't'])->assertRedirect("/accounts/{$guid}?page=2");
});

it('only ever redirects to a path on this site', function (mixed $in, string $out) {
    expect(Gatekeeper::safeIntended($in))->toBe($out);
})->with([
    'plain path' => ['/accounts/abc?x=1', '/accounts/abc?x=1'],
    'protocol-relative' => ['//evil.example/x', '/'],
    'backslash trick' => ['/\\evil.example', '/'],
    'absolute url' => ['https://evil.example/', '/'],
    'javascript' => ['javascript:alert(1)', '/'],
    'no leading slash' => ['evil.example', '/'],
    'control character' => ["/a\r\nSet-Cookie: x=1", '/'],
    'the login page itself' => ['/login', '/'],
    'logout' => ['/logout', '/'],
    'logout with query' => ['/logout?x', '/'],
    'not a string' => [['/x'], '/'],
    'null' => [null, '/'],
]);

it('rejects a wrong password without saying more, and stays logged out', function () {
    authOn();
    authLogin($this, 'not it')->assertRedirect()->assertSessionHasErrors(['password' => 'That password is not right.']);
    $this->get('/')->assertRedirect('/login');
});

it('survives odd password values', function (mixed $value) {
    authOn();
    $this->withSession(['_token' => 't'])->post('/login', ['password' => $value, '_token' => 't'])->assertSessionHasErrors('password');
    $this->get('/')->assertRedirect('/login');
})->with(['missing' => [null], 'array' => [['a' => 'b']], 'empty' => [''], 'huge' => [str_repeat('x', 200000)], 'longer than bcrypt reads' => [str_repeat('x', 73)]]);

it('does not let a long password match on its first 72 bytes', function () {
    $long = str_repeat('a', 72);
    authOn($long);
    expect(app(Gatekeeper::class)->check($long.'extra'))->toBeFalse()->and(app(Gatekeeper::class)->check($long))->toBeTrue();
});

it('slows down repeated wrong guesses, and a right one clears the count', function () {
    authOn();
    RateLimiter::clear('login:127.0.0.1');
    for ($i = 0; $i < 5; $i++) {
        authLogin($this, 'wrong'.$i)->assertSessionHasErrors(['password' => 'That password is not right.']);
    }
    authLogin($this, AUTH_PW)->assertSessionHasErrors('password');                      // locked out, even with the right password
    expect(session('errors')->first('password'))->toStartWith('Too many attempts');
    $this->get('/')->assertRedirect('/login');
    RateLimiter::clear('login:127.0.0.1');
    authLogin($this)->assertRedirect('/');
});

// --- being logged in -------------------------------------------------------------------------------------------------------

it('lets a logged-in browser use every page', function () {
    authOn();
    authLogin($this);
    foreach (array_slice(authPages(), 0, 10) as $url) {
        expect($this->get($url)->status())->toBeIn([200, 404]);        // 404: the receipt it was not given, never a redirect or 503
    }
    $this->get('/')->assertOk()->assertSee('Assets');
});

it('logs out, and the old page needs the login again', function () {
    authOn();
    authLogin($this);
    $this->get('/')->assertOk();
    authPost($this, 'POST', '/logout')->assertRedirect('/login');
    $this->get('/login')->assertOk()->assertSee('You are logged out');
    $this->get('/')->assertRedirect('/login');
});

it('has no logout by GET, so a link or image cannot log you out', function () {
    authOn();
    authLogin($this);
    $this->get('/logout')->assertStatus(405);
    $this->get('/')->assertOk();
});

it('logs everyone out when the password changes', function () {
    authOn();
    authLogin($this);
    $this->get('/')->assertOk();
    authOn('a brand new passphrase');
    $this->get('/')->assertRedirect('/login');
});

it('does not accept a session marker made for another password or forged by hand', function (mixed $marker) {
    authOn();
    $this->withSession(['gnucash_auth' => $marker])->get('/')->assertRedirect('/login');
})->with([
    'wrong marker' => [['m' => 'forged', 'at' => time()]],
    'no marker' => [['at' => time()]],
    'no time' => [['m' => 'x']],
    'string' => ['yes'],
]);

it('expires a login after the maximum age, and rejects a time from the future', function () {
    authOn();
    config(['gnucash.auth.max_age_minutes' => 60]);
    authLogin($this);
    $this->get('/')->assertOk();
    $marker = session('gnucash_auth');
    $this->withSession(['gnucash_auth' => ['m' => $marker['m'], 'at' => time() - 61 * 60]])->get('/')->assertRedirect('/login');
    $this->withSession(['gnucash_auth' => ['m' => $marker['m'], 'at' => time() - 59 * 60]])->get('/')->assertOk();
    $this->withSession(['gnucash_auth' => ['m' => $marker['m'], 'at' => time() + 3600]])->get('/')->assertRedirect('/login');
});

it('hides the logout button when login is off', function () {
    config(['gnucash.auth.enabled' => false]);
    $this->get('/')->assertDontSee('Log out');
});

// --- the password command ----------------------------------------------------------------------------------------------------

function authEnvFile(string $content): string
{
    $f = tempnam(sys_get_temp_dir(), 'env');
    file_put_contents($f, $content);

    return $f;
}

it('sets the password in the env file as a single-quoted bcrypt hash that reads back and verifies', function () {
    $f = authEnvFile("APP_NAME=x\nGNUCASH_PASSWORD_HASH='old'\nAPP_DEBUG=false\n");
    $this->artisan('gnucash:set-password', ['--env-file' => $f])->expectsQuestion('New password', AUTH_PW)->expectsQuestion('Type it again', AUTH_PW)->assertSuccessful();
    $text = file_get_contents($f);
    $parsed = Dotenv\Dotenv::parse($text);
    // Single-quoted: `docker compose` also reads .env and would try to expand the $ signs in an unquoted hash.
    expect($text)->toContain("GNUCASH_PASSWORD_HASH='\$2y\$")->and($text)->toMatch("/GNUCASH_PASSWORD_HASH='[^']+'\n/");
    expect(substr_count($text, 'GNUCASH_PASSWORD_HASH='))->toBe(1)->and($parsed['APP_NAME'])->toBe('x')->and($parsed['APP_DEBUG'])->toBe('false')
        ->and(password_verify(AUTH_PW, $parsed['GNUCASH_PASSWORD_HASH']))->toBeTrue()->and(password_get_info($parsed['GNUCASH_PASSWORD_HASH'])['algoName'])->toBe('bcrypt');
    unlink($f);
});

it('adds the line when the env file has none, without disturbing the rest', function () {
    $f = authEnvFile("APP_NAME=x\n\nFOO=bar\n");
    $this->artisan('gnucash:set-password', ['--env-file' => $f])->expectsQuestion('New password', AUTH_PW)->expectsQuestion('Type it again', AUTH_PW)->assertSuccessful();
    $parsed = Dotenv\Dotenv::parse(file_get_contents($f));
    expect($parsed['FOO'])->toBe('bar')->and(password_verify(AUTH_PW, $parsed['GNUCASH_PASSWORD_HASH']))->toBeTrue();
    unlink($f);
});

it('refuses a weak or mismatched password and leaves the file alone', function (string $first, string $second) {
    $f = authEnvFile("APP_NAME=x\n");
    $this->artisan('gnucash:set-password', ['--env-file' => $f])->expectsQuestion('New password', $first)
        ->when($first === $second && Gatekeeper::weakness($first) === null, fn ($c) => $c->expectsQuestion('Type it again', $second))
        ->when($first !== $second && Gatekeeper::weakness($first) === null, fn ($c) => $c->expectsQuestion('Type it again', $second))
        ->assertFailed();
    expect(file_get_contents($f))->toBe("APP_NAME=x\n");
    unlink($f);
})->with([
    'too short' => ['short', 'short'],
    'spaces at the ends' => [' padded passphrase ', ' padded passphrase '],
    'longer than bcrypt reads' => [str_repeat('x', 73), str_repeat('x', 73)],
    'differ' => ['correct horse battery', 'correct horse batterY'],
]);

it('can print the hash instead of writing it', function () {
    $f = authEnvFile("APP_NAME=x\n");
    $this->artisan('gnucash:set-password', ['--print' => true, '--env-file' => $f])->expectsQuestion('New password', AUTH_PW)->expectsQuestion('Type it again', AUTH_PW)
        ->expectsOutputToContain("GNUCASH_PASSWORD_HASH='$2y$")->assertSuccessful();
    expect(file_get_contents($f))->toBe("APP_NAME=x\n");
    unlink($f);
});

it('says so when it cannot write the env file', function () {
    $this->artisan('gnucash:set-password', ['--env-file' => '/nonexistent/.env'])->expectsQuestion('New password', AUTH_PW)->expectsQuestion('Type it again', AUTH_PW)->assertFailed();
});

it('judges passwords the same way everywhere', function (string $pw, bool $ok) {
    expect(Gatekeeper::weakness($pw) === null)->toBe($ok);
})->with([['twelve chars!', true], ['eleven char', false], ['', false], ['ünïcödé pässphräse', true], [' leading space ok?', false], [str_repeat('é', 37), false]]);
