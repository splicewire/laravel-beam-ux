<?php

namespace Splicewire\Beam\Ux\Components;

use Schemastud\DataSchemas\Contracts\ProvidesEnumLabel;

/** Null on existing rows means source; the body never chooses its own execution policy. */
enum ComponentKind: string implements ProvidesEnumLabel
{
    case Authored = 'authored';
    case Source = 'source';

    public function label(): string
    {
        return $this->value;
    }
}
