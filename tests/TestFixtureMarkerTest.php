<?php

namespace Splicewire\Beam\Ux\Tests;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The recording fixtures carry the test-fixture marker (splicewire-ecosystem `rigs/launch/bin/SCRATCH.md`, "Test-fixture
 * marker contract"), so `scratch:reap --admit test-fixture` can tell them from real work. Disposable repositories only,
 * under BEAM_RECORDING_TEST_ROOT, as the other recording tests; each ends marked and with a commit, and none is removed.
 */
class TestFixtureMarkerTest extends TestCase
{
    private string $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $root = getenv('BEAM_RECORDING_TEST_ROOT');
        if (! is_string($root) || ! is_dir($root)) {
            $this->markTestSkipped('Set BEAM_RECORDING_TEST_ROOT to an owned registered scratch root.');
        }
        $this->repo = $this->createRecordingFixture($root, 'marker');
        $this->git(['config', 'user.name', 'Marker test']);
        $this->git(['config', 'user.email', 'marker@example.invalid']);
        file_put_contents($this->repo.'/unrelated', "base\n");
        $this->git(['add', '--', 'unrelated']);
        $this->git(['commit', '-m', 'baseline']);
    }

    private function git(array $args): string
    {
        $process = new Process(['git', ...$args], $this->repo);
        $process->mustRun();

        return $process->getOutput();
    }

    /** @return list<string> */
    private function markers(): array
    {
        $process = new Process(['git', 'config', '--local', '--no-includes', '--get-all', 'splicewire.fixture'], $this->repo);
        $process->run();

        return array_values(array_filter(explode("\n", $process->getOutput()), fn (string $line) => $line !== ''));
    }

    public function test_a_created_fixture_carries_exactly_one_valid_marker(): void
    {
        $this->assertMatchesRegularExpression('/^repo-marker-[0-9a-f]{12}$/', basename($this->repo));
        $this->assertSame(0700, fileperms($this->repo) & 0777);
        $markers = $this->markers();
        $this->assertCount(1, $markers);
        $this->assertMatchesRegularExpression('/^v1:[A-Za-z0-9._-]{1,64}:[0-9a-f]{64}$/', $markers[0]);
        // Recomputed from the checkout's own `.git`, not through the helper's rev-parse.
        $this->assertSame(hash('sha256', realpath($this->repo.'/.git')), substr($markers[0], -64));
    }

    public static function routingVariables(): array
    {
        return [
            'GIT_DIR' => ['GIT_DIR', 'GIT_DIR'],
            'an empty GIT_CONFIG_KEY_0' => ['GIT_CONFIG_KEY_0', ''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routingVariables')]
    public function test_marking_refuses_under_a_git_routing_variable(string $name, string $value): void
    {
        $this->git(['config', '--local', '--unset-all', 'splicewire.fixture']);
        $this->assertSame([], $this->markers());
        $previous = getenv($name);
        putenv($name.'='.($value === 'GIT_DIR' ? $this->repo.'/.git' : $value));
        try {
            try {
                $this->markTestFixture($this->repo);
                $this->fail('Marked under '.$name);
            } catch (RuntimeException $error) {
                $this->assertStringStartsWith('refused: marking a test fixture with '.$name.' set', $error->getMessage());
            }
        } finally {
            putenv($previous === false ? $name : $name.'='.$previous);
        }
        $this->assertSame([], $this->markers());
        // Marked again, so the fixture ends as every other one does.
        $this->markTestFixture($this->repo);
        $this->assertCount(1, $this->markers());
    }

    public function test_marking_refuses_a_directory_that_is_not_the_repository_root(): void
    {
        $before = $this->markers();
        mkdir($this->repo.'/sub', 0700);
        try {
            $this->markTestFixture($this->repo.'/sub');
            $this->fail('Marked a subdirectory');
        } catch (RuntimeException $error) {
            $this->assertStringStartsWith('not a repository root: '.$this->repo.'/sub', $error->getMessage());
        }
        $this->assertSame($before, $this->markers());
    }
}
