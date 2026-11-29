<?php

namespace Splicewire\Beam\Ux\Tests\Config;

use Schemastud\DataSchemas\Migration\AcceptanceGate;
use Splicewire\Beam\Config\ConfigSectionCoverage;
use Splicewire\Beam\Config\ConfigSectionDeclarations;
use Splicewire\Beam\Config\ConfigSectionRegistry;
use Splicewire\Beam\Config\ConfigSectionSchema;
use Splicewire\Beam\Ux\Config\BeamUxSection;
use Splicewire\Beam\Ux\Tests\TestCase;

/**
 * The `beam.ux` Config Section (ADR-0245; config-sections ticket 13): it is registered for its root, it covers every key
 * config/beam/ux.php ships with no generator drafts, the shipped defaults pass the acceptance gate (the empty
 * realm_conventions, manifest.realms and page_fields maps ship [] and the nav override ships null), and a host that
 * populates those maps, or sets nav in either of its two shapes, still validates and covers.
 *
 * The values checked are the shipped file's own, read through the registered package file, not the runtime config: the
 * suite's TestCase sets the unshipped `beam.ux.recording.git` (read with a `git` default by LocalGit), which is not a
 * shipped key and is not declared here.
 *
 * No beam.ux key is a credential, so no key is declared secret.
 */
class BeamUxSectionTest extends TestCase
{
    /** @return array<string, mixed> the values config/beam/ux.php ships */
    private function shipped(): array
    {
        return require app(ConfigSectionRegistry::class)->get('beam.ux')->packageFile;
    }

    public function test_the_section_is_registered_for_its_root(): void
    {
        $registered = app(ConfigSectionRegistry::class)->get('beam.ux');

        $this->assertNotNull($registered, 'beam.ux is not registered as a Config Section');
        $this->assertSame(BeamUxSection::class, $registered->section);
        $this->assertSame('splicewire/laravel-beam-ux', $registered->owner);
        $this->assertNotNull($registered->packageFile);
        $this->assertStringEndsWith('config/beam/ux.php', $registered->packageFile);
    }

    public function test_it_covers_every_shipped_key_with_no_drafts(): void
    {
        $this->assertSame([], ConfigSectionCoverage::uncovered(BeamUxSection::class, $this->shipped()));
        $this->assertSame([], ConfigSectionCoverage::drafts(BeamUxSection::class));
        $this->assertSame([], ConfigSectionDeclarations::findings(BeamUxSection::class));
    }

    public function test_the_shipped_defaults_pass_the_acceptance_gate(): void
    {
        $schema = app(ConfigSectionSchema::class)->for(BeamUxSection::class);

        $this->assertNotEmpty($schema);
        $this->assertTrue(
            app(AcceptanceGate::class)->accepts($this->shipped(), $schema),
            'the shipped beam.ux defaults do not pass the acceptance gate',
        );
    }

    /**
     * Every env()-bound key whose declared type is not a string, set the way a host `.env` sets it. Laravel's env()
     * turns true/false/null/empty into PHP values, but "90", "1" and "0" arrive as strings.
     *
     * @return array<string, array{string, string}>
     */
    public static function envSourcedValues(): array
    {
        return [
            'compile.timeout as 90' => ['BEAM_UX_COMPILE_TIMEOUT', '90'],
            'compile.timeout as 2.5' => ['BEAM_UX_COMPILE_TIMEOUT', '2.5'],
            'seed_nav as 1' => ['BEAM_UX_SEED_NAV', '1'],
            'seed_nav as 0' => ['BEAM_UX_SEED_NAV', '0'],
            'frame_nav.enabled as 1' => ['BEAM_UX_FRAME_NAV', '1'],
            'frame_nav.enabled as 0' => ['BEAM_UX_FRAME_NAV', '0'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('envSourcedValues')]
    public function test_a_host_env_value_passes_the_acceptance_gate(string $name, string $value): void
    {
        $previous = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        putenv("{$name}={$value}");
        $_ENV[$name] = $_SERVER[$name] = $value;

        try {
            $config = $this->shipped();
        } finally {
            $previous[0] === false ? putenv($name) : putenv("{$name}={$previous[0]}");
            foreach (['_ENV' => 1, '_SERVER' => 2] as $global => $i) {
                if ($previous[$i] === null) {
                    unset($GLOBALS[$global][$name]);
                } else {
                    $GLOBALS[$global][$name] = $previous[$i];
                }
            }
        }

        $this->assertTrue(
            app(AcceptanceGate::class)->accepts($config, app(ConfigSectionSchema::class)->for(BeamUxSection::class)),
            "beam.ux with {$name}={$value} set in the environment does not pass the acceptance gate",
        );
    }

    public function test_compile_timeout_ships_60_seconds_as_the_float_its_reader_takes(): void
    {
        $this->assertFalse(getenv('BEAM_UX_COMPILE_TIMEOUT'), 'the suite environment sets BEAM_UX_COMPILE_TIMEOUT');

        $config = $this->shipped();

        $this->assertSame(60.0, $config['compile']['timeout']);
        $this->assertTrue(
            app(AcceptanceGate::class)->accepts($config, app(ConfigSectionSchema::class)->for(BeamUxSection::class)),
            'beam.ux with the default compile.timeout does not pass the acceptance gate',
        );
    }

    public function test_a_populated_map_validates_and_covers(): void
    {
        $schema = app(ConfigSectionSchema::class)->for(BeamUxSection::class);

        $config = $this->shipped();
        $config['realm_conventions'] = ['*/page/library-*' => 'account', '*/page/operator-*' => 'operator'];
        $config['manifest']['realms'] = ['site' => 'App\\Ux\\SiteNodes', 'account' => 'App\\Ux\\AccountNodes'];
        $config['page_fields'] = ['book' => 'App\\Data\\BookFields'];
        $config['compile']['highlight']['langs'] = ['php', 'ts'];
        $config['access']['extra_tokens'] = ['staff'];

        foreach ([
            'a list of nav rows' => [['slug' => 'home', 'segment' => '/', 'title' => 'Home', 'type' => 'page', 'realm' => 'site']],
            'a slug-keyed map of nav rows' => ['home' => ['segment' => '/', 'title' => 'Home', 'type' => 'page', 'realm' => 'site']],
        ] as $shape => $nav) {
            $config['nav'] = $nav;

            $this->assertTrue(
                app(AcceptanceGate::class)->accepts($config, $schema),
                "a populated beam.ux with nav as {$shape} does not pass the acceptance gate",
            );
            $this->assertSame(
                [],
                ConfigSectionCoverage::uncovered(BeamUxSection::class, $config),
                "a populated beam.ux with nav as {$shape} reads as uncovered",
            );
        }
    }
}
