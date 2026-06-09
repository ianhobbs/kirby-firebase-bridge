<?php

/**
 * kirby-firebase-bridge — Kirby API routes
 *
 * All routes are prefixed with /api/firebase-bridge/
 * and require an authenticated Kirby session unless noted.
 *
 * Client flow:
 *   POST /api/firebase-bridge/token          → get custom token after login
 *   POST /api/firebase-bridge/bid            → place a bid
 *   GET  /api/firebase-bridge/auction/:id    → snapshot of item states
 *   GET  /api/firebase-bridge/stream/:id     → SSE bid-update stream
 *   GET  /api/firebase-bridge/health         → connection health (admin only)
 *
 * Admin routes (admin role required):
 *   POST /api/firebase-bridge/auction        → create auction
 *   POST /api/firebase-bridge/auction/:id/status → change status
 *   GET  /api/firebase-bridge/auction/:id/export → export bid CSV
 */

use KirbyFirebase\FirebaseService;
use KirbyFirebase\AuthBridge;
use KirbyFirebase\AuctionService;
use KirbyFirebase\RealtimeSync;
use KirbyFirebase\StorageStrategy;
use Kirby\Exception\PermissionException;
use Kirby\Exception\InvalidArgumentException;

// ── Helpers ────────────────────────────────────────────────────────────────

function fb(): FirebaseService
{
    return FirebaseService::getInstance();
}

function requireKirbyAuth(): \Kirby\Cms\User
{
    $user = kirby()->user();
    if (!$user) {
        throw new PermissionException('Authentication required.');
    }
    return $user;
}

function requireRole(array $roles): \Kirby\Cms\User
{
    $user = requireKirbyAuth();
    if (!in_array($user->role()->id(), $roles, true)) {
        throw new PermissionException('Insufficient permissions.');
    }
    return $user;
}

function optionKey(string $key): string
{
    return 'ianhobbs.firebase-bridge.' . $key;
}

// ── Route definitions ──────────────────────────────────────────────────────

