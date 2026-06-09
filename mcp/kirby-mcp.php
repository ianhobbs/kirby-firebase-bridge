#!/usr/bin/env php
<?php

/**
 * KirbyMCP — Model Context Protocol server for Kirby CMS
 *
 * Exposes Kirby content, pages, users, and files as MCP tools.
 * Run as a stdio MCP server:
 *
 *   php mcp/kirby-mcp.php
 *
 * Add to claude_desktop_config.json or .mcp.json:
 *   {
 *     "mcpServers": {
 *       "kirby": {
 *         "command": "php",
 *         "args": ["/path/to/plugin/mcp/kirby-mcp.php"],
 *         "env": { "KIRBY_ROOT": "/path/to/kirby/site" }
 *       }
 *     }
 *   }
 */

declare(strict_types=1);

// ── Bootstrap Kirby ────────────────────────────────────────────────────────

$kirbyRoot = getenv('KIRBY_ROOT') ?: dirname(__DIR__, 3);

if (!file_exists($kirbyRoot . '/kirby/bootstrap.php')) {
    fwrite(STDERR, "KirbyMCP: Kirby not found at {$kirbyRoot}\n");
    exit(1);
}

require $kirbyRoot . '/kirby/bootstrap.php';

$kirby = new \Kirby\Cms\App([
    'roots' => ['index' => $kirbyRoot],
]);

// ── MCP stdio transport ────────────────────────────────────────────────────

$server = new KirbyMcpServer($kirby);
$server->run();

// ── Server implementation ──────────────────────────────────────────────────

class KirbyMcpServer
{
    private \Kirby\Cms\App $kirby;
    private string $serverName    = 'kirby-mcp';
    private string $serverVersion = '1.0.0';

    public function __construct(\Kirby\Cms\App $kirby)
    {
        $this->kirby = $kirby;
    }

    public function run(): void
    {
        while (($line = fgets(STDIN)) !== false) {
            $line = trim($line);
            if ($line === '') continue;

            $request = json_decode($line, true);
            if (!$request) continue;

            $response = $this->handle($request);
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
                'initialize'        => $this->initialize($params),
                'tools/list'        => $this->toolsList(),
                'tools/call'        => $this->toolsCall($params),
                'resources/list'    => $this->resourcesList(),
                'resources/read'    => $this->resourcesRead($params),
                default             => throw new \RuntimeException("Unknown method: {$method}"),
            };
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (\Throwable $e) {
            return [
                'jsonrpc' => '2.0',
                'id'      => $id,
                'error'   => ['code' => -32603, 'message' => $e->getMessage()],
            ];
        }
    }

    // ── MCP protocol methods ───────────────────────────────────────────────

    private function initialize(array $params): array
    {
        return [
            'protocolVersion' => '2024-11-05',
            'capabilities'    => ['tools' => new \stdClass(), 'resources' => new \stdClass()],
            'serverInfo'      => ['name' => $this->serverName, 'version' => $this->serverVersion],
        ];
    }

