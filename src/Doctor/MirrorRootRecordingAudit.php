<?php

namespace Splicewire\Beam\Ux\Doctor;

use Rushing\Doctor\DoctorAudit;
use Rushing\Doctor\Finding;
use Splicewire\Beam\Ux\Recording\MirrorRoot;

/**
 * Advisory only: names, before the first publish, a mirror root that Release recording will refuse. Such a root still
 * publishes mirrors (docs/local-recording.md, "Supported boundary"), but no Release commit is made and the receipt
 * stays `unavailable`. It reads the disk's configured `root` rather than building the disk, because a local disk
 * creates a missing root when it is built. It writes nothing and runs no Git process.
 */
final class MirrorRootRecordingAudit implements DoctorAudit
{
    private const CHECK = 'Mirror root Git recording';

    public function run(): array
    {
        $name = MirrorRoot::diskName();
        if ($name === null) {
            return [Finding::inconclusive(self::CHECK, 'No local mirror disk is configured (beam.ux.storage.mirror_disk), so Release recording does not apply to this host.')];
        }
        $root = config('filesystems.disks.'.$name.'.root');
        if (! is_string($root) || $root === '') {
            return [Finding::inconclusive(self::CHECK, sprintf('The mirror disk "%s" has no root configured, so its recording layout cannot be read.', $name))];
        }
        $resolved = $this->resolve($root);
        if ($resolved === null) {
            return [Finding::inconclusive(self::CHECK, sprintf('No directory of the mirror disk "%s" root %s exists, so its recording layout cannot be read.', $name, $root))];
        }
        if (! $this->insideWorktree($resolved['existing'])) {
            return [Finding::inconclusive(self::CHECK, sprintf('The mirror disk "%s" root %s is not inside a Git worktree, so this host publishes mirrors without Git recording in any layout.', $name, $root))];
        }
        $refusal = MirrorRoot::refusal($root);
        if ($refusal !== null) {
            $target = realpath($refusal['path']);

            return [Finding::warn(self::CHECK, sprintf(
                'The mirror disk "%s" root %s is not canonical: recording refuses its part %s (%s). Published mirrors still land, but no Release commit will be made, and a Release published this way keeps an unavailable recording receipt. Set the disk\'s root to the resolved path %s.',
                $name,
                $root,
                $refusal['path'],
                $target === false ? 'an empty, ".", ".." or unresolvable part' : 'it resolves to '.$target,
                $resolved['path'],
            ))];
        }

        return [Finding::pass(self::CHECK, sprintf('The mirror disk "%s" root %s is canonical.', $name, $root))];
    }

    /**
     * The root's resolved path, judged from its deepest directory that exists: a fresh host may not have created the
     * root yet, and that is the moment this check is for.
     *
     * @return array{existing: string, path: string}|null
     */
    private function resolve(string $root): ?array
    {
        clearstatcache(true);
        $probe = rtrim($root, '/') ?: '/';
        $missing = [];
        while (($existing = realpath($probe)) === false) {
            if ($probe === dirname($probe)) {
                return null;
            }
            array_unshift($missing, basename($probe));
            $probe = dirname($probe);
        }
        $path = rtrim($existing, '/');
        foreach ($missing as $part) {
            $path .= '/'.$part;
        }

        return ['existing' => $existing, 'path' => $path === '' ? '/' : $path];
    }

    /** A `.git` entry (a directory or a file) at the directory or one of its ancestors, the cheap test recording uses for a nested worktree. */
    private function insideWorktree(string $directory): bool
    {
        for ($cursor = $directory; ; $cursor = dirname($cursor)) {
            if (file_exists(rtrim($cursor, '/').'/.git')) {
                return true;
            }
            if ($cursor === dirname($cursor)) {
                return false;
            }
        }
    }
}
