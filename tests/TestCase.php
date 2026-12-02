<?php

namespace Splicewire\Beam\Ux\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use ReflectionClass;
use RuntimeException;
use Rushing\DataNav\ServiceProvider as DataNavServiceProvider;
use Rushing\Popcorn\Laravel\PopcornServiceProvider;
use Rushing\Versioning\VersioningServiceProvider;
use Schemastud\DataSchemas\LaravelDataSchemasServiceProvider;
use Spatie\Activitylog\ActivitylogServiceProvider;
use Spatie\LaravelData\LaravelDataServiceProvider;
use Spatie\LaravelData\Mappers\CamelCaseMapper;
use Spatie\LaravelPackageTools\Package;
use Splicewire\Beam\BeamServiceProvider;
use Splicewire\Beam\Sitemap\BeamSitemapServiceProvider;
use Splicewire\Beam\Ux\BeamUxServiceProvider;
use Splicewire\Beam\Workflows\BeamWorkflowsServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('data.name_mapping_strategy.input', CamelCaseMapper::class);
        $app['config']->set('data.structure_caching.enabled', false);
        // Actual Git tests opt in only after admitting their own disposable repository root.
        $app['config']->set('beam.ux.recording.git', PHP_BINARY.'-beam-ux-tests-no-git');
    }

    private ?string $ownedFileRoot = null;

    private ?string $fileRootOwner = null;

    /** Portable non-Git file controls run in ordinary CI, outside every checkout. */
    protected function ownedFileFixtureRoot(): string
    {
        if ($this->ownedFileRoot !== null) {
            return $this->ownedFileRoot;
        }
        $temporary = realpath(sys_get_temp_dir());
        if ($temporary === false) {
            throw new RuntimeException('A canonical temporary directory is required.');
        }
        for ($parent = $temporary; $parent !== dirname($parent); $parent = dirname($parent)) {
            if (file_exists($parent.'/.git')) {
                throw new RuntimeException('File fixtures cannot be created inside a checkout.');
            }
        }
        $this->ownedFileRoot = $temporary.'/beam-ux-files-'.bin2hex(random_bytes(12));
        $this->fileRootOwner = bin2hex(random_bytes(16));
        if (! mkdir($this->ownedFileRoot, 0700)) {
            throw new RuntimeException('The owned file fixture cannot be created.');
        }
        file_put_contents($this->ownedFileRoot.'/.beam-ux-file-owner', $this->fileRootOwner);

        return $this->ownedFileRoot;
    }

    /**
     * The git routing variables of the test-fixture marker contract (splicewire-ecosystem `rigs/launch/bin/SCRATCH.md`,
     * "Test-fixture marker contract"; the same list as `TEST_FIXTURE_GIT_ROUTING_ENV` in `test-fixture-repo.mjs`), plus
     * every `GIT_CONFIG_KEY_<n>` and `GIT_CONFIG_VALUE_<n>`. With one set, git may write to another repository.
     */
    private const FIXTURE_GIT_ROUTING_ENV = ['GIT_DIR', 'GIT_WORK_TREE', 'GIT_COMMON_DIR', 'GIT_INDEX_FILE',
        'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES', 'GIT_NAMESPACE', 'GIT_CONFIG', 'GIT_CONFIG_GLOBAL',
        'GIT_CONFIG_SYSTEM', 'GIT_CONFIG_COUNT', 'GIT_CONFIG_PARAMETERS', 'GIT_CEILING_DIRECTORIES',
        'GIT_DISCOVERY_ACROSS_FILESYSTEM'];

    /** Names this suite's run in every marker it writes. */
    private static ?string $fixtureRunId = null;

    /**
     * Creates a recording fixture repository under the supplied `BEAM_RECORDING_TEST_ROOT`: a `repo-<kind>-<hex>`
     * directory (the reaper's fixture directory name), `git init -b main` in it, then the marker. The caller commits a
     * baseline; the reaper never admits an unborn repository. Nothing here, or in any test, removes a fixture: removal
     * belongs to the reap tools, and a failed test's fixture is its evidence.
     */
    protected function createRecordingFixture(string $root, string $kind): string
    {
        $this->refuseFixtureGitRouting();
        $repo = $root.'/repo-'.$kind.'-'.bin2hex(random_bytes(6));
        if (! mkdir($repo, 0700)) {
            throw new RuntimeException("The recording fixture cannot be created: {$repo}");
        }
        $this->fixtureGit($repo, ['init', '-b', 'main']);
        $this->markTestFixture($repo);

        return $repo;
    }

    /**
     * Marks a repository this test has just initialised as a harness's synthetic fixture, by the contract: refuse under
     * a git routing variable, prove `$repo` is the repository's root, then write `splicewire.fixture` to its local
     * config as `v1:<run-id>:<sha256 of the real path of the common git dir>`.
     */
    protected function markTestFixture(string $repo): void
    {
        $this->refuseFixtureGitRouting();
        $real = realpath($repo);
        try {
            $top = trim($this->fixtureGit($repo, ['rev-parse', '--show-toplevel']));
        } catch (\Symfony\Component\Process\Exception\ProcessFailedException) {
            $top = '';
        }
        if ($real === false || $top === '' || realpath($top) !== $real) {
            throw new RuntimeException("not a repository root: {$repo} (git answered {$top})");
        }
        $common = realpath(trim($this->fixtureGit($repo, ['rev-parse', '--path-format=absolute', '--git-common-dir'])));
        if ($common === false) {
            throw new RuntimeException("The common git dir of {$repo} cannot be resolved.");
        }
        self::$fixtureRunId ??= 'beam-ux-'.bin2hex(random_bytes(8));
        $this->fixtureGit($repo, ['config', '--local', 'splicewire.fixture',
            'v1:'.self::$fixtureRunId.':'.hash('sha256', $common)]);
    }

    private function refuseFixtureGitRouting(): void
    {
        $routing = array_keys(array_filter(getenv(), fn ($value, string $name) => in_array($name, self::FIXTURE_GIT_ROUTING_ENV, true)
            || preg_match('/^GIT_CONFIG_(KEY|VALUE)_[0-9]+$/', $name) === 1, ARRAY_FILTER_USE_BOTH));
        if ($routing !== []) {
            sort($routing);
            throw new RuntimeException('refused: marking a test fixture with '.implode(', ', $routing)
                .' set (git would write to another repository); unset them');
        }
    }

    private function fixtureGit(string $repo, array $args): string
    {
        $process = new \Symfony\Component\Process\Process(['git', '-C', $repo, ...$args]);
        $process->mustRun();

        return $process->getOutput();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->ownedFileRoot !== null) {
                if (is_link($this->ownedFileRoot) || realpath($this->ownedFileRoot) !== $this->ownedFileRoot
                    || file_get_contents($this->ownedFileRoot.'/.beam-ux-file-owner') !== $this->fileRootOwner) {
                    throw new RuntimeException('File fixture ownership changed; preserve it for inspection.');
                }
                if (! (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($this->ownedFileRoot)) {
                    throw new RuntimeException('Owned file fixture cleanup failed; preserve it for inspection.');
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * beam-ux boots on beam-core (its one required rung, ADR-0092 vendor seam).
     * The beam-core deps below are the same set beam-core's own TestCase declares — they are declared
     * dependencies DOWN, not rungs above beam-ux.
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            BeamUxServiceProvider::class,
            // The sibling sitemap arm (ADR-0166): beam-ux registers EntrySitemapSource
            // onto its registry and reads its SitemapBaseUrlResolver port.
            BeamSitemapServiceProvider::class,
            // The sibling workflows engine (S6): the entry is an OPTIONAL MarkingSubject of it;
            // beam-ux registers its publish lifecycle blueprint and reads the LifecycleService.
            BeamWorkflowsServiceProvider::class,
            BeamServiceProvider::class,
            ActivitylogServiceProvider::class,
            LaravelDataServiceProvider::class,
            VersioningServiceProvider::class,
            LaravelDataSchemasServiceProvider::class,
            // Free-tier nav primitive (ADR-0092): beam-ux's containment NavProjector projects a realm's
            // tree into this package's NavTree rather than rebuilding one (S3, ADR-0165).
            DataNavServiceProvider::class,
            // The registry kernel's Laravel arm (registry-kernel ticket 38 / 27 D3). Testbench does not
            // auto-discover, and WITHOUT it `RegistryIndex` is still auto-resolvable but UNSHARED — every
            // `describe()` lands on a throwaway and the suite stays green over an empty index. The
            // tripwire in `RegistryConformanceTest` is what keeps this line honest.
            PopcornServiceProvider::class,
            // ADR-0234 d9: the page's @graph projects a Record through the schema.org registry a host registers its
            // projectors on; without the provider the registry is unshared and a registration never reaches the renderer.
            \Schemastud\DataSchemaOrg\ServiceProvider::class,
        ];
    }

    /**
     * Runs every migration `splicewire/laravel-beam-workflows` declares, in its declared order.
     *
     * Those migrations ship publish-only (`runsMigrations` stays false), so Testbench never loads
     * them. The list comes from `BeamWorkflowsServiceProvider::configurePackage()`'s own
     * `->hasMigrations([...])` rather than a hand-built copy here: a hand-built copy is what broke
     * when workflows began writing `workflow_transition_facts` on every applied transition. A
     * migration the package adds later reaches this harness with no edit. Same technique as
     * `splicewire/laravel-beam-market`'s `tests/TestCase.php::runPackageSharedMigrationStubs()`.
     */
    protected function runBeamWorkflowsMigrations(): void
    {
        $package = new Package;
        $package->setBasePath(dirname((new ReflectionClass(BeamWorkflowsServiceProvider::class))->getFileName()));

        (new BeamWorkflowsServiceProvider($this->app))->configurePackage($package);

        if ($package->migrationFileNames === []) {
            throw new RuntimeException('BeamWorkflowsServiceProvider declares no migrations; this harness cannot build the workflows schema.');
        }

        foreach ($package->migrationFileNames as $name) {
            $migration = $package->basePath("/../database/migrations/{$name}.php");

            if (! file_exists($migration)) {
                $migration .= '.stub';
            }

            if (! file_exists($migration)) {
                throw new RuntimeException("BeamWorkflowsServiceProvider declares migration [{$name}], but no file exists at [{$migration}].");
            }

            (require $migration)->up();
        }
    }
}
