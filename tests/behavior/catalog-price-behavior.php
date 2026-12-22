<?php
declare(strict_types=1);

/**
 * Product prices follow the YS CART product list: the sale price only inside its period, automatic
 * discounts, and a price range for products with options. The core catalog is asked once per 50
 * products, never once per product.
 */

/** @return array<string,mixed> */
function ysss_catalog_price_probe(string ...$arguments): array
{
    $process = proc_open(
        [PHP_BINARY, '-n', dirname(__DIR__) . '/support/catalog-price-probe.php', ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the catalog price probe');
    }
    $output = (string) stream_get_contents($pipes[1]);
    $errors = (string) stream_get_contents($pipes[2]);
    $status = proc_close($process);
    $decoded = json_decode($output, true);
    if (0 !== $status || !is_array($decoded)) {
        throw new RuntimeException('Catalog price probe failed: ' . $output . $errors);
    }
    return $decoded;
}

ysss_test('dropdown and results page show the same prices as the product list', static function (): void {
    $expected = [
        1 => ['$1,000', ''],
        2 => ['$800', '$1,000'],
        3 => ['$900', '$1,000'],
        4 => ['$90 ~ $300', ''],
        5 => ['$250', ''],
        6 => ['', ''],
        7 => ['$1,280 起', ''],
        8 => ['$400', '$500'],
        9 => ['$0', ''],
        10 => ['$0', '$1,000'],
        11 => ['$120', ''],
    ];
    foreach (['dropdown', 'page'] as $operation) {
        $result = ysss_catalog_price_probe('ready', $operation);
        foreach ($expected as $id => $price) {
            ysss_assert_same($price, $result['prices'][$id - 1] ?? null, "{$operation} product {$id}");
        }
        ysss_assert_same([11], $result['batches'], "{$operation} catalog reads");
    }
});

ysss_test('combo products show the combo price of the core and never zero', static function (): void {
    foreach (['dropdown', 'page'] as $operation) {
        $result = ysss_catalog_price_probe('ready', $operation, 'kits');
        ysss_assert_same([['$380', ''], ['$380 起', ''], ['', ''], ['$400', '$500']], $result['prices'], $operation);
        ysss_assert_same([4], $result['batches'], "{$operation} catalog reads");
    }
});

ysss_test('a product without a sale price never shows a struck-through price', static function (): void {
    ysss_assert_same([['$99', ''], ['$99', '']], ysss_catalog_price_probe('ready', 'dropdown', 'no-sale')['prices']);
});

ysss_test('a full results page asks the core catalog in batches of fifty', static function (): void {
    $result = ysss_catalog_price_probe('ready', 'page', '60');
    ysss_assert_same([50, 10], $result['batches']);
    ysss_assert_same(array_fill(0, 60, ['$1,000', '']), $result['prices']);
});

ysss_test('a core before 3.0 still decides the sale period and the option range', static function (): void {
    $result = ysss_catalog_price_probe('before-3.0', 'dropdown');
    ysss_assert_same(['$1,000', ''], $result['prices'][0]);
    ysss_assert_same(['$800', '$1,000'], $result['prices'][1]);
    ysss_assert_same(['$100 ~ $300', ''], $result['prices'][3]);
});

ysss_test('an unavailable core catalog keeps the previous price', static function (): void {
    foreach (['error', 'throws'] as $batch) {
        $result = ysss_catalog_price_probe($batch, 'dropdown');
        ysss_assert_same(['$800', '$1,000'], $result['prices'][0], $batch);
        ysss_assert_same(['$1,000', ''], $result['prices'][2], $batch);
    }
});

ysss_test('hidden prices and product-exists checks do not read the core catalog', static function (): void {
    $hidden = ysss_catalog_price_probe('ready', 'hide-price');
    ysss_assert_same(array_fill(0, 11, ['', '']), $hidden['prices']);
    ysss_assert_same([], $hidden['batches']);

    $match = ysss_catalog_price_probe('ready', 'match');
    ysss_assert_same(true, $match['match']);
    ysss_assert_same([], $match['batches']);
});
