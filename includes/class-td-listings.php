<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Listing (`todaydeal_deal`) CRUD, type validation, status rules
 * (spec section 9).
 */
class TD_Listings {

	const TYPES        = array( 'sell', 'buy' );
	const STATUSES     = array( 'draft', 'open', 'reserved', 'completed', 'hidden', 'expired', 'deleted' );
	// Statuses that count toward the category/registration-limit "active" bucket.
	const ACTIVE_STATUSES = array( 'open', 'reserved' );
	// Statuses shown on the public single/archive front-end views (spec 9.1
	// "공개 전환"). `draft`, `hidden` and `deleted` are never reachable there,
	// even by direct URL, regardless of their underlying WP post_status.
	const PUBLIC_VISIBLE_STATUSES = array( 'open', 'reserved', 'completed', 'expired' );

	const CURRENCIES        = array( 'VND', 'USD', 'KRW' );
	const DEFAULT_CURRENCY  = 'VND';
	const MAX_PRICE         = 2000000000; // 20억

	// WP-LST-예약취소: `expires_at` 경과 시 `open` 상태 거래글이 자동 전환될
	// 목표 상태. 커스텀 포스트 "예약 발행"의 반대 개념 - 미래 시각에 발행
	// 상태를 거둬들인다. 기본값 `expired`는 기존 만료 동작과 완전히 동일하므로
	// 이 필드를 건드리지 않는 한 하위 호환이 깨지지 않는다.
	const ON_EXPIRE_ACTIONS      = array( 'expired', 'draft', 'hidden' );
	const DEFAULT_ON_EXPIRE_ACTION = 'expired';

	/**
	 * 도시가 속한 국가의 표준시. PLACE_PRESETS에 없는 도시는 사이트 시간대.
	 *
	 * @return array{timezone: DateTimeZone, label: string}
	 */
	public static function city_timezone( $city ) {
		foreach ( self::PLACE_PRESETS as $preset ) {
			foreach ( $preset['aliases'] as $alias ) {
				if ( 0 === strcasecmp( $alias, (string) $city ) ) {
					return array( 'timezone' => new DateTimeZone( $preset['timezone'] ), 'label' => $preset['tz_label'] );
				}
			}
		}
		return array( 'timezone' => wp_timezone(), 'label' => wp_timezone_string() );
	}

	public static function google_maps_api_key() {
		return (string) ( self::settings()['google_maps_api_key'] ?? '' );
	}

	/**
	 * 가능 시간 "HH:MM~HH:MM" → array(from, to). 형식이 다르면(이전 자유 텍스트) null.
	 */
	public static function parse_time_range( $value ) {
		return preg_match( '/^(\d{2}:\d{2})~(\d{2}:\d{2})$/', (string) $value, $m ) ? array( $m[1], $m[2] ) : null;
	}

	// 등록 폼(wp-admin/프런트엔드)의 선호 장소 선택지. 도시 순서가 곧 우선순위이며
	// 첫 도시와 그 첫 거점이 기본 선택값. `aliases`는 기존 거래글의 도시 값 매칭용.
	// 좌표는 각 구글맵 링크가 가리키는 장소 핀 좌표.
	const PLACE_PRESETS = array(
		'nha_trang'   => array(
			'label'    => 'Nha Trang',
			'country'  => 'VN',
			'city'     => 'Nha Trang',
			'timezone' => 'Asia/Ho_Chi_Minh',
			'tz_label' => '베트남 표준시 (UTC+7)',
			'aliases' => array( 'Nha Trang' ),
			'center'  => array( 12.2388, 109.1967 ), // 첫 방문 자동 지역 설정(가까운 도시) 기준 좌표
			'places'  => array(
				'smile_jewelry' => array(
					'place_name' => 'Smile Jewelry',
					'map_url'    => 'https://maps.app.goo.gl/t9ixy9FXjmfEdkQC8',
					'latitude'   => '12.2392888',
					'longitude'  => '109.1926797',
				),
			),
		),
		'ho_chi_minh' => array(
			'label'    => 'Ho Chi Minh',
			'country'  => 'VN',
			'city'     => 'Ho Chi Minh City',
			'timezone' => 'Asia/Ho_Chi_Minh',
			'tz_label' => '베트남 표준시 (UTC+7)',
			'aliases' => array( 'Ho Chi Minh City', 'Ho Chi Minh', 'HCM' ),
			'center'  => array( 10.7769, 106.7009 ),
			'places'  => array(
				'paris_baguette_sky_garden' => array(
					'place_name' => '파리바게트 스카이가든점',
					'map_url'    => 'https://maps.app.goo.gl/9xSNvMR5ccAMQcgT8',
					'latitude'   => '10.7314296',
					'longitude'  => '106.7065851',
				),
			),
		),
		'hanoi'       => array(
			'label'    => 'Hanoi',
			'country'  => 'VN',
			'city'     => 'Hanoi',
			'timezone' => 'Asia/Ho_Chi_Minh',
			'tz_label' => '베트남 표준시 (UTC+7)',
			'aliases' => array( 'Hanoi', 'Ha Noi', 'Hà Nội' ),
			'center'  => array( 21.0285, 105.8542 ),
			'places'  => array(
				// Lô 39 (TT4) Đỗ Đình Thiện, KDĐT Mỹ Đình - Mễ Trì, Từ Liêm. 좌표는 Đỗ Đình Thiện 도로 기준(OSM).
				'my_dinh_secret_garden' => array(
					'place_name' => '미딩 카페 시크릿 가든 (Secret Garden Café)',
					'map_url'    => 'https://www.google.com/maps/search/?api=1&query=Secret+Garden+Cafe%2C+L%C3%B4+39+TT4+%C4%90%E1%BB%97+%C4%90%C3%ACnh+Thi%E1%BB%87n%2C+M%E1%BB%B9+%C4%90%C3%ACnh%2C+H%C3%A0+N%E1%BB%99i',
					'latitude'   => '21.0175000',
					'longitude'  => '105.7797000',
				),
			),
		),
		'da_nang'     => array(
			'label'    => 'Da Nang',
			'country'  => 'VN',
			'city'     => 'Da Nang',
			'timezone' => 'Asia/Ho_Chi_Minh',
			'tz_label' => '베트남 표준시 (UTC+7)',
			'aliases' => array( 'Da Nang', 'Danang', 'Đà Nẵng' ),
			'center'  => array( 16.0544, 108.2022 ),
			'places'  => array(),
		),
	);

	/**
	 * 안전거래 거점 장소명 목록(PLACE_PRESETS의 모든 거점). 거래 장소가 이 중 하나면 안전거래다.
	 * 거점을 고르면 장소명이 거점 이름 그대로 저장되므로 장소명으로 판정·필터한다.
	 *
	 * @return string[]
	 */
	public static function safe_place_names() {
		$names = array();
		foreach ( self::PLACE_PRESETS as $preset ) {
			foreach ( $preset['places'] as $place ) {
				$names[] = $place['place_name'];
			}
		}
		return $names;
	}

	/** 거래 장소명이 거점(안전거래 장소)인지. */
	public static function is_safe_place( $place_name ) {
		return '' !== (string) $place_name && in_array( (string) $place_name, self::safe_place_names(), true );
	}

	/**
	 * Strips thousands-separator commas (the UI displays/accepts
	 * comma-grouped numbers) and enforces integer-only, non-negative,
	 * <= MAX_PRICE per spec 15.1 ("부동소수점 사용 금지").
	 *
	 * @return string|null cleaned digit string, or null if invalid.
	 */
	private static function sanitize_price( $raw ) {
		if ( null === $raw || '' === $raw ) {
			return '';
		}
		$clean = str_replace( ',', '', trim( (string) $raw ) );
		if ( ! preg_match( '/^\d+$/', $clean ) ) {
			return null;
		}
		if ( (float) $clean > self::MAX_PRICE ) {
			return null;
		}
		return $clean;
	}

