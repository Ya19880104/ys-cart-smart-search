<?php
/**
 * 分組搜尋管線（ADR-058 §5.4）。
 *
 * 商品＝直查 `ys_ec_products`（獨立運作，相關性：標題前綴 > 標題含 > SKU），
 * 尊重核心 `ys_ec_search_excluded_slugs` 排除設定；分類＝`ys_ec_categories`；
 * 文章/頁面＝WP_Query（post_type 白名單）。各組依後台 item 呈現設定截取。
 *
 * @package YangSheep\SmartSearch
 */

namespace YangSheep\SmartSearch\Services;

use YangSheep\SmartSearch\Database\YSSsQueryRepository;
use YangSheep\SmartSearch\Database\YSSsSettings;
use YangSheep\SmartSearch\Frontend\YSSsResultsPage;
use YangSheep\SmartSearch\Support\YSSsText;
use YangSheep\SmartSearch\YSSmartSearchDetector;

defined( 'ABSPATH' ) || exit;

final class YSSsSearchService {

	/** 隱藏商品的編號清單最多這麼多筆；再多，查詢可能長過資料庫單句的上限，變成什麼都找不到。 */
	private const HIDDEN_LIST_LIMIT = 50000;

	/** @var array<string,list<int>|null> 這次請求已查過的「連同分類一起隱藏的商品」，依資料表前綴分開；null＝不用清單。 */
	private static array $hidden_product_ids = [];

	/**
	 * @param bool $with_prices false＝只要知道有沒有結果的呼叫端，不讀價格，也不算分類的商品數。
	 * @return array<string,mixed> { q, total, products_total, groups: [ {type,label,total,items[]} ], content_types: string[] }
	 */
	public static function search( string $q, bool $with_prices = true ): array {
		$settings = YSSsSettings::all();
		if ( ! $with_prices ) {
			$settings['products']['show_price']   = false;
			$settings['categories']['show_count'] = false;
		}
		$norm     = YSSsQueryRepository::normalize( $q );

		$groups         = [];
		$searched_types = [];

		if ( '' !== $norm ) {
			foreach ( $settings['group_order'] as $type ) {
				$group = null;
				if ( 'products' === $type ) {
					$searched_types[] = 'products';
					$group = self::products_group( $norm, $settings['products'] );
				} elseif ( 'categories' === $type && ! empty( $settings['categories']['enabled'] ) ) {
					$searched_types[] = 'categories';
					$group = self::categories_group( $norm, $settings['categories'] );
				} elseif ( 'posts' === $type && ! empty( $settings['posts']['enabled'] ) ) {
					$searched_types[] = 'posts';
					$group = self::posts_group( $norm, $settings['posts'] );
				}
				if ( $group && $group['items'] ) {
					$groups[] = $group;
				}
			}
		}

		/**
		 * 允許其他外掛調整分組結果。
		 *
		 * @param array  $groups
		 * @param string $norm
		 */
		$groups = self::normalize_filter_final_product_groups(
			(array) apply_filters( 'ys_ss_result_groups', $groups, $norm )
		);
		$total          = 0;
		$products_total = 0;
		foreach ( $groups as $group ) {
			if ( is_array( $group ) && ! empty( $group['items'] ) ) {
				$total += max( 0, (int) ( $group['total'] ?? 0 ) );
			}
			if ( is_array( $group )
				&& 'products' === ( $group['type'] ?? null )
				&& is_array( $group['items'] ?? null )
				&& ! empty( $group['items'] ) ) {
				$products_total += max(
					count( $group['items'] ),
					max( 0, (int) ( $group['total'] ?? 0 ) )
				);
			}
		}

		return [
			'q'              => $norm,
			'total'          => $total,
			'products_total' => $products_total,
			'groups'         => $groups,
			'content_types'  => array_values( array_unique( $searched_types ) ),
			'view_all'       => YSSsResultsPage::search_url( $norm ),
			'log_receipt'    => '',
			'recent_term'    => '',
		];
	}

