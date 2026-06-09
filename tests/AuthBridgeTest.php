<?php

declare(strict_types=1);

namespace KirbyFirebase\Tests;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use KirbyFirebase\AuthBridge;
use KirbyFirebase\FirebaseService;
use Kirby\Cms\User;

/**
 * AuthBridgeTest
 *
 * Tests token issuance, UID construction, claim building, and access revocation.
 */
class AuthBridgeTest extends TestCase
{
    private FirebaseService&MockObject $firebase;
    private AuthBridge $bridge;

    protected function setUp(): void
    {
        $this->firebase = $this->createMock(FirebaseService::class);
        $this->bridge   = new AuthBridge($this->firebase);
    }

    // ── UID construction ───────────────────────────────────────────────────

    public function testBuildUidPrefixesKirby(): void
    {
        $user = $this->makeUser('abc123xyz', 'bidder@example.com', 'bidder');
        $uid  = $this->bridge->buildUid($user);
        $this->assertStringStartsWith('kirby_', $uid);
        $this->assertStringContainsString('abc123xyz', $uid);
    }

    public function testBuildUidSanitisesSpecialChars(): void
    {
        $user = $this->makeUser('user@id.test', 'bidder@example.com', 'bidder');
        $uid  = $this->bridge->buildUid($user);
        $this->assertDoesNotMatchRegularExpression('/[^a-zA-Z0-9_\-]/', $uid);
    }

    public function testBuildUidIsUnder128Chars(): void
    {
        $user = $this->makeUser(str_repeat('a', 200), 'bidder@example.com', 'bidder');
        $uid  = $this->bridge->buildUid($user);
        $this->assertLessThanOrEqual(128, strlen($uid));
    }

    // ── Token issuance ─────────────────────────────────────────────────────

    public function testIssueTokenCallsCreateCustomToken(): void
    {
        $user = $this->makeUser('user1', 'bidder@example.com', 'bidder');

        $this->firebase->expects($this->once())
            ->method('createCustomToken')
            ->with(
                $this->stringStartsWith('kirby_'),
                $this->callback(fn($claims) =>
                    $claims['provider']   === 'kirby' &&
                    $claims['kirby_role'] === 'bidder'
                )
            )
            ->willReturn('eyJhbGciOi...');

        $result = $this->bridge->issueToken($user);

        $this->assertEquals('eyJhbGciOi...', $result['token']);
        $this->assertEquals(3600, $result['expires_in']);
        $this->assertArrayHasKey('uid', $result);
    }

    public function testIssueTokenIncludesAuctionIdClaim(): void
    {
        $user = $this->makeUser('user1', 'bidder@example.com', 'bidder');

        $this->firebase->expects($this->once())
            ->method('createCustomToken')
            ->with(
                $this->anything(),
                $this->callback(fn($claims) => $claims['auction_id'] === 'summer-2026')
            )
            ->willReturn('token');

        $this->bridge->issueToken($user, 'summer-2026');
    }

    public function testIssueTokenOmitsAuctionIdClaimWhenNull(): void
    {
        $user = $this->makeUser('user1', 'bidder@example.com', 'bidder');

        $this->firebase->expects($this->once())
            ->method('createCustomToken')
            ->with(
                $this->anything(),
                $this->callback(fn($claims) => !array_key_exists('auction_id', $claims))
            )
            ->willReturn('token');

        $this->bridge->issueToken($user, null);
    }

    // ── Token revocation ───────────────────────────────────────────────────

    public function testRevokeAccessCallsRevokeTokens(): void
    {
        $user = $this->makeUser('user1', 'bidder@example.com', 'bidder');

        $this->firebase->expects($this->once())
            ->method('revokeTokens')
            ->with($this->bridge->buildUid($user));

        $this->bridge->revokeAccess($user);
    }

    // ── ID token verification ──────────────────────────────────────────────

    public function testVerifyIdTokenDelegatesToFirebase(): void
    {
        $verifiedToken = $this->createMock(\Kreait\Firebase\Auth\Token\VerifiedIdToken::class);
        $claims        = $this->createMock(\Lcobucci\JWT\Token\DataSet::class);

        $claims->method('get')->with('sub')->willReturn('kirby_user1');
        $claims->method('all')->willReturn(['sub' => 'kirby_user1', 'kirby_role' => 'bidder']);
        $verifiedToken->method('claims')->willReturn($claims);

        $this->firebase->expects($this->once())
            ->method('verifyIdToken')
            ->with('id-token-string')
            ->willReturn($verifiedToken);

        $result = $this->bridge->verifyIdToken('id-token-string');

        $this->assertEquals('kirby_user1', $result['uid']);
        $this->assertEquals('bidder', $result['claims']['kirby_role']);
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    private function makeUser(string $id, string $email, string $role): User&MockObject
    {
        $user  = $this->createMock(User::class);
        $roleObj = $this->createMock(\Kirby\Cms\Role::class);
        $roleObj->method('id')->willReturn($role);

        $user->method('id')->willReturn($id);
        $user->method('email')->willReturn($email);
        $user->method('name')->willReturn(new class { public function __toString() { return 'Test User'; } });
        $user->method('role')->willReturn($roleObj);

        return $user;
    }
}
