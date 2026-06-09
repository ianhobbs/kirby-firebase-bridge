#!/usr/bin/env php
<?php

/**
 * FirebaseMCP — Model Context Protocol server for Firebase Realtime Database
 *
 * Exposes Firebase RTDB operations as MCP tools.
 * Run as a stdio MCP server:
 *
 *   php mcp/firebase-mcp.php
 *
 * Add to .mcp.json:
 *   {
 *     "mcpServers": {
 *       "firebase": {
 *         "command": "php",
 *         "args": ["/path/to/plugin/mcp/firebase-mcp.php"],
 *         "env": {
 *           "FIREBASE_CREDENTIALS": "/path/to/service-account.json",
 *           "FIREBASE_DATABASE_URL": "https://project-default-rtdb.firebaseio.com"
 *         }
 *       }
 *     }
 *   }
 */

declare(strict_types=1);

// ── Load plugin vendor autoloader ─────────────────────────────────────────

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (!file_exists($autoload)) {
    fwrite(STDERR, "FirebaseMCP: Run `composer install` in the plugin root first.\n");
    exit(1);
}
require $autoload;

// ── Resolve credentials ────────────────────────────────────────────────────

$credEnv = getenv('FIREBASE_CREDENTIALS') ?: null;
$dbUrl   = getenv('FIREBASE_DATABASE_URL') ?: null;

if (!$credEnv || !$dbUrl) {
    fwrite(STDERR, "FirebaseMCP: FIREBASE_CREDENTIALS and FIREBASE_DATABASE_URL are required.\n");
    exit(1);
}

$serviceAccount = str_starts_with(trim($credEnv), '{')
    ? json_decode($credEnv, true)
    : (file_exists($credEnv) ? json_decode(file_get_contents($credEnv), true) : null);

if (!$serviceAccount) {
    fwrite(STDERR, "FirebaseMCP: Could not parse FIREBASE_CREDENTIALS.\n");
    exit(1);
}

use Kreait\Firebase\Factory;

$factory  = (new Factory())->withServiceAccount($serviceAccount)->withDatabaseUri($dbUrl);
$database = $factory->createDatabase();
$auth     = $factory->createAuth();

// ── Run server ─────────────────────────────────────────────────────────────

$server = new FirebaseMcpServer($database, $auth);
$server->run();

// ── Server implementation ──────────────────────────────────────────────────

class FirebaseMcpServer
{
    private \Kreait\Firebase\Database $db;
    private \Kreait\Firebase\Auth $auth;

    public function __construct(\Kreait\Firebase\Database $db, \Kreait\Firebase\Auth $auth)
    {
        $this->db   = $db;
        $this->auth = $auth;
    }

    public function run(): void
    {
        while (($line = fgets(STDIN)) !== false) {
            $line = trim($line);
            if ($line === '') continue;

            $req      = json_decode($line, true);
            if (!$req) continue;

            $response = $this->handle($req);
            echo json_encode($response) . "\n";
            fflush(STDOUT);
        }
    }

