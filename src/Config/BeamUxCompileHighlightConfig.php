<?php

namespace Splicewire\Beam\Ux\Config;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;

/**
 * `beam.ux.compile.highlight`: code-block highlighting, passed to the compile script. The script keeps code as plain text,
 * with a warning, unless `themes.light` and `themes.dark` are strings and `langs` is null or a list of strings.
 */
class BeamUxCompileHighlightConfig extends Data
{
    /**
     * @param  array<string, string>  $themes
     * @param  list<string>|null  $langs
     */
    public function __construct(
        #[Title('Highlight themes'), Description('The highlighting theme for each colour scheme, by scheme name: light and dark.')]
        #[MapValues('string')]
        public array $themes,
        #[Title('Highlight languages'), Description('The code languages highlighted. Unset highlights every bundled language; an empty list keeps all code as plain text.')]
        #[ArrayItems('string')]
        public ?array $langs,
    ) {}
}