	private static function forbidden_fields_for( $listing_type ) {
		return 'sell' === $listing_type
			? array( 'condition_preference', 'search_radius_km' )
			: array( 'condition', 'item_usage_period' );
	}

	private static function settings() {
		return get_option( 'todaydeal_settings', TD_Install::OPTION_DEFAULTS );
	}

	/* ---------------------------------------------------------------
	 * Create
	 * ------------------------------------------------------------- */

	public static function create( $user_id, array $input, $idempotency_key = '' ) {
		$cached = TD_Idempotency::find( $idempotency_key, 'create_listing', $user_id );
		if ( null !== $cached ) {
			return $cached;
		}

		$listing_type = sanitize_key( $input['listing_type'] ?? '' );
		if ( ! in_array( $listing_type, self::TYPES, true ) ) {
			return TD_Response::error( 'VALIDATION_ERROR', 'listing_type은 sell 또는 buy여야 합니다.', array( 'field' => 'listing_type' ) );
		}

		$limit_check = self::check_registration_limits( $user_id, $listing_type );
		if ( is_wp_error( $limit_check ) ) {
			return $limit_check;
		}

		// 멀티 상품 등록: `multi_items`가 있으면 한 거래글에 상품 목록을 저장한다.
		// 각 항목(상품명·스펙·구성·상태·희망가격·상품사진)을 검증하고, 대표(첫 번째)
		// 상품을 최상위 필드(상품명·가격·대표사진 갤러리)에 반영해 기존 뷰가 그대로 동작한다.
		$is_multi = ! empty( $input['multi_items'] ) && is_array( $input['multi_items'] );
		$items    = array();
		if ( $is_multi ) {
			$items = self::validate_items( $input['multi_items'] );
			if ( is_wp_error( $items ) ) {
				return $items;
			}
			$input['product_name'] = $items[0]['name'];
			$input['price_min']    = $items[0]['price'];
			$input['price_max']    = '';
			if ( empty( $input['media_ids'] ) ) {
				$input['media_ids'] = $items[0]['media_ids'];
			}
		}

		$validated = self::validate_type_fields( $listing_type, $input );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		if ( ! empty( $input['category_ids'] ) && ! TD_Taxonomy_Adapter::is_available() ) {
			return TD_Response::error( 'TAXONOMY_UNAVAILABLE', 'WooCommerce가 비활성화되어 카테고리를 지정할 수 없습니다.' );
		}

		$media_ids = array_map( 'intval', (array) ( $input['media_ids'] ?? array() ) );
		if ( ! empty( $media_ids ) ) {
			$owned = TD_Media::validate_ownership( $media_ids, $user_id );
			if ( is_wp_error( $owned ) ) {
				return $owned;
			}
		}

		// 멀티 모드: 대표 상품 이외 항목들의 사진 소유권도 함께 검증한다.
		if ( $is_multi ) {
			$all_item_media = array();
			foreach ( $items as $it ) {
				$all_item_media = array_merge( $all_item_media, $it['media_ids'] );
			}
			$owned = TD_Media::validate_ownership( array_map( 'intval', $all_item_media ), $user_id );
			if ( is_wp_error( $owned ) ) {
				return $owned;
			}
		}

		$category_ids = array_map( 'intval', (array) ( $input['category_ids'] ?? array() ) );
		$extra_values = TD_Category_Fields::validate_and_sanitize( $category_ids, (array) ( $input['extra_fields'] ?? array() ) );
		if ( is_wp_error( $extra_values ) ) {
			return $extra_values;
		}

		list( $title, $description, $translations, $source_language ) = self::extract_content( $input );
		if ( '' === trim( (string) $title ) ) {
			return TD_Response::error( 'VALIDATION_ERROR', '제목을 입력해주세요.', array( 'field' => 'title' ) );
		}

		$status = sanitize_key( $input['status'] ?? 'open' );
		if ( ! in_array( $status, array( 'draft', 'open' ), true ) ) {
			return TD_Response::error( 'INVALID_STATUS_TRANSITION', '등록 시점에는 draft 또는 open 상태만 지정할 수 있습니다.' );
		}

		$post_id = wp_insert_post(
			array(
				'post_type'    => TD_Post_Type::POST_TYPE,
				'post_title'   => wp_strip_all_tags( $title ),
				'post_content' => wp_kses_post( $description ),
				'post_status'  => TD_Post_Type::wp_post_status_for( $status ),
				'post_author'  => $user_id,
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return TD_Response::error( 'INTERNAL_ERROR', '거래글 생성에 실패했습니다.' );
		}

		update_post_meta( $post_id, TD_Post_Type::META_OWNER, $user_id );
		update_post_meta( $post_id, TD_Post_Type::META_LISTING_TYPE, $listing_type );
		update_post_meta( $post_id, TD_Post_Type::META_SOURCE_LANGUAGE, $source_language );
		update_post_meta( $post_id, TD_Post_Type::META_TRANSLATIONS, wp_json_encode( $translations, JSON_UNESCAPED_UNICODE ) );

		self::write_common_fields( $post_id, $listing_type, $input );
		self::write_status( $post_id, $status, $listing_type );

		if ( ! empty( $input['category_ids'] ) ) {
			TD_Taxonomy_Adapter::set_listing_terms( $post_id, array_map( 'intval', (array) $input['category_ids'] ) );
		}

		if ( ! empty( $media_ids ) ) {
			update_post_meta( $post_id, TD_Post_Type::META_MEDIA_IDS, wp_json_encode( $media_ids, JSON_UNESCAPED_UNICODE ) );
			TD_Media::attach_to_listing( $media_ids, $post_id );
		}

		if ( $is_multi ) {
			update_post_meta( $post_id, TD_Post_Type::META_ITEMS, wp_json_encode( $items, JSON_UNESCAPED_UNICODE ) );
			foreach ( $items as $it ) {
				TD_Media::attach_to_listing( $it['media_ids'], $post_id );
			}
		}

		TD_Category_Fields::save_values_for_listing( $post_id, $extra_values );

		TD_Audit_Log::record( 'listing_create', 'listing', $post_id, 'success', array( 'listing_type' => $listing_type ) );

		$response = self::to_response( $post_id, $user_id );
		TD_Idempotency::store( $idempotency_key, 'create_listing', $user_id, $response );

		return $response;
	}

	private static function extract_content( array $input ) {
		$source_language = sanitize_text_field( $input['source_language'] ?? self::settings()['default_language'] ?? 'ko' );
		$translations     = array();

		if ( ! empty( $input['translations'] ) && is_array( $input['translations'] ) ) {
			foreach ( $input['translations'] as $lang => $fields ) {
				$translations[ sanitize_text_field( $lang ) ] = array(
					'title'       => sanitize_text_field( $fields['title'] ?? '' ),
					'description' => wp_kses_post( $fields['description'] ?? '' ),
				);
			}
		}

		if ( isset( $translations[ $source_language ] ) ) {
			$title       = $translations[ $source_language ]['title'];
			$description = $translations[ $source_language ]['description'];
		} else {
			$title       = sanitize_text_field( $input['title'] ?? '' );
			$description = wp_kses_post( $input['description'] ?? '' );
		}

		return array( $title, $description, $translations, $source_language );
	}

	/**
	 * 멀티 상품 등록의 각 상품 항목을 검증·정제한다. 반환: 정제된 항목 배열,
	 * 실패 시 TD_Response::error(WP_Error). 각 항목: 상품명(필수)·스펙·상품구성·
	 * 상태·희망가격(필수, VND, MAX_PRICE 이하)·상품사진(1~5장 필수).
	 */
	private static function validate_items( $multi_items ) {
		if ( ! is_array( $multi_items ) || empty( $multi_items ) ) {
			return TD_Response::error( 'VALIDATION_ERROR', '멀티 상품을 1개 이상 입력해주세요.', array( 'field' => 'multi_items' ) );
		}

		$items = array();
		foreach ( array_values( $multi_items ) as $idx => $item ) {
			$item = is_array( $item ) ? $item : array();

			$name = sanitize_text_field( $item['name'] ?? '' );
			if ( '' === $name ) {
				return TD_Response::error( 'VALIDATION_ERROR', sprintf( '상품 %d의 상품명을 입력해주세요.', $idx + 1 ), array( 'field' => "multi_items.{$idx}.name" ) );
			}

			$price = self::sanitize_price( $item['price'] ?? '' );
			if ( null === $price || '' === $price ) {
				return TD_Response::error( 'VALIDATION_ERROR', sprintf( '상품 %d의 희망가격(%s)을 숫자로 입력해주세요.', $idx + 1, number_format( self::MAX_PRICE ) ), array( 'field' => "multi_items.{$idx}.price" ) );
			}

			$media = array_unique( array_map( 'intval', (array) ( $item['media_ids'] ?? array() ) ) );
			if ( count( $media ) < 1 ) {
				return TD_Response::error( 'VALIDATION_ERROR', sprintf( '상품 %d의 상품사진을 1장 이상 등록해주세요.', $idx + 1 ), array( 'field' => "multi_items.{$idx}.media_ids" ) );
			}
			if ( count( $media ) > 5 ) {
				return TD_Response::error( 'VALIDATION_ERROR', sprintf( '상품 %d의 상품사진은 최대 5장까지 등록할 수 있습니다.', $idx + 1 ), array( 'field' => "multi_items.{$idx}.media_ids" ) );
			}

			$currency = ! empty( $item['currency'] ) && in_array( strtoupper( (string) $item['currency'] ), self::CURRENCIES, true )
				? strtoupper( (string) $item['currency'] )
				: self::DEFAULT_CURRENCY;

			$items[] = array(
				'name'        => $name,
				'spec'        => sanitize_text_field( $item['spec'] ?? '' ),
				'composition' => sanitize_text_field( $item['composition'] ?? '' ),
				'condition'   => sanitize_text_field( $item['condition'] ?? '' ),
				'price'       => $price,
				'currency'    => $currency,
				'media_ids'   => $media,
			);
		}

		return $items;
	}

	/**
	 * 9.5 유형별 필드 규칙.
	 */
	private static function validate_type_fields( $listing_type, array $input ) {
		foreach ( self::forbidden_fields_for( $listing_type ) as $field ) {
			if ( array_key_exists( $field, $input ) && '' !== $input[ $field ] && null !== $input[ $field ] ) {
				return TD_Response::error(
					'INVALID_LISTING_TYPE_FIELD',
					sprintf( '%s 유형에서는 %s 필드를 사용할 수 없습니다.', $listing_type, $field ),
					array( 'field' => $field )
				);
			}
		}

		$location = $input['location'] ?? array();
		foreach ( array( 'country', 'city', 'latitude', 'longitude' ) as $required_loc_field ) {
			if ( ! isset( $location[ $required_loc_field ] ) || '' === $location[ $required_loc_field ] ) {
				return TD_Response::error( 'VALIDATION_ERROR', '위치 정보(국가/도시/좌표)는 필수입니다.', array( 'field' => 'location.' . $required_loc_field ) );
			}
		}

		if ( ! empty( $input['currency'] ) && ! in_array( strtoupper( $input['currency'] ), self::CURRENCIES, true ) ) {
			return TD_Response::error(
				'VALIDATION_ERROR',
				sprintf( '통화는 %s 중 하나여야 합니다.', implode( ', ', self::CURRENCIES ) ),
				array( 'field' => 'currency' )
			);
		}

		if ( array_key_exists( 'on_expire_action', $input ) && '' !== $input['on_expire_action']
			&& ! in_array( $input['on_expire_action'], self::ON_EXPIRE_ACTIONS, true ) ) {
			return TD_Response::error(
				'VALIDATION_ERROR',
				sprintf( 'on_expire_action은 %s 중 하나여야 합니다.', implode( ', ', self::ON_EXPIRE_ACTIONS ) ),
				array( 'field' => 'on_expire_action' )
			);
		}

		foreach ( array( 'price_min', 'price_max' ) as $price_field ) {
			if ( array_key_exists( $price_field, $input ) && '' !== $input[ $price_field ] && null !== $input[ $price_field ]
				&& null === self::sanitize_price( $input[ $price_field ] ) ) {
				return TD_Response::error(
					'VALIDATION_ERROR',
					sprintf( '%s은(는) 숫자만 입력할 수 있으며 %s 이하여야 합니다.', $price_field, number_format( self::MAX_PRICE ) ),
					array( 'field' => $price_field )
				);
			}
		}

		$media_ids = array_map( 'intval', (array) ( $input['media_ids'] ?? array() ) );

		if ( 'sell' === $listing_type ) {
			if ( ! isset( $input['price_min'] ) || '' === $input['price_min'] ) {
				return TD_Response::error( 'VALIDATION_ERROR', 'price_min은 필수입니다.', array( 'field' => 'price_min' ) );
			}
			if ( count( $media_ids ) < 1 ) {
				return TD_Response::error( 'VALIDATION_ERROR', '이미지를 1장 이상 등록해야 합니다.', array( 'field' => 'media_ids' ) );
			}
			if ( count( $media_ids ) > 5 ) {
				return TD_Response::error( 'VALIDATION_ERROR', '이미지는 최대 5장까지 등록할 수 있습니다.', array( 'field' => 'media_ids' ) );
			}
		} else { // buy
			if ( empty( $input['expires_at'] ) ) {
				return TD_Response::error( 'VALIDATION_ERROR', 'expires_at은 필수입니다.', array( 'field' => 'expires_at' ) );
			}
			if ( count( $media_ids ) > 3 ) {
				return TD_Response::error( 'VALIDATION_ERROR', '이미지는 최대 3장까지 등록할 수 있습니다.', array( 'field' => 'media_ids' ) );
			}
			if ( isset( $input['price_min'], $input['price_max'] ) && '' !== $input['price_min'] && '' !== $input['price_max'] ) {
				$min = self::sanitize_price( $input['price_min'] );
				$max = self::sanitize_price( $input['price_max'] );
				if ( null !== $min && null !== $max && (int) $max < (int) $min ) {
					return TD_Response::error( 'VALIDATION_ERROR', 'price_max는 price_min 이상이어야 합니다.', array( 'field' => 'price_max' ) );
				}
			}
		}

		return true;
	}

	private static function write_common_fields( $post_id, $listing_type, array $input ) {
		$price_min = self::sanitize_price( $input['price_min'] ?? '' ) ?: '';
		$price_max = 'sell' === $listing_type ? $price_min : ( self::sanitize_price( $input['price_max'] ?? '' ) ?: '' );

		$currency = ! empty( $input['currency'] ) ? strtoupper( sanitize_text_field( $input['currency'] ) ) : self::DEFAULT_CURRENCY;
		if ( ! in_array( $currency, self::CURRENCIES, true ) ) {
			$currency = self::DEFAULT_CURRENCY;
		}

		update_post_meta( $post_id, TD_Post_Type::META_PRICE_MIN, $price_min );
		update_post_meta( $post_id, TD_Post_Type::META_PRICE_MAX, $price_max );
		update_post_meta( $post_id, TD_Post_Type::META_CURRENCY, $currency );
		update_post_meta( $post_id, TD_Post_Type::META_NEGOTIABLE, ! empty( $input['price_negotiable'] ) ? 1 : 0 );
		update_post_meta( $post_id, TD_Post_Type::META_PRODUCT_NAME, sanitize_text_field( $input['product_name'] ?? '' ) );

		if ( 'sell' === $listing_type ) {
			update_post_meta( $post_id, TD_Post_Type::META_CONDITION, sanitize_text_field( $input['condition'] ?? '' ) );
			update_post_meta( $post_id, TD_Post_Type::META_USAGE_PERIOD, sanitize_text_field( $input['item_usage_period'] ?? '' ) );
			update_post_meta( $post_id, TD_Post_Type::META_QUANTITY, 1 );
		} else {
			update_post_meta( $post_id, TD_Post_Type::META_CONDITION_PREF, sanitize_text_field( $input['condition_preference'] ?? '' ) );
			update_post_meta( $post_id, TD_Post_Type::META_QUANTITY, max( 1, (int) ( $input['quantity'] ?? 1 ) ) );
			if ( isset( $input['location']['search_radius_km'] ) ) {
				update_post_meta( $post_id, TD_Post_Type::META_SEARCH_RADIUS, (float) $input['location']['search_radius_km'] );
			}
		}

		$location = $input['location'] ?? array();
		update_post_meta( $post_id, TD_Post_Type::META_COUNTRY, strtoupper( sanitize_text_field( $location['country'] ?? '' ) ) );
		update_post_meta( $post_id, TD_Post_Type::META_CITY, sanitize_text_field( $location['city'] ?? '' ) );
		update_post_meta( $post_id, TD_Post_Type::META_PLACE_NAME, sanitize_text_field( $location['place_name'] ?? '' ) );
		update_post_meta( $post_id, TD_Post_Type::META_LAT, self::format_coordinate( $location['latitude'] ?? null ) );
		update_post_meta( $post_id, TD_Post_Type::META_LNG, self::format_coordinate( $location['longitude'] ?? null ) );
		update_post_meta( $post_id, TD_Post_Type::META_MAP_URL, esc_url_raw( $location['map_url'] ?? '' ) );

		update_post_meta( $post_id, TD_Post_Type::META_PREFERRED_PLACE, sanitize_text_field( $input['preferred_place'] ?? '' ) );
		update_post_meta( $post_id, TD_Post_Type::META_AVAILABLE_TIME, sanitize_text_field( $input['available_time'] ?? '' ) );
		update_post_meta( $post_id, TD_Post_Type::META_AVAILABLE_LANGS, wp_json_encode( array_map( 'sanitize_text_field', (array) ( $input['available_languages'] ?? array() ) ), JSON_UNESCAPED_UNICODE ) );

		if ( ! empty( $input['expires_at'] ) ) {
			update_post_meta( $post_id, TD_Post_Type::META_EXPIRES_AT, self::to_utc_mysql( $input['expires_at'] ) );
		} elseif ( 'sell' === $listing_type ) {
			$days = (int) self::settings()['default_listing_ttl_days'];
			update_post_meta( $post_id, TD_Post_Type::META_EXPIRES_AT, gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ) );
		}

		$on_expire_action = in_array( $input['on_expire_action'] ?? '', self::ON_EXPIRE_ACTIONS, true )
			? $input['on_expire_action']
			: self::DEFAULT_ON_EXPIRE_ACTION;
		update_post_meta( $post_id, TD_Post_Type::META_ON_EXPIRE_ACTION, $on_expire_action );
	}

