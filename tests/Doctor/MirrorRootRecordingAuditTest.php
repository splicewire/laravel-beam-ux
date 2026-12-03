<?php

namespace Splicewire\Beam\Ux\Tests\Doctor;

use Rushing\Doctor\DoctorStatus;
use Rushing\Doctor\Finding;
use Splicewire\Beam\Ux\Doctor\MirrorRootRecordingAudit;
use Splicewire\Beam\Ux\Tests\TestCase;

/**
 * config-sections 23: plain directories and symlinks under the suite's canonical owned fixture root, with a hand-made
 * `.git` directory standing for the worktree. No Git process runs, so these run in ordinary CI.
 */
class MirrorRootRecordingAuditTest extends TestCase
{
    public function test_the_native_manifest_registers_an_advisory(): void
    {
        $registration = app(\Splicewire\Beam\Doctor\BeamDoctorManifest::class)->unfiltered()
            ->resolve(\Rushing\Popcorn\Registries\ClassKey::of(MirrorRootRecordingAudit::class));
        $this->assertFalse($registration->gate);
        $this->assertSame('splicewire/laravel-beam-ux', $registration->package);
    }

    public function test_a_symlinked_root_warns(): void
    {
        $fixture = $this->worktree();
        symlink($fixture.'/repo', $fixture.'/link');

        $finding = $this->audit($fixture.'/link');

        $this->assertSame(DoctorStatus::Warn, $finding->status);
        $this->assertTrue($finding->conclusive);
        $this->assertStringContainsString('part '.$fixture.'/link (it resolves to '.$fixture.'/repo)', $finding->detail);
        $this->assertStringContainsString('resolved path '.$fixture.'/repo.', $finding->detail);
    }

    public function test_a_real_root_under_a_symlinked_ancestor_warns_and_names_the_ancestor(): void
    {
        $fixture = $this->worktree();
        mkdir($fixture.'/repo/mirror');
        symlink($fixture.'/repo', $fixture.'/alias');

        $finding = $this->audit($fixture.'/alias/mirror');

        $this->assertSame(DoctorStatus::Warn, $finding->status);
        $this->assertTrue($finding->conclusive);
        $this->assertStringContainsString('part '.$fixture.'/alias (it resolves to '.$fixture.'/repo)', $finding->detail);
        $this->assertStringContainsString('resolved path '.$fixture.'/repo/mirror.', $finding->detail);
    }

    public function test_a_root_not_yet_created_under_a_symlinked_ancestor_warns_and_creates_nothing(): void
    {
        $fixture = $this->worktree();
        symlink($fixture.'/repo', $fixture.'/alias');

        $finding = $this->audit($fixture.'/alias/storage/mirror');

        $this->assertSame(DoctorStatus::Warn, $finding->status);
        $this->assertTrue($finding->conclusive);
        $this->assertStringContainsString('part '.$fixture.'/alias ', $finding->detail);
        $this->assertStringContainsString('resolved path '.$fixture.'/repo/storage/mirror.', $finding->detail);
        $this->assertDirectoryDoesNotExist($fixture.'/repo/storage');
    }

    public function test_a_canonical_root_inside_a_worktree_passes(): void
    {
        $fixture = $this->worktree();
        mkdir($fixture.'/repo/mirror');

        $finding = $this->audit($fixture.'/repo/mirror');

        $this->assertSame(DoctorStatus::Pass, $finding->status);
        $this->assertTrue($finding->conclusive);
        $this->assertStringNotContainsString('will', $finding->detail, 'a pass says the root is canonical, not that recording will succeed');
    }

    public function test_a_canonical_root_outside_any_worktree_is_inconclusive(): void
    {
        $plain = $this->ownedFileFixtureRoot().'/plain';
        mkdir($plain);
        symlink($plain, $this->ownedFileFixtureRoot().'/plain-link');

        foreach ([$plain, $this->ownedFileFixtureRoot().'/plain-link'] as $root) {
            $finding = $this->audit($root);
            $this->assertSame(DoctorStatus::Pass, $finding->status);
            $this->assertFalse($finding->conclusive, $root.' is outside every worktree, so nothing is compared');
        }
    }

    public function test_no_local_mirror_disk_is_inconclusive(): void
    {
        foreach ([null, 'remote-mirror'] as $disk) {
            config(['filesystems.disks.remote-mirror' => ['driver' => 's3'], 'beam.ux.storage.mirror_disk' => $disk]);
            $finding = (new MirrorRootRecordingAudit)->run()[0];
            $this->assertSame(DoctorStatus::Pass, $finding->status);
            $this->assertFalse($finding->conclusive);
        }
    }

    /** A fixture with `repo/.git` hand-made, so `repo` stands for a worktree. */
    private function worktree(): string
    {
        $fixture = $this->ownedFileFixtureRoot();
        mkdir($fixture.'/repo/.git', 0700, true);

        return $fixture;
    }

    private function audit(string $root): Finding
    {
        config(['filesystems.disks.audited-mirror' => ['driver' => 'local', 'root' => $root], 'beam.ux.storage.mirror_disk' => 'audited-mirror']);
        $findings = (new MirrorRootRecordingAudit)->run();
        $this->assertCount(1, $findings);

        return $findings[0];
    }
}
