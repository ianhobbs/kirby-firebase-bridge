# Kirby CMS Users Guide

This guide explains how to install and configure the Kirby Firebase Bridge
for Kirby sites. It is written for Kirby administrators and panel users.

Installation

1. Copy the plugin files into `site/plugins/` or install via Composer.
2. Ensure `config/defaults.php` values are overridden in
   `site/config/config.php` where appropriate.

Configuration (examples)

Minimal Firebase example (site/config/config.php):

```php
'ianhobbs.firebase-bridge' => [
    'provider' => 'firebase',
    'service_account' => getenv('FIREBASE_CREDENTIALS'),
    'database_url' => getenv('FIREBASE_DATABASE_URL'),
]
```

Switching to Supabase

Set the provider to `supabase` and provide Supabase-specific env vars. For
example:

```php
'ianhobbs.firebase-bridge' => [
    'provider' => 'supabase',
    // SUPABASE_URL, SUPABASE_KEY, etc. (set in env)
]
```

Notes:
- The codebase is organized around Firebase by default. Enabling Supabase
  requires you to provide compatible endpoints and credentials and may
  require swapping in Supabase-specific implementations for realtime
  synchronization and auth.
- Store secrets in environment variables in production.

Panel integration and .yml examples

You can expose plugin settings or quick actions in the Panel by adding a
blueprint or panel field. An example panel field is provided at
`panel/fields/firebase.yml`. To use it in a site blueprint, import or
reference it like this (example `site/blueprints/site.yml`):

```yml
title: Site
fields:
  firebase_settings:
    label: Firebase Settings
    type: fields
    includes:
      - panel/fields/firebase
```

If you prefer a standalone blueprint file for plugin settings, create
`site/blueprints/plugin.firebase.yml` and include the fields shown in
`panel/fields/firebase.yml`.

Where to put files
- Plugin config overrides: `site/config/config.php`
- Blueprints: `site/blueprints/`
- Panel fields / custom panel files: `panel/fields/` or `site/snippets/`

Support & troubleshooting

- Check Kirby logs (`site/storage/logs`) when auth or realtime errors
  occur.
- Verify env vars are loaded in PHP (e.g., via `getenv()`).
