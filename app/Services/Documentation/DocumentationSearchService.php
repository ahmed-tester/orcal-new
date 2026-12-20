<?php

namespace App\Services\Documentation;

use App\Filament\Pages\SystemDocumentationPage;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Throwable;

class DocumentationSearchService
{
    private const CACHE_TTL_HOURS = 12;

    private const MAX_BODY_LENGTH = 900;

    /**
     * Build or retrieve the cached documentation search index for the given locale.
     *
     * @return array{version: string, items: array<int, array{g: string, s: ?string, a: ?string, gt: string, st: ?string, t: string, b: string}>}
     */
    public function getIndex(?string $locale = null): array
    {
        $resolvedLocale = $locale ?: app()->getLocale();
        $version = $this->resolveVersion($resolvedLocale);
        $cacheKey = "documentation.search_index.v1.{$resolvedLocale}.{$version}";

        try {
            return Cache::remember(
                $cacheKey,
                now()->addHours(self::CACHE_TTL_HOURS),
                fn (): array => $this->buildIndex($resolvedLocale, $version),
            );
        } catch (Throwable) {
            return $this->buildIndex($resolvedLocale, $version);
        }
    }

    /**
     * Compute a lightweight fingerprint from documentation blade views and locale files.
     */
    public function resolveVersion(string $locale): string
    {
        $latestMtime = 0;
        $fileCount = 0;

        $docsPath = resource_path('views/filament/pages/documentation');
        if (File::isDirectory($docsPath)) {
            foreach (File::allFiles($docsPath) as $file) {
                $fileCount++;
                $mtime = $file->getMTime();
                if ($mtime > $latestMtime) {
                    $latestMtime = $mtime;
                }
            }
        }

        $permissionsDataPath = app_path('Services/Documentation/PermissionsDocumentationData.php');

        $extraPaths = [
            app_path('Filament/Pages/SystemDocumentationPage.php'),
            $permissionsDataPath,
            lang_path("{$locale}/documentation.php"),
        ];

        foreach ($extraPaths as $path) {
            if (File::isFile($path)) {
                $fileCount++;
                $mtime = File::lastModified($path);
                if ($mtime > $latestMtime) {
                    $latestMtime = $mtime;
                }
            }
        }

        $dataFingerprint = File::isFile($permissionsDataPath)
            ? substr((string) hash_file('sha256', $permissionsDataPath), 0, 12)
            : 'none';

        return "{$fileCount}-{$latestMtime}-{$dataFingerprint}";
    }

    /**
     * @return array{version: string, items: array<int, array{g: string, s: ?string, a: ?string, gt: string, st: ?string, t: string, b: string}>}
     */
    private function buildIndex(string $locale, string $version): array
    {
        $previousLocale = app()->getLocale();
        if ($previousLocale !== $locale) {
            app()->setLocale($locale);
        }

        try {
            $groups = SystemDocumentationPage::getDocumentationGroups();
            $items = [];
            $seen = [];

            foreach ($groups as $groupKey => $groupData) {
                $groupTitle = $this->cleanText((string) ($groupData['title'] ?? $groupKey));
                $hasDetailedGuide = ! empty($groupData['has_detailed_guide']) && ! empty($groupData['view']);

                if (! $hasDetailedGuide) {
                    $resourceNames = collect($groupData['resources'] ?? [])
                        ->pluck('name')
                        ->filter()
                        ->map(fn ($name): string => $this->cleanText((string) $name))
                        ->implode(' — ');

                    $items[] = [
                        'g' => (string) $groupKey,
                        's' => null,
                        'a' => null,
                        'gt' => $groupTitle,
                        'st' => null,
                        't' => $groupTitle,
                        'b' => $this->truncate($resourceNames, self::MAX_BODY_LENGTH),
                    ];

                    continue;
                }

                $viewName = (string) $groupData['view'];
                $subKeys = $this->extractSubKeysFromView($viewName);
                $subVariants = array_merge([null], $subKeys);

                foreach ($subVariants as $subKey) {
                    $html = $this->renderGuideHtml($viewName, $groups, (string) $groupKey, $subKey, $groupData);
                    if ($html === null) {
                        continue;
                    }

                    $extracted = $this->extractSectionsFromHtml($html, (string) $groupKey, $subKey, $groupTitle);
                    foreach ($extracted as $entry) {
                        $dedupeKey = implode('|', [
                            $entry['g'],
                            $entry['s'] ?? '',
                            $entry['a'] ?? '',
                            $entry['t'],
                        ]);

                        if (isset($seen[$dedupeKey])) {
                            continue;
                        }

                        $seen[$dedupeKey] = true;
                        $items[] = $entry;
                    }
                }
            }

            return [
                'version' => $version,
                'items' => $items,
            ];
        } finally {
            if (app()->getLocale() !== $previousLocale) {
                app()->setLocale($previousLocale);
            }
        }
    }

