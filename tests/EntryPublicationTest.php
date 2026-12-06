<?php

namespace Splicewire\Beam\Ux\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use ReflectionClass;
use Splicewire\Beam\Facades\Beam;
use Splicewire\Beam\Models\BeamParticle;
use Splicewire\Beam\Particle\Attributes\ParticleOp;
use Splicewire\Beam\Particle\OperationKind;
use Splicewire\Beam\Realm\Contracts\TenancyContext;
use Splicewire\Beam\Ux\Compile\CompilationFailed;
use Splicewire\Beam\Ux\Compile\CompileEntryBody;
use Splicewire\Beam\Ux\Compile\EntryArtifactStore;
use Splicewire\Beam\Ux\Compile\EntryBodyCompiler;
use Splicewire\Beam\Ux\Data\EntryPublicationData;
use Splicewire\Beam\Ux\JsonDoc\SourceToBlocks;
use Splicewire\Beam\Ux\JsonDoc\TsxLens;
use Splicewire\Beam\Ux\Models\BeamUxEntry;
use Splicewire\Beam\Ux\Particle\EntryBodySaveOp;
use Splicewire\Beam\Ux\Particle\EntryDraftSaveOp;
use Splicewire\Beam\Ux\Particle\EntryPreviewOp;
use Splicewire\Beam\Ux\Particle\EntryPublishOp;
use Splicewire\Beam\Ux\Particle\EntryVersionRestoreOp;
use Splicewire\Beam\Ux\Particle\EntryVersionShowOp;
use Splicewire\Beam\Ux\Particle\EntryVersionsShowOp;
use Splicewire\Beam\Ux\Publish\EntryPublication;
use Splicewire\Beam\Ux\Type\UxType;

final class TenantReleaseActorFixture extends \Illuminate\Foundation\Auth\User
{
    protected $connection = 'release_tenant';

    protected $table = 'users';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;
}

/** A stored, string-keyed author that a real request resolves through the Eloquent user provider (config-sections 05). */
final class ReleaseRequestAuthorFixture extends \Illuminate\Foundation\Auth\User
{
    protected $table = 'users';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;
}

/**
 * **Draft, publish, and restore as two pins into one version history** (G2-BEAM-DRAFT-PUBLISH).
 *
 * The obligation this file exists for is the one a reader can see: a draft must be recorded and must
 * change NOTHING a guest is served, and a publish must move what a guest is served through the real
 * compile path. Both of those are statements about the ARTIFACT ADDRESS, not about a column, so every
 * case below reads the artifact the public renderer would address
 * ({@see EntryArtifactStore::path()} / {@see EntryArtifactStore::read()}) rather than only asserting
 * that a pin moved. A pin that moved while the reader kept getting the old module would pass a
 * column-only assertion exactly as well as a correct implementation.
 */
class EntryPublicationTest extends TestCase
{
    private function themeFileFixture(): array
    {
        $root = $this->ownedFileFixtureRoot();
        $directory = $root.'/theme-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        config(['filesystems.disks.theme-file' => ['driver' => 'local', 'root' => $directory], 'beam.ux.storage.mirror_disk' => 'theme-file']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->app->forgetInstance(EntryPublication::class);
        [$releases, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn () => true);
        $entry = BeamUxEntry::create(['slug' => 'file-theme', 'type' => 'theme', 'format' => 'css', 'realm' => 'site', 'namespace' => 'theme']);
        $body = ['canvas' => ['accent' => '#112233', 'fontBody' => 'system-ui'], 'shell' => ['surface' => '#ffffff', 'radius' => '14px', 'shadow' => '0 40px 90px -40px rgba(0,0,0,.7)'], 'site' => ['accent' => '#334455']];
        $publication = app(EntryPublication::class);
        $publication->write($entry, $body);
        $publication->publishAuthoredBody($entry);
        $state = $publication->state($entry->fresh());
        $release = $releases->requestOne($entry->fresh(), $state->headVersion, $author);
        $member = $release->members()->firstOrFail();
        $target = app(\Splicewire\Beam\Ux\Files\LocalThemeFile::class)->target($entry->fresh());

        return [$entry->fresh(), $member, $author, $body, $target, $publication];
    }

    public static function recordingPreflightRefusals(): array
    {
        return [['case-alias'], ['nested-repository'], ['ls-files-failure'], ['git-unavailable']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('recordingPreflightRefusals')]
    public function test_git_preflight_refusal_still_completes_every_published_mirror(string $mode): void
    {
        [$repo, $git] = $this->recordingRepository();
        $one = $this->publishedPage(self::BODY_ONE);
        $two = $this->publishedPage(self::BODY_ONE);
        [$service, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn () => true);
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $paths = [];
        foreach ([$one, $two] as $entry) {
            $paths[] = app(\Splicewire\Beam\Ux\Placement\PlacementResolver::class)->resolve($entry)->pathFor($entry);
        }
        if ($mode === 'case-alias') {
            $alias = dirname($paths[0]).'/'.strtoupper(basename($paths[0]));
            rename($repo.'/'.$paths[0], $repo.'/'.$alias);
            $git(['add', '--', $alias]);
            $git(['commit', '-m', 'Existing case alias']);
        } elseif ($mode === 'nested-repository') {
            $nested = new \Symfony\Component\Process\Process(['git', 'init', '-b', 'main'], dirname($repo.'/'.$paths[0]));
            $nested->mustRun();
        } elseif ($mode === 'ls-files-failure') {
            $wrapper = dirname($repo).'/ls-files-refusal-'.bin2hex(random_bytes(6));
            file_put_contents($wrapper, "#!/bin/sh\nfor arg in \"\$@\"; do [ \"\$arg\" != ls-files ] || exit 1; done\nexec git \"\$@\"\n");
            chmod($wrapper, 0700);
            config(['beam.ux.recording.git' => $wrapper]);
        } else {
            config(['beam.ux.recording.git' => PHP_BINARY.'-unavailable-git']);
        }
        $base = $git(['rev-parse', 'HEAD']);
        $index = hash_file('sha256', $repo.'/.git/index');
        $pub = app(EntryPublication::class);
        $a = $pub->recordDraft($one, self::BODY_TWO);
        $b = $pub->recordDraft($two, self::BODY_TWO);
        $release = $service->create($one, 'All mirrors despite Git refusal', $author);
        $service->putMember($release, $two->id, $b->headVersion, $author);
        $service->putMember($release, $one->id, $a->headVersion, $author);
        $service->transition($release, 'publish', $author);
        $this->assertSame('published', $release->fresh()->status);
        $this->assertSame($a->headVersion, $one->fresh()->published_version);
        $this->assertSame($b->headVersion, $two->fresh()->published_version);
        foreach ([$one, $two] as $position => $entry) {
            $this->assertSame($entry->codec()->decode(self::BODY_TWO), file_get_contents($repo.'/'.$paths[$position]), $mode);
        }
        $receipt = app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class)->receipt($release);
        $this->assertContains($receipt->state, ['failed', 'unavailable']);
        $this->assertNull($receipt->sha);
        $this->assertNull($receipt->candidate);
        $this->assertSame($base, $git(['rev-parse', 'HEAD']));
        $this->assertSame($index, hash_file('sha256', $repo.'/.git/index'));
    }

    public function test_normal_release_still_mirrors_to_a_non_local_disk(): void
    {
        Storage::fake('remote-mirror');
        config(['filesystems.disks.remote-mirror.driver' => 's3', 'beam.ux.storage.mirror_disk' => 'remote-mirror']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->app->forgetInstance(EntryPublication::class);
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn () => true);

        $result = $this->publishDraftAs($entry, $author);
        $path = app(\Splicewire\Beam\Ux\Placement\PlacementResolver::class)->resolve($entry)->pathFor($entry);

        $this->assertSame('published', $result->release->status);
        $this->assertSame($entry->codec()->decode(self::BODY_TWO), Storage::disk('remote-mirror')->get($path));
    }

