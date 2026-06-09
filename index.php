<?php

/**
 * Kirby Firebase Bridge
 *
 * A fully configurable Kirby CMS plugin that bridges Kirby's built-in
 * user authentication to Firebase Realtime Database.
 *
 * Designed for real-time auction applications with up to 500 concurrent bidders.
 *
 * @package   ianhobbs/kirby-firebase-bridge
 * @version   1.0.0
 * @author    Ian Hobbs <admin@ianhobbsmedia.com>
 * @license   MIT
 */

// ── Autoload dependencies ──────────────────────────────────────────────────

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

// ── Bootstrap: load .env if present ───────────────────────────────────────

$envFile = __DIR__ . '/../../.env';
if (file_exists($envFile) && class_exists('Dotenv\Dotenv')) {
    $dotenv = \Dotenv\Dotenv::createImmutable(dirname($envFile));
    $dotenv->safeLoad();
} elseif (file_exists($envFile)) {
    // Minimal .env parser if vlucas/phpdotenv is not installed
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) continue;
        [$key, $val] = explode('=', $line, 2);
        $_ENV[trim($key)] = $_SERVER[trim($key)] = trim($val, " \t\n\r\0\x0B\"'");
        putenv(trim($key) . '=' . trim($val, " \t\n\r\0\x0B\"'"));
    }
}

// ── Load plugin defaults ───────────────────────────────────────────────────

use KirbyFirebase\FirebaseService;
use KirbyFirebase\StorageStrategy;

// ── Plugin registration ────────────────────────────────────────────────────

\Kirby\Cms\App::plugin('ianhobbs/firebase-bridge', [

    // ── Plugin metadata ───────────────────────────────────────────────────
    'info' => [
        'name'        => 'Kirby Firebase Bridge',
        'description' => 'Real-time Firebase integration for Kirby CMS with auction support',
        'version'     => '1.0.0',
        'author'      => 'Ian Hobbs',
        'link'        => 'https://github.com/ianhobbs/kirby-firebase-bridge',
    ],

    // ── Default options ────────────────────────────────────────────────────
    'options' => require __DIR__ . '/config/defaults.php',

    // ── API routes ─────────────────────────────────────────────────────────
    'api' => [
        'routes' => require __DIR__ . '/api/routes.php',
    ],

    // ── User lifecycle hooks ───────────────────────────────────────────────
    'hooks' => require __DIR__ . '/hooks/user.php',

    // ── Panel sections ─────────────────────────────────────────────────────
    'sections' => [
        'firebase-auction-monitor' => [
            'props' => [
                'auctionId' => fn($auctionId = null) => $auctionId,
                'label'     => fn($label = 'Auction Monitor') => $label,
            ],
        ],
    ],

    // ── Panel fields ───────────────────────────────────────────────────────
    'fields' => [
        'firebase-bid-price' => [
            'props' => [
                'min'      => fn($min = 0.01) => (float)$min,
                'step'     => fn($step = 0.01) => (float)$step,
                'currency' => fn($currency = 'USD') => $currency,
            ],
        ],

        // Reusable storage-backend select — include in any blueprint with:
        //   storage_backend:
        //     extends: fields/storage-backend
        'storage-backend' => [
            'props' => [
                'value'   => fn($value = 'kirby') => $value,
                'default' => fn($default = 'kirby') => $default,
            ],
        ],
    ],

    // ── Panel views (for Kirby 4) ──────────────────────────────────────────
    'areas' => [
        'firebase-bridge' => function () {
            return [
                'label'    => 'Firebase Bridge',
                'icon'     => 'bolt',
                'menu'     => true,
                'link'     => 'firebase-bridge',
                'views'    => [
                    [
                        'pattern' => 'firebase-bridge',
                        'action'  => function () {
                            return [
                                'component' => 'k-plugin-view',
                                'props'     => [
                                    'title'     => 'Firebase Bridge',
                                    'headline'  => 'Firebase Auction Monitor',
                                ],
                            ];
                        },
                    ],
                ],
            ];
        },
    ],

    // ── Plugin boot ───────────────────────────────────────────────────────
    'ready' => function (\Kirby\Cms\App $kirby) {
        $opts = $kirby->option('ianhobbs.firebase-bridge');

        // Validate required config
        if (empty($opts['service_account'])) {
            if ($kirby->option('debug')) {
                throw new \RuntimeException(
                    'KirbyFirebase: FIREBASE_CREDENTIALS is not set. ' .
                    'Add it to your .env or config.php.'
                );
            }
            return; // Silently skip in production to avoid white-screens
        }

        // Resolve service_account: accept JSON string, file path, or array
        $serviceAccount = $opts['service_account'];
        if (is_string($serviceAccount) && str_starts_with(trim($serviceAccount), '{')) {
            $serviceAccount = json_decode($serviceAccount, true);
        } elseif (is_string($serviceAccount) && file_exists($serviceAccount)) {
            $serviceAccount = json_decode(file_get_contents($serviceAccount), true);
        }

        // Boot Firebase singleton
        try {
            FirebaseService::getInstance([
                'service_account' => $serviceAccount,
                'database_url'    => $opts['database_url'],
            ]);
        } catch (\Throwable $e) {
            error_log('[KirbyFirebase] Boot failed: ' . $e->getMessage());
        }

        // Boot StorageStrategy singleton so routes can resolve backends
        StorageStrategy::boot($opts);
    },

]);
