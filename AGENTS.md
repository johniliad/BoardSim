# BoardSim working notes

## Verification

Run these before considering backend/frontend work complete:

```bash
php bin/verify-lint.php
php bin/verify-manifest.php
php bin/content-build.php --check
php bin/verify-migrations.php
php bin/verify-regulatory.php
php bin/verify-scoring.php
php bin/verify-api.php
php bin/verify-http.php
php bin/verify-glossary.php
php bin/verify-ratelimit.php
php bin/verify-contrast.php
php bin/verify-meta.php --require-build
```

Browser smoke, with the dev origin running:

```bash
BOARDSIM_DEV=1 php -S 127.0.0.1:8100 -t public web/dev-router.php
node web/scripts/browser-smoke.mjs --base=http://127.0.0.1:8100
```

`php bin/verify-mysql.php --require` needs a MySQL 8 DSN; on this workstation it normally skips because neither MySQL nor Docker is available. CI exercises it.

## UNC checkout frontend build

This checkout lives under `\\192.168.6.30\jiliad\...`. `npm run build` directly in `web/` can fail because npm/CMD or Rollup/Vite resolve UNC paths incorrectly. On this workstation the share is already mapped as `Z:`; running `npm.cmd run build` from `Z:\Work\LLM Apps\BoardSim\web` succeeds. If no mapped drive is available, copy the front-end tree to a local temporary directory, build there, copy only the resulting `public/app` back, and run `php bin/verify-meta.php --require-build`.

Do not copy `public/app` into itself; `verify-meta.php` now fails unexpected nested directories because they would be packaged.

## Deployment constraint

Production is shell-less. Migrations and purge/monitoring are applied by cPanel cron entries generated into `build/deploy/*/cron.txt`; do not tell the user to run PHP on the server. `install.sql` is for fresh schemas/manual recovery only, not for pasting into the existing production database.