	private static function format_coordinate( $value ) {
		if ( null === $value || '' === $value ) {
			return '';
		}
		return sprintf( '%+.6f', (float) $value );
	}

	private static function to_utc_mysql( $iso8601 ) {
		$timestamp = strtotime( $iso8601 );
		return $timestamp ? gmdate( 'Y-m-d H:i:s', $timestamp ) : '';
	}

	private static function to_iso8601( $mysql_gmt_datetime ) {
		// GMT 값에 사이트 시간대(+07:00)를 붙이면 7시간 어긋난다. UTC로 표기한다.
		return $mysql_gmt_datetime ? gmdate( 'c', strtotime( $mysql_gmt_datetime . ' UTC' ) ) : null;
	}

	private static function write_status( $post_id, $status, $listing_type ) {
		$country = get_post_meta( $post_id, TD_Post_Type::META_COUNTRY, true );
		update_post_meta( $post_id, TD_Post_Type::META_STATUS, $status );
		update_post_meta( $post_id, TD_Post_Type::META_FILTER_KEY, TD_Post_Type::build_filter_key( $listing_type, $status, $country ) );

		if ( 'deleted' === $status ) {
			wp_trash_post( $post_id );
		} elseif ( get_post_status( $post_id ) !== TD_Post_Type::wp_post_status_for( $status ) ) {
			wp_update_post( array( 'ID' => $post_id, 'post_status' => TD_Post_Type::wp_post_status_for( $status ) ) );
		}
	}

