<?php

namespace Leaf;

use League\OAuth2\Client\Provider\AbstractProvider;
use Exception;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Leaf\Auth\Config;
use Leaf\Auth\User;
use Leaf\Crash\Pages;
use Leaf\Helpers\Password;
use Leaf\Http\Session;
use League\OAuth2\Client\Provider\Google;
use PDO;
use Throwable;

/**
 * Leaf Simple Auth
 * -------------------------
 * Simple, lightweight authentication.
 *
 * @author Michael Darko
 * @since 1.5.0
 * @version 3.0.0
 */
class Auth
{
    /**
     * The currently authenticated user
     * @var ?User
     */
    protected $user = null;

    /**
     * Internal instance of Leaf DB
     * @var ?Db
     */
    protected $db = null;

    /**
     * All errors caught
     * @var array<string, string>
     */
    protected $errorsArray = [];

    /** @var array<string, AbstractProvider> Configured oauth clients */
    protected $oauthClients = [];

    public function __construct()
    {
        if (class_exists('Leaf\App')) {
            $this->middleware('auth.required', function () {
                response()->redirect(Config::get('redirect.login') ?? '/auth/login');
            });

            $this->middleware('auth.guest', function () {
                response()->redirect(Config::get('redirect.guest') ?? '/dashboard');
            });

            $this->middleware('is', function ($role) {
                static::denyAccess();
            });

            $this->middleware('isNot', function () {
                static::denyAccess();
            });

            $this->middleware('can', function () {
                static::denyAccess();
            });

            $this->middleware('cannot', function () {
                static::denyAccess();
            });

            $this->middleware('auth.verified', function () {
                response()->redirect('/auth/verify');
            });

            $this->middleware('auth.unverified', function () {
                response()->redirect('/dashboard');
            });
        }

        if (
            $this->env('GOOGLE_AUTH_CLIENT_ID')
            && $this->env('GOOGLE_AUTH_CLIENT_SECRET')
            && class_exists(Google::class)
        ) {
            $this->withGoogle(
                $this->env('GOOGLE_AUTH_CLIENT_ID'),
                $this->env('GOOGLE_AUTH_CLIENT_SECRET'),
                [
                    'name' => 'google',
                    'redirectUri' => $this->env(
                        'GOOGLE_AUTH_REDIRECT_URI',
                        $this->env('APP_URL') . '/auth/register/google'
                    ),
                ]
            );
        }
    }

    /**
     * Stop a request that failed a role or permission middleware.
     * Leaf 5 (leafs/exception ^5) renders its Pages error view; Leaf 4
     * has no Leaf\Crash\Pages, so fall back to a plain 403 response.
     * @return void
     */
    protected static function denyAccess()
    {
        if (class_exists(Pages::class)) {
            Pages::error(
                'Page not found',
                'The page you are looking for could not be found.',
                403
            );

            return;
        }

        response()->exit('The page you are looking for could not be found.', 403);
    }

    /**
     * Read an environment value, with or without leaf core around.
     * Reads live rather than through _env()'s per-process cache: these
     * reads happen once during setup (e.g. resolving the Google redirect
     * URI), so the uncached read costs nothing and stays honest when the
     * environment is set at runtime.
     * @param mixed $default
     * @return mixed
     */
    private function env(string $name, $default = false)
    {
        if (function_exists('_envUncached')) {
            return _envUncached($name, $default);
        }

        // Return the value if found, otherwise $default.
        return $_ENV[$name] ?? $default;
    }

    /**
     * Connect leaf auth to the database
     * @param array{
     *     host?: string,
     *     dbname?: string,
     *     username?: string,
     *     password?: string,
     *     dbtype?: string,
     *     pdoOptions?: mixed[],
     * } $dbConfig Configuration for leaf db connection
     * @return $this
     */
    public function connect($dbConfig = [])
    {
        $this->db = new Db();
        $this->db->connect($dbConfig);

        return $this;
    }

