<?php
declare(strict_types=1);

/**
 * Child-process probe for which products and categories the search lists.
 *
 * The fake core returns the product-list conditions under the alias `p`. The fake database hides the
 * unlisted products only when a query carries those conditions with their values in the right places,
 * and refuses a product query that reads the product table more than once or looks up categories.
 * The products hidden together with their category come from one separate query; the core
 * "hidden-list-fails" answers that query with a database error, "hidden-list-full" with exactly
 * 50,000 products and "hidden-list-over" with one more.
 * Hidden categories work the same way with the condition of the shop sidebar.
 *
 * Usage: php tests/support/catalog-visibility-probe.php <core> <operation> [products]
 *   <core>:      ready | hidden-list-fails | hidden-list-full | hidden-list-over | category-rule-only | without-listing
 *   <operation>: dropdown | page | match | categories | categories-page | categories-match | two-sites
 *   [products]:  "unlisted" leaves only the products the storefront does not list
 */

namespace YangSheep\Ecommerce\Models {
    if (in_array($argv[1] ?? '', ['ready', 'hidden-list-fails', 'hidden-list-full', 'hidden-list-over'], true)) {
        final class YSProduct
        {
            /** @var list<mixed> */
            public static array $asked = [];

            /** @return array{where:list<string>,values:list<mixed>,join:string} */
            public static function frontend_catalog_parts(array $filters, array $context): array
            {
                self::$asked[] = [$filters, $context];
                return [
                    'where' => ['p.status = %s', '(p.publish_at IS NULL OR p.publish_at <= %s)', YSCategory::browsable_product_sql('p')],
                    'values' => ['publish', '2026-12-22 12:00:00'],
                    'join' => 'INNER JOIN wp_listing l ON l.product_id = p.id',
                ];
            }
        }
    }
    if ('without-listing' !== ($argv[1] ?? '')) {
        final class YSCategory
        {
            public static function listable_sql(string $alias = ''): string
            {
                return 'is_active = 1 AND is_hidden = 0';
            }

            public static function product_hiding_sql(string $alias = ''): string
            {
                return "{$alias}.is_active = 1 AND {$alias}.is_hidden = 1 AND {$alias}.hide_products = 1";
            }

            public static function browsable_product_sql(string $alias = 'p'): string
            {
                return "NOT ( EXISTS ( SELECT 1 FROM wp_ys_ec_product_categories k WHERE k.product_id = {$alias}.id ) )";
            }
        }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSCategory;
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
    $products_from = 'FROM wp_ys_ec_products p';
    $listing_join = ' INNER JOIN wp_listing l ON l.product_id = p.id';
    $hidden_ids = range(902, ['hidden-list-full' => 50901, 'hidden-list-over' => 50902][$argv[1]] ?? 902);
    $hidden_list = 'p.id NOT IN (' . implode(',', $hidden_ids) . ')';
    $category_rule = in_array($argv[1], ['ready', 'hidden-list-full'], true) ? $hidden_list : (class_exists(YSCategory::class, false) ? YSCategory::browsable_product_sql('p') : '');
    $listing_where = "CASE WHEN p.status = 'publish' AND (p.publish_at IS NULL OR p.publish_at <= '2026-12-22 12:00:00') AND {$category_rule} THEN 1 ELSE 0 END = 1";
    $hidden_queries = 0;
    $GLOBALS['wpdb']->getColHandler = static function (string $sql, YSSsFakeWpdb $database) use ($argv, &$hidden_ids, &$hidden_queries): array {
        ++$hidden_queries;
        $sql = str_replace('wp_2_', 'wp_', $sql);
        $expected = 'SELECT p.id FROM ( SELECT DISTINCT pc.product_id AS id FROM wp_ys_ec_categories c'
            . ' INNER JOIN wp_ys_ec_product_categories pc ON pc.category_id = c.id'
            . ' WHERE ' . YSCategory::product_hiding_sql('c') . ' ) p WHERE NOT ( ' . YSCategory::browsable_product_sql('p') . ' ) LIMIT 50001';
        if ($expected !== trim((string) preg_replace('/\s+/', ' ', $sql))) {
            throw new RuntimeException('Unexpected hidden product query: ' . $sql);
        }
        $fails = 'hidden-list-fails' === $argv[1];
        $database->last_error = $fails ? 'simulated read error' : '';
        return $fails ? [] : array_map('strval', $hidden_ids);
    };
    // Category 1 holds all three products, 2 is hidden and holds the hidden one, 3 holds the one not on sale yet.
    $category_rows = [1 => 'Nova', 2 => 'Nova hidden', 3 => 'Nova coming soon'];
    $count_queries = [];
    $category_answer = static function (string $sql) use ($category_rows, $listing_join, $listing_where, &$count_queries): array {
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
        if (1 !== preg_match('/FROM wp_ys_ec_product_categories pc(.*?) WHERE pc\.category_id IN \(([\d,]+)\)(.*?) GROUP BY pc\.category_id$/', $sql, $match)) {
            return [];
        }
        $count_queries[] = $match[2];
        $listed = " INNER JOIN wp_ys_ec_products p ON p.id = pc.product_id{$listing_join} AND {$listing_where}" === $match[1] . $match[3];
        if (!$listed && '' !== $match[1] . $match[3]) {
            throw new RuntimeException('Unexpected category count query: ' . $sql);
        }
        $counts = $listed ? [1 => 1] : [1 => 3, 2 => 1, 3 => 1];
        $rows = [];
        foreach (array_intersect_key($counts, array_flip(explode(',', $match[2]))) as $id => $count) {
            $rows[] = ['category_id' => (string) $id, 'c' => (string) $count];
        }
        return $rows;
    };
    // What the database answers: every search condition has to be there, and the product-list conditions decide who is left.
    $product_queries = [];
    $listed = static function (string $sql) use ($titles, $products_from, $listing_join, &$listing_where, &$hidden_ids, &$product_queries): array {
        $sql = trim((string) preg_replace('/\s+/', ' ', $sql));
        $product_queries[] = $sql;
        $search = "WHERE p.status = 'publish' AND ( p.title LIKE '%nova%' OR p.sku LIKE '%nova%' OR p.slug LIKE '%nova%' ) AND p.slug NOT IN ('old-nova') AND p.id NOT IN (55)";
        if (1 !== substr_count($sql, 'wp_ys_ec_products') || !str_contains($sql, $search)) {
            throw new RuntimeException('Unexpected product query: ' . $sql);
        }
        if (str_contains($sql, "{$products_from}{$listing_join} {$search} AND {$listing_where}")) {
            return array_diff_key($titles, [901 => true], array_flip($hidden_ids));
        }
        if (!str_contains($sql, "{$products_from} {$search}")) {
            throw new RuntimeException('Unexpected product source: ' . $sql);
        }
        return $titles;
    };
    $GLOBALS['wpdb']->getVarHandler = static fn (string $sql): int => str_contains($sql, 'COUNT(*)') ? count($listed($sql)) : 0;
    $GLOBALS['wpdb']->getResultsHandler = static function (string $sql) use ($listed, $category_answer, $categories): array {
        $sql = str_replace('wp_2_', 'wp_', $sql);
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
        $result = ['match' => YSSsSearchService::has_product_match('nova'), 'count_queries' => $count_queries, 'product_queries' => $product_queries];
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
        if ('two-sites' === $argv[2]) {
            // The second site of the network hides no product.
            $GLOBALS['wpdb']->prefix = 'wp_2_';
            $hidden_ids = [];
            $listing_where = str_replace($hidden_list, '1 = 1', $listing_where);
            $result['second_site'] = array_column(YSSsSearchService::search('nova')['groups'][0]['items'] ?? [], 'title');
        }
    }
    $result['hidden_queries'] = $hidden_queries;
    $result['asked'] = class_exists(YSProduct::class, false) ? YSProduct::$asked : [];
    echo json_encode($result, JSON_THROW_ON_ERROR);
}
