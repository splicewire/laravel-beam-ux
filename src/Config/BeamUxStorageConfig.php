<?php

namespace Splicewire\Beam\Ux\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;

/**
 * `beam.ux.storage` (ADR-0165 S2): the disks entry bodies are written to. Both are read when the container builds the
 * storage drivers, so both keep the default declaration: deploy-only, set in the host file or env.
 */
class BeamUxStorageConfig extends Data
{
    public function __construct(
        #[Title('Body disk'), Description('The filesystem disk the default storage driver mirrors entry bodies to, by entry id. Empty uses the default disk.')]
        public ?string $disk,
        #[Title('Mirror disk'), Description('The disk published pages are written to as source files, by their file path. Empty turns the mirror off.')]
        public ?string $mirror_disk,
    ) {}
}
