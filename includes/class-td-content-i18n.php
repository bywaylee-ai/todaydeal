<?php
/**
 * 거래글 내용 번역 (v0.5.0, 다국어 2단계)
 *
 * - 거래글의 사람이 쓴 글(제목·설명 전문·상품명·상태·사용 기간·선호 장소·가능 시간·거래 위치·상품 목록의
 *   이름/스펙/구성/상태)을 언어별 주소 언어(en·vi·ru)로 AI 번역해 post meta `_todaydeal_i18n` 에 저장한다.
 *   { "vi": { "title":…, "description":…, …, "items":[{name,spec,composition,condition}], "hash":…, "at":… }, … }
 * - 도시 이름은 AI 대신 정해진 표기(CITY).
 * - 번역 시점: TD_SEO_I18n 과 같은 흐름 — 저장 15초 뒤 크론, 관리자 "SEO 번역" 화면의 일괄 번역.
 *   원문이 같으면(hash) 다시 번역하지 않는다. SEO 변수의 vi/en/ru 값도 이 번역에서 만든다(중복 번역 없음).
 * - 화면 적용: 템플릿이 TD_Listings::to_response() 결과를 localize() 에 통과시킬 때만.
 *   REST API·등록/수정 폼은 항상 원문 그대로(번역문이 원문으로 저장되는 일 방지).
 *   원문이 바뀌어 번역이 낡았으면 새 번역이 나올 때까지 원문을 보여준다.
 */

defined( 'ABSPATH' ) || exit;

class TD_Content_I18n {

	const META = '_todaydeal_i18n';
	const DESC_MAX = 6000;

	const NAMES = array( 'en' => 'English', 'vi' => 'Vietnamese', 'ru' => 'Russian' );

	/** 도시 표기 (소문자 원문 → 언어별). */
	const CITY = array(
		'ho chi minh city' => array( 'en' => 'Ho Chi Minh City', 'vi' => 'TP. Hồ Chí Minh', 'ru' => 'Хошимин' ),
		'ho chi minh'      => array( 'en' => 'Ho Chi Minh City', 'vi' => 'TP. Hồ Chí Minh', 'ru' => 'Хошимин' ),
		'hcm'              => array( 'en' => 'Ho Chi Minh City', 'vi' => 'TP. Hồ Chí Minh', 'ru' => 'Хошимин' ),
		'hanoi'            => array( 'en' => 'Hanoi', 'vi' => 'Hà Nội', 'ru' => 'Ханой' ),
		'ha noi'           => array( 'en' => 'Hanoi', 'vi' => 'Hà Nội', 'ru' => 'Ханой' ),
		'nha trang'        => array( 'en' => 'Nha Trang', 'vi' => 'Nha Trang', 'ru' => 'Нячанг' ),
		'da nang'          => array( 'en' => 'Da Nang', 'vi' => 'Đà Nẵng', 'ru' => 'Дананг' ),
	);

	/** 한 줄 텍스트 필드 (description·items 제외). */
	const TEXT_FIELDS = array( 'title', 'product_name', 'condition', 'condition_preference', 'item_usage_period', 'preferred_place', 'available_time', 'place_name' );
	const ITEM_FIELDS = array( 'name', 'spec', 'composition', 'condition' );

	public static function langs() {
		return TD_Lang_URL::LANGS;
	}

	public static function city( $city, $lang ) {
		$k = strtolower( trim( (string) $city ) );
		return self::CITY[ $k ][ $lang ] ?? (string) $city;
	}

	/* ---------------- source / stored ---------------- */

	/** to_response() 결과(원문)에서 번역할 글만 뽑는다. */
	public static function source_from( array $l ) {
		$src = array(
			'title'                => (string) $l['title'],
			'description'          => mb_substr( trim( wp_strip_all_tags( strip_shortcodes( (string) $l['description'] ) ) ), 0, self::DESC_MAX ),
			'product_name'         => (string) ( $l['product_name'] ?? '' ),
			'condition'            => (string) ( $l['condition'] ?? '' ),
			'condition_preference' => (string) ( $l['condition_preference'] ?? '' ),
			'item_usage_period'    => (string) ( $l['item_usage_period'] ?? '' ),
			'preferred_place'      => (string) ( $l['preferred_place'] ?? '' ),
			'available_time'       => (string) ( $l['available_time'] ?? '' ),
			'place_name'           => (string) ( $l['location']['place_name'] ?? '' ),
			'items'                => array(),
		);
		foreach ( (array) ( $l['items'] ?? array() ) as $it ) {
			$row = array();
			foreach ( self::ITEM_FIELDS as $f ) {
				$row[ $f ] = (string) ( $it[ $f ] ?? '' );
			}
			$src['items'][] = $row;
		}
		return $src;
	}