    private function handle(array $req): array
    {
        $id     = $req['id']     ?? null;
        $method = $req['method'] ?? '';
        $params = $req['params'] ?? [];

        try {
            $result = match ($method) {
                'initialize'  => $this->initialize(),
                'tools/list'  => $this->toolsList(),
                'tools/call'  => $this->toolsCall($params),
                default       => throw new \RuntimeException("Unknown method: {$method}"),
            };
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (\Throwable $e) {
            return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32603, 'message' => $e->getMessage()]];
        }
    }

    private function initialize(): array
    {
        return [
            'protocolVersion' => '2024-11-05',
            'capabilities'    => ['tools' => new \stdClass()],
            'serverInfo'      => ['name' => 'firebase-mcp', 'version' => '1.0.0'],
        ];
    }

    private function toolsList(): array
    {
        return ['tools' => [
            [
                'name'        => 'firebase_read',
                'description' => 'Read data from a Firebase RTDB path.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['path' => ['type' => 'string', 'description' => 'RTDB path, e.g. auctions/2026-summer/items']],
                    'required'   => ['path'],
                ],
            ],
            [
                'name'        => 'firebase_write',
                'description' => 'Write (set) data at a Firebase RTDB path. Overwrites existing data.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path' => ['type' => 'string'],
                        'data' => ['description' => 'Data to write (any JSON value)'],
                    ],
                    'required'   => ['path', 'data'],
                ],
            ],
            [
                'name'        => 'firebase_update',
                'description' => 'Partial-update (patch) data at a Firebase RTDB path.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path' => ['type' => 'string'],
                        'data' => ['type' => 'object', 'description' => 'Key-value pairs to merge'],
                    ],
                    'required'   => ['path', 'data'],
                ],
            ],
            [
                'name'        => 'firebase_push',
                'description' => 'Push a new child node (auto-ID) and return the generated key.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path' => ['type' => 'string'],
                        'data' => ['description' => 'Data for the new child'],
                    ],
                    'required'   => ['path', 'data'],
                ],
            ],
            [
                'name'        => 'firebase_delete',
                'description' => 'Delete a node from Firebase RTDB.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['path' => ['type' => 'string']],
                    'required'   => ['path'],
                ],
            ],
            [
                'name'        => 'firebase_get_auction',
                'description' => 'Get the full state of an auction: meta + items + recent bids.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'auction_id'  => ['type' => 'string'],
                        'bid_limit'   => ['type' => 'integer', 'default' => 20],
                    ],
                    'required'   => ['auction_id'],
                ],
            ],
            [
                'name'        => 'firebase_place_bid',
                'description' => 'Place a bid on an auction item via atomic RTDB transaction.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'auction_id' => ['type' => 'string'],
                        'object_id'  => ['type' => 'string'],
                        'bid_price'  => ['type' => 'number'],
                        'user_id'    => ['type' => 'string', 'description' => 'Firebase UID'],
                    ],
                    'required'   => ['auction_id', 'object_id', 'bid_price', 'user_id'],
                ],
            ],
            [
                'name'        => 'firebase_set_auction_status',
                'description' => 'Set auction status: pending | active | closed | cancelled.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'auction_id' => ['type' => 'string'],
                        'status'     => ['type' => 'string', 'enum' => ['pending', 'active', 'closed', 'cancelled']],
                    ],
                    'required'   => ['auction_id', 'status'],
                ],
            ],
            [
                'name'        => 'firebase_create_custom_token',
                'description' => 'Create a Firebase custom auth token for a given UID.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'uid'    => ['type' => 'string'],
                        'claims' => ['type' => 'object', 'description' => 'Optional extra JWT claims'],
                    ],
                    'required'   => ['uid'],
                ],
            ],
            [
                'name'        => 'firebase_health',
                'description' => 'Check Firebase RTDB connectivity.',
                'inputSchema' => ['type' => 'object', 'properties' => []],
            ],
        ]];
    }

    private function toolsCall(array $params): array
    {
        $name = $params['name']      ?? '';
        $args = $params['arguments'] ?? [];

        $result = match ($name) {
            'firebase_read'               => $this->read($args),
            'firebase_write'              => $this->write($args),
            'firebase_update'             => $this->update($args),
            'firebase_push'               => $this->push($args),
            'firebase_delete'             => $this->delete($args),
            'firebase_get_auction'        => $this->getAuction($args),
            'firebase_place_bid'          => $this->placeBid($args),
            'firebase_set_auction_status' => $this->setAuctionStatus($args),
            'firebase_create_custom_token'=> $this->createCustomToken($args),
            'firebase_health'             => $this->health(),
            default                       => throw new \RuntimeException("Unknown tool: {$name}"),
        };

        return ['content' => [['type' => 'text', 'text' => json_encode($result, JSON_PRETTY_PRINT)]]];
    }

    // ── RTDB operations ────────────────────────────────────────────────────

    private function read(array $args): mixed
    {
        return $this->db->getReference($args['path'])->getValue();
    }

    private function write(array $args): array
    {
        $this->db->getReference($args['path'])->set($args['data']);
        return ['success' => true, 'path' => $args['path']];
    }

    private function update(array $args): array
    {
        $this->db->getReference($args['path'])->update($args['data']);
        return ['success' => true, 'path' => $args['path']];
    }

    private function push(array $args): array
    {
        $ref = $this->db->getReference($args['path'])->push($args['data']);
        return ['success' => true, 'key' => $ref->getKey()];
    }

    private function delete(array $args): array
    {
        $this->db->getReference($args['path'])->remove();
        return ['success' => true, 'path' => $args['path']];
    }

    private function getAuction(array $args): array
    {
        $id    = $args['auction_id'];
        $limit = (int)($args['bid_limit'] ?? 20);

        $meta  = $this->db->getReference("auctions/{$id}/meta")->getValue()  ?? [];
        $items = $this->db->getReference("auctions/{$id}/items")->getValue() ?? [];
        $bids  = $this->db->getReference("auctions/{$id}/bids")->getValue()  ?? [];

        // Sort bids by index desc, limit
        usort($bids, fn($a, $b) => ($b['index'] ?? 0) <=> ($a['index'] ?? 0));
        $bids = array_slice($bids, 0, $limit);

        return ['meta' => $meta, 'items' => $items, 'recent_bids' => $bids];
    }

    private function placeBid(array $args): array
    {
        $auctionId = $args['auction_id'];
        $objectId  = $args['object_id'];
        $bidPrice  = (float)$args['bid_price'];
        $userId    = $args['user_id'];
        $itemPath  = "auctions/{$auctionId}/items/{$objectId}";
        $result    = ['success' => false, 'message' => '', 'index' => -1];

        $this->db->getReference($itemPath)->transaction(function ($current) use (
            $bidPrice, $userId, $auctionId, $objectId, &$result
        ) {
            $current = $current ?? ['currentBid' => 0, 'highBidder' => null, 'bidCount' => 0];

            if ($bidPrice <= ($current['currentBid'] ?? 0)) {
                $result['message'] = 'Bid does not exceed current high bid.';
                return $current;
            }

            $newIndex = ($current['bidCount'] ?? 0) + 1;
            $this->db->getReference("auctions/{$auctionId}/bids")->push([
                'objectID'  => $objectId,
                'bidPrice'  => $bidPrice,
                'userID'    => $userId,
                'index'     => $newIndex,
                'auctionID' => $auctionId,
                'placedAt'  => time(),
            ]);

            $result = ['success' => true, 'message' => 'Bid accepted.', 'index' => $newIndex];

            return ['currentBid' => $bidPrice, 'highBidder' => $userId, 'bidCount' => $newIndex];
        });

        return $result;
    }

    private function setAuctionStatus(array $args): array
    {
        $id     = $args['auction_id'];
        $status = $args['status'];
        $this->db->getReference("auctions/{$id}/meta")->update([
            'status'    => $status,
            'updatedAt' => time(),
        ]);
        return ['success' => true, 'auction_id' => $id, 'status' => $status];
    }

    private function createCustomToken(array $args): array
    {
        $token = $this->auth->createCustomToken($args['uid'], $args['claims'] ?? [])->toString();
        return ['token' => $token, 'uid' => $args['uid'], 'expires_in' => 3600];
    }

    private function health(): array
    {
        try {
            $this->db->getReference('.info/connected')->getValue();
            return ['connected' => true];
        } catch (\Throwable $e) {
            return ['connected' => false, 'error' => $e->getMessage()];
        }
    }
}
