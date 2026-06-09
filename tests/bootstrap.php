<?php

/**
 * PHPUnit bootstrap for kirby-firebase-bridge tests.
 *
 * Sets up autoloading and resets singletons before each test file.
 * Run: ./vendor/bin/phpunit --testdox
 */

require_once __DIR__ . '/../vendor/autoload.php';

// ── Test environment ───────────────────────────────────────────────────────

putenv('FIREBASE_CREDENTIALS=' . json_encode([
    'type'                        => 'service_account',
    'project_id'                  => 'test-project',
    'private_key_id'              => 'test-key-id',
    'private_key'                 => "-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEA0Z3VS5JJcds3xHn...\n-----END RSA PRIVATE KEY-----\n",
    'client_email'                => 'test@test-project.iam.gserviceaccount.com',
    'client_id'                   => '123456789',
    'auth_uri'                    => 'https://accounts.google.com/o/oauth2/auth',
    'token_uri'                   => 'https://oauth2.googleapis.com/token',
    'auth_provider_x509_cert_url' => 'https://www.googleapis.com/oauth2/v1/certs',
    'client_x509_cert_url'        => 'https://www.googleapis.com/robot/v1/metadata/x509/test',
]));

putenv('FIREBASE_DATABASE_URL=https://test-project-default-rtdb.firebaseio.com');
putenv('FIREBASE_DEBUG=true');

// Reset FirebaseService singleton between tests
register_shutdown_function(fn() => KirbyFirebase\FirebaseService::reset());