    /**
     * Connect to database using environment variables
     *
     * @param mixed[] $pdoOptions Options for PDO connection
     * @return $this
     */
    public function autoConnect(array $pdoOptions = [])
    {
        $this->db = new Db();
        $this->db->autoConnect($pdoOptions);

        return $this;
    }

    /**
     * Pass in db connection instance directly
     *
     * @param PDO $connection A connection instance of your db
     * @return $this
     */
    public function dbConnection(PDO $connection)
    {
        $this->db = new Db();
        $this->db->connection($connection);

        return $this;
    }

    /**
     * Register a Google OAuth client
     * ---
     * Register a Google OAuth client to use with Leaf Auth, should be a league/oauth2-client compatible client.
     * @param string $clientId
     * @param string $clientSecret
     * @param array{
     *     name?: string,
     *     redirectUri?: string,
     * } $options If `$options['redirectUri']` is not set, it will default to the value of `APP_URL` (as resolved by this class's environment helper) with `/auth/google/callback` appended; if `APP_URL` is unset or empty, the default will be `/auth/google/callback`.
     * @return static
     */
    public function withGoogle(
        string $clientId,
        string $clientSecret,
        array $options = []
    ) {
        $clientName = $options['name'] ?? 'google';

        unset($options['name']);

        if (!isset($options['redirectUri'])) {
            $options['redirectUri'] = $this->env('APP_URL') . '/auth/google/callback';
        }

        $this->withProvider($clientName, new Google(array_merge([
            'clientId' => $clientId,
            'clientSecret' => $clientSecret,
            'redirectUri' => $options['redirectUri'],
        ], $options)));

        return $this;
    }

    /**
     * Register a generic OAuth client
     * ---
     * Register a generic OAuth client to use with Leaf Auth, should be a league/oauth2-client compatible client.
     * @param string $clientName The name of the client to register
     * @param AbstractProvider $client An instance of a league/oauth2-client compatible client
     * @return static
     */
    public function withProvider(string $clientName, $client)
    {
        $this->oauthClients[$clientName] = $client;
        return $this;
    }

    /**
     * Return an oauth client
     * @param string $clientName The name of the client to return
     * @return AbstractProvider|null
     */
    public function client(string $clientName)
    {
        return $this->oauthClients[$clientName] ?? null;
    }

    /**
     * Get/Set Leaf Auth config
     *
     * @param string|array<string, mixed> $config The auth config key or array of config
     * @param mixed $value The value if $config is a string
     * @return mixed|void
     */
    public function config($config, $value = null)
    {
        if (is_string($config) && $value === null) {
            return Config::get($config);
        }

        Config::set(
            is_string($config)
            ? [$config => $value]
            : $config
        );
    }

    /**
     * Create roles and permissions
     *
     * @param array<string, string[]> $roles Array of roles and their permissions
     * @return Auth
     */
    public function createRoles(array $roles)
    {
        Config::set([
            'roles' => $roles,
        ]);

        return $this;
    }

    /**
     * Return all roles and their permissions
     *
     * @return array<string, string[]>
     */
    public function roles()
    {
        return Config::get('roles');
    }

    /**
     * Sign a user in
     * ---
     * Verify user credentials and sign them in with token or session
     *
     * @param array<string, mixed> $credentials User credentials
     * @return bool
     */
    public function login(array $credentials): bool
    {
        $this->errorsArray = [];

        $this->checkDbConnection();

        $table = Config::get('db.table');
        $passwordKey = Config::get('password.key');

        $userPassword = $credentials[$passwordKey] ?? null;

        if ($userPassword) {
            unset($credentials[$passwordKey]);
        }

        if (isset($credentials['email'])) {
            $credentials['email'] = strtolower($credentials['email']);
        }

        try {
            $user = $this->db->select($table)->where($credentials)->first();

            if (!$user) {
                $this->errorsArray['auth'] = Config::get('messages.loginParamsError');
                return false;
            }
        } catch (Throwable $th) {
            throw new Exception($th->getMessage());
        }

        if ($passwordKey !== false) {
            $passwordIsValid = (Config::get('password.verify') !== false && isset($user[$passwordKey]))
                ? ((is_callable(Config::get('password.verify')))
                    ? call_user_func(Config::get('password.verify'), $userPassword, $user[$passwordKey])
                    : Password::verify($userPassword, $user[$passwordKey]))
                : false;

            if (!$passwordIsValid) {
                $this->errorsArray['password'] = Config::get('messages.loginPasswordError');
                return false;
            }
        }

        $this->user = new User($user);

        return true;
    }

