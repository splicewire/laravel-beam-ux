<?php

namespace Splicewire\Beam\Ux\Tests\Analytics;

use Splicewire\Beam\Ux\Analytics\SiteArea;
use Splicewire\Beam\Ux\Models\BeamUxEntry;
use Splicewire\Beam\Ux\Sitemap\EntryPublishGate;

/**
 * A realm root is not a sitemap issue (site-area-sitemap-issues 01). The operator realm root is born published
 * ({@see BeamUxEntry::rootFor()}) and sits outside the public site, so Sitemap health reports it published and not
 * indexed. It is infrastructure, never a sitemap candidate: the Install branch of the Site area still counts it as
 * published, and never as a sitemap issue.
 */
class SiteAreaRealmRootTest extends SiteAreaTestCase
{
    public function test_two_site_pages_and_the_operator_realm_root_read_no_sitemap_issue(): void
    {
        BeamUxEntry::create(['slug' => 'about', 'type' => 'page', 'realm' => 'site', 'realms' => ['site'], 'segment' => 'about']);
        BeamUxEntry::create(['slug' => 'pricing', 'type' => 'page', 'realm' => 'site', 'realms' => ['site'], 'segment' => 'pricing']);
        $root = BeamUxEntry::rootFor('operator');
        $this->app->bind(EntryPublishGate::class, fn () => new class implements EntryPublishGate
        {
            public function isPublished(BeamUxEntry $entry): bool
            {
                return true;
            }
        });
        $this->actingAs($this->reader(7, ['os.operate', 'analytics.view'], editor: true));

        $figures = $this->figures();

        $this->assertSame([3, 2, 0], [$figures['published']['value'], $figures['indexed']['value'], $figures['sitemap-issues']['value']]);

        // Control: the root is in the page list, published and not indexed, so before this ticket it was the one issue.
        $this->assertSame('realms', $root->namespace);
        $this->assertSame(1, $this->listed(SiteArea::SITEMAP_HEALTH, ['type' => 'page', 'published' => 'true', 'indexed' => 'false']));
        $this->assertSame(1, $this->listed(SiteArea::SITEMAP_HEALTH, ['type' => 'page', 'published' => 'true', 'indexed' => 'false', 'namespace' => 'realms']));
    }

    public function test_a_published_page_outside_the_site_is_still_a_sitemap_issue_beside_a_realm_root(): void
    {
        BeamUxEntry::create(['slug' => 'about', 'type' => 'page', 'realm' => 'site', 'realms' => ['site'], 'segment' => 'about']);
        BeamUxEntry::create(['slug' => 'register', 'type' => 'page', 'realm' => 'auth', 'realms' => ['auth'], 'segment' => 'register']);
        BeamUxEntry::rootFor('operator');
        $this->app->bind(EntryPublishGate::class, fn () => new class implements EntryPublishGate
        {
            public function isPublished(BeamUxEntry $entry): bool
            {
                return true;
            }
        });
        $this->actingAs($this->reader(7, ['os.operate', 'analytics.view'], editor: true));

        $figures = $this->figures();

        // Only realm roots are left out: the auth page is published, outside the sitemap, and stays an issue.
        $this->assertSame([3, 1, 1], [$figures['published']['value'], $figures['indexed']['value'], $figures['sitemap-issues']['value']]);
    }
}
