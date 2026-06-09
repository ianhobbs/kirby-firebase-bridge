<?php

declare(strict_types=1);

namespace KirbyFirebase\Tests;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use KirbyFirebase\RealtimeSync;
use KirbyFirebase\FirebaseService;

/**
 * RealtimeSyncTest
 *
 * Tests snapshot helpers and SSE header logic (streaming excluded from unit tests).
 */
class RealtimeSyncTest extends TestCase
{
    private FirebaseService&MockObject $firebase;
    private RealtimeSync $sync;

    protected function setUp(): void
    {
        $this->firebase = $this->createMock(FirebaseService::class);
        $this->sync     = new RealtimeSync($this->firebase, [
            'poll_interval_ms' => 100,
            'max_duration_sec' => 5,
        ]);
    }

    // ── Snapshot ───────────────────────────────────────────────────────────

    public function testSnapshotItemsReadsItemsPath(): void
    {
        $expected = [
            'item-1' => ['currentBid' => 500, 'highBidder' => 'kirby_u1', 'bidCount' => 3],
            'item-2' => ['currentBid' => 200, 'highBidder' => 'kirby_u2', 'bidCount' => 1],
        ];

        $this->firebase->expects($this->once())
            ->method('read')
            ->with('auctions/test-auction/items')
            ->willReturn($expected);

        $result = $this->sync->snapshotItems('test-auction');

        $this->assertCount(2, $result);
        $this->assertEquals(500, $result['item-1']['currentBid']);
    }

    public function testSnapshotItemsReturnsEmptyArrayWhenNull(): void
    {
        $this->firebase->method('read')->willReturn(null);
        $result = $this->sync->snapshotItems('empty-auction');
        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    // ── Latest bids ────────────────────────────────────────────────────────

    public function testLatestBidsReturnsSortedDescByIndex(): void
    {
        $bids = [
            '-Ka' => ['index' => 1, 'bidPrice' => 100, 'userID' => 'u1', 'objectID' => 'i1', 'auctionID' => 'a1'],
            '-Kc' => ['index' => 3, 'bidPrice' => 300, 'userID' => 'u3', 'objectID' => 'i1', 'auctionID' => 'a1'],
            '-Kb' => ['index' => 2, 'bidPrice' => 200, 'userID' => 'u2', 'objectID' => 'i1', 'auctionID' => 'a1'],
        ];

        $this->firebase->method('read')->willReturn($bids);

        $result = $this->sync->latestBids('test-auction', 10);

        $this->assertEquals(3, $result[0]['index']); // Most recent first
        $this->assertEquals(1, $result[2]['index']);
    }

    public function testLatestBidsRespectsLimit(): void
    {
        $bids = [];
        for ($i = 1; $i <= 30; $i++) {
            $bids["-K{$i}"] = ['index' => $i, 'bidPrice' => $i * 10, 'userID' => 'u1', 'objectID' => 'i1', 'auctionID' => 'a1'];
        }

        $this->firebase->method('read')->willReturn($bids);

        $result = $this->sync->latestBids('test-auction', 5);
        $this->assertCount(5, $result);
        $this->assertEquals(30, $result[0]['index']); // Latest first
    }

    public function testLatestBidsReturnsEmptyArrayWhenNull(): void
    {
        $this->firebase->method('read')->willReturn(null);
        $result = $this->sync->latestBids('empty-auction');
        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }
}
