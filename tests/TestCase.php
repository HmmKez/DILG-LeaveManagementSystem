<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Front-end assets are not built in the test environment.
        $this->withoutVite();

        $this->addMysqlFunctionsToSqlite();
    }

    /**
     * Production runs on MySQL and some queries use MySQL functions in raw SQL.
     * The test suite runs on in-memory SQLite, so provide the same functions there.
     */
    private function addMysqlFunctionsToSqlite(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return;
        }

        $pdo = DB::connection()->getPdo();
        $part = fn (string $format) => fn ($value) => $value === null ? null : (int) date($format, strtotime((string) $value));

        $pdo->sqliteCreateFunction('YEAR', $part('Y'), 1);
        $pdo->sqliteCreateFunction('MONTH', $part('n'), 1);
        $pdo->sqliteCreateFunction('DAY', $part('j'), 1);
        $pdo->sqliteCreateFunction('GREATEST', fn (...$values) => max($values));
        $pdo->sqliteCreateFunction('DATEDIFF', fn ($a, $b) => (int) round((strtotime((string) $a) - strtotime((string) $b)) / 86400), 2);
        $pdo->sqliteCreateFunction('SUBSTRING_INDEX', function ($string, $delimiter, $count) {
            $parts = explode((string) $delimiter, (string) $string);

            return $count >= 0
                ? implode($delimiter, array_slice($parts, 0, $count))
                : implode($delimiter, array_slice($parts, $count));
        }, 3);
    }
}
