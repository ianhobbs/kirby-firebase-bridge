<?php

declare(strict_types=1);

namespace KirbyFirebase\Tests;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use KirbyFirebase\FirebaseService;
use Kreait\Firebase\Database;
use Kreait\Firebase\Auth;

/**
 * FirebaseServiceTest
 *
 * Tests the singleton lifecycle, database delegation, and auth helpers.
 * Firebase SDK objects are mocked — no real Firebase connection is needed.
 */
class FirebaseServiceTest extends TestCase
{
    protected function setUp(): void
    {
        FirebaseService::reset();
    }

    protected function tearDown(): void
    {
        FirebaseService::reset();
    }

    // ── Singleton tests ────────────────────────────────────────────────────

    public function testThrowsWithoutConfigOnFirstCall(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/config required/');
        FirebaseService::getInstance();
    }

    public function testReturnsSameInstanceOnSubsequentCalls(): void
    {
        $fb1 = $this->makeService();
        $fb2 = FirebaseService::getInstance();
        $this->assertSame($fb1, $fb2);
    }

    public function testResetClearsSingleton(): void
    {
        $this->makeService();
        FirebaseService::reset();

        $this->expectException(\RuntimeException::class);
        FirebaseService::getInstance();
    }

    // ── Database delegation tests ──────────────────────────────────────────

    public function testReadDelegatesToReference(): void
    {
        /** @var Database&MockObject $db */
        $db  = $this->createMock(Database::class);
        $ref = $this->createMock(\Kreait\Firebase\Database\Reference::class);

        $db->expects($this->once())
           ->method('getReference')
           ->with('auctions/test/items')
           ->willReturn($ref);

        $ref->expects($this->once())
            ->method('getValue')
            ->willReturn(['item1' => ['currentBid' => 100]]);

        $fb = $this->makeServiceWithMocks($db, $this->createMock(Auth::class));

        $result = $fb->read('auctions/test/items');
        $this->assertArrayHasKey('item1', $result);
        $this->assertEquals(100, $result['item1']['currentBid']);
    }

    public function testWriteDelegatesToReference(): void
    {
        $db  = $this->createMock(Database::class);
        $ref = $this->createMock(\Kreait\Firebase\Database\Reference::class);

        $db->method('getReference')->willReturn($ref);
        $ref->expects($this->once())->method('set')->with(['status' => 'active']);

        $fb = $this->makeServiceWithMocks($db, $this->createMock(Auth::class));
        $fb->write('auctions/test/meta', ['status' => 'active']);
    }

    public function testPushReturnsGeneratedKey(): void
    {
        $db    = $this->createMock(Database::class);
        $ref   = $this->createMock(\Kreait\Firebase\Database\Reference::class);
        $child = $this->createMock(\Kreait\Firebase\Database\Reference::class);

        $db->method('getReference')->willReturn($ref);
        $ref->method('push')->willReturn($child);
        $child->method('getKey')->willReturn('-NxYz123abc');

        $fb  = $this->makeServiceWithMocks($db, $this->createMock(Auth::class));
        $key = $fb->push('auctions/test/bids', ['bidPrice' => 500]);

        $this->assertEquals('-NxYz123abc', $key);
    }

    public function testDeleteDelegatesToReference(): void
    {
        $db  = $this->createMock(Database::class);
        $ref = $this->createMock(\Kreait\Firebase\Database\Reference::class);

        $db->method('getReference')->willReturn($ref);
        $ref->expects($this->once())->method('remove');

        $fb = $this->makeServiceWithMocks($db, $this->createMock(Auth::class));
        $fb->delete('auctions/test/bids/old');
    }

    // ── Auth tests ─────────────────────────────────────────────────────────

    public function testCreateCustomTokenDelegatesToAuth(): void
    {
        $auth  = $this->createMock(Auth::class);
        $token = $this->createMock(\Kreait\Firebase\Auth\CustomToken::class);

        $auth->expects($this->once())
             ->method('createCustomToken')
             ->with('kirby_abc123', ['role' => 'bidder'])
             ->willReturn($token);

        $token->method('toString')->willReturn('eyJhbGciOi...');

        $fb     = $this->makeServiceWithMocks($this->createMock(Database::class), $auth);
        $result = $fb->createCustomToken('kirby_abc123', ['role' => 'bidder']);

        $this->assertEquals('eyJhbGciOi...', $result);
    }

    public function testRevokeTokensDelegatesToAuth(): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('revokeRefreshTokens')->with('kirby_abc123');

        $fb = $this->makeServiceWithMocks($this->createMock(Database::class), $auth);
        $fb->revokeTokens('kirby_abc123');
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    private function makeService(): FirebaseService
    {
        // Use reflection to inject mocks without a real Firebase connection
        return $this->makeServiceWithMocks(
            $this->createMock(Database::class),
            $this->createMock(Auth::class)
        );
    }

    private function makeServiceWithMocks(Database $db, Auth $auth): FirebaseService
    {
        FirebaseService::reset();

        // We use reflection to bypass the Factory and inject mocks directly
        $ref = new \ReflectionClass(FirebaseService::class);
        $instance = $ref->newInstanceWithoutConstructor();

        $dbProp = $ref->getProperty('database');
        $dbProp->setAccessible(true);
        $dbProp->setValue($instance, $db);

        $authProp = $ref->getProperty('auth');
        $authProp->setAccessible(true);
        $authProp->setValue($instance, $auth);

        $configProp = $ref->getProperty('config');
        $configProp->setAccessible(true);
        $configProp->setValue($instance, ['service_account' => [], 'database_url' => 'https://test.firebaseio.com']);

        $instanceProp = $ref->getProperty('instance');
        $instanceProp->setAccessible(true);
        $instanceProp->setValue(null, $instance);

        return $instance;
    }
}
