<?php
/**
 * 외부 시세 소스 수집기와 환율.
 *
 * 각 소스는 [ ['id'=>string, 'title'=>string, 'text'=>string, 'price'=>float, 'currency'=>string, 'url'=>string, 'listed_at'=>int], ... ]
 * 형태의 원시 매물 목록을 돌려준다. 모델·용량 매칭과 필터는 TDPI_Service 가 한다.
 *
 * 확인 상태 (2026-12-21, 0단계 수집 검증: 20개 모델 1,974건):
 *   chotot      공개 JSON 정상. 오프셋(o)으로 페이지 이동. 기본 켜짐.
 *   bunjang     search/v8/web/search 정상(구 find_v2 는 404). nextCursor 로 페이지 이동. 판매중만 나온다. 기본 켜짐.
 *   wildberries search.wb.ru 403 → 기본 꺼짐. 러시아 시세는 다른 경로가 필요하다.
 *
 * @package TodayDealPriceInsight
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TDPI_Sources {

	const UA = 'Mozilla/5.0 (compatible; TodayDealPriceInsight/0.1; +https://todaydeal.app)';

	/** 소스 → 시장 키. */
	const MARKET = array(
		'chotot'      => 'vn_used',
		'bunjang'     => 'kr_used',
		'wildberries' => 'ru_ref',
	);

	/** 소스 → 검색어 언어 (models.json 의 query). */
	const QUERY_LANG = array(
		'chotot'      => 'vi',
		'bunjang'     => 'ko',
		'wildberries' => 'en',
	);

	public static function defaults() {
		return array(
			'chotot'      => array( 'enabled' => 1, 'pages' => 2, 'url' => 'https://gateway.chotot.com/v1/public/ad-listing?cg=5010&limit=60&st=s,k&q={q}' ),
			'bunjang'     => array( 'enabled' => 1, 'pages' => 3, 'url' => 'https://api.bunjang.co.kr/api/search/v8/web/search?policyKey=pw.product.keyword&size=60&q={q}' ),
			'wildberries' => array( 'enabled' => 0, 'pages' => 1, 'url' => 'https://search.wb.ru/exactmatch/ru/common/v4/search?appType=1&curr=rub&dest=-1257786&resultset=catalog&sort=popular&query={q}' ),
		);
	}

	public static function query_for( $source, array $model ) {
		$lang = self::QUERY_LANG[ $source ] ?? 'en';
		return $model['query'][ $lang ] ?? $model['name'];
	}

	/**
	 * 소스 하나를 모델 검색어로 여러 페이지 검색한다. 첫 페이지가 실패하면 WP_Error.
	 */
	public static function fetch( $source, array $model, array $conf ) {
		$base  = str_replace( '{q}', rawurlencode( self::query_for( $source, $model ) ), $conf['url'] );
		$pages = max( 1, min( 5, (int) ( $conf['pages'] ?? 1 ) ) );
		$out   = array();
		$next  = '';
		for ( $page = 0; $page < $pages; $page++ ) {
			$url = $base;
			if ( $page > 0 ) {
				if ( 'chotot' === $source ) {
					$url .= '&o=' . ( 60 * $page );
				} elseif ( 'bunjang' === $source && $next ) {
					$url .= '&cursor=' . rawurlencode( $next );
				} else {
					break;
				}
				sleep( 1 ); // 소스 부하를 줄이려 페이지 사이 1초.
			}
			$data = self::get_json( $source, $url );
			if ( is_wp_error( $data ) ) {
				if ( 0 === $page ) {
					return $data;
				}
				break;
			}
			$fn    = 'parse_' . $source;
			$items = self::$fn( $data );
			$out   = array_merge( $out, $items );
			$next  = 'bunjang' === $source ? (string) ( $data['data']['responses']['mainGrid']['searchResponse']['nextCursor'] ?? '' ) : '';
			if ( ! $items || ( 'bunjang' === $source && ! $next ) ) {
				break;
			}
		}
		return $out;
	}

	private static function get_json( $source, $url ) {
		$headers = array( 'User-Agent' => self::UA, 'Accept' => 'application/json' );
		if ( 'bunjang' === $source ) {
			$headers['Referer'] = 'https://m.bunjang.co.kr/';
		}
		$resp = wp_remote_get( $url, array( 'timeout' => 20, 'headers' => $headers ) );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		if ( 200 !== $code ) {
			return new WP_Error( 'tdpi_http', "{$source} HTTP {$code}" );
		}
		$data = json_decode( wp_remote_retrieve_body( $resp ), true );
		return is_array( $data ) ? $data : new WP_Error( 'tdpi_json', "{$source} invalid JSON" );
	}

	public static function parse_chotot( array $data ) {
		$out = array();
		foreach ( (array) ( $data['ads'] ?? array() ) as $ad ) {
			if ( ( $ad['type'] ?? 's' ) !== 's' || ! empty( $ad['is_price_not_valid'] ) || empty( $ad['price'] ) ) {
				continue;
			}
			$out[] = array(
				'id'        => (string) ( $ad['list_id'] ?? $ad['ad_id'] ?? '' ),
				'title'     => (string) ( $ad['subject'] ?? '' ),
				'text'      => mb_substr( (string) ( $ad['body'] ?? '' ), 0, 300 ),
				'price'     => (float) $ad['price'],
				'currency'  => 'VND',
				'url'       => isset( $ad['list_id'] ) ? 'https://www.chotot.com/' . (int) $ad['list_id'] . '.htm' : '',
				'listed_at' => isset( $ad['list_time'] ) ? (int) floor( $ad['list_time'] / 1000 ) : 0,
			);
		}
		return $out;
	}

	public static function parse_bunjang( array $data ) {
		$out = array();
		foreach ( (array) ( $data['data']['responses']['mainGrid']['searchResponse']['data'] ?? array() ) as $it ) {
			// 광고 상품(대부분 매입·수리 업자)과 판매중이 아닌 것은 뺀다.
			if ( ( $it['type'] ?? '' ) !== 'PRODUCT' || ! empty( $it['ad'] ) || ( $it['status'] ?? 'SELLING' ) !== 'SELLING' ) {
				continue;
			}
			$price = (float) preg_replace( '/[^\d.]/', '', (string) ( $it['price'] ?? '' ) );
			if ( $price <= 0 ) {
				continue;
			}
			$pid   = (string) ( $it['pid'] ?? '' );
			$out[] = array(
				'id'        => $pid,
				'title'     => (string) ( $it['name'] ?? '' ),
				'text'      => '',
				'price'     => $price,
				'currency'  => 'KRW',
				'url'       => $pid ? 'https://m.bunjang.co.kr/products/' . rawurlencode( $pid ) : '',
				'listed_at' => ! empty( $it['updatedAt'] ) ? (int) strtotime( $it['updatedAt'] ) : 0,
			);
		}
		return $out;
	}

	public static function parse_wildberries( array $data ) {
		$out = array();
		foreach ( (array) ( $data['data']['products'] ?? $data['products'] ?? array() ) as $p ) {
			$kop = $p['salePriceU'] ?? ( $p['sizes'][0]['price']['product'] ?? 0 );
			if ( ! $kop ) {
				continue;
			}
			$out[] = array(
				'id'        => (string) ( $p['id'] ?? '' ),
				'title'     => trim( ( $p['brand'] ?? '' ) . ' ' . ( $p['name'] ?? '' ) ),
				'text'      => '',
				'price'     => $kop / 100,
				'currency'  => 'RUB',
				'url'       => isset( $p['id'] ) ? 'https://www.wildberries.ru/catalog/' . (int) $p['id'] . '/detail.aspx' : '',
				'listed_at' => 0,
			);
		}
		return $out;
	}

	/**
	 * Chợ Tốt 매물이 아직 게시 중인지 (7일 판매 관측용). null = 확인 실패.
	 */
	public static function chotot_alive( $list_id ) {
		$resp = wp_remote_get( 'https://gateway.chotot.com/v1/public/ad-listing/' . rawurlencode( $list_id ), array(
			'timeout' => 10,
			'headers' => array( 'User-Agent' => self::UA ),
		) );
		if ( is_wp_error( $resp ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		if ( 404 === $code ) {
			return false;
		}
		if ( 200 !== $code ) {
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $resp ), true );
		$st   = $data['ad']['status'] ?? 'active';
		return 'active' === $st || '' === $st;
	}

	/* ---------------------------------------------------------------
	 * 환율 (open.er-api.com, VND 기준). 12시간 캐시, 실패 시 마지막 값.
	 * ------------------------------------------------------------- */

	const FX_OPT = 'tdpi_fx_vnd';

	/** 1 VND 당 각 통화 금액. */
	public static function fx_rates() {
		$cached = get_transient( self::FX_OPT );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$resp = wp_remote_get( 'https://open.er-api.com/v6/latest/VND', array( 'timeout' => 10 ) );
		if ( ! is_wp_error( $resp ) && 200 === (int) wp_remote_retrieve_response_code( $resp ) ) {
			$data = json_decode( wp_remote_retrieve_body( $resp ), true );
			if ( isset( $data['rates']['KRW'], $data['rates']['RUB'], $data['rates']['USD'] ) ) {
				$rates = array(
					'VND'        => 1.0,
					'KRW'        => (float) $data['rates']['KRW'],
					'RUB'        => (float) $data['rates']['RUB'],
					'USD'        => (float) $data['rates']['USD'],
					'updated_at' => (int) ( $data['time_last_update_unix'] ?? time() ),
				);
				set_transient( self::FX_OPT, $rates, 12 * HOUR_IN_SECONDS );
				update_option( self::FX_OPT, $rates, false );
				return $rates;
			}
		}
		$last = get_option( self::FX_OPT );
		return is_array( $last ) ? $last : null;
	}

	/** 금액을 VND 로. 환율이 없으면 null. */
	public static function to_vnd( $amount, $currency, $rates ) {
		$currency = strtoupper( (string) $currency );
		if ( 'VND' === $currency ) {
			return (float) $amount;
		}
		if ( ! $rates || empty( $rates[ $currency ] ) ) {
			return null;
		}
		return (float) $amount / (float) $rates[ $currency ];
	}
}