    /**
     * Register a new user
     * ---
     * Save a new user to the database
     *
     * @param array<string, mixed> $userData User data
     * @return bool
     */
    public function register(array $userData): bool
    {
        // each operation owns its error state: stale errors from a
        // previous call must never leak into this result
        $this->errorsArray = [];

        $this->checkDbConnection();

        $table = Config::get('db.table');
        $passwordKey = Config::get('password.key');
        $passwordEncode = Config::get('password.encode');

        if ($passwordEncode !== false && $passwordKey !== false) {
            $userData[$passwordKey] = (is_callable($passwordEncode))
                ? call_user_func($passwordEncode, $userData[$passwordKey])
                : Password::hash($userData[$passwordKey]);
        }

        if (Config::get('timestamps')) {
            $now = tick()->format(Config::get('timestamps.format'));
            $userData['created_at'] = $now;
            $userData['updated_at'] = $now;
        }

        if (isset($userData['email'])) {
            $userData['email'] = strtolower($userData['email']);
        }

        if (isset($userData[Config::get('id.key')])) {
            $userData[Config::get('id.key')] = is_callable($userData[Config::get('id.key')])
                ? call_user_func($userData[Config::get('id.key')])
                : $userData[Config::get('id.key')];
        }

        try {
            $query = $this->db->insert($table)->params($userData)->unique(Config::get('unique'))->execute();

            if (!$query) {
                $this->errorsArray = array_merge($this->errorsArray, $this->db->errors());
                return false;
            }
        } catch (Throwable $th) {
            throw new Exception($th->getMessage());
        }

        $user = $this->db->select($table)->where($userData)->first();

        if (!$user) {
            $this->errorsArray = array_merge($this->errorsArray, $this->db->errors());
            return false;
        }

        $this->user = new User($user);

        return true;
    }

    /**
     * Update user data
     * ---
     * Update user data in the database
     *
     * @param array<string, mixed> $userData User data
     * @return bool
     */
    public function update(array $userData): bool
    {
        // each operation owns its error state: stale errors from a
        // previous call must never leak into this result
        $this->errorsArray = [];

        $this->checkDbConnection();

        $user = $this->user();

        if (!$user) {
            return false;
        }

        $idKey = Config::get('id.key');
        $table = Config::get('db.table');

        if (Config::get('timestamps')) {
            $userData['updated_at'] = tick()->format(Config::get('timestamps.format'));
        }

        if (isset($userData['email'])) {
            $userData['email'] = strtolower($userData['email']);
        }

        if (count(Config::get('unique')) > 0) {
            foreach (Config::get('unique') as $unique) {
                if (!isset($userData[$unique])) {
                    continue;
                }

                $data = $this->db->select($table, Config::get('id.key'))->where($unique, $userData[$unique])->first();

                if ($data && $data[Config::get('id.key')] !== $this->id()) {
                    $this->errorsArray[$unique] = "$unique already exists";
                }
            }

            if (count($this->errorsArray) > 0) {
                return false;
            }
        }

        try {
            $query = $this->db->update($table)->params($userData)->where($idKey, $this->user->{$idKey})->execute();

            if (!$query) {
                $this->errorsArray = array_merge($this->errorsArray, $this->db->errors());
                return false;
            }
        } catch (Throwable $th) {
            throw new Exception($th->getMessage());
        }

        if (Config::get('session')) {
            session_regenerate_id();
        }

        foreach ($userData as $key => $value) {
            $this->user->{$key} = $value;
        }

        return true;
    }

