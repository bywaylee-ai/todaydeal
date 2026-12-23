<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rank Math 구조화 데이터: 거래글 상세의 Product + Offer (v0.12.x).
 *
 * Rank Math의 `rank_math/json_ld` 그래프에 거래글 데이터로 만든 Product를 넣는다.
 * 글마다 Schema Generator로 손으로 채우지 않아도 가격·통화·재고·상태가 자동으로 나간다.
 *
 *  - 대상: 공개 상태(PUBLIC_VISIBLE_STATUSES)의 팔아요(sell) 글. 구해요(buy)는 파는 제안이 아니라 제외.
 *  - 제외 카테고리: 부동산/점포(및 하위) — 상품이 아니다. `todaydeal/schema/excluded_categories` 필터로 조정.
 *  - Review·AggregateRating은 넣지 않는다. TD_Ratings는 거래 상대방(사람) 평가라 상품 리뷰가 아니며,
 *    상품 리뷰로 표시하면 Google 구조화 데이터 지침 위반이다.
 *  - 거래글 Schema 타입이 Rank Math 설정에서 꺼져 있어도 WebPage·Organization 등 공통 그래프가 함께 나가도록
 *    `rank_math/schema/add_global_entities`를 켠다.
 *  - 글에 Rank Math 스키마를 직접 만들어 둔 경우(Schema Generator)는 그 설정을 우선하고 여기서는 넣지 않는다.
 */
class TD_Schema {
	const EXCLUDED_CATEGORIES = array( 'real-estate-store' );
	const DESC_MAX            = 500;
	const IMAGE_MAX           = 5;

	/** 거래 상태 → schema.org 재고 상태. */
	const AVAILABILITY = array(
		'open'      => 'https://schema.org/InStock',
		'reserved'  => 'https://schema.org/LimitedAvailability',
		'completed' => 'https://schema.org/SoldOut',
		'expired'   => 'https://schema.org/Discontinued',
	);

	public static function init() {
		add_filter( 'rank_math/schema/add_global_entities', array( __CLASS__, 'global_entities' ), 20 );
		add_filter( 'rank_math/json_ld', array( __CLASS__, 'add' ), 99, 2 );
	}

	/** 상세 화면의 거래글(WP_Post), 아니면 null. */
	private static function current_listing_post() {
		if ( ! is_singular( TD_Post_Type::POST_TYPE ) ) {
			return null;
		}
		$post = get_queried_object();
		return $post instanceof WP_Post ? $post : null;
	}

	/** 이 거래글에 Product를 넣을지. */
	public static function is_eligible( $post_id ) {
		if ( 'sell' !== get_post_meta( $post_id, TD_Post_Type::META_LISTING_TYPE, true ) ) {
			return false;
		}
		if ( ! in_array( get_post_meta( $post_id, TD_Post_Type::META_STATUS, true ), TD_Listings::PUBLIC_VISIBLE_STATUSES, true ) ) {
			return false;
		}
		$excluded = (array) apply_filters( 'todaydeal/schema/excluded_categories', self::EXCLUDED_CATEGORIES );
		foreach ( TD_Taxonomy_Adapter::get_listing_terms( $post_id ) as $term ) {
			$slugs = array( $term->slug );
			foreach ( get_ancestors( $term->term_id, $term->taxonomy ) as $ancestor_id ) {
				$ancestor = get_term( $ancestor_id, $term->taxonomy );
				if ( $ancestor && ! is_wp_error( $ancestor ) ) {
					$slugs[] = $ancestor->slug;
				}
			}
			if ( array_intersect( $slugs, $excluded ) ) {
				return false;
			}
		}
		return (bool) apply_filters( 'todaydeal/schema/product_enabled', true, $post_id );
	}

