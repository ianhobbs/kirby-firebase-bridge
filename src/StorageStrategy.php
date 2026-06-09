<?php

namespace KirbyFirebase;

/**
 * StorageStrategy
 *
 * Resolves the storage backend for each data type in the hybrid model.
 *
 * Design principle: Kirby flat-file is the default for all document data.
 * Firebase is opt-in for real-time / multi-client data. The resolution
 * priority is:
 *
 *   1. Page-level override  — `storage_backend` field on the Kirby page
 *   2. Per-type config      — save_strategy['bids'] = 'firebase'
 *   3. Legacy global config — save_strategy = 'firebase' (old string form)
 *   4. Built-in defaults    — see DEFAULTS below
 *
 * Valid backends: 'kirby' | 'firebase' | 'both'
 *
 * Data types and their built-in defaults:
 *   auction_results — 'firebase'  (live RTDB; archive to Kirby when 'both')
 *   bids            — 'firebase'  (always real-time; Firebase is required)
 *   inventory       — 'kirby'     (Kirby pages are source of truth; Firebase is live mirror)
 *   attendance      — 'firebase'  (presence tracking; archive to Kirby when 'both')
 */
class StorageStrategy
{
    private static ?StorageStrategy $instance = null;

    private const VALID = ['kirby', 'firebase', 'both'];

    private const DEFAULTS = [
        'auction_results' => 'firebase',
        'bids'            => 'firebase',
        'inventory'       => 'kirby',
        'attendance'      => 'firebase',
    ];

    private array $config;

    public function __construct(array $config = [])
    {
        $this->config = $config;
    }

    // ──────────────────────────────────────────────
    // Singleton
    // ──────────────────────────────────────────────

    /** Boot the singleton from plugin config (called in plugin ready). */
    public static function boot(array $pluginOpts): self
    {
        self::$instance = new self($pluginOpts);
        return self::$instance;
    }

    /** Retrieve the singleton, or create a default instance if not booted. */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self(
                (array) option('ianhobbs.firebase-bridge', [])
            );
        }
        return self::$instance;
    }

    /** Reset singleton (used in tests). */
    public static function reset(): void
    {
        self::$instance = null;
    }

    // ──────────────────────────────────────────────
    // Resolution
    // ──────────────────────────────────────────────

    /**
     * Resolve the storage backend for a given data type.
     *
     * @param  string                $dataType  One of: auction_results, bids, inventory, attendance
     * @param  \Kirby\Cms\Page|null  $page      Optional page for blueprint-level overrides
     * @return string  'kirby' | 'firebase' | 'both'
     */
    public function for(string $dataType, ?\Kirby\Cms\Page $page = null): string
    {
        // 1. Page field takes highest priority (editor choice in Panel)
        if ($page !== null) {
            $field = (string) $page->storage_backend();
            if (in_array($field, self::VALID, true)) {
                return $field;
            }
        }

        $strategy = $this->config['save_strategy'] ?? null;

        // 2. Per-type config array
        if (is_array($strategy) && isset($strategy[$dataType])) {
            $value = $strategy[$dataType];
            if (in_array($value, self::VALID, true)) {
                return $value;
            }
        }

        // 3. Legacy global string config
        if (is_string($strategy) && in_array($strategy, self::VALID, true)) {
            return $strategy;
        }

        // 4. Built-in defaults
        return self::DEFAULTS[$dataType] ?? 'firebase';
    }

    /**
     * Whether this data type should be written to Kirby flat-file storage.
     */
    public function shouldWriteKirby(string $dataType, ?\Kirby\Cms\Page $page = null): bool
    {
        $backend = $this->for($dataType, $page);
        return $backend === 'kirby' || $backend === 'both';
    }

    /**
     * Whether this data type should be written to Firebase Realtime Database.
     */
    public function shouldWriteFirebase(string $dataType, ?\Kirby\Cms\Page $page = null): bool
    {
        $backend = $this->for($dataType, $page);
        return $backend === 'firebase' || $backend === 'both';
    }

    // ──────────────────────────────────────────────
    // Introspection
    // ──────────────────────────────────────────────

    /**
     * Return the resolved backend map for all known data types.
     * Useful for health-check / debug endpoints.
     *
     * @param  \Kirby\Cms\Page|null $page
     * @return array<string, string>
     */
    public function all(?\Kirby\Cms\Page $page = null): array
    {
        return array_combine(
            array_keys(self::DEFAULTS),
            array_map(fn($type) => $this->for($type, $page), array_keys(self::DEFAULTS))
        );
    }
}
