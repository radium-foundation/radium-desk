<?php

namespace Tests\Unit\Backup;

use Tests\TestCase;

class BackupPruneLocalScriptTest extends TestCase
{
    public function test_dry_run_keeps_recent_runs_and_execute_prunes_only_old_verified_uploads(): void
    {
        $script = base_path('tests/scripts/backup-prune-local.test.sh');
        $this->assertFileExists($script);

        $output = [];
        $exitCode = 0;
        exec('bash '.escapeshellarg($script).' 2>&1', $output, $exitCode);

        $rendered = implode("\n", $output);
        $this->assertSame(0, $exitCode, $rendered);
        $this->assertStringContainsString('dry-run keeps recent, unverified, and newest verified runs', $rendered);
        $this->assertStringContainsString('execute prunes only old verified cloud_uploaded runs', $rendered);
        $this->assertStringContainsString('All backup-prune-local checks passed.', $rendered);
    }
}
