<?php

declare(strict_types=1);

/**
 * MySQL adapter integration smoke test.
 *
 * In-memory verification proves the domain state machine; it cannot prove the
 * things only MySQL does: native TIMESTAMP/DATETIME conversion, foreign keys,
 * unique idempotency constraints, binary-safe canonical text, migration shape
 * and physical retention deletion. This script exercises those adapter edges
 * against a real database. CI creates that database with a MySQL service; a
 * workstation can point BOARDSIM_DSN/BOARDSIM_USER/BOARDSIM_PASS at a scratch
 * schema. Without --require, absence of a DSN is an explicit skip rather than a
 * false pass.
 */

require __DIR__ . '/../src/bootstrap.php';

use BoardSim\Content\BoardChallenges;
use BoardSim\Content\DifficultyViews;
use BoardSim\Content\OverlayLoader;
use BoardSim\Content\PinnedScenarios;
use BoardSim\Content\ScoringPolicyLoader;
use BoardSim\Domain\Run\RunService;
use BoardSim\Infrastructure\DatabaseHandle;
use BoardSim\Infrastructure\EnvFile;
use BoardSim\Infrastructure\MysqlRunStore;
use BoardSim\Infrastructure\MysqlShareStore;

$root = dirname(__DIR__);
$required = in_array('--require', $argv, true);
$local = EnvFile::bootstrap($root);
$config = [
    'dsn' => (string) (getenv('BOARDSIM_DSN') ?: ($local['dsn'] ?? '')),
    'user' => (string) (getenv('BOARDSIM_USER') ?: ($local['user'] ?? '')),
    'pass' => (string) (getenv('BOARDSIM_PASS') ?: ($local['pass'] ?? '')),
];

if ($config['dsn'] === '') {
    echo "SKIP  no BOARDSIM_DSN/config.local.php: MySQL integration not run\n";
    exit($required ? 1 : 0);
}

[$pdo, $error] = DatabaseHandle::connect($config);

if ($pdo === null) {
    fwrite(STDERR, "FAIL  cannot connect to MySQL ({$error})\n");
    exit(1);
}

$passed = 0;
$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$passed, &$failed): void {
    if ($ok) {
        $passed++;
        echo "  PASS  {$label}\n";
        return;
    }

    $failed++;
    echo '  FAIL  ' . $label . ($detail === '' ? '' : " — {$detail}") . "\n";
};

$store = new MysqlRunStore($pdo);
$schema = $store->describe();
$check('the migrated schema is complete', ($schema['schema'] ?? null) === 'ok', (string) ($schema['schema'] ?? 'unknown'));

$timezone = (string) $pdo->query("SELECT @@session.time_zone")->fetchColumn();
$check('the PDO session is pinned to UTC', $timezone === '+00:00', $timezone);

$regulatory = (new OverlayLoader($root))->load();
$pinned = new PinnedScenarios($root);
$policy = (new ScoringPolicyLoader($root))->load();
$service = new RunService(
    $store,
    $regulatory,
    $policy,
    $pinned->loadAll(),
    $pinned->contentVersion(),
    $pinned->contentSha256(),
    ['hash_chain'],
    DifficultyViews::load($root),
    BoardChallenges::load($root),
    $root
);

$runId = null;

try {
    $run = $service->create(['scenario_id' => 'BS-001', 'difficulty' => 'leadership']);
    $runId = (string) $run['run_id'];

    $statement = $pdo->prepare('SELECT created_at FROM runs WHERE run_id = ?');
    $statement->execute([$runId]);
    $rawCreated = (string) $statement->fetchColumn();
    $check('MySQL stores run time in native datetime form', preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $rawCreated) === 1, $rawCreated);

    $hydrated = $store->find($runId);
    $check(
        'run hydration returns canonical ISO UTC',
        is_array($hydrated)
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $hydrated['created_at']) === 1,
        (string) ($hydrated['created_at'] ?? 'missing')
    );

    $key = '11111111-1111-4111-8111-111111111111';
    $first = $service->decide($runId, $key, 'S1', 'A');
    $replay = $service->decide($runId, $key, 'S1', 'A');
    $events = $store->events($runId);

    $check('the MySQL adapter accepts a decision', $first['replayed'] === false);
    $check('idempotent replay does not duplicate the event', $replay['replayed'] === true && count($events) === 1);
    $check(
        'event evidence survives the round trip byte-identically',
        count($events) === 1 && $events[0]['event_sha256'] === $first['event']['event_sha256']
    );

    // Physical retention: age the unfinished run past the seven-day retention deadline and
    // prove the purge compares native MySQL time correctly rather than comparing
    // ISO text with datetime text.
    $pdo->prepare('UPDATE runs SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 8 DAY) WHERE run_id = ?')
        ->execute([$runId]);
    $purged = $service->purgeExpired();
    $check('retention purge physically removes the expired run', in_array($runId, $purged['run_ids'], true), implode(',', $purged['run_ids']));
    $check('the purged run no longer hydrates', $store->find($runId) === null);
    $runId = null;

    $shareStore = new MysqlShareStore($pdo);
    $tokenHash = hash('sha256', 'verify-mysql-' . bin2hex(random_bytes(8)));
    $created = gmdate('Y-m-d\TH:i:s\Z');
    $expires = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
    $shareStore->put($tokenHash, [
        'run_ids' => ['00000000-0000-4000-8000-000000000000'],
        'created_at' => $created,
        'expires_at' => $expires,
        'revoked_at' => null,
    ]);
    $share = $shareStore->find($tokenHash);
    $check(
        'share timestamps round-trip as canonical ISO UTC',
        is_array($share) && $share['created_at'] === $created && $share['expires_at'] === $expires,
        json_encode([$share['created_at'] ?? null, $share['expires_at'] ?? null])
    );
    $removedShares = $shareStore->purgeBefore(gmdate('Y-m-d\TH:i:s\Z', time() + 7200));
    $check('share purge uses real datetime comparison', $removedShares === 1, (string) $removedShares);
} finally {
    if ($runId !== null) {
        try {
            $store->delete($runId);
        } catch (Throwable) {
            // The assertion below reports the real failure; this is best-effort cleanup.
        }
    }
}

printf("\n%d passed, %d failed\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
