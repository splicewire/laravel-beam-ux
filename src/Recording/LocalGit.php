<?php

namespace Splicewire\Beam\Ux\Recording;

use Symfony\Component\Process\Process;

/** Native hooks on an isolated HEAD/index; only a verified candidate may advance the captured ref. */
class LocalGit
{
    public readonly string $root;

    public readonly string $directory;

    public readonly string $common;

    public readonly string $branch;

    public function __construct(string $path)
    {
        $this->root = $this->run($path, ['rev-parse', '--show-toplevel']);
        $this->directory = $this->run($this->root, ['rev-parse', '--absolute-git-dir']);
        $this->common = $this->run($this->root, ['rev-parse', '--path-format=absolute', '--git-common-dir']);
        $this->branch = $this->run($this->root, ['symbolic-ref', '-q', 'HEAD']);
        $this->assertSupported();
    }

    public function head(): string
    {
        return $this->run($this->root, ['rev-parse', '--verify', 'HEAD']);
    }

    public function assertSupported(): void
    {
        if ($this->run($this->root, ['rev-parse', '--is-bare-repository']) !== 'false'
            || $this->run($this->root, ['symbolic-ref', '-q', 'HEAD']) !== $this->branch) {
            throw new RecordingFailure('repository-state', RecordingError::RepositoryStateRecordingNeedsOriginalAttachedLocalBranch);
        }
        $this->head();
        foreach (['MERGE_HEAD', 'CHERRY_PICK_HEAD', 'REVERT_HEAD', 'BISECT_LOG', 'rebase-merge', 'rebase-apply', 'index.lock', 'HEAD.lock', 'config.worktree'] as $marker) {
            if (file_exists($this->directory.'/'.$marker)) {
                throw new RecordingFailure('repository-state', RecordingError::RepositoryStateFinishCurrentGitOperationBeforeRecording);
            }
        }
        foreach (['extensions.worktreeConfig', 'core.splitIndex', 'core.sparseCheckout'] as $key) {
            $value = $this->optional(['config', '--bool', $key]);
            if ($value !== '' && $value !== 'false') {
                throw new RecordingFailure('unsupported-config', RecordingError::UnsupportedConfigGitWorktreeConfigurationNotSupportedFor);
            }
        }
        if (glob($this->directory.'/sharedindex.*') !== []) {
            throw new RecordingFailure('unsupported-index', RecordingError::UnsupportedIndexSplitIndexesNotSupportedForRecording);
        }
    }

    /** @return resource */
    public function lock()
    {
        $handle = fopen($this->common.'/beam-ux-recording.lock', 'c');
        if ($handle === false || ! flock($handle, LOCK_EX)) {
            throw new RecordingFailure('lock', RecordingError::LockLocalRecordingLockUnavailable);
        }

        return $handle;
    }

