<?php

namespace Splicewire\Beam\Ux\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Config\Attributes\ConfigOpaque;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;

/**
 * The `beam.ux` Config Section (laravel-beam ADR-0245; config-sections tickets 05, 07, 13). It declares every key
 * config/beam/ux.php ships.
 *
 * Only `releases.review_required` is overridable at runtime: an operator, or a tenant in its own workspace, may switch
 * "publish" and "submit for review" with no deploy. Every other key keeps the default declaration, deploy-only and set in
 * the host file or env (ADR-0245 §Consequences).
 *
 * Not declared, because the package file does not ship them: `storage.namespaces` (read by WiresStorage) and
 * `recording.git` (read by LocalGit with a `git` default).
 */
#[ConfigRoot(root: 'beam.ux', title: 'Site builder', description: 'How the site builder publishes pages, themes and Releases.')]
class BeamUxSection extends ConfigSection
{
    /**
     * `nav` is typed `array|object|null` for its schema, not for PHP: the acceptance gate reads the JSON encoding, where
     * the list form is an array and the slug-keyed form an object, and `?array` would emit only the array. The value is
     * always a PHP array or null; NavSource reads it unchanged.
     *
     * @param  array<array-key, mixed>|object|null  $nav
     * @param  array<string, string>  $realm_conventions
     * @param  array<string, string>  $page_fields
     */
    public function __construct(
        #[Title('Releases'), Description('How a Release is reviewed and who may edit or publish it.')]
        public BeamUxReleasesConfig $releases,
        #[Title('Package URL root'), Description('The URL root the site builder editor routes mount under, also used for its API documentation.')]
        public string $api_root,
        #[Title('Route name prefix'), Description('The prefix of every site builder route name.')]
        public string $route_name,
        #[Title('Default disk namespace'), Description('The folder the scaffold and nav-seeding commands file entries under when none is given. It shapes the file path, never the URL.')]
        public string $namespace,
        #[Title('Content nav'), Description('The nav rows the seed-nav command seeds. Unset reads resources/beam-ux/nav.yml (or .yaml, .json), else derives the nav from the pages.')]
        #[ConfigOpaque('nav takes either a list of nav rows or a slug-keyed map of them, so its children have no single shape.')]
        public array|object|null $nav,
        #[Title('Seed the nav'), Description('Whether the package seeder seeds the content nav. The seed-nav command works either way.')]
        public bool $seed_nav,
        #[Title('MDX content folder'), Description('The folder, relative to the app, the editor reads the existing source of an .mdx page from.')]
        public string $content_path,
        #[Title('Realm by file path'), Description('The realm a page registered from disk gets when it names none, by file path pattern. The first matching pattern wins.')]
        #[MapValues('string')]
        public array $realm_conventions,
        #[Title('Storage'), Description('The disks entry bodies are stored and mirrored to.')]
        public BeamUxStorageConfig $storage,
        #[Title('Scratch file root'), Description('For a scratch run: when set, the body, artifact and mirror disks write to a local disk under this folder. Ignored in production.')]
        public ?string $scratch_storage_root,
        #[Title('Public site'), Description('Where the public site serves compiled pages, and which URL prefixes it leaves alone.')]
        public BeamUxSiteConfig $site,
        #[Title('Page head'), Description('What a page head says about the site.')]
        public BeamUxHeadConfig $head,
        #[Title('Preview'), Description('How long a Release Preview Link lasts.')]
        public BeamUxPreviewConfig $preview,
        #[Title('Compile'), Description('How a page body is compiled when it changes.')]
        public BeamUxCompileConfig $compile,
        #[Title('MDX'), Description('Whether MDX pages hold blocks.')]
        public BeamUxMdxConfig $mdx,
        #[Title('Editor components'), Description('The host components the editor may place, and the registry snapshot beam:doctor checks them against.')]
        public BeamUxManifestConfig $manifest,
        #[Title('Page fields'), Description('The Data classes whose fields a parent page may give its child pages, by the name the parent uses.')]
        #[MapValues('string')]
        public array $page_fields,
        #[Title('Default file language'), Description('The language a new page file is written in when its parent language is not one it may take: tsx, or mdx while MDX pages hold blocks.')]
        public string $file_language,
        #[Title('Access'), Description('The host values the default page access check reads.')]
        public BeamUxAccessConfig $access,
        #[Title('Chrome'), Description('The layouts and templates beam:doctor reads as registered in the host bundle.')]
        public BeamUxChromeConfig $chrome,
        #[Title('Frame nav'), Description('Whether, and for which realm, the site builder adds nav to the frame manifest.')]
        public BeamUxFrameNavConfig $frame_nav,
    ) {}
}
