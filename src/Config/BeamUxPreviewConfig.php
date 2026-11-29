<?php

namespace Splicewire\Beam\Ux\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;

/** `beam.ux.preview` (ADR-0232 d8): a Release's Preview Links. */
class BeamUxPreviewConfig extends Data
{
    public function __construct(
        #[Title('Preview link lifetime (days)'), Description('How many days a new Preview Link to a Release stays valid.')]
        public int $link_days,
    ) {}
}
