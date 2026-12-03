<?php

namespace Splicewire\Beam\Ux\Recording;

/**
 * The mirror root as Release recording judges it. Recording (`ReleaseRecording::contained()`) and the doctor's
 * `MirrorRootRecordingAudit` both ask this class, so a host is never told one thing before its first publish and
 * another at it. It reads the filesystem and the config only: it writes nothing and runs no Git process.
 */
final class MirrorRoot
{
    /** The configured mirror disk's name when it is a LOCAL disk (the only kind the recording writes and commits), else null. */
    public static function diskName(): ?string
    {
        $name = config('beam.ux.storage.mirror_disk');

        return is_string($name) && $name !== '' && config('filesystems.disks.'.$name.'.driver') === 'local' ? $name : null;
    }

    /**
     * The first part of `$root` that recording refuses, walking from `/`: an empty, `.` or `..` part, or a symlink.
     * Because the walk starts at `/`, a symlink above the root (a symlinked `storage/`, or the macOS `/var` alias) is
     * refused exactly as a symlinked root is. Null when every part is canonical.
     *
     * @return array{path: string, error: RecordingError}|null
     */
    public static function refusal(string $root): ?array
    {
        $cursor = '';
        foreach (explode('/', trim($root, '/')) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return ['path' => $cursor.'/'.$part, 'error' => RecordingError::PathMirrorRootMustCanonicalLocalDirectory];
            }
            $cursor .= '/'.$part;
            if (is_link($cursor)) {
                return ['path' => $cursor, 'error' => RecordingError::PathSymlinkMirrorRootsCannotRecorded];
            }
        }

        return null;
    }
}
