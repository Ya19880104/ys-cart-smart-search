<?php
/**
 * 環境偵測（fail-soft 的根）。
 *
 * @package YangSheep\SmartSearch
 */

namespace YangSheep\SmartSearch;

defined( 'ABSPATH' ) || exit;

final class YSSmartSearchDetector {

	public static function has_ys_cart(): bool {
		return defined( 'YS_ECOMMERCE_VERSION' )
			|| class_exists( '\YangSheep\Ecommerce\YSEcommerce' );
	}

	/**
	 * 商店頁 URL（搜尋表單 action / 「查看全部」連結）。
	 */
	public static function shop_url( array $query_args = [] ): string {
		if ( class_exists( '\YangSheep\Ecommerce\Services\Setup\YSPageResolver' ) ) {
			try {
				return (string) \YangSheep\Ecommerce\Services\Setup\YSPageResolver::shop_url( $query_args );
			} catch ( \Throwable $e ) {
				// fall through
			}
		}
		$url = home_url( '/shop/' );
		return $query_args ? add_query_arg( $query_args, $url ) : $url;
	}

	public static function product_url( string $slug ): string {
		if ( class_exists( '\YangSheep\Ecommerce\Services\Setup\YSPageResolver' ) ) {
			try {
				return (string) \YangSheep\Ecommerce\Services\Setup\YSPageResolver::product_url( $slug );
			} catch ( \Throwable $e ) {
				// fall through
			}
		}
		return self::shop_url( [ 'product' => sanitize_title( $slug ) ] );
	}

	public static function category_url( string $slug ): string {
		if ( class_exists( '\YangSheep\Ecommerce\Services\Setup\YSPageResolver' ) ) {
			try {
				return (string) \YangSheep\Ecommerce\Services\Setup\YSPageResolver::category_url( $slug );
			} catch ( \Throwable $e ) {
				// fall through
			}
		}
		return self::shop_url( [ 'ys_ec_cat' => sanitize_title( $slug ) ] );
	}

	/**
	 * 貨幣符號（跟核心基本設定）。
	 */
	public static function currency_symbol(): string {
		$currency = 'TWD';
		if ( class_exists( '\YangSheep\Ecommerce\Settings\YSSettingsRepository' ) ) {
			try {
				$currency = (string) \YangSheep\Ecommerce\Settings\YSSettingsRepository::get( 'currency', 'TWD' );
			} catch ( \Throwable $e ) {
				$currency = 'TWD';
			}
		}
		return 'USD' === strtoupper( $currency ) ? '$' : 'NT$';
	}

	/**
	 * 商品金額文字，與核心商品頁相同：「$」加核心的金額格式（小數位數照商店幣別）。
	 * 3.0.2 之前的核心，格式器照進位設定捨成整數，商品列表卻是四捨五入；這時照商品列表的寫法。
	 * 核心沒有這支格式器、或讀不到幣別設定時，退回幣別符號加整數千分位。
	 */
	public static function format_price( float $amount ): string {
		if ( method_exists( '\YangSheep\Ecommerce\Utils\YSPriceHelper', 'format' ) ) {
			if ( ! method_exists( '\YangSheep\Ecommerce\Utils\YSPriceHelper', 'currency_decimals' ) ) {
				return '$' . number_format( $amount );
			}
			try {
				return '$' . \YangSheep\Ecommerce\Utils\YSPriceHelper::format( $amount );
			} catch ( \Throwable $e ) {
				// fall through
			}
		}
		return self::currency_symbol() . number_format( $amount );
	}
}
