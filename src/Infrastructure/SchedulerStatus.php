<?php

declare(strict_types=1);

namespace BoardSim\Infrastructure;

/**
 * File-backed scheduler heartbeat for shell-less hosting.
 *
 * cPanel cron can execute PHP and append to a log, but nobody may read that log.
 * These tiny JSON heartbeats give /v1/health an operational fact it can expose:
 * when migrate/purge/verify last completed and whether the last run failed. The
 * files contain no secrets and no participant data.
 */
final class SchedulerStatus
{
    private const JOBS = ['migrate', 'purge', 'verify'];
    private const STALE_AFTER_SECONDS = 129600; // 36 hours for daily jobs

    public static function record(string $projectRoot, string $job, string $status, string $message = ''): void
    {
        // A development checkout must not accumulate operational state merely
        // because somebody ran a verification locally. Stamped deployment
        // artefacts carry release.json; that is the boundary.
        if (!is_file(rtrim($projectRoot, '/') . '/release.json')) {
            return;
        }

        try {
            $directory = rtrim($projectRoot, '/') . '/var/scheduler';

            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                return;
            }

            $payload = [
                'job' => $job,
                'status' => $status,
                'at' => gmdate('Y-m-d\TH:i:s\Z'),
                'message' => substr(str_replace(["\r", "\n"], ' ', $message), 0, 180),
            ];

            file_put_contents(
                $directory . '/' . preg_replace('/[^a-z0-9_-]+/i', '-', $job) . '.json',
                json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            );
        } catch (\Throwable) {
            // Scheduler evidence must never become the reason migration or purge failed.
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function summarize(string $projectRoot, ?string $releaseBuiltAt = null): array
    {
        $jobs = [];
        $worst = 'ok';
        $releaseAge = $releaseBuiltAt === null ? null : time() - (int) strtotime($releaseBuiltAt);

        foreach (self::JOBS as $job) {
            $path = rtrim($projectRoot, '/') . '/var/scheduler/' . $job . '.json';
            $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

            if (!is_array($decoded)) {
                $state = 'never';
                $jobs[$job] = [
                    'state' => $state,
                    'last_status' => null,
                    'last_run_at' => null,
                    'age_seconds' => null,
                    'message' => null,
                ];
            } else {
                $at = (string) ($decoded['at'] ?? '');
                $age = $at === '' ? null : time() - (int) strtotime($at);
                $last = (string) ($decoded['status'] ?? 'unknown');
                $state = match (true) {
                    $last === 'failed' => 'failed',
                    $age === null => 'unknown',
                    $age > self::STALE_AFTER_SECONDS => 'stale',
                    default => 'ok',
                };
                $jobs[$job] = [
                    'state' => $state,
                    'last_status' => $last,
                    'last_run_at' => $at === '' ? null : $at,
                    'age_seconds' => $age,
                    'message' => (string) ($decoded['message'] ?? ''),
                ];
            }

            // A release less than 36 hours old is allowed one cron window before
            // a missing heartbeat counts against readiness.
            if ($state === 'never') {
                $state = $releaseAge !== null && $releaseAge > self::STALE_AFTER_SECONDS ? 'stale' : 'pending';
                $jobs[$job]['state'] = $state;
            }

            if (in_array($state, ['failed', 'stale'], true)) {
                $worst = 'attention';
            } elseif ($state !== 'ok' && $worst === 'ok') {
                $worst = 'pending';
            }
        }

        return [
            'status' => $worst,
            'stale_after_seconds' => self::STALE_AFTER_SECONDS,
            'jobs' => $jobs,
        ];
    }
}