    private function toolsList(): array
    {
        return ['tools' => [
            [
                'name'        => 'kirby_get_page',
                'description' => 'Retrieve a Kirby page by URI, including all fields.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['uri' => ['type' => 'string', 'description' => 'Page URI, e.g. auctions/summer-2026']],
                    'required'   => ['uri'],
                ],
            ],
            [
                'name'        => 'kirby_list_pages',
                'description' => 'List child pages under a parent URI.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'parent' => ['type' => 'string', 'description' => 'Parent page URI (empty = site root)'],
                        'limit'  => ['type' => 'integer', 'default' => 50],
                    ],
                ],
            ],
            [
                'name'        => 'kirby_get_auction_items',
                'description' => 'Get all auction item pages with their Kirby content fields.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['auction_page_uri' => ['type' => 'string']],
                    'required'   => ['auction_page_uri'],
                ],
            ],
            [
                'name'        => 'kirby_list_users',
                'description' => 'List Kirby users (admin only). Returns id, email, role.',
                'inputSchema' => ['type' => 'object', 'properties' => ['role' => ['type' => 'string']]],
            ],
            [
                'name'        => 'kirby_get_user',
                'description' => 'Get a single Kirby user by email or ID.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['identifier' => ['type' => 'string', 'description' => 'Email address or user ID']],
                    'required'   => ['identifier'],
                ],
            ],
            [
                'name'        => 'kirby_site_info',
                'description' => 'Return basic Kirby site metadata (title, URL, language).',
                'inputSchema' => ['type' => 'object', 'properties' => []],
            ],
        ]];
    }

    private function toolsCall(array $params): array
    {
        $name  = $params['name']      ?? '';
        $args  = $params['arguments'] ?? [];

        $result = match ($name) {
            'kirby_get_page'          => $this->getPage($args),
            'kirby_list_pages'        => $this->listPages($args),
            'kirby_get_auction_items' => $this->getAuctionItems($args),
            'kirby_list_users'        => $this->listUsers($args),
            'kirby_get_user'          => $this->getUser($args),
            'kirby_site_info'         => $this->siteInfo(),
            default                   => throw new \RuntimeException("Unknown tool: {$name}"),
        };

        return ['content' => [['type' => 'text', 'text' => json_encode($result, JSON_PRETTY_PRINT)]]];
    }

    private function resourcesList(): array
    {
        return ['resources' => [
            ['uri' => 'kirby://pages', 'name' => 'All Kirby pages', 'mimeType' => 'application/json'],
            ['uri' => 'kirby://users', 'name' => 'All Kirby users', 'mimeType' => 'application/json'],
        ]];
    }

    private function resourcesRead(array $params): array
    {
        $uri = $params['uri'] ?? '';
        $content = match ($uri) {
            'kirby://pages' => json_encode($this->listPages(['limit' => 200])),
            'kirby://users' => json_encode($this->listUsers([])),
            default         => throw new \RuntimeException("Unknown resource: {$uri}"),
        };
        return ['contents' => [['uri' => $uri, 'mimeType' => 'application/json', 'text' => $content]]];
    }

    // ── Tool implementations ───────────────────────────────────────────────

    private function getPage(array $args): array
    {
        $page = $this->kirby->page($args['uri'] ?? '');
        if (!$page) {
            throw new \RuntimeException("Page not found: " . ($args['uri'] ?? ''));
        }

        $fields = [];
        foreach ($page->content()->fields() as $key => $field) {
            $fields[$key] = $field->value();
        }

        return [
            'id'       => $page->id(),
            'uri'      => $page->uri(),
            'title'    => (string)$page->title(),
            'status'   => $page->status(),
            'template' => $page->template()->name(),
            'fields'   => $fields,
            'url'      => $page->url(),
        ];
    }

    private function listPages(array $args): array
    {
        $parent = $args['parent'] ?? '';
        $limit  = (int)($args['limit'] ?? 50);

        $collection = $parent
            ? ($this->kirby->page($parent)?->children() ?? $this->kirby->site()->children())
            : $this->kirby->site()->children();

        return $collection->limit($limit)->map(fn($p) => [
            'id'       => $p->id(),
            'uri'      => $p->uri(),
            'title'    => (string)$p->title(),
            'status'   => $p->status(),
            'template' => $p->template()->name(),
            'url'      => $p->url(),
        ])->values();
    }

    private function getAuctionItems(array $args): array
    {
        $parent = $this->kirby->page($args['auction_page_uri'] ?? '');
        if (!$parent) {
            throw new \RuntimeException("Auction page not found.");
        }

        return $parent->children()->map(function ($item) {
            $fields = [];
            foreach ($item->content()->fields() as $key => $field) {
                $fields[$key] = $field->value();
            }
            return ['id' => $item->id(), 'uri' => $item->uri(), 'fields' => $fields];
        })->values();
    }

    private function listUsers(array $args): array
    {
        $users = $this->kirby->users();
        if (!empty($args['role'])) {
            $users = $users->filterBy('role', $args['role']);
        }
        return $users->map(fn($u) => [
            'id'    => $u->id(),
            'email' => $u->email(),
            'name'  => (string)$u->name(),
            'role'  => $u->role()->id(),
        ])->values();
    }

    private function getUser(array $args): array
    {
        $id   = $args['identifier'] ?? '';
        $user = str_contains($id, '@')
            ? $this->kirby->users()->findBy('email', $id)
            : $this->kirby->user($id);

        if (!$user) {
            throw new \RuntimeException("User not found: {$id}");
        }
        return ['id' => $user->id(), 'email' => $user->email(), 'name' => (string)$user->name(), 'role' => $user->role()->id()];
    }

    private function siteInfo(): array
    {
        $site = $this->kirby->site();
        return [
            'title'   => (string)$site->title(),
            'url'     => $this->kirby->url(),
            'version' => $this->kirby->version(),
        ];
    }
}
