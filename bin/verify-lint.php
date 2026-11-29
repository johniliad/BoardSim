<?php

declare(strict_types=1);

/**
 * Syntax-check every PHP file, so a parse error cannot hide in a code path that
 * the assertion suites never instantiate (which is exactly how a broken
 * MysqlRunStore stayed green: tests use in-memory stores, and the adapter is only
 * loaded on a MySQL host).
 *
 * Usage: php bin/verify-lint.php
 */

$root = dirname(__DIR__);
$directories = ['src', 'bin', 'tools', 'public', 'deploy'];
$failures = 0;

foreach ($directories as $directory) {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        $path = $file->getPathname();
        $output = (string) shell_exec(
            escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1'
        );

        if (str_contains($output, 'No syntax errors')) {
            continue;
        }

        $failures++;
        printf("%s\n", trim($output));
    }
}

// Native MySQL prepared statements treat every occurrence of a named placeholder
// as a distinct positional parameter, so reusing one inside a single statement
// binds too few values and throws SQLSTATE[HY093] only on a real MySQL host —
// exactly the class of bug the in-memory test stores cannot surface.
$paramFailures = 0;

foreach ($directories as $directory) {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        $source = (string) file_get_contents($file->getPathname());
        preg_match_all("/'([^']*)'/s", $source, $strings);

        foreach ($strings[1] as $string) {
            if (!preg_match('/^\s*(INSERT|UPDATE|DELETE|SELECT)/i', $string)) {
                continue;
            }

            preg_match_all('/:([a-z_][a-z0-9_]*)/i', $string, $params);
            $counts = array_count_values($params[1]);

            foreach ($counts as $name => $count) {
                if ($count < 2) {
                    continue;
                }

                $paramFailures++;
                printf(
                    "%s: named placeholder :%s used %dx in one statement (native MySQL prepares reject this)\n",
                    $file->getPathname(),
                    $name,
                    $count
                );
            }
        }
    }
}

printf(
    "lint: %s\n",
    $failures + $paramFailures === 0
        ? 'PASS — every PHP file parses, no reused named placeholders'
        : ($failures + $paramFailures) . ' problem(s) to fix'
);
exit($failures + $paramFailures === 0 ? 0 : 1);