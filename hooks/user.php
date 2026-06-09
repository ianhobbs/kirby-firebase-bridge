<?php

/**
 * kirby-firebase-bridge — Kirby user lifecycle hooks
 *
 * Hooks registered here run automatically when Kirby user events fire.
 * They are registered in index.php via Kirby's 'hooks' key.
 */

use KirbyFirebase\FirebaseService;
use KirbyFirebase\AuthBridge;

return [

    /**
     * user.login:after
     *
     * After a successful Kirby login, optionally auto-issue a Firebase
     * custom token and stash it in the PHP session so the frontend can
     * retrieve it without a separate API call.
     *
     * Enabled by config option: ianhobbsmedia.firebase-bridge.auto_token_on_login
     */
    'user.login:after' => function (\Kirby\Cms\User $user) {
        if (!option('ianhobbsmedia.firebase-bridge.auto_token_on_login', true)) {
            return;
        }

        try {
            $firebase  = FirebaseService::getInstance();
            $bridge    = new AuthBridge($firebase);
            $auctionId = option('ianhobbsmedia.firebase-bridge.active_auction_id');
            $result    = $bridge->issueToken($user, $auctionId ?: null);

            // Store in session — JS can read via /api/firebase-bridge/token
            kirby()->session()->set('firebase_custom_token', $result['token']);
            kirby()->session()->set('firebase_token_expires', time() + $result['expires_in']);

            if (option('ianhobbsmedia.firebase-bridge.debug', false)) {
                error_log("[KirbyFirebase] Token issued for user {$user->id()}");
            }
        } catch (\Throwable $e) {
            // Never block login on Firebase failure
            error_log("[KirbyFirebase] Token issuance failed: " . $e->getMessage());
        }
    },

    /**
     * user.logout:after
     *
     * On Kirby logout, revoke Firebase tokens to ensure the bidder's
     * real-time connection is also terminated.
     */
    'user.logout:after' => function (\Kirby\Cms\User $user) {
        try {
            $firebase = FirebaseService::getInstance();
            $bridge   = new AuthBridge($firebase);
            $bridge->revokeAccess($user);

            kirby()->session()->remove('firebase_custom_token');
            kirby()->session()->remove('firebase_token_expires');

            if (option('ianhobbsmedia.firebase-bridge.debug', false)) {
                error_log("[KirbyFirebase] Tokens revoked for user {$user->id()}");
            }
        } catch (\Throwable $e) {
            error_log("[KirbyFirebase] Token revocation failed: " . $e->getMessage());
        }
    },

    /**
     * user.delete:after
     *
     * When a Kirby user is deleted, revoke their Firebase tokens too.
     */
    'user.delete:after' => function (\Kirby\Cms\User $user) {
        try {
            $firebase = FirebaseService::getInstance();
            $bridge   = new AuthBridge($firebase);
            $bridge->revokeAccess($user);
        } catch (\Throwable $e) {
            error_log("[KirbyFirebase] Token revocation on delete failed: " . $e->getMessage());
        }
    },

];
