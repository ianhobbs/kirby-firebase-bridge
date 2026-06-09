<?php

/**
 * kirby-firebase-bridge — default plugin configuration
 *
 * Override any of these in your site's config/config.php:
 *
 *   'ianhobbs.firebase-bridge' => [
 *       'database_url' => 'https://my-project.firebaseio.com',
 *       ...
 *   ]
 *
 * Sensitive values (service_account, database_url) should be
 * injected via environment variables — see .env.example.
 */

return [

    /**
     * Provider selection
     *
     * Set to either 'firebase' (default) or 'supabase'. Switching providers
     * usually requires different credentials and endpoints. Example override
     * in `site/config/config.php`:
     *
     *   'ianhobbs.firebase-bridge' => [
     *       'provider' => 'supabase',
     *       // then set SUPABASE_* env vars explained in the USERS_GUIDE
     *   ]
     *
     * The codebase currently defaults to Firebase; enabling Supabase may
     * require using the `RealtimeSync`/`AuthBridge` alternatives and
     * updating the `save_strategy` to a compatible option.
     */
    'provider' => 'firebase',

    // ── Firebase connection ────────────────────────────────────────────────

    /**
     * Path to the Firebase service-account JSON file,
     * OR an associative array of the parsed JSON.
     * Prefer loading from env: getenv('FIREBASE_CREDENTIALS')
     */
    'service_account' => getenv('FIREBASE_CREDENTIALS') ?: null,

    /**
     * Firebase Realtime Database URL, e.g.:
     *   https://my-project-default-rtdb.firebaseio.com
     */
    'database_url' => getenv('FIREBASE_DATABASE_URL') ?: null,

    // ── Authentication ─────────────────────────────────────────────────────

    /**
     * Whether to automatically issue a Firebase custom token
     * when a user logs in via Kirby's built-in auth.
     */
    'auto_token_on_login' => true,

    /**
     * Scope issued tokens to the currently active auction.
     * When true, the plugin reads option 'active_auction_id' and
     * embeds it as a JWT claim. The Firebase Security Rules can then
     * restrict bid writes to that auction only.
     */
    'scope_token_to_auction' => false,

    /**
     * ID of the currently active auction (used with scope_token_to_auction).
     */
    'active_auction_id' => null,

    // ── Auction settings ───────────────────────────────────────────────────

    /**
     * Maximum simultaneous bidders. Used for capacity warnings only;
     * Firebase imposes no hard limit at this level.
     */
    'max_bidders' => 500,

    /**
     * Whether bids must be strictly monotonically increasing (no ties).
     */
    'validate_sequence' => true,

    /**
     * Whether to reject bids below the item's reserve price.
     */
    'enforce_reserve' => true,

    // ── Real-time sync settings ────────────────────────────────────────────

    /**
     * Polling interval in milliseconds for the SSE stream endpoint.
     * Lower = more responsive, higher = less RTDB reads.
     */
    'poll_interval_ms' => 500,

    /**
     * Maximum lifetime of an SSE connection (seconds).
     * After this the client is instructed to reconnect.
     */
    'sse_max_duration' => 30,

    // ── Data persistence (hybrid storage strategy) ────────────────────────

    /**
     * Where to persist each data type in the hybrid Kirby + Firebase model.
     *
     * Kirby flat-file is the default for all document data. Firebase is
     * opt-in for data that needs real-time multi-client sync.
     *
     * Per-type keys (each accepts 'kirby' | 'firebase' | 'both'):
     *
     *   auction_results — final bid data after an auction closes
     *   bids            — live bid ledger during an active auction
     *   inventory       — auction item/catalog records
     *   attendance      — per-auction user presence records
     *
     * You may also pass a plain string (e.g. 'firebase') to apply one
     * backend to all types — this is the legacy format and still supported.
     *
     * Blueprint-level override: add a `storage_backend` field to any
     * Kirby page blueprint and the editor's choice takes highest priority.
     *
     * Built-in defaults (used when a key is absent):
     *   auction_results → 'firebase'
     *   bids            → 'firebase'  (Firebase always required for live bidding)
     *   inventory       → 'kirby'     (Kirby pages are the source of truth)
     *   attendance      → 'firebase'
     */
    'save_strategy' => [
        'auction_results' => 'firebase',
        'bids'            => 'firebase',
        'inventory'       => 'kirby',
        'attendance'      => 'firebase',
    ],

    /**
     * Kirby page parent for saved auction results (used when save_strategy
     * auction_results includes 'kirby'). Must be a valid Kirby page URI.
     */
    'results_page_parent' => 'auctions/results',

    /**
     * Kirby page parent for attendance records (used when save_strategy
     * attendance includes 'kirby'). Must be a valid Kirby page URI.
     */
    'attendance_page_parent' => 'auctions/attendance',

    // ── Security ──────────────────────────────────────────────────────────

    /**
     * Kirby user roles allowed to manage auctions (create, seed, set status).
     */
    'admin_roles' => ['admin'],

    /**
     * Kirby user roles allowed to place bids.
     */
    'bidder_roles' => ['bidder', 'member', 'admin'],

    // ── Debug ──────────────────────────────────────────────────────────────

    /**
     * Log Firebase operations to Kirby's error log.
     */
    'debug' => (bool)(getenv('FIREBASE_DEBUG') ?: false),

];
