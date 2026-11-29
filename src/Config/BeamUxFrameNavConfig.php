<?php

namespace Splicewire\Beam\Ux\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;

/** `beam.ux.frame_nav`: the nav and route context beam-ux adds to frame's manifest. */
class BeamUxFrameNavConfig extends Data
{
    public function __construct(
        #[Title('Frame nav'), Description('Whether beam-ux adds the navigation and route context to the frame manifest.')]
        public bool $enabled,
        #[Title('Default realm'), Description('The realm the frame manifest shows when its route names none. The default, tenant, shows the user realm to someone with no current team.')]
        public string $default_realm,
    ) {}
}
