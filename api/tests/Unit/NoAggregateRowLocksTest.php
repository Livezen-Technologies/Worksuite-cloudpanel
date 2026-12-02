<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Production runs PostgreSQL, which rejects "FOR UPDATE is not allowed with aggregate functions".
 * The suite runs on SQLite, which silently drops FOR UPDATE, so guard the source instead.
 */
class NoAggregateRowLocksTest extends TestCase
{
    public function test_no_lock_for_update_is_combined_with_an_aggregate(): void
    {
        $hits = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app'));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $src = file_get_contents($file->getPathname());
            if (preg_match_all('/lockForUpdate\(\)\s*->\s*(max|min|sum|avg|count)\(/', $src, $m)) {
                $hits[] = $file->getFilename();
            }
        }
        $this->assertSame([], $hits, 'lockForUpdate() with an aggregate fails on PostgreSQL');
    }
}
