<?php
declare(strict_types=1);

/**
 * Product prices in the dropdown and on the results page read the same as on the YS CART product
 * page: "$" followed by the core amount format. The previous format stays only as the fallback for
 * a core without that formatter.
 */

/** @return array{dropdown:list<list<string>>,page:list<list<string>>,formatted:int} */
function ysss_price_probe(string ...$arguments): array
{
    $process = proc_open(
        [PHP_BINARY, '-n', dirname(__DIR__) . '/support/price-format-probe.php', ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the price probe');
    }
    $output = (string) stream_get_contents($pipes[1]);
    $errors = (string) stream_get_contents($pipes[2]);
    $status = proc_close($process);
    $decoded = json_decode($output, true);
    if (0 !== $status || !is_array($decoded)) {
        throw new RuntimeException('Price probe failed: ' . $output . $errors);
    }
    return $decoded;
}

ysss_test('prices use the core amount format with a dollar sign, like the product page', static function (): void {
    $result = ysss_price_probe('ready', 'TWD');
    $expected = [['$926', '$1,026'], ['$30', '']];
    ysss_assert_same($expected, $result['dropdown']);
    ysss_assert_same($expected, $result['page']);
});

ysss_test('prices keep the decimals of the store currency', static function (): void {
    $result = ysss_price_probe('ready', 'USD');
    $expected = [['$925.50', '$1,025.50'], ['$30.00', '']];
    ysss_assert_same($expected, $result['dropdown']);
    ysss_assert_same($expected, $result['page']);
});

ysss_test('a core without the amount format keeps the previous price text', static function (): void {
    foreach (['no-class', 'no-method', 'throws'] as $core) {
        $twd = ysss_price_probe($core, 'TWD');
        ysss_assert_same([['NT$926', 'NT$1,026'], ['NT$30', '']], $twd['dropdown'], "{$core} TWD dropdown");
        ysss_assert_same([['NT$926', 'NT$1,026'], ['NT$30', '']], $twd['page'], "{$core} TWD results page");
        $usd = ysss_price_probe($core, 'USD');
        ysss_assert_same([['$926', '$1,026'], ['$30', '']], $usd['dropdown'], "{$core} USD dropdown");
    }
});

ysss_test('a core that formats whole numbers only keeps the rounding of its own product list', static function (): void {
    foreach (['TWD', 'USD'] as $currency) {
        $result = ysss_price_probe('before-3.0.2', $currency);
        $expected = [['$926', '$1,026'], ['$30', '']];
        ysss_assert_same($expected, $result['dropdown'], "{$currency} dropdown");
        ysss_assert_same($expected, $result['page'], "{$currency} results page");
    }
});

ysss_test('hidden prices stay empty and are not formatted', static function (): void {
    $result = ysss_price_probe('ready', 'TWD', 'hide-price');
    ysss_assert_same([['', ''], ['', '']], $result['dropdown']);
    ysss_assert_same([['', ''], ['', '']], $result['page']);
    ysss_assert_same(0, $result['formatted']);
});