    /**
     * Discover all setSub('...') variants declared inside a documentation blade file.
     *
     * @return array<int, string>
     */
    private function extractSubKeysFromView(string $viewName): array
    {
        $relativePath = str_replace('.', DIRECTORY_SEPARATOR, $viewName).'.blade.php';
        $fullPath = resource_path('views'.DIRECTORY_SEPARATOR.$relativePath);

        if (! File::isFile($fullPath)) {
            return [];
        }

        $raw = File::get($fullPath);
        if (! preg_match_all("/setSub\\('([^']+)'\\)/", $raw, $matches)) {
            return [];
        }

        return array_values(array_unique(array_filter($matches[1])));
    }

    /**
     * @param  array<string, array<string, mixed>>  $groups
     * @param  array<string, mixed>  $groupData
     */
    private function renderGuideHtml(
        string $viewName,
        array $groups,
        string $groupKey,
        ?string $subKey,
        array $groupData,
    ): ?string {
        try {
            return view($viewName, [
                'groups' => $groups,
                'activeGroup' => $groupKey,
                'activeSub' => $subKey,
                'current' => $groupData,
            ])->render();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Parse rendered HTML into searchable section entries.
     *
     * @return array<int, array{g: string, s: ?string, a: ?string, gt: string, st: ?string, t: string, b: string}>
     */
    private function extractSectionsFromHtml(
        string $html,
        string $groupKey,
        ?string $subKey,
        string $groupTitle,
    ): array {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $previousErrors = libxml_use_internal_errors(true);

        try {
            $loaded = $dom->loadHTML(
                '<?xml encoding="utf-8" ?><body>'.$html.'</body>',
                LIBXML_NOERROR | LIBXML_NOWARNING,
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }

        if (! $loaded) {
            return [];
        }

        $xpath = new DOMXPath($dom);

        // Remove non-content nodes (styles, scripts, embedded SVG diagrams, videos, side TOCs)
        foreach ($xpath->query('//style|//script|//svg|//video|//aside') ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }

        $subTitle = $this->resolveSubTitle($xpath, $subKey, $groupTitle);
        $sections = $xpath->query('//section[@id]');
        $entries = [];

        if ($sections !== false && $sections->length > 0) {
            foreach ($sections as $section) {
                if (! $section instanceof DOMElement) {
                    continue;
                }

                $anchor = trim($section->getAttribute('id'));
                if ($anchor === '') {
                    continue;
                }

                $titleNode = $xpath->query('.//h1|.//h2|.//h3|.//h4', $section)?->item(0);
                $title = $titleNode ? $this->cleanText($titleNode->textContent) : '';
                $fullText = $this->cleanText($section->textContent);

                if ($title === '' && $fullText === '') {
                    continue;
                }

                if ($title === '') {
                    $title = $subTitle ?: $groupTitle;
                }

                // Avoid repeating the title at the beginning of the body snippet
                $body = $fullText;
                if ($title !== '' && str_starts_with($body, $title)) {
                    $body = ltrim(mb_substr($body, mb_strlen($title)));
                }

                $entries[] = [
                    'g' => $groupKey,
                    's' => $subKey,
                    'a' => $anchor,
                    'gt' => $groupTitle,
                    'st' => $subTitle,
                    't' => $this->truncate($title, 140),
                    'b' => $this->truncate($body, self::MAX_BODY_LENGTH),
                ];
            }
        }

        if ($entries === []) {
            $bodyNode = $dom->getElementsByTagName('body')->item(0);
            $fallbackText = $bodyNode ? $this->cleanText($bodyNode->textContent) : '';

            if ($fallbackText !== '') {
                $headingNode = $xpath->query('//h1|//h2|//h3')?->item(0);
                $title = $headingNode ? $this->cleanText($headingNode->textContent) : ($subTitle ?: $groupTitle);

                $entries[] = [
                    'g' => $groupKey,
                    's' => $subKey,
                    'a' => null,
                    'gt' => $groupTitle,
                    'st' => $subTitle,
                    't' => $this->truncate($title ?: $groupTitle, 140),
                    'b' => $this->truncate($fallbackText, self::MAX_BODY_LENGTH),
                ];
            }
        }

        return $entries;
    }

    private function resolveSubTitle(DOMXPath $xpath, ?string $subKey, string $groupTitle): ?string
    {
        if ($subKey === null) {
            return null;
        }

        $candidates = [
            "//*[contains(concat(' ', normalize-space(@class), ' '), ' carnet-sub-tab-pill ') and contains(concat(' ', normalize-space(@class), ' '), ' active ')]",
            "//*[contains(concat(' ', normalize-space(@class), ' '), ' carnet-title-text ')]//h3",
            '//h1|//h2',
        ];

        foreach ($candidates as $query) {
            $node = $xpath->query($query)?->item(0);
            if (! $node) {
                continue;
            }

            $text = $this->cleanText($node->textContent);
            if ($text !== '' && $text !== $groupTitle) {
                return $this->truncate($text, 90);
            }
        }

        return $subKey;
    }

    private function cleanText(string $text): string
    {
        $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $normalized = preg_replace('/\s+/u', ' ', $decoded) ?? $decoded;

        return trim($normalized);
    }

    private function truncate(string $text, int $limit): string
    {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $limit - 1)).'…';
    }
}
