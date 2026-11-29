<?php

namespace Splicewire\Beam\Ux\Config;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;

/**
 * `beam.ux.site` (ADR-0209): the public renderer's routes. Both keys are read when `Route::beamUxSite()` registers the
 * routes, so both are deploy-only.
 */
class BeamUxSiteConfig extends Data
{
    /**
     * @param  list<string>  $reserved_prefixes
     */
    public function __construct(
        #[Title('Artifact path'), Description('The URL prefix compiled page bodies are served under.')]
        public string $artifact_root,
        #[Title('Reserved prefixes'), Description('URL prefixes the public site never answers, added to the ones beam always reserves.')]
        #[ArrayItems('string')]
        public array $reserved_prefixes,
    ) {}
}