	/**
	 * 空結果（防注入時回傳，形狀與 search() 一致，不執行任何 DB 查詢）。
	 *
	 * @return array<string,mixed>
	 */
	public static function empty_result(): array {
		return [
			'q'              => '',
			'total'          => 0,
			'products_total' => 0,
			'groups'         => [],
			'content_types'  => [],
			'view_all'       => '',
			'log_receipt'    => '',
			'recent_term'    => '',
		];
	}

	/**
	 * Whether the term currently has at least one filter-final visible product.
	 *
	 * Automatic suggestions call this while rebuilding their cache so historical rows or filters
	 * cannot display a zero-product automatic term. The first product found settles it; only when
	 * another plugin filters the result groups does the term need the complete search result.
	 */
	public static function has_product_match( string $q ): bool {
		$norm = YSSsQueryRepository::normalize( $q );
		if ( '' === $norm ) {
			return false;
		}

		if ( ! has_filter( 'ys_ss_result_groups' ) ) {
			global $wpdb;
			[ $from, $where, $where_args ] = self::build_products_where( $norm, YSSsSettings::all()['products'] );
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT p.title, p.slug FROM {$from} WHERE {$where} LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$where_args
			), ARRAY_A ) ?: [];
			if ( ! $rows ) {
				return false;
			}
			$group = [ 'type' => 'products', 'items' => self::map_product_rows( $rows, [] ) ];
			if ( self::normalize_filter_final_product_groups( [ $group ] ) ) {
				return true;
			}
			// 找到的這一筆沒有名稱、不會列出來，看完整的搜尋結果才算數。
		}

		$result = self::search( $norm, false );
		return (int) ( $result['products_total'] ?? 0 ) > 0;
	}

	/**
	 * 結果頁（B 模式）：商品分頁 + 分類/文章（僅第一頁顯示，因通常筆數少）。
	 *
	 * @return array<string,mixed> { q, products_total, page, per_page, total_pages, groups[], content_types[] }
	 */
	public static function search_page( string $q, int $page = 1 ): array {
		$settings = YSSsSettings::all();
		$norm     = YSSsQueryRepository::normalize( $q );
		$requested_page = min( max( 1, $page ), 100 ); // 上限防護：避免病態深分頁產生巨大 OFFSET。
		$per_page = max( 6, (int) ( $settings['products']['page_limit'] ?? 24 ) );

		// 只有「自證為該 requested page 的 canonical payload」才可在 COUNT 前快取命中。
		// 版本納入 key，避免 v1.5.2 依未解析深頁建立的 payload 延續控制新分頁。
		if ( '' !== $norm ) {
			$requested_key = self::search_page_cache_key( $norm, $requested_page, $settings );
			$cached        = get_transient( $requested_key );
			if ( self::is_canonical_page_cache( $cached, $norm, $requested_page, $per_page ) ) {
				return $cached;
			}
		}

		$meta = '' === $norm
			? [ 'total_count' => 0, 'page' => 1, 'total_pages' => 1 ]
			: self::products_page_meta( $norm, $settings['products'], $per_page, $requested_page );
		$page = $meta['page'];

		// 非 canonical request（如 99→2）先 COUNT 才能取得 page 2 權威，接著只查 page 2 key。
		// canonical key 若在 COUNT 期間由別一請求完成，也可直接重用。
		$cache_key = '' !== $norm ? self::search_page_cache_key( $norm, $page, $settings ) : '';
		if ( '' !== $norm ) {
			$cached = get_transient( $cache_key );
			if ( self::is_canonical_page_cache( $cached, $norm, $page, $per_page ) ) {
				return $cached;
			}
		}

		$groups         = [];
		$content_types  = [];

		if ( '' !== $norm ) {
			foreach ( $settings['group_order'] as $type ) {
				$group = null;

				if ( 'products' === $type ) {
					$content_types[] = 'products';
					$group           = self::products_group_at_page(
						$norm,
						$settings['products'],
						$per_page,
						$page,
						$meta['total_count']
					);
				} elseif ( 'categories' === $type && ! empty( $settings['categories']['enabled'] ) ) {
					$content_types[] = 'categories';
					if ( 1 === $page ) {
						$cfg          = $settings['categories'];
						$cfg['limit'] = min( 24, max( (int) $cfg['limit'], 12 ) ); // 結果頁顯示更多
						$group        = self::categories_group( $norm, $cfg );
					}
				} elseif ( 'posts' === $type && ! empty( $settings['posts']['enabled'] ) ) {
					$content_types[] = 'posts';
					if ( 1 === $page ) {
						$cfg          = $settings['posts'];
						$cfg['limit'] = min( 24, max( (int) $cfg['limit'], 12 ) );
						$group        = self::posts_group( $norm, $cfg );
					}
				}

				if ( $group && $group['items'] ) {
					$groups[] = $group;
				}
			}
		}

		$result = [
			'q'              => $norm,
			'products_total' => $meta['total_count'],
			'page'           => $page,
			'per_page'       => $per_page,
			'total_pages'    => $meta['total_pages'],
			'groups'         => $groups,
			'content_types'  => $content_types,
		];

		if ( '' !== $norm ) {
			set_transient( $cache_key, $result, MINUTE_IN_SECONDS );
		}
		return $result;
	}

	/**
	 * @param array<string,mixed> $settings
	 */
	private static function search_page_cache_key( string $norm, int $page, array $settings ): string {
		return 'ys_ss_sp_' . md5( YS_SMART_SEARCH_VERSION . '|' . $norm . '|' . $page . '|' . (string) wp_json_encode( [
			$settings['group_order'], $settings['products'], $settings['categories'], $settings['posts'],
		] ) );
	}

	/**
	 * 快取本身必須證明其頁碼、總數與目前 per-page 自洽；單純 `is_array()` 不構成頁權威。
	 */
	private static function is_canonical_page_cache( mixed $cached, string $norm, int $page, int $per_page ): bool {
		$required = [ 'q', 'products_total', 'page', 'per_page', 'total_pages', 'groups', 'content_types' ];
		if ( ! is_array( $cached ) || array_diff( $required, array_keys( $cached ) ) ) {
			return false;
		}
		if ( ! is_string( $cached['q'] ) || $norm !== $cached['q']
			|| ! is_int( $cached['products_total'] ) || $cached['products_total'] < 0
			|| ! is_int( $cached['page'] ) || $page !== $cached['page']
			|| $cached['page'] < 1 || $cached['page'] > 100
			|| ! is_int( $cached['per_page'] ) || $per_page !== $cached['per_page']
			|| ! is_int( $cached['total_pages'] )
			|| ! is_array( $cached['groups'] ) || ! array_is_list( $cached['groups'] )
			|| ! is_array( $cached['content_types'] ) || ! array_is_list( $cached['content_types'] ) ) {
			return false;
		}

		$expected_pages = min( 100, max( 1, (int) ceil( $cached['products_total'] / $per_page ) ) );
		if ( $expected_pages !== $cached['total_pages'] || $cached['page'] > $cached['total_pages'] ) {
			return false;
		}
		foreach ( $cached['groups'] as $group ) {
			if ( ! is_array( $group ) || ! self::is_canonical_page_group( $group ) ) {
				return false;
			}
		}
		$known_types = [ 'products', 'categories', 'posts' ];
		foreach ( $cached['content_types'] as $type ) {
			if ( ! is_string( $type ) || ! in_array( $type, $known_types, true ) ) {
				return false;
			}
		}
		return count( $cached['content_types'] ) === count( array_unique( $cached['content_types'] ) );
	}

	/**
	 * @param array<string,mixed> $group
	 */
	private static function is_canonical_page_group( array $group ): bool {
		$type = $group['type'] ?? null;
		if ( ! is_string( $type ) || ! in_array( $type, [ 'products', 'categories', 'posts' ], true )
			|| ! is_string( $group['label'] ?? null )
			|| ! is_int( $group['total'] ?? null ) || $group['total'] < 0
			|| ! is_array( $group['items'] ?? null ) || ! array_is_list( $group['items'] ) ) {
			return false;
		}

		foreach ( $group['items'] as $item ) {
			if ( ! is_array( $item ) ) {
				return false;
			}
			if ( 'products' === $type
				&& ! self::has_string_fields( $item, [ 'title', 'url', 'image', 'price', 'price_original', 'sku' ] ) ) {
				return false;
			}
			if ( 'categories' === $type
				&& ( ! self::has_string_fields( $item, [ 'title', 'url' ] )
					|| ! is_int( $item['count'] ?? null ) || $item['count'] < 0 ) ) {
				return false;
			}
			if ( 'posts' === $type
				&& ! self::has_string_fields( $item, [ 'title', 'url', 'image', 'excerpt' ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array<string,mixed> $item
	 * @param list<string>        $fields
	 */
	private static function has_string_fields( array $item, array $fields ): bool {
		foreach ( $fields as $field ) {
			if ( ! array_key_exists( $field, $item ) || ! is_string( $item[ $field ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Filter-final product groups are renderer authority, not trusted shape.
	 * Only items with a visible title and navigable URL may remain or contribute
	 * to product-positive receipts/recent-search memory.
	 *
	 * @param array<int,mixed> $groups
	 * @return array<int,mixed>
	 */
	private static function normalize_filter_final_product_groups( array $groups ): array {
		$normalized = [];
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || 'products' !== ( $group['type'] ?? null ) ) {
				$normalized[] = $group;
				continue;
			}

			$source_items = is_array( $group['items'] ?? null ) ? $group['items'] : [];
			$items        = [];
			foreach ( $source_items as $item ) {
				if ( ! is_array( $item )
					|| ! is_string( $item['title'] ?? null )
					|| ! self::has_visible_text( $item['title'] )
					|| ! is_string( $item['url'] ?? null ) ) {
					continue;
				}

				$safe_url = esc_url_raw( $item['url'], [ 'http', 'https' ] );
				if ( ! is_string( $safe_url ) || ! self::has_visible_text( $safe_url ) ) {
					continue;
				}
				if ( 1 === preg_match( '/\A([a-z][a-z0-9+.-]*):/iD', $safe_url, $scheme )
					&& ! in_array( strtolower( $scheme[1] ), [ 'http', 'https' ], true ) ) {
					continue;
				}

				$item['url'] = $safe_url;
				$items[]     = $item;
			}
			if ( ! $items ) {
				continue;
			}

			$group['items'] = $items;
			$normalized[]   = $group;
		}
		return $normalized;
	}

	private static function has_visible_text( string $value ): bool {
		return 1 === preg_match( '/[^\p{Z}\p{C}]/u', $value );
	}

	/**
	 * @param array<string,mixed> $cfg
	 * @return array{total_count:int,page:int,total_pages:int}
	 */
	private static function products_page_meta( string $q, array $cfg, int $per_page, int $requested_page ): array {
		global $wpdb;

		[ $from, $where, $where_args ] = self::build_products_where( $q, $cfg );
		$total_count = max( 0, (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$from} WHERE {$where}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$where_args
		) ) );
		$total_pages = min( 100, max( 1, (int) ceil( $total_count / max( 1, $per_page ) ) ) );
		$page        = min( max( 1, $requested_page ), $total_pages );

		return [
			'total_count' => $total_count,
			'page'        => $page,
			'total_pages' => $total_pages,
		];
	}

	/**
	 * 蒐集商品排除清單：核心 ys_ec_search_excluded_slugs + ys_ec_search_excluded_ids
	 *（與核心搜尋一致）＋ 本外掛設定的自有排除（ID 或 slug 混填）。
	 *
	 * @param array<string,mixed> $cfg
	 * @return array{0:array<int,string>,1:array<int,int>} [slugs, ids]
	 */
	private static function collect_exclusions( array $cfg ): array {
		$slugs = [];
		$ids   = [];

		if ( class_exists( '\YangSheep\Ecommerce\Settings\YSSettingsRepository' ) ) {
			try {
				foreach ( self::split_tokens( (string) \YangSheep\Ecommerce\Settings\YSSettingsRepository::get( 'ys_ec_search_excluded_slugs', '' ) ) as $t ) {
					$slugs[] = sanitize_title( $t );
				}
				foreach ( self::split_tokens( (string) \YangSheep\Ecommerce\Settings\YSSettingsRepository::get( 'ys_ec_search_excluded_ids', '' ) ) as $t ) {
					if ( ctype_digit( $t ) ) {
						$ids[] = (int) $t;
					}
				}
			} catch ( \Throwable $e ) {
				// 核心不可用時略過核心排除。
			}
		}

		// 本外掛自有排除（B）：純數字→ID、其餘→slug。
		foreach ( self::split_tokens( (string) ( $cfg['exclude'] ?? '' ) ) as $t ) {
			if ( ctype_digit( $t ) ) {
				$ids[] = (int) $t;
			} else {
				$slugs[] = sanitize_title( $t );
			}
		}

		return [
			array_values( array_unique( array_filter( $slugs ) ) ),
			array_values( array_unique( array_filter( $ids ) ) ),
		];
	}

	/**
	 * 拆解以空白／逗號／換行分隔的字串為 token 陣列。
	 *
	 * @return array<int,string>
	 */
	private static function split_tokens( string $raw ): array {
		return array_values( array_filter( array_map( 'trim', preg_split( '/[\s,]+/', $raw ) ?: [] ), static fn( $t ) => '' !== $t ) );
	}

	/**
	 * 組裝商品查詢的 FROM / WHERE / ORDER（dropdown、結果頁與熱門字檢查共用）。商品表的別名是 p。
	 *
	 * 比對策略：title/sku/slug 以 LIKE '%q%' 子字串比對（與核心 YSCatalogService 一致）。
	 * 刻意「不」用 FULLTEXT —— 面向中文(CJK)商品：MySQL FULLTEXT 預設 parser 不斷中文詞，
	 * 需 InnoDB ngram parser，且單字查詢會落在 ngram_token_size 之下而失配；核心 ys_ec_products
	 * 表本身亦無 FULLTEXT 索引。若日後要做索引級全文檢索，應在「核心」以 ngram FULLTEXT 統一改造。
	 *
	 * @param array<string,mixed> $cfg
	 * @return array{0:string,1:string,2:array<int,mixed>,3:string,4:array<int,mixed>} [from, where, where_args, order, order_args]
	 */
	private static function build_products_where( string $q, array $cfg ): array {
		global $wpdb;

		$like = '%' . $wpdb->esc_like( $q ) . '%';
		$pref = $wpdb->esc_like( $q ) . '%';

		// B：搜尋欄位選擇（名稱/SKU/slug 可個別開關，預設全開、至少保名稱）。
		$fields = is_array( $cfg['fields'] ?? null ) ? array_values( array_intersect( (array) $cfg['fields'], [ 'name', 'sku', 'slug' ] ) ) : [ 'name', 'sku', 'slug' ];
		if ( ! $fields ) {
			$fields = [ 'name' ];
		}
		$search_name = in_array( 'name', $fields, true );

		$field_clauses = [];
		$field_args    = [];
		if ( $search_name )                      { $field_clauses[] = 'p.title LIKE %s'; $field_args[] = $like; }
		if ( in_array( 'sku', $fields, true ) )  { $field_clauses[] = 'p.sku LIKE %s';   $field_args[] = $like; }
		if ( in_array( 'slug', $fields, true ) ) { $field_clauses[] = 'p.slug LIKE %s';  $field_args[] = $like; }

		// A+B：排除＝核心 excluded_slugs + excluded_ids（與核心一致）＋本外掛自有排除清單。
		[ $excl_slugs, $excl_ids ] = self::collect_exclusions( $cfg );

		$where      = "p.status = 'publish' AND ( " . implode( ' OR ', $field_clauses ) . ' )';
		$where_args = $field_args;
		if ( $excl_slugs ) {
			$where     .= ' AND p.slug NOT IN (' . implode( ',', array_fill( 0, count( $excl_slugs ), '%s' ) ) . ')';
			$where_args = array_merge( $where_args, $excl_slugs );
		}
		if ( $excl_ids ) {
			$where     .= ' AND p.id NOT IN (' . implode( ',', array_fill( 0, count( $excl_ids ), '%d' ) ) . ')';
			$where_args = array_merge( $where_args, array_map( 'intval', $excl_ids ) );
		}

		$from    = $wpdb->prefix . 'ys_ec_products p';
		$listing = self::listing_parts();
		if ( $listing ) {
			$from      .= ' ' . $listing['join'];
			$where     .= ' AND ' . $listing['where'];
			$where_args = array_merge( $where_args, $listing['values'] );
		}

		// 相關性：含「名稱」欄位時用標題前綴(0) > 標題含(1) > 其他(2)；否則 id DESC。
		$order      = 'p.id DESC';
		$order_args = [];
		if ( $search_name ) {
			$order      = 'CASE WHEN p.title LIKE %s THEN 0 WHEN p.title LIKE %s THEN 1 ELSE 2 END, p.id DESC';
			$order_args = [ $pref, $like ];
		}

		return [ $from, $where, $where_args, $order, $order_args ];
	}

	/**
	 * 只列出 YS CART 商品列表會列出的商品：還沒到上架時間、已過下架時間，或跟著分類一起隱藏的商品不出現在搜尋。
	 * 判斷直接用核心商品列表那一支，條件都寫在商品表的別名 p 上；核心沒有這支時不加條件。
	 *
	 * 商品多的時候，這些條件照原樣接上去會讓 MySQL 或 MariaDB 改用慢好幾倍的查法，所以寫法換過、意思不變：
	 * 跟著分類一起隱藏的商品先查成編號清單；整組條件放在 CASE 裡，資料庫就不會為了上架時間改走別的索引。
	 *
	 * @return array{join:string,where:string,values:array<int,mixed>}|null
	 */
	private static function listing_parts(): ?array {
		if ( ! method_exists( '\YangSheep\Ecommerce\Models\YSProduct', 'frontend_catalog_parts' ) ) {
			return null;
		}

		$parts = \YangSheep\Ecommerce\Models\YSProduct::frontend_catalog_parts(
			[ 'status' => 'publish', 'visibility' => 'frontend' ],
			[ 'status' => 'unscoped' ]
		);
		$where    = $parts['where'];
		$category = '\YangSheep\Ecommerce\Models\YSCategory';
		$browsing = method_exists( $category, 'browsable_product_sql' ) && method_exists( $category, 'product_hiding_sql' )
			? $category::browsable_product_sql( 'p' )
			: '';
		$position = str_contains( $browsing, '%' ) ? false : array_search( $browsing, $where, true );
		$hidden   = false === $position ? null : self::hidden_product_ids( $browsing );
		if ( null !== $hidden ) {
			$where[ $position ] = $hidden ? 'p.id NOT IN (' . implode( ',', $hidden ) . ')' : '1 = 1';
		}

		return [
			'join'   => $parts['join'],
			'where'  => 'CASE WHEN ' . implode( ' AND ', $where ) . ' THEN 1 ELSE 0 END = 1',
			'values' => $parts['values'],
		];
	}

	/**
	 * 跟著分類一起隱藏的商品編號：從設成「連同商品一起隱藏」的分類底下，用核心的條件挑出來。每次請求只查一次。
	 *
	 * @param string $browsing 核心「商品沒有跟著分類一起隱藏」的條件，商品編號寫成 p.id。
	 * @return list<int>|null null＝查詢失敗或筆數超過上限，主查詢改用核心原本的條件（比較慢，結果一樣）。
	 */
	private static function hidden_product_ids( string $browsing ): ?array {
		global $wpdb;

		if ( ! array_key_exists( $wpdb->prefix, self::$hidden_product_ids ) ) {
			$hiding = \YangSheep\Ecommerce\Models\YSCategory::product_hiding_sql( 'c' );
			$ids    = $wpdb->get_col(
				"SELECT p.id FROM (
					SELECT DISTINCT pc.product_id AS id
					FROM {$wpdb->prefix}ys_ec_categories c
					INNER JOIN {$wpdb->prefix}ys_ec_product_categories pc ON pc.category_id = c.id
					WHERE {$hiding}
				) p WHERE NOT ( {$browsing} ) LIMIT " . ( self::HIDDEN_LIST_LIMIT + 1 ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
			$usable = '' === $wpdb->last_error && count( $ids ) <= self::HIDDEN_LIST_LIMIT;
			self::$hidden_product_ids[ $wpdb->prefix ] = $usable ? array_map( 'intval', $ids ) : null;
		}
		return self::$hidden_product_ids[ $wpdb->prefix ];
	}

	/**
	 * 商品列 → 前台 item 形狀（dropdown 與結果頁共用）。
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @param array<string,mixed>            $cfg
	 * @return array<int,array<string,mixed>>
	 */
	private static function map_product_rows( array $rows, array $cfg ): array {
		$rows   = array_values( $rows );
		$prices = ! empty( $cfg['show_price'] ) ? YSSsProductPrices::texts( $rows ) : [];
		$items  = [];
		foreach ( $rows as $i => $r ) {
			$items[] = [
				'title'          => (string) $r['title'],
				'url'            => YSSmartSearchDetector::product_url( (string) $r['slug'] ),
				'image'          => ! empty( $cfg['show_image'] ) ? (string) $r['image_url'] : '',
				'price'          => $prices[ $i ][0] ?? '',
				'price_original' => $prices[ $i ][1] ?? '',
				'sku'            => ! empty( $cfg['show_sku'] ) ? (string) $r['sku'] : '',
			];
		}
		return $items;
	}

	/**
	 * @param array<string,mixed> $cfg
	 * @return array<string,mixed>
	 */
	private static function products_group( string $q, array $cfg ): array {
		global $wpdb;

		$limit = (int) $cfg['limit'];
		[ $from, $where, $where_args, $order, $order_args ] = self::build_products_where( $q, $cfg );

		$sql  = "SELECT p.id, p.title, p.slug, p.sku, p.price, p.sale_price, p.image_url
				FROM {$from}
				WHERE {$where}
				ORDER BY {$order}
				LIMIT " . ( $limit + 1 );
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $where_args, $order_args ) ), ARRAY_A ) ?: []; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$has_more = count( $rows ) > $limit;
		$rows     = array_slice( $rows, 0, $limit );

		return [
			'type'  => 'products',
			'label' => __( '商品', 'ys-cart-smart-search' ),
			'total' => count( $rows ) + ( $has_more ? 1 : 0 ), // 精確 total 需 COUNT；「+1」僅示意還有更多
			'items' => self::map_product_rows( $rows, $cfg ),
		];
	}

	/**
	 * 結果頁（B 模式）：COUNT 已完成後，只查 canonical page 的商品列。
	 *
	 * @param array<string,mixed> $cfg
	 * @return array<string,mixed>
	 */
	private static function products_group_at_page( string $q, array $cfg, int $per_page, int $page, int $total_count ): array {
		global $wpdb;

		$group = [
			'type'  => 'products',
			'label' => __( '商品', 'ys-cart-smart-search' ),
			'total' => max( 0, $total_count ),
			'items' => [],
		];
		if ( $total_count <= 0 ) {
			return $group;
		}

		[ $from, $where, $where_args, $order, $order_args ] = self::build_products_where( $q, $cfg );
		$offset = ( max( 1, $page ) - 1 ) * max( 1, $per_page );

		$sql  = "SELECT p.id, p.title, p.slug, p.sku, p.price, p.sale_price, p.image_url
				FROM {$from}
				WHERE {$where}
				ORDER BY {$order}
				LIMIT %d OFFSET %d";
		$args = array_merge( $where_args, $order_args, [ max( 1, $per_page ), max( 0, $offset ) ] );
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) ?: []; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$group['items'] = self::map_product_rows( $rows, $cfg );
		return $group;
	}

	/**
	 * 列出的分類跟商店側欄的分類清單同一支核心判斷（隱藏的不列出）；核心沒有這支時只看有沒有啟用。
	 *
	 * @param array<string,mixed> $cfg
	 * @return array<string,mixed>
	 */
	private static function categories_group( string $q, array $cfg ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'ys_ec_categories';
		$like  = '%' . $wpdb->esc_like( $q ) . '%';
		$limit = (int) $cfg['limit'];

		$listable = method_exists( '\YangSheep\Ecommerce\Models\YSCategory', 'listable_sql' )
			? \YangSheep\Ecommerce\Models\YSCategory::listable_sql()
			: 'is_active = 1';

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, name, slug FROM {$table} WHERE {$listable} AND name LIKE %s ORDER BY id ASC LIMIT {$limit}",
			$like
		), ARRAY_A ) ?: [];

		// 商品數（可選）：只算商品列表會列出的商品，以單一 GROUP BY 批次取得，取代每列一次 COUNT 的 N+1 查詢。
		// 沒有對應商品的分類不會出現在結果中，於下方以 `?? 0` 補回（與舊行為一致）。
		$counts = [];
		if ( ! empty( $cfg['show_count'] ) && $rows ) {
			$ids          = array_map( static fn( $r ) => (int) $r['id'], $rows );
			$pivot        = $wpdb->prefix . 'ys_ec_product_categories';
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$listing      = self::listing_parts();
			$products     = $listing ? " INNER JOIN {$wpdb->prefix}ys_ec_products p ON p.id = pc.product_id {$listing['join']}" : '';
			$listed       = $listing ? " AND {$listing['where']}" : '';
			$count_rows   = $wpdb->get_results( $wpdb->prepare(
				"SELECT pc.category_id, COUNT(*) AS c FROM {$pivot} pc{$products} WHERE pc.category_id IN ({$placeholders}){$listed} GROUP BY pc.category_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( $ids, $listing['values'] ?? [] )
			), ARRAY_A ) ?: [];
			foreach ( $count_rows as $cr ) {
				$counts[ (int) $cr['category_id'] ] = (int) $cr['c'];
			}
		}

		$items = [];
		foreach ( $rows as $r ) {
			$items[] = [
				'title' => (string) $r['name'],
				'url'   => YSSmartSearchDetector::category_url( (string) $r['slug'] ),
				'count' => $counts[ (int) $r['id'] ] ?? 0,
			];
		}

		return [
			'type'  => 'categories',
			'label' => __( '分類', 'ys-cart-smart-search' ),
			'total' => count( $items ),
			'items' => $items,
		];
	}

	/**
	 * @param array<string,mixed> $cfg
	 * @return array<string,mixed>
	 */
	private static function posts_group( string $q, array $cfg ): array {
		$query = new \WP_Query( [
			's'                      => $q,
			'post_type'              => (array) $cfg['post_types'],
			'post_status'            => 'publish',
			'posts_per_page'         => (int) $cfg['limit'],
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
		] );

		$items = [];
		foreach ( $query->posts as $post ) {
			$excerpt = '';
			if ( (int) $cfg['excerpt_len'] > 0 ) {
				$excerpt = wp_strip_all_tags( get_the_excerpt( $post ) );
				$excerpt = YSSsText::truncate_chars( $excerpt, (int) $cfg['excerpt_len'] );
			}
			$items[] = [
				'title'   => (string) get_the_title( $post ),
				'url'     => (string) get_permalink( $post ),
				'image'   => ! empty( $cfg['show_thumb'] ) ? (string) get_the_post_thumbnail_url( $post, 'thumbnail' ) : '',
				'excerpt' => $excerpt,
			];
		}

		return [
			'type'  => 'posts',
			'label' => __( '文章／頁面', 'ys-cart-smart-search' ),
			'total' => count( $items ),
			'items' => $items,
		];
	}
}
