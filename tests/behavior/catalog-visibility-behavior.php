<?php
declare(strict_types=1);

/**
 * The search lists the same products as the YS CART product list: products before their on-sale time
 * and products hidden together with their category stay out of the dropdown, the results page, its
 * count, and the check that decides whether a popular term is still worth showing.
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

ysss_test('a core without the product-list rule keeps the previous results', static function (): void {
    foreach (['dropdown', 'page'] as $operation) {
        $result = ysss_catalog_visibility_probe('without-listing', $operation);
        ysss_assert_same(['Nova', 'Nova, not on sale yet', 'Nova in a hidden category'], $result['titles'], "{$operation} products");
        ysss_assert_same(3, $result['total'], "{$operation} total");
    }
});