return [

    // ── Auth: Issue Firebase custom token ──────────────────────────────────
    [
        'pattern' => 'firebase-bridge/token',
        'method'  => 'POST',
        'action'  => function () {
            $user   = requireKirbyAuth();
            $data   = kirby()->request()->data();
            $auctionId = $data['auction_id'] ?? option(optionKey('active_auction_id'));

            $bridge = new AuthBridge(fb());
            $result = $bridge->issueToken($user, $auctionId ?: null);

            return [
                'status' => 'ok',
                'data'   => $result,
            ];
        },
    ],

    // ── Bid placement ──────────────────────────────────────────────────────
    [
        'pattern' => 'firebase-bridge/bid',
        'method'  => 'POST',
        'action'  => function () {
            $user    = requireRole(option(optionKey('bidder_roles'), ['bidder', 'member', 'admin']));
            $data    = kirby()->request()->data();

            $auctionId = $data['auction_id'] ?? null;
            $objectId  = $data['object_id']  ?? null;
            $bidPrice  = isset($data['bid_price']) ? (float)$data['bid_price'] : null;

            if (!$auctionId || !$objectId || $bidPrice === null) {
                throw new InvalidArgumentException('auction_id, object_id, and bid_price are required.');
            }

            $bridge  = new AuthBridge(fb());
            $userId  = $bridge->buildUid($user);
            $auction = new AuctionService(fb(), [
                'max_bidders'       => option(optionKey('max_bidders'), 500),
                'validate_sequence' => option(optionKey('validate_sequence'), true),
                'enforce_reserve'   => option(optionKey('enforce_reserve'), true),
            ]);

            $result = $auction->placeBid($auctionId, $objectId, $bidPrice, $userId);

            return [
                'status' => $result['success'] ? 'ok' : 'error',
                'data'   => $result,
            ];
        },
    ],

    // ── Auction snapshot ───────────────────────────────────────────────────
    [
        'pattern' => 'firebase-bridge/auction/(:any)',
        'method'  => 'GET',
        'action'  => function (string $auctionId) {
            requireKirbyAuth();
            $sync = new RealtimeSync(fb());

            return [
                'status' => 'ok',
                'data'   => [
                    'items' => $sync->snapshotItems($auctionId),
                    'bids'  => $sync->latestBids($auctionId, 50),
                ],
            ];
        },
    ],

    // ── SSE stream ────────────────────────────────────────────────────────
    [
        'pattern' => 'firebase-bridge/stream/(:any)',
        'method'  => 'GET',
        'action'  => function (string $auctionId) {
            requireKirbyAuth();
            $objectId = kirby()->request()->get('object_id');

            $sync = new RealtimeSync(fb(), [
                'poll_interval_ms' => option(optionKey('poll_interval_ms'), 500),
                'max_duration_sec' => option(optionKey('sse_max_duration'), 30),
            ]);

            $sync->streamAuction($auctionId, $objectId ?: null);
            exit;
        },
    ],

    // ── Health check ──────────────────────────────────────────────────────
    [
        'pattern' => 'firebase-bridge/health',
        'method'  => 'GET',
        'action'  => function () {
            requireRole(option(optionKey('admin_roles'), ['admin']));
            $ok = fb()->ping();

            return [
                'status' => $ok ? 'ok' : 'error',
                'data'   => ['firebase_connected' => $ok],
            ];
        },
    ],

    // ── Admin: Create auction ──────────────────────────────────────────────
    [
        'pattern' => 'firebase-bridge/auction',
        'method'  => 'POST',
        'action'  => function () {
            requireRole(option(optionKey('admin_roles'), ['admin']));
            $data = kirby()->request()->data();

            $auctionId = $data['auction_id'] ?? null;
            $meta      = $data['meta']       ?? [];

            if (!$auctionId) {
                throw new InvalidArgumentException('auction_id is required.');
            }

            $auction = new AuctionService(fb());
            $auction->createAuction($auctionId, $meta);

            if (!empty($data['items'])) {
                $auction->seedItems($auctionId, $data['items']);
            }

            return ['status' => 'ok', 'data' => ['auction_id' => $auctionId]];
        },
    ],

    // ── Admin: Set auction status ──────────────────────────────────────────
    [
        'pattern' => 'firebase-bridge/auction/(:any)/status',
        'method'  => 'POST',
        'action'  => function (string $auctionId) {
            requireRole(option(optionKey('admin_roles'), ['admin']));
            $status = kirby()->request()->data()['status'] ?? null;

            if (!$status) {
                throw new InvalidArgumentException('status is required.');
            }

            $auction = new AuctionService(fb());
            $auction->setStatus($auctionId, $status);

            return ['status' => 'ok', 'data' => ['auction_id' => $auctionId, 'status' => $status]];
        },
    ],

    // ── Admin: Export bid ledger ───────────────────────────────────────────
    [
        'pattern' => 'firebase-bridge/auction/(:any)/export',
        'method'  => 'GET',
        'action'  => function (string $auctionId) {
            requireRole(option(optionKey('admin_roles'), ['admin']));
            $auction = new AuctionService(fb());
            $bids    = $auction->exportBids($auctionId);
            $format  = kirby()->request()->get('format', 'json');

            if ($format === 'csv') {
                header('Content-Type: text/csv');
                header("Content-Disposition: attachment; filename=\"{$auctionId}-bids.csv\"");
                $out = fopen('php://output', 'w');
                if (!empty($bids)) {
                    fputcsv($out, array_keys($bids[0]));
                    foreach ($bids as $row) {
                        fputcsv($out, $row);
                    }
                }
                fclose($out);
                exit;
            }

            return ['status' => 'ok', 'data' => $bids];
        },
    ],

    // ── Admin: Save results to Kirby ──────────────────────────────────────
    // Triggers the save_strategy for auction_results.
    // Only meaningful when strategy includes 'kirby' or 'both'.
    [
        'pattern' => 'firebase-bridge/auction/(:any)/save',
        'method'  => 'POST',
        'action'  => function (string $auctionId) {
            requireRole(option(optionKey('admin_roles'), ['admin']));

            $auction     = new AuctionService(fb(), (array) option('ianhobbs.firebase-bridge', []));
            $auctionPage = kirby()->page('auctions/' . $auctionId);

            $auction->saveResults($auctionId, $auctionPage ?: null);

            return ['status' => 'ok', 'data' => ['auction_id' => $auctionId, 'saved' => true]];
        },
    ],

    // ── Attendance: record join ───────────────────────────────────────────
    [
        'pattern' => 'firebase-bridge/auction/(:any)/attendance',
        'method'  => 'POST',
        'action'  => function (string $auctionId) {
            $user        = requireKirbyAuth();
            $bridge      = new AuthBridge(fb());
            $userId      = $bridge->buildUid($user);
            $auctionPage = kirby()->page('auctions/' . $auctionId);

            $auction = new AuctionService(fb(), (array) option('ianhobbs.firebase-bridge', []));
            $auction->recordAttendance($auctionId, $userId, $auctionPage ?: null);

            return ['status' => 'ok', 'data' => ['user_id' => $userId, 'auction_id' => $auctionId]];
        },
    ],

    // ── Attendance: get list ──────────────────────────────────────────────
    [
        'pattern' => 'firebase-bridge/auction/(:any)/attendance',
        'method'  => 'GET',
        'action'  => function (string $auctionId) {
            requireKirbyAuth();
            $auctionPage = kirby()->page('auctions/' . $auctionId);

            $auction = new AuctionService(fb(), (array) option('ianhobbs.firebase-bridge', []));
            $records = $auction->getAttendance($auctionId, $auctionPage ?: null);

            return ['status' => 'ok', 'data' => $records];
        },
    ],

    // ── Storage strategy introspection (admin) ────────────────────────────
    // Returns the resolved backend for each data type. Useful for debugging
    // config and confirming blueprint-level overrides are working.
    [
        'pattern' => 'firebase-bridge/storage',
        'method'  => 'GET',
        'action'  => function () {
            requireRole(option(optionKey('admin_roles'), ['admin']));

            $pageUri = kirby()->request()->get('page');
            $page    = $pageUri ? kirby()->page($pageUri) : null;

            $strategy = StorageStrategy::getInstance();

            return [
                'status' => 'ok',
                'data'   => [
                    'resolved_for' => $pageUri ?? '(global)',
                    'backends'     => $strategy->all($page),
                ],
            ];
        },
    ],

];