    public static function configuredMirrorRoots(): array
    {
        return [['configured-link'], ['ancestor-link'], ['platform-temp-alias']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('configuredMirrorRoots')]
    public function test_configured_symlink_mirror_root_publishes_without_git_recording(string $mode): void
    {
        $root = $this->ownedFileFixtureRoot();
        mkdir($root.'/real');
        symlink($root.'/real', $root.'/configured');
        // ancestor-link: the root itself is a real directory, reached through a symlinked directory above it.
        symlink($root, $root.'/ancestor');
        $configured = match ($mode) {
            'configured-link' => $root.'/configured',
            'ancestor-link' => $root.'/ancestor/real',
            default => rtrim(sys_get_temp_dir(), '/').'/'.basename($root).'/real',
        };
        config(['filesystems.disks.alias-mirror' => ['driver' => 'local', 'root' => $configured], 'beam.ux.storage.mirror_disk' => 'alias-mirror']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn () => true);
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $state = $this->publishDraftAs($entry, $author);
        $path = app(\Splicewire\Beam\Ux\Placement\PlacementResolver::class)->resolve($entry)->pathFor($entry);
        $this->assertSame($state->headVersion, $entry->fresh()->published_version);
        $this->assertSame('published', $state->release->status);
        $this->assertSame($entry->codec()->decode(self::BODY_TWO), file_get_contents($root.'/real/'.$path));
        $release = \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id);
        $receipt = app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class)->receipt($release);
        $this->assertNotSame('recorded', $receipt->state);
        $this->assertNull($receipt->sha);
        if ($mode !== 'platform-temp-alias') {
            // config-sections 23: the refusal is the mirror-root walk's, pinned by reason. platform-temp-alias is left
            // alone: where the temp directory has no alias, that root is canonical and the receipt fails later.
            $this->assertSame('unavailable', $receipt->state);
            $this->assertSame('path', $receipt->error);
        }
    }

    public function test_a_symlinked_root_records_nothing_and_its_resolved_path_records_one_commit(): void
    {
        // config-sections 23: the doctor's remedy, run. The same throwaway repository, first reached through a symlink
        // beside it (the layout recording refuses), then with the disk's root set to the resolved path.
        [$repo, $git] = $this->recordingRepository();
        $link = dirname($repo).'/link-'.basename($repo);
        symlink($repo, $link);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn () => true);
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $recording = app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class);

        $this->mirrorRootAt($link);
        $linked = $this->publishedPage(self::BODY_ONE);
        $base = $git(['rev-parse', 'HEAD']);
        $state = $this->publishDraftAs($linked, $author);
        $path = app(\Splicewire\Beam\Ux\Placement\PlacementResolver::class)->resolve($linked)->pathFor($linked);
        $receipt = $recording->receipt(\Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id));
        $this->assertSame('published', $state->release->status);
        $this->assertSame($linked->codec()->decode(self::BODY_TWO), file_get_contents($repo.'/'.$path));
        $this->assertSame('unavailable', $receipt->state);
        $this->assertSame('path', $receipt->error);
        $this->assertSame($base, $git(['rev-parse', 'HEAD']), 'a symlinked root moves no HEAD');

        $resolved = realpath($link);
        $this->assertIsString($resolved);
        $this->mirrorRootAt($resolved);
        $canonical = $this->publishedPage(self::BODY_ONE);
        $base = $git(['rev-parse', 'HEAD']);
        $state = $this->publishDraftAs($canonical, $author);
        $receipt = $recording->receipt(\Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id));
        $this->assertSame('recorded', $receipt->state, $receipt->error ?? '');
        $this->assertSame('1', $git(['rev-list', '--count', $base.'..HEAD']));
        $this->assertSame($receipt->sha, $git(['rev-parse', 'HEAD']));
    }

    private function mirrorRootAt(string $root): void
    {
        config(['filesystems.disks.recording-test.root' => $root]);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->app->forgetInstance(EntryPublication::class);
        \Illuminate\Support\Facades\Storage::forgetDisk('recording-test');
    }

    public function test_restore_rejects_known_symlink_before_creating_directories_outside_root(): void
    {
        $root = $this->ownedFileFixtureRoot();
        mkdir($root.'/mirror');
        mkdir($root.'/outside');
        symlink($root.'/outside', $root.'/mirror/escape');
        $target = ['absolute' => $root.'/mirror/escape/new/member.css', 'path' => 'escape/new/member.css', 'fingerprint' => 'captured-before-directory-change'];
        $this->assertFileConflict('placement-moved', fn () => app(\Splicewire\Beam\Ux\Files\LocalThemeFile::class)->create($target, 'body'));
        $this->assertDirectoryDoesNotExist($root.'/outside/new');
    }

    public function test_configured_root_does_not_admit_a_child_symlink_escape(): void
    {
        $root = $this->ownedFileFixtureRoot();
        mkdir($root.'/mirror');
        mkdir($root.'/outside');
        config(['filesystems.disks.contained-mirror' => ['driver' => 'local', 'root' => $root.'/mirror'], 'beam.ux.storage.mirror_disk' => 'contained-mirror']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn () => true);
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $path = app(\Splicewire\Beam\Ux\Placement\PlacementResolver::class)->resolve($entry)->pathFor($entry);
        unlink($root.'/mirror/'.$path);
        rmdir(dirname($root.'/mirror/'.$path));
        symlink($root.'/outside', dirname($root.'/mirror/'.$path));
        $state = $this->publishDraftAs($entry, $author);
        $this->assertSame($state->headVersion, $entry->fresh()->published_version);
        $this->assertFileDoesNotExist($root.'/outside/'.basename($path));
        $release = \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id);
        $receipt = app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class)->receipt($release);
        $this->assertNotSame('recorded', $receipt->state);
        $this->assertSame('path', $receipt->error);
        $this->assertNull($receipt->candidate);
    }

    public function test_default_file_fixture_is_owned_canonical_and_git_is_unavailable(): void
    {
        $root = $this->ownedFileFixtureRoot();
        $this->assertSame(realpath($root), $root);
        $this->assertSame(realpath(sys_get_temp_dir()), dirname($root));
        $this->assertFileExists($root.'/.beam-ux-file-owner');
        $this->assertNotSame('git', config('beam.ux.recording.git'));
        for ($parent = $root; $parent !== dirname($parent); $parent = dirname($parent)) {
            $this->assertFileDoesNotExist($parent.'/.git');
            $this->assertDirectoryDoesNotExist($parent.'/.git');
        }
    }

    public function test_completion_reserves_and_mirrors_entries_in_global_id_order(): void
    {
        $root = $this->ownedFileFixtureRoot();
        config(['filesystems.disks.ordered-mirror' => ['driver' => 'local', 'root' => $root], 'beam.ux.storage.mirror_disk' => 'ordered-mirror']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $one = $this->publishedPage(self::BODY_ONE);
        $two = $this->publishedPage(self::BODY_ONE);
        [$service, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn () => true);
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $pub = app(EntryPublication::class);
        $a = $pub->recordDraft($one, self::BODY_TWO);
        $b = $pub->recordDraft($two, self::BODY_TWO);
        $release = $service->create($one, 'Ordered completion', $author);
        $service->putMember($release, $two->id, $b->headVersion, $author);
        $service->putMember($release, $one->id, $a->headVersion, $author);
        $service->transition($release, 'publish', $author);
        $prepared = [];
        foreach ([$one->fresh(), $two->fresh()] as $entry) {
            $member = $release->members()->where('entry_id', $entry->id)->firstOrFail();
            $prepared[] = [$entry, (object) ['id' => $member->version_id], self::BODY_TWO];
        }
        usort($prepared, fn (array $left, array $right): int => strcmp((string) $right[0]->id, (string) $left[0]->id));
        $mirrors = new class(Storage::disk('ordered-mirror')) extends \Splicewire\Beam\Ux\Storage\PlacedDiskMirror
        {
            public array $entryIds = [];

            public function mirror(BeamUxEntry $entry, string $path, array $body): bool
            {
                $this->entryIds[] = (string) $entry->id;

                return parent::mirror($entry, $path, $body);
            }
        };
        $this->app->instance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class, $mirrors);
        $reservations = [];
        $one->getConnection()->listen(function ($query) use (&$reservations) {
            if (str_starts_with($query->sql, 'update "beam_ux_entries" set "id" =')) {
                $reservations[] = $query->bindings[0];
            }
        });
        // Supply reverse order directly to the completion boundary: member insertion order cannot
        // change the entry lock order used by publication and completion.
        (new \ReflectionMethod(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class, 'complete'))
            ->invoke(app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class), $release->fresh(), $prepared, [], $author);
        $expected = [(string) $one->id, (string) $two->id];
        sort($expected);
        $this->assertSame([$expected[0]], $reservations);
        $this->assertSame($expected, $mirrors->entryIds);
    }

    private function fileInput($inspection): \Splicewire\Beam\Ux\Data\FileReconcileInputData
    {
        return new \Splicewire\Beam\Ux\Data\FileReconcileInputData($inspection->workingHeadVersion, $inspection->publishedVersion,
            $inspection->fileExists, $inspection->fileSha256, $inspection->fingerprint, true);
    }

    public function test_file_import_preserves_all_namespaces_pin_mirror_and_records_only_a_draft(): void
    {
        [$entry, $member, $author, $body, $target, $publication] = $this->themeFileFixture();
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $body['canvas']['accent'] = '#102030';
        $body['shell']['surface'] = '#405060';
        $body['site']['accent'] = '#abcdef';
        $bytes = $entry->codec()->decode($body);
        file_put_contents($target['absolute'], $bytes);
        $before = $publication->state($entry);
        $inspection = $service->inspect($member, $author);
        $this->assertSame('differs', $inspection->state);
        $result = $service->take($member, $author, $this->fileInput($inspection));
        $after = $publication->state($entry->fresh());
        $this->assertSame('drafted', $result->status);
        $this->assertSame($before->publishedVersion, $after->publishedVersion);
        $this->assertNotSame($before->headVersion, $after->headVersion);
        $this->assertCount(count($before->versions) + 1, $after->versions);
        $this->assertSame($bytes, file_get_contents($target['absolute']));
        $actual = app(\Rushing\Versioning\Contracts\VersionStore::class)->version($entry->fresh()->versionable(), $after->headVersion)->snapshot['payload'];
        $this->assertSame($body, $actual);
    }

    public function test_file_import_rejects_pin_moved_with_same_head_and_keeps_every_effect(): void
    {
        [$entry, $member, $author, $body, $target, $publication] = $this->themeFileFixture();
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $body['site']['accent'] = '#abcdef';
        $draft = $publication->draftFromBase($entry, $body, $publication->state($entry)->headVersion);
        $local = $body;
        $local['site']['accent'] = '#123abc';
        $bytes = $entry->codec()->decode($local);
        file_put_contents($target['absolute'], $bytes);
        $inspection = $service->inspect($member, $author);
        // Move only the pin; the inspected working head is unchanged.
        $publication->publishVersion($entry->fresh(), $draft->headVersion);
        file_put_contents($target['absolute'], $bytes);
        $before = $publication->state($entry->fresh());
        try {
            $service->take($member, $author, $this->fileInput($inspection));
            $this->fail('A moved pin was ignored');
        } catch (\Splicewire\Beam\Ux\Files\FileConflict $failure) {
            $this->assertSame('pin-moved', $failure->reason);
            $this->assertEquals($before, $publication->state($entry->fresh()));
            $this->assertSame($bytes, file_get_contents($target['absolute']));
        }
    }

    /** Hold MDX as blocks behind a reversible lens over paragraphs; the Node lens is proven in laravel-beam-mdx. */
    private function holdMdxAsBlocksWithParagraphLens(): void
    {
        config(['beam.ux.mdx.holds_blocks' => true]);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Codec\CodecRegistry::class);
        $this->app->instance(\Splicewire\Beam\Mdx\Lens\MdxLens::class, new class implements \Splicewire\Beam\Mdx\Lens\MdxLens
        {
            public function read(string $body, array $context = []): array
            {
                return ['doc' => array_map(fn (string $text) => [
                    'kind' => 'block', 'name' => 'p', 'isComponent' => false, 'dynamic' => false,
                    'props' => [], 'children' => [['kind' => 'text', 'value' => $text]],
                ], preg_split('/\n{2,}/', trim($body))), 'meta' => null];
            }

            public function print(array $doc): string
            {
                return implode("\n\n", array_map(fn (array $block) => $block['children'][0]['value'], $doc))."\n";
            }
        });
    }

    /** A published MDX page that holds blocks (ADR-0233 d1), mirrored to an owned file root. */
    private function blocksMdxFileFixture(): array
    {
        $this->holdMdxAsBlocksWithParagraphLens();
        $directory = $this->ownedFileFixtureRoot().'/mdx';
        mkdir($directory, 0700);
        config(['filesystems.disks.mdx-file' => ['driver' => 'local', 'root' => $directory], 'beam.ux.storage.mirror_disk' => 'mdx-file']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->app->forgetInstance(EntryPublication::class);
        [$releases, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn () => true);
        $entry = BeamUxEntry::create(['slug' => 'file-mdx', 'type' => 'page', 'format' => 'mdx', 'realm' => 'site', 'namespace' => 'help', 'title' => 'Help', 'nav_order' => 2]);
        $body = [['kind' => 'block', 'name' => 'p', 'isComponent' => false, 'dynamic' => false, 'props' => [], 'children' => [['kind' => 'text', 'value' => 'Published MDX']]]];
        $publication = app(EntryPublication::class);
        $publication->write($entry, $body);
        $publication->publishAuthoredBody($entry);
        $release = $releases->requestOne($entry->fresh(), $publication->state($entry->fresh())->headVersion, $author);
        $member = $release->members()->sole();
        $target = app(\Splicewire\Beam\Ux\Files\LocalThemeFile::class)->target($entry->fresh());

        return [$entry->fresh(), $member, $author, $body, $target, $publication];
    }

    private function mdxFileFixture(): array
    {
        $directory = $this->ownedFileFixtureRoot().'/mdx';
        mkdir($directory, 0700);
        config(['filesystems.disks.mdx-file' => ['driver' => 'local', 'root' => $directory], 'beam.ux.storage.mirror_disk' => 'mdx-file']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->app->forgetInstance(EntryPublication::class);
        [$releases, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn () => true);
        $entry = BeamUxEntry::create(['slug' => 'file-mdx', 'type' => 'page', 'format' => 'mdx', 'realm' => 'site', 'namespace' => 'help']);
        $body = ['frontmatter' => ['title' => 'Help', 'navOrder' => '2'], 'content' => "\n# Published MDX\n"];
        $publication = app(EntryPublication::class);
        $publication->write($entry, $body);
        $publication->publishAuthoredBody($entry);
        $release = $releases->requestOne($entry->fresh(), $publication->state($entry->fresh())->headVersion, $author);
        $member = $release->members()->sole();
        $target = app(\Splicewire\Beam\Ux\Files\LocalThemeFile::class)->target($entry->fresh());

        return [$entry->fresh(), $member, $author, $body, $target, $publication];
    }

    public function test_missing_mdx_restore_uses_current_pin_not_historical_member_or_pending_head(): void
    {
        [$entry, $historicalMember, $author, $body, $target, $publication] = $this->mdxFileFixture();
        $oldPin = $historicalMember->version_id;
        $body['content'] = "\n# Current published MDX\n";
        $current = $publication->draftFromBase($entry, $body, $publication->state($entry)->headVersion);
        $publication->publishVersion($entry->fresh(), $current->headVersion);
        $pending = $body;
        $pending['content'] = "\n# Pending, never Restore this\n";
        $publication->draftFromBase($entry->fresh(), $pending, $current->headVersion);
        unlink($target['absolute']);
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $inspection = $service->inspect($historicalMember, $author);
        $this->assertTrue($inspection->canRestore);
        $this->assertSame('mdx', $inspection->format);
        $this->assertSame($current->headVersion, $inspection->publishedVersion);
        $before = $publication->state($entry->fresh());
        $result = $service->restore($historicalMember, $author, $this->fileInput($inspection));
        $this->assertSame('restored', $result->status);
        $this->assertSame("---\ntitle: Help\nnavOrder: 2\n---\n\n# Current published MDX\n", file_get_contents($target['absolute']));
        $this->assertEquals($before, $publication->state($entry->fresh()));
        $this->assertSame($oldPin, $historicalMember->fresh()->version_id);
    }

    public function test_mdx_remirror_replaces_only_the_exact_inspected_file_with_current_pin(): void
    {
        [$entry, $member, $author, $body, $target, $publication] = $this->mdxFileFixture();
        $body['content'] = "\n# New published MDX\n";
        $draft = $publication->draftFromBase($entry->fresh(), $body, $publication->state($entry->fresh())->headVersion);
        $publication->publishVersion($entry->fresh(), $draft->headVersion);
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $publishedBytes = file_get_contents($target['absolute']);
        file_put_contents($target['absolute'], str_replace('# New published MDX', '# External edit', $publishedBytes));
        $inspection = $service->inspect($member, $author);
        $this->assertSame('differs', $inspection->state);
        $this->assertTrue($inspection->canRemirror);
        $input = $this->fileInput($inspection);
        file_put_contents($target['absolute'], str_replace('# External edit', '# Changed after inspection', file_get_contents($target['absolute'])));
        $this->assertFileConflict('file-moved', fn () => $service->remirror($member, $author, $input));
        $this->assertStringContainsString('Changed after inspection', file_get_contents($target['absolute']));
        $inspection = $service->inspect($member, $author);
        $before = $publication->state($entry->fresh());
        $result = $service->remirror($member, $author, $this->fileInput($inspection));
        $this->assertSame('remirrored', $result->status);
        $this->assertSame("---\ntitle: Help\nnavOrder: 2\n---\n\n# New published MDX\n", file_get_contents($target['absolute']));
        $this->assertEquals($before, $publication->state($entry->fresh()));
    }

    public function test_a_blocks_mdx_page_mirrors_its_page_settings_as_frontmatter_and_reconciles_unchanged(): void
    {
        // ADR-0233 d3: frontmatter isn't part of the body. The mirror prints the page settings as the header, then the
        // body the MDX Lens prints, and the Files action reads that same file as the published bytes.
        [$entry, $member, $author, , $target] = $this->blocksMdxFileFixture();

        $this->assertSame("---\ntitle: Help\nnavOrder: 2\n---\n\nPublished MDX\n", file_get_contents($target['absolute']));
        $inspection = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class)->inspect($member, $author);
        $this->assertSame('unchanged', $inspection->state);
        $this->assertSame('mdx', $inspection->format);
    }

    public function test_take_reads_a_blocks_mdx_page_header_as_page_settings_and_its_body_through_the_lens(): void
    {
        [$entry, $member, $author, , $target, $publication] = $this->blocksMdxFileFixture();
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $bytes = "---\ntitle: Help desk\nnavOrder: 2\ndescription: How to get help\n---\n\nEdited MDX\n\nA second paragraph\n";
        file_put_contents($target['absolute'], $bytes);
        $before = $publication->state($entry->fresh());
        $inspection = $service->inspect($member, $author);
        $this->assertSame('differs', $inspection->state);

        $result = $service->take($member, $author, $this->fileInput($inspection));

        $this->assertSame('drafted', $result->status);
        $after = $publication->state($entry->fresh());
        $this->assertSame($before->publishedVersion, $after->publishedVersion);
        $this->assertSame($bytes, file_get_contents($target['absolute']), 'Take drafts; the file and the pin are unchanged');
        $head = app(\Rushing\Versioning\Contracts\VersionStore::class)->version($entry->fresh()->versionable(), $after->headVersion)->snapshot;
        $this->assertSame(['Edited MDX', 'A second paragraph'], array_map(fn (array $block) => $block['children'][0]['value'], $head['payload']));
        $this->assertSame('Help desk', $head['meta']['pageSettings']['title']);
        $this->assertSame('How to get help', $head['meta']['pageSettings']['description']);
        $this->assertSame(2, $head['meta']['pageSettings']['navOrder']);

        // Publishing the taken draft mirrors its settings back as the canonical header, with the published date
        // Publish stamps, so the file now reads as unchanged.
        $publication->publishVersion($entry->fresh(), $after->headVersion);
        $date = $entry->fresh()->seo_published_date;
        $this->assertSame("---\ntitle: Help desk\nnavOrder: 2\ndescription: How to get help\npublishedDate: {$date}\n---\n\nEdited MDX\n\nA second paragraph\n", file_get_contents($target['absolute']));
        $this->assertSame('unchanged', $service->inspect($member, $author)->state);
    }

    public function test_take_keeps_a_blocks_mdx_header_key_no_page_setting_declares_and_the_mirror_prints_it_back(): void
    {
        // ADR-0233 d3: a key nothing declares is kept in the version as written, so the file survives the round trip.
        [$entry, $member, $author, , $target, $publication] = $this->blocksMdxFileFixture();
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $bytes = "---\ntitle: Help\nnavOrder: 2\npublishedDate: 2026-10-01\naudience: admins\nschema_type: HowTo\n---\n\nEdited MDX\n";
        file_put_contents($target['absolute'], $bytes);

        $result = $service->take($member, $author, $this->fileInput($service->inspect($member, $author)));

        $this->assertSame('drafted', $result->status);
        $head = app(\Rushing\Versioning\Contracts\VersionStore::class)->version($entry->fresh()->versionable(), $result->headVersion)->snapshot;
        $this->assertSame(['audience' => 'admins', 'schema_type' => 'HowTo'], $head['meta']['pageSettings']['unclaimed']);
        $publication->publishVersion($entry->fresh(), $result->headVersion);
        $this->assertSame($bytes, file_get_contents($target['absolute']), 'mirror then Take then publish is byte-stable');
        $this->assertSame('unchanged', $service->inspect($member, $author)->state);
    }

    public function test_a_blocks_mdx_file_with_page_fields_and_unclaimed_keys_round_trips_byte_stable_through_mirror_and_take(): void
    {
        // ADR-0233 d3/d4: the mirror prints every key a file carries — page settings, the Page
        // Fields its parent declares, and the keys nothing declares — so mirror, Take, publish, mirror is byte-stable.
        [$entry, $member, $author, , $target, $publication] = $this->blocksMdxFileFixture();
        $parent = $this->recipesParent();
        $entry->forceFill(['parent_id' => $parent->id])->save();
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $bytes = "---\ntitle: Help\nsegment: help\nnavOrder: 2\npublishedDate: 2026-10-01\nservings: 4\nvegetarian: true\naudience: admins\nschema_type: HowTo\n---\n\nEdited MDX\n";
        file_put_contents($target['absolute'], $bytes);

        $result = $service->take($member, $author, $this->fileInput($service->inspect($member, $author)));
        $head = app(\Rushing\Versioning\Contracts\VersionStore::class)->version($entry->fresh()->versionable(), $result->headVersion)->snapshot;
        $this->assertSame(['servings' => 4, 'vegetarian' => true], $head['meta']['pageSettings']['fields']);
        $this->assertSame(['audience' => 'admins', 'schema_type' => 'HowTo'], $head['meta']['pageSettings']['unclaimed']);
        $publication->publishVersion($entry->fresh(), $result->headVersion);

        $this->assertSame($bytes, file_get_contents($target['absolute']));
        $this->assertSame('unchanged', $service->inspect($member, $author)->state);
        $records = app(\Splicewire\Beam\Ux\Bindings\ChildPageRecords::class)->read((string) $parent->id, 'site', null);
        $this->assertSame(['servings' => 4, 'vegetarian' => true], collect($records)->firstWhere('slug', 'file-mdx')['fields'] ?? null, 'the Page Fields are Record fields');
        $schema = app(\Splicewire\Beam\Ux\Bindings\ProfileCollections::class)->fieldSchema(\Splicewire\Beam\Ux\Bindings\CollectionSource::childPages('recipes', (string) $parent->id));
        $this->assertSame(['servings', 'cuisine', 'vegetarian'], array_keys($schema['properties']['fields']['properties']));
    }

    public function test_the_save_checks_a_childs_page_fields_against_the_class_its_parent_declares(): void
    {
        [$entry, , , , , $publication] = $this->blocksMdxFileFixture();
        $settings = fn (array $fields, ?string $parentId) => \Splicewire\Beam\Ux\Data\EntryPageSettingsData::from(['title' => 'Help', 'parentId' => $parentId, 'fields' => $fields]);
        $refused = function (callable $save, string $key): void {
            try {
                $save();
                $this->fail("Saved Page Fields the parent refuses: {$key}");
            } catch (ValidationException $failure) {
                $this->assertArrayHasKey($key, $failure->errors());
            }
        };

        $refused(fn () => $publication->recordDraft($entry->fresh(), self::BODY_ONE, null, $settings(['servings' => 4], null)), 'pageSettings.fields');
        $parent = $this->recipesParent();
        $refused(fn () => $publication->recordDraft($entry->fresh(), self::BODY_ONE, null, $settings(['colour' => 'red'], $parent->id)), 'pageSettings.fields.colour');
        $refused(fn () => $publication->recordDraft($entry->fresh(), self::BODY_ONE, null, $settings(['servings' => 'many'], $parent->id)), 'pageSettings.fields.servings');
        $refused(fn () => $publication->recordDraft($parent->fresh(), self::BODY_ONE, null, \Splicewire\Beam\Ux\Data\EntryPageSettingsData::from(['title' => 'Recipes', 'childFields' => 'unregistered'])), 'pageSettings.childFields');

        $publication->recordDraft($entry->fresh(), self::BODY_ONE, null, $settings(['vegetarian' => false, 'servings' => 2], $parent->id));
        $head = app(\Rushing\Versioning\Contracts\VersionStore::class)->version($entry->fresh()->versionable(), $publication->state($entry->fresh())->headVersion)->snapshot;
        $this->assertSame(['servings' => 2, 'vegetarian' => false], $head['meta']['pageSettings']['fields'], 'normalized to the declaration order');
        $envelope = app(\Splicewire\Beam\Ux\Particle\EntryBodyEnvelope::class)->of($entry->fresh()->forceFill(['parent_id' => $parent->id]), self::BODY_ONE);
        $this->assertSame(['recipe'], $envelope->pageFields['names']);
        $this->assertSame(['servings', 'cuisine', 'vegetarian'], array_keys($envelope->pageFields['schema']['properties']));
    }

    public function test_an_unclaimed_key_that_names_a_declared_key_is_refused_and_never_overrides_the_file(): void
    {
        // Unchecked, unclaimed['title'] would print over the page's own title while the version held
        // another, and a registration-only key (realm) would be read back onto the row by the next import.
        [$entry, , , , , $publication] = $this->blocksMdxFileFixture();
        $parent = $this->recipesParent();
        $draft = fn (array $unclaimed, ?string $parentId = null) => $publication->recordDraft($entry->fresh(), self::BODY_ONE, null,
            \Splicewire\Beam\Ux\Data\EntryPageSettingsData::from(['title' => 'Help', 'parentId' => $parentId, 'unclaimed' => $unclaimed]));
        foreach ([[['title' => 'Injected'], null, 'title'], [['realm' => 'operator'], null, 'realm'], [['servings' => '9'], $parent->id, 'servings']] as [$unclaimed, $parentId, $key]) {
            try {
                $draft($unclaimed, $parentId);
                $this->fail("Kept a declared key as unclaimed: {$key}");
            } catch (ValidationException $failure) {
                $this->assertArrayHasKey("pageSettings.unclaimed.{$key}", $failure->errors());
            }
        }
        $this->assertFalse(\Illuminate\Support\Facades\Validator::make(
            ['unclaimed' => ['nav_order' => '1']], ['unclaimed' => \Splicewire\Beam\Ux\Data\EntryPageSettingsData::rules()['unclaimed']])->passes(),
            'the page-settings input rule refuses it too');
        $this->expectException(\InvalidArgumentException::class);
        \Splicewire\Beam\Ux\Containment\PageFields::check(Fixtures\CollidingFields::class, []);
    }

    public function test_unknown_header_keys_named_like_storage_fields_are_kept_and_round_trip(): void
    {
        // parent_id, fields and unclaimed are this package's storage names, not frontmatter, so
        // a file that carries them keeps them as unclaimed keys like any other (ADR-0233 d3).
        [$entry, $member, $author, , $target, $publication] = $this->blocksMdxFileFixture();
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $bytes = "---\ntitle: Help\nnavOrder: 2\npublishedDate: 2026-10-01\nfields: legacy\nparent_id: docs\nunclaimed: yes\n---\n\nEdited MDX\n";
        file_put_contents($target['absolute'], $bytes);

        $result = $service->take($member, $author, $this->fileInput($service->inspect($member, $author)));
        $head = app(\Rushing\Versioning\Contracts\VersionStore::class)->version($entry->fresh()->versionable(), $result->headVersion)->snapshot;
        $this->assertSame(['fields' => 'legacy', 'parent_id' => 'docs', 'unclaimed' => 'yes'], $head['meta']['pageSettings']['unclaimed']);
        $this->assertNull($head['meta']['pageSettings']['parentId'], 'a header key never sets the parent');
        $publication->publishVersion($entry->fresh(), $result->headVersion);

        $this->assertSame($bytes, file_get_contents($target['absolute']));
        $this->assertTrue(\Illuminate\Support\Facades\Validator::make(['unclaimed' => ['parent_id' => 'docs', 'fields' => 'legacy']],
            ['unclaimed' => \Splicewire\Beam\Ux\Data\EntryPageSettingsData::rules()['unclaimed']])->passes());
    }

    public function test_page_fields_answer_to_the_parent_the_draft_names_not_the_row(): void
    {
        // A draft that moves a page to the root, or under another parent, is checked against where
        // it is going, not the parent its row still names.
        [$entry, , , , , $publication] = $this->blocksMdxFileFixture();
        $recipes = $this->recipesParent();
        $plain = $this->publishedPage(self::BODY_ONE);
        $entry->forceFill(['parent_id' => $recipes->id])->save();
        $draft = fn (?string $parentId) => $publication->recordDraft($entry->fresh(), self::BODY_ONE, null,
            \Splicewire\Beam\Ux\Data\EntryPageSettingsData::from(['title' => 'Help', 'parentId' => $parentId, 'fields' => ['servings' => 4]]));
        foreach (['to the root' => null, 'under a parent that declares none' => (string) $plain->id] as $move => $parentId) {
            try {
                $draft($parentId);
                $this->fail("Checked a move {$move} against the old parent");
            } catch (ValidationException $failure) {
                $this->assertArrayHasKey('pageSettings.fields', $failure->errors());
            }
        }

        $draft((string) $recipes->id);
        $particle = $entry->fresh()->particle;
        $particle->meta = [...$particle->meta, 'pageSettings' => [...$particle->meta['pageSettings'], 'parentId' => null, 'fields' => []]];
        $particle->save();
        $this->assertNull(app(\Splicewire\Beam\Ux\Particle\EntryBodyEnvelope::class)->of($entry->fresh(), self::BODY_ONE)->pageFields['schema'],
            'the envelope offers the fields of the parent the working copy names');
    }

    public function test_a_release_records_a_blocks_mdx_page_with_its_frontmatter_header(): void
    {
        // The mirror writes the header; the recorded blob must be those same bytes, not the bare body.
        [$repo, $git] = $this->recordingRepository();
        $this->holdMdxAsBlocksWithParagraphLens();
        $entry = BeamUxEntry::create(['slug' => 'recorded-mdx', 'type' => 'page', 'format' => 'mdx', 'realm' => 'site', 'title' => 'Help', 'nav_order' => 2]);
        $publication = app(EntryPublication::class);
        $publication->write($entry, [['kind' => 'block', 'name' => 'p', 'isComponent' => false, 'dynamic' => false, 'props' => [], 'children' => [['kind' => 'text', 'value' => 'First']]]]);
        $publication->publishAuthoredBody($entry->fresh());
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $path = app(\Splicewire\Beam\Ux\Placement\PlacementResolver::class)->resolve($entry)->pathFor($entry);
        $draft = $publication->recordDraft($entry->fresh(), [['kind' => 'block', 'name' => 'p', 'isComponent' => false, 'dynamic' => false, 'props' => [], 'children' => [['kind' => 'text', 'value' => 'Second']]]]);

        $state = EntryPublishOp::handle($entry->fresh(), Request::create('/', 'POST', ['ref' => $draft->headVersion]), $author);

        $receipt = app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class)->receipt(\Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id));
        $this->assertSame('recorded', $receipt?->state, $receipt?->error ?? '');
        $this->assertStringStartsWith("---\ntitle: Help\nnavOrder: 2\n", file_get_contents($repo.'/'.$path));
        $this->assertSame(file_get_contents($repo.'/'.$path), $git(['show', 'HEAD:'.$path])."\n");
    }

    public function test_publishing_a_new_file_language_moves_the_mirror_and_keeps_an_edited_old_file(): void
    {
        // ADR-0233 d5: Publish moves the mirror file. The old file goes only while it holds the published bytes.
        $directory = $this->ownedFileFixtureRoot().'/moves';
        mkdir($directory, 0700);
        config(['filesystems.disks.moves' => ['driver' => 'local', 'root' => $directory], 'beam.ux.storage.mirror_disk' => 'moves']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->app->forgetInstance(EntryPublication::class);
        $this->holdMdxAsBlocksWithParagraphLens();
        [$moved, $oldPath, $publication] = $this->publishedTsxPage('moved');
        [$edited, $editedPath] = $this->publishedTsxPage('edited');
        file_put_contents($directory.'/'.$editedPath, "// edited by hand\n");

        foreach ([$moved, $edited] as $entry) {
            $draft = $publication->recordDraft($entry->fresh(), self::PARAGRAPH, null,
                \Splicewire\Beam\Ux\Data\EntryPageSettingsData::from(['title' => 'Help', 'navOrder' => 2, 'publishedDate' => '2026-10-01', 'fileLanguage' => 'mdx']));
            $publication->publishVersion($entry->fresh(), $draft->headVersion);
        }

        $this->assertSame('mdx', $moved->fresh()->format->value);
        $this->assertFileDoesNotExist($directory.'/'.$oldPath);
        $this->assertSame("---\ntitle: Help\nnavOrder: 2\npublishedDate: 2026-10-01\n---\n\nMoved\n", file_get_contents($directory.'/help/page/moved.mdx'));
        $this->assertSame("// edited by hand\n", file_get_contents($directory.'/'.$editedPath), 'an edited old file is never destroyed');
        $this->assertFileExists($directory.'/help/page/edited.mdx');
    }

    public function test_a_release_records_a_file_language_move_as_one_commit_and_refuses_an_edited_old_file(): void
    {
        // ADR-0233 d5 with ADR-0226 d3: the move is ONE private-index commit, the old path deleted and the new one added, and the
        // frozen delete keeps the mirror-drift refusal for an old file someone edited.
        [$repo, $git] = $this->recordingRepository();
        $this->holdMdxAsBlocksWithParagraphLens();
        [$moved, $oldPath, $publication] = $this->publishedTsxPage('moved');
        [$edited, $editedPath] = $this->publishedTsxPage('edited');
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $git(['add', '--', $oldPath, $editedPath]);
        $git(['commit', '-m', 'published tsx pages']);
        $base = $git(['rev-parse', 'HEAD']);
        $toMdx = fn (BeamUxEntry $entry) => EntryPublishOp::handle($entry->fresh(), Request::create('/', 'POST', ['ref' => $publication->recordDraft($entry->fresh(), self::PARAGRAPH, null,
            \Splicewire\Beam\Ux\Data\EntryPageSettingsData::from(['title' => 'Help', 'navOrder' => 2, 'publishedDate' => '2026-10-01', 'fileLanguage' => 'mdx']))->headVersion]), $author);
        $receipt = fn ($state) => app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class)->receipt(\Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id));

        $recorded = $receipt($toMdx($moved));

        $this->assertSame('recorded', $recorded?->state, $recorded?->error ?? '');
        $this->assertSame('1', $git(['rev-list', '--count', $base.'..HEAD']));
        $this->assertSame(['help/page/moved.mdx', $oldPath], (function () use ($git) {
            $paths = explode("\n", $git(['diff-tree', '--no-commit-id', '--name-only', '-r', 'HEAD']));
            sort($paths);

            return $paths;
        })());
        $this->assertFileDoesNotExist($repo.'/'.$oldPath);
        $this->assertSame(file_get_contents($repo.'/help/page/moved.mdx'), $git(['show', 'HEAD:help/page/moved.mdx'])."\n");
        $this->assertSame('', $git(['ls-tree', 'HEAD', '--', $oldPath]));

        $head = $git(['rev-parse', 'HEAD']);
        file_put_contents($repo.'/'.$editedPath, "// edited by hand\n");
        $refused = $receipt($toMdx($edited));
        $this->assertNotSame('recorded', $refused?->state);
        $this->assertStringContainsString('mirror-drift', (string) $refused?->error);
        $this->assertSame($head, $git(['rev-parse', 'HEAD']), 'no commit');
        $this->assertSame("// edited by hand\n", file_get_contents($repo.'/'.$editedPath));
    }

    public function test_a_page_offers_and_takes_only_the_file_languages_its_host_writes(): void
    {
        // ADR-0233 d5/d6: tsx always, mdx where MDX holds blocks, none for a Hosted site's page.
        $entry = $this->publishedPage(self::BODY_ONE);
        $publication = app(EntryPublication::class);
        $envelope = fn () => app(\Splicewire\Beam\Ux\Particle\EntryBodyEnvelope::class)->of($entry->fresh(), self::BODY_ONE);
        $this->assertSame(['tsx'], $envelope()->fileLanguages);
        try {
            $publication->recordDraft($entry->fresh(), self::BODY_ONE, null, \Splicewire\Beam\Ux\Data\EntryPageSettingsData::from(['title' => 'One', 'fileLanguage' => 'mdx']));
            $this->fail('A page took mdx on a host that keeps MDX as source');
        } catch (ValidationException $failure) {
            $this->assertArrayHasKey('pageSettings.fileLanguage', $failure->errors());
        }

        config(['beam.ux.mdx.holds_blocks' => true]);
        $this->assertSame(['tsx', 'mdx'], $envelope()->fileLanguages);
        $this->bindSplitTenancy();
        $this->assertSame([], $envelope()->fileLanguages);
    }

    public function test_a_new_hosted_page_has_no_file_language_keeps_the_tsx_codec_and_is_never_mirrored(): void
    {
        // ADR-0233 d6: a Hosted site's page has no File Language and no file. Its format stays the
        // tsx codec it had before File Languages existed (the column is NOT NULL); nothing offers it a language or
        // mirrors it, whether the field is omitted or named.
        $directory = $this->ownedFileFixtureRoot().'/hosted';
        mkdir($directory, 0700);
        config(['filesystems.disks.hosted' => ['driver' => 'local', 'root' => $directory], 'beam.ux.storage.mirror_disk' => 'hosted', 'beam.ux.mdx.holds_blocks' => true]);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->app->forgetInstance(EntryPublication::class);
        $this->bindSplitTenancy();
        $input = ['type' => 'page', 'title' => 'Tenant page', 'slug' => 'tenant-page', 'realm' => 'site'];

        $attributes = \Splicewire\Beam\Ux\Data\BeamUxEntryInputData::from($input)->toModelAttributes();

        $this->assertSame('tsx', $attributes['format'], 'omitted: the pre-F codec, not a File Language');
        foreach (['tsx', 'mdx'] as $named) {
            try {
                \Splicewire\Beam\Ux\Data\BeamUxEntryInputData::from([...$input, 'fileLanguage' => $named])->toModelAttributes();
                $this->fail("A Hosted page was given the File Language {$named}");
            } catch (ValidationException $failure) {
                $this->assertArrayHasKey('fileLanguage', $failure->errors());
            }
        }
        $entry = BeamUxEntry::create([...$attributes, 'namespace' => 'tenant']);
        $this->assertNull(\Splicewire\Beam\Ux\Format\FileLanguage::of($entry));
        $this->assertNull(\Splicewire\Beam\Ux\Data\EntryPageSettingsData::fromEntry($entry)->fileLanguage);
        $this->assertSame([], app(\Splicewire\Beam\Ux\Particle\EntryBodyEnvelope::class)->of($entry, self::BODY_ONE)->fileLanguages);
        $publication = app(EntryPublication::class);
        $publication->write($entry, self::BODY_ONE);
        $publication->publishAuthoredBody($entry->fresh());
        $this->assertNotNull($entry->fresh()->published_version);
        $this->assertSame([], array_values(array_diff(scandir($directory), ['.', '..'])), 'nothing is mirrored for a Hosted page');

        // Its page settings name no File Language either, not even the tsx codec it has.
        foreach (['tsx', 'mdx'] as $named) {
            try {
                $publication->recordDraft($entry->fresh(), self::BODY_ONE, null, \Splicewire\Beam\Ux\Data\EntryPageSettingsData::from(['title' => 'Tenant page', 'fileLanguage' => $named]));
                $this->fail("A Hosted draft named the File Language {$named}");
            } catch (ValidationException $failure) {
                $this->assertArrayHasKey('pageSettings.fileLanguage', $failure->errors());
            }
        }
        // A version that names one anyway (written before this check) is refused at Publish too.
        $publication->recordDraft($entry->fresh(), self::BODY_TWO, null, \Splicewire\Beam\Ux\Data\EntryPageSettingsData::from(['title' => 'Tenant page']));
        $particle = $entry->fresh()->particle;
        $particle->meta = [...$particle->meta, 'pageSettings' => [...$particle->meta['pageSettings'], 'fileLanguage' => 'tsx']];
        $particle->save();
        $legacy = app(\Rushing\Versioning\Contracts\VersionStore::class)->snapshot($particle, 'legacy');
        try {
            $publication->publishVersion($entry->fresh(), (string) $legacy->id);
            $this->fail('A Hosted version naming tsx was published');
        } catch (ValidationException $failure) {
            $this->assertArrayHasKey('pageSettings.fileLanguage', $failure->errors());
        }
    }

    /** @return array{0: BeamUxEntry, 1: string, 2: EntryPublication} a published tsx page and its mirror path */
    private function publishedTsxPage(string $slug): array
    {
        $entry = BeamUxEntry::create(['slug' => $slug, 'type' => 'page', 'format' => 'tsx', 'realm' => 'site', 'namespace' => 'help', 'title' => 'Help', 'nav_order' => 2]);
        $publication = app(EntryPublication::class);
        $publication->write($entry, [['kind' => 'block', 'name' => 'p', 'isComponent' => false, 'dynamic' => false, 'props' => [], 'children' => [['kind' => 'text', 'value' => 'First']]]]);
        $publication->publishAuthoredBody($entry->fresh());
        $path = app(\Splicewire\Beam\Ux\Placement\PlacementResolver::class)->resolve($entry->fresh())->pathFor($entry->fresh());
        $this->assertSame("help/page/{$slug}.tsx", $path);

        return [$entry->fresh(), $path, $publication];
    }

    /** A published parent page whose children carry the host's `recipe` Page Fields (ADR-0233 d4). */
    private function recipesParent(): BeamUxEntry
    {
        (require dirname(__DIR__).'/database/migrations/shared/add_child_fields_to_beam_ux_entries_table.php.stub')->up();
        config(['beam.ux.page_fields' => ['recipe' => Fixtures\RecipeFields::class]]);
        $parent = $this->publishedPage(self::BODY_ONE);
        $parent->forceFill(['child_fields' => 'recipe', 'title' => 'Recipes'])->save();

        return $parent->fresh();
    }

    public function test_the_doctor_fails_while_mdx_holds_blocks_is_on_and_a_stored_mdx_page_still_holds_source(): void
    {
        $audit = new \Splicewire\Beam\Ux\Doctor\BeamUxMdxPagesAudit;
        $legacy = BeamUxEntry::create(['slug' => 'legacy-mdx', 'type' => 'page', 'format' => 'mdx', 'realm' => 'site', 'title' => 'Legacy']);
        app(EntryPublication::class)->write($legacy, ['frontmatter' => ['title' => 'Legacy'], 'content' => "\n# Legacy\n"]);
        $this->assertSame('pass', $audit->run()[0]->status->value, 'a gate that is off passes');

        $this->blocksMdxFileFixture();
        $gate = $audit->run()[0];

        $this->assertSame('fail', $gate->status->value);
        $this->assertStringContainsString('1 of 2 MDX pages still hold source (legacy-mdx)', $gate->detail);
        $legacy->forceFill(['format' => 'tsx'])->save();
        $this->assertSame('pass', $audit->run()[0]->status->value);
    }

    public function test_the_doctor_reports_the_frontmatter_keys_published_pages_keep(): void
    {
        [$entry, $member, $author, , $target, $publication] = $this->blocksMdxFileFixture();
        $audit = new \Splicewire\Beam\Ux\Doctor\BeamUxMdxPagesAudit;
        $this->assertSame('pass', $audit->run()[1]->status->value);
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        file_put_contents($target['absolute'], "---\ntitle: Help\nnavOrder: 2\naudience: admins\n---\n\nPublished MDX\n");
        $result = $service->take($member, $author, $this->fileInput($service->inspect($member, $author)));
        $publication->publishVersion($entry->fresh(), $result->headVersion);

        $unclaimed = $audit->run()[1];

        $this->assertSame('warn', $unclaimed->status->value);
        $this->assertStringContainsString('file-mdx (audience)', $unclaimed->detail);
    }

    public function test_a_page_setting_the_frontmatter_grammar_cannot_carry_is_refused_on_a_blocks_mdx_page(): void
    {
        [$entry, , , , , $publication] = $this->blocksMdxFileFixture();
        $settings = \Splicewire\Beam\Ux\Data\EntryPageSettingsData::from(['title' => 'Help', 'navOrder' => 2, 'description' => "Two\nlines"]);

        try {
            $publication->recordDraft($entry->fresh(), self::BODY_ONE, null, $settings);
            $this->fail('A two-line description was saved on an MDX page');
        } catch (ValidationException $failure) {
            $this->assertArrayHasKey('pageSettings.description', $failure->errors());
        }
    }

    public function test_tsx_file_take_lowers_source_to_blocks_and_records_only_a_draft(): void
    {
        $root = $this->ownedFileFixtureRoot();
        $directory = $root.'/tsx-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        config(['filesystems.disks.tsx-file' => ['driver' => 'local', 'root' => $directory], 'beam.ux.storage.mirror_disk' => 'tsx-file']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->app->forgetInstance(EntryPublication::class);
        [$releases, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn () => true);
        $entry = BeamUxEntry::create(['slug' => 'file-tsx', 'type' => 'page', 'format' => 'tsx', 'realm' => 'site']);
        $publication = app(EntryPublication::class);
        $publication->write($entry, self::BODY_ONE);
        $publication->publishAuthoredBody($entry);
        $release = $releases->requestOne($entry->fresh(), $publication->state($entry->fresh())->headVersion, $author);
        $member = $release->members()->sole();
        $target = app(\Splicewire\Beam\Ux\Files\LocalThemeFile::class)->target($entry->fresh());
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $before = $publication->state($entry->fresh());

        $this->app->instance(TsxLens::class, new class implements TsxLens
        {
            public function lower(string $source): array
            {
                if ($source !== '<h2>Two</h2>') {
                    throw new \LogicException('Unexpected TSX source in fake lens.');
                }

                return [[
                    'kind' => 'block', 'name' => 'h2', 'isComponent' => false, 'dynamic' => false,
                    'props' => [], 'children' => [['kind' => 'text', 'value' => 'Two']],
                ]];
            }
        });
        $this->app->instance(SourceToBlocks::class, new SourceToBlocks(app(TsxLens::class)));
        file_put_contents($target['absolute'], '<h2>Two</h2>');

        $inspection = $service->inspect($member, $author);
        $this->assertSame('differs', $inspection->state);
        $this->assertSame('tsx', $inspection->format);
        $result = $service->take($member, $author, $this->fileInput($inspection));

        $after = $publication->state($entry->fresh());
        $this->assertSame('drafted', $result->status);
        $this->assertSame($before->publishedVersion, $after->publishedVersion);
        $this->assertNotSame($before->headVersion, $after->headVersion);
        $version = app(\Rushing\Versioning\Contracts\VersionStore::class)->version($entry->fresh()->versionable(), $after->headVersion);
        $this->assertSame('Two', $version->snapshot['payload'][0]['children'][0]['value']);
        $this->assertSame('<h2>Two</h2>', file_get_contents($target['absolute']));
    }

    public function test_take_all_as_drafts_uses_one_exact_batch_and_refuses_if_any_file_moved(): void
    {
        [$one, $oneMember, $author, $body, $oneTarget, $publication] = $this->themeFileFixture();
        $two = BeamUxEntry::create(['slug' => 'file-theme-two', 'type' => 'theme', 'format' => 'css', 'realm' => 'site', 'namespace' => 'theme']);
        $publication->write($two, $body);
        $publication->publishAuthoredBody($two);
        $release = app(\Splicewire\Beam\Ux\Release\ReleaseService::class)->create($one, 'Batch file drafts', $author);
        app(\Splicewire\Beam\Ux\Release\ReleaseService::class)->putMember($release, $one->id,
            $publication->state($one->fresh())->headVersion, $author);
        app(\Splicewire\Beam\Ux\Release\ReleaseService::class)->putMember($release, $two->id,
            $publication->state($two->fresh())->headVersion, $author);
        app(\Splicewire\Beam\Ux\Release\ReleaseService::class)->transition($release, 'publish', $author);
        $members = $release->members()->orderBy('entry_id')->get();
        $oneMember = $members->firstWhere('entry_id', $one->id);
        $twoMember = $members->firstWhere('entry_id', $two->id);
        $twoTarget = app(\Splicewire\Beam\Ux\Files\LocalThemeFile::class)->target($two->fresh());
        $changed = $body;
        $changed['site']['accent'] = '#aabbcc';
        file_put_contents($oneTarget['absolute'], $one->codec()->decode($changed));
        file_put_contents($twoTarget['absolute'], $two->codec()->decode($changed));

        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $inspection = $service->inspect($oneMember, $author);
        $this->assertTrue($inspection->canTakeAll);
        $this->assertCount(2, $inspection->takeAllItems);
        $tokens = array_map(fn (array $item): array => array_diff_key($item, ['path' => true]), $inspection->takeAllItems);
        $input = new \Splicewire\Beam\Ux\Data\FileBatchReconcileInputData($tokens, true);
        $beforeOne = $publication->state($one->fresh());
        $beforeTwo = $publication->state($two->fresh());
        file_put_contents($twoTarget['absolute'], 'changed after batch inspection');
        $this->assertFileConflict('file-moved', fn () => $service->takeAll($oneMember, $author, $input));
        $this->assertEquals($beforeOne, $publication->state($one->fresh()));
        $this->assertEquals($beforeTwo, $publication->state($two->fresh()));

        file_put_contents($twoTarget['absolute'], $two->codec()->decode($changed));
        $inspection = $service->inspect($oneMember, $author);
        $beforeOne = $publication->state($one->fresh());
        $beforeTwo = $publication->state($two->fresh());
        $result = $service->takeAll($oneMember, $author,
            new \Splicewire\Beam\Ux\Data\FileBatchReconcileInputData(array_map(
                fn (array $item): array => array_diff_key($item, ['path' => true]), $inspection->takeAllItems), true));
        $this->assertSame(2, $result->count);
        $this->assertSame(['drafted', 'drafted'], array_map(fn ($entry) => $entry->status, $result->entries));
        $afterOne = $publication->state($one->fresh());
        $afterTwo = $publication->state($two->fresh());
        $this->assertSame($beforeOne->publishedVersion, $afterOne->publishedVersion);
        $this->assertSame($beforeTwo->publishedVersion, $afterTwo->publishedVersion);
        $this->assertNotSame($beforeOne->headVersion, $afterOne->headVersion);
        $this->assertNotSame($beforeTwo->headVersion, $afterTwo->headVersion);
        $this->assertSame($one->codec()->decode($changed), file_get_contents($oneTarget['absolute']));
        $this->assertSame($two->codec()->decode($changed), file_get_contents($twoTarget['absolute']));
    }

    public function test_missing_mdx_restore_preserves_an_appearing_file_and_short_write(): void
    {
        [$entry, $member, $author, $body, $target, $publication] = $this->mdxFileFixture();
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        unlink($target['absolute']);
        $input = $this->fileInput($service->inspect($member, $author));
        $before = $publication->state($entry->fresh());
        file_put_contents($target['absolute'], 'My external edit');
        $this->assertFileConflict('file-moved', fn () => $service->restore($member, $author, $input));
        $this->assertSame('My external edit', file_get_contents($target['absolute']));
        unlink($target['absolute']);
        $short = new class extends \Splicewire\Beam\Ux\Files\LocalThemeFile
        {
            private int $writes = 0;

            protected function write($stream, string $bytes): int|false
            {
                return $this->writes++ === 0 ? fwrite($stream, substr($bytes, 0, 5)) : 0;
            }
        };
        $failing = new \Splicewire\Beam\Ux\Files\ThemeReconciliation($short, app(\Splicewire\Beam\Ux\Files\CanonicalTheme::class), app(\Splicewire\Beam\Ux\Files\CanonicalMdx::class));
        try {
            $failing->restore($member, $author, $this->fileInput($failing->inspect($member, $author)));
            $this->fail('An incomplete Restore must not report success');
        } catch (\Splicewire\Beam\Ux\Files\FileConflict $failure) {
            $this->assertSame(503, $failure->status);
            $this->assertSame('incomplete', $failure->reason);
        }
        $this->assertSame("---\nt", file_get_contents($target['absolute']));
        $this->assertEquals($before, $publication->state($entry->fresh()));
    }

    public function test_missing_file_restore_is_exclusive_and_preserves_draft_history(): void
    {
        [$entry, $member, $author, $body, $target, $publication] = $this->themeFileFixture();
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $published = file_get_contents($target['absolute']);
        $body['site']['accent'] = '#abcdef';
        $publication->draftFromBase($entry, $body, $publication->state($entry)->headVersion);
        unlink($target['absolute']);
        $inspection = $service->inspect($member, $author);
        $this->assertSame('missing', $inspection->state);
        $before = $publication->state($entry->fresh());
        $result = $service->restore($member, $author, $this->fileInput($inspection));
        $this->assertSame('restored', $result->status);
        $this->assertEquals($before, $publication->state($entry->fresh()));
        $this->assertSame($published, file_get_contents($target['absolute']));
        unlink($target['absolute']);
        $inspection = $service->inspect($member, $author);
        file_put_contents($target['absolute'], 'later manual bytes');
        try {
            $service->restore($member, $author, $this->fileInput($inspection));
            $this->fail('An appearing file was overwritten');
        } catch (\Splicewire\Beam\Ux\Files\FileConflict $failure) {
            $this->assertSame('file-moved', $failure->reason);
            $this->assertSame('later manual bytes', file_get_contents($target['absolute']));
            $this->assertEquals($before, $publication->state($entry->fresh()));
        }
    }

    public function test_file_invalid_sources_never_create_versions_or_change_pin_file_or_receipt(): void
    {
        [$entry, $member, $author, $body, $target, $publication] = $this->themeFileFixture();
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $canonical = $entry->codec()->decode($body);
        $dropped = $body;
        unset($dropped['shell']);
        $font = $body;
        $font['canvas']['fontBody'] = '#abcdef';
        $badColor = $body;
        $badColor['site']['accent'] = 'not-color';
        $sources = ['garbage', '', ':root { nope }', $canonical.'/* ignored */',
            str_replace('--theme-site-accent:', '--theme-site-accent: #000; --theme-site-accent:', $canonical),
            $entry->codec()->decode($dropped), $entry->codec()->decode($font), $entry->codec()->decode($badColor),
            $entry->codec()->decode([]), str_repeat('x', 4194305), "\xff\xfe"];
        $before = $publication->state($entry);
        foreach ($sources as $source) {
            file_put_contents($target['absolute'], $source);
            $inspection = $service->inspect($member, $author);
            $this->assertFalse($inspection->canTake);
            // Direct clients cannot bypass the inspected refusal with otherwise current preconditions.
            $input = new \Splicewire\Beam\Ux\Data\FileReconcileInputData($before->headVersion, $before->publishedVersion,
                true, hash('sha256', $source), $target['fingerprint'], true);
            try {
                $service->take($member, $author, $input);
                $this->fail('Invalid import accepted: '.substr(json_encode($source), 0, 240));
            } catch (\Splicewire\Beam\Ux\Files\FileConflict $failure) {
                $this->assertSame(422, $failure->status);
            }
            $this->assertEquals($before, $publication->state($entry->fresh()));
            $this->assertSame($source, file_get_contents($target['absolute']));
        }
    }

    public function test_file_stale_head_hash_placement_and_validation_race_refuse_without_write(): void
    {
        [$entry, $member, $author, $body, $target, $publication] = $this->themeFileFixture();
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $body['site']['accent'] = '#abcdef';
        file_put_contents($target['absolute'], $entry->codec()->decode($body));
        $inspection = $service->inspect($member, $author);
        $publication->draftFromBase($entry, $body, $inspection->workingHeadVersion);
        $this->assertFileConflict('head-moved', fn () => $service->take($member, $author, $this->fileInput($inspection)));
        $inspection = $service->inspect($member, $author);
        $before = $publication->state($entry->fresh());
        file_put_contents($target['absolute'], 'new bytes');
        $this->assertFileConflict('file-moved', fn () => $service->take($member, $author, $this->fileInput($inspection)));
        file_put_contents($target['absolute'], $entry->codec()->decode($body));
        $input = $this->fileInput($service->inspect($member, $author));
        $input->fingerprint = str_repeat('0', 64);
        $this->assertFileConflict('placement-moved', fn () => $service->take($member, $author, $input));
        $inspection = $service->inspect($member, $author);
        $validator = new class($target['absolute']) extends \Splicewire\Beam\Ux\Files\CanonicalTheme
        {
            public function __construct(private string $path) {}

            public function decode(string $bytes, array $published): array
            {
                $body = parent::decode($bytes, $published);
                file_put_contents($this->path, 'external change during validation');

                return $body;
            }
        };
        $racing = new \Splicewire\Beam\Ux\Files\ThemeReconciliation(app(\Splicewire\Beam\Ux\Files\LocalThemeFile::class), $validator);
        $this->assertFileConflict('file-moved', fn () => $racing->take($member, $author, $this->fileInput($inspection)));
        $this->assertSame('external change during validation', file_get_contents($target['absolute']));
        $this->assertEquals($before, $publication->state($entry->fresh()));
    }

    private function assertFileConflict(string $reason, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected file conflict '.$reason);
        } catch (\Splicewire\Beam\Ux\Files\FileConflict $failure) {
            $this->assertSame($reason, $failure->reason);
        }
    }

    public function test_file_restore_refuses_actual_exclusive_create_race_and_preserves_short_write(): void
    {
        [$entry, $member, $author, $body, $target, $publication] = $this->themeFileFixture();
        $before = $publication->state($entry);
        unlink($target['absolute']);
        $base = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $input = $this->fileInput($base->inspect($member, $author));
        $files = new class extends \Splicewire\Beam\Ux\Files\LocalThemeFile
        {
            public function create(array $target, string $bytes): void
            {
                file_put_contents($target['absolute'], 'external file at exclusive create');
                parent::create($target, $bytes);
            }
        };
        $racing = new \Splicewire\Beam\Ux\Files\ThemeReconciliation($files, app(\Splicewire\Beam\Ux\Files\CanonicalTheme::class));
        $this->assertFileConflict('file-moved', fn () => $racing->restore($member, $author, $input));
        $this->assertSame('external file at exclusive create', file_get_contents($target['absolute']));
        unlink($target['absolute']);
        $files = new class extends \Splicewire\Beam\Ux\Files\LocalThemeFile
        {
            private int $writes = 0;

            protected function write($stream, string $bytes): int|false
            {
                return $this->writes++ === 0 ? fwrite($stream, substr($bytes, 0, 7)) : false;
            }
        };
        $broken = new \Splicewire\Beam\Ux\Files\ThemeReconciliation($files, app(\Splicewire\Beam\Ux\Files\CanonicalTheme::class));
        $input = $this->fileInput($base->inspect($member, $author));
        $this->assertFileConflict('incomplete', fn () => $broken->restore($member, $author, $input));
        $partial = file_get_contents($target['absolute']);
        $this->assertSame(7, strlen($partial));
        $this->assertFileConflict('file-moved', fn () => $base->restore($member, $author, $input));
        $this->assertFileConflict('file-exists', fn () => $base->restore($member, $author, $this->fileInput($base->inspect($member, $author))));
        $this->assertSame($partial, file_get_contents($target['absolute']));
        $this->assertEquals($before, $publication->state($entry->fresh()));
    }

    public function test_file_restore_identical_is_explicit_noop_and_symlink_is_not_read(): void
    {
        [$entry, $member, $author, $body, $target, $publication] = $this->themeFileFixture();
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $before = $publication->state($entry);
        $this->assertSame('unchanged', $service->restore($member, $author, $this->fileInput($service->inspect($member, $author)))->status);
        unlink($target['absolute']);
        $outside = dirname($target['absolute']).'/private.txt';
        file_put_contents($outside, 'private');
        symlink($outside, $target['absolute']);
        $inspection = $service->inspect($member, $author);
        $this->assertSame('unsupported', $inspection->state);
        $this->assertNull($inspection->localSource);
        $this->assertNull($inspection->fileSha256);
        $this->assertSame('private', file_get_contents($outside));
        $this->assertEquals($before, $publication->state($entry->fresh()));
    }

    public function test_file_direct_publisher_without_edit_cannot_inspect_or_import_or_restore(): void
    {
        [$entry, $member, $author, $body, $target, $publication] = $this->themeFileFixture();
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $input = $this->fileInput($service->inspect($member, $author));
        \Illuminate\Support\Facades\Gate::policy(BeamUxEntry::class, AllowPublishDenyUpdateEntryPolicy::class);
        $before = $publication->state($entry);
        foreach ([fn () => $service->inspect($member, $author), fn () => $service->take($member, $author, $input), fn () => $service->restore($member, $author, $input)] as $operation) {
            try {
                $operation();
                $this->fail('Direct publication granted file edit');
            } catch (\Illuminate\Auth\Access\AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertEquals($before, $publication->state($entry->fresh()));
    }

    public function test_file_path_case_alias_submodule_and_nonregular_refuse_without_source_exposure(): void
    {
        [$entry, $member, $author, $body, $target, $publication] = $this->themeFileFixture();
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $parent = dirname($target['absolute']);
        $name = basename($target['absolute']);
        $alias = $parent.'/'.strtoupper($name);
        rename($target['absolute'], $alias);
        $this->assertSame('unsupported', $service->inspect($member, $author)->state);
        rename($alias, $target['absolute']);
        unlink($target['absolute']);
        mkdir($target['absolute']);
        $this->assertNull($service->inspect($member, $author)->localSource);
        rmdir($target['absolute']);
        $root = config('filesystems.disks.theme-file.root');
        mkdir($root.'/.git');
        file_put_contents($root.'/.gitmodules', "[submodule \"mirror\"]\npath = ".explode('/', $target['path'])[0]."\n");
        $this->assertSame('unsupported', $service->inspect($member, $author)->state);
    }

    public function test_file_active_unknown_tenancy_and_revoked_author_refuse_before_local_io(): void
    {
        [$entry, $member, $author, $body, $target, $publication] = $this->themeFileFixture();
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $input = $this->fileInput($service->inspect($member, $author));
        $before = $publication->state($entry);
        foreach (['active', 'unknown', 'throwing'] as $mode) {
            $context = \Mockery::mock(TenancyContext::class);
            if ($mode === 'throwing') {
                $context->shouldReceive('isActive')->andThrow(new \RuntimeException('private tenancy problem'));
            } else {
                $context->shouldReceive('isActive')->andReturn($mode === 'active');
                $context->shouldReceive('isMultiTenant')->andReturn(true);
                $context->shouldReceive('centralConnection')->andReturn(null);
            }
            $this->app->instance(TenancyContext::class, $context);
            foreach ([fn () => $service->inspect($member, $author), fn () => $service->take($member, $author, $input), fn () => $service->restore($member, $author, $input)] as $operation) {
                try {
                    $operation();
                    $this->fail('Unverified tenancy read a file');
                } catch (\Illuminate\Auth\Access\AuthorizationException $failure) {
                    $this->assertStringNotContainsString('private tenancy problem', $failure->getMessage());
                }
            }
        }
        \Illuminate\Support\Facades\Gate::define('ux.author', fn () => false);
        try {
            $service->inspect($member, $author);
            $this->fail('Revoked author inspected a file');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->addToAssertionCount(1);
        }
        $this->assertEquals($before, $publication->state($entry->fresh()));
    }

    public function test_public_file_overlap_conflict_only_translates_sqlite_busy_after_rollback(): void
    {
        [$entry, $member, $author, $body, $target, $publication] = $this->themeFileFixture();
        $state = $publication->state($entry);
        $count = \Splicewire\Beam\Ux\Models\BeamUxRelease::count();
        $code = 5;
        $entry->getConnection()->listen(function ($query) use (&$code) {
            if (str_starts_with($query->sql, 'insert into "beam_ux_releases"')) {
                $previous = new \PDOException('controlled database fault');
                $previous->errorInfo = ['HY000', $code, 'controlled database fault'];
                throw new \Illuminate\Database\QueryException($query->connectionName, $query->sql, $query->bindings, $previous);
            }
        });
        foreach ([5, 6, 19] as $code) {
            try {
                app(\Splicewire\Beam\Ux\Release\ReleaseService::class)->requestOne($entry->fresh(), $state->headVersion, $author);
                $this->fail('Expected controlled database fault');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $failure) {
                $this->assertContains($code, [5, 6]);
                $this->assertStringContainsString('Reload and explicitly retry', $failure->getMessage());
            } catch (\Illuminate\Database\QueryException) {
                $this->assertSame(19, $code, 'Only unrelated database faults retain their original failure');
            }
            $this->assertSame(0, $entry->getConnection()->transactionLevel());
            $this->assertSame($count, \Splicewire\Beam\Ux\Models\BeamUxRelease::count());
            $this->assertEquals($state, $publication->state($entry->fresh()));
        }
    }

    public function test_canonical_file_retains_extension_and_responsive_shape_and_refuses_ambiguous_keys(): void
    {
        $validator = app(\Splicewire\Beam\Ux\Files\CanonicalTheme::class);
        $codec = new \Splicewire\Beam\Ux\Codec\CssBodyCodec;
        $body = ['site' => ['accent' => '#123456'], 'extension' => ['retained' => 'value'],
            'responsive' => ['breakpoints' => ['wide' => '60rem'], 'tokens' => ['wide' => ['site' => ['accent' => '#111111']]]]];
        $local = $body;
        $local['site']['accent'] = '#abcdef';
        $this->assertSame($local, $validator->decode($codec->decode($local), $body));
        $changed = $local;
        $changed['responsive']['tokens']['wide']['site']['accent'] = '#222222';
        $this->assertFileConflict('unsupported', fn () => $validator->decode($codec->decode($changed), $body));
        $ambiguous = ['site' => ['accent' => '#123456'], 'extension' => ['literal.key' => 'value']];
        $this->assertFileConflict('invalid', fn () => $validator->decode($codec->decode($ambiguous), $ambiguous));
    }

    public function test_file_restore_readback_mismatch_preserves_created_bytes_and_refuses_blind_retry(): void
    {
        [$entry, $member, $author, $body, $target, $publication] = $this->themeFileFixture();
        $base = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        unlink($target['absolute']);
        $input = $this->fileInput($base->inspect($member, $author));
        $files = new class extends \Splicewire\Beam\Ux\Files\LocalThemeFile
        {
            protected function write($stream, string $bytes): int|false
            {
                return fwrite($stream, str_repeat('x', strlen($bytes)));
            }
        };
        $service = new \Splicewire\Beam\Ux\Files\ThemeReconciliation($files, app(\Splicewire\Beam\Ux\Files\CanonicalTheme::class));
        $before = $publication->state($entry);
        $this->assertFileConflict('incomplete', fn () => $service->restore($member, $author, $input));
        $actual = file_get_contents($target['absolute']);
        $this->assertNotSame('', $actual);
        $this->assertFileConflict('file-moved', fn () => $base->restore($member, $author, $input));
        $this->assertSame($actual, file_get_contents($target['absolute']));
        $this->assertEquals($before, $publication->state($entry->fresh()));
    }

    public function test_file_import_refuses_declared_noncolor_shell_changes_without_effects(): void
    {
        [$entry, $member, $author, $body, $target, $publication] = $this->themeFileFixture();
        $service = app(\Splicewire\Beam\Ux\Files\ThemeReconciliation::class);
        $before = $publication->state($entry);
        foreach (['radius', 'shadow'] as $key) {
            $changed = $body;
            $changed['shell'][$key] = '#abcdef';
            $bytes = $entry->codec()->decode($changed);
            file_put_contents($target['absolute'], $bytes);
            $inspection = $service->inspect($member, $author);
            $this->assertSame('unsupported', $inspection->state, $key.' is a generic string, not a declared color');
            $this->assertFalse($inspection->canTake);
            $this->assertFileConflict('unsupported', fn () => $service->take($member, $author, $this->fileInput($inspection)));
            $this->assertEquals($before, $publication->state($entry->fresh()));
            $this->assertSame($bytes, file_get_contents($target['absolute']));
        }
    }

    /** Disposable repositories only: caller supplies a registered scratch root. */
    private function recordingRepository(): array
    {
        $root = getenv('BEAM_RECORDING_TEST_ROOT');
        if (! is_string($root) || ! is_dir($root)) {
            $this->markTestSkipped('Set BEAM_RECORDING_TEST_ROOT to an owned registered scratch root.');
        }
        $repo = $this->createRecordingFixture($root, 'release');
        $git = function (array $args) use ($repo): string {
            $process = new \Symfony\Component\Process\Process(['git', ...$args], $repo);
            $process->mustRun();

            return trim($process->getOutput());
        };
        $this->assertSame(realpath($repo), realpath($git(['rev-parse', '--show-toplevel'])));
        $git(['config', 'user.name', 'Release test']);
        $git(['config', 'user.email', 'release@example.invalid']);
        file_put_contents($repo.'/unrelated', "base\n");
        $git(['add', '--', 'unrelated']);
        $git(['commit', '-m', 'baseline']);
        config(['filesystems.disks.recording-test' => ['driver' => 'local', 'root' => $repo, 'throw' => true],
            'beam.ux.storage.mirror_disk' => 'recording-test', 'beam.ux.recording.git' => 'git']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->app->forgetInstance(EntryPublication::class);

        return [$repo, $git];
    }

    public static function ignoredMirrorLayouts(): array
    {
        return [['fresh-clone'], ['worktree']];
    }

    /**
     * Launch ticket 27: a host's suite fakes the mirror disk (Storage::fake), which puts it under Laravel's ignored
     * storage/framework/testing/ INSIDE the checkout under test. Recording must never commit there, whether `.git` is a
     * directory (a fresh clone: fleet6, Actions) or a file (a linked worktree); the skip is named on the receipt.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ignoredMirrorLayouts')]
    public function test_a_mirror_disk_git_ignores_is_never_recorded_and_the_receipt_says_why(string $layout): void
    {
        [$repo, $git] = $this->recordingRepository();
        mkdir($repo.'/storage/framework/testing', 0777, true);
        file_put_contents($repo.'/storage/framework/testing/.gitignore', "*\n!.gitignore\n");
        $git(['add', '--', 'storage/framework/testing/.gitignore']);
        $git(['commit', '-m', 'the Laravel skeleton ignores storage/framework/testing']);
        $checkout = $repo;
        if ($layout === 'worktree') {
            $checkout = $repo.'-linked';
            $git(['worktree', 'add', '-b', 'linked', $checkout]);
            $this->assertFileExists($checkout.'/.git');
            $this->assertDirectoryDoesNotExist($checkout.'/.git');
        } else {
            $this->assertDirectoryExists($repo.'/.git');
        }
        $at = function (array $args) use ($checkout): string {
            $process = new \Symfony\Component\Process\Process(['git', ...$args], $checkout);
            $process->mustRun();

            return $process->getOutput();
        };
        $mirror = $checkout.'/storage/framework/testing/disks/beam-ux';
        mkdir($mirror, 0777, true);
        config(['filesystems.disks.recording-test.root' => $mirror]);
        \Illuminate\Support\Facades\Storage::forgetDisk('recording-test');
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->app->forgetInstance(EntryPublication::class);
        $head = $at(['rev-parse', 'HEAD']);
        $refs = $at(['for-each-ref']);
        $porcelain = $at(['status', '--porcelain', '--untracked-files=all']);

        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn () => true);
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $state = $this->publishDraftAs($entry, $author);

        $this->assertSame($state->headVersion, $entry->fresh()->published_version, 'publication is unaffected');
        $path = app(\Splicewire\Beam\Ux\Placement\PlacementResolver::class)->resolve($entry)->pathFor($entry);
        $this->assertFileExists($mirror.'/'.$path, 'the mirror is still written');
        $release = \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id);
        $receipt = app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class)->receipt($release);
        $this->assertNotSame('recorded', $receipt->state);
        $this->assertSame('mirror-ignored', $receipt->error, 'the skip is named where every recording refusal is');
        $this->assertNull($receipt->sha);
        $this->assertSame($head, $at(['rev-parse', 'HEAD']), 'HEAD of the repository under test is unchanged');
        $this->assertSame($refs, $at(['for-each-ref']), 'no ref moved');
        $this->assertSame($porcelain, $at(['status', '--porcelain', '--untracked-files=all']));
    }

    /** Ticket 27: when Git cannot answer whether a mirror path is ignored, recording fails closed rather than committing. */
    public function test_an_unverifiable_ignore_check_refuses_recording(): void
    {
        [$repo, $git] = $this->recordingRepository();
        $wrapper = $repo.'-git-without-check-ignore';
        file_put_contents($wrapper, "#!/bin/sh\nfor a; do [ \"\$a\" = check-ignore ] && { echo 'fatal: check-ignore unavailable' >&2; exit 128; }; done\nexec git \"\$@\"\n");
        chmod($wrapper, 0755);
        config(['beam.ux.recording.git' => $wrapper]);
        $base = $git(['rev-parse', 'HEAD']);
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn () => true);
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $state = $this->publishDraftAs($entry, $author);

        $this->assertSame($state->headVersion, $entry->fresh()->published_version);
        $release = \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id);
        $receipt = app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class)->receipt($release);
        $this->assertNotSame('recorded', $receipt->state);
        $this->assertSame('repository-state', $receipt->error);
        $this->assertSame($base, $git(['rev-parse', 'HEAD']));
    }

    public function test_release_records_exact_member_and_preserves_real_index_then_no_change_republication(): void
    {
        [$repo, $git] = $this->recordingRepository();
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user) => $user->getAuthIdentifier() === 'author');
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        file_put_contents($repo.'/unrelated', "staged by developer\n");
        $git(['add', '--', 'unrelated']);
        file_put_contents($repo.'/untracked', 'untouched');
        $staged = [$git(['diff', '--cached']), $git(['ls-files', '--stage', '--', 'unrelated'])];
        $base = $git(['rev-parse', 'HEAD']);
        $state = $this->publishDraftAs($entry, $author);
        $release = \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id);
        $receipt = app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class)->receipt($release);
        $this->assertSame('recorded', $receipt?->state, $receipt?->error ?? '');
        $this->assertSame($git(['rev-parse', 'HEAD']), $receipt->sha);
        $this->assertSame($base, $git(['rev-parse', 'HEAD^']));
        // The developer's staged work survives exactly; the index moves only for the recorded path (config-sections 08).
        $this->assertSame($staged, [$git(['diff', '--cached']), $git(['ls-files', '--stage', '--', 'unrelated'])]);
        $this->assertSame('untouched', file_get_contents($repo.'/untracked'));
        $path = app(\Splicewire\Beam\Ux\Placement\PlacementResolver::class)->resolve($entry)->pathFor($entry);
        $this->assertSame('', $git(['status', '--porcelain', '--', $path]), 'the recorded path reads clean, not a staged deletion');
        $this->assertSame($path, $git(['diff-tree', '--no-commit-id', '--name-only', '-r', 'HEAD']));
        $blob = new \Symfony\Component\Process\Process(['git', 'show', 'HEAD:'.$path], $repo);
        $blob->mustRun();
        $this->assertSame(file_get_contents($repo.'/'.$path), $blob->getOutput());
        $again = $service->requestOne($entry->fresh(), $state->headVersion, $author);
        $second = app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class)->receipt($again);
        $this->assertSame('recorded', $second?->state, $second?->error ?? '');
        $this->assertTrue($second->no_change);
        $this->assertSame($receipt->sha, $second->sha);
        $this->assertSame('1', $git(['rev-list', '--count', $base.'..HEAD']));
    }

    public function test_failed_hook_keeps_publication_success_and_files_retry_uses_same_receipt(): void
    {
        [$repo, $git] = $this->recordingRepository();
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user) => $user->getAuthIdentifier() === 'author');
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        file_put_contents($repo.'/.git/hooks/pre-commit', "#!/bin/sh\nexit 1\n");
        chmod($repo.'/.git/hooks/pre-commit', 0755);
        $base = $git(['rev-parse', 'HEAD']);
        $state = $this->publishDraftAs($entry, $author);
        $this->assertSame($state->headVersion, $entry->fresh()->published_version);
        $this->assertSame('published', $state->release->status);
        $release = \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id);
        $recorder = app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class);
        $failed = $recorder->receipt($release);
        $this->assertSame('failed', $failed->state);
        $this->assertSame('git-failed:hook-rejected:1', $failed->error);
        $this->assertSame($base, $git(['rev-parse', 'HEAD']));
        file_put_contents($repo.'/.git/hooks/pre-commit', "#!/bin/sh\nexit 0\n");
        $recorder->retry($release, $author);
        $recovered = $recorder->receipt($release);
        $this->assertSame($failed->id, $recovered->id);
        $this->assertSame('recorded', $recovered->state, $recovered->error ?? '');
        $recorder->retry($release, $author);
        $this->assertSame($recovered->sha, $recorder->receipt($release)->sha);
        $this->assertSame('1', $git(['rev-list', '--count', $base.'..HEAD']));
    }

    public function test_release_records_a_take_down_as_one_private_index_deletion(): void
    {
        [$repo, $git] = $this->recordingRepository();
        $takenDown = $this->publishedPage(self::BODY_ONE);
        $updated = $this->publishedPage(self::BODY_TWO);
        [$service, $author, $reviewer] = $this->releaseFixture();
        $this->enableReleaseTakeDown($takenDown);
        $draft = app(EntryPublication::class)->recordDraft($updated, self::BODY_ONE);
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $takenDownPath = app(\Splicewire\Beam\Ux\Placement\PlacementResolver::class)->resolve($takenDown)->pathFor($takenDown);
        $updatedPath = app(\Splicewire\Beam\Ux\Placement\PlacementResolver::class)->resolve($updated)->pathFor($updated);
        $git(['add', '--', $takenDownPath, $updatedPath]);
        $git(['commit', '-m', 'published member fixtures']);
        $base = $git(['rev-parse', 'HEAD']);
        $release = $service->create($takenDown, 'Mixed publish and take-down', $author);
        $service->putMember($release, $takenDown->id, null, $author);
        $service->putMember($release, $updated->id, $draft->headVersion, $author);
        $service->transition($release, 'submit', $author);
        $service->transition($release, 'approve', $reviewer);
        $service->transition($release, 'publish', $reviewer);

        $receipt = app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class)->receipt($release->fresh());
        $this->assertSame('recorded', $receipt?->state, $receipt?->error ?? '');
        $this->assertSame($base, $git(['rev-parse', 'HEAD^']));
        $expectedPaths = [$takenDownPath, $updatedPath];
        sort($expectedPaths);
        $this->assertSame($expectedPaths, (function () use ($git) {
            $paths = explode("\n", $git(['diff-tree', '--no-commit-id', '--name-only', '-r', 'HEAD']));
            sort($paths);

            return $paths;
        })());
        $this->assertFileDoesNotExist($repo.'/'.$takenDownPath);
        $this->assertFileExists($repo.'/'.$updatedPath);
        $this->assertSame('1', $git(['rev-list', '--count', $base.'..HEAD']));
        \Illuminate\Support\Facades\Auth::shouldReceive('userResolver')->andReturn(fn () => $author);
        request()->setUserResolver(fn () => $author);
        $this->assertSame($author, request()->user());
        $publishedVersion = app(\Rushing\Versioning\Contracts\VersionStore::class)
            ->version($takenDown->particle, $takenDown->published_version);
        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();
        $history = \Splicewire\Beam\Ux\Data\EntryVersionData::fromVersion($publishedVersion, false, false);
        $queries = DB::connection()->getQueryLog();
        DB::connection()->disableQueryLog();
        $receiptQueries = array_values(array_filter($queries, fn (array $query) => str_contains($query['query'], 'beam_ux_release_recordings')));
        $this->assertNotEmpty($receiptQueries);
        $this->assertTrue(collect($receiptQueries)->contains(fn (array $query) => str_contains($query['query'], 'json_each')));
        foreach ($receiptQueries as $query) {
            $select = explode(' from ', strtolower($query['query']), 2)[0];
            $this->assertStringNotContainsString('manifest', $select, 'History queries must not select frozen file bytes.');
        }
        $this->assertContains($release->id, array_map(fn ($recording) => $recording->releaseId, $history->recordings));
    }

    public function test_take_down_refuses_drift_without_deleting_unknown_mirror_content(): void
    {
        [$repo, $git] = $this->recordingRepository();
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author, $reviewer] = $this->releaseFixture();
        $this->enableReleaseTakeDown($entry);
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $release = $service->create($entry, 'Take down drifted file', $author);
        $service->putMember($release, $entry->id, null, $author);
        $path = app(\Splicewire\Beam\Ux\Placement\PlacementResolver::class)->resolve($entry)->pathFor($entry);
        $git(['add', '--', $path]);
        $git(['commit', '-m', 'published member fixture']);
        file_put_contents($repo.'/'.$path, "unknown local content\n");
        $base = $git(['rev-parse', 'HEAD']);
        $service->transition($release, 'submit', $author);
        $service->transition($release, 'approve', $reviewer);
        $service->transition($release, 'publish', $reviewer);

        $receipt = app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class)->receipt($release->fresh());
        $this->assertSame('unavailable', $receipt?->state);
        $this->assertSame('mirror-drift', $receipt?->error);
        $this->assertSame("unknown local content\n", file_get_contents($repo.'/'.$path));
        $this->assertSame($base, $git(['rev-parse', 'HEAD']));
    }

    public function test_failed_take_down_commit_retries_the_same_deletion_once(): void
    {
        [$repo, $git] = $this->recordingRepository();
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author, $reviewer] = $this->releaseFixture();
        $this->enableReleaseTakeDown($entry);
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $path = app(\Splicewire\Beam\Ux\Placement\PlacementResolver::class)->resolve($entry)->pathFor($entry);
        $git(['add', '--', $path]);
        $git(['commit', '-m', 'published member fixture']);
        $base = $git(['rev-parse', 'HEAD']);
        file_put_contents($repo.'/.git/hooks/pre-commit', "#!/bin/sh\nexit 1\n");
        chmod($repo.'/.git/hooks/pre-commit', 0755);
        $release = $service->create($entry, 'Take down with retry', $author);
        $service->putMember($release, $entry->id, null, $author);
        $service->transition($release, 'submit', $author);
        $service->transition($release, 'approve', $reviewer);
        $service->transition($release, 'publish', $reviewer);
        $recorder = app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class);
        $failed = $recorder->receipt($release->fresh());
        $this->assertSame('failed', $failed?->state);
        $this->assertStringStartsWith('mirror-deleted:git-failed:', $failed?->error ?? '');
        $this->assertFileDoesNotExist($repo.'/'.$path);
        $this->assertSame($base, $git(['rev-parse', 'HEAD']));

        file_put_contents($repo.'/.git/hooks/pre-commit', "#!/bin/sh\nexit 0\n");
        $recorder->retry($release->fresh(), $author);
        $recorded = $recorder->receipt($release->fresh());
        $this->assertSame('recorded', $recorded?->state, $recorded?->error ?? '');
        $this->assertSame($base, $git(['rev-parse', 'HEAD^']));
        $recorder->retry($release->fresh(), $author);
        $this->assertSame($recorded->sha, $recorder->receipt($release->fresh())->sha);
        $this->assertSame('1', $git(['rev-list', '--count', $base.'..HEAD']));
    }

    private function enableReleaseTakeDown(BeamUxEntry $entry): void
    {
        app(\Splicewire\Beam\Workflows\Binding\WorkflowBindingRegistry::class)
            ->bind('page', \Splicewire\Beam\Ux\Workflow\EntryPublishLifecycle::DEFINITION);
        $entry->forceFill(['workflow_marking' => BeamUxEntry::MARKING_PUBLISHED])->save();
    }

    public function test_real_result_database_failure_after_git_install_recovers_same_commit(): void
    {
        [$repo, $git] = $this->recordingRepository();
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user) => $user->getAuthIdentifier() === 'author');
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $base = $git(['rev-parse', 'HEAD']);
        $hidden = false;
        \Splicewire\Beam\Ux\Models\BeamUxReleaseRecording::updating(function ($row) use (&$hidden) {
            if (! $hidden && $row->state === 'recorded' && $row->candidate !== null) {
                $row->getConnection()->statement('ALTER TABLE beam_ux_release_recordings RENAME TO recording_store_unavailable');
                $hidden = true;
            }
        });
        $state = $this->publishDraftAs($entry, $author);
        $this->assertTrue($hidden);
        $sha = $git(['rev-parse', 'HEAD']);
        $this->assertNotSame($base, $sha);
        $entry->getConnection()->statement('ALTER TABLE recording_store_unavailable RENAME TO beam_ux_release_recordings');
        \Splicewire\Beam\Ux\Models\BeamUxReleaseRecording::flushEventListeners();
        $release = \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id);
        $recorder = new \Splicewire\Beam\Ux\Recording\ReleaseRecording;
        $pending = $recorder->receipt($release);
        $this->assertSame($sha, $pending->candidate);
        $this->assertNull($pending->sha);
        $recorder->retry($release, $author);
        $this->assertSame($sha, $recorder->receipt($release)->sha);
        $this->assertSame('recorded', $recorder->receipt($release)->state);
        $this->assertSame('1', $git(['rev-list', '--count', $base.'..HEAD']));
        $this->assertSame($state->headVersion, $entry->fresh()->published_version);
    }

    public static function mirrorFailurePositions(): array
    {
        return [[1, false], [2, false], [1, true], [2, true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mirrorFailurePositions')]
    public function test_multi_member_false_mirror_cannot_commit_and_does_not_stop_later_callbacks(int $position, bool $throws): void
    {
        [$repo, $git] = $this->recordingRepository();
        $one = $this->publishedPage(self::BODY_ONE);
        $two = $this->publishedPage(self::BODY_ONE);
        [$service, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user) => $user->getAuthIdentifier() === 'author');
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $pub = app(EntryPublication::class);
        $a = $pub->recordDraft($one, self::BODY_TWO);
        $b = $pub->recordDraft($two, self::BODY_TWO);
        $release = $service->create($one, 'Both members', $author);
        $service->putMember($release, $one->id, $a->headVersion, $author);
        $service->putMember($release, $two->id, $b->headVersion, $author);
        $base = $git(['rev-parse', 'HEAD']);
        $this->app->instance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class,
            new class(Storage::disk('recording-test'), $position, $throws) extends \Splicewire\Beam\Ux\Storage\PlacedDiskMirror
            {
                public int $calls = 0;

                public function __construct($disk, private int $position, private bool $throws)
                {
                    parent::__construct($disk);
                }

                public function mirror(BeamUxEntry $entry, string $path, array $body): bool
                {
                    $this->calls++;

                    if ($this->calls === $this->position && $this->throws) {
                        throw new \RuntimeException('owned mirror failure');
                    }

                    return $this->calls === $this->position ? false : parent::mirror($entry, $path, $body);
                }
            });
        $later = false;
        $one->getConnection()->transaction(function () use ($service, $release, $author, $one, &$later) {
            $service->transition($release, 'publish', $author);
            $one->getConnection()->afterCommit(function () use (&$later) {
                $later = true;
            });
        });
        $this->assertTrue($later);
        $this->assertSame('published', $release->fresh()->status);
        $this->assertSame($a->headVersion, $one->fresh()->published_version);
        $this->assertSame($b->headVersion, $two->fresh()->published_version);
        $this->assertSame($base, $git(['rev-parse', 'HEAD']));
        $this->assertSame($throws ? 'completion' : 'mirror', app(\Splicewire\Beam\Ux\Recording\ReleaseRecording::class)->receipt($release)->error);
    }

    public function test_recording_refusals_check_live_authority_and_tenancy_before_any_git_process(): void
    {
        [$repo] = $this->recordingRepository();
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author, $other] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user) => $user->getAuthIdentifier() === 'author');
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $state = $this->publishDraftAs($entry, $author);
        $release = \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id);
        $recorder = new \Splicewire\Beam\Ux\Recording\ReleaseRecording;
        $marker = dirname($repo).'/git-refusal-'.bin2hex(random_bytes(4));
        $wrapper = $marker.'.sh';
        file_put_contents($wrapper, "#!/bin/sh\nprintf called >> ".escapeshellarg($marker)."\nexit 1\n");
        chmod($wrapper, 0755);
        config(['beam.ux.recording.git' => $wrapper]);
        try {
            $recorder->retry($release, $other);
            $this->fail('An unauthorized actor reached recording.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertFileDoesNotExist($marker);
        }
        config(['beam.ux.releases.publish_ability' => 'host.publish']);
        \Illuminate\Support\Facades\Gate::define('host.publish', fn () => false);
        try {
            $recorder->retry($release, $author);
            $this->fail('A revoked host publication decision was ignored.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertFileDoesNotExist($marker);
        }
        config(['beam.ux.releases.publish_ability' => null]);
        foreach ([false, true] as $throwing) {
            $this->app->instance(TenancyContext::class, new class($throwing) implements TenancyContext
            {
                public function __construct(private bool $throwing) {}

                public function isMultiTenant(): bool
                {
                    return true;
                }

                public function isActive(): bool
                {
                    if ($this->throwing) {
                        throw new \RuntimeException('unknown topology');
                    }

                    return true;
                }

                public function currentTenant(): ?object
                {
                    return null;
                }

                public function currentTenantId(): int|string|null
                {
                    return 'tenant';
                }

                public function centralConnection(): ?string
                {
                    return 'central';
                }
            });
            $probe = (new BeamUxEntry)->setConnection('central');
            if (! $throwing) {
                $this->assertTrue(app(\Splicewire\Beam\Ux\Manifest\EntryResidency::class)->isCentralResident($probe),
                    'A central-pinned model alone is insufficient while tenancy is active.');
            }
            try {
                $recorder->retry($release, $author);
                $this->fail('Active or unknown tenancy reached Git.');
            } catch (\Splicewire\Beam\Ux\Recording\RecordingFailure $failure) {
                $this->assertSame('tenancy', $failure->reason);
                $this->assertFileDoesNotExist($marker);
            }
        }
        // Exercise model connection residency on a shared disposable SQLite PDO, without
        // pretending this is a physical multi-database/PostgreSQL tenancy proof.
        $pdo = $entry->getConnection()->getPdo();
        DB::extend('recording-shared', fn ($config, $name) => new \Illuminate\Database\SQLiteConnection($pdo, ':memory:', '', ['name' => $name, 'driver' => 'sqlite']));
        config(['database.connections.tenant_probe' => ['driver' => 'recording-shared'],
            'database.connections.central_db' => ['driver' => 'recording-shared']]);
        foreach ([null, 'central_db'] as $central) {
            $this->app->instance(TenancyContext::class, new class($central) implements TenancyContext
            {
                public function __construct(private ?string $central) {}

                public function isMultiTenant(): bool
                {
                    return true;
                }

                public function isActive(): bool
                {
                    return false;
                }

                public function currentTenant(): ?object
                {
                    return null;
                }

                public function currentTenantId(): int|string|null
                {
                    return null;
                }

                public function centralConnection(): ?string
                {
                    return $this->central;
                }
            });
            $tenantRelease = \Splicewire\Beam\Ux\Models\BeamUxRelease::on('tenant_probe')->findOrFail($release->id);
            try {
                $recorder->retry($tenantRelease, $author);
                $this->fail('An inactive explicit tenant or dangling split reached Git.');
            } catch (\Splicewire\Beam\Ux\Recording\RecordingFailure $failure) {
                $this->assertSame('tenancy', $failure->reason);
                $this->assertFileDoesNotExist($marker);
            }
        }
        $centralRelease = \Splicewire\Beam\Ux\Models\BeamUxRelease::on('central_db')->findOrFail($release->id);
        $recorder->authorize($centralRelease, $author);
        $this->assertFileDoesNotExist($marker, 'The positive central-residency check itself does not invoke Git.');
    }

    public function test_files_scope_requires_every_member_and_explicit_release_input_rejects_other_membership(): void
    {
        $this->recordingRepository();
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author, $other] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user) => $user->getAuthIdentifier() === 'author');
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $state = $this->publishDraftAs($entry, $author);
        $release = \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id);
        $member = $release->members()->first();
        request()->setUserResolver(fn () => $author);
        $this->assertSame(1, \Splicewire\Beam\Ux\Data\ReleaseFilesData::scope(\Splicewire\Beam\Ux\Models\BeamUxReleaseMember::query())->count());
        request()->setUserResolver(fn () => $other);
        $this->assertSame(0, \Splicewire\Beam\Ux\Data\ReleaseFilesData::scope(\Splicewire\Beam\Ux\Models\BeamUxReleaseMember::query())->count());
        request()->setUserResolver(fn () => null);
        $this->assertSame(0, \Splicewire\Beam\Ux\Data\ReleaseFilesData::scope(\Splicewire\Beam\Ux\Models\BeamUxReleaseMember::query())->count());
        try {
            \Splicewire\Beam\Ux\Particle\ReleaseFilesRecordOp::handle($member, Request::create('/', 'POST',
                ['releaseId' => '00000000-0000-4000-8000-000000000001']), $author);
            $this->fail('An unrelated Release ID was accepted.');
        } catch (ValidationException $failure) {
            $this->assertArrayHasKey('releaseId', $failure->errors());
        }
    }

    public function test_outer_rollback_discards_recording_and_a_superseded_completion_cannot_remirror(): void
    {
        [$repo, $git] = $this->recordingRepository();
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user) => $user->getAuthIdentifier() === 'author');
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_release_recordings_table.php.stub')->up();
        $pub = app(EntryPublication::class);
        $draft = $pub->recordDraft($entry, self::BODY_TWO);
        $base = $git(['rev-parse', 'HEAD']);
        try {
            $entry->getConnection()->transaction(function () use ($service, $entry, $draft, $author) {
                $service->requestOne($entry, $draft->headVersion, $author);
                throw new \RuntimeException('abort outer');
            });
        } catch (\RuntimeException $error) {
            $this->assertSame('abort outer', $error->getMessage());
        }
        $this->assertSame($base, $git(['rev-parse', 'HEAD']));
        $this->assertSame(0, \Splicewire\Beam\Ux\Models\BeamUxReleaseRecording::count());
        $this->assertNotSame($draft->headVersion, $entry->fresh()->published_version);
        $first = $second = null;
        $entry->getConnection()->transaction(function () use ($service, $entry, $draft, $author, $pub, &$first, &$second) {
            $first = $service->requestOne($entry->fresh(), $draft->headVersion, $author);
            $next = $pub->recordDraft($entry->fresh(), self::BODY_ONE);
            $second = $service->requestOne($entry->fresh(), $next->headVersion, $author);
        });
        $recorder = new \Splicewire\Beam\Ux\Recording\ReleaseRecording;
        $this->assertSame('superseded', $recorder->receipt($first)->error);
        $this->assertSame('recorded', $recorder->receipt($second)->state);
        $this->assertSame('1', $git(['rev-list', '--count', $base.'..HEAD']));
    }

    public function test_seeded_unauthored_first_save_pins_visible_baseline_then_reloads_and_publishes_draft(): void
    {
        $entry = BeamUxEntry::create(['slug' => 'seeded-home', 'type' => 'page', 'format' => 'tsx', 'realm' => 'site']);
        $pub = app(EntryPublication::class);
        $envelope = app(\Splicewire\Beam\Ux\Particle\EntryBodyEnvelope::class)->read($entry);
        $this->assertSame('div', $envelope->body[0]['name']);
        $this->assertNull($pub->state($entry)->headVersion);
        $this->assertNull($entry->fresh()->particle_id, 'reading must not initialize history');
        $request = Request::create('/save-draft', 'POST', ['body' => self::BODY_TWO, 'baseVersion' => null, 'initialBody' => self::BODY_ONE]);
        $state = EntryDraftSaveOp::handle($entry, $request, null);
        $this->assertNotNull($state->publishedVersion);
        $this->assertNotSame($state->headVersion, $state->publishedVersion);
        $this->assertCount(2, $state->versions);
        $this->assertStringContainsString('div', (string) $this->artifacts()->read($entry->fresh()));
        $this->assertStringNotContainsString('One', (string) $this->artifacts()->read($entry->fresh()), 'forged initialBody must never be pinned');
        $reloaded = $pub->state($entry->fresh());
        $this->assertSame($state->headVersion, $reloaded->headVersion);
        $pub->publishVersion($entry->fresh(), $reloaded->headVersion);
        $this->assertStringContainsString('Two', (string) $this->artifacts()->read($entry->fresh()));
        try {
            EntryDraftSaveOp::handle($entry->fresh(), $request, null);
            $this->fail('a racing null-base write overwrote history');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
            $this->assertCount(2, $pub->state($entry->fresh())->versions);
        }
    }

    public function test_history_bearing_missing_pin_is_not_reinitialized_by_editor_save(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $pub = app(EntryPublication::class);
        $head = $pub->state($entry)->headVersion;
        $entry->forceFill(['published_version' => null])->save();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\ConflictHttpException::class);
        $pub->draftFromBase($entry, self::BODY_TWO, $head);
    }

    public function test_first_save_preserves_the_server_stored_body_not_a_forged_baseline(): void
    {
        $entry = $this->pageWithUnversionedBody(self::BODY_ONE);
        $request = Request::create('/save-draft', 'POST', ['body' => self::BODY_TWO, 'baseVersion' => null, 'initialBody' => self::BODY_TWO]);
        $state = EntryDraftSaveOp::handle($entry, $request, null);
        $this->assertCount(2, $state->versions);
        $this->assertStringContainsString('One', (string) $this->artifacts()->read($entry->fresh()));
        $this->assertStringNotContainsString('Two', (string) $this->artifacts()->read($entry->fresh()));
    }

    public function test_a_foreign_pin_is_not_accepted_as_a_history_baseline(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $other = $this->publishedPage(self::BODY_TWO);
        $entry->forceFill(['published_version' => $other->published_version])->save();
        $pub = app(EntryPublication::class);
        $before = $pub->state($entry);
        try {
            $pub->draftFromBase($entry, self::BODY_TWO, $before->headVersion);
            $this->fail('foreign pin admitted');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
            $this->assertSame($before->headVersion, $pub->state($entry->fresh())->headVersion);
        }
    }

    public function test_failed_first_save_rolls_back_the_baseline_and_particle(): void
    {
        $entry = BeamUxEntry::create(['slug' => 'atomic-new', 'type' => 'page', 'format' => 'tsx', 'realm' => 'site']);
        $pub = app(EntryPublication::class);
        PublicationFakeCompiler::$fails = true;
        try {
            $pub->draftFromBase($entry, self::BODY_TWO, null);
            $this->fail('compile refusal expected');
        } catch (CompilationFailed) {
            $this->assertNull($entry->fresh()->particle_id);
            $this->assertNull($entry->fresh()->published_version);
            $this->assertSame([], $pub->state($entry->fresh())->versions);
        } finally {
            PublicationFakeCompiler::$fails = false;
        }
    }

    public function test_refused_first_immediate_save_leaves_no_baseline_or_mirror(): void
    {
        Storage::fake('mirror');
        config(['beam.ux.storage.mirror_disk' => 'mirror']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->bindSplitTenancy();
        $entry = BeamUxEntry::create(['slug' => 'refused-immediate', 'type' => 'page', 'format' => 'tsx', 'realm' => 'site']);
        $pub = app(EntryPublication::class);
        try {
            EntryBodySaveOp::handle($entry, $this->saveRequest([[
                'kind' => 'block', 'name' => 'UnknownIsland', 'isComponent' => true,
                'props' => [], 'children' => [], 'dynamic' => false,
            ]]), actor: null);
            $this->fail('the edited unknown component must be refused');
        } catch (ValidationException) {
            $this->assertNull($entry->fresh()->particle_id);
            $this->assertNull($entry->fresh()->published_version);
            $this->assertSame([], $pub->state($entry->fresh())->versions);
            $this->assertSame([], Storage::disk('mirror')->allFiles());
        }
    }

    public function test_refused_edit_after_initialization_leaves_no_pin_or_mirror(): void
    {
        Storage::fake('mirror');
        config(['beam.ux.storage.mirror_disk' => 'mirror']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->bindSplitTenancy();
        $entry = BeamUxEntry::create(['slug' => 'refused-first', 'type' => 'page', 'format' => 'tsx', 'realm' => 'site']);
        $pub = app(EntryPublication::class);
        try {
            $pub->draftFromBase($entry, [[
                'kind' => 'block', 'name' => 'UnknownIsland', 'isComponent' => true,
                'props' => [], 'children' => [], 'dynamic' => false,
            ]], null);
            $this->fail('the edited unknown component must be refused');
        } catch (ValidationException) {
            $this->assertNull($entry->fresh()->particle_id);
            $this->assertNull($entry->fresh()->published_version);
            $this->assertSame([], $pub->state($entry->fresh())->versions);
            $this->assertSame([], Storage::disk('mirror')->allFiles());
        }
    }

    /** A JsonDoc body with one heading — the canvas shape a tsx entry stores. */
    private const PARAGRAPH = [[
        'kind' => 'block', 'name' => 'p', 'isComponent' => false, 'dynamic' => false,
        'props' => [], 'children' => [['kind' => 'text', 'value' => 'Moved']],
    ]];

    private const BODY_ONE = [[
        'kind' => 'block', 'name' => 'h2', 'isComponent' => false, 'dynamic' => false,
        'props' => [], 'children' => [['kind' => 'text', 'value' => 'One']],
    ]];

    private const BODY_TWO = [[
        'kind' => 'block', 'name' => 'h2', 'isComponent' => false, 'dynamic' => false,
        'props' => [], 'children' => [['kind' => 'text', 'value' => 'Two']],
    ]];

    protected function setUp(): void
    {
        parent::setUp();
        // Fake disks may sit inside a checkout; dedicated recordingRepository explicitly opts in.
        config(['beam.ux.recording.git' => PHP_BINARY.'-publication-test-no-git']);
        config(['beam.taxonomy.models.tag' => Fixtures\Tag::class]);
        $this->createTables();

        // HasTags detaches on soft delete; the deleted-parent dataset needs the host taxonomy fixture.
        Schema::create('tags', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('slug');
            $table->string('type')->nullable();
            $table->timestamps();
        });
        Schema::create('taggables', function (Blueprint $table) {
            $table->uuid('tag_id');
            $table->uuid('taggable_id');
            $table->string('taggable_type');
        });

        Storage::fake('artifacts');
        config(['beam.ux.compile.disk' => 'artifacts']);

        // A compiler with no toolchain: these cases are about WHICH body reaches the artifact and at
        // WHICH address, and a real Node run would make every one of them depend on npm.
        $this->app->singleton(EntryBodyCompiler::class, fn () => new PublicationFakeCompiler);
        $this->app->forgetInstance(CompileEntryBody::class);
        $this->app->forgetInstance(EntryArtifactStore::class);
    }

    public function test_release_batch_publishes_fixed_versions_and_validates_url_swaps_together(): void
    {
        $one = $this->publishedPage(self::BODY_ONE);
        $two = $this->publishedPage(self::BODY_TWO);
        $one->forceFill(['segment' => 'one'])->save();
        $two->forceFill(['segment' => 'two'])->save();
        $pub = app(EntryPublication::class);
        $a = $pub->recordDraft($one, self::BODY_TWO, pageSettings: new \Splicewire\Beam\Ux\Data\EntryPageSettingsData(title: 'A', segment: 'two'));
        $b = $pub->recordDraft($two, self::BODY_ONE, pageSettings: new \Splicewire\Beam\Ux\Data\EntryPageSettingsData(title: 'B', segment: 'one'));
        $newer = $pub->recordDraft($one->fresh(), self::BODY_ONE);
        $pub->publishVersions($one, [$one->id => $a->headVersion, $two->id => $b->headVersion]);
        $this->assertSame($a->headVersion, $one->fresh()->published_version);
        $this->assertSame($b->headVersion, $two->fresh()->published_version);
        $this->assertSame($newer->headVersion, $pub->state($one->fresh())->headVersion);
        $this->assertSame('two', $one->fresh()->segment);
        $this->assertSame('one', $two->fresh()->segment);
    }

    public function test_release_requires_an_independent_review_and_publishes_its_fixed_member(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $pub = app(EntryPublication::class);
        $draft = $pub->recordDraft($entry, self::BODY_TWO);
        [$service, $author, $reviewer] = $this->releaseFixture();
        $release = $service->create($entry, 'Launch', $author);
        $service->putMember($release, $entry->id, $draft->headVersion, $author);
        try {
            $service->transition($release, 'publish', $author);
            $this->fail('review was bypassed');
        } catch (ValidationException) {
            $this->assertNotSame($draft->headVersion, $entry->fresh()->published_version);
        }
        $service->transition($release, 'submit', $author);
        try {
            $service->transition($release, 'approve', $author);
            $this->fail('self-approval was admitted');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertSame('in_review', $release->fresh()->status);
        }
        $service->transition($release, 'approve', $reviewer);
        $later = $pub->recordDraft($entry->fresh(), self::BODY_ONE);
        $service->transition($release, 'publish', $reviewer);
        $this->assertSame('published', $release->fresh()->status);
        $this->assertSame($draft->headVersion, $entry->fresh()->published_version);
        $this->assertSame($later->headVersion, $pub->state($entry->fresh())->headVersion);
    }

    public function test_release_member_changes_reset_approval_and_take_down_requires_a_published_target(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author, $reviewer] = $this->releaseFixture();
        $release = $service->create($entry, 'Take down', $author);
        try {
            $service->putMember($release, $entry->id, null, $author, '/missing');
            $this->fail('unmanaged take-down was admitted');
        } catch (ValidationException) {
            $this->assertCount(0, $release->fresh()->members);
        }
        app(\Splicewire\Beam\Workflows\Binding\WorkflowBindingRegistry::class)->bind('page', \Splicewire\Beam\Ux\Workflow\EntryPublishLifecycle::DEFINITION);
        $entry->forceFill(['workflow_marking' => 'published'])->save();
        try {
            $service->putMember($release, $entry->id, null, $author, '/missing');
            $this->fail('unknown redirect target was admitted');
        } catch (ValidationException) {
            $this->assertCount(0, $release->fresh()->members);
        }
        $target = $this->publishedPage(self::BODY_TWO);
        $target->forceFill(['segment' => '/target', 'workflow_marking' => 'published'])->save();
        $service->putMember($release, $entry->id, null, $author, $target->id);
        $service->transition($release, 'submit', $author);
        $service->transition($release, 'approve', $reviewer);
        $service->dropMember($release, $entry->id, $author);
        $this->assertSame('draft', $release->fresh()->status);
        $this->assertNull($release->fresh()->reviewed_by);
    }

    public function test_release_retains_its_artifact_and_rollback_creates_a_new_reviewable_release(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $oldPin = $entry->published_version;
        $pub = app(EntryPublication::class);
        $draft = $pub->recordDraft($entry, self::BODY_TWO);
        [$service, $author, $reviewer] = $this->releaseFixture();
        $release = $service->create($entry, 'Release', $author);
        $service->putMember($release, $entry->id, $draft->headVersion, $author);
        $pub->recordDraft($entry->fresh(), self::BODY_ONE);
        $this->assertTrue($this->artifacts()->disk()->exists($this->artifacts()->path($entry, $this->artifacts()->versionKey($draft->headVersion))));
        $service->transition($release, 'submit', $author);
        $service->transition($release, 'approve', $reviewer);
        $service->transition($release, 'publish', $reviewer);
        $rollback = $service->rollback($release, $author);
        $this->assertNotSame($release->id, $rollback->id);
        $this->assertSame('draft', $rollback->status);
        $this->assertSame($oldPin, $rollback->members->first()->version_id);
        $this->assertSame($draft->headVersion, $entry->fresh()->published_version);
    }

    public function test_editor_publish_and_workflow_take_down_create_reviewed_releases_of_one(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author, $reviewer] = $this->releaseFixture();
        $pin = $entry->fresh()->published_version;
        $request = Request::create('/', 'POST', ['ref' => $pin]);
        $state = EntryPublishOp::handle($entry, $request, $author);
        $this->assertNotNull($state->release);
        $this->assertSame('in_review', $state->release->status);
        $this->assertSame($pin, $entry->fresh()->published_version);
        $release = \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id);
        $service->transition($release, 'approve', $reviewer);
        $service->transition($release, 'publish', $reviewer);
        $this->assertSame('published', $release->fresh()->status);
        app(\Splicewire\Beam\Workflows\Binding\WorkflowBindingRegistry::class)->bind('page', \Splicewire\Beam\Ux\Workflow\EntryPublishLifecycle::DEFINITION);
        $entry->forceFill(['workflow_marking' => 'published'])->save();
        $result = \Splicewire\Beam\Ux\Workflow\EntryWorkflowTransitionOp::handle($entry,
            Request::create('/', 'POST', ['transition' => 'unpublish']), $author);
        $response = \Splicewire\Beam\Ux\Workflow\EntryWorkflowTransitionOp::respond($result, $entry);
        $this->assertSame('published', $entry->fresh()->workflow_marking);
        $this->assertSame('in_review', $response->release->status);
        $takeDown = \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($response->release->id);
        $service->transition($takeDown, 'approve', $reviewer);
        $service->transition($takeDown, 'publish', $reviewer);
        $this->assertNotSame('published', $entry->fresh()->workflow_marking);
    }

    // ---- Launch ticket 75 (HIGH, 74's F8): the entry workflow's `publish` transition fired straight on the actuator,
    // so under review an author could re-show a page whose Take-down a reviewer had approved, with no review at all.

    /** A managed page whose Take-down went through a Release (reviewed when review is on); returns the actors. */
    private function takenDownPage(bool $review): array
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author, $reviewer] = $this->releaseFixture(reviewedAndMapped: $review);
        if (! $review) {
            \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        }
        app(\Splicewire\Beam\Workflows\Binding\WorkflowBindingRegistry::class)->bind('page', \Splicewire\Beam\Ux\Workflow\EntryPublishLifecycle::DEFINITION);
        $entry->forceFill(['workflow_marking' => 'published'])->save();
        $takeDown = \Splicewire\Beam\Ux\Workflow\EntryWorkflowTransitionOp::handle($entry->fresh(),
            Request::create('/', 'POST', ['transition' => 'unpublish']), $author);
        if ($review) {
            $service->transition($takeDown->fresh(), 'approve', $reviewer);
            $service->transition($takeDown->fresh(), 'publish', $reviewer);
        }
        $this->assertSame('published', $takeDown->fresh()->status, 'the Take-down went through');
        $this->assertSame('draft', $entry->fresh()->workflow_marking, 'the page is taken down');

        return [$entry->fresh(), $service, $author, $reviewer];
    }

    private function fireTransition(BeamUxEntry $entry, string $transition, mixed $actor): mixed
    {
        $result = \Splicewire\Beam\Ux\Workflow\EntryWorkflowTransitionOp::handle($entry->fresh(),
            Request::create('/', 'POST', ['transition' => $transition]), $actor);

        return \Splicewire\Beam\Ux\Workflow\EntryWorkflowTransitionOp::respond($result, $entry);
    }

    public function test_under_review_the_workflow_publish_transition_cannot_re_show_a_reviewed_take_down(): void
    {
        [$entry, $service, $author, $reviewer] = $this->takenDownPage(review: true);
        $pin = $entry->published_version;

        $response = $this->fireTransition($entry, 'publish', $author);

        $this->assertSame('draft', $entry->fresh()->workflow_marking, 'the page is still taken down: nothing re-shown');
        $this->assertFalse($response->applied);
        $this->assertSame('in_review', $response->release->status, 'the re-show waits in review');
        $release = \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($response->release->id);
        $this->assertSame($pin, $release->members()->first()->version_id, 'the Release re-shows the pinned body, nothing new');
        $this->assertStringStartsWith('Publish submitted for Release review', $response->blockers[0] ?? '');

        // Only the reviewed Release re-shows it, at the same pin.
        $service->transition($release->fresh(), 'approve', $reviewer);
        $service->transition($release->fresh(), 'publish', $reviewer);
        $this->assertSame('published', $entry->fresh()->workflow_marking);
        $this->assertSame($pin, $entry->fresh()->published_version);
    }

    public function test_with_review_off_the_workflow_publish_transition_re_shows_at_once_as_before(): void
    {
        [$entry, , $author] = $this->takenDownPage(review: false);
        $releases = \Splicewire\Beam\Ux\Models\BeamUxRelease::query()->count();

        $response = $this->fireTransition($entry, 'publish', $author);

        $this->assertTrue($response->applied);
        $this->assertSame('published', $entry->fresh()->workflow_marking);
        $this->assertSame($releases, \Splicewire\Beam\Ux\Models\BeamUxRelease::query()->count(), 'no Release: the actuator fired it');
    }

    public function test_under_review_the_workflow_publish_transition_with_no_actor_is_refused(): void
    {
        [$entry] = $this->takenDownPage(review: true);

        try {
            $this->fireTransition($entry, 'publish', null);
            $this->fail('a re-show under review was accepted with no actor');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
        }

        $this->assertSame('draft', $entry->fresh()->workflow_marking);
    }

    public function test_under_review_an_unavailable_publish_transition_is_refused_by_the_actuator_and_opens_nothing(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture();
        app(\Splicewire\Beam\Workflows\Binding\WorkflowBindingRegistry::class)->bind('page', \Splicewire\Beam\Ux\Workflow\EntryPublishLifecycle::DEFINITION);
        $entry->forceFill(['workflow_marking' => 'published'])->save();

        $response = $this->fireTransition($entry, 'publish', $author);

        $this->assertFalse($response->applied);
        $this->assertSame(0, \Splicewire\Beam\Ux\Models\BeamUxRelease::query()->count());
    }

    public function test_under_review_the_workflow_publish_transition_on_an_entry_with_no_pin_is_refused(): void
    {
        $entry = $this->pageWithUnversionedBody(self::BODY_ONE);
        [, $author] = $this->releaseFixture();
        app(\Splicewire\Beam\Workflows\Binding\WorkflowBindingRegistry::class)->bind('page', \Splicewire\Beam\Ux\Workflow\EntryPublishLifecycle::DEFINITION);
        $entry->forceFill(['workflow_marking' => 'draft'])->save();
        $this->assertNull($entry->fresh()->published_version);

        try {
            $this->fireTransition($entry, 'publish', $author);
            $this->fail('a publish transition with no pinned body was accepted under review');
        } catch (ValidationException $refused) {
            // Refused by THIS guard (no pin to re-show), not by a Take-down request a null ref would make.
            $this->assertSame(['transition'], array_keys($refused->errors()));
            $this->assertSame(\Splicewire\Beam\Ux\Publish\EntryError::PublishRefused->message(), $refused->errors()['transition'][0]);
        }

        $this->assertSame('draft', $entry->fresh()->workflow_marking);
        $this->assertSame(0, \Splicewire\Beam\Ux\Models\BeamUxRelease::query()->count());
    }

    /**
     * A host-bound page workflow: the shipped publish/unpublish, an archive, and a second way INTO `published`
     * (`restore`), with `publish` guarded on the actor so only an author-stamped context may fire it.
     */
    private function bindHostPageWorkflow(): void
    {
        app(\Splicewire\Beam\Workflows\Control\GuardRegistry::class)->register('launch-75-author-only',
            fn ($subject, ?\Splicewire\Beam\Workflows\Control\TransitionContext $context = null, array $params = []) => $context?->actor === 'user:author' ? true : 'Only the author may publish.');
        app(\Splicewire\Beam\Workflows\Control\WorkflowRegistry::class)->register('launch-75.host-page', \Splicewire\Beam\Workflows\Blueprint\WorkflowBlueprint::fromArray([
            'name' => 'launch-75.host-page',
            'places' => ['draft', 'published', 'archived'],
            'initial' => ['draft'],
            'transitions' => [
                ['name' => 'publish', 'from' => 'draft', 'to' => 'published', 'guard' => 'launch-75-author-only'],
                ['name' => 'unpublish', 'from' => 'published', 'to' => 'draft'],
                ['name' => 'archive', 'from' => 'published', 'to' => 'archived'],
                ['name' => 'restore', 'from' => 'archived', 'to' => 'published'],
            ],
        ]));
        app(\Splicewire\Beam\Workflows\Binding\WorkflowBindingRegistry::class)->bind('page', 'launch-75.host-page');
    }

    public function test_under_review_an_actor_guarded_publish_is_judged_for_that_actor_and_goes_through_a_release(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture();
        $this->bindHostPageWorkflow();
        $entry->forceFill(['workflow_marking' => 'draft'])->save();

        $response = $this->fireTransition($entry, 'publish', $author);

        $this->assertSame('draft', $entry->fresh()->workflow_marking, 'nothing re-shown: the guard passed for the author, so it went to review');
        $this->assertSame('in_review', $response->release?->status);
    }

    public function test_under_review_another_transition_into_published_is_refused_and_opens_nothing(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture();
        $this->bindHostPageWorkflow();
        $entry->forceFill(['workflow_marking' => 'archived'])->save();

        $response = $this->fireTransition($entry, 'restore', $author);

        $this->assertFalse($response->applied);
        $this->assertSame('archived', $entry->fresh()->workflow_marking, 'restore did not re-show the page past review');
        $this->assertSame(0, \Splicewire\Beam\Ux\Models\BeamUxRelease::query()->count());
    }

    public function test_with_review_off_a_host_restore_into_published_fires_as_before(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        $this->bindHostPageWorkflow();
        $entry->forceFill(['workflow_marking' => 'archived'])->save();

        $response = $this->fireTransition($entry, 'restore', $author);

        $this->assertTrue($response->applied);
        $this->assertSame('published', $entry->fresh()->workflow_marking);
    }

    // ---- Launch ticket 77 (defence in depth): every actuator surface (calendar, Circuit, Reactions, tower's workflow
    // endpoint) fires `WorkflowActuator::transition` directly. Entries are not a registered subject kind today, but a
    // host that registers one must not reopen 75: the entry itself refuses a move into or out of `published` under
    // review unless a Release's own Publish is applying it.

    /** What a host would add, and what every actuator surface resolves through. */
    private function registerEntrySubjectResolver(): void
    {
        app(\Splicewire\Beam\Workflows\Control\SubjectResolverRegistry::class)
            ->register('beam-ux-entry', fn (string $id) => BeamUxEntry::query()->find($id));
    }

    private function actuate(BeamUxEntry $entry, string $transition): \Splicewire\Beam\Workflows\Control\TransitionResult
    {
        $workflow = app(\Splicewire\Beam\Workflows\Control\WorkflowActuator::class);
        $subject = $workflow->subject('beam-ux-entry', (string) $entry->getKey());
        $this->assertInstanceOf(BeamUxEntry::class, $subject, 'the registered resolver addresses the entry');

        return $workflow->transition($subject, $transition, new \Splicewire\Beam\Workflows\Control\TransitionContext(actor: 'user:author'));
    }

    public function test_under_review_an_actuator_publish_cannot_re_show_a_reviewed_take_down(): void
    {
        [$entry] = $this->takenDownPage(review: true);
        $this->registerEntrySubjectResolver();

        try {
            $this->actuate($entry, 'publish');
            $this->fail('the actuator re-showed a taken-down page past review');
        } catch (\Illuminate\Auth\Access\AuthorizationException $refused) {
            $this->assertSame(\Splicewire\Beam\Ux\Release\ReleaseError::ApprovalRequired->message(), $refused->getMessage());
        }

        $this->assertSame('draft', $entry->fresh()->workflow_marking, 'the whole transition rolled back');
    }

    public function test_under_review_an_actuator_unpublish_cannot_take_a_page_down_past_review(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $this->releaseFixture();
        app(\Splicewire\Beam\Workflows\Binding\WorkflowBindingRegistry::class)->bind('page', \Splicewire\Beam\Ux\Workflow\EntryPublishLifecycle::DEFINITION);
        $entry->forceFill(['workflow_marking' => 'published'])->save();
        $this->registerEntrySubjectResolver();

        try {
            $this->actuate($entry, 'unpublish');
            $this->fail('the actuator took a page down past review');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
        }

        $this->assertSame('published', $entry->fresh()->workflow_marking);
    }

    public function test_under_review_a_move_that_neither_enters_nor_leaves_published_still_applies(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $this->releaseFixture();
        app(\Splicewire\Beam\Workflows\Binding\WorkflowBindingRegistry::class)->bind('page', \Splicewire\Beam\Ux\Workflow\EntryPublishLifecycle::DEFINITION);
        $entry->forceFill(['workflow_marking' => 'draft'])->save();
        $this->registerEntrySubjectResolver();

        $this->assertTrue($this->actuate($entry, 'archive')->applied);
        $this->assertSame('archived', $entry->fresh()->workflow_marking);
    }

    public function test_with_review_off_the_actuator_moves_an_entry_as_before(): void
    {
        [$entry] = $this->takenDownPage(review: false);
        $this->registerEntrySubjectResolver();

        $this->assertTrue($this->actuate($entry, 'publish')->applied);
        $this->assertSame('published', $entry->fresh()->workflow_marking);
        $this->assertTrue($this->actuate($entry->fresh(), 'unpublish')->applied);
        $this->assertSame('draft', $entry->fresh()->workflow_marking);
    }

    public function test_the_release_publication_scope_closes_even_when_the_publish_fails(): void
    {
        try {
            \Splicewire\Beam\Ux\Release\ReleasePublicationScope::run(['member-1'], function (): void {
                $this->assertTrue(\Splicewire\Beam\Ux\Release\ReleasePublicationScope::admits('member-1'));
                throw new \RuntimeException('a member failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertFalse(\Splicewire\Beam\Ux\Release\ReleasePublicationScope::active(), 'no open scope survives a failed publish');
        $this->assertFalse(\Splicewire\Beam\Ux\Release\ReleasePublicationScope::admits('member-1'));
    }

    public function test_under_review_a_release_publish_in_progress_admits_only_its_own_members(): void
    {
        [$entry] = $this->takenDownPage(review: true);
        $this->registerEntrySubjectResolver();

        // Host code running inside SOME Release's publish (a sink, an observer) moves an entry that is not its member.
        try {
            \Splicewire\Beam\Ux\Release\ReleasePublicationScope::run(['some-other-entry'], fn () => $this->actuate($entry, 'publish'));
            $this->fail('an unrelated entry was re-shown inside another Release\'s publish');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
        }

        $this->assertSame('draft', $entry->fresh()->workflow_marking);
    }

    public function test_under_review_a_host_restore_into_published_and_an_archive_out_of_it_are_refused_on_the_actuator(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $this->releaseFixture();
        $this->bindHostPageWorkflow();
        $this->registerEntrySubjectResolver();

        $entry->forceFill(['workflow_marking' => 'archived'])->save();
        try {
            $this->actuate($entry, 'restore');
            $this->fail('restore re-showed the page past review');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
        }
        $this->assertSame('archived', $entry->fresh()->workflow_marking);

        $entry->forceFill(['workflow_marking' => 'published'])->save();
        try {
            $this->actuate($entry, 'archive');
            $this->fail('archive took the page down past review');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
        }
        $this->assertSame('published', $entry->fresh()->workflow_marking);
    }

    /**
     * The review's F1: the state machine applies EVERY enabled declaration of a name, so a definition that declares
     * `archive` twice from `draft` (one blocked by a guard, one into `published`) is judged by all of them.
     */
    public function test_under_review_a_duplicate_declaration_into_published_cannot_hide_behind_a_harmless_one(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $this->releaseFixture();
        app(\Splicewire\Beam\Workflows\Control\GuardRegistry::class)->register('launch-77-never', fn ($subject) => 'never');
        app(\Splicewire\Beam\Workflows\Control\WorkflowRegistry::class)->register('launch-77.duplicate', \Splicewire\Beam\Workflows\Blueprint\WorkflowBlueprint::fromArray([
            'name' => 'launch-77.duplicate',
            'places' => ['draft', 'published', 'archived'],
            'initial' => ['draft'],
            'transitions' => [
                ['name' => 'archive', 'from' => 'draft', 'to' => 'archived', 'guard' => 'launch-77-never'],
                ['name' => 'archive', 'from' => 'draft', 'to' => 'published'],
            ],
        ]));
        app(\Splicewire\Beam\Workflows\Binding\WorkflowBindingRegistry::class)->bind('page', 'launch-77.duplicate');
        $entry->forceFill(['workflow_marking' => 'draft'])->save();
        $this->registerEntrySubjectResolver();

        try {
            $this->actuate($entry, 'archive');
            $this->fail('a duplicate declaration published the page past review');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
        }

        $this->assertSame('draft', $entry->fresh()->workflow_marking);
    }

    public function test_release_without_calendars_refuses_schedule_but_can_publish_now(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author, $reviewer] = $this->releaseFixture();
        $release = $service->create($entry, 'Immediate', $author);
        $service->putMember($release, $entry->id, $entry->published_version, $author);
        $service->transition($release, 'submit', $author);
        $service->transition($release, 'approve', $reviewer);
        try {
            $service->schedule($release, '2030-01-01T00:00:00Z', 'UTC', $reviewer);
            $this->fail('schedule without calendars succeeded');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('calendars ActionService', $exception->getMessage());
            $this->assertSame('approved', $release->fresh()->status);
        }
        $service->transition($release, 'publish', $reviewer);
        $this->assertSame('published', $release->fresh()->status);
    }

    public function test_publishing_a_release_turns_its_preview_links_off_and_drops_their_secret(): void
    {
        // ADR-0232 d8 (EP-18): links end on Publish. A published Release never reopens, but its panel must not still
        // read "links on", and no secret should outlive the links it signed.
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author, $reviewer] = $this->releaseFixture();
        (require __DIR__.'/../database/migrations/shared/add_preview_links_to_beam_ux_releases_table.php.stub')->up();
        $release = $service->create($entry, 'Previewed', $author);
        $service->putMember($release, $entry->id, $entry->published_version, $author);
        $service->previewLinks($release, true, $author);
        $service->transition($release, 'submit', $author);
        $service->transition($release, 'approve', $reviewer);
        $this->assertTrue($release->fresh()->preview_links_enabled);

        $service->transition($release, 'publish', $reviewer);

        $published = $release->fresh();
        $this->assertSame('published', $published->status);
        $this->assertFalse($published->preview_links_enabled);
        $this->assertNull($published->getAttribute('preview_link_secret'));
    }

    public function test_release_readiness_lists_every_publish_blocker_with_its_fix_while_publish_still_refuses(): void
    {
        // ADR-0232 d11 (EP-18): the Preview lists every reason Publish would refuse, each with the action that fixes it,
        // where Publish stops at the first. The report runs Publish's own checks, so the two cannot disagree.
        $one = $this->publishedPage(self::BODY_ONE);
        $two = $this->publishedPage(self::BODY_ONE);
        $taken = $this->publishedPage(self::BODY_ONE);
        $one->forceFill(['segment' => 'one'])->save();
        $two->forceFill(['segment' => 'two'])->save();
        $taken->forceFill(['segment' => 'taken'])->save();
        [$service, $author] = $this->releaseFixture();
        $pub = app(EntryPublication::class);
        $release = $service->create($one, 'Blocked three ways', $author);
        // `two` would move onto the URL a published page already holds.
        $moved = $pub->recordDraft($two, self::BODY_TWO, pageSettings: new \Splicewire\Beam\Ux\Data\EntryPageSettingsData(title: 'Two', segment: 'taken'));
        $service->putMember($release, $two->id, $moved->headVersion, $author);
        // `one`'s pin moves after it joined.
        $service->putMember($release, $one->id, $pub->recordDraft($one, self::BODY_TWO)->headVersion, $author);
        $pub->publishVersion($one->fresh(), $pub->recordDraft($one->fresh(), self::BODY_ONE)->headVersion);

        $report = app(\Splicewire\Beam\Ux\Release\ReleaseReadiness::class)->report($release->fresh());

        $this->assertFalse($report->ready);
        $blockers = collect($report->blockers)->keyBy('code');
        $this->assertSame(['review', 'stale', 'url'], $blockers->keys()->sort()->values()->all());
        $this->assertSame(['submit'], $blockers['review']->fixes, 'review is on, and the Release was never submitted');
        $this->assertSame([$one->id, ['rebase', 'drop']], [$blockers['stale']->entryId, $blockers['stale']->fixes]);
        $this->assertSame([$two->id, ['open', 'drop']], [$blockers['url']->entryId, $blockers['url']->fixes]);
        $this->assertSame('The proposed pages would share a URL.', $blockers['url']->message);
        try {
            $service->transition($release, 'publish', $author);
            $this->fail('a blocked Release published');
        } catch (ValidationException) {
            $this->assertSame('draft', $release->fresh()->status);
        }
    }

    public function test_release_readiness_is_ready_when_publish_would_succeed_and_notes_a_member_in_another_open_release(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author, $reviewer] = $this->releaseFixture();
        $draft = app(EntryPublication::class)->recordDraft($entry, self::BODY_TWO);
        $release = $service->create($entry, 'Ready', $author);
        $service->putMember($release, $entry->id, $draft->headVersion, $author);
        $other = $service->create($entry, 'Also changing it', $author);
        $service->putMember($other, $entry->id, $draft->headVersion, $author);
        $service->transition($release, 'submit', $author);
        $service->transition($release, 'approve', $reviewer);
        $readiness = app(\Splicewire\Beam\Ux\Release\ReleaseReadiness::class);

        $report = $readiness->report($release->fresh());

        $this->assertTrue($report->ready);
        $this->assertSame([], $report->blockers);
        $this->assertCount(1, $report->notes, 'a note never blocks');
        $note = $report->notes[0];
        $this->assertSame(['other-release', $entry->id, $other->id, 'Also changing it', 'draft'],
            [$note->code, $note->entryId, $note->releaseId, $note->releaseTitle, $note->releaseStatus]);
        $this->assertNull($note->releaseDueAt, 'not scheduled');

        $service->transition($release, 'publish', $reviewer);
        $this->assertSame('published', $release->fresh()->status);
        $this->assertTrue($readiness->report($release->fresh())->ready, 'a published Release has nothing left to block');
    }

    public function test_release_readiness_notes_another_open_release_with_its_schedule(): void
    {
        // d11: a member also in another open Release is noted "with that Release's schedule", read from its calendar action.
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author, $reviewer] = $this->releaseFixture();
        $this->calendarFixture();
        $draft = app(EntryPublication::class)->recordDraft($entry, self::BODY_TWO);
        $release = $service->create($entry, 'This one', $author);
        $service->putMember($release, $entry->id, $draft->headVersion, $author);
        $later = $service->create($entry, 'New year', $author);
        $service->putMember($later, $entry->id, $draft->headVersion, $author);
        $service->transition($later, 'submit', $author);
        $service->transition($later, 'approve', $reviewer);
        $service->schedule($later, '2030-01-01T09:30:00Z', 'Europe/Paris', $reviewer);

        $note = collect(app(\Splicewire\Beam\Ux\Release\ReleaseReadiness::class)->report($release->fresh())->notes)->firstWhere('code', 'other-release');

        $this->assertSame([$later->id, 'scheduled', 'Europe/Paris'], [$note->releaseId, $note->releaseStatus, $note->releaseTimezone]);
        $this->assertSame(\Carbon\CarbonImmutable::parse('2030-01-01T09:30:00Z')->getTimestamp(), \Carbon\CarbonImmutable::parse($note->releaseDueAt)->getTimestamp());
    }

    public function test_release_readiness_lists_a_take_down_whose_redirect_target_the_same_release_takes_down(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $target = $this->publishedPage(self::BODY_TWO);
        [$service, $author] = $this->releaseFixture();
        app(\Splicewire\Beam\Workflows\Binding\WorkflowBindingRegistry::class)->bind('page', \Splicewire\Beam\Ux\Workflow\EntryPublishLifecycle::DEFINITION);
        $entry->forceFill(['workflow_marking' => 'published'])->save();
        $target->forceFill(['segment' => 'target', 'workflow_marking' => 'published'])->save();
        $release = $service->create($entry, 'Take both down', $author);
        $service->putMember($release, $entry->id, null, $author, $target->id);
        $service->putMember($release, $target->id, null, $author);

        $blockers = collect(app(\Splicewire\Beam\Ux\Release\ReleaseReadiness::class)->report($release->fresh())->blockers)
            ->where('code', 'takedown')->values();

        $this->assertCount(1, $blockers);
        $this->assertSame([$entry->id, 'A redirect target cannot be taken down in the same Release.', ['drop']],
            [$blockers[0]->entryId, $blockers[0]->message, $blockers[0]->fixes]);
    }

    public function test_release_resource_and_commands_mount_through_the_existing_particle_surface(): void
    {
        $discovery = app(\Splicewire\Beam\Particle\Attributes\AttributedParticleDiscovery::class);
        foreach ([\Splicewire\Beam\Ux\Data\ReleaseData::class, \Splicewire\Beam\Ux\Particle\ReleaseCommandOp::class,
            \Splicewire\Beam\Ux\Particle\EntryReleaseCreateOp::class] as $class) {
            $discovery->registerClass($class);
        }
        \Splicewire\Beam\Facades\Particle::mount('beam-ux-releases', 'beam-ux-release')->only(['index', 'show'])->ops(['command']);
        \Splicewire\Beam\Facades\Particle::ops('beam-ux-entries', 'beam-ux-entry', 'create-release');
        $routes = collect(app('router')->getRoutes()->getRoutes())->map(fn ($route) => $route->uri())->all();
        $this->assertContains('beam-ux-releases', $routes);
        $this->assertContains('beam-ux-releases/{id}/command', $routes);
        $this->assertContains('beam-ux-entries/{id}/create-release', $routes);
    }

    public function test_every_member_edit_returns_a_reviewed_release_to_draft_and_revokes_its_approval(): void
    {
        // review-r1 (06:02Z): a member edit on an in-review or approved Release must not keep its review. ADR-0226 d6:
        // a changed member returns the Release to review; every member mutation goes through the `revise` transition.
        $entry = $this->publishedPage(self::BODY_ONE);
        $other = $this->publishedPage(self::BODY_ONE);
        $added = $this->publishedPage(self::BODY_ONE);
        $publication = app(EntryPublication::class);
        $draft = $publication->recordDraft($entry, self::BODY_TWO);
        $otherDraft = $publication->recordDraft($other, self::BODY_TWO);
        $addedDraft = $publication->recordDraft($added, self::BODY_TWO);
        [$service, $author, $reviewer] = $this->releaseFixture();
        $edits = [
            'add a member' => fn ($release) => $service->putMember($release, $added->id, $addedDraft->headVersion, $author),
            'change a member\'s version' => fn ($release) => $service->putMember($release, $other->id, $publication->state($other->fresh())->publishedVersion, $author),
            'drop a member' => fn ($release) => $service->dropMember($release, $other->id, $author),
            'rebase' => fn ($release) => $service->rebase($release, $entry->id, $author),
            'use the latest draft' => fn ($release) => $service->rebase($release, $entry->id, $author, true),
        ];
        foreach ($edits as $edit => $apply) {
            foreach (['in_review', 'approved'] as $status) {
                $release = $service->create($entry, "{$edit} while {$status}", $author);
                $service->putMember($release, $entry->id, $draft->headVersion, $author);
                $service->putMember($release, $other->id, $otherDraft->headVersion, $author);
                $service->transition($release, 'submit', $author);
                if ($status === 'approved') {
                    $service->transition($release, 'approve', $reviewer);
                }
                $before = $release->fresh();
                $this->assertSame($status, $before->status);

                $apply($before);

                $after = $release->fresh();
                $this->assertSame('draft', $after->status, "{$edit} while {$status}");
                $this->assertNull($after->reviewed_by, "{$edit} while {$status}");
                $this->assertSame((int) $before->revision + 1, (int) $after->revision, "{$edit} while {$status}");
                $this->assertStringContainsString('author', (string) $after->edited_by, 'the edit names its author');
            }
        }
    }

    public function test_release_schedule_uses_the_existing_calendar_runner_and_rejects_a_revised_intent(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $draft = app(EntryPublication::class)->recordDraft($entry, self::BODY_TWO);
        [$service, $author, $reviewer] = $this->releaseFixture();
        $this->calendarFixture();
        $release = $service->create($entry, 'Scheduled', $author);
        $service->putMember($release, $entry->id, $draft->headVersion, $author);
        $service->transition($release, 'submit', $author);
        $service->transition($release, 'approve', $reviewer);
        $service->schedule($release, '2030-01-01T00:00:00Z', 'UTC', $reviewer);
        $action = \Splicewire\Beam\Calendars\Models\CalendarAction::firstOrFail();
        $this->assertSame('scheduled', $release->fresh()->status);
        $service->rebase($release, $entry->id, $author);
        $service->transition($release, 'submit', $author);
        $service->transition($release, 'approve', $reviewer);
        $attempt = app(\Splicewire\Beam\Calendars\Actions\ActionScheduler::class)->run($action->id, 'tenant:test', \Carbon\CarbonImmutable::parse('2030-01-02T00:00:00Z'));
        $this->assertSame('blocked', $attempt->status);
        $this->assertSame($entry->published_version, $entry->fresh()->published_version);
        $service->schedule($release, '2030-01-02T00:00:00Z', 'UTC', $reviewer);
        $next = \Splicewire\Beam\Calendars\Models\CalendarAction::whereKeyNot($action->id)->firstOrFail();
        $attempt = app(\Splicewire\Beam\Calendars\Actions\ActionScheduler::class)->run($next->id, 'tenant:test', \Carbon\CarbonImmutable::parse('2030-01-03T00:00:00Z'));
        $this->assertSame('applied', $attempt->status, json_encode($attempt->result));
        $this->assertSame($draft->headVersion, $entry->fresh()->published_version);
        $this->assertNull(app(\Splicewire\Beam\Calendars\Actions\ActionScheduler::class)->run($next->id, 'tenant:test', \Carbon\CarbonImmutable::parse('2030-01-03T00:00:00Z')));
    }

    public function test_scheduled_release_rechecks_revoked_member_authority(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $draft = app(EntryPublication::class)->recordDraft($entry, self::BODY_TWO);
        $deny = false;
        [$service, $author, $reviewer] = $this->releaseFixture(function ($actor, $ability) use (&$deny) {
            return ! ($deny && $ability === 'publish');
        });
        $this->calendarFixture();
        $release = $service->create($entry, 'Later', $author);
        $service->putMember($release, $entry->id, $draft->headVersion, $author);
        $service->transition($release, 'submit', $author);
        $service->transition($release, 'approve', $reviewer);
        $service->schedule($release, '2030-01-01T00:00:00Z', 'UTC', $reviewer);
        $deny = true;
        $action = \Splicewire\Beam\Calendars\Models\CalendarAction::firstOrFail();
        $attempt = app(\Splicewire\Beam\Calendars\Actions\ActionScheduler::class)->run($action->id, 'tenant:test', \Carbon\CarbonImmutable::parse('2030-01-02T00:00:00Z'));
        $this->assertSame('blocked', $attempt->status);
        $this->assertSame('scheduled', $release->fresh()->status);
        $this->assertSame($entry->published_version, $entry->fresh()->published_version);
    }

    private function calendarFixture(): void
    {
        $root = dirname((new ReflectionClass(\Splicewire\Beam\Calendars\Actions\ActionService::class))->getFileName(), 3);
        foreach (['create_calendar_actions_table', 'create_calendar_action_attempts_table'] as $name) {
            (require $root.'/database/migrations/shared/'.$name.'.php.stub')->up();
        }
        config(['beam.calendars.action-handlers' => ['kind.workflow-transition' => \Splicewire\Beam\Workflows\Calendar\WorkflowActionHandler::class]]);
        $this->app->singleton(\Splicewire\Beam\Calendars\Actions\ActionService::class);
        $this->app->instance(\Splicewire\Beam\Calendars\Contracts\ActionContextProvider::class,
            new class implements \Splicewire\Beam\Calendars\Contracts\ActionContextProvider
            {
                public function current(): \Splicewire\Beam\Calendars\Actions\ActionContext
                {
                    return new \Splicewire\Beam\Calendars\Actions\ActionContext('user:reviewer', 'user:reviewer', 'tenant:test');
                }
            });
        // The host authenticates the tenant context; Release participation still rechecks every member gate.
        $this->app->instance(\Splicewire\Beam\Workflows\Actions\Contracts\WorkflowActionAuthority::class,
            new class implements \Splicewire\Beam\Workflows\Actions\Contracts\WorkflowActionAuthority
            {
                public function authorize(\Illuminate\Database\Eloquent\Model $subject, string $transition, \Splicewire\Beam\Workflows\Actions\WorkflowActionContext $context): void {}
            });
    }

    public function test_release_rechecks_publish_authority_on_every_member_and_refuses_atomically(): void
    {
        $one = $this->publishedPage(self::BODY_ONE);
        $two = $this->publishedPage(self::BODY_TWO);
        $pub = app(EntryPublication::class);
        $refs = [$one->id => $pub->recordDraft($one, self::BODY_TWO)->headVersion,
            $two->id => $pub->recordDraft($two, self::BODY_ONE)->headVersion];
        $deny = false;
        [$service, $author, $reviewer] = $this->releaseFixture(function ($actor, $ability, $arguments) use (&$deny, $two) {
            return ! ($deny && $ability === 'publish' && ($arguments[0]->id ?? null) === $two->id);
        });
        $release = $service->create($one, 'Both', $author);
        foreach ($refs as $id => $ref) {
            $service->putMember($release, $id, $ref, $author);
        }
        $service->transition($release, 'submit', $author);
        $service->transition($release, 'approve', $reviewer);
        $deny = true;
        try {
            $service->transition($release, 'publish', $reviewer);
            $this->fail('revoked member authority was ignored');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertSame('approved', $release->fresh()->status);
            $this->assertSame($one->published_version, $one->fresh()->published_version);
            $this->assertSame($two->published_version, $two->fresh()->published_version);
        }
    }

    // ---- Launch ticket 74 (HIGH): with review required, NO in-place Save publishes. Measured on a tower install, the
    // editor's save-body moved the publication pin with no Release opened while `review_required` was true, so every
    // save kind was a second, ungated Publish. Each kind is driven through its own operation, both settings.

    /** @return array<string, array{string}> */
    public static function saveKinds(): array
    {
        return ['save-body' => ['body'], 'save-blocks' => ['blocks'], 'save-form' => ['form'], 'save-source' => ['source']];
    }

    /** An entry of the kind's shape, published once (review off) so a later save has a live body to keep. */
    private function publishedEntryFor(string $kind): BeamUxEntry
    {
        if ($kind === 'body' || $kind === 'blocks') {
            return $this->publishedPage(self::BODY_ONE);
        }
        $entry = $kind === 'form'
            ? BeamUxEntry::create(['slug' => 'beam', 'type' => 'theme', 'format' => 'css', 'namespace' => 'theme'])
            : BeamUxEntry::create(['slug' => 'docs-'.substr(bin2hex(random_bytes(4)), 0, 8), 'type' => 'page', 'format' => 'mdx', 'namespace' => null]);
        $this->saveAs($kind, $entry, null, 'one');
        $this->assertNotNull($entry->fresh()->published_version, "the {$kind} fixture is published");

        return $entry->fresh();
    }

    /** One save of `$kind` carrying `$marker`, through its operation's own handle(). */
    private function saveAs(string $kind, BeamUxEntry $entry, mixed $actor, string $marker): array
    {
        $doc = [['kind' => 'block', 'name' => 'h2', 'isComponent' => false, 'dynamic' => false, 'props' => [],
            'children' => [['kind' => 'text', 'value' => $marker]]]];

        return match ($kind) {
            'body' => EntryBodySaveOp::handle($entry->fresh(), $this->saveRequest($doc), $actor),
            'blocks' => \Splicewire\Beam\Ux\Particle\EntryBlocksSaveOp::handle($entry->fresh(),
                Request::create('/beam-ux-entries/x/save-blocks', 'POST', ['body' => $doc]), $actor),
            'form' => \Splicewire\Beam\Ux\Particle\EntryFormSaveOp::handle($entry->fresh(),
                Request::create('/beam-ux-entries/x/save-form', 'POST', ['form' => ['canvas' => ['accent' => self::markerColor($marker)], 'site' => []]]), $actor),
            'source' => \Splicewire\Beam\Ux\Particle\EntrySourceSaveOp::handle($entry->fresh(),
                Request::create('/beam-ux-entries/x/save-source', 'POST', ['source' => "# {$marker}\n\nBody."]), $actor),
        };
    }

    /** A form field holds a colour, so each marker maps to its own. */
    private static function markerColor(string $marker): string
    {
        return '#'.substr(md5($marker), 0, 6);
    }

    /** Whether `$body` carries `$marker` in the kind's own shape. */
    private static function carries(string $kind, ?array $body, string $marker): bool
    {
        $needle = $kind === 'form' ? self::markerColor($marker) : $marker;

        return $body !== null && str_contains(json_encode($body, JSON_UNESCAPED_SLASHES) ?: '', $needle);
    }

    private function workingCopyOf(BeamUxEntry $entry): ?array
    {
        $entry = $entry->fresh();
        if ($entry->particle_id === null) {
            return null;
        }
        $read = app(\Splicewire\Beam\Ux\Storage\StorageDriverResolver::class)->resolve($entry)->read((string) $entry->particle_id);

        return is_array($read?->body) ? $read->body : null;
    }

    /** @return list<\Splicewire\Beam\Ux\Models\BeamUxRelease> */
    private function releasesFor(BeamUxEntry $entry): array
    {
        return \Splicewire\Beam\Ux\Models\BeamUxRelease::query()
            ->whereHas('members', fn ($members) => $members->where('entry_id', $entry->id))
            ->orderBy('created_at')->get()->all();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('saveKinds')]
    public function test_under_review_a_save_holds_the_edit_in_the_working_copy_and_requests_review(string $kind): void
    {
        $entry = $this->publishedEntryFor($kind);
        $pin = $entry->published_version;
        $live = app(EntryPublication::class)->publishedBodyOf($entry);
        [, $author] = $this->releaseFixture();

        $this->saveAs($kind, $entry, $author, 'reviewed-edit');

        $entry = $entry->fresh();
        $this->assertSame($pin, $entry->published_version, 'the publication pin did not move');
        $this->assertSame($live, app(EntryPublication::class)->publishedBodyOf($entry), 'the live body is unchanged');
        $this->assertTrue(self::carries($kind, $this->workingCopyOf($entry), 'reviewed-edit'), 'the working copy holds the edit');
        $state = app(EntryPublication::class)->state($entry);
        $this->assertTrue($state->draftPending, 'the saved version is a pending draft');
        $releases = $this->releasesFor($entry);
        $this->assertCount(1, $releases, 'the save requested one Release');
        $this->assertSame('in_review', $releases[0]->status);
        $this->assertSame('direct', $releases[0]->origin->value);
        $this->assertSame($state->headVersion, $releases[0]->members()->first()->version_id, 'the Release holds the saved version');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('saveKinds')]
    public function test_with_review_off_a_save_is_still_its_own_publish(string $kind): void
    {
        $entry = $this->publishedEntryFor($kind);
        $pin = $entry->published_version;
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        $this->assertFalse((bool) config('beam.ux.releases.review_required'));

        $this->saveAs($kind, $entry, $author, 'live-edit');

        $entry = $entry->fresh();
        $this->assertNotSame($pin, $entry->published_version, 'the pin moved: the save published');
        $this->assertSame(app(EntryPublication::class)->state($entry)->headVersion, $entry->published_version);
        $this->assertTrue(self::carries($kind, app(EntryPublication::class)->publishedBodyOf($entry), 'live-edit'), 'the edit is live');
        $this->assertSame([], $this->releasesFor($entry), 'no Release: review is off');
    }

    public function test_under_review_a_second_save_updates_the_open_release_and_resubmits_it(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author, $reviewer] = $this->releaseFixture();

        $this->saveAs('body', $entry, $author, 'first');
        $first = $this->releasesFor($entry)[0];
        $service->transition($first->fresh(), 'approve', $reviewer);
        $this->assertSame('approved', $first->fresh()->status);

        $this->saveAs('body', $entry, $author, 'second');

        $releases = $this->releasesFor($entry);
        $this->assertCount(1, $releases, 'the open Release was updated, not a second one opened');
        $this->assertSame($first->id, $releases[0]->id);
        $this->assertSame('in_review', $releases[0]->status, 'the change voided the approval and went back to review');
        $this->assertSame(app(EntryPublication::class)->state($entry->fresh())->headVersion, $releases[0]->members()->first()->version_id);
    }

    public function test_under_review_the_saved_edit_goes_live_only_through_the_reviewed_release(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author, $reviewer] = $this->releaseFixture();

        $this->saveAs('body', $entry, $author, 'approved-edit');
        $release = $this->releasesFor($entry)[0];
        $this->assertFalse(self::carries('body', app(EntryPublication::class)->publishedBodyOf($entry->fresh()), 'approved-edit'));

        $service->transition($release->fresh(), 'approve', $reviewer);
        $service->transition($release->fresh(), 'publish', $reviewer);

        $this->assertSame('published', $release->fresh()->status);
        $this->assertSame($release->members()->first()->version_id, $entry->fresh()->published_version);
        $this->assertTrue(self::carries('body', app(EntryPublication::class)->publishedBodyOf($entry->fresh()), 'approved-edit'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('saveKinds')]
    public function test_under_review_a_save_with_no_actor_is_refused_before_it_writes(string $kind): void
    {
        $entry = $this->publishedEntryFor($kind);
        $before = $this->workingCopyOf($entry);
        $this->releaseFixture();

        try {
            $this->saveAs($kind, $entry, null, 'anonymous-edit');
            $this->fail('a save under review with no actor was accepted');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
        }

        $this->assertSame($before, $this->workingCopyOf($entry), 'nothing was written');
        $this->assertSame([], $this->releasesFor($entry));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('saveKinds')]
    public function test_under_review_an_author_who_could_not_request_the_release_is_refused_before_anything_is_written(string $kind): void
    {
        $entry = $this->publishedEntryFor($kind);
        $before = $this->workingCopyOf($entry);
        $versions = $this->versionRows($entry);
        // The host maps `publish` and refuses it: this author may edit but not request a publish.
        [, $author] = $this->releaseFixture(fn ($user, string $ability) => $ability !== 'publish');

        try {
            $this->saveAs($kind, $entry, $author, 'unrequestable-edit');
            $this->fail('a save under review was accepted from an author who cannot request its Release');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
        }

        $this->assertSame($before, $this->workingCopyOf($entry), 'nothing was written');
        $this->assertSame($versions, $this->versionRows($entry), 'no draft version was recorded');
        $this->assertSame([], $this->releasesFor($entry));
    }

    public function test_under_review_a_second_save_decides_on_the_publish_ladder_alone_as_a_direct_release_does(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        // A host that grants `publish` and refuses `update`: a direct Publish is admitted, so a second save must be.
        [, $author] = $this->releaseFixture(fn ($user, string $ability) => $ability !== 'update');

        $this->saveAs('body', $entry, $author, 'first');
        $this->saveAs('body', $entry, $author, 'second');

        $releases = $this->releasesFor($entry);
        $this->assertCount(1, $releases);
        $this->assertSame('in_review', $releases[0]->status);
        $this->assertSame(app(EntryPublication::class)->state($entry->fresh())->headVersion, $releases[0]->members()->first()->version_id);
    }

    public function test_under_review_a_save_never_updates_another_authors_open_release(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author, $reviewer] = $this->releaseFixture();

        $this->saveAs('body', $entry, $author, 'authors-edit');
        $theirs = $this->releasesFor($entry)[0];
        $theirVersion = $theirs->members()->first()->version_id;

        $this->saveAs('body', $entry, $reviewer, 'second-authors-edit');

        $releases = $this->releasesFor($entry);
        $this->assertCount(2, $releases, 'the second author opened their own Release');
        $this->assertSame($theirVersion, $theirs->fresh()->members()->first()->version_id, 'the first author\'s Release still holds their body');
        $this->assertSame('in_review', $theirs->fresh()->status);
    }

    public function test_under_review_a_save_leaves_a_built_release_and_a_take_down_alone(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author] = $this->releaseFixture();
        $draft = app(EntryPublication::class)->recordDraft($entry->fresh(), self::BODY_TWO);
        $built = $service->create($entry->fresh(), 'Batch', $author);
        $service->putMember($built, $entry->id, $draft->headVersion, $author);
        // A take-down needs a managed, published entry (as the take-down cases above set up).
        app(\Splicewire\Beam\Workflows\Binding\WorkflowBindingRegistry::class)->bind('page', \Splicewire\Beam\Ux\Workflow\EntryPublishLifecycle::DEFINITION);
        $entry->forceFill(['workflow_marking' => 'published'])->save();
        $takeDown = $service->requestOne($entry->fresh(), null, $author);
        $this->assertSame('in_review', $takeDown->status);

        $this->saveAs('body', $entry, $author, 'beside-them');

        $this->assertSame($draft->headVersion, $built->fresh()->members()->first()->version_id, 'the built Release is unchanged');
        $this->assertSame('draft', $built->fresh()->status);
        $this->assertNull($takeDown->fresh()->members()->first()->version_id, 'the take-down is still a take-down');
        $this->assertSame('in_review', $takeDown->fresh()->status);
        $saved = collect($this->releasesFor($entry))->reject(fn ($r) => in_array($r->id, [$built->id, $takeDown->id], true))->values();
        $this->assertCount(1, $saved, 'the save opened its own direct Release');
        $this->assertSame(app(EntryPublication::class)->state($entry->fresh())->headVersion, $saved[0]->members()->first()->version_id);
    }

    /** make-editable's two cases under review: a new slug (an empty page) and a code/kit page (its default tree). */
    public static function makeEditableSlugs(): array
    {
        return ['a new slug' => ['launch-74-new'], 'over a kit page' => ['home']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('makeEditableSlugs')]
    public function test_under_review_make_editable_puts_nothing_of_the_authors_live_and_opens_a_release(string $slug): void
    {
        [, $author] = $this->releaseFixture();
        $doc = [['kind' => 'block', 'name' => 'h2', 'isComponent' => false, 'dynamic' => false, 'props' => [],
            'children' => [['kind' => 'text', 'value' => 'made-editable-edit']]]];

        \Splicewire\Beam\Ux\Particle\EntryMakeEditableOp::handle(null,
            Request::create('/beam-ux-entries/make-editable', 'POST', ['slug' => $slug, 'body' => $doc]), $author);

        $entry = BeamUxEntry::query()->where('slug', $slug)->firstOrFail();
        $live = app(EntryPublication::class)->publishedBodyOf($entry);
        $this->assertFalse(self::carries('body', $live, 'made-editable-edit'), 'the author\'s body is not live');
        // What is live is the server-owned initial body, pinned as the page's first version (the kit page's default
        // tree, normalized by the write, or an empty page for a new slug): the baseline, never the author's version.
        $published = collect(app(EntryPublication::class)->state($entry)->versions)->firstWhere('isPublished', true);
        $this->assertSame('baseline', $published?->label);
        $this->assertSame(1, $published->version);
        if ($slug === 'home') {
            $this->assertTrue(self::carries('body', $live, 'st-editable-home'), 'the kit page\'s own default tree is what stays live');
        }
        $this->assertTrue(self::carries('body', $this->workingCopyOf($entry), 'made-editable-edit'), 'the working copy holds the author\'s body');
        $releases = $this->releasesFor($entry);
        $this->assertCount(1, $releases);
        $this->assertSame('in_review', $releases[0]->status);
        $this->assertSame(app(EntryPublication::class)->state($entry)->headVersion, $releases[0]->members()->first()->version_id);
    }

    public function test_under_review_make_editable_with_no_actor_creates_nothing(): void
    {
        $this->releaseFixture();

        try {
            \Splicewire\Beam\Ux\Particle\EntryMakeEditableOp::handle(null,
                Request::create('/beam-ux-entries/make-editable', 'POST', ['slug' => 'launch-74-anon', 'body' => self::BODY_TWO]), null);
            $this->fail('make-editable under review was accepted with no actor');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
        }

        $this->assertFalse(BeamUxEntry::query()->where('slug', 'launch-74-anon')->exists(), 'the new row was rolled back');
    }

    public function test_with_review_off_make_editable_still_publishes_the_authors_body(): void
    {
        $this->releaseFixture(reviewedAndMapped: false);

        \Splicewire\Beam\Ux\Particle\EntryMakeEditableOp::handle(null,
            Request::create('/beam-ux-entries/make-editable', 'POST', ['slug' => 'launch-74-off', 'body' => self::BODY_TWO]), null);

        $entry = BeamUxEntry::query()->where('slug', 'launch-74-off')->firstOrFail();
        $this->assertSame(json_encode(self::BODY_TWO), json_encode(app(EntryPublication::class)->publishedBodyOf($entry)));
        $this->assertSame([], $this->releasesFor($entry));
    }

    /**
     * The same gate when an OPERATOR turns review on at runtime: the override is saved and published through
     * laravel-beam's `beam-config` ops, and the very next editor Save, a real request through the route stack where
     * ApplyConfigOverrides runs, is held for review. A tenant-tier override reaches the same `config()` read; its
     * own test is stacked once config-sections 07 raises the key's ceiling to the tenant tier.
     */
    public function test_an_operator_override_of_review_required_holds_the_very_next_save_body_request(): void
    {
        [$entry] = $this->operatorPublishesReviewRequired();
        \Splicewire\Beam\Facades\Particle::ops('beam-ux-entry', 'beam-ux-entry', [EntryBodySaveOp::class]);
        $entry = $entry->fresh();
        $pin = $entry->published_version;
        $doc = [['kind' => 'block', 'name' => 'h2', 'isComponent' => false, 'dynamic' => false, 'props' => [],
            'children' => [['kind' => 'text', 'value' => 'operator-held']]]];

        $this->postJson("/beam-ux-entry/{$entry->getKey()}/save-body", ['body' => $doc])->assertSuccessful();

        $this->assertSame($pin, $entry->fresh()->published_version, 'nothing went live');
        $this->assertFalse(self::carries('body', app(EntryPublication::class)->publishedBodyOf($entry->fresh()), 'operator-held'));
        $release = collect($this->releasesFor($entry))->last();
        $this->assertNotNull($release, 'the save requested a Release');
        $this->assertSame('in_review', $release->status);
    }

    private function releaseFixture(?\Closure $authorize = null, bool $reviewedAndMapped = true, bool $standardGuardProvider = false, bool $realUserProvider = false): array
    {
        // Most cases here are about REVIEWED Releases and the abilities a host maps: opt in to review, and map
        // `update` and `publish` so they are checked strictly through the Gate. The owner-ruled defaults (review off,
        // abilities unmapped) pass `$reviewedAndMapped = false`, which also installs no blanket Gate::before, so
        // each of those cases declares its own gates.
        if ($reviewedAndMapped) {
            config([
                'beam.ux.releases.review_required' => true,
                'beam.ux.releases.edit_ability' => 'update',
                'beam.ux.releases.publish_ability' => 'publish',
            ]);
        }
        $this->runBeamWorkflowsMigrations();
        foreach (['create_beam_ux_releases_table', 'add_origin_to_beam_ux_releases_table'] as $stub) {
            (require __DIR__."/../database/migrations/shared/{$stub}.php.stub")->up();
        }
        $author = new \Illuminate\Foundation\Auth\User;
        $author->setKeyType('string');
        $author->forceFill(['id' => 'author']);
        $reviewer = new \Illuminate\Foundation\Auth\User;
        $reviewer->setKeyType('string');
        $reviewer->forceFill(['id' => 'reviewer']);
        if ($reviewedAndMapped) {
            \Illuminate\Support\Facades\Gate::before($authorize ?? fn () => true);
        }
        config(['auth.providers.users.model' => \Illuminate\Foundation\Auth\User::class]);
        if ($realUserProvider) {
            config([
                'auth.defaults.guard' => 'web',
                'auth.guards.web.provider' => 'users',
                'auth.providers.users.driver' => 'eloquent',
                'auth.providers.users.model' => \Illuminate\Foundation\Auth\User::class,
            ]);
            \Illuminate\Support\Facades\Auth::forgetGuards();

            return [app(\Splicewire\Beam\Ux\Release\ReleaseService::class), $author, $reviewer];
        }
        $provider = \Mockery::mock(\Illuminate\Contracts\Auth\UserProvider::class);
        $provider->shouldReceive('retrieveById')->andReturnUsing(fn ($id) => $id === 'author' ? $author : ($id === 'reviewer' ? $reviewer : null));
        $guard = \Mockery::mock(\Illuminate\Contracts\Auth\Guard::class);
        $guard->shouldReceive('user')->andReturn(null);
        $guard->shouldReceive('id')->andReturn(null);
        if ($standardGuardProvider) {
            config([
                'auth.defaults.guard' => 'web',
                'auth.defaults.provider' => null,
                'auth.guards.web.provider' => 'users',
            ]);
            \Illuminate\Support\Facades\Auth::shouldReceive('createUserProvider')->with('users')->andReturn($provider);
        } else {
            \Illuminate\Support\Facades\Auth::shouldReceive('createUserProvider')->andReturn($provider);
        }
        \Illuminate\Support\Facades\Auth::shouldReceive('guard')->andReturn($guard);

        return [app(\Splicewire\Beam\Ux\Release\ReleaseService::class), $author, $reviewer];
    }

    // ---- The owner ruling (2026-10-18, launch ticket 00 `5dd27af98`): review off by default, and an upgrade never
    // makes Publish answer 403 to an author. Pre-Releases, the editor's Publish was gated by `ux.author` alone, so the
    // fallback is parity with that, not a widening.

    /** A Publish request for the entry's newest draft, through the editor's operation. */
    private function publishDraftAs(BeamUxEntry $entry, \Illuminate\Contracts\Auth\Authenticatable $actor): EntryPublicationData
    {
        $draft = app(EntryPublication::class)->recordDraft($entry->fresh(), self::BODY_TWO);

        return EntryPublishOp::handle($entry->fresh(), Request::create('/', 'POST', ['ref' => $draft->headVersion]), $actor);
    }

    public function test_by_default_a_sole_author_publish_publishes_at_once(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);

        $state = $this->publishDraftAs($entry, $author);

        $this->assertSame('published', $state->release->status);
        $this->assertSame($state->headVersion, $entry->fresh()->published_version);
    }

    public function test_entry_preview_link_requires_edit_and_names_an_existing_version(): void
    {
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_preview_grants_table.php.stub')->up();
        Route::beamUxSite('site/entry');
        $entry = $this->publishedPage(self::BODY_ONE);
        $otherEntry = $this->publishedPage(self::BODY_ONE);
        [, $author, $reviewer] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => $user?->getAuthIdentifier() === 'author');
        \Illuminate\Support\Facades\Gate::define('update', fn ($user = null, $subject = null) => $user?->getAuthIdentifier() === 'author' && $subject instanceof BeamUxEntry && $subject->is($entry));

        $link = EntryPreviewOp::handle($entry, Request::create('/', 'POST', ['versionId' => $entry->published_version]), $author);
        $token = basename((string) parse_url($link->url, PHP_URL_PATH));

        $this->assertSame(1, DB::table('beam_ux_preview_grants')->count());
        $grant = app(\Splicewire\Beam\Ux\Preview\PreviewGrantService::class)->resolve($token);
        $this->assertSame((string) $entry->getKey(), $grant?->entry_id);
        $this->assertSame((string) $entry->published_version, $grant?->version_id);
        $this->assertNotNull(parse_url($link->url, PHP_URL_QUERY), 'the entry preview link must be signed');

        try {
            EntryPreviewOp::handle($entry, Request::create('/', 'POST', ['versionId' => $otherEntry->published_version]), $author);
            $this->fail('a version belonging to a different entry must not mint a preview link');
        } catch (ValidationException) {
            $this->assertSame(1, DB::table('beam_ux_preview_grants')->count());
        }

        try {
            EntryPreviewOp::handle($entry, Request::create('/', 'POST', ['versionId' => $entry->published_version]), $reviewer);
            $this->fail('a non-editor must not mint a preview link');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertSame(1, DB::table('beam_ux_preview_grants')->count());
        }
    }

    public function test_preview_compiles_a_pruned_saved_version_before_minting_its_grant(): void
    {
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_preview_grants_table.php.stub')->up();
        Route::beamUxSite('site/entry');
        $entry = $this->publishedPage(self::BODY_ONE);
        $oldVersion = (string) $entry->published_version;
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn () => true);
        \Illuminate\Support\Facades\Gate::define('update', fn ($user = null, $subject = null) => $user?->getAuthIdentifier() === 'author' && $subject instanceof BeamUxEntry && $subject->is($entry));

        $this->assertTrue($this->artifacts()->hasVersion($entry, $oldVersion));
        $this->publishDraftAs($entry, $author);
        $entry = $entry->fresh();
        $this->assertNotSame($oldVersion, (string) $entry->published_version);
        $this->assertFalse($this->artifacts()->hasVersion($entry, $oldVersion), 'Publishing prunes the older version artifact.');

        PublicationFakeCompiler::$fails = true;
        try {
            EntryPreviewOp::handle($entry, Request::create('/', 'POST', ['versionId' => $oldVersion]), $author);
            $this->fail('a failed historical compile must not mint a preview grant');
        } catch (CompilationFailed) {
            $this->assertSame(0, DB::table('beam_ux_preview_grants')->count());
        } finally {
            PublicationFakeCompiler::$fails = false;
        }

        $link = EntryPreviewOp::handle($entry, Request::create('/', 'POST', ['versionId' => $oldVersion]), $author);

        $this->assertTrue($this->artifacts()->hasVersion($entry, $oldVersion));
        $this->assertSame($oldVersion, app(\Splicewire\Beam\Ux\Preview\PreviewGrantService::class)
            ->resolve(basename((string) parse_url($link->url, PHP_URL_PATH)))?->version_id);
        $this->assertSame((string) $entry->published_version, (string) $entry->fresh()->published_version,
            'Preview compilation does not move the public publication pin.');
    }

    public function test_a_release_resolves_its_author_from_the_default_guards_provider(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false, standardGuardProvider: true);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);

        $state = $this->publishDraftAs($entry, $author);

        $this->assertSame('published', $state->release->status);
        $this->assertSame($state->headVersion, $entry->fresh()->published_version);
    }

    public function test_a_tenant_release_member_is_resolved_from_the_tenant_actor_model(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $member = $this->publishedPage(self::BODY_TWO);
        $memberVersion = app(EntryPublication::class)->recordDraft($member, self::BODY_ONE)->headVersion;
        [$service, $centralAuthor] = $this->releaseFixture(reviewedAndMapped: false, realUserProvider: true);
        $centralAuthor->forceFill(['id' => 'tenant-author']);
        $this->centralReleaseActorTable();
        $centralAuthor->save();
        $this->tenantReleaseActorTable();
        $tenantActor = (new TenantReleaseActorFixture)->forceFill(['id' => 'tenant-author']);
        $tenantActor->save();
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($actor = null) => $actor instanceof TenantReleaseActorFixture);

        $release = $service->create($entry, 'Tenant author', $tenantActor);
        $service->putMember($release, $member->id, $memberVersion, $tenantActor);

        $this->assertTrue($release->members()->where('entry_id', $member->id)->exists());
    }

    public function test_a_tenant_release_actor_is_resolved_when_sanctum_has_no_provider(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $member = $this->publishedPage(self::BODY_TWO);
        $memberVersion = app(EntryPublication::class)->recordDraft($member, self::BODY_ONE)->headVersion;
        [$service] = $this->releaseFixture(reviewedAndMapped: false, realUserProvider: true);
        $this->tenantReleaseActorTable();
        $tenantActor = (new TenantReleaseActorFixture)->forceFill(['id' => 'tenant-author']);
        $tenantActor->save();
        $this->releaseActorTenancy('tenant-a');

        $authConfig = [
            'auth.defaults.guard' => config('auth.defaults.guard'),
            'auth.guards.sanctum' => config('auth.guards.sanctum'),
            'auth.providers.users.model' => config('auth.providers.users.model'),
        ];

        try {
            config([
                'auth.defaults.guard' => 'sanctum',
                'auth.guards.sanctum' => ['driver' => 'sanctum', 'provider' => null],
                'auth.providers.users.model' => null,
            ]);
            \Illuminate\Support\Facades\Auth::forgetGuards();
            \Illuminate\Support\Facades\Gate::define('ux.author', fn ($actor = null) => $actor instanceof TenantReleaseActorFixture);

            $release = $service->create($entry, 'Sanctum tenant author', $tenantActor);
            $service->putMember($release, $member->id, $memberVersion, $tenantActor);

            $this->assertTrue($release->members()->where('entry_id', $member->id)->exists());
        } finally {
            config($authConfig);
            \Illuminate\Support\Facades\Auth::forgetGuards();
        }
    }

    public function test_a_tenant_actor_does_not_fall_back_to_a_central_user_with_the_same_id(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $member = $this->publishedPage(self::BODY_TWO);
        $memberVersion = app(EntryPublication::class)->recordDraft($member, self::BODY_ONE)->headVersion;
        [$service, $centralAuthor] = $this->releaseFixture(reviewedAndMapped: false, realUserProvider: true);
        $this->centralReleaseActorTable();
        $centralAuthor->save();
        $this->tenantReleaseActorTable();
        $tenantActor = (new TenantReleaseActorFixture)->forceFill(['id' => 'author']);
        $this->assertFalse(DB::connection('release_tenant')->table('users')->where('id', 'author')->exists());
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($actor = null) => $actor instanceof TenantReleaseActorFixture || $actor === $centralAuthor);
        try {
            $release = $service->create($entry, 'No central fallback', $tenantActor);
            $service->putMember($release, $member->id, $memberVersion, $tenantActor);
            $this->fail('A central user with the same identifier must not resolve a missing tenant actor.');
        } catch (\Illuminate\Auth\Access\AuthorizationException $exception) {
            $this->assertSame('A Release requires a currently resolvable author.', $exception->getMessage());
        }
    }

    public function test_a_tenant_release_actor_resolves_only_for_the_tenant_that_created_the_transition(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service] = $this->releaseFixture(reviewedAndMapped: false, realUserProvider: true);
        $this->tenantReleaseActorTable();
        $tenantActor = (new TenantReleaseActorFixture)->forceFill(['id' => 'tenant-author']);
        $tenantActor->save();
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($actor = null) => $actor instanceof TenantReleaseActorFixture);
        $this->releaseActorTenancy('tenant-a');

        $release = $service->create($entry, 'Tenant-bound actor', $tenantActor);
        $context = new \Splicewire\Beam\Workflows\Control\TransitionContext(actor: $release->created_by);

        $service->participate($release, 'revise', $context);

        $this->assertSame('tenant-a', app(TenancyContext::class)->currentTenantId());
    }

    public function test_a_tenant_release_actor_is_not_resolved_for_another_tenant_with_the_same_user_id(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service] = $this->releaseFixture(reviewedAndMapped: false, realUserProvider: true);
        $this->tenantReleaseActorTable();
        $tenantActor = (new TenantReleaseActorFixture)->forceFill(['id' => 'tenant-author']);
        $tenantActor->save();
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($actor = null) => $actor instanceof TenantReleaseActorFixture);
        $this->releaseActorTenancy('tenant-a');
        $release = $service->create($entry, 'Tenant-bound actor', $tenantActor);
        $context = new \Splicewire\Beam\Workflows\Control\TransitionContext(actor: $release->created_by);
        $this->releaseActorTenancy('tenant-b');

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $this->expectExceptionMessage('A Release requires a currently resolvable author.');
        $service->participate($release, 'revise', $context);
    }

    public function test_a_tenant_release_actor_is_not_resolved_without_initialized_tenancy(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service] = $this->releaseFixture(reviewedAndMapped: false, realUserProvider: true);
        $this->tenantReleaseActorTable();
        $tenantActor = (new TenantReleaseActorFixture)->forceFill(['id' => 'tenant-author']);
        $tenantActor->save();
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($actor = null) => $actor instanceof TenantReleaseActorFixture);
        $this->releaseActorTenancy('tenant-a');
        $release = $service->create($entry, 'Tenant-bound actor', $tenantActor);
        $context = new \Splicewire\Beam\Workflows\Control\TransitionContext(actor: $release->created_by);
        $this->releaseActorTenancy(null);

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $this->expectExceptionMessage('A Release requires a currently resolvable author.');
        $service->participate($release, 'revise', $context);
    }

    private function releaseActorTenancy(?string $tenantId): void
    {
        $this->app->instance(TenancyContext::class, new class($tenantId, config('database.default')) implements TenancyContext
        {
            public function __construct(private ?string $tenantId, private ?string $centralConnection) {}

            public function isMultiTenant(): bool
            {
                return true;
            }

            public function isActive(): bool
            {
                return $this->tenantId !== null;
            }

            public function currentTenant(): ?object
            {
                return $this->tenantId === null ? null : (object) ['id' => $this->tenantId];
            }

            public function currentTenantId(): int|string|null
            {
                return $this->tenantId;
            }

            public function centralConnection(): ?string
            {
                return $this->centralConnection;
            }
        });
    }

    public function test_a_central_author_still_places_release_members_through_the_default_provider(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $member = $this->publishedPage(self::BODY_TWO);
        $memberVersion = app(EntryPublication::class)->recordDraft($member, self::BODY_ONE)->headVersion;
        [$service, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($actor = null) => $actor === $author);

        $release = $service->create($entry, 'Central author', $author);
        $service->putMember($release, $member->id, $memberVersion, $author);

        $this->assertTrue($release->members()->where('entry_id', $member->id)->exists());
    }

    private function tenantReleaseActorTable(): void
    {
        config(['database.connections.release_tenant' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::purge('release_tenant');
        Schema::connection('release_tenant')->create('users', function (Blueprint $table): void {
            $table->string('id')->primary();
        });
    }

    private function centralReleaseActorTable(): void
    {
        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->timestamps();
            });
        }
    }

    public function test_a_host_that_opts_into_review_holds_a_publish_for_a_second_author(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        config(['beam.ux.releases.review_required' => true]);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        $pin = $entry->fresh()->published_version;

        $state = $this->publishDraftAs($entry, $author);

        $this->assertSame('in_review', $state->release->status);
        $this->assertSame($pin, $entry->fresh()->published_version);
    }

    /**
     * config-sections 05: the same opt-in as {@see test_a_host_that_opts_into_review_holds_a_publish_for_a_second_author()},
     * made by an OPERATOR at runtime instead of in the host file. Everything runs through real requests: the override is
     * saved and published through laravel-beam's `beam-config` ops, never `config()->set`, and the very next publish of
     * a page, a request through the route stack where laravel-beam's ApplyConfigOverrides runs, is submitted for review
     * with no deploy and no restart. Nothing here syncs the overlay by hand. The package default stays off (owner ruling
     * `5dd27af98`).
     */
    public function test_an_operator_override_of_review_required_submits_the_very_next_publish_request_for_review(): void
    {
        [$entry, $publish, $row] = $this->operatorPublishesReviewRequired();
        $pin = $entry->fresh()->published_version;

        $state = $publish($entry);

        $this->assertSame('in_review', $state['release']['status'], 'the very next publish request is submitted for review');
        $this->assertSame($pin, $entry->fresh()->published_version, 'nothing went live');
        $key = collect($row['keys'])->firstWhere('pointer', '/releases/review_required');
        $this->assertSame('operator', $key['tier']);
        $this->assertSame('live', $key['effect']);
    }

    /**
     * config-sections 07 (deliberate change from 05's `operator` ceiling): `review_required` is overridable up to the
     * TENANT tier, so a workspace admin may require review in their own workspace (laravel-beam's tenant tier); the other
     * `releases` keys stay deploy-only at the host ceiling.
     */
    public function test_review_required_is_declared_overridable_up_to_the_tenant_tier(): void
    {
        $declared = \Splicewire\Beam\Ux\Config\BeamUxSection::keyDeclaration(['releases', 'review_required']);

        $this->assertSame(\Splicewire\Beam\Enums\ConfigTier::Tenant, $declared->ceiling);
        $this->assertSame(\Splicewire\Beam\Enums\ConfigEffect::Live, $declared->effect);
        $this->assertSame(\Splicewire\Beam\Enums\ConfigTier::Host, \Splicewire\Beam\Ux\Config\BeamUxSection::keyDeclaration(['releases', 'allow_self_approval'])->ceiling);
    }

    /**
     * config-sections 05, root ruling df42bf60 (2026-11-15, amending PRD:224): an override counter cache that cannot be
     * read is skipped, never the operator tier. A published `review_required` therefore stays required when the cache
     * breaks, so publishing never fails open on this governance control. The counter is first proven readable (an
     * `array` store), then broken after the override is published.
     */
    public function test_an_unreadable_override_counter_cache_keeps_the_operator_tier_so_review_is_still_required(): void
    {
        config(['beam.core.config_overrides.cache_store' => 'array']);
        [$entry, $publish] = $this->operatorPublishesReviewRequired();
        $pin = $entry->fresh()->published_version;
        \Illuminate\Support\Facades\Cache::extend('cs05-unreachable', fn () => new \Illuminate\Cache\Repository(new \Splicewire\Beam\Ux\Tests\Fixtures\UnreachableCacheStore));
        config(['cache.stores.cs05-unreachable' => ['driver' => 'cs05-unreachable']]);
        // The override is published and applying; now the counter's cache store becomes unreadable.
        config(['beam.core.config_overrides.cache_store' => 'cs05-unreachable']);

        $state = $publish($entry);

        $this->assertSame('in_review', $state['release']['status'], 'the operator tier still applies: the publish is held for review');
        $this->assertSame($pin, $entry->fresh()->published_version, 'nothing went live');
        $this->assertTrue((bool) config('beam.ux.releases.review_required'), 'the operator value stands; the package default does not return');
    }

    /**
     * Save and publish an operator override of `beam.ux.releases.review_required` through real `beam-config` requests.
     *
     * @return array{0: BeamUxEntry, 1: \Closure(BeamUxEntry): array<string, mixed>, 2: array<string, mixed>}
     */
    private function operatorPublishesReviewRequired(): array
    {
        // No cache pin: the override counter runs on this suite's default store, as a real host's does. That store is
        // database-backed with no `cache` table here, so the counter cannot be read, and the operator tier still
        // applies, read uncached (root ruling df42bf60).

        // The operator tier lives on `central`; laravel-beam's own shipped stubs, run there as the host runs them.
        $beam = dirname((new ReflectionClass(\Splicewire\Beam\BeamServiceProvider::class))->getFileName(), 2);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('central');
        try {
            foreach (['create_beam_versions_table', 'create_beam_config_overrides_table'] as $stub) {
                (require $beam.'/database/migrations/shared/'.$stub.'.php.stub')->up();
            }
        } finally {
            DB::setDefaultConnection($default);
        }

        // Subject-free ops mount above any {id} route; the entry's publish op mounts at /beam-ux-entry/{id}/publish.
        \Splicewire\Beam\Facades\Particle::ops('beam-config', 'beam-config', [
            \Splicewire\Beam\Particle\Ops\Config\SaveConfigDraftOp::class,
            \Splicewire\Beam\Particle\Ops\Config\PublishConfigOp::class,
        ]);
        \Splicewire\Beam\Facades\Particle::ops('beam-ux-entry', 'beam-ux-entry', [EntryPublishOp::class]);

        $entry = $this->publishedPage(self::BODY_ONE);
        $this->releaseFixture(reviewedAndMapped: false, realUserProvider: true);
        // A real request resolves its actor through the Eloquent user provider, so the author is a stored,
        // string-keyed user (the stock User's integer key would read 'author' back as 0).
        Schema::create('users', function (Blueprint $table): void {
            $table->string('id')->primary();
        });
        config(['auth.providers.users.model' => ReleaseRequestAuthorFixture::class]);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $author = (new ReleaseRequestAuthorFixture)->forceFill(['id' => 'author']);
        $author->save();
        // Over HTTP the operation controller asks the entitlement plane (`entitlement:ux.author`, as
        // EntryWorkflowOpAbilityTest shows); the op's own body still asks `ux.author` of the Release policy.
        \Illuminate\Support\Facades\Gate::define('entitlement:ux.author', fn ($user = null) => true);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        \Illuminate\Support\Facades\Gate::define('entitlement:os.operate', fn ($user = null) => true);
        $this->actingAs($author);
        $publish = function (BeamUxEntry $entry): array {
            $draft = app(EntryPublication::class)->recordDraft($entry->fresh(), self::BODY_TWO);

            return $this->postJson("/beam-ux-entry/{$entry->getKey()}/publish", ['ref' => $draft->headVersion])->assertSuccessful()->json('data');
        };
        $this->assertFalse((bool) config('beam.ux.releases.review_required'), 'the package default is off');

        $this->postJson('/beam-config/save-draft', [
            'root' => 'beam.ux', 'pointer' => '/releases/review_required', 'op' => 'set', 'value' => 'true',
        ])->assertOk();
        $this->assertSame('published', $publish($this->publishedPage(self::BODY_ONE))['release']['status'], 'a saved draft changes nothing');

        $row = $this->postJson('/beam-config/publish', ['root' => 'beam.ux'])->assertOk()->json('data');

        return [$entry, $publish, $row];
    }

    /**
     * Set up a release fixture and publish the `review_required` override at the TENANT tier (for the cases that
     * do not already run their own fixture). Returns {@see publishTenantOverride()}'s pair.
     *
     * @return array{0: \Closure(BeamUxEntry): array<string, mixed>, 1: array<string, mixed>}
     */
    private function tenantReviewOverride(): array
    {
        $this->releaseFixture(reviewedAndMapped: false, realUserProvider: true);

        return $this->publishTenantOverride();
    }

    /**
     * Publish the `review_required` override at the TENANT tier through real beam-config ops, tenancy left active.
     * Assumes a release fixture is already set up (so it composes with a taken-down page). The override store writes
     * the tenant tier while tenancy is active; the operator base layer is read from central.
     *
     * @return array{0: \Closure(BeamUxEntry): array<string, mixed>, 1: array<string, mixed>}
     */
    private function publishTenantOverride(): array
    {
        $beam = dirname((new ReflectionClass(\Splicewire\Beam\BeamServiceProvider::class))->getFileName(), 2);
        foreach (array_unique(['central', DB::getDefaultConnection()]) as $connection) {
            $default = DB::getDefaultConnection();
            DB::setDefaultConnection($connection);
            try {
                foreach (['create_beam_versions_table', 'create_beam_config_overrides_table'] as $stub) {
                    (require $beam.'/database/migrations/shared/'.$stub.'.php.stub')->up();
                }
            } finally {
                DB::setDefaultConnection($default);
            }
        }

        \Splicewire\Beam\Facades\Particle::ops('beam-config', 'beam-config', [
            \Splicewire\Beam\Particle\Ops\Config\SaveConfigDraftOp::class,
            \Splicewire\Beam\Particle\Ops\Config\PublishConfigOp::class,
        ]);
        \Splicewire\Beam\Facades\Particle::ops('beam-ux-entry', 'beam-ux-entry', [EntryPublishOp::class]);

        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table): void {
                $table->string('id')->primary();
            });
        }
        config(['auth.providers.users.model' => ReleaseRequestAuthorFixture::class]);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $admin = (new ReleaseRequestAuthorFixture)->forceFill(['id' => 'tenant-admin']);
        $admin->save();

        // A workspace admin may require review in their own workspace: the tenant tier authorizes this ability.
        config(['beam.core.config_overrides.tenant_ability' => 'ux.workspace.configure']);
        \Illuminate\Support\Facades\Gate::define('ux.workspace.configure', fn ($user = null) => true);
        \Illuminate\Support\Facades\Gate::define('entitlement:ux.author', fn ($user = null) => true);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        \Illuminate\Support\Facades\Gate::define('entitlement:os.operate', fn ($user = null) => true);
        $this->actingAs($admin);

        // Tenancy ACTIVE -> the override store writes the tenant tier (to the default connection).
        $this->releaseActorTenancy('tenant-a');

        $publish = function (BeamUxEntry $entry): array {
            $draft = app(EntryPublication::class)->recordDraft($entry->fresh(), self::BODY_TWO);

            return $this->postJson("/beam-ux-entry/{$entry->getKey()}/publish", ['ref' => $draft->headVersion])->assertSuccessful()->json('data');
        };

        // Negative control: review is OFF before the override (the package default), so the tenant override is
        // what causes the hold — not a default that was already on (as the operator helper asserts).
        $this->assertFalse((bool) config('beam.ux.releases.review_required'), 'review is off before the tenant override');

        $this->postJson('/beam-config/save-draft', [
            'root' => 'beam.ux', 'pointer' => '/releases/review_required', 'op' => 'set', 'value' => 'true',
        ])->assertOk();

        $row = $this->postJson('/beam-config/publish', ['root' => 'beam.ux'])->assertOk()->json('data');

        return [$publish, $row];
    }

    private function tenantPublishesReviewRequired(): array
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [$publish, $row] = $this->tenantReviewOverride();

        return [$entry, $publish, $row];
    }

    /** The op, route segment and payload that drive one save kind through the route stack. */
    private function saveKindHttp(string $kind): array
    {
        $doc = [['kind' => 'block', 'name' => 'h2', 'isComponent' => false, 'dynamic' => false, 'props' => [],
            'children' => [['kind' => 'text', 'value' => 'tenant-held']]]];

        return match ($kind) {
            'body' => [EntryBodySaveOp::class, 'save-body', ['body' => $doc]],
            'blocks' => [\Splicewire\Beam\Ux\Particle\EntryBlocksSaveOp::class, 'save-blocks', ['body' => $doc]],
            'form' => [\Splicewire\Beam\Ux\Particle\EntryFormSaveOp::class, 'save-form', ['form' => ['canvas' => ['accent' => self::markerColor('tenant-held')], 'site' => []]]],
            'source' => [\Splicewire\Beam\Ux\Particle\EntrySourceSaveOp::class, 'save-source', ['source' => "# tenant-held\n\nBody."]],
        };
    }

    /**
     * config-sections 07 (ticket 74 F2), publish-submit: a workspace admin publishes the review_required override
     * at the TENANT tier through real beam-config ops (the key row reads `tier === 'tenant'`), and the very next
     * publish request — a real request through the route stack — is submitted for review with nothing going live.
     * (The tenant-tier sibling of the operator test at {@see
     * test_an_operator_override_of_review_required_submits_the_very_next_publish_request_for_review()}.)
     */
    public function test_a_tenant_tier_override_of_review_required_submits_the_very_next_publish_request_for_review(): void
    {
        [$entry, $publish, $row] = $this->tenantPublishesReviewRequired();
        $key = collect($row['keys'])->firstWhere('pointer', '/releases/review_required');
        $this->assertSame('tenant', $key['tier'], 'the override is published at the tenant tier');

        $pin = $entry->fresh()->published_version;
        $state = $publish($entry);
        $this->assertSame('in_review', $state['release']['status'], 'the very next publish is held for review');
        $this->assertSame($pin, $entry->fresh()->published_version, 'nothing went live');
    }

    /** The save kinds a tenant-owned (hosted-site) entry holds: body/blocks/form. `source` is code and is refused
     *  for a tenant-owned entry outright (ADR-0227/0233), so it has no held-for-review case at the tenant tier. */
    public static function tenantSaveKinds(): array
    {
        return ['save-body' => ['body'], 'save-blocks' => ['blocks'], 'save-form' => ['form']];
    }

    /**
     * config-sections 07 (ticket 74 F2), save kinds: with review raised to the TENANT tier by a workspace admin,
     * every in-place editor Save is held in the working copy for review, not published live. The override reaches
     * the save's `config()` read because the beam-config publish refreshed `ConfigTenantOverlay` in-process at
     * publish time ({@see \Splicewire\Beam\Config\Overrides\ConfigOverrideStore::announce()}) and testbench shares
     * one config repository across requests — NOT via `ApplyConfigOverrides`, which syncs only the operator tier.
     * The overlay is reverted and re-applied before the save, so the HTTP op re-reads the tenant tier from the
     * tenant store. One case per save kind a tenant-owned entry holds (body/blocks/form; `source` is refused —
     * {@see test_a_tenant_owned_entry_refuses_a_source_save_before_review()}).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('tenantSaveKinds')]
    public function test_a_tenant_tier_review_override_holds_the_very_next_save(string $kind): void
    {
        $entry = $this->publishedEntryFor($kind);
        $pin = $entry->published_version;
        $live = app(EntryPublication::class)->publishedBodyOf($entry);
        [, $row] = $this->tenantReviewOverride();
        $this->assertSame('tenant', collect($row['keys'])->firstWhere('pointer', '/releases/review_required')['tier'], 'the override is at the tenant tier');

        // Re-read the tenant tier from the tenant store (not merely the publish-time refresh) before the save:
        // the revert alone drops the override, and the re-apply re-queries the tenant store and restores it.
        app(\Splicewire\Beam\Config\Overrides\ConfigTenantOverlay::class)->revert();
        $this->assertFalse((bool) config('beam.ux.releases.review_required'), 'the revert alone drops the tenant override');
        app(\Splicewire\Beam\Config\Overrides\ConfigTenantOverlay::class)->apply();
        $this->assertTrue((bool) config('beam.ux.releases.review_required'), 'the re-apply re-reads the tenant override as active');

        [$op, $route, $payload] = $this->saveKindHttp($kind);
        \Splicewire\Beam\Facades\Particle::ops('beam-ux-entry', 'beam-ux-entry', [$op]);
        $this->postJson("/beam-ux-entry/{$entry->getKey()}/{$route}", $payload)->assertSuccessful();

        $entry = $entry->fresh();
        $this->assertSame($pin, $entry->published_version, "the {$kind} save did not move the publication pin");
        $this->assertSame($live, app(EntryPublication::class)->publishedBodyOf($entry), 'the live body is unchanged');
        $this->assertTrue(self::carries($kind, $this->workingCopyOf($entry), 'tenant-held'), 'the working copy holds the edit');
        $releases = $this->releasesFor($entry);
        $this->assertCount(1, $releases, 'exactly one Release opened');
        $release = $releases[0];
        $this->assertSame('in_review', $release->status, 'the save is held for review at the tenant tier');
        $this->assertSame('direct', $release->origin->value, 'the Release origin is direct');
        $this->assertSame(app(EntryPublication::class)->state($entry)->headVersion, $release->members()->first()->version_id, 'the Release member is the new head');
    }

    /**
     * config-sections 07 (ticket 74 F2), the save-source edge: a tenant-owned (hosted-site) entry holds blocks, not
     * source — a source body is code and is refused outright for a tenant-owned entry (ADR-0227 decision 1, ADR-0233
     * decision 6), BEFORE review is ever reached. So there is no held-for-review case for `source` at the tenant
     * tier; the stricter refusal stands, and nothing is published or held.
     */
    public function test_a_tenant_owned_entry_refuses_a_source_save_before_review(): void
    {
        $entry = $this->publishedEntryFor('source');
        [, $row] = $this->tenantReviewOverride();
        $this->assertSame('tenant', collect($row['keys'])->firstWhere('pointer', '/releases/review_required')['tier']);

        [$op, $route, $payload] = $this->saveKindHttp('source');
        \Splicewire\Beam\Facades\Particle::ops('beam-ux-entry', 'beam-ux-entry', [$op]);
        $response = $this->postJson("/beam-ux-entry/{$entry->getKey()}/{$route}", $payload);

        $response->assertStatus(422);
        $this->assertSame('source_hosted_refused', $response->json('codes.source.0'), 'source is refused for a tenant-owned entry');
        $this->assertSame([], $this->releasesFor($entry->fresh()), 'nothing is held for review: the save was refused outright');
    }

    /**
     * config-sections 07 (ticket 74 F2), make-editable: with review raised to the TENANT tier, make-editable (a
     * real request through the route stack) puts nothing of the author's body live — only the server-owned baseline
     * v1 is published — and opens a Release in_review holding the author's body.
     */
    public function test_a_tenant_tier_review_override_holds_make_editable(): void
    {
        [, $row] = $this->tenantReviewOverride();
        $this->assertSame('tenant', collect($row['keys'])->firstWhere('pointer', '/releases/review_required')['tier']);

        \Splicewire\Beam\Facades\Particle::ops('beam-ux-entries', 'beam-ux-entry', [\Splicewire\Beam\Ux\Particle\EntryMakeEditableOp::class]);
        $doc = [['kind' => 'block', 'name' => 'h2', 'isComponent' => false, 'dynamic' => false, 'props' => [],
            'children' => [['kind' => 'text', 'value' => 'tenant-made-editable']]]];
        $this->postJson('/beam-ux-entries/make-editable', ['slug' => 'launch-74-tenant', 'body' => $doc])->assertSuccessful();

        $entry = BeamUxEntry::query()->where('slug', 'launch-74-tenant')->firstOrFail();
        $live = app(EntryPublication::class)->publishedBodyOf($entry);
        $this->assertFalse(self::carries('body', $live, 'tenant-made-editable'), "the author's body is not live");
        $published = collect(app(EntryPublication::class)->state($entry)->versions)->firstWhere('isPublished', true);
        $this->assertSame('baseline', $published?->label, 'only the server-owned baseline is live');
        $this->assertSame(1, $published->version);
        $this->assertTrue(self::carries('body', $this->workingCopyOf($entry), 'tenant-made-editable'), 'the working copy holds the author body');
        $releases = $this->releasesFor($entry);
        $this->assertCount(1, $releases);
        $this->assertSame('in_review', $releases[0]->status, 'make-editable is held for review at the tenant tier');
    }

    /**
     * A taken-down page (taken down while review is OFF) with review then raised to the TENANT tier.
     *
     * @return array{0: BeamUxEntry, 1: mixed, 2: mixed, 3: mixed, 4: array<string, mixed>}
     */
    private function tenantReviewTakenDownPage(): array
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, , $reviewer] = $this->releaseFixture(reviewedAndMapped: false, realUserProvider: true);
        // A real stored author, so the real user provider resolves the take-down's actor (and the actuator's
        // `user:author`) through the users table — created here, before the take-down queries it.
        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table): void {
                $table->string('id')->primary();
            });
        }
        config(['auth.providers.users.model' => ReleaseRequestAuthorFixture::class]);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $author = (new ReleaseRequestAuthorFixture)->forceFill(['id' => 'author']);
        $author->save();
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        app(\Splicewire\Beam\Workflows\Binding\WorkflowBindingRegistry::class)->bind('page', \Splicewire\Beam\Ux\Workflow\EntryPublishLifecycle::DEFINITION);
        $entry->forceFill(['workflow_marking' => 'published'])->save();
        \Splicewire\Beam\Ux\Workflow\EntryWorkflowTransitionOp::handle($entry->fresh(),
            Request::create('/', 'POST', ['transition' => 'unpublish']), $author);
        $this->assertSame('draft', $entry->fresh()->workflow_marking, 'the page is taken down while review is off');

        [, $row] = $this->publishTenantOverride();

        return [$entry->fresh(), $service, $author, $reviewer, $row];
    }

    /**
     * config-sections 07 (ticket 74 F2), workflow publish (ticket 75): with review raised to the TENANT tier, the
     * editor workflow `publish` transition (a real request through the route stack) cannot re-show a reviewed
     * take-down — the page stays down and the re-show waits in a Release in_review at the pinned body.
     */
    public function test_a_tenant_tier_review_override_holds_the_workflow_publish_transition(): void
    {
        [$entry, , , , $row] = $this->tenantReviewTakenDownPage();
        $this->assertSame('tenant', collect($row['keys'])->firstWhere('pointer', '/releases/review_required')['tier']);
        $pin = $entry->published_version;

        \Splicewire\Beam\Facades\Particle::ops('beam-ux-entry', 'beam-ux-entry', [\Splicewire\Beam\Ux\Workflow\EntryWorkflowTransitionOp::class]);
        $this->postJson("/beam-ux-entry/{$entry->getKey()}/transition", ['transition' => 'publish'])->assertSuccessful();

        $this->assertSame('draft', $entry->fresh()->workflow_marking, 'the page is still taken down: nothing re-shown');
        $release = collect($this->releasesFor($entry))->last();
        $this->assertNotNull($release, 'the re-show opened a Release');
        $this->assertSame('in_review', $release->status, 'the re-show waits in review at the tenant tier');
        $this->assertSame($pin, $release->members()->first()->version_id, 'the Release re-shows the pinned body, nothing new');
    }

    /**
     * config-sections 07 (ticket 74 F2), defence-in-depth (ticket 77): the entry model itself refuses a workflow
     * marking that would re-show a taken-down page past TENANT-tier review, for ANY actuator surface (not just the
     * editor op). A non-editor actuator publish is refused with ApprovalRequired and the whole transition rolls back.
     */
    public function test_a_tenant_tier_review_override_holds_an_actuator_publish(): void
    {
        [$entry, , , , $row] = $this->tenantReviewTakenDownPage();
        $this->assertSame('tenant', collect($row['keys'])->firstWhere('pointer', '/releases/review_required')['tier']);
        $this->assertTrue((bool) config('beam.ux.releases.review_required'), 'the tenant override is active in this hop');
        $this->registerEntrySubjectResolver();

        try {
            $this->actuate($entry, 'publish');
            $this->fail('the actuator re-showed a taken-down page past tenant-tier review');
        } catch (\Illuminate\Auth\Access\AuthorizationException $refused) {
            $this->assertSame(\Splicewire\Beam\Ux\Release\ReleaseError::ApprovalRequired->message(), $refused->getMessage());
        }

        $this->assertSame('draft', $entry->fresh()->workflow_marking, 'the whole transition rolled back');
    }

    public function test_a_host_that_defines_no_entry_ability_never_refuses_an_author(): void
    {
        // audiostud's shape: a global `update` for its own models only, and no `publish`.
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        \Illuminate\Support\Facades\Gate::define('update', fn ($user = null, $subject = null) => $subject instanceof BeamParticle);

        $this->assertSame('published', $this->publishDraftAs($entry, $author)->release->status);
    }

    public function test_a_non_author_is_still_refused(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => false);
        $pin = $entry->fresh()->published_version;

        try {
            $this->publishDraftAs($entry, $author);
            $this->fail('A non-author published.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertSame($pin, $entry->fresh()->published_version);
        }
    }

    public function test_a_declared_entry_policy_that_denies_publish_still_refuses(): void
    {
        // The fallback never overrides a policy the host declared for BeamUxEntry.
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        \Illuminate\Support\Facades\Gate::policy(BeamUxEntry::class, DenyPublishEntryPolicy::class);
        $pin = $entry->fresh()->published_version;

        try {
            $this->publishDraftAs($entry, $author);
            $this->fail('A declared policy that denies publish was overridden.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertSame($pin, $entry->fresh()->published_version);
        }
    }

    public function test_a_declared_entry_policy_without_publish_falls_back_to_its_update(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        \Illuminate\Support\Facades\Gate::policy(BeamUxEntry::class, DenyUpdateEntryPolicy::class);

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $this->publishDraftAs($entry, $author);
    }

    public function test_direct_publish_resolves_one_ability_so_a_policy_that_allows_publish_governs(): void
    {
        // orch-peer HIGH on b23e933: the editor's Publish (a Release of one) must decide on ONE ability, the publish
        // ladder (publish, else update, else ux.author). A host policy with publish=true and update=false publishes;
        // checking edit first would refuse before the specific publish decision could govern.
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        \Illuminate\Support\Facades\Gate::policy(BeamUxEntry::class, AllowPublishDenyUpdateEntryPolicy::class);

        $state = $this->publishDraftAs($entry, $author);

        $this->assertSame('published', $state->release->status);
        $this->assertSame($state->headVersion, $entry->fresh()->published_version);
    }

    public function test_a_multi_entry_release_still_checks_edit_on_its_member_operations(): void
    {
        // Only the direct Publish takes the single-ability path; building a Release by hand keeps the edit check.
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        \Illuminate\Support\Facades\Gate::policy(BeamUxEntry::class, AllowPublishDenyUpdateEntryPolicy::class);

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $service->create($entry, 'By hand', $author);
    }

    public function test_a_reviewed_direct_release_keeps_the_single_publish_ability_through_approve_and_publish(): void
    {
        // orch-peer / orch-lead 13:42Z: with review opted in, the later approve and publish of a direct Release of one
        // must decide on the same single publish ability; the provenance lives on the Release row, not in process state.
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author, $reviewer] = $this->releaseFixture(reviewedAndMapped: false);
        config(['beam.ux.releases.review_required' => true]);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        \Illuminate\Support\Facades\Gate::policy(BeamUxEntry::class, AllowPublishDenyUpdateEntryPolicy::class);

        $state = $this->publishDraftAs($entry, $author);
        $this->assertSame('in_review', $state->release->status);
        $release = \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id);
        $this->assertSame(\Splicewire\Beam\Ux\Release\ReleaseOrigin::Direct, $release->origin);

        // A fresh service, as a later request would resolve it.
        $later = app(\Splicewire\Beam\Ux\Release\ReleaseService::class);
        $later->transition($release, 'approve', $reviewer);
        $later->transition($release, 'publish', $reviewer);

        $this->assertSame('published', $release->fresh()->status);
        $this->assertSame($state->headVersion, $entry->fresh()->published_version);
    }

    public function test_direct_and_built_releases_keep_their_own_gates_side_by_side(): void
    {
        // Isolation: the same actor and policy, a direct Release in review next to Releases built by hand. Nothing a
        // direct request does leaks into a built Release, and a member added by hand to a direct Release is an edit.
        $entry = $this->publishedPage(self::BODY_ONE);
        $other = $this->publishedPage(self::BODY_TWO);
        [$service, $author] = $this->releaseFixture(reviewedAndMapped: false);
        config(['beam.ux.releases.review_required' => true]);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        \Illuminate\Support\Facades\Gate::policy(BeamUxEntry::class, AllowPublishDenyUpdateEntryPolicy::class);

        $direct = \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($this->publishDraftAs($entry, $author)->release->id);
        $this->assertSame(\Splicewire\Beam\Ux\Release\ReleaseOrigin::Direct, $direct->origin);

        try {
            $service->create($entry, 'By hand', $author);
            $this->fail('A built Release borrowed the direct gate.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
        }

        try {
            $service->putMember($direct, $other->id, app(EntryPublication::class)->state($other->fresh())->headVersion, $author);
            $this->fail('A member added by hand to a direct Release skipped the edit check.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
        }

        $this->assertSame(1, $direct->members()->count());
        $this->assertSame(1, \Splicewire\Beam\Ux\Models\BeamUxRelease::count());
    }

    public function test_an_emptied_direct_release_refilled_by_hand_is_an_edit(): void
    {
        // orch-peer HIGH on 980e865: a direct Release in review loses its member through a legitimate edit; refilling it
        // by hand is an edit too, so a publisher without `update` is refused. Only requestOne's own first placement
        // takes the publish ladder.
        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author] = $this->releaseFixture(reviewedAndMapped: false);
        config(['beam.ux.releases.review_required' => true]);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        \Illuminate\Support\Facades\Gate::policy(BeamUxEntry::class, ToggleUpdateEntryPolicy::class);
        ToggleUpdateEntryPolicy::$update = true;

        $state = $this->publishDraftAs($entry, $author);
        $direct = \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail($state->release->id);
        $service->dropMember($direct, $entry->id, $author);
        $this->assertSame(0, $direct->members()->count());

        ToggleUpdateEntryPolicy::$update = false;
        try {
            $service->putMember($direct, $entry->id, $state->headVersion, $author);
            $this->fail('A hand-added member of an emptied direct Release skipped the edit check.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertSame(0, $direct->members()->count());
        } finally {
            ToggleUpdateEntryPolicy::$update = true;
        }
    }

    public function test_the_origin_alter_reaches_a_releases_table_made_by_the_earlier_create_and_is_idempotent(): void
    {
        // orch-peer HIGH on 980e865: `origin` arrives as its own ALTER stub, because editing the create reaches nothing
        // already migrated. A table from the create alone gains the column, an existing Release reads as built, and a
        // second run changes nothing. (A fresh install runs the same two stubs.)
        Schema::dropIfExists('beam_ux_release_members');
        Schema::dropIfExists('beam_ux_releases');
        (require __DIR__.'/../database/migrations/shared/create_beam_ux_releases_table.php.stub')->up();
        $this->assertFalse(Schema::hasColumn('beam_ux_releases', 'origin'));
        DB::table('beam_ux_releases')->insert([
            'id' => '00000000-0000-0000-0000-000000000001', 'title' => 'Earlier', 'realm' => 'site',
            'created_by' => 'user:1', 'edited_by' => 'user:1', 'status' => 'draft',
        ]);

        $alter = __DIR__.'/../database/migrations/shared/add_origin_to_beam_ux_releases_table.php.stub';
        (require $alter)->up();
        (require $alter)->up();

        $this->assertTrue(Schema::hasColumn('beam_ux_releases', 'origin'));
        $this->assertSame(
            \Splicewire\Beam\Ux\Release\ReleaseOrigin::Built,
            \Splicewire\Beam\Ux\Models\BeamUxRelease::findOrFail('00000000-0000-0000-0000-000000000001')->origin,
        );
    }

    public function test_a_caller_cannot_claim_the_direct_origin(): void
    {
        // orch-peer HIGH on 980e865: public create() keeps its three-argument, built-only shape; only requestOne opens a
        // Direct Release, and the stored value is constrained by the ReleaseOrigin cast.
        $create = new ReflectionClass(\Splicewire\Beam\Ux\Release\ReleaseService::class);
        $this->assertCount(3, $create->getMethod('create')->getParameters());
        $this->assertFalse($create->getMethod('open')->isPublic());
        $this->assertFalse($create->getMethod('place')->isPublic());

        $entry = $this->publishedPage(self::BODY_ONE);
        [$service, $author] = $this->releaseFixture();
        $built = $service->create($entry, 'By hand', $author);
        $this->assertSame(\Splicewire\Beam\Ux\Release\ReleaseOrigin::Built, $built->fresh()->origin);

        DB::table('beam_ux_releases')->where('id', $built->id)->update(['origin' => 'direct-ish']);
        $this->expectException(\ValueError::class);
        $built->fresh()->origin;
    }

    public function test_save_draft_keeps_its_pre_releases_gate_and_never_consults_an_entry_policy(): void
    {
        // orch-lead 13:14Z: every operation keeps exactly its pre-Releases authorization. At 86d4b98 save-draft was
        // `ux.author`, subject-free (`abilityModel: false`, pinned by
        // test_every_operation_declares_its_shape_slots_and_the_one_entitlement_plane), and its write gate consulted
        // no policy. So an author whom an entry `update` would deny still saves a draft, before and after this change.
        $entry = $this->publishedPage(self::BODY_ONE);
        [, $author] = $this->releaseFixture(reviewedAndMapped: false);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => true);
        \Illuminate\Support\Facades\Gate::before(fn ($user, string $ability) => $ability === 'update' ? false : null);
        $head = app(EntryPublication::class)->state($entry->fresh())->headVersion;

        $state = EntryDraftSaveOp::handle($entry->fresh(), Request::create('/', 'POST', ['body' => self::BODY_TWO, 'baseVersion' => $head]), $author);

        $this->assertNotSame($head, $state->headVersion);
    }

    public function test_release_batch_compile_failure_keeps_every_pin_and_public_artifact(): void
    {
        $one = $this->publishedPage(self::BODY_ONE);
        $two = $this->publishedPage(self::BODY_TWO);
        $pub = app(EntryPublication::class);
        $before = [$one->published_version, $two->published_version];
        $oldArtifacts = [$this->artifacts()->read($one), $this->artifacts()->read($two)];
        $a = $pub->recordDraft($one, self::BODY_TWO);
        $b = $pub->recordDraft($two, self::BODY_ONE);
        $this->artifacts()->forgetVersion($two, $b->headVersion);
        PublicationFakeCompiler::$fails = true;
        try {
            $pub->publishVersions($one, [$one->id => $a->headVersion, $two->id => $b->headVersion]);
            $this->fail('failed compilation published a Release');
        } catch (CompilationFailed) {
            $this->assertSame($before, [$one->fresh()->published_version, $two->fresh()->published_version]);
            $this->assertSame($oldArtifacts, [$this->artifacts()->read($one->fresh()), $this->artifacts()->read($two->fresh())]);
        } finally {
            PublicationFakeCompiler::$fails = false;
        }
    }

    public function test_release_batch_refuses_a_stale_pin_before_any_member_moves(): void
    {
        $one = $this->publishedPage(self::BODY_ONE);
        $two = $this->publishedPage(self::BODY_TWO);
        $pub = app(EntryPublication::class);
        $pins = [$one->id => $one->published_version, $two->id => $two->published_version];
        $a = $pub->recordDraft($one, self::BODY_TWO);
        $b = $pub->recordDraft($two, self::BODY_ONE);
        $pub->publishVersion($two, $b->headVersion);
        try {
            $pub->publishVersions($one, [$one->id => $a->headVersion, $two->id => $b->headVersion], expectedPins: $pins);
            $this->fail('stale Release was published');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('release', $exception->errors());
            $this->assertSame($pins[$one->id], $one->fresh()->published_version);
            $this->assertSame($b->headVersion, $two->fresh()->published_version);
        }
    }

    public function test_page_settings_are_drafted_with_body_and_only_published_from_the_named_version(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $entry->forceFill(['title' => 'Published title'])->save();
        $publication = app(EntryPublication::class);
        $base = $publication->state($entry)->headVersion;
        $draft = EntryDraftSaveOp::handle($entry, Request::create('/', 'POST', [
            'body' => self::BODY_TWO, 'baseVersion' => $base,
            'pageSettings' => ['title' => 'Draft title', 'parentId' => null, 'segment' => 'draft-page'],
        ]), null);
        $this->assertSame('Published title', $entry->fresh()->title);
        $particle = $entry->fresh()->particle;
        $version = app(\Rushing\Versioning\Contracts\VersionStore::class)->version($particle, $draft->headVersion);
        $this->assertSame('Draft title', $version->snapshot['meta']['pageSettings']['title'] ?? null);
        $publication->publishVersion($entry->fresh(), $draft->headVersion);
        $this->assertSame('Draft title', $entry->fresh()->title);
        $this->assertSame('draft-page', $entry->fresh()->segment);
    }

    public function test_restoring_page_settings_keeps_live_fields_until_publish_and_first_date_is_stable(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $pub = app(EntryPublication::class);
        $first = $pub->draftFromBase($entry, self::BODY_TWO, $pub->state($entry)->headVersion, pageSettings: new \Splicewire\Beam\Ux\Data\EntryPageSettingsData(title: 'First', segment: 'first'));
        $pub->publishVersion($entry->fresh(), $first->headVersion);
        $firstDate = $entry->fresh()->first_published_at;
        $this->assertNotNull($firstDate);
        $second = $pub->draftFromBase($entry->fresh(), self::BODY_ONE, $first->headVersion, pageSettings: new \Splicewire\Beam\Ux\Data\EntryPageSettingsData(title: 'Second', segment: 'second'));
        $pub->publishVersion($entry->fresh(), $second->headVersion);
        $restored = $pub->restore($entry->fresh(), $first->headVersion);
        $this->assertSame('Second', $entry->fresh()->title);
        $pub->publishVersion($entry->fresh(), $restored->headVersion);
        $this->assertSame('First', $entry->fresh()->title);
        $this->assertSame($firstDate, $entry->fresh()->first_published_at);
    }

    public function test_entry_form_cannot_change_a_published_pages_settings_outside_history(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $request = Request::create('/entries/'.$entry->id, 'PATCH');
        $route = new \Illuminate\Routing\Route(['PATCH'], 'entries/{id}', fn () => null);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);
        $input = \Splicewire\Beam\Ux\Data\BeamUxEntryInputData::fromModel($entry);
        $input->title = 'Direct live overwrite';
        $this->expectException(ValidationException::class);
        $input->toModelAttributes();
    }

    public function test_named_settings_publish_under_a_bodyless_canonical_root_does_not_publish_the_root(): void
    {
        $root = BeamUxEntry::rootFor('site')->fresh();
        $before = $root->getAttributes();
        $publication = app(EntryPublication::class);
        $parent = $this->publishedPage(self::BODY_ONE);
        $parent->forceFill(['parent_id' => $root->id, 'segment' => 'docs'])->save();
        $entry = $this->publishedPage(self::BODY_ONE);
        $entry->forceFill(['parent_id' => $parent->id, 'segment' => 'guide', 'title' => 'Old', 'nav_order' => 40])->save();
        $pin = $entry->published_version;
        $draft = $publication->draftFromBase($entry, self::BODY_ONE, $pin, pageSettings: new \Splicewire\Beam\Ux\Data\EntryPageSettingsData(
            title: 'Reviewed title', parentId: $parent->id, segment: 'guide', navOrder: 40,
        ));
        $this->assertSame('Old', $entry->fresh()->title);

        $versionsBeforePublish = \DB::table(Beam::table('versions'))->count();
        $published = $publication->publishVersion($entry->fresh(), $draft->headVersion);

        $this->assertSame($versionsBeforePublish, \DB::table(Beam::table('versions'))->count());
        $this->assertSame($draft->headVersion, $published->publishedVersion);
        $this->assertSame('Reviewed title', $entry->fresh()->title);
        $this->assertSame(40, $entry->fresh()->nav_order);
        $this->assertSame(self::BODY_ONE, $entry->fresh()->particle->payload);
        $this->assertSame('/docs/guide', $entry->fresh()->url());
        $this->assertSame($before, $root->fresh()->getAttributes());
        $this->assertNull($root->fresh()->particle_id);
        $this->assertNull($root->fresh()->published_version);
        $this->assertCount(2, $published->versions);
    }

    public function test_url_move_under_canonical_root_still_checks_collisions_and_cycles(): void
    {
        $root = BeamUxEntry::rootFor('site')->fresh();
        $before = $root->getAttributes();
        $entry = $this->publishedPage(self::BODY_ONE);
        $entry->forceFill(['parent_id' => $root->id, 'segment' => 'old'])->save();
        $other = $this->publishedPage(self::BODY_ONE);
        $other->forceFill(['parent_id' => $root->id, 'segment' => '/taken'])->save();
        $check = app(\Splicewire\Beam\Ux\Publish\EntryUrlChanges::class);
        $check->assertAllowed($entry, [$entry->id => ['parentId' => $root->id, 'segment' => 'new']]);
        foreach ([
            [$entry->id => ['parentId' => $root->id, 'segment' => 'taken']],
            [$root->id => ['parentId' => $entry->id, 'segment' => null]],
        ] as $changes) {
            try {
                $check->assertAllowed($entry, $changes);
                $this->fail('An invalid final graph was admitted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('pageSettings.parentId', $exception->errors());
            }
        }
        $this->assertSame($before, $root->fresh()->getAttributes());
        $this->assertSame('old', $entry->fresh()->segment);
    }

    public static function nonCanonicalRootParents(): array
    {
        return array_map(fn ($case) => [$case], ['ordinary', 'impostor', 'wrong-realm', 'wrong-type', 'hidden', 'unmarked', 'addressable', 'body', 'deleted', 'missing', 'broken-root']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonCanonicalRootParents')]
    public function test_no_pin_parent_admission_is_limited_to_the_canonical_structural_root(string $case): void
    {
        $root = BeamUxEntry::rootFor('site');
        $entry = $this->publishedPage(self::BODY_ONE);
        $parentId = $root->id;
        match ($case) {
            'ordinary' => $root->forceFill(['namespace' => 'content'])->save(),
            'impostor' => $root->forceFill(['slug' => 'not-the-realm'])->save(),
            'wrong-realm' => $root->forceFill(['realm' => 'operator', 'realms' => ['operator'], 'slug' => 'operator'])->save(),
            'wrong-type' => $root->forceFill(['type' => 'component'])->save(),
            'hidden' => $root->forceFill(['workflow_marking' => 'draft'])->save(),
            'unmarked' => $root->forceFill(['workflow_marking' => null])->save(),
            'addressable' => $root->forceFill(['segment' => 'root-content'])->save(),
            'body' => $root->forceFill(['particle_id' => $entry->particle_id])->save(),
            'deleted' => $root->delete(),
            'missing' => $parentId = (string) \Illuminate\Support\Str::uuid(),
            'broken-root' => $root->forceFill(['parent_id' => (string) \Illuminate\Support\Str::uuid()])->save(),
        };
        $before = $entry->fresh()->getAttributes();
        try {
            app(\Splicewire\Beam\Ux\Publish\EntryUrlChanges::class)->assertAllowed($entry, [
                $entry->id => ['parentId' => $parentId, 'segment' => 'guide'],
            ]);
            $this->fail('An invalid no-pin parent was admitted: '.$case);
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('pageSettings.parentId', $exception->errors());
        }
        $this->assertSame($before, $entry->fresh()->getAttributes());
    }

    public function test_canonical_root_exception_respects_the_existing_publish_gate(): void
    {
        $root = BeamUxEntry::rootFor('site');
        $entry = $this->publishedPage(self::BODY_ONE);
        $this->app->instance(\Splicewire\Beam\Ux\Sitemap\EntryPublishGate::class, new class implements \Splicewire\Beam\Ux\Sitemap\EntryPublishGate
        {
            public function isPublished(BeamUxEntry $entry): bool
            {
                return false;
            }
        });
        $this->expectException(ValidationException::class);
        app(\Splicewire\Beam\Ux\Publish\EntryUrlChanges::class)->assertAllowed($entry, [
            $entry->id => ['parentId' => $root->id, 'segment' => 'guide'],
        ]);
    }

    public function test_canonical_root_is_found_only_on_the_entry_connection(): void
    {
        config(['database.connections.root_elsewhere' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $this->createTables('root_elsewhere');
        $foreign = BeamUxEntry::on('root_elsewhere')->create([
            'namespace' => 'realms', 'slug' => 'site', 'realm' => 'site', 'realms' => ['site'],
            'type' => 'page', 'workflow_marking' => BeamUxEntry::MARKING_PUBLISHED,
        ]);
        $entry = $this->publishedPage(self::BODY_ONE);
        $this->expectException(ValidationException::class);
        app(\Splicewire\Beam\Ux\Publish\EntryUrlChanges::class)->assertAllowed($entry, [
            $entry->id => ['parentId' => $foreign->id, 'segment' => 'guide'],
        ]);
    }

    public function test_batch_url_check_accepts_a_swap_but_refuses_a_collision(): void
    {
        $one = $this->publishedPage(self::BODY_ONE);
        $two = $this->publishedPage(self::BODY_TWO);
        $one->forceFill(['segment' => 'one'])->save();
        $two->forceFill(['segment' => 'two'])->save();
        $check = app(\Splicewire\Beam\Ux\Publish\EntryUrlChanges::class);
        $check->assertAllowed($one, [
            $one->id => ['parentId' => null, 'segment' => 'two'],
            $two->id => ['parentId' => null, 'segment' => 'one'],
        ]);
        $this->assertSame('one', $one->fresh()->segment);
        $this->expectException(ValidationException::class);
        $check->assertAllowed($one, [$one->id => ['parentId' => null, 'segment' => 'two']]);
    }

    public function test_batch_url_check_refuses_an_unpublished_parent(): void
    {
        $child = $this->publishedPage(self::BODY_ONE);
        $parent = $this->pageWithUnversionedBody(self::BODY_TWO);
        $this->expectException(ValidationException::class);
        app(\Splicewire\Beam\Ux\Publish\EntryUrlChanges::class)->assertAllowed($child, [
            $child->id => ['parentId' => $parent->id, 'segment' => 'child'],
        ]);
    }

    public function test_batch_includes_a_new_parent_and_uses_the_existing_absolute_url_grammar(): void
    {
        $parent = $this->pageWithUnversionedBody(self::BODY_ONE);
        $child = $this->publishedPage(self::BODY_TWO);
        $other = $this->publishedPage(self::BODY_ONE);
        $other->forceFill(['segment' => '/taken'])->save();
        $check = app(\Splicewire\Beam\Ux\Publish\EntryUrlChanges::class);
        $check->assertAllowed($child, [
            $parent->id => ['parentId' => null, 'segment' => 'parent'],
            $child->id => ['parentId' => $parent->id, 'segment' => './child'],
        ]);
        $this->expectException(ValidationException::class);
        $check->assertAllowed($child, [
            $parent->id => ['parentId' => null, 'segment' => 'parent'],
            $child->id => ['parentId' => $parent->id, 'segment' => '/taken'],
        ]);
    }

    public function test_batch_refuses_a_cycle_without_mutating_rows(): void
    {
        $one = $this->publishedPage(self::BODY_ONE);
        $two = $this->publishedPage(self::BODY_TWO);
        try {
            app(\Splicewire\Beam\Ux\Publish\EntryUrlChanges::class)->assertAllowed($one, [
                $one->id => ['parentId' => $two->id, 'segment' => 'one'],
                $two->id => ['parentId' => $one->id, 'segment' => 'two'],
            ]);
            $this->fail('cycle was admitted');
        } catch (ValidationException) {
            $this->assertNull($one->fresh()->parent_id);
            $this->assertNull($two->fresh()->parent_id);
        }
    }

    public function test_body_only_save_preserves_the_working_page_settings(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $pub = app(EntryPublication::class);
        $first = $pub->draftFromBase($entry, self::BODY_TWO, $pub->state($entry)->headVersion, pageSettings: new \Splicewire\Beam\Ux\Data\EntryPageSettingsData(title: 'Draft', segment: 'draft'));
        $next = $pub->recordDraft($entry->fresh(), self::BODY_ONE);
        $pub->publishVersion($entry->fresh(), $next->headVersion);
        $this->assertSame('Draft', $entry->fresh()->title);
        $this->assertSame('draft', $entry->fresh()->segment);
    }

    public function test_invalid_page_settings_refuse_before_recording_a_draft(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $pub = app(EntryPublication::class);
        $before = $pub->state($entry)->headVersion;
        try {
            EntryDraftSaveOp::handle($entry, Request::create('/', 'POST', [
                'body' => self::BODY_TWO, 'baseVersion' => $before,
                'pageSettings' => ['title' => 'Page', 'pageType' => 'InventedType'],
            ]), null);
            $this->fail('invalid page type was accepted');
        } catch (ValidationException) {
            $this->assertSame($before, $pub->state($entry->fresh())->headVersion);
        }
    }

    public function test_page_settings_on_a_component_refuse_before_any_write(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $entry->type = UxType::Component;
        $entry->save();
        $publication = app(EntryPublication::class);
        $before = $publication->state($entry)->headVersion;
        try {
            $publication->draftFromBase($entry, self::BODY_TWO, $before, pageSettings: new \Splicewire\Beam\Ux\Data\EntryPageSettingsData(title: 'Not a page'));
            $this->fail('component accepted page settings');
        } catch (ValidationException) {
            $this->assertSame($before, $publication->state($entry->fresh())->headVersion);
        }
    }

    public function test_editor_draft_refuses_a_stale_base_before_any_write(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $publication = app(EntryPublication::class);
        $base = $publication->state($entry)->headVersion;
        $first = EntryDraftSaveOp::handle($entry, Request::create('/', 'POST', ['body' => self::BODY_TWO, 'baseVersion' => $base]), null);
        $this->assertNotSame($base, $first->headVersion);
        try {
            EntryDraftSaveOp::handle($entry->fresh(), Request::create('/', 'POST', ['body' => self::BODY_ONE, 'baseVersion' => $base]), null);
            $this->fail('stale editor save was accepted');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            $this->assertStringContainsString('base', $e->getMessage());
        }
        $this->assertSame($first->headVersion, $publication->state($entry->fresh())->headVersion);
        $this->assertCount(2, $publication->state($entry->fresh())->versions);
        $this->assertSame(self::BODY_TWO, $entry->fresh()->particle->payload);
    }

    public function test_next_author_write_migrates_legacy_style_to_the_versioned_block_field(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $body = self::BODY_ONE;
        $body[0]['props'] = [['name' => 'style', 'kind' => 'string', 'value' => 'color:red']];
        $written = app(EntryPublication::class)->write($entry, $body);
        $this->assertSame(['color' => 'red'], $written['body'][0]['style']['layers'][0]['declarations']);
        $this->assertSame([], $written['body'][0]['props']);
    }

    public function test_named_publish_pins_the_seen_version_without_replacing_a_newer_working_head(): void
    {
        [, $author] = $this->releaseFixture();
        config(['beam.ux.releases.review_required' => false]);
        $entry = $this->publishedPage(self::BODY_ONE);
        $publication = app(EntryPublication::class);
        $seen = $publication->recordDraft($entry->fresh(), self::BODY_TWO);
        $later = $publication->recordDraft($entry->fresh(), self::BODY_ONE);
        $published = EntryPublishOp::handle($entry->fresh(), Request::create('/', 'POST', ['ref' => $seen->headVersion]), $author);
        $this->assertSame($seen->headVersion, $published->publishedVersion);
        $this->assertSame($later->headVersion, $published->headVersion);
        $this->assertTrue($published->draftPending);
        $this->assertFalse($published->release->members[0]->stale, 'A Release is not stale after its own successful pin move.');
        $this->assertStringContainsString('Two', (string) $this->artifacts()->read($entry->fresh()));
        $this->assertSame(self::BODY_ONE, $entry->fresh()->particle->payload);
    }

    public function test_ep10_save_compiles_its_version_and_preserves_the_public_artifact(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $state = app(EntryPublication::class)->recordDraft($entry->fresh(), self::BODY_TWO);
        $draft = clone $entry->fresh();
        $draft->published_version = $state->headVersion;
        $this->assertStringContainsString('Two', (string) $this->artifacts()->read($draft));
        $this->assertStringContainsString('One', (string) $this->artifacts()->read($entry->fresh()));
    }

    public function test_ep10_prunes_only_obsolete_artifacts_and_restore_recompiles_its_draft(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $publication = app(EntryPublication::class);
        $first = $publication->recordDraft($entry->fresh(), self::BODY_TWO);
        $firstPath = $this->artifacts()->path($entry, $this->artifacts()->versionKey($first->headVersion));
        $this->assertTrue($this->artifacts()->disk()->exists($firstPath));
        $publication->recordDraft($entry->fresh(), self::BODY_ONE);
        $this->assertFalse($this->artifacts()->disk()->exists($firstPath));
        $this->assertStringContainsString('One', (string) $this->artifacts()->read($entry->fresh()));

        $restored = $publication->restore($entry->fresh(), $first->headVersion);
        $restoredPath = $this->artifacts()->path($entry, $this->artifacts()->versionKey($restored->headVersion));
        $this->assertStringContainsString('Two', $this->artifacts()->disk()->get($restoredPath));
        $this->assertSame($first->publishedVersion, $restored->publishedVersion);
        $this->assertTrue($restored->draftPending);
    }

    public function test_ep10_publish_of_missing_artifact_compiles_the_named_snapshot_not_the_head(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $publication = app(EntryPublication::class);
        $first = $publication->recordDraft($entry->fresh(), self::BODY_TWO);
        $latest = $publication->recordDraft($entry->fresh(), self::BODY_ONE);
        $state = $publication->publishVersion($entry->fresh(), $first->headVersion);
        $this->assertSame($first->headVersion, $state->publishedVersion);
        $this->assertSame($latest->headVersion, $state->headVersion);
        $this->assertStringContainsString('Two', (string) $this->artifacts()->read($entry->fresh()));
        $this->assertSame(self::BODY_ONE, BeamParticle::find($entry->particle_id)->payload);
    }

    public function test_ep10_backfill_uses_the_pin_snapshot_and_keeps_the_draft_artifact(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $state = app(EntryPublication::class)->recordDraft($entry->fresh(), self::BODY_TWO);
        app(CompileEntryBody::class)->forEntry($entry->fresh(), force: true);
        $this->assertStringContainsString('One', (string) $this->artifacts()->read($entry->fresh()));
        $draftPath = $this->artifacts()->path($entry, $this->artifacts()->versionKey($state->headVersion));
        $this->assertStringContainsString('Two', $this->artifacts()->disk()->get($draftPath));
    }

    public function test_ep10_programmatic_save_retains_body_but_does_not_publish_a_failed_compile(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $pin = $entry->published_version;
        PublicationFakeCompiler::$fails = true;
        try {
            try {
                EntryBodySaveOp::handle($entry->fresh(), Request::create('/', 'POST', ['body' => self::BODY_TWO]), null);
                $this->fail('Programmatic save published an uncompilable version.');
            } catch (CompilationFailed $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
            $this->assertSame(self::BODY_TWO, BeamParticle::find($entry->particle_id)->payload);
            $this->assertSame($pin, $entry->fresh()->published_version);
            $this->assertTrue(app(EntryPublication::class)->state($entry->fresh())->draftPending);
        } finally {
            PublicationFakeCompiler::$fails = false;
        }
    }

    public function test_ep10_failed_draft_compile_keeps_the_draft_and_publish_refuses(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $pin = $entry->published_version;
        $publication = app(EntryPublication::class);
        PublicationFakeCompiler::$fails = true;
        try {
            $state = $publication->recordDraft($entry->fresh(), self::BODY_TWO);
            $this->assertNotNull($state->compileError);
            $this->assertTrue($state->draftPending);
            $this->assertSame(self::BODY_TWO, BeamParticle::find($entry->particle_id)->payload);
            try {
                $publication->publishVersion($entry->fresh(), $state->headVersion);
                $this->fail('Publish accepted an uncompilable version');
            } catch (CompilationFailed $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
            $this->assertSame($pin, $entry->fresh()->published_version);
            $this->assertStringContainsString('One', (string) $this->artifacts()->read($entry->fresh()));
        } finally {
            PublicationFakeCompiler::$fails = false;
        }
    }

    public function test_a_draft_is_recorded_as_a_version_and_the_reader_keeps_the_published_body(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $publishedPath = $this->artifacts()->path($entry->fresh());

        $state = app(EntryPublication::class)->recordDraft($entry->fresh(), self::BODY_TWO, 'my draft');

        $this->assertTrue($state->draftPending, 'the two pins agree after a draft');
        $this->assertNotSame($state->headVersion, $state->publishedVersion);
        $this->assertCount(2, $state->versions);
        $this->assertSame('my draft', $state->versions[0]->label);
        $this->assertTrue($state->versions[0]->isHead);
        $this->assertFalse($state->versions[0]->isHead && $state->versions[0]->isPublished);

        // The reader's whole answer: same address, same module, and it is the PREVIOUS body.
        $fresh = $entry->fresh();
        $this->assertSame($publishedPath, $this->artifacts()->path($fresh), 'a draft moved the public artifact address');
        $this->assertStringContainsString('One', (string) $this->artifacts()->read($fresh));
        $this->assertStringNotContainsString('Two', (string) $this->artifacts()->read($fresh));
    }

    public function test_publishing_moves_the_pin_and_compiles_the_drafted_body_at_its_new_address(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $publication = app(EntryPublication::class);
        $publication->recordDraft($entry->fresh(), self::BODY_TWO);

        $state = $publication->publish($entry->fresh());

        $this->assertFalse($state->draftPending);
        $this->assertSame($state->headVersion, $state->publishedVersion, 'publish pins the working HEAD');
        $this->assertNull($state->compileError);
        // A publish straight after a draft pins THAT draft rather than minting a twin of it.
        $this->assertCount(2, $state->versions);

        $fresh = $entry->fresh();
        $this->assertStringContainsString('Two', (string) $this->artifacts()->read($fresh));
    }

    public function test_the_first_draft_baselines_the_already_live_body_so_it_stays_restorable(): void
    {
        // The case every entry authored before this path is in: a body, an artifact, and no history.
        $entry = $this->pageWithUnversionedBody(self::BODY_ONE);
        $this->assertSame(0, $this->versionRows($entry));

        $state = app(EntryPublication::class)->recordDraft($entry->fresh(), self::BODY_TWO);

        $this->assertCount(2, $state->versions, 'the live body was not recorded before the draft overwrote it');
        $baseline = $state->versions[1];
        $this->assertSame('baseline', $baseline->label);
        $this->assertTrue($baseline->isPublished, 'the baseline is what the reader is on');
        // And the reader is still reading it, at the address the pin now names.
        $this->assertStringContainsString('One', (string) $this->artifacts()->read($entry->fresh()));
    }

    public function test_a_baseline_that_fails_after_its_snapshot_rolls_the_snapshot_back_and_a_retry_pins(): void
    {
        // review-r1 R2 (seeded pages, 2026-10-16): baseline() snapshotted (committing a version and HEAD), THEN saved the
        // pin. A failure in between left a history-bearing, pin-less row, which every later baseline() treats as an
        // unpublished draft and skips, forever. The failure here lands on the pin save, AFTER the snapshot.
        $entry = $this->pageWithUnversionedBody(self::BODY_ONE);
        $failPin = true;
        BeamUxEntry::updating(function (BeamUxEntry $row) use (&$failPin) {
            if ($failPin && $row->isDirty('published_version')) {
                $failPin = false;

                throw new \RuntimeException('simulated failure saving the publication pin');
            }
        });

        try {
            app(EntryPublication::class)->baseline($entry->fresh());
            $this->fail('a failed pin save was swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulated failure saving the publication pin', $e->getMessage());
        }

        $this->assertSame(0, $this->versionRows($entry), 'the snapshot outlived the failed pin: the row now reads as a draft');
        $this->assertNull($entry->fresh()->published_version);

        // The retry is not a no-op: the row still has no history, so baseline() pins it.
        app(EntryPublication::class)->baseline($entry->fresh());

        $this->assertNotNull($entry->fresh()->published_version, 'a retry could not repair the row');
        $this->assertSame(1, $this->versionRows($entry));
    }

    /**
     * beam-docs-satellite#72 box 6: baseline() mirrored synchronously inside its transaction, and its author callers
     * (recordDraft, publish, writeImmediate) keep writing in an outer one. A refusal after baseline() rolled the pin
     * and the snapshot back but left the body on the mirror disk. The mirror now waits for the outermost commit.
     *
     * Mutation: mirroring inside the transaction again (pinAndCompile's `$mirror` back to true) fails the first test,
     * because the faked disk is not rolled back; the second shows the deferred mirror still lands on commit.
     */
    public function test_a_baseline_rolled_back_by_its_outer_transaction_leaves_no_mirror_file(): void
    {
        Storage::fake('mirror');
        config(['beam.ux.storage.mirror_disk' => 'mirror']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->app->forgetInstance(EntryPublication::class);
        $entry = $this->pageWithUnversionedBody(self::BODY_ONE);
        $this->assertSame([], Storage::disk('mirror')->allFiles(), 'the fixture mirrored before the test began');

        try {
            $entry->getConnection()->transaction(function () use ($entry) {
                app(EntryPublication::class)->baseline($entry->fresh(), mirror: true);
                $this->assertSame([], Storage::disk('mirror')->allFiles(), 'the baseline mirrored before the outer commit');

                throw new \RuntimeException('a later write in the same save refused');
            });
            $this->fail('the forced rollback was swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('a later write in the same save refused', $e->getMessage());
        }

        $this->assertNull($entry->fresh()->published_version, 'the pin outlived the rollback');
        $this->assertSame(0, $this->versionRows($entry), 'the baseline snapshot outlived the rollback');
        $this->assertSame([], Storage::disk('mirror')->allFiles(), 'a rolled-back baseline put its body on the mirror disk');
    }

    public function test_a_committed_baseline_still_mirrors_its_snapshot_after_the_commit(): void
    {
        Storage::fake('mirror');
        config(['beam.ux.storage.mirror_disk' => 'mirror']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->app->forgetInstance(EntryPublication::class);
        $entry = $this->pageWithUnversionedBody(self::BODY_ONE);

        $entry->getConnection()->transaction(function () use ($entry) {
            app(EntryPublication::class)->baseline($entry->fresh(), mirror: true);
            $this->assertSame([], Storage::disk('mirror')->allFiles(), 'the baseline mirrored before the outer commit');
        });

        $this->assertNotNull($entry->fresh()->published_version);
        $this->assertSame(1, $this->versionRows($entry));
        $this->assertCount(1, Storage::disk('mirror')->allFiles(), 'the committed baseline was never mirrored');
        $fresh = $entry->fresh();
        $payload = app(\Rushing\Versioning\Contracts\VersionStore::class)->version($fresh->particle, (string) $fresh->published_version)->snapshot['payload'];
        $this->assertSame(app(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class)->bytes($fresh, $payload),
            Storage::disk('mirror')->get(Storage::disk('mirror')->allFiles()[0]), 'the mirror wrote other bytes than the frozen snapshot');
    }

    public function test_a_central_entry_under_a_tenant_default_rolls_its_snapshot_back_with_a_failed_pin_and_a_retry_pins(): void
    {
        // review-r1 R3 (2026-10-16): the supported central-entry shape, where EntryPromoter keeps the entry and its
        // particle on `central` while the default connection is a tenant's. baseline()'s transaction is on the entry's
        // connection; the version store wrote the version on the DEFAULT one, outside it, so a failed pin kept the
        // version and the row read as a draft forever. Needs rushing/laravel-versioning with record-connection versions.
        config(['database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        $this->createTables('central');

        \Illuminate\Support\Facades\Gate::define('create', fn ($user = null) => true);
        // Built the way EntryPromoter builds one: the particle written with its own central connection, then the entry.
        $particle = app(\Splicewire\Beam\Write\ParticleWriter::class)->write(
            (new BeamParticle)->setConnection('central'),
            self::BODY_ONE,
        );
        $entry = BeamUxEntry::on('central')->create(['slug' => 'central-home', 'type' => UxType::Page->value, 'format' => 'tsx', 'realm' => 'site', 'particle_id' => $particle->id]);
        $this->assertSame('central', $entry->getConnectionName());
        $this->assertSame(1, \DB::connection('central')->table(Beam::table('particles'))->count(), 'the body left the entry connection');

        $failPin = true;
        BeamUxEntry::updating(function (BeamUxEntry $row) use (&$failPin) {
            if ($failPin && $row->isDirty('published_version')) {
                $failPin = false;

                throw new \RuntimeException('simulated failure saving the publication pin');
            }
        });

        try {
            app(EntryPublication::class)->baseline($entry);
            $this->fail('a failed pin save was swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulated failure saving the publication pin', $e->getMessage());
        }

        $this->assertSame(0, \DB::connection('central')->table(Beam::table('versions'))->count(), 'the snapshot outlived the failed pin on central');
        $this->assertSame(0, \DB::table(Beam::table('versions'))->count(), 'the snapshot outlived the failed pin on the tenant default');
        $this->assertNull($entry->fresh()->published_version);

        app(EntryPublication::class)->baseline($entry->fresh());

        $this->assertNotNull($entry->fresh()->published_version, 'a retry could not repair the central row');
        $this->assertSame(1, \DB::connection('central')->table(Beam::table('versions'))->count());
        $this->assertSame(0, \DB::table(Beam::table('versions'))->count());
    }

    public function test_restoring_rolls_forward_into_a_draft_and_the_reader_keeps_the_published_body(): void
    {
        // ADR-0225 decision 5: Restore applies the frozen snapshot to the working copy and mints a new version, and does
        // NOT publish. Rolling back the live page takes Restore and then Publish (review-r1, launch L3, 2026-10-16).
        $entry = $this->publishedPage(self::BODY_ONE);
        $publication = app(EntryPublication::class);
        $publication->recordDraft($entry->fresh(), self::BODY_TWO);
        $published = $publication->publish($entry->fresh());
        $this->assertStringContainsString('Two', (string) $this->artifacts()->read($entry->fresh()));

        $first = $published->versions[array_key_last($published->versions)];

        $state = $publication->restore($entry->fresh(), $first->readable);

        // FORWARD: the history grew, the restored version is still in it, and HEAD is the new row: a DRAFT.
        $this->assertCount(3, $state->versions);
        $this->assertSame("restore of {$first->readable}", $state->versions[0]->label);
        $this->assertTrue($state->versions[0]->isHead);
        $this->assertFalse($state->versions[0]->isPublished, 'a restore published the restored body');
        $this->assertTrue($state->draftPending);
        $this->assertSame($published->publishedVersion, $state->publishedVersion, 'a restore moved the publication pin');

        // The reader still gets the published body; the working copy is the restored one.
        $this->assertStringContainsString('Two', (string) $this->artifacts()->read($entry->fresh()));
        $this->assertStringNotContainsString('One', (string) $this->artifacts()->read($entry->fresh()));
        $this->assertSame(self::BODY_ONE, BeamParticle::find($entry->fresh()->particle_id)->payload);

        // Publish is what moves the reader.
        $publication->publish($entry->fresh());
        $this->assertStringContainsString('One', (string) $this->artifacts()->read($entry->fresh()));
        $this->assertStringNotContainsString('Two', (string) $this->artifacts()->read($entry->fresh()));
    }

    public function test_publishing_a_restored_empty_document_retires_the_artifact_rather_than_serving_an_empty_module(): void
    {
        // beam-ux d033815: a cleared document is no body, so the reader must read UNAUTHORED (no
        // artifact at any address) rather than be handed a module that exports nothing. Restoring an empty
        // version only drafts it (ADR-0225 decision 5); PUBLISHING that draft is what retires the artifact,
        // and it must land in the same place as publishing a cleared body directly.
        $entry = $this->publishedPage([]);
        $publication = app(EntryPublication::class);
        $cleared = $publication->publish($entry->fresh());
        $empty = $cleared->versions[array_key_last($cleared->versions)];

        $publication->recordDraft($entry->fresh(), self::BODY_ONE);
        $publication->publish($entry->fresh());
        $this->assertStringContainsString('One', (string) $this->artifacts()->read($entry->fresh()));

        $publication->restore($entry->fresh(), $empty->readable);

        // ADR-0225 decision 5: the restore is a draft, so the reader keeps the published body until Publish.
        $this->assertStringContainsString('One', (string) $this->artifacts()->read($entry->fresh()));

        $publication->publish($entry->fresh());

        $this->assertNull($this->artifacts()->read($entry->fresh()), 'an empty restore, published, left a module behind');
    }

    public function test_immediate_save_refuses_a_missing_particle_without_recursive_transactions(): void
    {
        $entry = BeamUxEntry::create(['slug' => 'orphan-immediate', 'type' => 'page', 'format' => 'tsx', 'realm' => 'site',
            'particle_id' => '00000000-0000-4000-8000-000000000001']);
        // Bound the faulty branch so this public regression cannot exhaust memory on the old code.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function ($event): void {
            if ($event->connection->transactionLevel() > 3) {
                throw new \RuntimeException('Recursive baseline transaction tripwire');
            }
        });
        try {
            EntryBodySaveOp::handle($entry, $this->saveRequest(self::BODY_TWO), actor: null);
            $this->fail('A missing particle must be refused.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('particle', $error->errors()['body'][0]);
            $this->assertSame('00000000-0000-4000-8000-000000000001', $entry->fresh()->particle_id);
            $this->assertSame(0, BeamParticle::count());
        }
    }

    public function test_immediate_first_save_retries_the_whole_reservation_after_a_deadlock(): void
    {
        $entry = BeamUxEntry::create(['slug' => 'retry-immediate', 'type' => 'page', 'format' => 'tsx', 'realm' => 'site']);
        $saves = 0;
        BeamUxEntry::saving(function (BeamUxEntry $saving) use (&$saves): void {
            if ($saving->slug === 'retry-immediate' && $saving->particle_id !== null && ++$saves === 1) {
                throw new \PDOException('deadlock detected during component reservation', 40001);
            }
        });
        EntryBodySaveOp::handle($entry, $this->saveRequest(self::BODY_TWO), actor: null);
        $this->assertGreaterThan(1, $saves);
        $state = app(EntryPublication::class)->state($entry->fresh());
        $this->assertCount(2, $state->versions);
        $this->assertFalse($state->draftPending);
        $this->assertStringContainsString('Two', (string) $this->artifacts()->read($entry->fresh()));
    }

    public function test_immediate_first_save_normalizes_an_exhausted_reservation_conflict(): void
    {
        $entry = BeamUxEntry::create(['slug' => 'conflict-immediate', 'type' => 'page', 'format' => 'tsx', 'realm' => 'site']);
        $attempts = 0;
        BeamUxEntry::saving(function (BeamUxEntry $saving) use (&$attempts): void {
            if ($saving->slug === 'conflict-immediate' && $saving->particle_id !== null) {
                $attempts++;
                throw new \PDOException('deadlock detected during component reservation', 40001);
            }
        });
        try {
            EntryBodySaveOp::handle($entry, $this->saveRequest(self::BODY_TWO), actor: null);
            $this->fail('An exhausted reservation conflict must refuse the save.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('Retry the save', $error->getMessage());
            $this->assertSame(2, $attempts);
            $this->assertNull($entry->fresh()->particle_id);
            $this->assertSame(0, BeamParticle::count());
        }
    }

    public function test_an_unbound_immediate_save_preserves_the_server_initial_body_for_restore(): void
    {
        $entry = BeamUxEntry::create(['slug' => 'immediate-first', 'type' => 'page', 'format' => 'tsx', 'realm' => 'site']);
        $publication = app(EntryPublication::class);
        $this->assertNull($entry->particle_id);
        $this->assertSame([], $publication->state($entry)->versions);

        EntryBodySaveOp::handle($entry, $this->saveRequest(self::BODY_TWO), actor: null);

        $state = $publication->state($entry->fresh());
        $this->assertCount(2, $state->versions, 'The server initial body must precede the first authored version.');
        $this->assertFalse($state->draftPending);
        $this->assertStringContainsString('Two', (string) $this->artifacts()->read($entry->fresh()));
        $baseline = $state->versions[1];
        $restored = $publication->restore($entry->fresh(), $baseline->id);
        $publication->publishVersion($entry->fresh(), $restored->headVersion);
        $this->assertStringContainsString('<div', (string) $this->artifacts()->read($entry->fresh()));
        $this->assertStringNotContainsString('Two', (string) $this->artifacts()->read($entry->fresh()));
        $this->assertEquals([[
            'kind' => 'block', 'name' => 'div', 'isComponent' => false, 'dynamic' => false,
            'props' => [], 'children' => [],
        ]], app(\Splicewire\Beam\Ux\Particle\EntryBodyEnvelope::class)->read($entry->fresh())->body);
    }

    public function test_an_immediate_save_still_publishes_and_now_records_the_history_it_never_had(): void
    {
        // The contract `g2-beam-author-entry` proves: a save through this op is live when it returns.
        $entry = $this->pageWithUnversionedBody(self::BODY_ONE);

        $payload = EntryBodySaveOp::handle($entry, $this->saveRequest(self::BODY_TWO), actor: null);

        $this->assertNull($payload['compileError']);
        $this->assertStringContainsString('Two', (string) $this->artifacts()->read($entry->fresh()));

        $state = app(EntryPublication::class)->state($entry->fresh());
        $this->assertFalse($state->draftPending, 'an immediate save left a draft pending');
        // Two: the body that was live before the save (baselined), and the one it wrote.
        $this->assertCount(2, $state->versions);
        $this->assertTrue($state->versions[0]->isPublished);
    }

    public function test_an_immediate_save_mirrors_the_final_body_once(): void
    {
        Storage::fake('mirror');
        config(['beam.ux.storage.mirror_disk' => 'mirror']);
        $mirror = new class(Storage::disk('mirror')) extends \Splicewire\Beam\Ux\Storage\PlacedDiskMirror
        {
            public int $calls = 0;

            public function mirror(BeamUxEntry $entry, string $path, array $body): bool
            {
                $this->calls++;

                return parent::mirror($entry, $path, $body);
            }
        };
        $this->app->instance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class, $mirror);
        $this->app->forgetInstance(EntryPublication::class);
        $entry = $this->pageWithUnversionedBody(self::BODY_ONE);

        EntryBodySaveOp::handle($entry, $this->saveRequest(self::BODY_TWO), actor: null);

        $this->assertSame(1, $mirror->calls);
        $this->assertSame(self::BODY_TWO, app(EntryPublication::class)->publishedBodyOf($entry->fresh()));
    }

    public function test_a_first_immediate_save_that_fails_compiling_keeps_the_pinned_baseline_in_the_mirror(): void
    {
        Storage::fake('mirror');
        config(['beam.ux.storage.mirror_disk' => 'mirror']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $entry = $this->pageWithUnversionedBody(self::BODY_ONE);
        PublicationFakeCompiler::$compileCalls = 0;
        PublicationFakeCompiler::$failOnCall = 2; // baseline compiles; final authored publish refuses.

        try {
            EntryBodySaveOp::handle($entry, $this->saveRequest(self::BODY_TWO), actor: null);
            $this->fail('the final authored compile must fail');
        } catch (CompilationFailed) {
            $publication = app(EntryPublication::class);
            $this->assertSame(self::BODY_ONE, $publication->publishedBodyOf($entry->fresh()), 'the baseline remains pinned');
            $files = Storage::disk('mirror')->allFiles();
            $this->assertCount(1, $files, 'the baseline pin must have a mirror after the final publish fails');
            $this->assertSame($entry->fresh()->codec()->decode(self::BODY_ONE), Storage::disk('mirror')->get($files[0]));
        } finally {
            PublicationFakeCompiler::$compileCalls = 0;
            PublicationFakeCompiler::$failOnCall = null;
        }
    }

    public function test_a_ref_that_names_no_version_of_this_entry_is_a_422_on_ref(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);

        try {
            app(EntryPublication::class)->restore($entry->fresh(), 'v99');
            $this->fail('an unknown ref restored something');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ref', $e->errors());
        }

        // And nothing moved: the reader is where they were.
        $this->assertStringContainsString('One', (string) $this->artifacts()->read($entry->fresh()));
    }

    public function test_a_draft_refuses_a_canvas_document_on_a_format_that_cannot_carry_one(): void
    {
        // The mdx defect (G2-BEAM-AUTHOR-ENTRY, 2026-09-11) reached through the draft door would land
        // the damage at draft time and surface it at publish time, which is strictly worse.
        $entry = BeamUxEntry::create(['slug' => 'docs', 'type' => UxType::Page->value, 'format' => 'mdx']);

        try {
            app(EntryPublication::class)->recordDraft($entry, self::BODY_ONE);
            $this->fail('a canvas document was drafted onto an mdx entry');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('body', $e->errors());
            $this->assertStringContainsString('mdx', $e->errors()['body'][0]);
        }

        $this->assertNull($entry->fresh()->particle_id, 'the refused draft still bound a particle');
    }

    public function test_publish_reuses_the_saved_artifact_without_invoking_a_now_failing_compiler(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        app(EntryPublication::class)->recordDraft($entry->fresh(), self::BODY_TWO);

        PublicationFakeCompiler::$fails = true;

        try {
            $state = app(EntryPublication::class)->publish($entry->fresh());
        } finally {
            PublicationFakeCompiler::$fails = false;
        }

        $this->assertNull($state->compileError);
        $this->assertFalse($state->draftPending);
        $this->assertStringContainsString('Two', (string) $this->artifacts()->read($entry->fresh()));
    }

    public function test_the_artifact_address_follows_the_publication_pin_and_not_the_working_head(): void
    {
        // The mechanism the reader-visible cases above all rest on, asserted directly: the address is
        // the PUBLISHED version, so a moving HEAD cannot move it.
        $entry = $this->publishedPage(self::BODY_ONE);
        $pinned = $this->artifacts()->path($entry->fresh());

        app(EntryPublication::class)->recordDraft($entry->fresh(), self::BODY_TWO);

        $fresh = $entry->fresh();
        $this->assertNotNull($fresh->getAttribute('published_version'));
        $this->assertNotSame(
            (string) $fresh->getAttribute('published_version'),
            (string) $fresh->particle->getAttribute('head_version'),
            'HEAD did not move away from the pin, so this case proves nothing',
        );
        $this->assertSame($pinned, $this->artifacts()->path($fresh));
    }

    public function test_an_entry_with_no_pin_addresses_exactly_as_it_did_before_the_pin_existed(): void
    {
        // The degrade path: a host that has not migrated the column, or an entry never taken through
        // this door, must key on the particle write as it always did.
        $entry = $this->pageWithUnversionedBody(self::BODY_ONE);

        $this->assertNull($entry->fresh()->getAttribute('published_version'));

        // Generation 5 recompiles fenced code with dual-theme Shiki tokens (owner-review B14).
        $expected = substr(hash('xxh128', '5:'.$entry->fresh()->particle->getAttribute('updated_at')->format('U.u')), 0, 16);
        $this->assertSame($expected, $this->artifacts()->version($entry->fresh()));
    }

    public function test_every_operation_declares_its_shape_slots_and_the_one_entitlement_plane(): void
    {
        $expected = [
            EntryDraftSaveOp::class => ['save-draft', OperationKind::Write],
            EntryPublishOp::class => ['publish', OperationKind::Write],
            EntryVersionsShowOp::class => ['versions', OperationKind::Read],
            EntryVersionRestoreOp::class => ['restore', OperationKind::Write],
        ];

        foreach ($expected as $class => [$name, $kind]) {
            $op = (new ReflectionClass($class))->getAttributes(ParticleOp::class)[0]->newInstance();

            $this->assertSame('beam-ux-entry', $op->resource, $class);
            $this->assertSame($name, $op->name, $class);
            $this->assertSame($kind, $op->kind, $class);
            // One plane for the whole family, subject-free (particle-operation-surface ticket 08): an
            // author who can publish but not list, or draft but not publish, has half an editor.
            $this->assertSame('ux.author', $op->ability, $class);
            $this->assertFalse($op->abilityModel, $class);
            $this->assertSame(EntryPublicationData::class, $op->output, $class);
        }
    }

    public function test_files_panel_reconcile_operations_are_author_only_particle_writes(): void
    {
        $expected = [
            \Splicewire\Beam\Ux\Particle\FileRemirrorOp::class => ['remirror-file', \Splicewire\Beam\Ux\Data\FileReconcileInputData::class, \Splicewire\Beam\Ux\Data\FileReconcileResultData::class],
            \Splicewire\Beam\Ux\Particle\FileTakeAllDraftsOp::class => ['take-all-drafts', \Splicewire\Beam\Ux\Data\FileBatchReconcileInputData::class, \Splicewire\Beam\Ux\Data\FileBatchReconcileResultData::class],
        ];
        foreach ($expected as $class => [$name, $input, $output]) {
            $op = (new ReflectionClass($class))->getAttributes(ParticleOp::class)[0]->newInstance();
            $this->assertSame('beam-ux-release-files', $op->resource);
            $this->assertSame($name, $op->name);
            $this->assertSame(OperationKind::Write, $op->kind);
            $this->assertSame('ux.author', $op->ability);
            $this->assertFalse($op->abilityModel);
            $this->assertSame($input, $op->input);
            $this->assertSame($output, $op->output);
        }
    }

    public function test_the_versions_read_projects_the_same_state_the_writes_return(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        app(EntryPublication::class)->recordDraft($entry->fresh(), self::BODY_TWO, 'wip');

        $state = EntryVersionsShowOp::handle($entry->fresh(), new Request, actor: null);

        $this->assertInstanceOf(EntryPublicationData::class, $state);
        $this->assertTrue($state->draftPending);
        $this->assertSame('wip', $state->versions[0]->label);
        $this->assertSame((string) $entry->getKey(), $state->id);
    }

    // ── particle-editor G3: EntryVersionShowOp, one version WITH its snapshot, over HTTP ──────────────────────────

    /** Mount the shipped declaration the way a host does, and answer the entitlement plane as told. */
    private function mountVersionShowOp(bool $entitled): void
    {
        $this->app->make(\Splicewire\Beam\Particle\Attributes\AttributedParticleDiscovery::class)->registerClass(EntryVersionShowOp::class);
        \Splicewire\Beam\Facades\Particle::ops('beam-ux-entry', 'beam-ux-entry', 'version');
        // Opposed on purpose (as EntryWorkflowOpAbilityTest): only the ENTITLEMENT plane may decide.
        \Illuminate\Support\Facades\Gate::define('entitlement:ux.author', fn ($user = null) => $entitled);
        \Illuminate\Support\Facades\Gate::define('ux.author', fn ($user = null) => ! $entitled);
        $this->actingAs((new ReleaseRequestAuthorFixture)->forceFill(['id' => 'author']));
    }

    public function test_the_version_read_returns_one_versions_snapshot_to_an_author_by_slug_and_by_uuid(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $draft = app(EntryPublication::class)->recordDraft($entry->fresh(), self::BODY_TWO, 'wip');
        $this->mountVersionShowOp(entitled: true);
        $published = collect($draft->versions)->firstWhere('isPublished', true);
        $this->assertNotNull($published, 'the fixture has no published version, so this case proves nothing');

        $bySlug = $this->getJson("/beam-ux-entry/{$entry->getKey()}/version?ref={$published->readable}")->assertOk();
        $this->assertSame($published->id, $bySlug->json('data.id'));
        $this->assertTrue($bySlug->json('data.isPublished'));
        $this->assertFalse($bySlug->json('data.isHead'));
        $this->assertSame(self::BODY_ONE, $bySlug->json('data.snapshot.payload'));

        $head = $this->getJson("/beam-ux-entry/{$entry->getKey()}/version?ref={$draft->headVersion}")->assertOk();
        $this->assertSame('wip', $head->json('data.label'));
        $this->assertTrue($head->json('data.isHead'));
        $this->assertSame(self::BODY_TWO, $head->json('data.snapshot.payload'));

        $byId = $this->getJson("/beam-ux-entry/{$entry->getKey()}/version?ref={$published->id}")->assertOk();
        $this->assertSame($bySlug->json('data'), $byId->json('data'));
    }

    public function test_the_version_read_refuses_an_actor_without_the_author_entitlement(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $this->mountVersionShowOp(entitled: false);

        $this->getJson("/beam-ux-entry/{$entry->getKey()}/version?ref=v1")->assertForbidden();
    }

    public function test_the_version_read_answers_422_on_ref_for_a_version_that_is_not_this_entrys(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $other = $this->publishedPage(self::BODY_TWO);
        $foreign = app(EntryPublication::class)->state($other->fresh())->headVersion;
        $this->mountVersionShowOp(entitled: true);

        foreach (['v99', (string) $foreign] as $ref) {
            $this->getJson("/beam-ux-entry/{$entry->getKey()}/version?ref={$ref}")
                ->assertStatus(422)
                ->assertJsonValidationErrors(['ref']);
        }
        // A missing ref is the declared input's own refusal, on the same field.
        $this->getJson("/beam-ux-entry/{$entry->getKey()}/version")->assertStatus(422)->assertJsonValidationErrors(['ref']);
    }

    public function test_the_version_read_declares_its_slots_on_the_one_entitlement_plane_and_leaves_the_list_alone(): void
    {
        $op = (new ReflectionClass(EntryVersionShowOp::class))->getAttributes(ParticleOp::class)[0]->newInstance();

        $this->assertSame('beam-ux-entry', $op->resource);
        $this->assertSame('version', $op->name);
        $this->assertSame(OperationKind::Read, $op->kind);
        $this->assertSame('ux.author', $op->ability);
        $this->assertFalse($op->abilityModel);
        $this->assertSame(\Splicewire\Beam\Routing\HttpMethod::Get, $op->method);
        $this->assertSame(\Splicewire\Beam\Ux\Data\EntryVersionShowInputData::class, $op->input);
        $this->assertSame(\Splicewire\Beam\Ux\Data\EntryVersionSnapshotData::class, $op->output);
        // The list row stays snapshot-free: the read is a sibling, not a widening.
        $rowFields = array_map(
            fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            (new ReflectionClass(\Splicewire\Beam\Ux\Data\EntryVersionData::class))->getConstructor()->getParameters(),
        );
        $this->assertNotContains('snapshot', $rowFields);
    }

    public function test_an_empty_version_snapshot_goes_on_the_wire_as_an_object(): void
    {
        $empty = new \Splicewire\Beam\Ux\Data\EntryVersionSnapshotData(id: 'version-1', version: 1, readable: 'v1', snapshot: []);
        $this->assertStringContainsString('"snapshot":{}', json_encode($empty, JSON_THROW_ON_ERROR));

        $full = new \Splicewire\Beam\Ux\Data\EntryVersionSnapshotData(id: 'version-2', version: 2, readable: 'v2', snapshot: ['payload' => self::BODY_ONE]);
        $this->assertSame(self::BODY_ONE, json_decode(json_encode($full, JSON_THROW_ON_ERROR), true)['snapshot']['payload']);
    }

    public function test_the_publish_and_draft_operations_round_trip_through_their_declared_inputs(): void
    {
        [, $author] = $this->releaseFixture();
        config(['beam.ux.releases.review_required' => false]);
        $entry = $this->publishedPage(self::BODY_ONE);

        $drafted = EntryDraftSaveOp::handle(
            $entry->fresh(),
            Request::create('/x', 'POST', ['body' => self::BODY_TWO, 'baseVersion' => app(EntryPublication::class)->state($entry->fresh())->headVersion, 'label' => 'from the op']),
            actor: null,
        );
        $this->assertInstanceOf(EntryPublicationData::class, $drafted);
        $this->assertTrue($drafted->draftPending);
        $this->assertSame('from the op', $drafted->versions[0]->label);

        $published = EntryPublishOp::handle($entry->fresh(), Request::create('/x', 'POST', ['ref' => $drafted->headVersion]), actor: $author);
        $this->assertFalse($published->draftPending);

        $restored = EntryVersionRestoreOp::handle(
            $entry->fresh(),
            Request::create('/x', 'POST', ['ref' => $published->versions[array_key_last($published->versions)]->readable]),
            actor: null,
        );
        // ADR-0225 decision 5: a draft; the reader keeps the published body (Two).
        $this->assertTrue($restored->draftPending);
        $this->assertStringContainsString('Two', (string) $this->artifacts()->read($entry->fresh()));
    }

    public function test_a_host_without_the_version_store_refuses_to_publish_and_names_the_fix(): void
    {
        // ADR-0225 decision 2: the pin is required wherever the editor is mounted. The pin-less branch
        // that used to mirror and compile at the unpinned address is gone; a save-body or publish on a
        // host missing the store refuses, naming both missing halves and the command that fixes it.
        $entry = $this->pageWithUnversionedBody(self::BODY_ONE);
        $artifactBefore = $this->artifacts()->read($entry->fresh());
        Schema::drop(Beam::table('versions'));

        try {
            EntryBodySaveOp::handle($entry->fresh(), $this->saveRequest(self::BODY_TWO), actor: null);
            $this->fail('save-body published pin-less on a host without the version store');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/beam-ux-migrations/', $e->getMessage());
            $this->assertMatchesRegularExpression('/beam_versions|versions\] table/', $e->getMessage());
        }
        // Refused BEFORE the write: the working copy is still the body that was live.
        $this->assertSame(self::BODY_ONE, $entry->fresh()->particle->getAttribute('payload'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/vendor:publish/');
        try {
            app(EntryPublication::class)->publish($entry->fresh());
        } finally {
            // Nothing moved: the reader keeps exactly the artifact it had.
            $this->assertSame($artifactBefore, $this->artifacts()->read($entry->fresh()));
            $this->assertNull($entry->fresh()->getAttribute('published_version'));
        }
    }

    private function artifacts(): EntryArtifactStore
    {
        return app(EntryArtifactStore::class);
    }

    /** An entry with a body and an artifact, already taken through the publish path once. */
    private function publishedPage(array $body): BeamUxEntry
    {
        $entry = $this->pageWithUnversionedBody($body);

        app(EntryPublication::class)->publish($entry->fresh());

        return $entry->fresh();
    }

    private function bindSplitTenancy(string $central = 'central_db'): void
    {
        // The entry stays on the default (testing) connection, which is not this central connection, so
        // it is tenant-resident while its DB ops still work.
        $this->app->instance(TenancyContext::class, new class($central) implements TenancyContext
        {
            public function __construct(private string $central) {}

            public function isMultiTenant(): bool
            {
                return true;
            }

            public function isActive(): bool
            {
                return true;
            }

            public function currentTenant(): ?object
            {
                return null;
            }

            public function currentTenantId(): int|string|null
            {
                return 1;
            }

            public function centralConnection(): ?string
            {
                return $this->central;
            }
        });
    }

    /**
     * review-r1, EP-07a boundary-fix re-review (2026-10-17): Publish guards the working copy, which it must read
     * on the ENTRY's connection. Read on the default one, a tenant entry on its own connection showed the guard
     * nothing (`[]`), passed, and the real body was pinned and compiled unchecked.
     */
    public function test_publish_guards_the_working_copy_on_the_entrys_own_connection(): void
    {
        config(['database.connections.tenant_acme' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        $this->createTables('tenant_acme');
        $this->bindSplitTenancy();

        \Illuminate\Support\Facades\Gate::define('create', fn ($user = null) => true);
        // Code written straight to the particle, as history from before the save check, on the tenant's connection.
        $particle = app(\Splicewire\Beam\Write\ParticleWriter::class)->write(
            (new BeamParticle)->setConnection('tenant_acme'),
            [['kind' => 'opaque', 'reason' => 'map', 'source' => '{steal()}']],
        );
        $entry = BeamUxEntry::on('tenant_acme')->create(['slug' => 'tenant-home', 'type' => UxType::Page->value, 'format' => 'tsx', 'realm' => 'site', 'particle_id' => $particle->id]);
        $this->assertSame(0, \DB::table(Beam::table('particles'))->count(), 'the default connection must hold no body, or the probe proves nothing');

        try {
            app(EntryPublication::class)->publish($entry->fresh());
            $this->fail('publish pinned a tenant body it never checked');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('opaque', implode("\n", $e->errors()['body']));
        }

        $this->assertNull($entry->fresh()->published_version);
        $this->assertSame(0, \DB::connection('tenant_acme')->table(Beam::table('versions'))->count(), 'a refused publish recorded a version');
    }

    /**
     * review-r1 R2 (2026-10-17): publish() baselined first, and on an entry with no history baseline() pins,
     * mirrors and compiles the working copy itself, so code was published before the guard refused it. The
     * guard now runs before any write: a refused first publish leaves history, pin, artifact and mirror as they were.
     */
    public function test_a_refused_first_publish_writes_nothing(): void
    {
        Storage::fake('mirror');
        config(['beam.ux.storage.mirror_disk' => 'mirror']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->app->forgetInstance(EntryPublication::class);

        // History-less, as a body written before the save check existed; then the entry is tenant-resident.
        $entry = BeamUxEntry::create(['slug' => 'legacy', 'type' => UxType::Page->value, 'format' => 'tsx', 'realm' => 'site']);
        \Illuminate\Support\Facades\Gate::define('create', fn ($user = null) => true);
        $particle = app(\Splicewire\Beam\Write\ParticleWriter::class)->write(new BeamParticle, [['kind' => 'opaque', 'reason' => 'map', 'source' => '{steal()}']]);
        $entry->forceFill(['particle_id' => $particle->id])->save();
        $this->bindSplitTenancy();
        $artifactsBefore = Storage::disk('artifacts')->allFiles();

        try {
            app(EntryPublication::class)->publish($entry->fresh());
            $this->fail('a code-bearing first publish was not refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('opaque', implode("\n", $e->errors()['body']));
        }

        $this->assertNull($entry->fresh()->published_version, 'the pin moved');
        $this->assertSame(0, \DB::table(Beam::table('versions'))->count(), 'history was written');
        $this->assertSame($artifactsBefore, Storage::disk('artifacts')->allFiles(), 'an artifact was compiled');
        $this->assertSame([], Storage::disk('mirror')->allFiles(), 'the body was mirrored');
    }

    /** The legality half of the same order: an illegal history-less body is checked against nothing published, not itself. */
    public function test_a_first_publish_of_an_illegal_body_is_refused(): void
    {
        Storage::fake('mirror');
        config(['beam.ux.storage.mirror_disk' => 'mirror']);
        $this->app->forgetInstance(\Splicewire\Beam\Ux\Storage\PlacedDiskMirror::class);
        $this->app->forgetInstance(EntryPublication::class);

        $entry = BeamUxEntry::create(['slug' => 'legacy', 'type' => UxType::Page->value, 'format' => 'tsx', 'realm' => 'site']);
        \Illuminate\Support\Facades\Gate::define('create', fn ($user = null) => true);
        $particle = app(\Splicewire\Beam\Write\ParticleWriter::class)->write(new BeamParticle, [['kind' => 'block', 'id' => 'mq', 'name' => 'marquee', 'isComponent' => false, 'dynamic' => false, 'props' => [], 'children' => []]]);
        $entry->forceFill(['particle_id' => $particle->id])->save();
        $this->bindSplitTenancy();
        $artifactsBefore = Storage::disk('artifacts')->allFiles();

        try {
            app(EntryPublication::class)->publish($entry->fresh());
            $this->fail('an illegal first publish passed because it was compared with its own baseline');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('marquee', implode("\n", $e->errors()['body']));
        }

        $this->assertNull($entry->fresh()->published_version, 'the pin moved');
        $this->assertSame(0, \DB::table(Beam::table('versions'))->count(), 'history was written');
        $this->assertSame($artifactsBefore, Storage::disk('artifacts')->allFiles(), 'an artifact was compiled');
        $this->assertSame([], Storage::disk('mirror')->allFiles(), 'the body was mirrored');
    }

    public function test_a_tenant_save_draft_with_an_opaque_node_is_refused_at_the_choke(): void
    {
        // HIGH-1: save-draft -> recordDraft -> write(), the choke. A tenant entry refuses an opaque node
        // (code) even though EntryDraftSaveOp itself calls no guard.
        $entry = $this->publishedPage(self::BODY_ONE);
        $this->bindSplitTenancy();

        $this->expectException(ValidationException::class);
        app(EntryPublication::class)->recordDraft($entry->fresh(), [['kind' => 'opaque', 'reason' => 'map', 'source' => '{steal()}']], 'draft');
    }

    public function test_a_tenant_save_draft_with_an_expression_prop_is_refused_at_the_choke(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $this->bindSplitTenancy();

        $this->expectException(ValidationException::class);
        app(EntryPublication::class)->recordDraft($entry->fresh(), [[
            'kind' => 'block', 'name' => 'h2', 'isComponent' => false, 'dynamic' => false,
            'props' => [['name' => 'x', 'kind' => 'expression', 'value' => 'user.isAdmin']], 'children' => [],
        ]], 'draft');
    }

    public function test_a_restore_of_a_code_bearing_version_on_a_tenant_entry_is_refused(): void
    {
        // A code-bearing version recorded while central, then the entry is tenant-owned: restore refuses
        // it BEFORE applying (ADR-0227 d1), so a tenant cannot republish old code via restore + publish.
        $entry = $this->publishedPage(self::BODY_ONE);
        $state = app(EntryPublication::class)->recordDraft($entry->fresh(), [['kind' => 'opaque', 'reason' => 'map', 'source' => '{code()}']], 'code draft');
        $codeRef = $state->versions[0]->readable;

        $this->bindSplitTenancy();

        $this->expectException(ValidationException::class);
        app(EntryPublication::class)->restore($entry->fresh(), $codeRef);
    }

    public function test_named_publish_republishes_a_legacy_page_against_the_published_body(): void
    {
        $entry = $this->legacyPublishedPage();
        $publication = app(EntryPublication::class);
        $pin = $publication->state($entry)->publishedVersion;
        $draft = $publication->recordDraft($entry->fresh(), self::BODY_TWO);
        $this->bindSplitTenancy();

        $result = $publication->publishVersion($entry->fresh(), $pin);

        $this->assertSame($pin, $result->publishedVersion);
        $this->assertSame($draft->headVersion, $result->headVersion);
        $this->assertSame(self::BODY_TWO, $entry->fresh()->particle->payload);
    }

    public function test_restore_stores_illegal_legacy_nodes_but_named_publish_refuses_them(): void
    {
        $entry = $this->legacyPublishedPage();
        $publication = app(EntryPublication::class);
        $legacy = $publication->state($entry)->publishedVersion;
        $legacyBody = $entry->fresh()->particle->payload;
        $publication->recordDraft($entry->fresh(), self::BODY_TWO);
        $current = $publication->publish($entry->fresh());
        $this->bindSplitTenancy();

        $restored = $publication->restore($entry->fresh(), $legacy);

        $this->assertSame($legacyBody, $entry->fresh()->particle->payload);
        $this->assertSame($current->publishedVersion, $restored->publishedVersion);
        $this->assertNotEmpty($restored->diagnostics);
        $before = $entry->fresh()->getAttributes();
        try {
            $publication->publishVersion($entry->fresh(), $restored->headVersion);
            $this->fail('Restored illegal draft bypassed publication admission.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('marquee', implode('\n', $exception->errors()['body']));
        }
        $this->assertSame($before, $entry->fresh()->getAttributes());
    }

    public function test_programmatic_publish_cannot_pin_a_restored_illegal_working_head(): void
    {
        $entry = $this->legacyPublishedPage();
        $publication = app(EntryPublication::class);
        $legacy = $publication->state($entry)->publishedVersion;
        $publication->recordDraft($entry->fresh(), self::BODY_TWO);
        $publication->publish($entry->fresh());
        $this->bindSplitTenancy();
        $publication->restore($entry->fresh(), $legacy);
        $before = $entry->fresh()->getAttributes();

        try {
            $publication->publishAuthoredBody($entry->fresh());
            $this->fail('An illegal working head was compared to itself and published.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('marquee', implode('\n', $exception->errors()['body']));
        }
        $this->assertSame($before, $entry->fresh()->getAttributes());
    }

    private function legacyPublishedPage(): BeamUxEntry
    {
        $entry = BeamUxEntry::create(['slug' => 'legacy-published', 'type' => UxType::Page->value, 'format' => 'tsx', 'realm' => 'site']);
        \Illuminate\Support\Facades\Gate::define('create', fn ($user = null) => true);
        $particle = app(\Splicewire\Beam\Write\ParticleWriter::class)->write(new BeamParticle, [[
            'kind' => 'block', 'id' => 'legacy', 'name' => 'marquee', 'isComponent' => false,
            'dynamic' => false, 'props' => [], 'children' => [],
        ]]);
        $entry->forceFill(['particle_id' => $particle->id])->save();
        app(EntryPublication::class)->baseline($entry);

        return $entry->fresh();
    }

    public function test_publishing_a_historical_code_version_refuses_before_any_write(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $publication = app(EntryPublication::class);
        $state = $publication->recordDraft($entry->fresh(), [['kind' => 'opaque', 'reason' => 'map', 'source' => '{code()}']], 'old code');
        $before = $entry->fresh()->getAttributes();
        $this->bindSplitTenancy();

        try {
            $publication->publishVersion($entry->fresh(), $state->headVersion);
            $this->fail('A historical code version was published without admission.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }

        $this->assertSame($before, $entry->fresh()->getAttributes());
        $this->assertSame($state->publishedVersion, $publication->state($entry->fresh())->publishedVersion);
    }

    /** An entry with a written body and NO version history — every entry authored before this path. */
    private function pageWithUnversionedBody(array $body): BeamUxEntry
    {
        $entry = BeamUxEntry::create([
            'slug' => 'home-'.substr(bin2hex(random_bytes(4)), 0, 8),
            'type' => UxType::Page->value,
            'format' => 'tsx',
            'realm' => 'site',
        ]);

        app(EntryPublication::class)->write($entry, $body);

        // Compiled the way the console backfill would: at whatever address the unpinned entry has.
        app(CompileEntryBody::class)->forEntry($entry->refresh(), force: true);

        return $entry->fresh();
    }

    private function saveRequest(array $body): Request
    {
        return Request::create('/beam-ux-entries/x/save-body', 'POST', ['body' => $body]);
    }

    private function versionRows(BeamUxEntry $entry): int
    {
        return (int) \DB::table(Beam::table('versions'))
            ->where('versionable_id', (string) $entry->fresh()->particle_id)
            ->count();
    }

    private function createTables(?string $connection = null): void
    {
        Schema::connection($connection)->create('activity_log', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('log_name')->nullable()->index();
            $table->text('description');
            $table->nullableUuidMorphs('subject', 'subject');
            $table->string('event')->nullable();
            $table->string('causer_type')->nullable();
            $table->string('causer_id')->nullable();
            $table->json('attribute_changes')->nullable();
            $table->json('properties')->nullable();
            if (class_exists(\Spatie\Activitylog\LogBatch::class)) {
                $table->uuid('batch_uuid')->nullable();
            }
            $table->timestamps();
        });

        Schema::connection($connection)->create('beam_ux_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('particle_id')->nullable()->index();
            $table->string('slug')->index();
            $table->string('title')->nullable();
            $table->string('schema_ref')->nullable()->index();
            $table->string('facade_ref')->nullable();
            $table->string('type')->index();
            $table->string('format')->default('tsx')->index();
            $table->string('body_style')->nullable();
            $table->string('namespace')->nullable()->index();
            $table->string('placement_ref')->nullable();
            $table->string('driver_ref')->nullable();
            $table->string('residency_mode')->default('context-following')->index();
            $table->string('realm')->default('site')->index();
            $table->json('realms')->nullable();
            $table->uuid('parent_id')->nullable()->index();
            $table->string('segment')->nullable();
            $table->integer('nav_order')->nullable();
            foreach (['nav_group', 'layout', 'template', 'seo_description', 'seo_social_image', 'seo_page_type', 'seo_published_date'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamp('first_published_at')->nullable();
            $table->timestamp('last_published_at')->nullable();
            $table->string('workflow_marking')->nullable()->index();
            $table->string('workflow_version')->nullable();
            $table->uuid('published_version')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['namespace', 'slug']);
        });

        Schema::connection($connection)->create(Beam::table('particles'), function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('schema_ref')->nullable()->index();
            $table->string('schema_id')->nullable()->index();
            $table->string('migration_status')->nullable()->index();
            $table->string('head_version')->nullable();
            $table->json('payload')->nullable();
            $table->json('meta')->nullable();
            $table->string('source_tier')->default('local')->index();
            $table->timestamps();
        });

        Schema::connection($connection)->create(Beam::table('versions'), function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('versionable_type');
            $table->string('versionable_id');
            $table->unsignedInteger('version');
            $table->json('snapshot');
            $table->string('label')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            $table->unique(['versionable_type', 'versionable_id', 'version']);
        });
    }

    /** localization 23A (B10 U4): the real compileDraft emit keys the wrapper; the engine reason stays raw data. */
    public function test_23a_a_failed_draft_compile_returns_the_keyed_wrapper_with_the_raw_reason(): void
    {
        $entry = $this->publishedPage(self::BODY_ONE);
        $publication = app(EntryPublication::class);
        PublicationFakeCompiler::$fails = true;
        try {
            $english = $publication->recordDraft($entry->fresh(), self::BODY_TWO)->compileError;
            $format = $entry->format?->value ?? 'unknown';
            $this->assertSame("Compiling entry [{$entry->slug}] (format: {$format}) failed: the fake compiler was told to fail.", $english);

            config(['beam.localization.pseudo' => true]);
            $this->app->setLocale(\Splicewire\Beam\Localization\Locales::PSEUDO);
            $pseudo = $publication->recordDraft($entry->fresh(), self::BODY_ONE)->compileError;
            $this->assertTrue(\Splicewire\Beam\Localization\PseudoLocale::isMarked((string) $pseudo), (string) $pseudo);
            $this->assertStringContainsString('the fake compiler was told to fail.', (string) $pseudo, 'the engine reason is data, never translated');
        } finally {
            PublicationFakeCompiler::$fails = false;
        }
    }
}

/** A compiler with no toolchain — it echoes the source back as a module. */
class PublicationFakeCompiler implements EntryBodyCompiler
{
    public static bool $fails = false;

    public static int $compileCalls = 0;

    public static ?int $failOnCall = null;

    public function handles(BeamUxEntry $entry): bool
    {
        return in_array($entry->format?->value, ['mdx', 'tsx'], true);
    }

    public function compile(BeamUxEntry $entry, string $source): string
    {
        self::$compileCalls++;
        if (self::$fails || self::$compileCalls === self::$failOnCall) {
            throw CompilationFailed::for($entry, 'the fake compiler was told to fail.');
        }

        return '/* compiled */ export default () => '.json_encode($source);
    }
}

/** A host's BeamUxEntry policy that allows editing and denies publishing. */
class DenyPublishEntryPolicy
{
    public function update($user, BeamUxEntry $entry): bool
    {
        return true;
    }

    public function publish($user, BeamUxEntry $entry): bool
    {
        return false;
    }
}

/** A host's BeamUxEntry policy that declares only `update`, and denies it. */
class DenyUpdateEntryPolicy
{
    public function update($user, BeamUxEntry $entry): bool
    {
        return false;
    }
}

/** A host's BeamUxEntry policy that allows publishing and denies editing. */
class AllowPublishDenyUpdateEntryPolicy
{
    public function update($user, BeamUxEntry $entry): bool
    {
        return false;
    }

    public function publish($user, BeamUxEntry $entry): bool
    {
        return true;
    }
}

/** A host's BeamUxEntry policy whose `update` a test can flip; `publish` is always allowed. */
class ToggleUpdateEntryPolicy
{
    public static bool $update = true;

    public function update($user, BeamUxEntry $entry): bool
    {
        return self::$update;
    }

    public function publish($user, BeamUxEntry $entry): bool
    {
        return true;
    }
}
