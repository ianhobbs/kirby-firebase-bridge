<?php

namespace KirbyFirebase;

use KirbyFirebase\FirebaseService;

/**
 * RealtimeSync
 *
 * Server-side companion to the browser Firebase JS SDK.
 *
 * Provides two delivery mechanisms:
 *
 * 1. **SSE (Server-Sent Events)** — `streamAuction()`
 *    Long-poll endpoint: Kirby API route calls this, browser connects with EventSource.
 *    Suitable when the hosting environment does not support WebSockets.
 *
 * 2. **Snapshot polling** — `snapshotItems()`
 *    Returns a flat snapshot of all item states; ideal for initial page load
 *    or AJAX polling as a fallback.
 *
 * In most deployments the browser Firebase SDK handles real-time updates
 * directly via WebSocket; these helpers are for SSR / admin dashboard use.
 */
class RealtimeSync
{
    private FirebaseService $firebase;
    private int $pollIntervalMs;
    private int $maxDurationSec;

    public function __construct(FirebaseService $firebase, array $options = [])
    {
        $this->firebase       = $firebase;
        $this->pollIntervalMs = $options['poll_interval_ms'] ?? 500;
        $this->maxDurationSec = $options['max_duration_sec'] ?? 30;
    }

    // ──────────────────────────────────────────────
    // SSE streaming
    // ──────────────────────────────────────────────

    /**
     * Stream auction item updates via Server-Sent Events.
     *
     * Usage in Kirby API route:
     *   RealtimeSync::getInstance()->streamAuction($auctionId);
     *   exit;
     *
     * @param string $auctionId
     * @param string|null $objectId  Optionally restrict to a single item
     */
    public function streamAuction(string $auctionId, ?string $objectId = null): void
    {
        $path     = $objectId
            ? "auctions/{$auctionId}/items/{$objectId}"
            : "auctions/{$auctionId}/items";

        $this->sseHeaders();

        $start    = time();
        $lastHash = '';

        while (true) {
            if ((time() - $start) >= $this->maxDurationSec) {
                $this->sseEvent('timeout', json_encode(['reconnect' => true]));
                break;
            }

            $data = $this->firebase->read($path) ?? [];
            $hash = md5(json_encode($data));

            if ($hash !== $lastHash) {
                $this->sseEvent('bid_update', json_encode($data));
                $lastHash = $hash;
            }

            $this->sseEvent('heartbeat', json_encode(['ts' => time()]));

            if (connection_aborted()) {
                break;
            }

            usleep($this->pollIntervalMs * 1000);
        }
    }

    // ──────────────────────────────────────────────
    // Snapshot helpers
    // ──────────────────────────────────────────────

    /**
     * Return current state of all items in an auction.
     * Shape: [ objectId => { currentBid, highBidder, bidCount, ... } ]
     */
    public function snapshotItems(string $auctionId): array
    {
        return $this->firebase->read("auctions/{$auctionId}/items") ?? [];
    }

    /**
     * Return the latest N bids across all items (sorted by index desc).
     */
    public function latestBids(string $auctionId, int $limit = 20): array
    {
        $bids = $this->firebase->read("auctions/{$auctionId}/bids") ?? [];
        usort($bids, fn($a, $b) => ($b['index'] ?? 0) <=> ($a['index'] ?? 0));
        return array_slice($bids, 0, $limit);
    }

    // ──────────────────────────────────────────────
    // SSE helpers
    // ──────────────────────────────────────────────

    private function sseHeaders(): void
    {
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no'); // Disable nginx buffering
        ob_implicit_flush(true);
        if (ob_get_level()) {
            ob_end_flush();
        }
    }

    private function sseEvent(string $event, string $data): void
    {
        echo "event: {$event}\n";
        echo "data: {$data}\n\n";
        flush();
    }
}
