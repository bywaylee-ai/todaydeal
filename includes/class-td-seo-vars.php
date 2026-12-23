<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rank Math 사용자 변수 (v0.3.8).
 *
 * 거래글(todaydeal_deal)의 메타 정보를 Rank Math 제목·디스크립션에 %td_title% 같은 변수로 쓸 수 있게 한다.
 * Rank Math가 없으면 아무 것도 하지 않는다. 거래글이 아닌 화면에서는 빈 문자열을 돌려준다.
 *
 *  %td_title%    거래글 제목
 *  %td_product%  상품명 (여러 상품이면 상품명을 쉼표로 연결, 없으면 거래글 제목)
 *  %td_price%    금액만 (예: 3,200,000 / 구해요는 범위, 여러 상품은 최저가~최고가). 통화는 %td_currency%
 *  %td_currency% 통화 (예: VND)
 *  %td_city%     도시 (예: Ho Chi Minh City)
 *  %td_place%    거래 위치 (거점·장소명)
 *  %td_date%     등록일 (거래 도시 현지 날짜, Y-m-d)
 *  %td_content%  상품 내용 상세 (태그 제거, 최대 160자)
 */
class TD_SEO_Vars {
	const CONTENT_MAX = 160;

	public static function init() {
		add_action( 'rank_math/vars/register_extra_replacements', array( __CLASS__, 'register' ) );
	}

	private static function vars() {
		return array(
			'td_title'   => array( '거래글 제목', 'TodayDeal 거래글 제목' ),
			'td_product' => array( '상품명', 'TodayDeal 상품명 (여러 상품이면 쉼표로 연결, 없으면 거래글 제목)' ),
			'td_price'   => array( '가격', 'TodayDeal 금액만, 통화 제외 (구해요·여러 상품은 범위)' ),
			'td_currency' => array( '통화', 'TodayDeal 가격 통화 (예: VND)' ),
			'td_city'    => array( '도시', 'TodayDeal 거래 도시' ),
			'td_place'   => array( '거래 위치', 'TodayDeal 거래 장소(거점) 이름' ),
			'td_date'    => array( '등록일', 'TodayDeal 거래글 등록일 (도시 현지 날짜)' ),
			'td_content' => array( '상품 내용 상세', 'TodayDeal 상품 상세 설명 (최대 160자)' ),
		);
	}

