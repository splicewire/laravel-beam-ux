<?php

namespace Splicewire\Beam\Ux\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;

/** `beam.ux.manifest` (ADR-0228 d6/d7): the host components each realm's editor may place. */
class BeamUxManifestConfig extends Data
{
    /**
     * @param  array<string, string>  $realms
     */
    public function __construct(
        #[Title('Components per realm'), Description('The ManifestNodeSource class whose components each realm may place, by realm. A realm not listed uses the app-wide one.')]
        #[MapValues('string')]
        public array $realms,
        #[Title('JS registry snapshot'), Description('The path of the snapshot of the host JS component registry that beam:doctor compares with each realm. Without it the check is inconclusive.')]
        public ?string $js_registry,
    ) {}
}
