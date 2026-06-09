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

    // ── Data persistence (configurable save strategy) ──────────────────────

    /**
     * Where to persist closed-auction bid data:
     *   'firebase'  — leave in RTDB (default, zero extra work)
     *   'kirby'     — write a Kirby page under the configured parent
     *   'both'      — write to both
     */
    'save_strategy' => 'firebase',

    /**
     * Kirby page parent for saved auction results (used when save_strategy
     * includes 'kirby'). Must be a valid Kirby page URI.
     */
    'results_page_parent' => 'auctions/results',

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
