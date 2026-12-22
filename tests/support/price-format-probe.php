<?php
declare(strict_types=1);

/**
 * Child-process probe for the product prices a shopper sees in the dropdown and on the results page.
 *
 * It runs in its own process because the YS CART core classes it declares must not leak into the
 * other suites, which cover a site whose core has no price formatter.
 *
 * Usage: php tests/support/price-format-probe.php <core> <currency> [hide-price]
 *   <core>: ready | before-3.0.2 | no-class | no-method | throws
 */

namespace YangSheep\Ecommerce\Settings {
    final class YSSettingsRepository
    {
        public static function get(string $key, mixed $default = null): mixed
        {
            return 'currency' === $key ? $GLOBALS['argv'][2] : $default;
        }
    }
}

namespace YangSheep\Ecommerce\Utils {
    // Same contract as the core formatter: number only, with the decimals of the store currency.
    $GLOBALS['ysss_probe_formatted'] = 0;
    if ('ready' === $argv[1]) {
        final class YSPriceHelper
        {
            public static function format(mixed $amount): string
            {
                ++$GLOBALS['ysss_probe_formatted'];
                return number_format((float) $amount, self::currency_decimals($GLOBALS['argv'][2]));
            }

            public static function currency_decimals(string $currency): int
            {
                return 'TWD' === $currency ? 0 : 2;
            }
        }
    } elseif ('before-3.0.2' === $argv[1]) {
        // Whole numbers only, and the rounding setting of the store (down by default) decides which one.
        final class YSPriceHelper
        {
            public static function format(float|int $amount): string
            {
                return number_format((int) floor((float) $amount));
            }
        }
    } elseif ('no-method' === $argv[1]) {
        final class YSPriceHelper
        {
        }
    } elseif ('throws' === $argv[1]) {
        final class YSPriceHelper
        {
            public static function format(mixed $amount): string
            {
                throw new \RuntimeException('settings table is unavailable');
            }

            public static function currency_decimals(string $currency): int
            {
                return 0;
            }
        }
    }
}

namespace {
    use YangSheep\SmartSearch\Database\YSSsSettings;
    use YangSheep\SmartSearch\Services\YSSsSearchService;

    require dirname(__DIR__) . '/bootstrap.php';

    $settings = YSSsSettings::defaults();
    $settings['group_order'] = ['products'];
    $settings['products']['show_price'] = !in_array('hide-price', $argv, true);
    YSSsWpFake::$options[YSSsSettings::OPTION] = $settings;
    $GLOBALS['wpdb']->getVarHandler = static fn (string $sql): int => str_contains($sql, 'COUNT(*)') ? 2 : 0;
    $GLOBALS['wpdb']->getResultsHandler = static fn (string $sql): array => str_contains($sql, 'FROM wp_ys_ec_products') ? [
        ['id' => 1, 'title' => 'Nova A', 'slug' => 'nova-a', 'sku' => 'A', 'price' => '1025.50', 'sale_price' => '925.50', 'image_url' => ''],
        ['id' => 2, 'title' => 'Nova B', 'slug' => 'nova-b', 'sku' => 'B', 'price' => '30.00', 'sale_price' => '0.00', 'image_url' => ''],
    ] : [];

    $prices = static fn (array $result): array => array_map(
        static fn (array $item): array => [$item['price'], $item['price_original']],
        $result['groups'][0]['items'] ?? []
    );
    echo json_encode([
        'dropdown' => $prices(YSSsSearchService::search('nova')),
        'page' => $prices(YSSsSearchService::search_page('nova')),
        'formatted' => $GLOBALS['ysss_probe_formatted'],
    ], JSON_THROW_ON_ERROR);
}
