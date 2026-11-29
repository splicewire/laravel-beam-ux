<?php

namespace Splicewire\Beam\Ux\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;

/**
 * `beam.ux.compile` (ADR-0209 §7): compiling an entry body when it changes. The keys are read when the container builds
 * the artifact store and the Node compiler, so all are deploy-only.
 */
class BeamUxCompileConfig extends Data
{
    public function __construct(
        #[Title('Artifact disk'), Description('The filesystem disk compiled page bodies are written to. Empty uses the default disk.')]
        public ?string $disk,
        #[Title('Artifact directory'), Description('The directory on that disk compiled page bodies are written under.')]
        public string $root,
        #[Title('Node binary'), Description('The Node binary the compiler runs.')]
        public string $binary,
        #[Title('Compile script'), Description('The script the compiler runs instead of the package one. Unset uses the package script.')]
        public ?string $script,
        #[Title('Compile timeout (seconds)'), Description('Seconds before one compile is abandoned.')]
        public float $timeout,
        #[Title('Code highlighting'), Description('How code blocks in a page are highlighted when it compiles.')]
        public BeamUxCompileHighlightConfig $highlight,
    ) {}
}
