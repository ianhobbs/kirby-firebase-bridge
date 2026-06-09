<?php

namespace KirbyFirebase;

use Kreait\Firebase\Factory;
use Kreait\Firebase\Database;
use Kreait\Firebase\Auth;
use Kreait\Firebase\Exception\AuthException;
use Kreait\Firebase\Exception\DatabaseException;

/**
 * FirebaseService
 *
 * Central gateway to Firebase Realtime Database and Firebase Auth.
 * Configured via plugin config (config.php) or .env variables.
 * Designed for high-concurrency auction scenarios (≤500 simultaneous users).
 */
class FirebaseService
{
    private static ?FirebaseService $instance = null;

    private Factory $factory;
    private Database $database;
    private Auth $auth;
    private array $config;

    private function __construct(array $config)
    {
        $this->config = $config;
        $this->factory = (new Factory())
            ->withServiceAccount($config['service_account'])
            ->withDatabaseUri($config['database_url']);

        $this->database = $this->factory->createDatabase();
        $this->auth     = $this->factory->createAuth();
    }

    // ──────────────────────────────────────────────
    // Singleton access
    // ──────────────────────────────────────────────

    public static function getInstance(array $config = []): self
    {
        if (self::$instance === null) {
            if (empty($config)) {
                throw new \RuntimeException('FirebaseService: config required on first instantiation.');
            }
            self::$instance = new self($config);
        }
        return self::$instance;
    }

    /** Reset singleton (used in tests). */
    public static function reset(): void
    {
        self::$instance = null;
    }

    // ──────────────────────────────────────────────
    // Database helpers
    // ──────────────────────────────────────────────

    public function getDatabase(): Database
    {
        return $this->database;
    }

    /**
     * Read a node from the Realtime Database.
     *
     * @param  string $path  e.g. "auctions/{auctionId}/bids"
     * @return mixed
     */
    public function read(string $path): mixed
    {
        return $this->database->getReference($path)->getValue();
    }

    /**
     * Write (set) a value at a path — overwrites existing data.
     */
    public function write(string $path, mixed $data): void
    {
        $this->database->getReference($path)->set($data);
    }

    /**
     * Push a new child node (auto-ID) and return the generated key.
     */
    public function push(string $path, mixed $data): string
    {
        $ref = $this->database->getReference($path)->push($data);
        return $ref->getKey();
    }

    /**
     * Atomic update — partial patch on existing data.
     */
    public function update(string $path, array $data): void
    {
        $this->database->getReference($path)->update($data);
    }

    /**
     * Delete a node.
     */
    public function delete(string $path): void
    {
        $this->database->getReference($path)->remove();
    }

    /**
     * Run a transaction for concurrency-safe bid placement.
     * $callback receives current value and must return new value.
     */
    public function transaction(string $path, callable $callback): mixed
    {
        return $this->database->getReference($path)->transaction($callback);
    }

    // ──────────────────────────────────────────────
    // Auth helpers
    // ──────────────────────────────────────────────

    /**
     * Create a Firebase custom token for a Kirby user.
     * Token is signed with the service-account private key.
     *
     * @param  string $uid         Kirby user ID (becomes Firebase UID)
     * @param  array  $claims      Extra JWT claims (e.g. role, auctionId)
     * @return string              JWT string
     */
    public function createCustomToken(string $uid, array $claims = []): string
    {
        return $this->auth->createCustomToken($uid, $claims)->toString();
    }

    /**
     * Verify a Firebase ID token sent from the browser.
     *
     * @throws AuthException on invalid / expired token
     */
    public function verifyIdToken(string $idToken): \Kreait\Firebase\Auth\Token\VerifiedIdToken
    {
        return $this->auth->verifyIdToken($idToken);
    }

    /**
     * Revoke all refresh tokens for a user (force logout).
     */
    public function revokeTokens(string $uid): void
    {
        $this->auth->revokeRefreshTokens($uid);
    }

    // ──────────────────────────────────────────────
    // Health check
    // ──────────────────────────────────────────────

    public function ping(): bool
    {
        try {
            $this->database->getReference('.info/connected')->getValue();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function getConfig(): array
    {
        return $this->config;
    }
}
