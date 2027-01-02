<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Sentinel test: the two PerformChecks copies must stay byte-identical.
 *
 * PerformChecks exists in two locations (project rule — edit both):
 *   - app/vendor/teampassclasses/performchecks/src/PerformChecks.php       (Composer / autoloaded)
 *   - app/includes/libraries/teampassclasses/performchecks/src/PerformChecks.php
 *
 * It decides whether a session still opens its account: a change made in one copy only would
 * either have no effect or be lost at the next synchronisation.
 */
class PerformChecksCopiesInSyncTest extends TestCase
{
    public function testPerformChecksCopiesAreByteIdentical(): void
    {
        $root     = dirname(__DIR__, 2);
        $vendor   = $root . '/app/vendor/teampassclasses/performchecks/src/PerformChecks.php';
        $includes = $root . '/app/includes/libraries/teampassclasses/performchecks/src/PerformChecks.php';

        $this->assertFileExists($vendor, 'Composer copy of PerformChecks is missing');
        $this->assertFileExists($includes, 'includes/libraries copy of PerformChecks is missing');

        $this->assertSame(
            hash_file('sha256', $vendor),
            hash_file('sha256', $includes),
            'The two PerformChecks copies have diverged — edit both identically (see CLAUDE.md).'
        );
    }
}
