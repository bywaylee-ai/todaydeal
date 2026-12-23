<?php
/**
 * 시세 수집기 (가격 비교 · 7일 판매확률의 데이터 공급).
 *
 * - 베트남 중고: Chợ Tốt 공개 검색 JSON을 직접 수집한다(로그인 없음).
 * - 한국 출시가·한국 중고: 한국 IP가 필요해(번개장터·다나와는 해외 IP 차단) 직접 수집하지 않고,
 *   한국에 둔 중계 서버를 옵션 `todaydeal_kr_relay_url` 로 지정하면 거기서 받는다.
 *   중계 서버 응답 형식은 TD_Market_Insight 문서의 official / kr_used 와 같다.
 *
 * 약관·차단 위험을 줄이려고 원본 매물은 저장하지 않고 통계(사분위·중앙값·매물 수)만 저장한다.
 * 요청은 글당 최대 2번, 같은 글은 하루 한 번만 갱신한다.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TD_Market_Collector {
	const RUN_HOOK   = 'todaydeal_market_run';
	const DAILY_HOOK = 'todaydeal_market_daily';
	const META_QUERY = '_td_market_query';
	const ENDPOINT   = 'https://gateway.chotot.com/v1/public/ad-listing';
	const JUNK       = '/(\bốp\b|ốp lưng|\bcase\b|linh kiện|xác máy|\bxác\b|hỏng|mất nguồn|kẹt icloud|lock icloud|màn hình rời|cường lực|\bsạc\b|dây cáp|phụ kiện|thuê|cần mua|bao da|bản demo|mô hình)/iu';

	public static function init() {
		add_action( 'todaydeal_market_collect', array( __CLASS__, 'queue' ), 10, 1 );
		add_action( self::RUN_HOOK, array( __CLASS__, 'run' ), 10, 1 );
		add_action( self::DAILY_HOOK, array( __CLASS__, 'refresh_stale' ) );
		add_action( 'init', function () {
			if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
			}
		} );
	}

	/** 등록·수정 직후 화면을 막지 않도록 5초 뒤 백그라운드로 실행한다. */
	public static function queue( $post_id ) {
		if ( ! wp_next_scheduled( self::RUN_HOOK, array( (int) $post_id ) ) ) {
			wp_schedule_single_event( time() + 5, self::RUN_HOOK, array( (int) $post_id ) );
		}
	}

	/** 검색어: 직접 지정한 값 > 상품 고유명 > 제목. */
	public static function query_for( $post_id ) {
		foreach ( array( self::META_QUERY, TD_Post_Type::META_PRODUCT_NAME ) as $key ) {
			$v = trim( (string) get_post_meta( $post_id, $key, true ) );
			if ( '' !== $v ) {
				return $v;
			}
		}
		return trim( wp_strip_all_tags( get_the_title( $post_id ) ) );
	}

	/** Chợ Tốt 카테고리: 휴대폰 5010, 노트북 5030. 그 밖은 전체 검색(노이즈가 많아 표본이 적으면 "참고용"). */
	public static function chotot_category( $post_id ) {
		$names = strtolower( implode( ' ', wp_list_pluck( TD_Taxonomy_Adapter::get_listing_terms( $post_id ), 'name' ) ) . ' ' . get_the_title( $post_id ) );
		if ( preg_match( '/휴대폰|스마트폰|폰|아이폰|갤럭시|phone|iphone|điện thoại/u', $names ) ) {
			return 5010;
		}
		if ( preg_match( '/노트북|맥북|laptop|macbook/u', $names ) ) {
			return 5030;
		}
		return 0;
	}

	public static function run( $post_id ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );
		if ( ! $post || TD_Post_Type::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return;
		}
		$query = self::query_for( $post_id );
		if ( '' === $query ) {
			return;
		}
		$stats = TD_Market_Insight::load_stats( $post_id ) ?: array();

		$vn = self::collect_chotot( $query, self::chotot_category( $post_id ) );
		if ( $vn ) {
			$stats['vn_used'] = $vn;
		}

		$relay = trim( (string) get_option( 'todaydeal_kr_relay_url', '' ) );
		if ( $relay ) {
			$kr = self::collect_relay( $relay, $query );
			foreach ( array( 'official', 'kr_used' ) as $k ) {
				if ( ! empty( $kr[ $k ] ) ) {
					$stats[ $k ] = $kr[ $k ];
				}
			}
		}

		$stats['updated'] = time();
		if ( ! empty( $stats['vn_used'] ) || ! empty( $stats['kr_used'] ) || ! empty( $stats['official'] ) ) {
			TD_Market_Insight::save_stats( $post_id, $stats );
		}
	}

	/** 하루 이상 지난 공개 글을 한 번에 최대 20건 갱신한다. */
	public static function refresh_stale() {
		$ids = get_posts( array(
			'post_type'      => TD_Post_Type::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => 20,
			'fields'         => 'ids',
			'meta_query'     => array( array( 'key' => TD_Post_Type::META_STATUS, 'value' => array( 'open' ), 'compare' => 'IN' ) ),
		) );
		foreach ( $ids as $i => $id ) {
			$s = TD_Market_Insight::load_stats( $id );
			if ( ! $s || ( time() - (int) ( $s['updated'] ?? 0 ) ) > DAY_IN_SECONDS ) {
				wp_schedule_single_event( time() + 30 * ( $i + 1 ), self::RUN_HOOK, array( (int) $id ) );
			}
		}
	}

	private static function collect_chotot( $query, $cg ) {
		$prices = array();
		for ( $page = 0; $page < 2; $page++ ) {
			$args = array( 'q' => $query, 'limit' => 50, 'o' => $page * 50 );
			if ( $cg ) {
				$args['cg'] = $cg;
			}
			$res = wp_remote_get( add_query_arg( $args, self::ENDPOINT ), array( 'timeout' => 15, 'user-agent' => 'Mozilla/5.0 (compatible; TodayDealBot/1.0; +https://todaydeal.app)' ) );
			if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
				break;
			}
			$data = json_decode( wp_remote_retrieve_body( $res ), true );
			$ads  = $data['ads'] ?? array();
			foreach ( $ads as $ad ) {
				$p = (float) ( $ad['price'] ?? 0 );
				if ( $p < 100000 || ! empty( $ad['giveaway'] ) || preg_match( self::JUNK, (string) ( $ad['subject'] ?? '' ) ) ) {
					continue;
				}
				$prices[] = $p;
			}
			if ( count( $ads ) < 50 ) {
				break;
			}
		}
		return self::summarize( $prices, 'VND', 'listed', array( 'Chợ Tốt' ) );
	}

	private static function collect_relay( $url, $query ) {
		$res = wp_remote_get( add_query_arg( 'q', rawurlencode( $query ), $url ), array( 'timeout' => 20 ) );
		if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return array();
		}
		$d = json_decode( wp_remote_retrieve_body( $res ), true );
		return is_array( $d ) ? $d : array();
	}

	/** IQR 밖 이상치를 빼고 사분위·중앙값·표본 수만 남긴다. 표본이 3건 미만이면 버린다. */
	public static function summarize( array $prices, $currency, $basis, array $sources ) {
		sort( $prices );
		if ( count( $prices ) < 3 ) {
			return null;
		}
		$q = function ( array $a, $p ) {
			$i = ( count( $a ) - 1 ) * $p;
			$f = (int) floor( $i );
			$c = (int) ceil( $i );
			return $a[ $f ] + ( $a[ $c ] - $a[ $f ] ) * ( $i - $f );
		};
		$iqr   = $q( $prices, .75 ) - $q( $prices, .25 );
		$lo    = $q( $prices, .25 ) - 1.5 * $iqr;
		$hi    = $q( $prices, .75 ) + 1.5 * $iqr;
		$clean = array_values( array_filter( $prices, function ( $p ) use ( $lo, $hi ) {
			return $p >= $lo && $p <= $hi;
		} ) );
		if ( count( $clean ) < 3 ) {
			return null;
		}
		return array(
			'currency' => $currency,
			'p25'      => round( $q( $clean, .25 ) ),
			'median'   => round( $q( $clean, .5 ) ),
			'p75'      => round( $q( $clean, .75 ) ),
			'n'        => count( $clean ),
			'basis'    => $basis,
			'sources'  => $sources,
		);
	}
}

TD_Market_Collector::init();
