<?php

namespace Splicewire\Beam\Ux\Analytics;

use Splicewire\Beam\Analytics\Areas\AnalyticsArea;
use Splicewire\Beam\Analytics\Areas\AnalyticsReading;
use Splicewire\Beam\Analytics\Areas\Attributes\Area;
use Splicewire\Beam\Analytics\Data\AnalyticsFigureData;
use Splicewire\Beam\Ux\Diagnostics\DiagnosticsAbility;

/**
 * Site (analytics-area ticket 10): how the site's pages stand, read from the pages that already report it. How many
 * pages are published, how many the sitemap indexes, and how many are published yet left out of it; how many **Redirects**
 * stand; and, in Install scope only (the operator's side), the **mirror** state of the site's entries, from **Site
 * health**. Each figure links to the page it comes from.
 *
 * The page figures' source splits by scope (analytics-area 23): in **Install** (operator) scope they come from **Sitemap
 * health**, the host's own diagnostics; in **Tenant** scope they come from the tenant's own **Site map**, which carries no
 * host machinery and reports the sitemap feed's real verdict (`search.listed`), not the diagnostics shortcut. So a tenant
 * sees its own site's counts without being handed the host's diagnostics.
 *
 * No figure is a second count. Each is a count over the rows the destination's own list returns to this viewer, with
 * that list's own query, projection and filters ({@see SiteDestinations::rows()}), and its filtered list reports the
 * same number:
 *
 *  - Published pages = Sitemap health `filter[type]=page&filter[published]=true` (Install), or a Site map row with a
 *    `publishedReadable` (Tenant);
 *  - Indexed pages = Sitemap health `filter[type]=page&filter[indexed]=true` (Install), or a Site map row the feed lists,
 *    `search.listed` (Tenant);
 *  - Sitemap issues = published pages the feed leaves out, in either source, never a realm root (site-area-sitemap-issues
 *    01): in Install scope that is Sitemap health `filter[published]=true&filter[indexed]=false` less its `realms`-namespace
 *    rows, which are published but never sitemap candidates;
 *  - Redirects = the Redirects list (Install), or, labelled **Redirects to your pages**, the sum of the Site map rows'
 *    inbound `redirects.count` (Tenant, analytics-area 29): the Redirects that lead to one of the tenant's own pages, each
 *    counted once, at the page its guest walk reaches, or, when the walk stops short (a dead end, a loop, too long), at
 *    the page its last Redirect names. A Redirect whose target is a Record, another site or a path no page answers is not
 *    counted there. The tenant's Redirects live on its own connection, so this needs no read of the
 *    `ux.author` Redirects list, which a tenant principal may not hold;
 *  - Mirror state = Site health per `filter[state]=…` (Install only).
 *
 * A list this viewer may not read here draws no figure. The area's own gate is {@see SiteAreaAbility} (analytics-area 20): in
 * tenant scope the host's tenant site-editing ability, `site.edit`, failing closed where the host does not define it; in install
 * scope beam-ux's diagnostics read ability ({@see DiagnosticsAbility}), the ability Site health and Sitemap health already
 * declare. In tenant scope a reader may pass the area yet read none of those diagnostics pages, and then draws none of their
 * figures.
 *
 * Scaffolded by `splicewire:beam:analytics:make-area SiteArea` (ticket 10), then filled in.
 */
#[Area(key: 'site', label: 'Site', icon: 'Globe', order: 30, ability: SiteAreaAbility::NAME)]
final class SiteArea implements AnalyticsArea
{
    public const SITEMAP_HEALTH = 'beam-ux-sitemap-health';

    public const SITE_HEALTH = 'beam-ux-site-health';

    public const SITE_MAP = 'beam-ux-site-map';

    public const REDIRECTS = 'beam-ux-redirect';

    public function __construct(
        private readonly SiteDestinations $destinations,
    ) {}

