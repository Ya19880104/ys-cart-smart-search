<?php
declare(strict_types=1);

/**
 * Child-process probe for product prices that come from the YS CART catalog batch.
 *
 * The fake batch follows the public contract of the core one: at most 50 exact positive integer
 * IDs per call, and products the storefront does not list are left out of the answer.
 *
 * Usage: php tests/support/catalog-price-probe.php <batch> <operation> [count]
 *   <batch>:     ready | before-3.0 | error | throws
 *   <operation>: dropdown | page | hide-price | match
 *   [count]:     repeat the first product this many times under different IDs (page only),
 *                or a named product set: kits | no-sale
 */

namespace YangSheep\Ecommerce\Utils {
    final class YSPriceHelper
    {
        public static function format(mixed $amount): string
        {
            return number_format((float) $amount);
        }

        public static function currency_decimals(string $currency): int
        {
            return 0;
        }
    }
}

namespace YangSheep\Ecommerce\Services\Storefront {
    final class YSApplicationCatalogBatchService
    {
        public const MAX_IDS = 50;

        /** @var list<int> */
        public static array $calls = [];

        /** @return array<string,mixed> */
        public static function fetch(array $ids, string $surface): array
        {
            self::$calls[] = count($ids);
            if ('throws' === $GLOBALS['argv'][1]) {
                throw new \RuntimeException('catalog read failed');
            }
            $exact = array_is_list($ids) && [] === array_filter($ids, static fn (mixed $id): bool => !is_int($id) || $id < 1);
            if ('error' === $GLOBALS['argv'][1] || !$exact || count($ids) > self::MAX_IDS
                || count(array_unique($ids)) !== count($ids)
                || 1 !== preg_match('/\A[a-z][a-z0-9_]{0,31}\z/D', $surface)) {
                return ['ok' => false, 'error' => 'catalog_ids_invalid'];
            }
            $items = [];
            foreach ($ids as $id) {
                $item = $GLOBALS['ysss_probe_products'][$id][1] ?? null;
                if (null === $item) {
                    continue;
                }
                if ('before-3.0' === $GLOBALS['argv'][1]) {
                    unset($item['estimated_price'], $item['display_price_range']);
                }
                $items[] = ['id' => $id] + $item;
            }
            return ['ok' => true, 'items' => $items, 'payload_revision' => ''];
        }
    }
}

namespace {
    use YangSheep\Ecommerce\Services\Storefront\YSApplicationCatalogBatchService;
    use YangSheep\SmartSearch\Database\YSSsSettings;
    use YangSheep\SmartSearch\Services\YSSsSearchService;

    require dirname(__DIR__) . '/bootstrap.php';

    $core = static fn (string $price, ?float $estimated = null, ?array $range = null, string $type = 'simple'): array => [
        'subtype' => $type,
        'is_variable' => 'variable' === $type,
        'price' => $price,
        'estimated_price' => $estimated,
        'display_price_range' => null === $range ? null : ['min' => $range[0], 'max' => $range[1]],
    ];
    // id => [[price, sale_price] of the product row, what the core catalog answers (null = nothing)]
    $products = [
        1 => [['1000.00', '800.00'], $core('$1,000')],                                         // sale has not started, or is over
        2 => [['1000.00', '800.00'], $core('$800')],                                           // on sale now
        3 => [['1000.00', null], $core('$1,000', 900.0)],                                      // automatic discount
        4 => [['0.00', null], $core('$100 ~ $300', null, [90.0, 300.0], 'variable')],          // options at different prices
        5 => [['999.00', null], $core('$250', null, [250.0, 250.0], 'variable')],              // options at one price
        6 => [['0.00', null], $core('', null, null, 'variable')],                              // options without a price
        7 => [[null, null], $core('$1,280 起', null, null, 'kit')],                             // combo product
        8 => [['500.00', '400.00'], null],                                                     // missing from the core answer
        9 => [['0.00', null], $core('')],                                                      // free product
        10 => [['1000.00', null], $core('$1,000', 0.0)],                                       // discounted to zero
        11 => [['100.00', '120.00'], $core('$120')],                                           // sale price above the regular price
    ];
    if ('kits' === ($argv[3] ?? '')) {
        // Combo products have no price of their own: the core answers the combo price, or nothing when the combo is off.
        $products = [
            1 => [[null, null], $core('$380', null, null, 'kit')],                             // every item is fixed
            2 => [[null, null], $core('$380 起', null, null, 'kit')],                          // the shopper picks options or extras
            3 => [[null, null], $core('', null, null, 'kit')],                                 // combo switched off
            4 => [['500.00', '400.00'], $core('$400')],                                        // regular product that is also sold in a set
        ];
    } elseif ('no-sale' === ($argv[3] ?? '')) {
        $products = [1 => [['99.50', null], $core('$99')], 2 => [['99.50', '0.00'], $core('$99')]];
    } elseif (isset($argv[3])) {
        $products = array_combine(range(1, (int) $argv[3]), array_fill(0, (int) $argv[3], $products[1]));
    }
    $GLOBALS['ysss_probe_products'] = $products;

    $settings = YSSsSettings::defaults();
    $settings['group_order'] = ['products'];
    $settings['products']['limit'] = 12;
    $settings['products']['page_limit'] = 60;
    $settings['products']['show_price'] = 'hide-price' !== $argv[2];
    YSSsWpFake::$options[YSSsSettings::OPTION] = $settings;
    $GLOBALS['wpdb']->getVarHandler = static fn (string $sql): int => str_contains($sql, 'COUNT(*)') ? count($products) : 0;
    $GLOBALS['wpdb']->getResultsHandler = static fn (string $sql): array => str_contains($sql, 'FROM wp_ys_ec_products')
        ? array_map(
            static fn (int $id, array $product): array => [
                'id' => (string) $id,
                'title' => "Nova {$id}",
                'slug' => "nova-{$id}",
                'sku' => '',
                'price' => $product[0][0],
                'sale_price' => $product[0][1],
                'image_url' => '',
            ],
            array_keys($products),
            $products
        )
        : [];

    $result = [];
    if ('match' === $argv[2]) {
        $result['match'] = YSSsSearchService::has_product_match('nova');
    } else {
        $found = 'page' === $argv[2] ? YSSsSearchService::search_page('nova') : YSSsSearchService::search('nova');
        foreach ($found['groups'][0]['items'] ?? [] as $item) {
            $result['prices'][] = [$item['price'], $item['price_original']];
        }
    }
    $result['batches'] = YSApplicationCatalogBatchService::$calls;
    echo json_encode($result, JSON_THROW_ON_ERROR);
}
