<?php

namespace Splicewire\Beam\Ux\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Ux\Data\SchemaVersionImpactData;
use Splicewire\Beam\Ux\Data\SchemaVersionPageImpactData;

/**
 * Launch 291 (APP-09b): these classes are reachable from a particle in a host, not from this package's own particles
 * (so tests/Architecture/IdentifierLabelTest never judged them), and the hosts' IdentifierLabelTest named each for
 * rendering an identifier as its label. Each declares its own #[Title].
 */
class IdentifierLabelDeclarationsTest extends TestCase
{
    public function test_each_host_reached_class_declares_its_rendered_label(): void
    {
        foreach ([SchemaVersionImpactData::class, SchemaVersionPageImpactData::class] as $class) {
            $this->assertNotEmpty((new ReflectionClass($class))->getAttributes(Title::class), "{$class} has no #[Title]");
        }
    }
}
