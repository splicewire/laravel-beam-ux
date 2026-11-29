<?php

namespace Splicewire\Beam\Ux\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;

/** `beam.ux.mdx` (ADR-0233 d1): whether this host's MDX pages hold blocks. */
class BeamUxMdxConfig extends Data
{
    public function __construct(
        #[Title('MDX pages hold blocks'), Description('When on, MDX pages are edited as blocks, like TSX pages. Turn it on only once the MDX is converted: beam:doctor fails while it is on and an MDX page still holds source.')]
        public bool $holds_blocks,
    ) {}
}