    /** Validate a frozen repository-relative regular-file destination, including new-file ancestors. */
    public function path(string $path): string
    {
        $parts = explode('/', $path);
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\')
            || preg_match('/^[a-zA-Z]:/', $path) || str_starts_with($path, '/')) {
            throw new RecordingFailure('path', RecordingError::PathReleaseMirrorPathNotContainedRegular);
        }
        $cursor = $this->root;
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..' || strtolower($part) === '.git') {
                throw new RecordingFailure('path', RecordingError::PathReleaseMirrorPathNotContainedRegular);
            }
            if (is_dir($cursor)) {
                $names = scandir($cursor);
                if ($names === false) {
                    throw new RecordingFailure('path', RecordingError::PathMirrorPathSpellingCannotVerified);
                }
                $this->assertCasePaths([$part], $names);
            }
            $cursor .= '/'.$part;
            if (is_dir($cursor) && file_exists($cursor.'/.git')) {
                throw new RecordingFailure('path', RecordingError::PathNestedGitWorktreesCannotRecordedAs);
            }
            if (is_link($cursor) || (file_exists($cursor) && ! is_dir($cursor) && $cursor !== $this->root.'/'.$path)) {
                throw new RecordingFailure('path', RecordingError::PathSymlinkOrNonDirectoryMirrorAncestors);
            }
        }
        if (file_exists($cursor) && ! is_file($cursor)) {
            throw new RecordingFailure('path', RecordingError::PathOnlyRegularMirrorFilesCanRecorded);
        }
        $this->assertCasePaths([$path], $this->treePaths($this->head()));
        $this->assertCasePaths([$path], explode("\0", $this->run($this->root, ['ls-files', '-z'], [], null, false)));
        // A parent tracked as a gitlink would otherwise accept a file inside another repository.
        $tracked = $this->run($this->root, ['ls-files', '--stage']);
        foreach (explode("\n", $tracked) as $row) {
            if (str_starts_with($row, '160000 ') && str_contains($row, "\t")) {
                $submodule = explode("\t", $row, 2)[1];
                if ($path === $submodule || str_starts_with($path, $submodule.'/')) {
                    throw new RecordingFailure('path', RecordingError::PathSubmoduleMirrorsCannotRecorded);
                }
            }
        }
        // A path Git ignores is never recorded: staging is plumbing (update-index --add), which bypasses ignore rules,
        // and a host suite's faked mirror disk lives under Laravel's ignored storage/framework/testing/ inside the
        // checkout under test, so recording it would commit test output into that history (launch ticket 27).
        // check-ignore refuses the `literal` pathspec magic outright, and it parses its input (argv or --stdin alike) as
        // pathspecs, so a path beginning with `:` is magic (`:(top)dir/x` answers for `dir/x`). Magic is read only at a
        // pathspec's very start, so `./` makes it plain; measured for `:(top)`, `:!`, `:^`, `:/`, `:(exclude)` and `:x`.
        $ignored = $this->process($this->root, ['check-ignore', '-q', '--', './'.$path], literal: false);
        $exit = $ignored->run();
        if ($exit === 0) {
            throw new RecordingFailure('mirror-ignored', RecordingError::MirrorIgnoredGitIgnoresMirrorPathSoNot);
        }
        if ($exit !== 1) {
            throw new RecordingFailure('repository-state', RecordingError::RepositoryStateGitIgnoreRulesCannotVerified);
        }

        return $cursor;
    }

    public function relative(string $absolute): string
    {
        if (! str_starts_with($absolute, $this->root.'/')) {
            throw new RecordingFailure('path', RecordingError::PathAllReleaseMirrorsMustBelongOne);
        }
        $relative = substr($absolute, strlen($this->root) + 1);
        $this->path($relative);

        return $relative;
    }

    /** Prepare index from a fixed parent and exact bytes, never from a developer's staging area. */
    public function tree(string $work, string $base, array $manifest): string
    {
        $paths = array_column($manifest, 'path');
        foreach ($paths as $path) {
            $this->path($path);
        }
        $this->assertCasePaths($paths, $this->treePaths($base));
        $env = $this->environment($work, $base);
        $this->run($this->root, ['read-tree', $base], $env);
        foreach ($manifest as $file) {
            if (($file['action'] ?? null) === 'delete') {
                $this->run($this->root, ['update-index', '--force-remove', '--', $file['path']], $env);

                continue;
            }
            $bytes = base64_decode($file['bytes'], true);
            if ($bytes === false || hash('sha256', $bytes) !== $file['sha256']) {
                throw new RecordingFailure('manifest', RecordingError::ManifestFrozenRecordingManifestInvalid);
            }
            $blob = $this->run($this->root, ['hash-object', '-w', '--stdin'], $env, $bytes);
            $this->run($this->root, ['update-index', '--add', '--cacheinfo', $file['mode'].','.$blob.','.$file['path']], $env);
        }

        return $this->run($this->root, ['write-tree'], $env);
    }

    public function commit(string $work, string $base, string $message): string
    {
        $env = $this->environment($work, $base);
        $this->run($this->root, ['commit', '-m', $message], $env);

        return $this->run($this->root, ['rev-parse', 'HEAD'], $env);
    }

    /** Verify the whole tree as well as the exact parent, member delta and durable identity. */
    public function verify(string $sha, string $base, string $tree, array $manifest, string $identity): void
    {
        $this->assertCasePaths(array_column($manifest, 'path'), $this->treePaths($base));
        $matching = $this->run($this->root, ['log', '--all', '--format=%H', '--fixed-strings', '--grep=Beam-UX-Recording: '.$identity]);
        foreach (array_filter(explode("\n", $matching)) as $match) {
            if ($match !== $sha) {
                throw new RecordingFailure('recovery-required', RecordingError::RecoveryRequiredMoreThanOneGitCandidateClaims);
            }
        }
        if ($this->run($this->root, ['show', '-s', '--format=%P', $sha]) !== $base
            || $this->run($this->root, ['rev-parse', $sha.'^{tree}']) !== $tree
            || ! in_array('Beam-UX-Recording: '.$identity, explode("\n", $this->run($this->root, ['show', '-s', '--format=%B', $sha])), true)) {
            throw new RecordingFailure('recovery-required', RecordingError::RecoveryRequiredSavedGitCandidateDoesNotMatch);
        }
        $paths = array_column($manifest, 'path');
        $changed = $this->run($this->root, ['diff-tree', '--no-commit-id', '--name-only', '-r', '-z', $sha], [], null, false);
        foreach (array_filter(explode("\0", $changed), fn ($path) => $path !== '') as $path) {
            if (! in_array($path, $paths, true)) {
                throw new RecordingFailure('recovery-required', RecordingError::RecoveryRequiredGitHookChangedFilesOutsideRelease);
            }
        }
        foreach ($manifest as $file) {
            $entry = $this->run($this->root, ['ls-tree', $sha, '--', $file['path']]);
            if (($file['action'] ?? null) === 'delete') {
                if ($entry !== '') {
                    throw new RecordingFailure('recovery-required', RecordingError::RecoveryRequiredGitHookRestoredFrozenTakeDown);
                }

                continue;
            }
            $blob = $this->run($this->root, ['show', $sha.':'.$file['path']], [], null, false);
            if (hash('sha256', $blob) !== $file['sha256'] || ! str_starts_with($entry, $file['mode'].' blob ')) {
                throw new RecordingFailure('recovery-required', RecordingError::RecoveryRequiredGitHookChangedFrozenReleaseMember);
            }
        }
    }

    public function reachable(string $sha): bool
    {
        $process = $this->process($this->root, ['merge-base', '--is-ancestor', $sha, $this->branch]);
        $exit = $process->run();
        if ($exit > 1) {
            throw new RecordingFailure('recovery-required', RecordingError::RecoveryRequiredRecordedGitResultCannotVerified);
        }

        return $exit === 0;
    }

    public function install(string $sha, string $base): void
    {
        $this->assertSupported();
        $this->run($this->root, ['update-ref', $this->branch, $sha, $base]);
    }

    /**
     * Bring the checkout's OWN index into line with an installed commit for exactly `$paths` (config-sections 08), never
     * discarding an operator's staged content (ADR-0226 d3). Per path, the current index entry is compared with the
     * PARENT commit's (`$base`):
     * - the same, or absent in both: the entry is merely stale, so it is reset to the recorded commit (added, changed, or
     *   removed when the commit deletes the path);
     * - already the recorded commit's: nothing to do;
     * - anything else (a staged blob, a staged deletion, a mode change or a conflict): the operator staged it, so it is
     *   left exactly as it is and returned.
     * A path-limited `reset` touches only the stale entries and never the worktree or any other path. Pathspecs are
     * literal (see process()).
     *
     * @param  list<string>  $paths
     * @return list<string> the paths whose operator-staged entry was left as it is
     */
    public function refreshIndex(string $sha, string $base, array $paths): array
    {
        $stale = [];
        $kept = [];
        foreach ($paths as $path) {
            $staged = $this->indexEntry($path);
            if ($staged === $this->treeEntry($sha, $path)) {
                continue;
            }
            if ($staged === $this->treeEntry($base, $path)) {
                $stale[] = $path;
            } else {
                $kept[] = $path;
            }
        }
        if ($stale !== []) {
            $this->run($this->root, ['reset', '-q', $sha, '--', ...$stale]);
        }

        return $kept;
    }

    /** The checkout index's entry for one path as "mode object", '' when absent, or every stage line when conflicted. */
    private function indexEntry(string $path): string
    {
        $lines = array_filter(explode("\n", $this->run($this->root, ['ls-files', '--stage', '--', $path])));
        if (count($lines) !== 1) {
            return implode("\n", $lines);
        }
        [$meta, $name] = explode("\t", reset($lines), 2) + [1 => ''];
        [$mode, $object, $stage] = explode(' ', $meta) + [1 => '', 2 => ''];

        return $name === $path && $stage === '0' ? $mode.' '.$object : reset($lines);
    }

    /** A commit's entry for one path as "mode object", '' when the commit has no such path. */
    private function treeEntry(string $commit, string $path): string
    {
        foreach (array_filter(explode("\n", $this->run($this->root, ['ls-tree', '-r', '--full-tree', $commit, '--', $path]))) as $line) {
            [$meta, $name] = explode("\t", $line, 2) + [1 => ''];
            if ($name === $path) {
                [$mode, , $object] = explode(' ', $meta) + [1 => '', 2 => ''];

                return $mode.' '.$object;
            }
        }

        return '';
    }

    public function anchor(string $identity, string $sha): void
    {
        $this->run($this->root, ['update-ref', 'refs/beam-ux-recordings/'.$identity, $sha]);
    }

    public function baseTree(string $base): string
    {
        return $this->run($this->root, ['rev-parse', $base.'^{tree}']);
    }

    /** A deletion may remove only the exact previously published blob from the captured parent. */
    public function baseFileMatches(string $base, string $path, string $sha256, string $mode): bool
    {
        $entry = $this->run($this->root, ['ls-tree', $base, '--', $path]);
        if (! str_starts_with($entry, $mode.' blob ')) {
            return false;
        }
        $blob = $this->run($this->root, ['show', $base.':'.$path], [], null, false);

        return hash('sha256', $blob) === $sha256;
    }

    /** Private detached HEAD remains a durable object anchor even when a result DB write fails. */
    private function environment(string $work, string $base): array
    {
        if (! is_dir($work) && ! mkdir($work, 0700, true) && ! is_dir($work)) {
            throw new RecordingFailure('preparation', RecordingError::PreparationLocalRecordingPreparationUnavailable);
        }
        if (! file_exists($work.'/HEAD')) {
            file_put_contents($work.'/HEAD', $base."\n");
            file_put_contents($work.'/commondir', $this->common."\n");
        }

        $env = ['GIT_DIR' => $work, 'GIT_COMMON_DIR' => $this->common, 'GIT_WORK_TREE' => $this->root, 'GIT_INDEX_FILE' => $work.'/index'];
        $privateHead = $this->run($this->root, ['rev-parse', '--verify', 'HEAD'], $env);
        if ($privateHead !== $base) {
            // Reusing a preparation after the branch advances must commit from the explicit tree base, not the old
            // private HEAD. Advance it only when that old tip is already reachable from the selected base, preserving
            // any candidate that would otherwise be orphaned by a forced or divergent parent change.
            $ancestor = $this->process($this->root, ['merge-base', '--is-ancestor', $privateHead, $base], $env);
            if ($ancestor->run() !== 0) {
                throw new RecordingFailure('recovery-required', RecordingError::RecoveryRequiredBranchMovedWithoutSavedRecordingNo);
            }
            $this->run($this->root, ['update-ref', 'HEAD', $base, $privateHead], $env);
        }

        return $env;
    }

    /** Git names are NUL-delimited; filesystem/index state need not retain the parent spelling. */
    private function treePaths(string $ref): array
    {
        return explode("\0", $this->run($this->root, ['ls-tree', '-r', '-z', '--name-only', $ref], [], null, false));
    }

    /** Every component must retain its existing spelling, including new files below tracked dirs. */
    private function assertCasePaths(array $paths, array $existing): void
    {
        $spellings = [];
        foreach ($existing as $path) {
            $prefix = '';
            foreach (explode('/', $path) as $part) {
                $prefix = $prefix === '' ? $part : $prefix.'/'.$part;
                $spellings[strtolower($prefix)][$prefix] = true;
            }
        }
        foreach ($paths as $path) {
            $prefix = '';
            foreach (explode('/', $path) as $part) {
                $prefix = $prefix === '' ? $part : $prefix.'/'.$part;
                $folded = strtolower($prefix);
                foreach (array_keys($spellings[$folded] ?? []) as $spelling) {
                    if ((string) $spelling !== $prefix) {
                        throw new RecordingFailure('path', RecordingError::PathReleaseMirrorPathHasCaseColliding);
                    }
                }
                $spellings[$folded][$prefix] = true;
            }
        }
    }

    private function optional(array $args): string
    {
        $process = $this->process($this->root, $args);
        $exit = $process->run();
        if ($exit > 1) {
            throw new RecordingFailure('repository-state', RecordingError::RepositoryStateGitConfigurationCannotVerified);
        }

        return trim($process->getOutput());
    }

    private function process(string $cwd, array $args, array $env = [], ?string $input = null, bool $literal = true): Process
    {
        // Explicitly clear inherited Git routing; hooks inherit only this operation's private routing.
        $clean = array_fill_keys(['GIT_DIR', 'GIT_COMMON_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES', 'GIT_NAMESPACE', 'GIT_LITERAL_PATHSPECS', 'GIT_GLOB_PATHSPECS', 'GIT_NOGLOB_PATHSPECS', 'GIT_ICASE_PATHSPECS'], false);

        return new Process([config('beam.ux.recording.git', 'git'), ...($literal ? ['--literal-pathspecs'] : []), ...$args], $cwd, array_merge($clean, $env), $input, 30);
    }

    private function run(string $cwd, array $args, array $env = [], ?string $input = null, bool $trim = true): string
    {
        $process = null;
        try {
            $process = $this->process($cwd, $args, $env, $input);
            $process->mustRun();
        } catch (\Throwable $error) {
            $started = $process?->isStarted() ?? false;
            $diagnostic = $this->diagnosticClass($started ? $process->getErrorOutput() : '');
            $status = $started ? $process->getExitCode() : null;
            throw new RecordingFailure('git-failed', RecordingError::GitFailedLocalGitRecordingFailed, $diagnostic, $status,
                ['detail' => $diagnostic.($status === null ? '' : ', exit '.$status)]);
        }

        return $trim ? trim($process->getOutput()) : $process->getOutput();
    }

    private function diagnosticClass(string $stderr): string
    {
        return match (true) {
            preg_match('/author identity unknown|committer identity unknown|unable to auto-detect email address/i', $stderr) === 1 => 'identity-unknown',
            preg_match('/gpg failed to sign|failed to sign the data|signing failed|no secret key/i', $stderr) === 1 => 'signing',
            preg_match('/hook declined|hook failed|failed to run .*hook|hook .*refused/i', $stderr) === 1 => 'hook-rejected',
            preg_match('/cannot lock ref|unable to create .*\.lock|could not lock .*\.lock/i', $stderr) === 1 => 'ref-lock',
            preg_match('/not a git repository|must be run in a work tree/i', $stderr) === 1 => 'not-a-repo',
            preg_match('/permission denied|operation not permitted|access is denied/i', $stderr) === 1 => 'permission',
            default => 'other',
        };
    }
}
