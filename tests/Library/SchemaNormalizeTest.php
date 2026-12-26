<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Schema\SchemaDump;
use PHPUnit\Framework\TestCase;

final class SchemaNormalizeTest extends TestCase
{
    private const string AS_EMITTED =
        '    CONSTRAINT ck_scrape_run_events_event_type CHECK (((event_type)::text = ANY '
        . "((ARRAY['started'::character varying, 'failed'::character varying])::text[])))";
    private const string AS_REDEPARSED =
        '    CONSTRAINT ck_scrape_run_events_event_type CHECK (((event_type)::text = ANY '
        . "(ARRAY[('started'::character varying)::text, ('failed'::character varying)::text])))";

    public function testTheTwoDeparsingsOfOneCheckConverge(): void
    {
        self::assertSame(
            $this->normalize(self::AS_EMITTED),
            $this->normalize(self::AS_REDEPARSED),
            'the gate would report a permanent false positive',
        );
    }

    public function testAChangedValueStillDiffers(): void
    {
        $extraValue = str_replace(
            "'failed'::character varying",
            "'failed'::character varying, 'reaped'::character varying",
            self::AS_REDEPARSED,
        );

        self::assertNotSame($this->normalize(self::AS_EMITTED), $this->normalize($extraValue));
    }

    public function testAChangedElementTypeStillDiffers(): void
    {
        $retyped = str_replace('character varying', 'text', self::AS_EMITTED);

        self::assertNotSame($this->normalize(self::AS_EMITTED), $this->normalize($retyped));
    }

    public function testAChangedArrayCastStillDiffers(): void
    {
        $retyped = str_replace('::text[]', '::character varying[]', self::AS_EMITTED);

        self::assertNotSame($this->normalize(self::AS_EMITTED), $this->normalize($retyped));
    }

    public function testAnUnrelatedColumnCastIsLeftAlone(): void
    {
        $line = "CONSTRAINT ck_x CHECK (((a)::text <> ''::text))";

        self::assertSame($line, $this->normalize($line));
    }

    public function testPsqlMetaCommandsAreDropped(): void
    {
        $dump = "\\restrict abc123\nCREATE TABLE public.t (id integer);\n\\unrestrict abc123\n";

        self::assertSame('CREATE TABLE public.t (id integer);', $this->normalize($dump));
    }

    public function testThePgDumpVersionHeaderIsDropped(): void
    {
        $dump = "-- Dumped by pg_dump version 16.13 (Debian)\nCREATE TABLE public.t (id integer);";

        self::assertSame('CREATE TABLE public.t (id integer);', $this->normalize($dump));
    }

    public function testTheServersColumnStampsAreDroppedButRealOptionsStay(): void
    {
        $stamp = "ALTER TABLE ONLY public.t ALTER COLUMN id SET (pg_attver=26710560);\n";
        $option = 'ALTER TABLE ONLY public.t ALTER COLUMN id SET (n_distinct=5);';

        self::assertSame($option, $this->normalize($stamp . $stamp . $option));
    }

    public function testADumpThatCannotBeNormalisedIsAnError(): void
    {
        $limit = ini_set('pcre.backtrack_limit', '1');
        $jit = ini_set('pcre.jit', '0');
        self::assertIsString($limit);
        self::assertIsString($jit);

        try {
            $this->expectExceptionMessageIsOrContains('Could not normalise the schema dump: Backtrack limit exhausted');
            SchemaDump::normalize(self::AS_EMITTED);
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
            ini_set('pcre.jit', $jit);
        }
    }

    private function normalize(string $input): string
    {
        return trim(SchemaDump::normalize($input));
    }
}