    /** @return list<AnalyticsFigureData> */
    public function measure(AnalyticsReading $reading): array
    {
        $figures = [];

        // Published / Indexed / Sitemap issues come from the page list this viewer may read in this scope. In Install
        // (operator) scope that is Sitemap health, the host's own diagnostics; in Tenant scope it is the tenant's own Site
        // map, which carries no host machinery and reports the sitemap feed's real verdict (analytics-area 23). A viewer
        // who may not read that list draws no figure: an honest absence, never an invented zero.
        if ($reading->scope->isInstall()) {
            $pages = $this->destinations->rows(self::SITEMAP_HEALTH, ['type' => 'page']);
            if ($pages !== null) {
                $href = $this->destinations->href(self::SITEMAP_HEALTH);
                $published = array_filter($pages, fn (array $row): bool => ($row['published'] ?? false) === true);

                $figures[] = new AnalyticsFigureData(id: 'published', label: __('beam-ux::analytics.site.figures.published'), value: count($published), href: $href);
                $figures[] = new AnalyticsFigureData(id: 'indexed', label: __('beam-ux::analytics.site.figures.indexed'), value: count(array_filter($pages, fn (array $row): bool => ($row['indexed'] ?? false) === true)), href: $href);
                // A realm root (`BeamUxEntry::rootFor()`, the `realms` namespace) is born published but is infrastructure, never
                // a sitemap candidate, so it is never a sitemap issue (site-area-sitemap-issues 01). It still counts as
                // published. The tenant branch never sees one: the Site map's rows leave realm roots out.
                $figures[] = new AnalyticsFigureData(id: 'sitemap-issues', label: __('beam-ux::analytics.site.figures.sitemap-issues'), value: count(array_filter($published, fn (array $row): bool => ($row['indexed'] ?? true) === false && ($row['namespace'] ?? null) !== 'realms')), href: $href);
            }
        } else {
            $pages = $this->destinations->rows(self::SITE_MAP);
            if ($pages !== null) {
                $href = $this->destinations->href(self::SITE_MAP);
                // The Site map's own shape: a page is published when it has a published version (`publishedReadable`), and
                // "indexed" is the sitemap feed's real verdict (`search.listed`), not the diagnostics shortcut. A sitemap
                // issue is a published page the feed leaves out.
                $published = array_filter($pages, fn (array $row): bool => ($row['publishedReadable'] ?? null) !== null);

                $figures[] = new AnalyticsFigureData(id: 'published', label: __('beam-ux::analytics.site.figures.published'), value: count($published), href: $href);
                $figures[] = new AnalyticsFigureData(id: 'indexed', label: __('beam-ux::analytics.site.figures.indexed'), value: count(array_filter($pages, fn (array $row): bool => (($row['search']['listed'] ?? false) === true))), href: $href);
                $figures[] = new AnalyticsFigureData(id: 'sitemap-issues', label: __('beam-ux::analytics.site.figures.sitemap-issues'), value: count(array_filter($published, fn (array $row): bool => (($row['search']['listed'] ?? true) === false))), href: $href);

                // analytics-area 29: the tenant's Redirects figure counts from the same Site map rows: each page carries the
                // Redirects whose guest walk reaches it (`redirects.count`), so the sum is the Redirects that lead to the
                // tenant's own pages, each counted once. It links to the Redirects list where this realm's rail shows one,
                // else to the Site map, where each page lists its inbound Redirects.
                $figures[] = new AnalyticsFigureData(id: 'redirects', label: __('beam-ux::analytics.site.figures.redirects-to-pages'), value: array_sum(array_map(fn (array $row): int => (int) ($row['redirects']['count'] ?? 0), $pages)), href: $this->destinations->href(self::REDIRECTS) ?? $href);
            }
        }

        if ($reading->scope->isInstall()) {
            $redirects = $this->destinations->rows(self::REDIRECTS);
            if ($redirects !== null) {
                $figures[] = new AnalyticsFigureData(id: 'redirects', label: __('beam-ux::analytics.site.figures.redirects'), value: count($redirects), href: $this->destinations->href(self::REDIRECTS));
            }

            $entries = $this->destinations->rows(self::SITE_HEALTH);
            if ($entries !== null) {
                $figures[] = new AnalyticsFigureData(id: 'mirror', label: __('beam-ux::analytics.site.figures.mirror'), value: $this->mirror($entries), href: $this->destinations->href(self::SITE_HEALTH));
            }
        }

        return $figures;
    }

    /**
     * Each mirror state with its count, most first ("3 clean, 1 modified"), or "No entries".
     *
     * @param  list<array<string, mixed>>  $entries
     */
    private function mirror(array $entries): string
    {
        $counts = array_count_values(array_map(fn (array $row): string => (string) ($row['state'] ?? 'unknown'), $entries));
        if ($counts === []) {
            return 'No entries';
        }

        uksort($counts, fn (string $a, string $b): int => [$counts[$b], $a] <=> [$counts[$a], $b]);

        return implode(', ', array_map(fn (string $state, int $count): string => "{$count} {$state}", array_keys($counts), $counts));
    }
}