    /**
     * Update user password
     * ---
     * Update user password in the database
     *
     * @param string $oldPassword Old password
     * @param string $newPassword New password
     * @return bool
     */
    public function updatePassword(string $oldPassword, string $newPassword): bool
    {
        $this->checkDbConnection();

        $user = $this->user();

        if (!$user) {
            return false;
        }

        $passwordKey = Config::get('password.key');

        if (Config::get('password.verify') !== false && isset($user->{$passwordKey})) {
            $passwordIsValid = (is_callable(Config::get('password.verify')))
                ? call_user_func(Config::get('password.verify'), $oldPassword, $user->{$passwordKey})
                : Password::verify($oldPassword, $user->{$passwordKey});

            if (!$passwordIsValid) {
                $this->errorsArray['password'] = Config::get('messages.loginPasswordError');
                return false;
            }
        }

        $newPassword = (Config::get('password.encode') !== false)
            ? ((is_callable(Config::get('password.encode')))
                ? call_user_func(Config::get('password.encode'), $newPassword)
                : Password::hash($newPassword))
            : $newPassword;

        try {
            $query = $this->db->update(Config::get('db.table'))
                ->params([$passwordKey => $newPassword])
                ->where(Config::get('id.key'), $this->id())
                ->execute();

            if (!$query) {
                $this->errorsArray = array_merge($this->errorsArray, $this->db->errors());
                return false;
            }
        } catch (Throwable $th) {
            throw new Exception($th->getMessage());
        }

        $this->user->{$passwordKey} = $newPassword;

        return true;
    }

    /**
     * Create a new user from OAuth
     *
     * @param array<string, mixed> $userData User data
     *
     * @return bool
     */
    public function fromOAuth(array $userData): bool
    {
        $initialPassword = Config::get('password.key');

        $this->checkDbConnection();
        $this->config('password.key', false);

        $user = $this->db->select(Config::get('db.table'))
            ->where([
                'email' => $userData['user']['email'] ?? null,
            ])
            ->first();

        Config::setUserCache('oauth-token', $userData['token']);

        if (!$user) {
            $success = $this->register($userData['user']);
            $this->config('password.key', $initialPassword);

            return $success;
        }

        $this->user = new User($user);
        $this->config('password.key', $initialPassword);

        return true;
    }

    /**
     * Find a user by id
     * ---
     * Select and return an existing user from db
     *
     * @param string|int $id The id of the user to grab
     * @return User|null
     */
    public function find($id)
    {
        $this->checkDbConnection();

        $userData = $this->db->select(Config::get('db.table'))->where(Config::get('id.key'), $id)->first();

        if (!$userData) {
            return null;
        }

        return (new User($userData, false))->setDb($this->db);
    }

    /**
     * Create a new user
     * ---
     * Create an account for another user
     *
     * @param array<string, mixed> $userData The user details to save
     * @return User|false|never
     * @throws Exception If database connection is not established
     */
    public function createUserFor($userData)
    {
        // each operation owns its error state: stale errors from a
        // previous call must never leak into this result
        $this->errorsArray = [];

        $this->checkDbConnection();

        $table = Config::get('db.table');
        $passwordKey = Config::get('password.key');
        $passwordEncode = Config::get('password.encode');

        if ($passwordEncode !== false && $passwordKey !== false) {
            $userData[$passwordKey] = (is_callable($passwordEncode))
                ? call_user_func($passwordEncode, $userData[$passwordKey])
                : Password::hash($userData[$passwordKey]);
        }

        if (Config::get('timestamps')) {
            $now = tick()->format(Config::get('timestamps.format'));
            $userData['created_at'] = $now;
            $userData['updated_at'] = $now;
        }

        if (isset($userData['email'])) {
            $userData['email'] = strtolower($userData['email']);
        }

        if (isset($userData[Config::get('id.key')])) {
            $userData[Config::get('id.key')] = is_callable($userData[Config::get('id.key')])
                ? call_user_func($userData[Config::get('id.key')])
                : $userData[Config::get('id.key')];
        }

        try {
            $query = $this->db->insert($table)->params($userData)->unique(Config::get('unique'))->execute();

            if (!$query) {
                $this->errorsArray = array_merge($this->errorsArray, $this->db->errors());
                return false;
            }
        } catch (Throwable $th) {
            throw new Exception($th->getMessage());
        }

        $user = $this->db->select($table)->where($userData)->first();

        if (!$user) {
            $this->errorsArray = array_merge($this->errorsArray, $this->db->errors());
            return false;
        }

        return (new User($user, false))->setDb($this->db);
    }

