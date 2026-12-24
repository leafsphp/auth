<?php

namespace Leaf\Auth;

use Exception;
use Throwable;
use ReturnTypeWillChange;
use Leaf\Db;
use Firebase\JWT\JWT;
use Leaf\Helpers\Password;
use Leaf\Http\Session;

/**
 * Auth User
 * ----
 * Class representing a user
 *
 * @since 3.0.0
 * @version 1.0.0
 * @property mixed $email
 */
class User
{
    use UsesRoles;
    use UsesSubscriptions;

    /**
     * Internal instance of Leaf database
     * @var Db
     */
    protected $db;

    /**
     * Internal instance of Leaf session
     * @var Session
     */
    protected $session;

    /** @var array<string, mixed> User Information */
    protected array $data = [];

    /**
     * @var array{
     *     access?: string,
     *     refresh?: string,
     * } User Tokens
     */
    protected array $tokens = [];

    /**
     * Expiry timestamp used when tokens are lazily minted, null for never
     * @var int|null
     */
    protected $tokenLifetime;

    /**
     * All errors caught
     * @var array{
     *   password?: string,
     * } | array<string, string>
     */
    protected $errorsArray = [];

    /**
     * @param array<string, mixed> $data
     * @param bool $session
     * @param bool $regenerate
     */
    public function __construct($data, $session = true, $regenerate = true)
    {
        $this->data = $data;

        $tokenLifetime = Config::get('token.lifetime');

        if (Config::get('session') && $session) {
            $sessionLifetime = $tokenLifetime = Config::get('session.lifetime');

            // Session::start() applies the `session.cookie` config, so every
            // session gets the same cookie no matter which code starts it
            Session::start();

            if ($regenerate) {
                session_regenerate_id();
            }

            if (!Session::has('auth.startedAt')) {
                Session::set('auth.startedAt', time());
            }

            Session::set('auth.lastActivity', time());
            Session::set('auth.id', $this->id());
            Session::set('auth.user', $this->get());

            if ($sessionLifetime !== 0 && $sessionLifetime !== null) {
                if (!is_int($sessionLifetime)) {
                    $sessionLifetime = strtotime($sessionLifetime);

                    if (!$sessionLifetime) {
                        throw new Exception('Invalid session lifetime');
                    }
                } else {
                    $sessionLifetime = time() + $sessionLifetime;
                }

                Session::set('auth.ttl', $sessionLifetime);
            }
        }

        $this->tokenLifetime = $this->expiryFromLifetime($tokenLifetime);

        if (function_exists('crash')) {
            crash()->context(['user' => array_filter([
                'id' => $this->id(),
                'email' => $data['email'] ?? null,
            ])]);
        }

        if ($data[Config::get('roles.key')] ?? null) {
            $this->setRolesAndPermissions(json_decode($data[Config::get('roles.key')], true));
        }
    }

    /**
     * Return the id of current user
     * @return string|int
     */
    public function id()
    {
        return $this->data[Config::get('id.key')] ?? null;
    }