	/** Rank Math 스키마를 글에 직접 둔 경우(Schema Generator) 그쪽을 우선한다. */
	private static function has_manual_schema( $post_id ) {
		return class_exists( '\RankMath\Schema\DB' ) && ! empty( \RankMath\Schema\DB::get_schemas( $post_id ) );
	}

	public static function global_entities( $can_add ) {
		$post = self::current_listing_post();
		return ( $post && self::is_eligible( $post->ID ) ) ? true : $can_add;
	}

	/**
	 * @param array $data   Rank Math JSON-LD 그래프(키 → 엔티티).
	 * @param mixed $jsonld Rank Math JsonLD 인스턴스.
	 */
	public static function add( $data, $jsonld = null ) {
		$post = self::current_listing_post();
		if ( ! $post || ! self::is_eligible( $post->ID ) || self::has_manual_schema( $post->ID ) ) {
			return $data;
		}
		$product = self::product( $post->ID, $data );
		if ( $product ) {
			$data['TodayDealProduct'] = $product;
		}
		return $data;
	}

	/** Product 엔티티. 가격이 없으면 null(Offer 없는 Product는 리치 결과 대상이 아니다). */
	public static function product( $post_id, array $data = array() ) {
		$l = TD_Listings::to_response( (int) $post_id );
		if ( is_wp_error( $l ) ) {
			return null;
		}
		$l     = class_exists( 'TD_Content_I18n' ) ? TD_Content_I18n::localize( $l ) : $l;
		$range = TD_SEO_Vars::price_range( $l );
		if ( ! $range || $range[0] <= 0 || '' === $range[2] ) {
			return null;
		}

		$page_id = ! empty( $data['WebPage']['@id'] ) ? $data['WebPage']['@id'] : get_permalink( $post_id ) . '#webpage';
		$url     = preg_replace( '/#webpage$/', '', $page_id );
		$multi   = ! empty( $l['items'] ) && count( $l['items'] ) > 1;

		$product = array(
			'@type'            => 'Product',
			'@id'              => $url . '#product',
			'name'             => $multi ? (string) $l['title'] : ( (string) $l['product_name'] ?: (string) $l['title'] ),
			'description'      => self::description( $l ),
			'url'              => $url,
			'image'            => self::images( $l ),
			'category'         => self::category( $post_id ),
			'mainEntityOfPage' => array( '@id' => $page_id ),
		);

		$offer = array(
			'url'           => $url,
			'priceCurrency' => $range[2],
			'availability'  => self::AVAILABILITY[ $l['status'] ] ?? 'https://schema.org/InStock',
			'itemCondition' => self::condition( (string) $l['condition'] ),
			'seller'        => self::seller( $l ),
		);
		if ( $multi ) {
			$offer = array_merge( array(
				'@type'      => 'AggregateOffer',
				'lowPrice'   => self::amount( $range[0] ),
				'highPrice'  => self::amount( $range[1] ),
				'offerCount' => count( $l['items'] ),
			), $offer );
		} else {
			$offer = array_merge( array(
				'@type' => 'Offer',
				'price' => self::amount( $range[0] ),
			), $offer );
		}
		$valid_until = self::valid_until( $l );
		if ( $valid_until ) {
			$offer['priceValidUntil'] = $valid_until;
		}
		$place = self::place( $l );
		if ( $place ) {
			$offer['availableAtOrFrom'] = $place;
		}
		$product['offers'] = array_filter( $offer );

		return array_filter( (array) apply_filters( 'todaydeal/schema/product', $product, $l ) );
	}

	/** 소수점 없는 숫자 문자열(통화 기호·천 단위 구분 없음). */
	private static function amount( $value ) {
		return (string) round( (float) $value );
	}

