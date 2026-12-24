<?php

use Firebase\JWT\JWT;
use Leaf\Auth\Config;
use Leaf\Auth\User;

function refreshTestLogin(): \Leaf\Auth
{
    $auth = authInstance();
    $auth->createUserFor([
        'username' => 'refresh-user',
        'email' => 'refresh-user@example.com',
        'password' => 'secret1234',
    ]);
    $auth->login(['email' => 'refresh-user@example.com', 'password' => 'secret1234']);

    return $auth;
}

/** A new request: same config and secret, no user resolved yet */
function refreshTestRequest(?string $bearer = null): \Leaf\Auth
{
    unset($_SERVER['HTTP_AUTHORIZATION']);

    if ($bearer) {
        $_SERVER['HTTP_AUTHORIZATION'] = "Bearer $bearer";
    }

    $auth = new \Leaf\Auth();
    $auth->dbConnection(dbInstance()->connection());

    return $auth;
}

function refreshTestPayload(string $token): array
{
    return json_decode(JWT::urlsafeB64Decode(explode('.', $token)[1]), true);
}

beforeEach(function () {
    Config::set(['session' => false, 'token.lifetime' => 3600, 'token.refresh.lifetime' => null]);
});

afterEach(function () {
    JWT::$timestamp = null;
    unset($_SERVER['HTTP_AUTHORIZATION']);
    deleteUser('refresh-user');
    Config::set([
        'session' => false,
        'session.lifetime' => 60 * 60 * 24,
        'token.lifetime' => 60 * 60 * 24 * 365,
        'token.refresh.lifetime' => null,
        'token.refresh.extend' => false,
        'token.secret' => null,
    ]);
});

test('a refresh token is not accepted as an access token', function () {
    $tokens = refreshTestLogin()->tokens();

    $auth = refreshTestRequest($tokens['refresh']);

    expect($auth->parseToken())->toBeNull()
        ->and($auth->errors()['token'])->toBe('Invalid token type')
        ->and($auth->user())->toBeNull()
        ->and(refreshTestRequest($tokens['access'])->user())->not->toBeNull();
});

test('refresh() swaps a refresh token for a working pair', function (bool $asBearer) {
    $tokens = refreshTestLogin()->tokens();

    // the access token is dead by now, the refresh token is not
    JWT::$timestamp = time() + 3700;
    expect(refreshTestRequest($tokens['access'])->user())->toBeNull();

    $auth = refreshTestRequest($asBearer ? $tokens['refresh'] : null);

    expect($auth->refresh($asBearer ? null : $tokens['refresh']))->toBeTrue()
        ->and($auth->errors())->toBeEmpty()
        ->and($auth->data()->accessToken)->toBe($auth->tokens()['access']);

    JWT::$timestamp = null;
    $new = $auth->tokens();

    expect(refreshTestRequest($new['access'])->user())->not->toBeNull()
        ->and(refreshTestRequest()->refresh($new['refresh']))->toBeTrue();
})->with(['bearer' => true, 'argument' => false]);

test('refreshing never extends the original deadline', function () {
    $user = new User(['id' => 1, 'email' => 'deadline@example.com'], false);
    Config::set(['token.secret' => str_repeat('k', 64)]);

    $deadline = time() + 60; // sooner than the 1 hour access lifetime
    $tokens = $user->renewTokens($deadline)->tokens();

    expect(refreshTestPayload($tokens['refresh'])['exp'])->toBe($deadline)
        ->and(refreshTestPayload($tokens['access'])['exp'])->toBe($deadline);

    $refresh = refreshTestLogin()->tokens()['refresh'];
    $auth = refreshTestRequest();
    $auth->refresh($refresh);

    expect(refreshTestPayload($auth->tokens()['refresh'])['exp'])->toBe(refreshTestPayload($refresh)['exp']);
});

test('refresh() rejects anything but a live refresh token', function () {
    $auth = refreshTestLogin();
    $tokens = $auth->tokens();
    $payload = refreshTestPayload($tokens['refresh']);
    unset($payload['token.type']);
    $untyped = JWT::encode($payload, Config::tokenSecret(), 'HS256');

    foreach ([$tokens['access'], $untyped, 'garbage', null] as $token) {
        $request = refreshTestRequest();

        expect($request->refresh($token))->toBeFalse()
            ->and($request->errors())->toHaveKey('token');
    }

    JWT::$timestamp = $payload['exp'] + 1;
    expect(refreshTestRequest()->refresh($tokens['refresh']))->toBeFalse();
    JWT::$timestamp = null;

    // tokens issued before types existed still log in until they expire
    expect(refreshTestRequest($untyped)->user())->not->toBeNull();

    deleteUser('refresh-user');
    expect(refreshTestRequest()->refresh($tokens['refresh']))->toBeFalse();
});

test('refresh() is refused with session auth', function () {
    $refresh = refreshTestLogin()->tokens()['refresh'];
    Config::set(['session' => true]);

    expect(refreshTestRequest()->refresh($refresh))->toBeFalse();
});

test('the refresh lifetime is configurable', function () {
    Config::set(['token.refresh.lifetime' => 60 * 60 * 24 * 30]);

    $payload = refreshTestPayload(refreshTestLogin()->tokens()['refresh']);

    expect($payload['exp'] - $payload['iat'])->toBe(60 * 60 * 24 * 30);
});

test('token.refresh.extend restarts the clock on every refresh', function (?int $refreshLifetime, int $expected) {
    Config::set(['token.refresh.lifetime' => $refreshLifetime]);

    $auth = refreshTestLogin();
    $deadline = time() + 60;
    $refresh = $auth->user()->renewTokens($deadline)->tokens()['refresh'];

    $fixed = refreshTestRequest();
    expect($fixed->refresh($refresh))->toBeTrue()
        ->and(refreshTestPayload($fixed->tokens()['refresh'])['exp'])->toBe($deadline);

    Config::set(['token.refresh.extend' => true]);

    $extended = refreshTestRequest();
    expect($extended->refresh($refresh))->toBeTrue();

    $access = refreshTestPayload($extended->tokens()['access']);
    $new = refreshTestPayload($extended->tokens()['refresh']);

    expect($access['exp'] - $access['iat'])->toBe(3600)
        ->and($new['exp'] - $new['iat'])->toBe($expected)
        ->and($new['token.type'])->toBe('refresh')
        ->and(refreshTestRequest()->refresh($extended->tokens()['access']))->toBeFalse();

    // an expired refresh token is still refused
    JWT::$timestamp = $deadline + 1;
    expect(refreshTestRequest()->refresh($refresh))->toBeFalse();
})->with([
    'default lifetime' => [null, 3600 + 259200],
    'custom lifetime' => [60 * 60 * 24 * 30, 60 * 60 * 24 * 30],
]);
