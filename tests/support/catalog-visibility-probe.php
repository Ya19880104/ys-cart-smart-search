<?php
declare(strict_types=1);

/**
 * Child-process probe for which products the search lists.
 *
 * The fake core returns the product-list conditions under the alias `p`. The fake database hides the
 * unlisted products only when a query carries those conditions with their values in the right places.
 *
 * Usage: php tests/support/catalog-visibility-probe.php <core> <operation> [products]
 *   <core>:      ready | without-listing
 *   <operation>: dropdown | page | match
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
}

namespace {
    use YangSheep\Ecommerce\Models\YSProduct;
    use YangSheep\SmartSearch\Database\YSSsSettings;
    use YangSheep\SmartSearch\Services\YSSsSearchService;

    require dirname(__DIR__) . '/bootstrap.php';

    $settings = YSSsSettings::defaults();
    $settings['group_order'] = ['products'];
    $settings['products']['exclude'] = '55 old-nova';
    YSSsWpFake::$options[YSSsSettings::OPTION] = $settings;

    $titles = [900 => 'Nova', 901 => 'Nova, not on sale yet', 902 => 'Nova in a hidden category'];
    if ('unlisted' === ($argv[3] ?? '')) {
        unset($titles[900]);
    }
    // What the database answers: every search condition has to be there, and the product-list conditions decide who is left.
    $listed = static function (string $sql) use ($titles): array {
        $search = "( title LIKE '%nova%' OR sku LIKE '%nova%' OR slug LIKE '%nova%' ) AND slug NOT IN ('old-nova') AND id NOT IN (55)";
        if (!str_contains($sql, "WHERE status = 'publish' AND " . $search)) {
            throw new RuntimeException('Unexpected product query: ' . $sql);
        }
        $listing = "id IN ( SELECT p.id FROM wp_ys_ec_products p INNER JOIN wp_listing l ON l.product_id = p.id"
            . " WHERE p.status = 'publish' AND (p.publish_at IS NULL OR p.publish_at <= '2026-12-22 12:00:00') AND NOT ( p.id IN ( 902 ) ) )";
        return str_contains((string) preg_replace('/\s+/', ' ', $sql), $search . ' AND ' . $listing)
            ? array_intersect_key($titles, [900 => true])
            : $titles;
    };
    $GLOBALS['wpdb']->getVarHandler = static fn (string $sql): int => str_contains($sql, 'COUNT(*)') ? count($listed($sql)) : 0;
    $GLOBALS['wpdb']->getResultsHandler = static function (string $sql) use ($listed): array {
        if (!str_contains($sql, 'FROM wp_ys_ec_products')) {
            return [];
        }
        $rows = [];
        foreach ($listed($sql) as $id => $title) {
            $rows[] = ['id' => (string) $id, 'title' => $title, 'slug' => "nova-{$id}", 'sku' => '', 'price' => '100.00', 'sale_price' => null, 'image_url' => ''];
        }
        return $rows;
    };

    if ('match' === $argv[2]) {
        $result = ['match' => YSSsSearchService::has_product_match('nova')];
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
