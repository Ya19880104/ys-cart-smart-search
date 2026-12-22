<?php
/**
 * 搜尋結果的商品價格文字，跟 YS CART 商品列表同一支計算。
 *
 * @package YangSheep\SmartSearch
 */

namespace YangSheep\SmartSearch\Services;

use YangSheep\SmartSearch\YSSmartSearchDetector;

defined( 'ABSPATH' ) || exit;

final class YSSsProductPrices {

	/** 交給核心批次目錄的介面識別字。 */
	private const SURFACE = 'smart_search';

	/**
	 * 特價期間、自動折扣與多規格的價格區間都由核心的批次目錄算好（一次最多 50 個商品，不逐筆讀）。
	 * 核心沒有這支、讀取失敗，或商品不在核心目錄裡時，照商品列自己的價格與特價。
	 *
	 * @param array<int,array<string,mixed>> $rows 商品列（id、price、sale_price）。
	 * @return list<array{0:string,1:string}> 與 $rows 同順序：[ 顯示價, 劃線原價（沒有就是空字串） ]。
	 */
	public static function texts( array $rows ): array {
		$items = self::core_items( array_column( $rows, 'id' ) );
		$texts = [];
		foreach ( $rows as $row ) {
			$item    = $items[ (int) ( $row['id'] ?? 0 ) ] ?? null;
			$texts[] = null === $item ? self::from_row( $row ) : self::from_core( $item, $row );
		}
		return $texts;
	}

	/**
	 * @param array<int,mixed> $ids
	 * @return array<int,array<string,mixed>> 商品 ID => 核心目錄項目。
	 */
	private static function core_items( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( ! $ids || ! class_exists( '\YangSheep\Ecommerce\Services\Storefront\YSApplicationCatalogBatchService' ) ) {
			return [];
		}

		$items = [];
		try {
			foreach ( array_chunk( $ids, \YangSheep\Ecommerce\Services\Storefront\YSApplicationCatalogBatchService::MAX_IDS ) as $chunk ) {
				$batch = \YangSheep\Ecommerce\Services\Storefront\YSApplicationCatalogBatchService::fetch( $chunk, self::SURFACE );
				foreach ( (array) ( $batch['items'] ?? [] ) as $item ) {
					$items[ (int) ( $item['id'] ?? 0 ) ] = $item;
				}
			}
		} catch ( \Throwable $e ) {
			return [];
		}
		return $items;
	}

	/**
	 * @param array<string,mixed> $item 核心目錄項目。
	 * @param array<string,mixed> $row
	 * @return array{0:string,1:string}
	 */
	private static function from_core( array $item, array $row ): array {
		$range = $item['display_price_range'] ?? null;
		if ( is_array( $range ) && isset( $range['min'], $range['max'] ) ) {
			$min = YSSmartSearchDetector::format_price( (float) $range['min'] );
			$max = YSSmartSearchDetector::format_price( (float) $range['max'] );
			return [ $min === $max ? $min : $min . ' ~ ' . $max, '' ];
		}

		// estimated_price 是套用自動折扣後的價格，沒有折扣時是 null；price 是核心寫好的目前售價文字。
		$estimated = $item['estimated_price'] ?? null;
		$text      = null === $estimated ? (string) ( $item['price'] ?? '' ) : YSSmartSearchDetector::format_price( (float) $estimated );
		if ( ! empty( $item['is_variable'] ) || 'kit' === ( $item['subtype'] ?? '' ) ) {
			return [ $text, '' ];
		}

		$regular  = (float) $row['price'];
		$original = YSSmartSearchDetector::format_price( $regular );
		if ( '' === $text ) {
			return [ $original, '' ]; // 0 元商品：核心的價格文字是空的，商品列表寫 0 元。
		}
		// 沒有特價也沒有折扣就沒有劃線價；折到 0 元仍然算折扣。
		$sale  = (float) $row['sale_price'];
		$lower = null === $estimated ? $sale > 0 && $sale < $regular : (float) $estimated < $regular;
		return [ $text, $lower && $text !== $original ? $original : '' ];
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array{0:string,1:string}
	 */
	private static function from_row( array $row ): array {
		$price   = (float) $row['price'];
		$sale    = (float) $row['sale_price'];
		$on_sale = $sale > 0 && $sale < $price;
		return [
			YSSmartSearchDetector::format_price( $on_sale ? $sale : $price ),
			$on_sale ? YSSmartSearchDetector::format_price( $price ) : '',
		];
	}
}
