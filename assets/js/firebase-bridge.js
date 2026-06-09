/**
 * firebase-bridge.js
 *
 * Browser-side client for the Kirby Firebase Bridge plugin.
 * Include after the Firebase JS SDK v9+ (modular).
 *
 * Usage:
 *   import { KirbyFirebaseBridge } from './firebase-bridge.js';
 *
 *   const bridge = new KirbyFirebaseBridge({
 *     firebaseConfig: { apiKey: '...', databaseURL: '...', ... },
 *     auctionId: 'summer-2026',
 *   });
 *
 *   await bridge.init();            // Login + get custom token from Kirby
 *   bridge.watchItem('item-1', (snap) => console.log(snap));
 *   await bridge.placeBid('item-1', 250.00);
 */

import { initializeApp }       from 'https://www.gstatic.com/firebasejs/10.12.0/firebase-app.js';
import { getAuth, signInWithCustomToken }
                               from 'https://www.gstatic.com/firebasejs/10.12.0/firebase-auth.js';
import { getDatabase, ref, onValue, off }
                               from 'https://www.gstatic.com/firebasejs/10.12.0/firebase-database.js';

export class KirbyFirebaseBridge {
    /**
     * @param {object} opts
     * @param {object} opts.firebaseConfig   Firebase SDK config object
     * @param {string} opts.auctionId        Active auction ID
     * @param {string} [opts.apiBase='/api/firebase-bridge']  Kirby API prefix
     */
    constructor(opts = {}) {
        this.firebaseConfig = opts.firebaseConfig;
        this.auctionId      = opts.auctionId;
        this.apiBase        = opts.apiBase ?? '/api/firebase-bridge';
        this._app           = null;
        this._auth          = null;
        this._db            = null;
        this._listeners     = new Map(); // objectId → unsubscribe fn
    }

    // ── Initialisation ────────────────────────────────────────────────────

    /**
     * Initialise Firebase and sign in using a Kirby-issued custom token.
     * Call this once after the Kirby session is established.
     */
    async init() {
        // 1. Fetch custom token from Kirby API
        const res = await this._apiPost('/token', { auction_id: this.auctionId });
        if (!res.ok) throw new Error('Failed to get Firebase token from Kirby.');

        const { data } = await res.json();

        // 2. Boot Firebase app
        this._app  = initializeApp(this.firebaseConfig);
        this._auth = getAuth(this._app);
        this._db   = getDatabase(this._app);

        // 3. Sign in to Firebase with the custom token
        await signInWithCustomToken(this._auth, data.token);

        console.info('[KirbyFirebase] Signed in as', data.uid);
        return this;
    }

    // ── Real-time listening ───────────────────────────────────────────────

    /**
     * Watch a specific auction item for real-time bid updates.
     *
     * @param {string}   objectId   The Kirby/Firebase object ID
     * @param {function} callback   Called with the current item state (plain object)
     * @returns {function}          Call to unsubscribe
     */
    watchItem(objectId, callback) {
        const path     = `auctions/${this.auctionId}/items/${objectId}`;
        const itemRef  = ref(this._db, path);
        const unsubscribe = onValue(itemRef, (snapshot) => {
            callback(snapshot.val());
        });
        this._listeners.set(objectId, unsubscribe);
        return unsubscribe;
    }

    /**
     * Watch all items in the auction.
     */
    watchAllItems(callback) {
        const path    = `auctions/${this.auctionId}/items`;
        const itemRef = ref(this._db, path);
        const unsubscribe = onValue(itemRef, (snapshot) => callback(snapshot.val() ?? {}));
        this._listeners.set('__all__', unsubscribe);
        return unsubscribe;
    }

    /**
     * Stop watching a specific item.
     */
    unwatchItem(objectId) {
        const unsub = this._listeners.get(objectId);
        if (unsub) { unsub(); this._listeners.delete(objectId); }
    }

    /**
     * Stop all active listeners.
     */
    unwatchAll() {
        this._listeners.forEach((unsub) => unsub());
        this._listeners.clear();
    }

    // ── Bid placement ─────────────────────────────────────────────────────

    /**
     * Place a bid via the Kirby API (server-side atomic transaction).
     *
     * @param {string} objectId
     * @param {number} bidPrice
     * @returns {Promise<{success: boolean, index: number, message: string}>}
     */
    async placeBid(objectId, bidPrice) {
        const res = await this._apiPost('/bid', {
            auction_id: this.auctionId,
            object_id:  objectId,
            bid_price:  bidPrice,
        });

        const body = await res.json();

        if (!res.ok || body.status === 'error') {
            throw new BidError(body.data?.message ?? 'Bid failed', body.data);
        }

        return body.data;
    }

    // ── Snapshot ──────────────────────────────────────────────────────────

    /**
     * Get the current state of all items once (no subscription).
     */
    async getSnapshot() {
        const res  = await this._apiFetch(`/auction/${this.auctionId}`);
        const body = await res.json();
        return body.data;
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    async _apiPost(path, body) {
        return fetch(`${this.apiBase}${path}`, {
            method:  'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            body: JSON.stringify(body),
        });
    }

    async _apiFetch(path) {
        return fetch(`${this.apiBase}${path}`, {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });
    }
}

// ── Custom error type ──────────────────────────────────────────────────────

export class BidError extends Error {
    constructor(message, data = {}) {
        super(message);
        this.name = 'BidError';
        this.data = data;
    }
}

// ── Convenience: SSE fallback (non-Firebase environments) ─────────────────

export class KirbyAuctionSSE {
    constructor(auctionId, objectId = null, apiBase = '/api/firebase-bridge') {
        this.auctionId = auctionId;
        this.objectId  = objectId;
        this.apiBase   = apiBase;
        this._source   = null;
    }

    connect(onUpdate, onHeartbeat) {
        const url = new URL(`${this.apiBase}/stream/${this.auctionId}`, window.location.origin);
        if (this.objectId) url.searchParams.set('object_id', this.objectId);

        this._source = new EventSource(url.toString(), { withCredentials: true });

        this._source.addEventListener('bid_update',  (e) => onUpdate?.(JSON.parse(e.data)));
        this._source.addEventListener('heartbeat',   (e) => onHeartbeat?.(JSON.parse(e.data)));
        this._source.addEventListener('timeout',     ()  => { this._source.close(); this.connect(onUpdate, onHeartbeat); });
        this._source.onerror = () => setTimeout(() => this.connect(onUpdate, onHeartbeat), 3000);

        return this;
    }

    disconnect() {
        this._source?.close();
        this._source = null;
    }
}