    /**
     * Get saved OAuth token
     * @return mixed
     */
    public function oauthToken()
    {
        return Config::getUserCache('oauth-token');
    }

    /**
     * Sign a user out
     * ---
     * Sign out the currently authenticated user
     *
     * @param string|mixed[]|callable|null $action Redirect to this url after logout
     * @return bool
     */
    public function logout($action = null): bool
    {
        if (Config::get('session')) {
            Session::unset('auth');
        }

        $this->user = null;

        if (is_callable($action)) {
            $action($this);
            return true;
        }

        if ($action && function_exists('response')) {
            response()->redirect($action);

            exit;
        }

        return true;
    }

    /**
     * Forget everything this object learned about the current request.
     *
     * In a worker (Eien, FrankenPHP worker mode) one auth() object serves every
     * request, so the resolved user must never carry over to the next visitor.
     * Leaf calls this before each request. Config, the database connection and
     * OAuth clients are kept.
     */
    public function resetRequestState(): void
    {
        $this->user = null;
        $this->errorsArray = [];

        Config::clearUserCache();
    }

    /**
     * Get the id of the currently authenticated user
     * @return string|int
     */
    public function id()
    {
        return Config::get('session')
            ? $this->getFromSession('auth.id')
            : ($this->user ? $this->user->id() : ($this->parseToken()['user.id'] ?? null));
    }

    /**
     * Get the currently authenticated user
     * @return User|null
     */
    public function user()
    {
        if (Config::get('session')) {
            $userId = $this->getFromSession('auth.id');

            if (!$userId) {
                return null;
            }
        }

        if ($this->user) {
            return $this->user->setDb($this->db);
        }

        $userId = $this->id();

        if (!$userId) {
            return null;
        }

        $this->checkDbConnection();

        $idKey = Config::get('id.key');
        $table = Config::get('db.table');

        try {
            $user = $this->db->select($table)->where($idKey, $userId)->first();

            if (!$user) {
                $this->errorsArray = $this->db->errors();
                return null;
            }
        } catch (Throwable $th) {
            throw new Exception($th->getMessage());
        }

        return $this->user = (new User(
            $user,
            true,
            false
        ))->setDb($this->db);
    }

    /**
     * Get data generated on user login
     * @return object|null
     */
    public function data()
    {
        $user = $this->user();

        if (!$user) {
            return null;
        }

        return $user->getAuthInfo();
    }

    /**
     * Get generated access tokens
     * @return array{
     *     access?: string,
     *     refresh?: string,
     * }|null
     */
    public function tokens()
    {
        $user = $this->user();

        if (!$user) {
            return null;
        }

        return $user->tokens();
    }

