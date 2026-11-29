<?php

declare(strict_types=1);

namespace BoardSim\Infrastructure;

/**
 * Boundary conversion between the domain's ISO-8601 UTC strings and MySQL's
 * native date/time representation.
 *
 * The domain and its hashes use `Y-m-d\TH:i:s\Z`. MySQL TIMESTAMP/DATETIME
 * columns do not store that form. Converting exactly once at the adapter edge
 * keeps hydration byte-identical to the in-memory store while letting MySQL use
 * real temporal indexes.
 */
final class MysqlTime
{
    public static function toMysql(string $isoUtc): string
    {
        $timestamp = strtotime($isoUtc);

        if ($timestamp === false) {
            throw new \InvalidArgumentException('Invalid UTC timestamp: ' . $isoUtc);
        }

        return gmdate('Y-m-d H:i:s', $timestamp);
    }

    public static function toIso(mixed $mysqlValue): ?string
    {
        if ($mysqlValue === null || $mysqlValue === '') {
            return null;
        }

        $timestamp = strtotime((string) $mysqlValue);

        if ($timestamp === false) {
            throw new \UnexpectedValueException('Invalid MySQL timestamp: ' . (string) $mysqlValue);
        }

        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