	public static function source( $post_id ) {
		$l = TD_Listings::to_response( (int) $post_id );
		return is_wp_error( $l ) || ! is_array( $l ) ? null : self::source_from( $l );
	}

	public static function hash( array $src ) {
		return md5( wp_json_encode( $src ) );
	}

	/** 저장된 번역 (원문이 바뀌었으면 $fresh=true 일 때 null). */
	public static function get( $post_id, $lang, $src = null, $fresh = true ) {
		$all = json_decode( (string) get_post_meta( (int) $post_id, self::META, true ), true );
		$t   = ( is_array( $all ) && ! empty( $all[ $lang ] ) ) ? $all[ $lang ] : null;
		if ( ! $t || ! $fresh ) {
			return $t;
		}
		$src = $src ?: self::source( $post_id );
		return ( $src && ( $t['hash'] ?? '' ) === self::hash( $src ) ) ? $t : null;
	}

	public static function needs( $post_id, $lang, $src = null ) {
		$src = $src ?: self::source( $post_id );
		return $src && ! self::get( $post_id, $lang, $src );
	}

	/* ---------------- translate ---------------- */

	/** 필요한 언어만 번역. 번역한 언어 수. (AI 준비 여부는 호출하는 쪽이 확인) */
	public static function translate_post( $post_id ) {
		$src = self::source( $post_id );
		if ( ! $src ) {
			return 0;
		}
		$all  = json_decode( (string) get_post_meta( (int) $post_id, self::META, true ), true );
		$all  = is_array( $all ) ? $all : array();
		$done = 0;
		foreach ( self::langs() as $lang ) {
			if ( ! self::needs( $post_id, $lang, $src ) ) {
				continue;
			}
			$out = self::call_ai( $src, $lang, (int) $post_id );
			if ( ! $out ) {
				continue;
			}
			$out['hash']  = self::hash( $src );
			$out['at']    = gmdate( 'c' );
			$all[ $lang ] = $out;
			++$done;
		}
		if ( $done ) {
			update_post_meta( (int) $post_id, self::META, wp_slash( wp_json_encode( $all, JSON_UNESCAPED_UNICODE ) ) );
		}
		return $done;
	}

	private static function call_ai( array $src, $lang, $post_id ) {
		// 빈 값은 보내지 않는다 (비용 절약, 그대로 빈 값 유지).
		$payload = array_filter( $src, function ( $v ) {
			return is_array( $v ) ? ! empty( $v ) : '' !== trim( (string) $v );
		} );
		$system = 'You translate a secondhand marketplace listing written by a user. Translate every string value of the JSON into ' . self::NAMES[ $lang ] . '. '
			. 'Keep brand names, model numbers, sizes, prices, phone numbers and other numbers exactly. Keep line breaks in "description". '
			. 'For place names use the common local name if one exists, otherwise keep the original. Do not add or remove information. '
			. 'Translate every Korean word, also inside names and model strings (인치 → inch, 점 → branch, 실버 → silver); the output must contain no Korean (Hangul) characters. '
			. 'Return ONLY a JSON object with the same keys and structure (the "items" array keeps the same length and order). No markdown, no explanations.';
		try {
			$result = wp_ai_client_prompt( wp_json_encode( $payload, JSON_UNESCAPED_UNICODE ) )
				->using_provider( TD_SEO_I18n::ANTHROPIC )
				->using_system_instruction( $system )
				->using_temperature( 0 )
				->generate_text();
		} catch ( Exception $e ) {
			TD_Audit_Log::record( 'content_translate', 'listing', $post_id, 'failure', array( 'lang' => $lang, 'error' => $e->getMessage() ) );
			return null;
		}
		if ( is_wp_error( $result ) ) {
			TD_Audit_Log::record( 'content_translate', 'listing', $post_id, 'failure', array( 'lang' => $lang, 'error' => $result->get_error_message() ) );
			return null;
		}
		$text = trim( preg_replace( '/^```(?:json)?|```$/m', '', (string) $result ) );
		$data = json_decode( $text, true );
		if ( ! is_array( $data ) || '' === trim( (string) ( $data['title'] ?? '' ) ) ) {
			TD_Audit_Log::record( 'content_translate', 'listing', $post_id, 'failure', array( 'lang' => $lang, 'error' => 'invalid JSON' ) );
			return null;
		}
		$out = array();
		foreach ( self::TEXT_FIELDS as $f ) {
			$out[ $f ] = '' === $src[ $f ] ? '' : sanitize_text_field( (string) ( $data[ $f ] ?? $src[ $f ] ) );
		}
		$out['description'] = '' === $src['description'] ? '' : sanitize_textarea_field( (string) ( $data['description'] ?? $src['description'] ) );
		$out['items']       = array();
		foreach ( $src['items'] as $i => $it ) {
			$row = array();
			foreach ( self::ITEM_FIELDS as $f ) {
				$row[ $f ] = '' === $it[ $f ] ? '' : sanitize_text_field( (string) ( $data['items'][ $i ][ $f ] ?? $it[ $f ] ) );
			}
			$out['items'][] = $row;
		}
		return $out;
	}

