<?php
declare(strict_types=1);

/**
 * The search lists the same products as the YS CART product list: products before their on-sale time
 * and products hidden together with their category stay out of the dropdown, the results page, its
 * count, and the check that decides whether a popular term is still worth showing.
 *
 * The category group lists the same categories as the shop sidebar, and its numbers count only the
 * products the product list shows. One query counts every category.
 */

/** @return array<string,mixed> */
function ysss_catalog_visibility_probe(string ...$arguments): array
{
    $process = proc_open(
        [PHP_BINARY, '-n', dirname(__DIR__) . '/support/catalog-visibility-probe.php', ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the catalog visibility probe');
    }
    $output = (string) stream_get_contents($pipes[1]);
    $errors = (string) stream_get_contents($pipes[2]);
    $status = proc_close($process);
    $decoded = json_decode($output, true);
    if (0 !== $status || !is_array($decoded)) {
        throw new RuntimeException('Catalog visibility probe failed: ' . $output . $errors);
    }
    return $decoded;
}

ysss_test('dropdown and results page list only the products of the product list', static function (): void {
    foreach (['dropdown', 'page'] as $operation) {
        $result = ysss_catalog_visibility_probe('ready', $operation);
        ysss_assert_same(['Nova'], $result['titles'], "{$operation} products");
        ysss_assert_same(1, $result['total'], "{$operation} total");
        foreach ($result['asked'] as $asked) {
            ysss_assert_same([['status' => 'publish', 'visibility' => 'frontend'], ['status' => 'unscoped']], $asked, "{$operation} listing rule");
        }
    }
});

ysss_test('a term that only matches unlisted products finds nothing', static function (): void {
    foreach (['dropdown', 'page'] as $operation) {
        $result = ysss_catalog_visibility_probe('ready', $operation, 'unlisted');
        ysss_assert_same([], $result['titles'], "{$operation} products");
        ysss_assert_same(0, $result['total'], "{$operation} total");
    }
    ysss_assert_same(false, ysss_catalog_visibility_probe('ready', 'match', 'unlisted')['match'], 'popular term');
    ysss_assert_same(true, ysss_catalog_visibility_probe('ready', 'match')['match'], 'popular term with a listed product');
});

ysss_test('the popular-term check reads the product table once and stops at the first product', static function (): void {
    foreach (['ready', 'without-listing'] as $core) {
        $queries = ysss_catalog_visibility_probe($core, 'match')['product_queries'];
        ysss_assert_same(1, count($queries), "{$core} queries");
        ysss_assert_true(str_ends_with($queries[0], ' LIMIT 1') && !str_contains($queries[0], 'ORDER BY'), "{$core} query: {$queries[0]}");
    }
});

ysss_test('products hidden with their category are looked up once per request', static function (): void {
    foreach (['dropdown', 'page', 'match', 'categories', 'categories-page'] as $operation) {
        ysss_assert_same(1, ysss_catalog_visibility_probe('ready', $operation)['hidden_queries'], $operation);
        ysss_assert_same(0, ysss_catalog_visibility_probe('without-listing', $operation)['hidden_queries'], "{$operation} without the core rule");
    }
});

ysss_test('a failed lookup of hidden products falls back to the core condition instead of listing them', static function (): void {
    foreach (['dropdown', 'page'] as $operation) {
        $result = ysss_catalog_visibility_probe('hidden-list-fails', $operation);
        ysss_assert_same(['Nova'], $result['titles'], "{$operation} products");
        ysss_assert_same(1, $result['total'], "{$operation} total");
    }
    ysss_assert_same(['Nova' => 1, 'Nova coming soon' => 0], ysss_catalog_visibility_probe('hidden-list-fails', 'categories')['categories']);
});

foreach (['hidden-list-full' => 'exactly 50,000 hidden products are left out by number', 'hidden-list-over' => 'more than 50,000 hidden products are left out by the core condition'] as $core => $name) {
    ysss_test("{$name}, with the same products listed", static function () use ($core): void {
        foreach (['dropdown', 'page'] as $operation) {
            $result = ysss_catalog_visibility_probe($core, $operation);
            ysss_assert_same([['Nova'], 1, 1], [$result['titles'], $result['total'], $result['hidden_queries']], $operation);
        }
        ysss_assert_same(['Nova' => 1, 'Nova coming soon' => 0], ysss_catalog_visibility_probe($core, 'categories')['categories']);
    });
}

ysss_test('each site has its own hidden products, and a site without any lists the rest', static function (): void {
    $result = ysss_catalog_visibility_probe('ready', 'two-sites');
    ysss_assert_same([['Nova'], ['Nova', 'Nova in a hidden category'], 2], [$result['titles'], $result['second_site'], $result['hidden_queries']]);
});

ysss_test('the category group leaves out hidden categories and counts only listed products', static function (): void {
    foreach (['categories', 'categories-page'] as $operation) {
        $result = ysss_catalog_visibility_probe('ready', $operation);
        ysss_assert_same(['Nova' => 1, 'Nova coming soon' => 0], $result['categories'], $operation);
        ysss_assert_same(['1,3'], $result['count_queries'], "{$operation} count queries");
        foreach ($result['asked'] as $asked) {
            ysss_assert_same([['status' => 'publish', 'visibility' => 'frontend'], ['status' => 'unscoped']], $asked, "{$operation} listing rule");
        }
    }
});

ysss_test('checking whether a popular term still has products does not count categories', static function (): void {
    ysss_assert_same([], ysss_catalog_visibility_probe('ready', 'categories-match')['count_queries']);
});

ysss_test('the category group follows each core rule only when the core has it', static function (): void {
    $all = ['Nova' => 3, 'Nova hidden' => 1, 'Nova coming soon' => 1];
    foreach (['categories', 'categories-page'] as $operation) {
        ysss_assert_same($all, ysss_catalog_visibility_probe('without-listing', $operation)['categories'], $operation);
        ysss_assert_same(
            array_diff_key($all, ['Nova hidden' => true]),
            ysss_catalog_visibility_probe('category-rule-only', $operation)['categories'],
            "{$operation} with the category rule only"
        );
    }
});

ysss_test('a core without the product-list rule keeps the previous results', static function (): void {
    foreach (['dropdown', 'page'] as $operation) {
        $result = ysss_catalog_visibility_probe('without-listing', $operation);
        ysss_assert_same(['Nova', 'Nova, not on sale yet', 'Nova in a hidden category'], $result['titles'], "{$operation} products");
        ysss_assert_same(3, $result['total'], "{$operation} total");
    }
});