    /**
     * Update user data
     * ---
     * Update user data in the database
     *
     * @param array{
     *   email?: string,
     * } | array<string, mixed> $userData User data
     * @return bool
     */
    public function update(array $userData): bool
    {
        $user = $this->get();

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

        if (\count(Config::get('unique')) > 0) {
            foreach (Config::get('unique') as $unique) {
                if (!isset($userData[$unique])) {
                    continue;
                }

                $data = $this->db->select($table, Config::get('id.key'))->where($unique, $userData[$unique])->first();

                if ($data && $data[Config::get('id.key')] !== $this->id()) {
                    $this->errorsArray[$unique] = "$unique already exists";
                }
            }

            if (\count($this->errorsArray) > 0) {
                return false;
            }
        }

        try {
            $query = $this->db->update($table)->params($userData)->where($idKey, $this->id())->execute();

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
            $this->data[$key] = $value;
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
        $user = $this->get();

        if (!$user) {
            return false;
        }

        $passwordKey = Config::get('password.key');

        if (Config::get('password.verify') !== false && isset($user[$passwordKey])) {
            $passwordIsValid = (is_callable(Config::get('password.verify')))
                ? call_user_func(Config::get('password.verify'), $oldPassword, $user[$passwordKey])
                : Password::verify($oldPassword, $user[$passwordKey]);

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

        $this->data[$passwordKey] = $newPassword;

        return true;
    }

    /**
     * Reset user password
     * ---
     * Reset user password in the database
     *
     * @param string $newPassword New password
     * @return bool
     */
    public function resetPassword(string $newPassword): bool
    {
        $user = $this->get();

        if (!$user) {
            return false;
        }

        $passwordKey = Config::get('password.key');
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

        $this->data[$passwordKey] = $newPassword;

        return true;
    }

    /**
     * Get auth information to be sent to the client
     * @return object
     */
    public function getAuthInfo(): object
    {
        $tokens = $this->tokens();

        $dataToReturn = (object) [
            'user' => $this->get(),
            'accessToken' => $tokens['access'] ?? null,
            'refreshToken' => $tokens['refresh'] ?? null,
        ];

        if (count($this->roles)) {
            $dataToReturn->roles = $this->roles;
        }

        if (count($this->permissions)) {
            $dataToReturn->permissions = $this->permissions;
        }

        return $dataToReturn;
    }

    /**
     * Return generated tokens
     * @return array{
     *     access?: string,
     *     refresh?: string,
     * }
     */
    public function tokens(): array
    {
        if (!isset($this->tokens['access'])) {
            $refreshLifetime = Config::get('token.refresh.lifetime');

            if ($refreshLifetime !== null) {
                $refreshExpiry = $this->expiryFromLifetime($refreshLifetime);
            } else {
                $refreshExpiry = $this->tokenLifetime === null ? null : $this->tokenLifetime + 259200;
            }

            $this->tokens['access'] = $this->generateToken($this->tokenLifetime);
            $this->tokens['refresh'] = $this->generateToken($refreshExpiry, 'refresh');
        }

        return $this->tokens;
    }

    /**
     * Mint a new token pair that ends no later than the refresh token it came from
     * @param int|null $refreshExpiry Expiry of the refresh token being used, null for never
     * @return User
     */
    public function renewTokens(?int $refreshExpiry): User
    {
        $accessExpiry = $this->tokenLifetime;

        // a stolen refresh token must not be able to outlive its own deadline
        if ($refreshExpiry !== null) {
            $accessExpiry = min($accessExpiry ?? $refreshExpiry, $refreshExpiry);
        }

        $this->tokens = [
            'access' => $this->generateToken($accessExpiry),
            'refresh' => $this->generateToken($refreshExpiry, 'refresh'),
        ];

        return $this;
    }

    /**
     * Turn a configured lifetime into an expiry timestamp
     * @param int|string|null $lifetime Seconds or a relative time like '1 hour', 0 for never
     * @return int|null Null when the token should never expire
     */
    protected function expiryFromLifetime($lifetime): ?int
    {
        if (!$lifetime) {
            return null;
        }

        if (is_numeric($lifetime)) {
            return time() + intval($lifetime);
        }

        $expiry = strtotime($lifetime);

        if (!$expiry) {
            throw new Exception('Invalid token lifetime');
        }

        return $expiry;
    }

    /**
     * Generate a new JWT for the user
     * @param int|null $tokenLifetime Expiry timestamp, null for a token that never expires
     * @param string $type 'access' or 'refresh'
     * @return string
     */
    public function generateToken($tokenLifetime, string $type = 'access'): string
    {
        $userIdKey = Config::get('id.key');
        $secretPhrase = Config::tokenSecret();

        $payload = [
            'user.id' => $this->data[$userIdKey],
            'iat' => time(),
            'iss' => $_SERVER['HTTP_HOST'] ?? 'localhost',
            'token.type' => $type,
        ];

        if ($tokenLifetime !== null) {
            $payload['exp'] = $tokenLifetime;
        }

        return JWT::encode($payload, $secretPhrase, 'HS256');
    }

    /**
     * Generate a verification token for the user
     * @param mixed $expiresIn Token expiration time
     * @param string|null $purpose Purpose of the token
     * @return string
     */
    public function generateVerificationToken($expiresIn = null, ?string $purpose = null): string
    {
        $userIdKey = Config::get('id.key');
        $secretPhrase = Config::tokenSecret() . '-verification';

        $payload = [
            'user.id' => $this->data[$userIdKey],
            'user.email' => $this->data['email'],
            'iat' => time(),
            'exp' => $expiresIn ?? (time() + 600),
            'iss' => $_SERVER['HTTP_HOST'] ?? 'localhost',
        ];

        if ($purpose) {
            $payload['token.purpose'] = $purpose;
        }

        return JWT::encode($payload, $secretPhrase, 'HS256');
    }

    /**
     * Check if email is verified
     * @return bool
     */
    public function isVerified(): bool
    {
        return !!($this->data['email_verified_at'] ?? false);
    }

    /**
     * Verify user's email
     * @return bool
     */
    public function verifyEmail(): bool
    {
        if ($this->isVerified()) {
            return true;
        }

        if (!array_key_exists('email_verified_at', $this->data)) {
            $this->db->query('ALTER TABLE ' . Config::get('db.table') . ' ADD COLUMN email_verified_at TIMESTAMP NULL DEFAULT NULL')->execute();
        }

        $this->data['email_verified_at'] = tick()->format(Config::get('timestamps.format'));

        try {
            $this->db->update(Config::get('db.table'))
                ->params(['email_verified_at' => $this->data['email_verified_at']])
                ->where(Config::get('id.key'), $this->data[Config::get('id.key')])
                ->execute();

            return true;
        } catch (Throwable $th) {
            return false;
        }
    }

    /** @return array<string, mixed> */
    public function get()
    {
        $userData = $this->data;

        $idKey = Config::get('id.key');
        $hidden = array_merge(Config::get('hidden'), [Config::get('roles.key')]);
        $passwordKey = Config::get('password.key');

        unset($userData[$passwordKey], $userData['remember_token']);

        if (count($hidden) > 0) {
            foreach ($hidden as $item) {
                if (array_key_exists($item, $userData)) {
                    unset($userData[$item]);
                }

                if ($item === 'field.id' && array_key_exists($idKey, $userData)) {
                    unset($userData[$idKey]);
                }

                if ($item === 'field.password' && array_key_exists($passwordKey, $userData)) {
                    unset($userData[$passwordKey]);
                }
            }
        }

        return $userData;
    }

    /**
     * Set user db instance
     * @param Db $db
     * @return User
     */
    public function setDb($db)
    {
        $this->db = $db;

        return $this;
    }

    /**
     * Get user errors
     * @return array{
     *   password?: string,
     * } | array<string, string>
     */
    public function errors()
    {
        return $this->errorsArray;
    }

    #[ReturnTypeWillChange]
    public function __toString()
    {
        return json_encode($this->get()) ?: '';
    }

    /**
     * @param string $name
     * @return ?mixed
     */
    public function __get($name)
    {
        // using data instead of get() here because
        // we want people to be able to user()->get hidden fields
        // since it's expected to be used within the app
        return $this->data[$name] ?? null;
    }

    /**
     * @param string $name
     * @param mixed $value
     * @return void
     */
    public function __set($name, $value)
    {
        $this->data[$name] = $value;
    }

    /**
     * @param string $name
     * @return bool
     */
    public function __isset($name)
    {
        return isset($this->data[$name]);
    }

    /**
     * @param string $name
     * @return void
     */
    public function __unset($name)
    {
        unset($this->data[$name]);
    }

    /**
     * Get a "user to many" table relation
     *
     * <code>
     * auth()->user()->orders()->all();
     * auth()->user()->transactions()->where('amount', '>', 100)->get();
     * auth()->user()->notes()->where('title', 'like', '%important%')->get();
     * auth()->user()->posts()->where('published', true)->all();
     * </code>
     *
     * @param mixed $method The table to relate to
     * @param mixed $args
     * @throws Exception
     *
     * @return Model
     */
    public function __call($method, $args)
    {
        if (!class_exists('Leaf\App')) {
            throw new Exception('Relations are only available in Leaf apps.');
        }

        return (new Model([
            'user' => $this,
            'table' => $method,
            'db' => auth()->db(),
        ]));
    }
}
