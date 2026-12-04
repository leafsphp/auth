<?php

use Leaf\Auth;

/*
|--------------------------------------------------------------------------
| Worker mode (Eien, FrankenPHP worker mode)
|--------------------------------------------------------------------------
|
| A worker boots the app once and reuses the same auth() object for every
| request it serves. Whatever that object remembers about one request must
| not be visible to the next.
|
*/

function workerTokens(): array
{
    createTableForUsers();

    $minter = authInstance();
    $tokens = [];

    foreach (['worker-a', 'worker-b'] as $username) {
        deleteUser($username);

        $minter->createUserFor([
            'username' => $username,
            'email' => "$username@example.com",
            'password' => 'secret1234',
        ]);

        $minter->login(['email' => "$username@example.com", 'password' => 'secret1234']);

        $tokens[$username] = $minter->data()->accessToken;
    }

    return $tokens;
}

function workerAuth(): Auth
{
    // same token secret as the minter: the secret is static config
    $auth = new Auth();
    $auth->dbConnection(dbInstance()->connection());

    return $auth;
}

beforeEach(function () {
    // other suites leave session mode on; these requests carry bearer tokens
    $this->sessionMode = Auth\Config::get('session');
    Auth\Config::set(['session' => false]);
});

afterEach(function () {
    Auth\Config::set(['session' => $this->sessionMode]);
    unset($_SERVER['HTTP_AUTHORIZATION']);
    deleteUser('worker-a');
    deleteUser('worker-b');
});

test('the next request on a worker sees its own user, not the previous one', function () {
    $tokens = workerTokens();
    $auth = workerAuth();

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tokens['worker-a'];
    expect($auth->user()->username)->toBe('worker-a');

    // what Leaf does before every request a worker serves
    $auth->resetRequestState();

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tokens['worker-b'];
    expect($auth->user()->username)->toBe('worker-b');
});

test('a request with no token sees no user after someone else was signed in', function () {
    $tokens = workerTokens();
    $auth = workerAuth();

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tokens['worker-a'];
    expect($auth->user()->username)->toBe('worker-a');

    $auth->resetRequestState();

    unset($_SERVER['HTTP_AUTHORIZATION']);
    expect($auth->user())->toBeNull();
    expect($auth->id())->toBeNull();
});

test('without the reset a reused auth object would return the previous user', function () {
    // pins why the reset exists: user() trusts its cached object
    $tokens = workerTokens();
    $auth = workerAuth();

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tokens['worker-a'];
    $auth->user();

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tokens['worker-b'];
    expect($auth->user()->username)->toBe('worker-a');
});

test('the reset clears errors and the in-memory user cache but keeps the connection', function () {
    $tokens = workerTokens();
    $auth = workerAuth();

    $auth->login(['email' => 'nobody@example.com', 'password' => 'wrong']);
    expect($auth->errors())->not->toBeEmpty();

    // token requests have no session, so the cache lives in memory only
    $session = $_SESSION ?? null;
    unset($_SESSION);

    Auth\Config::setUserCache('auth.roles', ['admin']);

    $auth->resetRequestState();

    expect($auth->errors())->toBeEmpty();
    expect(Auth\Config::getUserCache('auth.roles'))->toBeNull();

    if ($session !== null) {
        $_SESSION = $session;
    }

    // still able to reach the database
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tokens['worker-b'];
    expect($auth->user()->username)->toBe('worker-b');
});

/*
| A middleware that turns a visitor away ends the request. In a worker that has
| to happen without exit(), or every refused request would restart the worker.
| The installed HTTP module may predate Halt, so a stand-in fills the gap.
*/
if (!class_exists('Leaf\Http\Halt')) {
    eval('namespace Leaf\Http; class Halt extends \Error { public static function now(int $status = 0) { throw new static(); } }');
}

function refusedBy(string $middleware, array $arguments = []): array
{
    $responded = false;

    auth()->middleware($middleware, function () use (&$responded) {
        $responded = true;
    });

    $registered = (new ReflectionProperty(Leaf\Router::class, 'namedMiddleware'))->getValue()[$middleware];
    $halted = false;

    try {
        $registered(...$arguments);
    } catch (Leaf\Http\Halt $halt) {
        $halted = true;
    }

    return [$responded, $halted];
}

test('a middleware that turns a visitor away halts the request without exiting', function () {
    // what Leaf core sets while a worker is serving
    Leaf\Config::set('worker', true);

    unset($_SERVER['HTTP_AUTHORIZATION']);
    auth()->resetRequestState();

    expect(refusedBy('auth.required'))->toBe([true, true]);
    expect(refusedBy('auth.verified'))->toBe([true, true]);
    expect(refusedBy('is', [['admin']]))->toBe([true, true]);
    expect(refusedBy('can', [['edit posts']]))->toBe([true, true]);

    Leaf\Config::set('worker', null);
});

test('a middleware that lets the visitor through does not halt', function () {
    Leaf\Config::set('worker', true);

    unset($_SERVER['HTTP_AUTHORIZATION']);
    auth()->resetRequestState();

    // nobody is signed in, so the guest check passes
    expect(refusedBy('auth.guest'))->toBe([false, false]);

    Leaf\Config::set('worker', null);
});
