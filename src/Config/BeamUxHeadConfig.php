<?php

namespace Splicewire\Beam\Ux\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;

/** `beam.ux.head` (ADR-0234): the page head's Structured Data. */
class BeamUxHeadConfig extends Data
{
    public function __construct(
        #[Title('Publisher type'), Description('Person names the site publisher as a person in Structured Data; any other value names an Organization.')]
        public string $publisher,
    ) {}
}
