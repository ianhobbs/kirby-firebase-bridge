<?php

declare(strict_types=1);

namespace KirbyFirebase\Tests;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use KirbyFirebase\AuctionService;
use KirbyFirebase\FirebaseService;

/**
 * AuctionServiceTest
 *
 * Tests bid placement, auction lifecycle, and result export.
 * FirebaseService is mocked throughout.
 */
class AuctionServiceTest extends TestCase
{
    private FirebaseService&MockObject $firebase;
    private AuctionService $auction;

    protected function setUp(): void
    {
        $this->firebase = $this->createMock(FirebaseService::class);
        $this->auction  = new AuctionService($this->firebase, [
            'max_bidders'       => 500,
            'validate_sequence' => true,
            'enforce_reserve'   => true,
        ]);
    }

    // ── Bid placement ──────────────────────────────────────────────────────

    public function testRejectsWhenAuctionNotActive(): void
    {
        $this->firebase->method('read')
            ->with('auctions/test-auction/meta')
            ->willReturn(['status' => 'pending', 'reserve_price' => 100]);

        $result = $this->auction->placeBid('test-auction', 'item-1', 200.0, 'kirby_user1');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not active', $result['message']);
    }

    public function testRejectsBidBelowReserve(): void
    {
        $this->firebase->method('read')
            ->with('auctions/test-auction/meta')
            ->willReturn(['status' => 'active', 'reserve_price' => 500.0]);

        $result = $this->auction->placeBid('test-auction', 'item-1', 100.0, 'kirby_user1');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('reserve', $result['message']);
    }

    public function testAcceptsBidAboveCurrentHighBid(): void
    {
        $this->firebase->method('read')
            ->with('auctions/test-auction/meta')
            ->willReturn(['status' => 'active', 'reserve_price' => 50.0]);

        // Simulate transaction: call callback with current state, capture new state
        $this->firebase->method('transaction')
            ->willReturnCallback(function (string $path, callable $callback) {
                $current = ['currentBid' => 100.0, 'highBidder' => 'other_user', 'bidCount' => 5];
                return $callback($current);
            });

        $this->firebase->method('push')->willReturn('-NxKey');

        $result = $this->auction->placeBid('test-auction', 'item-1', 150.0, 'kirby_user2');

        $this->assertTrue($result['success']);
        $this->assertEquals(6, $result['index']);
    }

    public function testRejectsBidNotExceedingCurrentHigh(): void
    {
        $this->firebase->method('read')
            ->with('auctions/test-auction/meta')
            ->willReturn(['status' => 'active', 'reserve_price' => 50.0]);

        $this->firebase->method('transaction')
            ->willReturnCallback(function (string $path, callable $callback) {
                $current = ['currentBid' => 200.0, 'highBidder' => 'other_user', 'bidCount' => 3];
                return $callback($current);
            });

        $result = $this->auction->placeBid('test-auction', 'item-1', 150.0, 'kirby_user3');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('current high bid', $result['message']);
    }

    // ── Auction lifecycle ──────────────────────────────────────────────────

    public function testCreateAuctionWritesMeta(): void
    {
        $this->firebase->expects($this->once())
            ->method('write')
            ->with(
                'auctions/summer-2026/meta',
                $this->callback(fn($data) =>
                    $data['status']    === 'pending' &&
                    $data['title']     === 'Summer Auction 2026' &&
                    isset($data['createdAt'])
                )
            );

        $this->auction->createAuction('summer-2026', [
            'title'  => 'Summer Auction 2026',
            'endsAt' => strtotime('2026-08-01'),
        ]);
    }

    public function testSeedItemsWritesItemPayload(): void
    {
        $this->firebase->expects($this->once())
            ->method('write')
            ->with(
                'auctions/summer-2026/items',
                $this->callback(fn($data) =>
                    isset($data['item-1']) &&
                    $data['item-1']['currentBid'] === 100.0 &&
                    $data['item-1']['highBidder'] === null
                )
            );

        $this->auction->seedItems('summer-2026', [
            'item-1' => ['startPrice' => 100.0],
        ]);
    }

    public function testSetStatusUpdatesMetaNode(): void
    {
        $this->firebase->expects($this->once())
            ->method('update')
            ->with(
                'auctions/summer-2026/meta',
                $this->callback(fn($data) => $data['status'] === 'active')
            );

        $this->auction->setStatus('summer-2026', 'active');
    }

    public function testSetStatusRejectsInvalidStatus(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->auction->setStatus('summer-2026', 'unknown-status');
    }

    // ── Export ─────────────────────────────────────────────────────────────

    public function testExportBidsReturnsFlatArray(): void
    {
        $rawBids = [
            '-Key1' => ['objectID' => 'item-1', 'bidPrice' => 100, 'userID' => 'u1', 'index' => 1, 'auctionID' => 'a1', 'placedAt' => 1000],
            '-Key2' => ['objectID' => 'item-1', 'bidPrice' => 200, 'userID' => 'u2', 'index' => 2, 'auctionID' => 'a1', 'placedAt' => 2000],
        ];

        $this->firebase->method('read')
            ->with('auctions/a1/bids')
            ->willReturn($rawBids);

        $result = $this->auction->exportBids('a1');

        $this->assertCount(2, $result);
        $this->assertArrayHasKey('objectID', $result[0]);
        $this->assertArrayHasKey('bidPrice', $result[0]);
        $this->assertArrayHasKey('userID',   $result[0]);
        $this->assertArrayHasKey('index',    $result[0]);
        $this->assertArrayHasKey('auctionID',$result[0]);
    }

    // ── Bid ledger sorting ─────────────────────────────────────────────────

    public function testGetBidLedgerSortsByIndexAscending(): void
    {
        $rawBids = [
            '-KeyC' => ['objectID' => 'i1', 'bidPrice' => 300, 'userID' => 'u3', 'index' => 3, 'auctionID' => 'a1'],
            '-KeyA' => ['objectID' => 'i1', 'bidPrice' => 100, 'userID' => 'u1', 'index' => 1, 'auctionID' => 'a1'],
            '-KeyB' => ['objectID' => 'i1', 'bidPrice' => 200, 'userID' => 'u2', 'index' => 2, 'auctionID' => 'a1'],
        ];

        $this->firebase->method('read')->willReturn($rawBids);

        $ledger = $this->auction->getBidLedger('a1');

        $this->assertEquals(1, $ledger[0]['index']);
        $this->assertEquals(2, $ledger[1]['index']);
        $this->assertEquals(3, $ledger[2]['index']);
    }
}