	public static function register() {
		if ( ! function_exists( 'rank_math_register_var_replacement' ) ) {
			return;
		}
		$example_post = self::current_post();
		if ( ! $example_post && is_admin() ) {
			// 설정 화면(제목 & 메타 등)에는 현재 글이 없다 → 최근 거래글 값을 예시로 보여준다.
			$latest = get_posts( array( 'post_type' => TD_Post_Type::POST_TYPE, 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids' ) );
			$example_post = $latest ? get_post( $latest[0] ) : null;
		}
		foreach ( self::vars() as $id => $meta ) {
			$cb = function ( $var_args = '', $args = array() ) use ( $id ) {
				return self::value( $id, self::post_from( $args ) );
			};
			rank_math_register_var_replacement(
				$id,
				array(
					'name'        => 'TodayDeal ' . $meta[0],
					'description' => $meta[1],
					'variable'    => $id,
					'example'     => $example_post ? self::value( $id, $example_post ) : '',
				),
				$cb
			);
		}

		// 언어별 변수: %td_title_vi%, %td_product_en% … (켜진 언어만, 기본 vi). 번역이 없으면 원문.
		foreach ( TD_SEO_I18n::all_langs() as $suffix ) {
			$lang_label = TD_SEO_I18n::LANGS[ $suffix ][1];
			foreach ( self::vars() as $id => $meta ) {
				$vid = $id . '_' . $suffix;
				$cb  = function ( $var_args = '', $args = array() ) use ( $id, $suffix ) {
					return self::value_lang( $id, $suffix, self::post_from( $args ) );
				};
				rank_math_register_var_replacement(
					$vid,
					array(
						'name'        => 'TodayDeal ' . $meta[0] . ' (' . $lang_label . ')',
						'description' => $meta[1] . ' — ' . $lang_label . ' 번역(없으면 원문)',
						'variable'    => $vid,
						'example'     => $example_post ? self::value_lang( $id, $suffix, $example_post ) : '',
					),
					$cb
				);
			}
		}
	}

	/** 언어별 값. 번역 필드는 저장된 번역(없으면 원문), 가격·날짜는 언어별 표기. */
	public static function value_lang( $id, $suffix, $post ) {
		if ( ! $post ) {
			return '';
		}
		$field = substr( $id, 3 ); // td_title → title
		if ( in_array( $field, TD_SEO_I18n::FIELDS, true ) ) {
			$t = TD_SEO_I18n::get( $post->ID, $suffix );
			if ( $t && '' !== (string) ( $t[ $field ] ?? '' ) ) {
				$v = (string) $t[ $field ];
				return ( 'content' === $field && mb_strlen( $v ) > self::CONTENT_MAX ) ? rtrim( mb_substr( $v, 0, self::CONTENT_MAX - 1 ) ) . '…' : $v;
			}
			return self::value( $id, $post );
		}
		if ( 'price' === $field ) {
			$v = self::value( $id, $post );
			// vi·ru: 3.200.000 VND (천 단위 점)
			return in_array( $suffix, array( 'vi', 'ru' ), true ) ? strtr( $v, array( ',' => '.' ) ) : $v;
		}
		if ( 'date' === $field ) {
			$v = self::value( $id, $post ); // Y-m-d
			if ( $v && in_array( $suffix, array( 'vi', 'ru' ), true ) ) {
				$d = DateTime::createFromFormat( 'Y-m-d', $v );
				return $d ? $d->format( 'ru' === $suffix ? 'd.m.Y' : 'd/m/Y' ) : $v;
			}
			return $v;
		}
		return self::value( $id, $post );
	}

	/** Rank Math가 넘겨준 대상 객체, 없으면 현재 글. 거래글이 아니면 null. */
	private static function post_from( $args ) {
		$post = ( is_object( $args ) && isset( $args->ID ) ) ? get_post( $args->ID ) : self::current_post();
		return ( $post && TD_Post_Type::POST_TYPE === $post->post_type ) ? $post : null;
	}

	private static function current_post() {
		if ( is_admin() ) {
			$id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$post = $id ? get_post( $id ) : null;
		} else {
			$post = is_singular() ? get_queried_object() : get_post();
		}
		return ( $post instanceof WP_Post && TD_Post_Type::POST_TYPE === $post->post_type ) ? $post : null;
	}

	public static function value( $id, $post ) {
		if ( ! $post ) {
			return '';
		}
		$l = TD_Listings::to_response( (int) $post->ID );
		if ( is_wp_error( $l ) ) {
			return '';
		}
		switch ( $id ) {
			case 'td_title':
				return (string) $l['title'];
			case 'td_product':
				return self::product( $l );
			case 'td_price':
				return self::price( $l );
			case 'td_currency':
				return '' === self::price( $l ) ? '' : self::currency( $l );
			case 'td_city':
				return (string) ( $l['location']['city'] ?? '' );
			case 'td_place':
				return (string) ( $l['location']['place_name'] ?? '' ) ?: (string) ( $l['preferred_place'] ?? '' );
			case 'td_date':
				$d = date_create_immutable( $l['created_at'] );
				return $d ? $d->setTimezone( TD_Listings::city_timezone( $l['location']['city'] ?? '' )['timezone'] )->format( 'Y-m-d' ) : '';
			case 'td_content':
				$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( (string) $l['description'] ) ) ) );
				return mb_strlen( $text ) > self::CONTENT_MAX ? rtrim( mb_substr( $text, 0, self::CONTENT_MAX - 1 ) ) . '…' : $text;
		}
		return '';
	}

	private static function product( array $l ) {
		if ( ! empty( $l['items'] ) ) {
			$names = array_filter( wp_list_pluck( $l['items'], 'name' ) );
			if ( $names ) {
				return implode( ', ', $names );
			}
		}
		return ! empty( $l['product_name'] ) ? (string) $l['product_name'] : (string) $l['title'];
	}

	/**
	 * 거래글 가격을 숫자로: array( min, max, currency ). 가격이 없으면 null.
	 * 여러 상품은 상품 가격의 최저·최고, 팔아요는 min = max, 구해요는 희망 범위.
	 * 구조화 데이터(TD_Schema)도 이 값을 쓴다.
	 */
	public static function price_range( array $l ) {
		if ( ! empty( $l['items'] ) ) {
			$prices = array_filter( array_map( 'floatval', wp_list_pluck( $l['items'], 'price' ) ) );
			if ( $prices ) {
				return array( min( $prices ), max( $prices ), $l['items'][0]['currency'] ?: $l['currency'] );
			}
		}
		if ( '' === (string) $l['price_min'] ) {
			return null;
		}
		$min = (float) $l['price_min'];
		$max = 'sell' === $l['listing_type'] ? $min : max( $min, (float) $l['price_max'] );
		return array( $min, $max, (string) $l['currency'] );
	}

	/** 금액만: "3,200,000" 또는 "1,000,000 ~ 2,000,000". */
	private static function price( array $l ) {
		$r = self::price_range( $l );
		if ( ! $r ) {
			return '';
		}
		return number_format( $r[0] ) . ( $r[1] > $r[0] ? ' ~ ' . number_format( $r[1] ) : '' );
	}

	private static function currency( array $l ) {
		$r = self::price_range( $l );
		return $r ? $r[2] : (string) $l['currency'];
	}
}
