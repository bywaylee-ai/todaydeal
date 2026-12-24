<?php
/**
 * 지원 모델 거래글의 시세를 모델·용량 단위로 모아 본체 TD_Market_Insight 의 시세 요약으로 저장한다.
 * 7일 판매 실측용 관측 테이블도 관리한다.
 *
 * @package TodayDealPriceInsight
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TDPI_Service {

	const OBS_TABLE   = 'tdpi_observations';
	const SOURCE_TTL  = 6 * HOUR_IN_SECONDS;

	public static function obs_table() {
		global $wpdb;
		return $wpdb->prefix . self::OBS_TABLE;
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::obs_table();
		$charset = $wpdb->get_charset_collate();
		// 소스 매물 관측: 처음 본 시각과 7일째 생존 여부. 판매완료 표시가 없는 Chợ Tốt 는 7일 안에 사라지면 팔린 것으로 본다.
		dbDelta( "CREATE TABLE {$table} (
			source VARCHAR(20) NOT NULL,
			ad_id VARCHAR(40) NOT NULL,
			model_id VARCHAR(40) NOT NULL,
			storage_gb INT NULL,
			price_vnd BIGINT NOT NULL,
			listed_at DATETIME NOT NULL,
			first_seen DATETIME NOT NULL,
			alive_7d TINYINT NULL,
			PRIMARY KEY  (source,ad_id),
			KEY model (model_id,storage_gb),
			KEY listed_at (listed_at)
		) {$charset};" );
	}

	/* ---------------------------------------------------------------
	 * 수집 → 본체 시세 요약(_td_market_stats) 저장
	 * ------------------------------------------------------------- */

	/** 모델 판별용 텍스트: 직접 지정한 검색어 > 상품 고유명 > 첫 상품명·스펙 > 제목. */
	public static function listing_texts( $post_id ) {
		$texts = array(
			get_post_meta( $post_id, '_td_market_query', true ),
			get_post_meta( $post_id, TD_Post_Type::META_PRODUCT_NAME, true ),
		);
		$items = json_decode( (string) get_post_meta( $post_id, TD_Post_Type::META_ITEMS, true ) ?: '[]', true );
		if ( ! empty( $items[0]['name'] ) ) {
			$texts[] = $items[0]['name'] . ' ' . ( $items[0]['spec'] ?? '' );
		}
		$texts[] = wp_strip_all_tags( get_the_title( $post_id ) );
		return array_values( array_filter( array_map( 'trim', array_map( 'strval', $texts ) ) ) );
	}

	/** 텍스트 중 모델이 처음 잡히는 것. 용량은 전체 텍스트에서 보충. 못 잡으면 null. */
	public static function match_listing( array $texts ) {
		foreach ( $texts as $t ) {
			$m = TDPI_Matcher::match( $t );
			if ( $m['model_id'] ) {
				if ( null === $m['storage_gb'] ) {
					$m['storage_gb'] = TDPI_Matcher::storage_from_text( implode( ' ', $texts ) );
				}
				return $m;
			}
		}
		return null;
	}

	/**
	 * 지원 모델이면 모델·용량 단위로 수집해 본체 형식으로 저장하고 true.
	 * 지원 모델이 아니면 false (호출한 쪽이 본체 기본 수집기로 넘긴다).
	 */
	public static function collect( $post_id ) {
		$m = self::match_listing( self::listing_texts( $post_id ) );
		if ( ! $m ) {
			return false;
		}
		$opts   = TDPI_Plugin::options();
		$model  = TDPI_Matcher::model( $m['model_id'] );
		$cond   = (string) get_post_meta( $post_id, TD_Post_Type::META_CONDITION, true );
		$is_new = $m['is_new'] || preg_match( '/^(new|새|mới)/iu', $cond );
		$rates  = TDPI_Sources::fx_rates();

		$stats  = TD_Market_Insight::load_stats( $post_id ) ?: array();
		$prices = array();
		$errors = array();
		foreach ( TDPI_Sources::MARKET as $source => $market ) {
			$conf = $opts['sources'][ $source ];
			if ( empty( $conf['enabled'] ) ) {
				continue;
			}
			$items = self::source_items( $source, $model, $conf );
			if ( is_wp_error( $items ) ) {
				$errors[ $source ] = $items->get_error_message();
				continue;
			}
			foreach ( self::filter_comparables( $items, $m['model_id'], $m['storage_gb'], $is_new ) as $it ) {
				$prices[ $market ][] = $it['price'];
				if ( 'chotot' === $source ) {
					$vnd = TDPI_Sources::to_vnd( $it['price'], $it['currency'], $rates );
					self::record_observation( $source, $it, $m['model_id'], $it['storage_gb'], $vnd );
				}
			}
		}

		$names = array( 'vn_used' => array( 'VND', 'Chợ Tốt' ), 'kr_used' => array( 'KRW', '번개장터' ), 'ru_ref' => array( 'RUB', 'Wildberries' ) );
		foreach ( $names as $key => $n ) {
			// 이번에 못 모은 시장은 지난 값이 남지 않도록 지운다 (다른 모델로 바뀐 글 대비).
			$stats[ $key ] = isset( $prices[ $key ] ) ? TDPI_Analyzer::market( $prices[ $key ], $n[0], 'listed', array( $n[1] ) ) : null;
			if ( null === $stats[ $key ] ) {
				unset( $stats[ $key ] );
			}
		}

		$launch = self::launch_price_krw( $m['model_id'], $m['storage_gb'], $opts['launch_prices'] );
		if ( $launch ) {
			$stats['official'] = array( 'price' => $launch, 'currency' => 'KRW', 'source' => '공식 출시가' );
		} else {
			unset( $stats['official'] );
		}

		$base = ! empty( $stats['vn_used'] ) ? TDPI_Analyzer::base_rate( self::observations_for( $m['model_id'], $m['storage_gb'], $stats['vn_used']['median'] ) ) : null;
		if ( null !== $base ) {
			$stats['base_rate'] = $base;
		} else {
			unset( $stats['base_rate'] ); // 본체 기본값 0.5
		}

		$stats['model']   = array( 'id' => $m['model_id'], 'name' => $model['name'], 'storage_gb' => $m['storage_gb'], 'is_new' => (bool) $is_new );
		$stats['errors']  = $errors;
		$stats['updated'] = time();
		TD_Market_Insight::save_stats( $post_id, $stats );
		return true;
	}

	/** 소스 검색 결과를 모델 이름 단위로 6시간 캐시 (같은 모델 거래글끼리 공유). */
	private static function source_items( $source, array $model, array $conf ) {
		$key    = 'tdpi_src_' . $source . '_' . md5( $model['id'] . '|' . $conf['url'] . '|' . $conf['pages'] );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$items = TDPI_Sources::fetch( $source, $model, $conf );
		if ( ! is_wp_error( $items ) ) {
			set_transient( $key, $items, self::SOURCE_TTL );
		}
		return $items;
	}

	/**
	 * 같은 모델·같은 용량만 남기고 액세서리·구매글·잠금폰을 뺀다. 중고 거래글이면 새 제품도 뺀다.
	 */
	public static function filter_comparables( array $items, $model_id, $storage_gb, $is_new ) {
		$out = array();
		foreach ( $items as $it ) {
			$m = TDPI_Matcher::match( $it['title'] );
			if ( $m['excluded'] || $m['model_id'] !== $model_id ) {
				continue;
			}
			if ( TDPI_Matcher::is_locked( $it['title'] . ' ' . $it['text'] ) ) {
				continue;
			}
			$gb = $m['storage_gb'] ?? TDPI_Matcher::storage_from_text( $it['text'] );
			if ( $storage_gb && $gb !== $storage_gb ) {
				continue;
			}
			if ( ! $is_new && $m['is_new'] ) {
				continue;
			}
			$it['storage_gb'] = $gb;
			$out[]            = $it;
		}
		return $out;
	}

	/**
	 * 관리자 입력 출시가. 한 줄에 "모델id:용량=원" 또는 "모델id=원".
	 */
	public static function launch_price_krw( $model_id, $storage_gb, $table ) {
		$exact = null;
		$any   = null;
		foreach ( preg_split( '/\r?\n/', (string) $table ) as $line ) {
			if ( ! preg_match( '/^\s*([a-z0-9-]+)(?::(\d+))?\s*=\s*([\d,]+)\s*$/i', $line, $mm ) || $mm[1] !== $model_id ) {
				continue;
			}
			$krw = (float) str_replace( ',', '', $mm[3] );
			if ( '' !== $mm[2] && (int) $mm[2] === (int) $storage_gb ) {
				$exact = $krw;
			} elseif ( '' === $mm[2] && null === $any ) {
				$any = $krw;
			}
		}
		return $exact ?? $any;
	}

	/* ---------------------------------------------------------------
	 * 7일 판매 실측 관측
	 * ------------------------------------------------------------- */

	private static function record_observation( $source, array $it, $model_id, $storage_gb, $vnd ) {
		global $wpdb;
		if ( '' === $it['id'] || null === $vnd ) {
			return;
		}
		$now    = time();
		$listed = $it['listed_at'] ?: $now;
		// 등록 후 하루 넘게 지나서 처음 본 매물은 7일 생존 판단이 부정확하므로 기록하지 않는다.
		if ( $now - $listed > DAY_IN_SECONDS ) {
			return;
		}
		$table = self::obs_table();
		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE source = %s AND ad_id = %s", $source, $it['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $exists ) {
			return;
		}
		$wpdb->insert( $table, array(
			'source'     => $source,
			'ad_id'      => $it['id'],
			'model_id'   => $model_id,
			'storage_gb' => $storage_gb,
			'price_vnd'  => (int) round( $vnd ),
			'listed_at'  => gmdate( 'Y-m-d H:i:s', $listed ),
			'first_seen' => gmdate( 'Y-m-d H:i:s', $now ),
		) );
	}

	/** 같은 모델(·용량)의 판정 끝난 관측을 현재 시세 대비 비율로. */
	private static function observations_for( $model_id, $storage_gb, $median ) {
		global $wpdb;
		if ( ! $median ) {
			return array();
		}
		$table = self::obs_table();
		$sql   = "SELECT price_vnd, alive_7d FROM {$table} WHERE model_id = %s AND alive_7d IS NOT NULL";
		$args  = array( $model_id );
		if ( $storage_gb ) {
			$sql   .= ' AND storage_gb = %d';
			$args[] = $storage_gb;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY listed_at DESC LIMIT 1000', $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array( 'ratio' => $r['price_vnd'] / $median, 'gone_7d' => ! (int) $r['alive_7d'] );
		}
		return $out;
	}

	/**
	 * 등록 7~9일 된 관측 매물의 생존을 확인한다. 9일 넘게 확인 못 한 것과 90일 지난 관측은 지운다.
	 */
	public static function check_observations( $limit = 120 ) {
		global $wpdb;
		$table = self::obs_table();
		$from  = gmdate( 'Y-m-d H:i:s', time() - 9 * DAY_IN_SECONDS );
		$to    = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT source, ad_id FROM {$table} WHERE alive_7d IS NULL AND listed_at BETWEEN %s AND %s LIMIT %d", $from, $to, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $r ) {
			if ( 'chotot' !== $r['source'] ) {
				continue;
			}
			$alive = TDPI_Sources::chotot_alive( $r['ad_id'] );
			if ( null !== $alive ) {
				$wpdb->update( $table, array( 'alive_7d' => $alive ? 1 : 0 ), array( 'source' => $r['source'], 'ad_id' => $r['ad_id'] ) );
			}
			usleep( 500000 ); // 소스 부하를 줄이려 0.5초 간격.
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE alive_7d IS NULL AND listed_at < %s", $from ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE listed_at < %s", gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function observation_counts() {
		global $wpdb;
		$table = self::obs_table();
		return $wpdb->get_row( "SELECT COUNT(*) AS total, SUM(alive_7d IS NOT NULL) AS judged, SUM(alive_7d = 0) AS gone FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
