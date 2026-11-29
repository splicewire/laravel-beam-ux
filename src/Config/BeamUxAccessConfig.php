<?php

namespace Splicewire\Beam\Ux\Config;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;

/** `beam.ux.access` (ADR-0212): the host values the default access gate reads. */
class BeamUxAccessConfig extends Data
{
    /**
     * @param  list<string>  $extra_tokens
     */
    public function __construct(
        #[Title('Root role'), Description('The role the reserved root access token checks.')]
        public string $root_role,
        #[Title('Extra access tokens'), Description('Host access tokens recognised beside the built-in ones. Registering a page from disk with an unknown token fails.')]
        #[ArrayItems('string')]
        public array $extra_tokens,
    ) {}
}