    /**
     * Register auth middleware for your Leaf apps
     * @param string $middleware The middleware to register
     * @param callable $callback The callback to run if middleware fails
     * @return void|never
     * @throws Exception If not used with leafs/leaf installed
     */
    public function middleware(string $middleware, callable $callback)
    {
        if (!class_exists(App::class)) {
            throw new Exception('This feature is only available for Leaf apps');
        }

        if ($middleware === 'auth.required') {
            app()->registerMiddleware('auth.required', function () use ($callback) {
                if (!$this->user()) {
                    $callback();
                    static::endRequest();
                }
            });

            return;
        }

        if ($middleware === 'auth.guest') {
            app()->registerMiddleware('auth.guest', function () use ($callback) {
                if ($this->user()) {
                    $callback();
                    static::endRequest();
                }

                auth()->clearErrors();
            });

            return;
        }

        if ($middleware === 'is') {
            app()->registerMiddleware('is', function ($role) use ($callback) {
                if (!$this->user() || $this->user()->isNot($role)) {
                    $callback($role);
                    static::endRequest();
                }
            });

            return;
        }

        if ($middleware === 'isNot') {
            app()->registerMiddleware('isNot', function ($role) use ($callback) {
                if (!$this->user() || $this->user()->is($role)) {
                    $callback($role);
                    static::endRequest();
                }
            });

            return;
        }

        if ($middleware === 'can') {
            app()->registerMiddleware('can', function ($role) use ($callback) {
                if (!$this->user() || $this->user()->cannot($role)) {
                    $callback($role);
                    static::endRequest();
                }
            });

            return;
        }

        if ($middleware === 'cannot') {
            app()->registerMiddleware('cannot', function ($role) use ($callback) {
                if (!$this->user() || $this->user()->can($role)) {
                    $callback($role);
                    static::endRequest();
                }
            });

            return;
        }

        if ($middleware === 'auth.verified') {
            app()->registerMiddleware('auth.verified', function () use ($callback) {
                if (!$this->user() || !$this->user()->isVerified()) {
                    $callback();
                    static::endRequest();
                }
            });

            return;
        }

        if ($middleware === 'auth.unverified') {
            app()->registerMiddleware('auth.unverified', function () use ($callback) {
                if (!$this->user() || $this->user()->isVerified()) {
                    $callback();
                    static::endRequest();
                }
            });

            return;
        }

        app()->registerMiddleware($middleware, $callback);
    }

    /**
     * Parse the current user's token
     * @return array<string, mixed>|null
     */
    public function parseToken()
    {
        $bearerToken = $this->getTokenFromRequest();

        if ($bearerToken === null) {
            return null;
        }

        try {
            $payload = (array) JWT::decode(
                $bearerToken,
                new Key(Config::tokenSecret(), 'HS256')
            );
        } catch (Throwable $th) {
            $this->errorsArray['token'] = $th->getMessage();
            return null;
        }

        // tokens issued before 5.2 carry no type, so they stay valid as access tokens
        if (($payload['token.type'] ?? 'access') !== 'access') {
            $this->errorsArray['token'] = 'Invalid token type';
            return null;
        }

        return $payload;
    }

    /**
     * Exchange a refresh token for a new token pair
     * ---
     * Read the new pair from `tokens()` or `data()`. The new refresh token keeps
     * the deadline of the one it replaces, unless `token.refresh.extend` is on.
     *
     * @param string|null $token The refresh token, defaults to the request's bearer token
     * @return bool
     */
    public function refresh(?string $token = null): bool
    {
        $this->errorsArray = [];

        if (Config::get('session')) {
            $this->errorsArray['token'] = 'Refresh tokens are not available with session auth';
            return false;
        }

        $token ??= $this->getTokenFromRequest();

        if ($token === null) {
            return false;
        }

        try {
            $payload = (array) JWT::decode($token, new Key(Config::tokenSecret(), 'HS256'));
        } catch (Throwable $th) {
            $this->errorsArray['token'] = $th->getMessage();
            return false;
        }

        if (($payload['token.type'] ?? null) !== 'refresh') {
            $this->errorsArray['token'] = 'Invalid token type';
            return false;
        }

        $user = $this->find($payload['user.id']);

        if (!$user) {
            $this->errorsArray['token'] = 'User not found';
            return false;
        }

        // when extending, the user mints a pair with full lifetimes, like a new login
        $this->user = Config::get('token.refresh.extend')
            ? $user
            : $user->renewTokens($payload['exp'] ?? null);

        return true;
    }

