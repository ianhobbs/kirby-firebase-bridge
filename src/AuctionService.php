<?php

namespace KirbyFirebase;

use KirbyFirebase\FirebaseService;

/**
 * AuctionService
 *
 * All auction-specific operations against Firebase Realtime Database.
 *
 * Firebase RTDB path schema:
 *   auctions/{auctionId}/                    — auction root
 *   auctions/{auctionId}/meta                — auction metadata (status, reserve, endsAt)
 *   auctions/{auctionId}/items/{objectId}/   — per-item state (currentBid, highBidder)
 *   auctions/{auctionId}/bids/{index}/       — ordered bid ledger
 *
 * Bid fields (kept minimal for RTDB performance):
 *   objectID  — item being bid on
 *   bidPrice  — amount (integer cents or float, caller decides)
 *   userID    — Firebase UID of the bidder
 *   index     — monotonic sequence number within the auction
 *   auctionID — redundant but useful for flat queries / exports
 */
class AuctionService
{
    private FirebaseService $firebase;

    // Config keys (loaded from plugin options)
    private int $maxBidders;
    private bool $validateSequence;
    private bool $enforceReserve;

    public function __construct(FirebaseService $firebase, array $options = [])
    {
        $this->firebase         = $firebase;
        $this->maxBidders       = $options['max_bidders']       ?? 500;
        $this->validateSequence = $options['validate_sequence'] ?? true;
        $this->enforceReserve   = $options['enforce_reserve']   ?? true;
    }

    // ──────────────────────────────────────────────
    // Bid placement
    // ──────────────────────────────────────────────

    /**
     * Place a bid atomically.
     *
     * Uses RTDB transaction on the item node so concurrent bids
     * from ≤500 clients are serialized server-side without races.
     *
     * @param  string     $auctionId
     * @param  string     $objectId
     * @param  float      $bidPrice
     * @param  string     $userId     Firebase UID
     * @return array{success: bool, index: int, message: string}
     */
    public function placeBid(
        string $auctionId,
        string $objectId,
        float  $bidPrice,
        string $userId
    ): array {
        $auctionMeta = $this->getAuctionMeta($auctionId);

        // Pre-flight checks (fail fast before touching RTDB)
        if (!isset($auctionMeta['status']) || $auctionMeta['status'] !== 'active') {
            return ['success' => false, 'index' => -1, 'message' => 'Auction is not active.'];
        }

        if ($this->enforceReserve && isset($auctionMeta['reserve_price'])) {
            if ($bidPrice < $auctionMeta['reserve_price']) {
                return ['success' => false, 'index' => -1, 'message' => 'Bid below reserve price.'];
            }
        }

        $itemPath = "auctions/{$auctionId}/items/{$objectId}";
        $result   = ['success' => false, 'index' => -1, 'message' => ''];

        $this->firebase->transaction($itemPath, function ($current) use (
            $bidPrice, $userId, $auctionId, $objectId, &$result
        ) {
            $current = $current ?? ['currentBid' => 0, 'highBidder' => null, 'bidCount' => 0];

            if ($bidPrice <= ($current['currentBid'] ?? 0)) {
                $result = [
                    'success' => false,
                    'index'   => -1,
                    'message' => 'Bid must exceed current high bid of ' . ($current['currentBid'] ?? 0),
                ];
                return $current; // Abort transaction — do not modify
            }

            $newIndex = ($current['bidCount'] ?? 0) + 1;
            $bid = [
                'objectID'  => $objectId,
                'bidPrice'  => $bidPrice,
                'userID'    => $userId,
                'index'     => $newIndex,
                'auctionID' => $auctionId,
                'placedAt'  => time(),
            ];

            // Append to bid ledger
            $this->firebase->push("auctions/{$auctionId}/bids", $bid);

            $result = ['success' => true, 'index' => $newIndex, 'message' => 'Bid accepted.'];

            return [
                'currentBid' => $bidPrice,
                'highBidder' => $userId,
                'bidCount'   => $newIndex,
                'lastBidAt'  => time(),
            ];
        });

        return $result;
    }

