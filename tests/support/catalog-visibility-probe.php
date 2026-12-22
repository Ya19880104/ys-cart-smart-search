<?php
declare(strict_types=1);

/**
 * Child-process probe for which products and categories the search lists.
 *
 * The fake core returns the product-list conditions under the alias `p`. The fake database hides the
 * unlisted products only when a query carries those conditions with their values in the right places.
 * Hidden categories work the same way with the condition of the shop sidebar.
 *
 * Usage: php tests/support/catalog-visibility-probe.php <core> <operation> [products]
 *   <core>:      ready | category-rule-only | without-listing
 *   <operation>: dropdown | page | match | categories | categories-page | categories-match
 *   [products]:  "unlisted" leaves only the products the storefront does not list
 */

namespace YangSheep\Ecommerce\Models {
    if ('ready' === ($argv[1] ?? '')) {
        final class YSProduct
        {
            /** @var list<mixed> */
            public static array $asked = [];

            /** @return array{where:list<string>,values:list<mixed>,join:string} */
            public static function frontend_catalog_parts(array $filters, array $context): array
            {
                self::$asked[] = [$filters, $context];
                return [
                    'where' => ['p.status = %s', '(p.publish_at IS NULL OR p.publish_at <= %s)', 'NOT ( p.id IN ( 902 ) )'],
                    'values' => ['publish', '2026-12-22 12:00:00'],
                    'join' => 'INNER JOIN wp_listing l ON l.product_id = p.id',
                ];
            }
        }
    }
    if (in_array($argv[1] ?? '', ['ready', 'category-rule-only'], true)) {
        final class YSCategory
        {
            public static function listable_sql(string $alias = ''): string
            {
                return 'is_active = 1 AND is_hidden = 0';
            }
        }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSProduct;
    use YangSheep\SmartSearch\Database\YSSsSettings;
    use YangSheep\SmartSearch\Services\YSSsSearchService;

    require dirname(__DIR__) . '/bootstrap.php';

    $settings = YSSsSettings::defaults();
    $categories = str_starts_with($argv[2], 'categories');
    $settings['group_order'] = [$categories ? 'categories' : 'products'];
    $settings['products']['exclude'] = '55 old-nova';
    YSSsWpFake::$options[YSSsSettings::OPTION] = $settings;

    $titles = [900 => 'Nova', 901 => 'Nova, not on sale yet', 902 => 'Nova in a hidden category'];
    if ('unlisted' === ($argv[3] ?? '')) {
        unset($titles[900]);
    }
    define('YSSS_PROBE_LISTING', "IN ( SELECT p.id FROM wp_ys_ec_products p INNER JOIN wp_listing l ON l.product_id = p.id"
        . " WHERE p.status = 'publish' AND (p.publish_at IS NULL OR p.publish_at <= '2026-12-22 12:00:00') AND NOT ( p.id IN ( 902 ) ) )");
    // Category 1 holds all three products, 2 is hidden and holds the hidden one, 3 holds the one not on sale yet.
    $category_rows = [1 => 'Nova', 2 => 'Nova hidden', 3 => 'Nova coming soon'];
    $count_queries = [];
    $category_answer = static function (string $sql) use ($category_rows, &$count_queries): array {
        $sql = (string) preg_replace('/\s+/', ' ', $sql);
        if (str_contains($sql, 'FROM wp_ys_ec_categories')) {
            if (!str_contains($sql, "WHERE is_active = 1 AND ") || !str_contains($sql, "name LIKE '%nova%'")) {
                throw new RuntimeException('Unexpected category query: ' . $sql);
            }
            $rows = str_contains($sql, "WHERE is_active = 1 AND is_hidden = 0 AND name LIKE '%nova%'")
                ? array_diff_key($category_rows, [2 => true])
                : $category_rows;
            return array_map(static fn (int $id, string $name): array => ['id' => (string) $id, 'name' => $name, 'slug' => "nova-c{$id}"], array_keys($rows), $rows);
        }
        if (1 !== preg_match('/FROM wp_ys_ec_product_categories WHERE category_id IN \(([\d,]+)\)(.*?) GROUP BY category_id$/', $sql, $match)) {
            return [];
        }
        $count_queries[] = $match[1];
        $counts = ' AND product_id ' . YSSS_PROBE_LISTING === $match[2] ? [1 => 1] : [1 => 3, 2 => 1, 3 => 1];
        $rows = [];
        foreach (array_intersect_key($counts, array_flip(explode(',', $match[1]))) as $id => $count) {
            $rows[] = ['category_id' => (string) $id, 'c' => (string) $count];
        }
        return $rows;
    };
    // What the database answers: every search condition has to be there, and the product-list conditions decide who is left.
    $listed = static function (string $sql) use ($titles): array {
        $search = "( title LIKE '%nova%' OR sku LIKE '%nova%' OR slug LIKE '%nova%' ) AND slug NOT IN ('old-nova') AND id NOT IN (55)";
        if (!str_contains($sql, "WHERE status = 'publish' AND " . $search)) {
            throw new RuntimeException('Unexpected product query: ' . $sql);
        }
        $listing = 'id ' . YSSS_PROBE_LISTING;
        return str_contains((string) preg_replace('/\s+/', ' ', $sql), $search . ' AND ' . $listing)
            ? array_intersect_key($titles, [900 => true])
            : $titles;
    };
    $GLOBALS['wpdb']->getVarHandler = static fn (string $sql): int => str_contains($sql, 'COUNT(*)') ? count($listed($sql)) : 0;
    $GLOBALS['wpdb']->getResultsHandler = static function (string $sql) use ($listed, $category_answer, $categories): array {
        if ($categories) {
            return $category_answer($sql);
        }
        if (!str_contains($sql, 'FROM wp_ys_ec_products')) {
            return [];
        }
        $rows = [];
        foreach ($listed($sql) as $id => $title) {
            $rows[] = ['id' => (string) $id, 'title' => $title, 'slug' => "nova-{$id}", 'sku' => '', 'price' => '100.00', 'sale_price' => null, 'image_url' => ''];
        }
        return $rows;
    };

    if (str_ends_with($argv[2], 'match')) {
        $result = ['match' => YSSsSearchService::has_product_match('nova'), 'count_queries' => $count_queries];
    } elseif ($categories) {
        $found = 'categories-page' === $argv[2] ? YSSsSearchService::search_page('nova') : YSSsSearchService::search('nova');
        $result = [
            'categories' => array_column($found['groups'][0]['items'] ?? [], 'count', 'title'),
            'count_queries' => $count_queries,
        ];
    } else {
        $found = 'page' === $argv[2] ? YSSsSearchService::search_page('nova') : YSSsSearchService::search('nova');
        $result = [
            'titles' => array_column($found['groups'][0]['items'] ?? [], 'title'),
            'total' => $found['products_total'],
        ];
    }
    $result['asked'] = class_exists(YSProduct::class, false) ? YSProduct::$asked : [];
    echo json_encode($result, JSON_THROW_ON_ERROR);
}