	private static function check_registration_limits( $user_id, $listing_type ) {
		$settings = self::settings();
		$max_open = 'sell' === $listing_type ? (int) $settings['max_open_listings_sell'] : (int) $settings['max_open_listings_buy'];

		$open_count = self::count_by_owner( $user_id, $listing_type, self::ACTIVE_STATUSES );
		if ( $open_count >= $max_open ) {
			return TD_Response::error( 'LISTING_LIMIT_EXCEEDED', '동시 등록 가능한 거래글 수를 초과했습니다.' );
		}

		$today_count = self::count_created_today( $user_id );
		if ( $today_count >= (int) $settings['max_daily_listings'] ) {
			return TD_Response::error( 'LISTING_LIMIT_EXCEEDED', '일일 거래글 등록 한도를 초과했습니다.' );
		}

		return true;
	}

	private static function count_by_owner( $user_id, $listing_type, array $statuses ) {
		$query = new WP_Query(
			array(
				'post_type'      => TD_Post_Type::POST_TYPE,
				'post_status'    => array( 'publish', 'draft' ),
				'author'         => $user_id,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array( 'key' => TD_Post_Type::META_LISTING_TYPE, 'value' => $listing_type ),
					array( 'key' => TD_Post_Type::META_STATUS, 'value' => $statuses, 'compare' => 'IN' ),
				),
			)
		);
		return (int) $query->found_posts;
	}

	private static function count_created_today( $user_id ) {
		$query = new WP_Query(
			array(
				'post_type'      => TD_Post_Type::POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'trash' ),
				'author'         => $user_id,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'date_query'     => array( array( 'after' => '-24 hours' ) ),
			)
		);
		return (int) $query->found_posts;
	}

	/* ---------------------------------------------------------------
	 * Read
	 * ------------------------------------------------------------- */

	public static function get( $post_id, $viewer_user_id = 0 ) {
		$post = get_post( $post_id );
		if ( ! $post || TD_Post_Type::POST_TYPE !== $post->post_type || 'trash' === $post->post_status ) {
			return TD_Response::error( 'LISTING_NOT_FOUND', '거래글을 찾을 수 없습니다.' );
		}
		return self::to_response( $post_id, $viewer_user_id );
	}

	/** 숨긴 글·작성 중인 글은 소유자와 거래글 관리자만 볼 수 있다(기능정의서 9.1, 9.3). */
	public static function can_view( $post_id, $viewer_user_id ) {
		return in_array( get_post_meta( $post_id, TD_Post_Type::META_STATUS, true ), self::PUBLIC_VISIBLE_STATUSES, true )
			|| ( $viewer_user_id && self::owner_id( $post_id ) === (int) $viewer_user_id )
			|| current_user_can( 'todaydeal_manage_all_listings' );
	}

	public static function owner_id( $post_id ) {
		return (int) get_post_meta( $post_id, TD_Post_Type::META_OWNER, true );
	}

	public static function to_response( $post_id, $viewer_user_id = 0 ) {
		$post         = get_post( $post_id );
		$listing_type = get_post_meta( $post_id, TD_Post_Type::META_LISTING_TYPE, true );
		$status       = get_post_meta( $post_id, TD_Post_Type::META_STATUS, true );
		$owner_id     = self::owner_id( $post_id );
		$price_min    = get_post_meta( $post_id, TD_Post_Type::META_PRICE_MIN, true );
		$price_max    = get_post_meta( $post_id, TD_Post_Type::META_PRICE_MAX, true );
		$media_ids    = json_decode( get_post_meta( $post_id, TD_Post_Type::META_MEDIA_IDS, true ) ?: '[]', true );
		$categories   = TD_Taxonomy_Adapter::get_listing_terms( $post_id );

		// 멀티 상품 목록(있을 경우)을 응답에 포함. 순서는 저장 순서 그대로 유지한다.
		$items = array();
		foreach ( (array) json_decode( get_post_meta( $post_id, TD_Post_Type::META_ITEMS, true ) ?: '[]', true ) as $it ) {
			$items[] = array(
				'name'        => (string) ( $it['name'] ?? '' ),
				'spec'        => (string) ( $it['spec'] ?? '' ),
				'composition' => (string) ( $it['composition'] ?? '' ),
				'condition'   => (string) ( $it['condition'] ?? '' ),
				'price'       => (string) ( $it['price'] ?? '' ),
				'currency'    => (string) ( $it['currency'] ?? self::DEFAULT_CURRENCY ),
				'media_ids'   => array_map( 'intval', (array) ( $it['media_ids'] ?? array() ) ),
			);
		}
		$is_multi = ! empty( $items );

		$response = array(
			'listing_id'          => $post_id,
			'listing_type'        => $listing_type,
			'owner_user_id'       => $owner_id,
			'title'               => get_the_title( $post_id ),
			'description'         => $post->post_content,
			'category_ids'        => wp_list_pluck( $categories, 'term_id' ),
			'price_min'           => $price_min,
			'price_max'           => $price_max,
			'price'               => 'sell' === $listing_type ? $price_min : null,
			'currency'            => get_post_meta( $post_id, TD_Post_Type::META_CURRENCY, true ),
			'price_negotiable'    => (bool) get_post_meta( $post_id, TD_Post_Type::META_NEGOTIABLE, true ),
			'product_name'        => get_post_meta( $post_id, TD_Post_Type::META_PRODUCT_NAME, true ) ?: null,
			'condition'           => get_post_meta( $post_id, TD_Post_Type::META_CONDITION, true ) ?: null,
			'condition_preference' => get_post_meta( $post_id, TD_Post_Type::META_CONDITION_PREF, true ) ?: null,
			'item_usage_period'   => get_post_meta( $post_id, TD_Post_Type::META_USAGE_PERIOD, true ) ?: null,
			'quantity'            => (int) get_post_meta( $post_id, TD_Post_Type::META_QUANTITY, true ),
			'search_radius_km'    => get_post_meta( $post_id, TD_Post_Type::META_SEARCH_RADIUS, true ) ?: null,
			'location'            => array(
				'country'     => get_post_meta( $post_id, TD_Post_Type::META_COUNTRY, true ),
				'city'        => get_post_meta( $post_id, TD_Post_Type::META_CITY, true ),
				'place_name'  => get_post_meta( $post_id, TD_Post_Type::META_PLACE_NAME, true ),
				'latitude'    => (float) get_post_meta( $post_id, TD_Post_Type::META_LAT, true ),
				'longitude'   => (float) get_post_meta( $post_id, TD_Post_Type::META_LNG, true ),
				'map_url'     => get_post_meta( $post_id, TD_Post_Type::META_MAP_URL, true ) ?: null,
			),
			// 안전거래: 거점(PLACE_PRESETS)에서 거래하는 글.
			'safe_trade'          => self::is_safe_place( get_post_meta( $post_id, TD_Post_Type::META_PLACE_NAME, true ) ),
			'preferred_place'     => get_post_meta( $post_id, TD_Post_Type::META_PREFERRED_PLACE, true ) ?: null,
			'available_time'      => get_post_meta( $post_id, TD_Post_Type::META_AVAILABLE_TIME, true ) ?: null,
			'available_languages' => json_decode( get_post_meta( $post_id, TD_Post_Type::META_AVAILABLE_LANGS, true ) ?: '[]', true ),
			'media_ids'           => array_map( 'intval', (array) $media_ids ),
			'status'              => $status,
			'status_label'        => TD_Post_Type::status_label( $status, $listing_type ),
			'type_label'          => TD_Post_Type::type_label( $listing_type ),
			'expires_at'          => get_post_meta( $post_id, TD_Post_Type::META_EXPIRES_AT, true ) ?: null,
			'on_expire_action'    => get_post_meta( $post_id, TD_Post_Type::META_ON_EXPIRE_ACTION, true ) ?: self::DEFAULT_ON_EXPIRE_ACTION,
			'created_at'          => self::to_iso8601( $post->post_date_gmt ),
			'updated_at'          => self::to_iso8601( $post->post_modified_gmt ),
			'source_language'     => get_post_meta( $post_id, TD_Post_Type::META_SOURCE_LANGUAGE, true ),
			'extra_fields'        => TD_Category_Fields::get_values_for_listing( $post_id ),
			'items'               => $items,
			'is_multi'            => $is_multi,
		);

		// WP-LST-017: counterpart activity is owner/admin-only.
		if ( $viewer_user_id && ( $viewer_user_id === $owner_id || current_user_can( 'todaydeal_manage_all_listings' ) ) ) {
			$response['active_appointment_id'] = TD_Appointments::active_accepted_id_for_listing( $post_id );
			$response['appointment_count']     = TD_Appointments::active_count_for_listing( $post_id );
		}

		return $response;
	}

	/* ---------------------------------------------------------------
	 * List / search (spec 15.3 + 20.1)
	 * ------------------------------------------------------------- */

	public static function query_list( array $params, $viewer_user_id = 0 ) {
		$type = sanitize_key( $params['type'] ?? 'sell' );
		if ( ! in_array( $type, array( 'sell', 'buy', 'all' ), true ) ) {
			$type = 'sell';
		}

		// 비공개 상태로는 거를 수 없다. 내 숨긴 글은 /users/me/listings 로 본다.
		$status = sanitize_key( $params['status'] ?? 'open' );
		if ( ! in_array( $status, self::PUBLIC_VISIBLE_STATUSES, true ) && ! current_user_can( 'todaydeal_manage_all_listings' ) ) {
			return array( array(), null, array() );
		}

		$limit  = min( 100, max( 1, (int) ( $params['limit'] ?? 20 ) ) );
		$cursor = max( 0, (int) base64_decode( (string) ( $params['cursor'] ?? '' ) ) );

		$meta_query = array( 'relation' => 'AND' );

		// 내가 차단한 회원의 글은 목록에서 뺀다(v0.17.0).
		$blocked = $viewer_user_id ? TD_Reports::exclude_clause( $viewer_user_id ) : null;
		if ( $blocked ) {
			$meta_query[] = $blocked;
		}

		if ( 'all' !== $type ) {
			$country = isset( $params['country'] ) ? strtoupper( sanitize_text_field( $params['country'] ) ) : '';
			if ( $country ) {
				$meta_query[] = array( 'key' => TD_Post_Type::META_FILTER_KEY, 'value' => TD_Post_Type::build_filter_key( $type, $status, $country ) );
			} else {
				$meta_query[] = array( 'key' => TD_Post_Type::META_LISTING_TYPE, 'value' => $type );
				$meta_query[] = array( 'key' => TD_Post_Type::META_STATUS, 'value' => $status );
			}
		} else {
			$meta_query[] = array( 'key' => TD_Post_Type::META_STATUS, 'value' => $status );
		}

		if ( ! empty( $params['category'] ) ) {
			$term_ids = array_map( 'intval', (array) $params['category'] );
		}

		$query_args = array(
			'post_type'      => TD_Post_Type::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => $limit,
			'offset'         => $cursor,
			'meta_query'     => $meta_query,
			'fields'         => 'ids',
		);

		if ( ! empty( $params['search'] ) ) {
			$query_args['s'] = sanitize_text_field( $params['search'] );
		}

		if ( ! empty( $term_ids ) ) {
			$query_args['tax_query'] = array(
				array(
					'taxonomy' => TD_Taxonomy_Adapter::TAXONOMY,
					'field'    => 'term_id',
					'terms'    => $term_ids,
				),
			);
		}

		$has_distance = isset( $params['lat'], $params['lng'] ) && '' !== $params['lat'] && '' !== $params['lng'];
		if ( $has_distance ) {
			$lat    = (float) $params['lat'];
			$lng    = (float) $params['lng'];
			$radius = isset( $params['radius_km'] ) ? (float) $params['radius_km'] : 20.0;
			$box    = self::bounding_box( $lat, $lng, $radius );

			$query_args['meta_query'][] = array( 'key' => TD_Post_Type::META_LAT, 'value' => array( sprintf( '%+.6f', $box['min_lat'] ), sprintf( '%+.6f', $box['max_lat'] ) ), 'compare' => 'BETWEEN', 'type' => 'DECIMAL(10,6)' );
			$query_args['meta_query'][] = array( 'key' => TD_Post_Type::META_LNG, 'value' => array( sprintf( '%+.6f', $box['min_lng'] ), sprintf( '%+.6f', $box['max_lng'] ) ), 'compare' => 'BETWEEN', 'type' => 'DECIMAL(10,6)' );
			$query_args['posts_per_page'] = -1; // candidates only, real limit applied after distance sort
			$query_args['offset']         = 0;
		}

		$sort = sanitize_key( $params['sort'] ?? 'recent' );
		$price_meta_key = 'buy' === $type ? TD_Post_Type::META_PRICE_MAX : TD_Post_Type::META_PRICE_MIN;

		if ( ! $has_distance ) {
			switch ( $sort ) {
				case 'price_asc':
					$query_args['meta_key'] = $price_meta_key;
					$query_args['orderby']  = 'meta_value_num';
					$query_args['order']    = 'ASC';
					break;
				case 'price_desc':
					$query_args['meta_key'] = $price_meta_key;
					$query_args['orderby']  = 'meta_value_num';
					$query_args['order']    = 'DESC';
					break;
				default:
					$query_args['orderby'] = 'date';
					$query_args['order']   = 'DESC';
			}
		}

		$query = new WP_Query( $query_args );
		$ids   = $query->posts;

		$meta = array();
		if ( 'all' === $type ) {
			$meta['price_basis'] = 'mixed (sell: price_min, buy: price_max)';
		}

		if ( $has_distance ) {
			$items = array();
			foreach ( $ids as $id ) {
				$lat2 = (float) get_post_meta( $id, TD_Post_Type::META_LAT, true );
				$lng2 = (float) get_post_meta( $id, TD_Post_Type::META_LNG, true );
				$dist = self::haversine_km( $lat, $lng, $lat2, $lng2 );
				if ( $dist <= $radius ) {
					$items[] = array( 'id' => $id, 'distance_km' => $dist );
				}
			}
			usort( $items, fn( $a, $b ) => $a['distance_km'] <=> $b['distance_km'] );
			$page  = array_slice( $items, $cursor, $limit );
			$more  = ( $cursor + $limit ) < count( $items );
			$responses = array();
			_prime_post_caches( array_column( $page, 'id' ) );
			foreach ( $page as $item ) {
				$r                 = self::to_response( $item['id'], $viewer_user_id );
				$r['distance_km']  = round( $item['distance_km'], 2 );
				$responses[]       = $r;
			}
			$next_cursor = $more ? base64_encode( (string) ( $cursor + $limit ) ) : null;
			return array( $responses, $next_cursor, $meta );
		}

		// ID만 조회했으므로 본문·메타·분류를 한 번에 읽어 둔다(글마다 쿼리하지 않도록).
		_prime_post_caches( $ids );
		$responses = array_map( fn( $id ) => self::to_response( $id, $viewer_user_id ), $ids );
		$more      = count( $ids ) === $limit;
		$next_cursor = $more ? base64_encode( (string) ( $cursor + $limit ) ) : null;

		return array( $responses, $next_cursor, $meta );
	}

	private static function bounding_box( $lat, $lng, $radius_km ) {
		$lat_delta = $radius_km / 111.0;
		$lng_delta = $radius_km / ( 111.0 * max( 0.01, cos( deg2rad( $lat ) ) ) );
		return array(
			'min_lat' => $lat - $lat_delta,
			'max_lat' => $lat + $lat_delta,
			'min_lng' => $lng - $lng_delta,
			'max_lng' => $lng + $lng_delta,
		);
	}

	private static function haversine_km( $lat1, $lng1, $lat2, $lng2 ) {
		$earth_radius = 6371;
		$d_lat = deg2rad( $lat2 - $lat1 );
		$d_lng = deg2rad( $lng2 - $lng1 );
		$a = sin( $d_lat / 2 ) ** 2 + cos( deg2rad( $lat1 ) ) * cos( deg2rad( $lat2 ) ) * sin( $d_lng / 2 ) ** 2;
		$c = 2 * atan2( sqrt( $a ), sqrt( 1 - $a ) );
		return $earth_radius * $c;
	}

	public static function query_my_listings( $user_id, array $params ) {
		$args = array(
			'post_type'      => TD_Post_Type::POST_TYPE,
			'author'         => $user_id,
			'post_status'    => array( 'publish', 'draft', 'trash' ),
			'posts_per_page' => min( 100, max( 1, (int) ( $params['limit'] ?? 20 ) ) ),
			'offset'         => max( 0, (int) base64_decode( (string) ( $params['cursor'] ?? '' ) ) ),
			'orderby'        => 'date',
			'order'          => 'DESC',
			'fields'         => 'ids',
			'meta_query'     => array(),
		);

		if ( ! empty( $params['type'] ) ) {
			$args['meta_query'][] = array( 'key' => TD_Post_Type::META_LISTING_TYPE, 'value' => sanitize_key( $params['type'] ) );
		}
		if ( ! empty( $params['status'] ) ) {
			$args['meta_query'][] = array( 'key' => TD_Post_Type::META_STATUS, 'value' => sanitize_key( $params['status'] ) );
		}

		$query = new WP_Query( $args );
		_prime_post_caches( $query->posts );
		$items = array_map( fn( $id ) => self::to_response( $id, $user_id ), $query->posts );

		return array( $items, null, array() );
	}

	/* ---------------------------------------------------------------
	 * Update / status / delete
	 * ------------------------------------------------------------- */

	private static function assert_owner_or_error( $post_id, $user_id ) {
		$post = get_post( $post_id );
		if ( ! $post || TD_Post_Type::POST_TYPE !== $post->post_type ) {
			return TD_Response::error( 'LISTING_NOT_FOUND', '거래글을 찾을 수 없습니다.' );
		}
		if ( self::owner_id( $post_id ) !== (int) $user_id && ! current_user_can( 'todaydeal_manage_all_listings' ) ) {
			return TD_Response::error( 'FORBIDDEN_LISTING_OWNER', '이 거래글을 수정할 권한이 없습니다.' );
		}
		return $post;
	}

	const EDITABLE_FIELDS = array(
		'title', 'description', 'translations', 'category_ids', 'price_min', 'price_max', 'currency',
		'price_negotiable', 'product_name', 'condition', 'condition_preference', 'item_usage_period', 'quantity',
		'location', 'preferred_place', 'available_time', 'available_languages', 'media_ids', 'expires_at',
		'on_expire_action',
	);

	public static function update( $post_id, $user_id, array $input, $partial = true ) {
		$post = self::assert_owner_or_error( $post_id, $user_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$existing_type = get_post_meta( $post_id, TD_Post_Type::META_LISTING_TYPE, true );

		if ( $existing_type && array_key_exists( 'listing_type', $input ) && $input['listing_type'] !== $existing_type ) {
			return TD_Response::error( 'LISTING_TYPE_IMMUTABLE', 'listing_type은 변경할 수 없습니다.' );
		}

		// WP-LST-015: optimistic concurrency via caller-supplied expected_updated_at.
		if ( ! empty( $input['expected_updated_at'] ) ) {
			$current = self::to_iso8601( $post->post_modified_gmt );
			if ( strtotime( $input['expected_updated_at'] ) !== strtotime( $current ) ) {
				return TD_Response::error( 'VERSION_CONFLICT', '다른 요청이 먼저 이 거래글을 수정했습니다.' );
			}
		}

		// A post with no listing_type meta yet is being initialized for the
		// first time through this same path (e.g. the wp-admin editor, which
		// has WordPress create the post row before our save handler runs).
		$is_new = ! $existing_type;

		if ( $is_new ) {
			$listing_type = sanitize_key( $input['listing_type'] ?? '' );
			if ( ! in_array( $listing_type, self::TYPES, true ) ) {
				return TD_Response::error( 'VALIDATION_ERROR', 'listing_type은 sell 또는 buy여야 합니다.', array( 'field' => 'listing_type' ) );
			}
			update_post_meta( $post_id, TD_Post_Type::META_OWNER, $post->post_author );
			update_post_meta( $post_id, TD_Post_Type::META_LISTING_TYPE, $listing_type );
			update_post_meta( $post_id, TD_Post_Type::META_SOURCE_LANGUAGE, sanitize_text_field( $input['source_language'] ?? self::settings()['default_language'] ?? 'ko' ) );
			update_post_meta( $post_id, TD_Post_Type::META_TRANSLATIONS, wp_json_encode( array(), JSON_UNESCAPED_UNICODE ) );
		} else {
			$listing_type = $existing_type;
		}

		$merged = self::merge_for_validation( $post_id, $listing_type, $input, $partial );
		$validated = self::validate_type_fields( $listing_type, $merged );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		if ( array_key_exists( 'media_ids', $input ) && ! empty( $input['media_ids'] ) ) {
			$owned = TD_Media::validate_ownership( array_map( 'intval', $input['media_ids'] ), $user_id );
			if ( is_wp_error( $owned ) ) {
				return $owned;
			}
		}

		if ( array_key_exists( 'title', $input ) || array_key_exists( 'description', $input ) || array_key_exists( 'translations', $input ) ) {
			list( $title, $description, $translations, $source_language ) = self::extract_content( $merged );
			wp_update_post( array( 'ID' => $post_id, 'post_title' => wp_strip_all_tags( $title ), 'post_content' => wp_kses_post( $description ) ) );
			if ( ! empty( $translations ) ) {
				update_post_meta( $post_id, TD_Post_Type::META_TRANSLATIONS, wp_json_encode( $translations, JSON_UNESCAPED_UNICODE ) );
			}
		}

		self::write_common_fields( $post_id, $listing_type, $merged );

		if ( $is_new ) {
			// Mirrors create()'s own initial-status handling (only draft/open
			// may be set directly; anything else falls back to open).
			$initial_status = in_array( $input['status'] ?? 'open', array( 'draft', 'open' ), true ) ? $input['status'] : 'open';
			self::write_status( $post_id, $initial_status, $listing_type );
		}

		if ( array_key_exists( 'category_ids', $input ) || array_key_exists( 'extra_fields', $input ) ) {
			if ( array_key_exists( 'category_ids', $input ) && ! TD_Taxonomy_Adapter::is_available() ) {
				return TD_Response::error( 'TAXONOMY_UNAVAILABLE', 'WooCommerce가 비활성화되어 카테고리를 변경할 수 없습니다.' );
			}

			$effective_category_ids = array_key_exists( 'category_ids', $input )
				? array_map( 'intval', (array) $input['category_ids'] )
				: wp_list_pluck( TD_Taxonomy_Adapter::get_listing_terms( $post_id ), 'term_id' );

			$incoming_values = array_key_exists( 'extra_fields', $input ) ? (array) $input['extra_fields'] : TD_Category_Fields::get_values_for_listing( $post_id );
			$extra_values    = TD_Category_Fields::validate_and_sanitize( $effective_category_ids, $incoming_values );
			if ( is_wp_error( $extra_values ) ) {
				return $extra_values;
			}

			if ( array_key_exists( 'category_ids', $input ) ) {
				TD_Taxonomy_Adapter::set_listing_terms( $post_id, $effective_category_ids );
			}
			TD_Category_Fields::save_values_for_listing( $post_id, $extra_values );
		}

		if ( array_key_exists( 'media_ids', $input ) ) {
			$media_ids = array_map( 'intval', (array) $input['media_ids'] );
			update_post_meta( $post_id, TD_Post_Type::META_MEDIA_IDS, wp_json_encode( $media_ids, JSON_UNESCAPED_UNICODE ) );
			TD_Media::attach_to_listing( $media_ids, $post_id );
		}

		// Refresh filter key (status/country/type may have shifted via the fields above).
		$status  = get_post_meta( $post_id, TD_Post_Type::META_STATUS, true );
		self::write_status( $post_id, $status, $listing_type );

		// A meta-only update doesn't touch post_modified on its own; bump it
		// explicitly so `updated_at` / WP-LST-015 optimistic locking stay accurate.
		wp_update_post( array( 'ID' => $post_id ) );

		TD_Audit_Log::record( 'listing_update', 'listing', $post_id, 'success' );

		return self::to_response( $post_id, $user_id );
	}

	/**
	 * Builds a full field set for type validation by overlaying partial
	 * update input onto the listing's current stored values.
	 */
	private static function merge_for_validation( $post_id, $listing_type, array $input, $partial ) {
		if ( ! $partial ) {
			return $input;
		}

		$current = array(
			'price_min'            => get_post_meta( $post_id, TD_Post_Type::META_PRICE_MIN, true ),
			'price_max'            => get_post_meta( $post_id, TD_Post_Type::META_PRICE_MAX, true ),
			'currency'             => get_post_meta( $post_id, TD_Post_Type::META_CURRENCY, true ),
			'price_negotiable'     => (bool) get_post_meta( $post_id, TD_Post_Type::META_NEGOTIABLE, true ),
			'product_name'         => get_post_meta( $post_id, TD_Post_Type::META_PRODUCT_NAME, true ),
			'condition'            => get_post_meta( $post_id, TD_Post_Type::META_CONDITION, true ),
			'condition_preference' => get_post_meta( $post_id, TD_Post_Type::META_CONDITION_PREF, true ),
			'item_usage_period'    => get_post_meta( $post_id, TD_Post_Type::META_USAGE_PERIOD, true ),
			'quantity'             => get_post_meta( $post_id, TD_Post_Type::META_QUANTITY, true ),
			'search_radius_km'     => get_post_meta( $post_id, TD_Post_Type::META_SEARCH_RADIUS, true ),
			'preferred_place'      => get_post_meta( $post_id, TD_Post_Type::META_PREFERRED_PLACE, true ),
			'available_time'       => get_post_meta( $post_id, TD_Post_Type::META_AVAILABLE_TIME, true ),
			'available_languages'  => json_decode( get_post_meta( $post_id, TD_Post_Type::META_AVAILABLE_LANGS, true ) ?: '[]', true ),
			'expires_at'           => get_post_meta( $post_id, TD_Post_Type::META_EXPIRES_AT, true ),
			'on_expire_action'     => get_post_meta( $post_id, TD_Post_Type::META_ON_EXPIRE_ACTION, true ),
			'media_ids'            => json_decode( get_post_meta( $post_id, TD_Post_Type::META_MEDIA_IDS, true ) ?: '[]', true ),
			'location'             => array(
				'country'    => get_post_meta( $post_id, TD_Post_Type::META_COUNTRY, true ),
				'city'       => get_post_meta( $post_id, TD_Post_Type::META_CITY, true ),
				'place_name' => get_post_meta( $post_id, TD_Post_Type::META_PLACE_NAME, true ),
				'latitude'   => get_post_meta( $post_id, TD_Post_Type::META_LAT, true ),
				'longitude'  => get_post_meta( $post_id, TD_Post_Type::META_LNG, true ),
				'map_url'    => get_post_meta( $post_id, TD_Post_Type::META_MAP_URL, true ),
			),
		);

		return array_replace_recursive( $current, $input );
	}

	const MANUAL_TRANSITIONS = array(
		'draft'     => array( 'open' ),
		'open'      => array( 'hidden', 'completed' ),
		'hidden'    => array( 'open' ),
		'completed' => array( 'open' ),
		'expired'   => array( 'open' ),
	);

	/**
	 * WP-LST-007/013: manual status changes. `reserved`/`expired` are
	 * system-derived and rejected here (they're set via self::apply_status()).
	 */
	public static function change_status( $post_id, $user_id, $new_status ) {
		$post = self::assert_owner_or_error( $post_id, $user_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( in_array( $new_status, array( 'reserved', 'expired' ), true ) ) {
			return TD_Response::error( 'INVALID_STATUS_TRANSITION', '해당 상태는 시스템에 의해서만 파생됩니다.' );
		}

		$listing_type   = get_post_meta( $post_id, TD_Post_Type::META_LISTING_TYPE, true );
		$current_status = get_post_meta( $post_id, TD_Post_Type::META_STATUS, true );

		if ( 'deleted' === $new_status ) {
			return self::trash( $post_id, $user_id );
		}

		$allowed = self::MANUAL_TRANSITIONS[ $current_status ] ?? array();
		if ( ! in_array( $new_status, $allowed, true ) ) {
			return TD_Response::error( 'INVALID_STATUS_TRANSITION', "{$current_status}에서 {$new_status}(으)로 전이할 수 없습니다." );
		}

		if ( 'completed' === $new_status ) {
			TD_Appointments::cancel_all_active_for_listing( $post_id, 'listing_marked_completed' );
		}

		// WP-LST-013: re-listing refreshes a lapsed expiry window. `draft`/
		// `hidden` can now also result from run_auto_expire()'s on_expire_action
		// (not just an owner manually hiding an unrelated listing), so a
		// stale expires_at from that firing would otherwise re-trigger on the
		// very next cron tick right after the owner reopens it. A still-future
		// custom expires_at is left untouched either way.
		$stored_expires_at = get_post_meta( $post_id, TD_Post_Type::META_EXPIRES_AT, true );
		if ( 'open' === $new_status && ( '' === $stored_expires_at || $stored_expires_at <= current_time( 'mysql', true ) ) ) {
			$days = (int) self::settings()['default_listing_ttl_days'];
			update_post_meta( $post_id, TD_Post_Type::META_EXPIRES_AT, gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ) );
		}

		self::apply_status( $post_id, $new_status, 'user', $user_id, null );

		return self::to_response( $post_id, $user_id );
	}

	/**
	 * Internal status setter used both by user-triggered transitions and by
	 * system-derived transitions (appointments, cron). Always keeps the
	 * filter key in sync and writes an audit entry.
	 */
	public static function apply_status( $post_id, $new_status, $actor_type = 'system', $actor_id = null, $appointment_id = null ) {
		$listing_type = get_post_meta( $post_id, TD_Post_Type::META_LISTING_TYPE, true );
		self::write_status( $post_id, $new_status, $listing_type );

		TD_Audit_Log::record(
			'listing_status_change',
			'listing',
			$post_id,
			'success',
			array(
				'to_status'      => $new_status,
				'actor_type'     => $actor_type,
				'appointment_id' => $appointment_id,
			),
			$actor_id
		);
	}

	public static function trash( $post_id, $user_id ) {
		$post = self::assert_owner_or_error( $post_id, $user_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		TD_Appointments::cancel_all_active_for_listing( $post_id, 'listing_deleted' );
		self::apply_status( $post_id, 'deleted', 'user', $user_id, null );

		TD_Audit_Log::record( 'listing_delete', 'listing', $post_id, 'success' );

		return true;
	}

	/* ---------------------------------------------------------------
	 * System hooks: account deletion, cron auto-expire
	 * ------------------------------------------------------------- */

	public static function hide_all_open_for_owner( $user_id, $reason ) {
		$query = new WP_Query(
			array(
				'post_type'      => TD_Post_Type::POST_TYPE,
				'author'         => $user_id,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array( 'key' => TD_Post_Type::META_STATUS, 'value' => self::ACTIVE_STATUSES, 'compare' => 'IN' ),
				),
			)
		);
		foreach ( $query->posts as $post_id ) {
			TD_Appointments::cancel_all_active_for_listing( $post_id, $reason );
			self::apply_status( $post_id, 'hidden', 'system', null, null );
		}
	}

	/**
	 * WP-LST-012: cron-driven auto expiry. `reserved` listings are skipped
	 * per spec 9.3 rule 5 - they're re-evaluated once the appointment ends.
	 * The target status defaults to `expired` (공개 유지, 기존 동작과 동일)
	 * but the owner/매니저 may set `on_expire_action` to `draft`/`hidden` for
	 * a full un-publish instead - the "예약 발행"의 반대 개념.
	 */
	public static function run_auto_expire() {
		$now = current_time( 'mysql', true );

		$query = new WP_Query(
			array(
				'post_type'      => TD_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 200,
				'fields'         => 'ids',
				'meta_query'     => array(
					array( 'key' => TD_Post_Type::META_STATUS, 'value' => 'open' ),
					array( 'key' => TD_Post_Type::META_EXPIRES_AT, 'value' => $now, 'compare' => '<', 'type' => 'DATETIME' ),
					array( 'key' => TD_Post_Type::META_EXPIRES_AT, 'value' => '', 'compare' => '!=' ),
				),
			)
		);

		foreach ( $query->posts as $post_id ) {
			$action = get_post_meta( $post_id, TD_Post_Type::META_ON_EXPIRE_ACTION, true );
			if ( ! in_array( $action, self::ON_EXPIRE_ACTIONS, true ) ) {
				$action = self::DEFAULT_ON_EXPIRE_ACTION;
			}
			self::apply_status( $post_id, $action, 'system', null, null );
		}
	}
}
