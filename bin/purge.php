<?php

declare(strict_types=1);

/**
 * Retention job. Physically deletes every run past the deadline in
 * content/overlays/retention.yaml (7 days from finalisation, or creation for an
 * abandoned run), plus share-token rows whose expiry or revocation time has passed.
 *
 * Intended for cron, not for the public API:
 *
 *   BOARDSIM_DSN=... php bin/purge.php            # apply
 *   php bin/purge.php --dry-run                   # show the cutoff only
 *
 * It prints what it removed, so the cron log doubles as the audit trail an
 * adviser will ask for.
 */

require __DIR__ . '/../src/bootstrap.php';

use BoardSim\Content\OverlayLoader;
use BoardSim\Content\PinnedScenarios;
use BoardSim\Content\ScoringPolicyLoader;
use BoardSim\Domain\Run\FileRunStore;
use BoardSim\Domain\Run\RunService;
use BoardSim\Infrastructure\MysqlRunStore;
use BoardSim\Infrastructure\SchedulerStatus;

$root = dirname(__DIR__);
$dryRun = in_array('--dry-run', $argv, true);

$purgeHeartbeatStatus = 'failed';
$purgeHeartbeatMessage = 'terminated before completion';
register_shutdown_function(static function () use (&$purgeHeartbeatStatus, &$purgeHeartbeatMessage, $root): void {
    SchedulerStatus::record($root, 'purge', $purgeHeartbeatStatus, $purgeHeartbeatMessage);
});
$local = \BoardSim\Infrastructure\EnvFile::bootstrap($root);

$policy = (new ScoringPolicyLoader($root))->load();
$pinned = new PinnedScenarios($root);

$dsn = getenv('BOARDSIM_DSN') ?: ($local['dsn'] ?? '');

if ($dsn === '' || $dsn === false) {
    // Mirrors public/api/index.php: dev uses the file store, production MySQL.
    $store = new FileRunStore($root . '/var/dev-runs.json');
    $shareStore = new \BoardSim\Domain\Share\FileShareStore($root . '/var/dev-shares.json');
    printf("Store: file (%s)\n", 'var/dev-runs.json');
} else {
    $pdo = new PDO(
        (string) $dsn,
        (string) (getenv('BOARDSIM_USER') ?: ($local['user'] ?? '')),
        (string) (getenv('BOARDSIM_PASS') ?: ($local['pass'] ?? '')),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    \BoardSim\Infrastructure\DatabaseHandle::forceUtc($pdo);
    $store = new MysqlRunStore($pdo);
    $shareStore = new \BoardSim\Infrastructure\MysqlShareStore($pdo);
    echo "Store: mysql\n";
}

$service = new RunService(
    $store,
    (new OverlayLoader($root))->load(),
    $policy,
    $pinned->loadAll(),
    $pinned->contentVersion(),
    $pinned->contentSha256(),
    ['hash_chain'],
    null,
    null,
    $root,
    null,
    $shareStore
);

$retention = $service->retention();

printf(
    "%d-day retention deadline (share links: %d days), clock=%s, delete=%s\n",
    $retention['run_retention_days'],
    $retention['share_ttl_days'],
    $retention['clock'],
    $retention['delete_model']
);

if ($dryRun) {
    // Same source the purge uses, so the printed cutoff cannot disagree with what
    // a real run would delete (a naive calendar subtract drifts around DST).
    printf(
        "Dry run. Cutoff would be %s; nothing was deleted.\n",
        \BoardSim\Content\RetentionPolicy::load($root)->cutoff()
    );

    $purgeHeartbeatStatus = 'success';
    $purgeHeartbeatMessage = 'dry run completed';
    exit(0);
}

$result = $service->purgeExpired();

printf("Cutoff %s: purged %d run(s)\n", $result['cutoff_utc'], $result['purged']);
printf("Dead share-token rows purged: %d\n", $result['shares_purged']);

foreach ($result['run_ids'] as $runId) {
    printf("  deleted %s\n", $runId);
}

echo $result['note'], "\n";

$purgeHeartbeatStatus = 'success';
$purgeHeartbeatMessage = sprintf(
    'purged %d run(s), %d dead share-token row(s)',
    $result['purged'],
    $result['shares_purged']
);