    // ──────────────────────────────────────────────
    // Read helpers
    // ──────────────────────────────────────────────

    /**
     * Get current state of a single auction item.
     */
    public function getItemState(string $auctionId, string $objectId): ?array
    {
        return $this->firebase->read("auctions/{$auctionId}/items/{$objectId}");
    }

    /**
     * Get all bids for an auction (ordered by index ascending).
     */
    public function getBidLedger(string $auctionId): array
    {
        $bids = $this->firebase->read("auctions/{$auctionId}/bids") ?? [];
        // RTDB returns an associative array keyed by push-IDs; sort by index
        usort($bids, fn($a, $b) => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));
        return $bids;
    }

    /**
     * Get bids for a specific item only.
     */
    public function getBidsForItem(string $auctionId, string $objectId): array
    {
        $all = $this->getBidLedger($auctionId);
        return array_values(array_filter($all, fn($b) => ($b['objectID'] ?? '') === $objectId));
    }

    /**
     * Get auction metadata.
     */
    public function getAuctionMeta(string $auctionId): array
    {
        return $this->firebase->read("auctions/{$auctionId}/meta") ?? [];
    }

    // ──────────────────────────────────────────────
    // Auction lifecycle management
    // ──────────────────────────────────────────────

    /**
     * Create a new auction node in RTDB.
     *
     * @param  array $meta  Must include: title, endsAt (Unix timestamp), reserve_price (optional)
     */
    public function createAuction(string $auctionId, array $meta): void
    {
        $this->firebase->write("auctions/{$auctionId}/meta", array_merge($meta, [
            'status'    => 'pending',
            'createdAt' => time(),
        ]));
    }

    /**
     * Register items for an auction. Items are keyed by objectID.
     *
     * @param  array $items  [ objectID => ['title'=>..., 'startPrice'=>...], ... ]
     */
    public function seedItems(string $auctionId, array $items): void
    {
        $payload = [];
        foreach ($items as $objectId => $item) {
            $payload[$objectId] = [
                'currentBid' => $item['startPrice'] ?? 0,
                'highBidder' => null,
                'bidCount'   => 0,
                'startPrice' => $item['startPrice'] ?? 0,
            ];
        }
        $this->firebase->write("auctions/{$auctionId}/items", $payload);
    }

    /**
     * Transition auction status: pending → active → closed
     */
    public function setStatus(string $auctionId, string $status): void
    {
        $allowed = ['pending', 'active', 'closed', 'cancelled'];
        if (!in_array($status, $allowed, true)) {
            throw new \InvalidArgumentException("Invalid auction status: {$status}");
        }
        $this->firebase->update("auctions/{$auctionId}/meta", [
            'status'    => $status,
            'updatedAt' => time(),
        ]);
    }

    /**
     * Get all items with their current winning bids for an auction.
     */
    public function getResults(string $auctionId): array
    {
        return $this->firebase->read("auctions/{$auctionId}/items") ?? [];
    }

    // ──────────────────────────────────────────────
    // Configurable save strategy
    // ──────────────────────────────────────────────

    /**
     * Export bid ledger as a flat array suitable for CSV / Kirby page storage.
     * The caller decides where to save (Kirby page, CSV, etc.).
     */
    public function exportBids(string $auctionId): array
    {
        return array_map(fn($bid) => [
            'objectID'  => $bid['objectID']  ?? '',
            'bidPrice'  => $bid['bidPrice']  ?? 0,
            'userID'    => $bid['userID']    ?? '',
            'index'     => $bid['index']     ?? 0,
            'auctionID' => $bid['auctionID'] ?? $auctionId,
            'placedAt'  => $bid['placedAt']  ?? '',
        ], $this->getBidLedger($auctionId));
    }
}
