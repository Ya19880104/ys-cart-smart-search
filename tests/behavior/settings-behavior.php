<?php
declare(strict_types=1);

use YangSheep\SmartSearch\Database\YSSsSettings;

/** @return array{0:int,1:list<string>} The cleaned suggestion window and the PHP warnings raised on the way. */
function ysss_suggest_window(array $stored): array
{
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;
        return true;
    });
    try {
        $days = YSSsSettings::sanitize($stored)['suggest_window_days'];
    } finally {
        restore_error_handler();
    }
    return [$days, $warnings];
}

ysss_test('settings saved without a suggestion window use the default days', static function (): void {
    ysss_assert_same([30, []], ysss_suggest_window([]));
    ysss_assert_same([30, []], ysss_suggest_window(['suggest_window_days' => null]));
});

ysss_test('the suggestion window keeps the offered days and replaces anything else', static function (): void {
    foreach ([[7, 7], ['90', 90], [30, 30], [0, 30], [14, 30], ['', 30]] as [$stored, $expected]) {
        ysss_assert_same([$expected, []], ysss_suggest_window(['suggest_window_days' => $stored]), var_export($stored, true));
    }
});
