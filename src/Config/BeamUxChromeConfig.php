<?php

namespace Splicewire\Beam\Ux\Config;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;

/** `beam.ux.chrome` (ADR-0213): what beam:doctor's chrome check reads as the host bundle's layouts and templates. */
class BeamUxChromeConfig extends Data
{
    /**
     * @param  list<string>  $registered
     */
    public function __construct(
        #[Title('Chrome registry snapshot'), Description('The path of the snapshot of the layouts and templates the host bundle registers. When the file exists, beam:doctor reads it instead of the list below.')]
        public ?string $snapshot,
        #[Title('Registered layouts and templates'), Description('The layout and template names the host bundle registers, read by beam:doctor when there is no snapshot.')]
        #[ArrayItems('string')]
        public array $registered,
    ) {}
}
