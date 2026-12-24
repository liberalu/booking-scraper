<?php

declare(strict_types=1);

namespace App\Schema;

use RuntimeException;

final class SchemaDump
{
    /**
     * Drops what differs between two `pg_dump` runs without the schema differing:
     * psql meta-commands, version headers, and the two ways PostgreSQL renders
     * one `= ANY (ARRAY[…])` CHECK. The patterns are deliberately exact — a
     * broader "strip casts" would hide real type changes.
     */
    public static function normalize(string $dump): string
    {
        $normalized = preg_replace(
            [
                '/^(?:\\\\(?:un)?restrict |-- Dumped from database version |-- Dumped by pg_dump version ).*(?:\n|\z)/m',
                '/ANY \(\(ARRAY\[(.*)\]\)::text\[\]\)/',
                "/\('([^'\n]*)'::character varying\)::text/",
            ],
            ['', 'ANY (ARRAY[$1])', "'$1'::character varying"],
            $dump,
        );

        return $normalized ?? throw new RuntimeException('Could not normalise the schema dump: ' . preg_last_error_msg());
    }
}