    /**
     * Verify a user's token
     * @param string $token The token to verify
     * @return User|null
     */
    public function verifyToken(string $token, ?string $purpose = null)
    {
        try {
            $decodedToken = (array) JWT::decode(
                $token,
                new Key(Config::tokenSecret() . '-verification', 'HS256')
            );

            if (!isset($decodedToken['user.email'])) {
                $this->errorsArray['token'] = 'Invalid token';
                return null;
            }

            $user = $this->find($decodedToken['user.id']);

            if (!$user) {
                $this->errorsArray['token'] = 'User not found';
                return null;
            }

            if ($user->email !== $decodedToken['user.email']) {
                $this->errorsArray['token'] = 'Invalid token';
                return null;
            }

            if ($purpose && (!isset($decodedToken['token.purpose']) || $decodedToken['token.purpose'] !== $purpose)) {
                $this->errorsArray['token'] = 'Invalid token';
                return null;
            }

            return $user;
        } catch (Throwable $th) {
            $this->errorsArray['token'] = $th->getMessage();
            return null;
        }
    }

    /**
     * Return the current db instance
     *
     * @return Db
     */
    public function db()
    {
        return $this->db;
    }

    /** @phpstan-assert Db $this->db */
    protected function checkDbConnection(): void
    {
        if (!$this->db && function_exists('db')) {
            if (db()->connection() instanceof PDO || db()->autoConnect()) {
                $this->db = db();
            }
        }

        if (!$this->db) {
            throw new Exception('You need to connect to your database first');
        }
    }

    /**
     * @param string|array<string, mixed> $value
     * @return ?mixed
     */
    protected function getFromSession($value)
    {
        if ($this->checkAndExpireSession()) {
            return null;
        }

        return Session::get($value);
    }

    /**
     * @return void|never
     * @throws Exception If sessions are not enabled
     */
    protected function sessionCheck()
    {
        if (!Config::get('session')) {
            throw new Exception('Turn on sessions to use this feature.');
        }
    }

    protected function checkAndExpireSession(): bool
    {
        $sessionTtl = Session::get('auth.ttl');

        if (!$sessionTtl) {
            return false;
        }

        $isSessionExpired = time() > $sessionTtl;

        if ($isSessionExpired) {
            Session::unset('auth');
        }

        return $isSessionExpired;
    }

    /** @return ?string */
    protected function getTokenFromRequest()
    {
        $headers = null;

        if (isset($_SERVER['Authorization'])) {
            $headers = trim($_SERVER['Authorization']);
        } elseif (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $headers = trim($_SERVER['HTTP_AUTHORIZATION']);
        } elseif (function_exists('apache_request_headers')) {
            $requestHeaders = apache_request_headers();
            // Server-side fix for bug in old Android versions (a nice side-effect of this fix means we don't care about capitalization for Authorization)
            $requestHeaders = array_combine(array_map('ucwords', array_keys($requestHeaders)), array_values($requestHeaders));

            if (isset($requestHeaders['Authorization'])) {
                $headers = trim($requestHeaders['Authorization']);
            }
        }

        if (!empty($headers)) {
            if (preg_match('/Bearer\s(\S+)/', $headers, $matches)) {
                return $matches[1];
            }
        }

        $this->errorsArray['token'] = 'Access token not found';

        return null;
    }

    /** @return ?mixed */
    protected function getTokenFromSession()
    {
        return Session::get('auth.token');
    }

    /**
     * Clear all errors caught
     * @return void
     */
    public function clearErrors()
    {
        $this->errorsArray = [];
    }

    /**
     * Return all errors caught
     * @return array<string, mixed>
     */
    public function errors(): array
    {
        return $this->errorsArray;
    }

    /**
     * Stop the request once a failed middleware's callback has responded.
     * A worker has to outlive the request, so it is ended there without exiting.
     *
     * @return never
     */
    protected static function endRequest()
    {
        if (method_exists('Leaf\Http\Halt', 'now')) {
            \Leaf\Http\Halt::now();
        }

        exit;
    }
}