	private static function description( array $l ) {
		$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( (string) $l['description'] ) ) ) );
		return mb_strlen( $text ) > self::DESC_MAX ? rtrim( mb_substr( $text, 0, self::DESC_MAX - 1 ) ) . '…' : $text;
	}

	private static function images( array $l ) {
		$urls = array();
		foreach ( array_slice( (array) $l['media_ids'], 0, self::IMAGE_MAX ) as $media_id ) {
			$src = wp_get_attachment_image_url( (int) $media_id, 'large' );
			if ( $src ) {
				$urls[] = $src;
			}
		}
		return $urls;
	}

	/** 가장 세부 카테고리 경로: "패션/의류/잡화 > 아우터". */
	private static function category( $post_id ) {
		$terms = TD_Taxonomy_Adapter::get_listing_terms( $post_id );
		if ( ! $terms ) {
			return '';
		}
		$deepest = null;
		$depth   = -1;
		foreach ( $terms as $term ) {
			$d = count( get_ancestors( $term->term_id, $term->taxonomy ) );
			if ( $d > $depth ) {
				$deepest = $term;
				$depth   = $d;
			}
		}
		$names = array();
		foreach ( array_reverse( get_ancestors( $deepest->term_id, $deepest->taxonomy ) ) as $ancestor_id ) {
			$ancestor = get_term( $ancestor_id, $deepest->taxonomy );
			if ( $ancestor && ! is_wp_error( $ancestor ) ) {
				$names[] = $ancestor->name;
			}
		}
		$names[] = $deepest->name;
		return implode( ' > ', $names );
	}

	/** 물품 상태 → 새 상품/중고. 새 상품 표현이 아니면 중고로 본다(중고 거래 마켓). */
	private static function condition( $condition ) {
		$c = mb_strtolower( trim( $condition ) );
		if ( '' === $c ) {
			return 'https://schema.org/UsedCondition';
		}
		foreach ( array( '새상품', '새 상품', '미개봉', '미사용', 'new', 'mới' ) as $word ) {
			if ( $c === $word || 0 === mb_strpos( $c, $word ) ) {
				return 'https://schema.org/NewCondition';
			}
		}
		return 'https://schema.org/UsedCondition';
	}

	private static function seller( array $l ) {
		$profile = TD_Users::public_profile( (int) $l['owner_user_id'] );
		if ( is_wp_error( $profile ) || empty( $profile['nickname'] ) ) {
			return null;
		}
		return array(
			'@type' => 'Person',
			'name'  => (string) $profile['nickname'],
			'url'   => TD_Shop::url( (int) $l['owner_user_id'] ),
		);
	}

	/** 만료 일시(UTC 저장) → 도시 현지 날짜 Y-m-d. 지난 날짜면 생략. */
	private static function valid_until( array $l ) {
		if ( empty( $l['expires_at'] ) ) {
			return '';
		}
		$ts = strtotime( $l['expires_at'] . ' UTC' );
		if ( ! $ts || $ts < time() ) {
			return '';
		}
		return wp_date( 'Y-m-d', $ts, TD_Listings::city_timezone( $l['location']['city'] ?? '' )['timezone'] );
	}

	/** 거래 장소(거점·지정 장소). */
	private static function place( array $l ) {
		$loc = (array) $l['location'];
		if ( empty( $loc['place_name'] ) && empty( $loc['city'] ) ) {
			return null;
		}
		$place = array(
			'@type'   => 'Place',
			'name'    => (string) ( $loc['place_name'] ?: $loc['city'] ),
			'address' => array_filter( array(
				'@type'           => 'PostalAddress',
				'addressLocality' => (string) $loc['city'],
				'addressCountry'  => (string) $loc['country'],
			) ),
		);
		if ( ! empty( $loc['latitude'] ) || ! empty( $loc['longitude'] ) ) {
			$place['geo'] = array(
				'@type'     => 'GeoCoordinates',
				'latitude'  => (float) $loc['latitude'],
				'longitude' => (float) $loc['longitude'],
			);
		}
		if ( ! empty( $loc['map_url'] ) ) {
			$place['hasMap'] = (string) $loc['map_url'];
		}
		return $place;
	}
}
