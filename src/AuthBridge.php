<?php

namespace KirbyFirebase;

use Kirby\Cms\User;
use KirbyFirebase\FirebaseService;

/**
 * AuthBridge
 *
 * Bridges Kirby's built-in user authentication to Firebase Auth.
 *
 * Flow:
 *   1. User logs in via Kirby's standard login endpoint
 *   2. AuthBridge::issueToken() generates a Firebase custom token
 *   3. Browser exchanges the custom token for a Firebase ID token via signInWithCustomToken()
 *   4. Subsequent real-time reads/writes use the Firebase ID token with RTDB Security Rules
 *
 * Token lifetimes:
 *   - Custom token: 1 hour (Firebase requirement, non-configurable)
 *   - ID token:     1 hour (refresh handled by Firebase JS SDK automatically)
 */
class AuthBridge
{
    private FirebaseService $firebase;

    public function __construct(FirebaseService $firebase)
    {
        $this->firebase = $firebase;
    }

    // ──────────────────────────────────────────────
    // Token issuance
    // ──────────────────────────────────────────────

    /**
     * Issue a Firebase custom token for a Kirby user.
     * Call this after Kirby has authenticated the user.
     *
     * @param  User        $user        Authenticated Kirby user
     * @param  string|null $auctionId   Scope token to a specific auction (optional)
     * @return array{token: string, uid: string, expires_in: int}
     */
    public function issueToken(User $user, ?string $auctionId = null): array
    {
        $uid    = $this->buildUid($user);
        $claims = $this->buildClaims($user, $auctionId);

        $token = $this->firebase->createCustomToken($uid, $claims);

        return [
            'token'      => $token,
            'uid'        => $uid,
            'expires_in' => 3600, // Custom tokens are valid for 1 hour
        ];
    }

    // ──────────────────────────────────────────────
    // Token verification (server-side callbacks)
    // ──────────────────────────────────────────────

    /**
     * Verify a Firebase ID token submitted from the browser.
     * Use this in API routes that need server-side auth confirmation.
     *
     * @return array{uid: string, claims: array}
     * @throws \Kreait\Firebase\Exception\AuthException
     */
    public function verifyIdToken(string $idToken): array
    {
        $verified = $this->firebase->verifyIdToken($idToken);
        $payload  = $verified->claims();

        return [
            'uid'    => $payload->get('sub'),
            'claims' => $payload->all(),
        ];
    }

    // ──────────────────────────────────────────────
    // Session management
    // ──────────────────────────────────────────────

    /**
     * Revoke all Firebase tokens for a user (e.g. on Kirby logout or ban).
     */
    public function revokeAccess(User $user): void
    {
        $this->firebase->revokeTokens($this->buildUid($user));
    }

    // ──────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────

    /**
     * Build a deterministic Firebase UID from Kirby's user ID.
     * Firebase UIDs must be ≤128 chars, no slashes.
     */
    public function buildUid(User $user): string
    {
        return 'kirby_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $user->id());
    }

    /**
     * Build JWT custom claims from the Kirby user.
     * These become accessible in Firebase Security Rules as auth.token.*
     */
    private function buildClaims(User $user, ?string $auctionId): array
    {
        $claims = [
            'kirby_role'  => $user->role()->id(),
            'kirby_email' => $user->email(),
            'kirby_name'  => (string) $user->name(),
            'provider'    => 'kirby',
        ];

        if ($auctionId !== null) {
            $claims['auction_id'] = $auctionId;
        }

        return $claims;
    }
}