	/* ---------------- display ---------------- */

	/**
	 * 화면에 보여줄 거래글 데이터를 현재 주소 언어로 바꾼다 (원문 주소·번역 없음·낡은 번역이면 그대로).
	 * 템플릿에서만 호출한다.
	 */
	public static function localize( $listing, $lang = null ) {
		$lang = $lang ?: TD_Lang_URL::current();
		if ( ! is_array( $listing ) || TD_Lang_URL::SOURCE === $lang || ! in_array( $lang, self::langs(), true ) ) {
			return $listing;
		}
		$t = self::get( $listing['listing_id'], $lang, self::source_from( $listing ) );
		if ( ! $t ) {
			self::$pending = true; // v0.6.0: 이 화면은 서버 문구 번역 대신 화면 번역(GTranslate)으로.
			return $listing; // 번역 전: 원문 그대로 두고 화면 번역(GTranslate)에 맡긴다.
		}
		$listing['location']['city'] = self::city( $listing['location']['city'] ?? '', $lang );
		foreach ( array( 'title', 'product_name', 'condition', 'condition_preference', 'item_usage_period', 'preferred_place', 'available_time' ) as $f ) {
			if ( '' !== (string) ( $t[ $f ] ?? '' ) ) {
				$listing[ $f ] = $t[ $f ];
			}
		}
		if ( '' !== (string) ( $t['place_name'] ?? '' ) ) {
			$listing['location']['place_name'] = $t['place_name'];
		}
		if ( '' !== (string) ( $t['description'] ?? '' ) ) {
			$listing['description'] = $t['description'];
		}
		foreach ( (array) ( $listing['items'] ?? array() ) as $i => $it ) {
			foreach ( self::ITEM_FIELDS as $f ) {
				if ( '' !== (string) ( $t['items'][ $i ][ $f ] ?? '' ) ) {
					$listing['items'][ $i ][ $f ] = $t['items'][ $i ][ $f ];
				}
			}
		}
		$listing['i18n_lang'] = $lang;
		return $listing;
	}

	/**
	 * 서버가 이미 번역한 값에 붙이는 클래스: 화면 번역(GTranslate)이 번역문을 "한국어"로 보고
	 * 다시 번역해 망가뜨리지 않게 한다. 번역이 없으면 ' td-ugc' (GTranslate 가 번역).
	 */
	/** 이번 요청에서 번역이 없거나 낡은 거래글을 화면에 그렸는지. */
	private static $pending = false;

	public static function has_pending() {
		return self::$pending;
	}

	public static function nt( $listing ) {
		// v0.6.0: 번역 전 값은 td-ugc — 화면 번역(GTranslate)은 하되, 화면 문구 사전(TD_UI_I18n)에는 넣지 않는다.
		return ! empty( $listing['i18n_lang'] ) ? ' notranslate' : ' td-ugc';
	}
}
