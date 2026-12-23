<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 거래글 SEO 메타데이터 다국어 번역 (v0.4.1).
 *
 * - 거래글 제목·상품명·도시·거래 위치·상품 내용을 언어별로 번역해 post meta `_todaydeal_seo_i18n` 에 저장한다.
 *   { "vi": { "title":…, "product":…, "city":…, "place":…, "content":…, "hash":…, "at":… }, … }
 * - 번역 시점: 거래글 저장 후 15초 뒤 크론(페이지 로딩 중에는 번역하지 않음). 원문이 바뀌지 않았으면 다시 번역하지 않는다.
 *   기존 글은 관리자 "SEO 번역" 화면의 일괄 번역(10개씩 크론 반복).
 * - 언어: 변수 접미사(suffix) 기준. 기본 vi. 설정에서 en / kr / cn / jp / ru 추가.
 * - 자동 적용: 글별 Rank Math 제목·설명이 없고 Rank Math 거래글 기본 템플릿도 비어 있으면,
 *   이 화면의 자동 템플릿(기본: 베트남어 변수)을 SEO 제목·설명에 넣는다.
 * - 번역 엔진: WordPress AI Client(Anthropic). 설정이 없으면 번역을 건너뛰고 변수는 원문을 돌려준다.
 */
class TD_SEO_I18n {
	const META      = '_todaydeal_seo_i18n';
	const OPT       = 'todaydeal_seo_i18n';
	const CRON_ONE  = 'todaydeal_seo_translate';
	const CRON_BULK = 'todaydeal_seo_translate_batch';
	const BATCH     = 10;
	const ANTHROPIC = 'WordPress\AnthropicAiProvider\Provider\AnthropicProvider';

	/** 변수 접미사 → [번역 대상 언어(영문, 프롬프트용), 화면 이름] */
	const LANGS = array(
		'vi' => array( 'Vietnamese', '베트남어' ),
		'en' => array( 'English', '영어' ),
		'kr' => array( 'Korean', '한국어' ),
		'cn' => array( 'Simplified Chinese', '중국어(간체)' ),
		'jp' => array( 'Japanese', '일본어' ),
		'ru' => array( 'Russian', '러시아어' ),
	);

	/** 베트남어 도시명(정해진 표기) */
	const CITY_VI = array(
		'ho chi minh city' => 'TP. Hồ Chí Minh', 'ho chi minh' => 'TP. Hồ Chí Minh',
		'hanoi' => 'Hà Nội', 'ha noi' => 'Hà Nội', 'nha trang' => 'Nha Trang', 'da nang' => 'Đà Nẵng',
	);

	const FIELDS = array( 'title', 'product', 'city', 'place', 'content' );

	public static function init() {
		add_action( 'save_post_' . TD_Post_Type::POST_TYPE, array( __CLASS__, 'on_save' ), 20, 2 );
		add_action( self::CRON_ONE, array( __CLASS__, 'translate_post' ) );
		add_action( self::CRON_BULK, array( __CLASS__, 'run_batch' ) );
		add_filter( 'rank_math/frontend/title', array( __CLASS__, 'auto_title' ), 20 );
		add_filter( 'rank_math/frontend/description', array( __CLASS__, 'auto_description' ), 20 );
		// v0.13.0: 홈 제목·설명·키워드(기본 베트남어)와 거래글 키워드.
		add_filter( 'rank_math/frontend/title', array( __CLASS__, 'home_title' ), 25 );
		add_filter( 'rank_math/frontend/description', array( __CLASS__, 'home_description' ), 25 );
		add_filter( 'rank_math/frontend/show_keywords', array( __CLASS__, 'show_keywords' ) );
		add_filter( 'rank_math/frontend/keywords', array( __CLASS__, 'keywords' ), 20 );
	}

	/* ---------------- home & keywords (v0.13.0) ---------------- */

	/** 자동으로 넣은 Rank Math 포커스 키워드(직접 고친 값과 구분하려고 따로 기억). */
	const META_KW_AUTO = '_todaydeal_auto_focus_kw';

	/**
	 * 홈(거래글 목록) 제목·설명·키워드. 기본은 베트남어(언어 코드 없는 주소).
	 * 베트남어는 홈 페이지의 Rank Math 입력값이 있으면 그 값이 우선하고, 다른 언어는 이 표를 쓴다.
	 * 필터 todaydeal_seo_home 으로 바꿀 수 있다.
	 */
	const HOME = array(
		'vi' => array(
			'title' => 'TodayDeal – Mua bán đồ cũ tại Nha Trang, TP.HCM, Hà Nội, Đà Nẵng',
			'desc'  => 'Mua bán đồ cũ trực tiếp tại Nha Trang, TP. Hồ Chí Minh, Hà Nội, Đà Nẵng: điện thoại, laptop, đồ gia dụng, xe máy. Chat tự động dịch Việt · Hàn · Anh · Nga.',
			'kw'    => 'mua bán đồ cũ, đồ cũ Nha Trang, đồ cũ TP.HCM, đồ cũ Hà Nội, đồ cũ Đà Nẵng, chợ đồ cũ, TodayDeal',
		),
		'ko' => array(
			'title' => 'TodayDeal – 베트남 중고거래 | 나짱 · 호치민 · 하노이 · 다낭',
			'desc'  => '베트남 나짱·호치민·하노이·다낭에서 직접 만나 거래하는 중고장터. 휴대폰, 노트북, 가전, 오토바이, 골프용품을 한국어·영어·러시아어·베트남어 자동 번역 채팅으로 거래하세요.',
			'kw'    => '베트남 중고거래, 나짱 중고, 호치민 중고, 하노이 중고, 다낭 중고, 베트남 중고장터, TodayDeal',
		),
		'en' => array(
			'title' => 'TodayDeal – Buy & Sell Secondhand in Vietnam | Nha Trang, HCMC, Hanoi, Da Nang',
			'desc'  => 'Meet-in-person secondhand marketplace in Nha Trang, Ho Chi Minh City, Hanoi and Da Nang: phones, laptops, appliances, motorbikes. Chat auto-translated in 4 languages.',
			'kw'    => 'secondhand Vietnam, used goods Nha Trang, used goods Ho Chi Minh City, used goods Hanoi, used goods Da Nang, buy and sell Vietnam, TodayDeal',
		),
		'ru' => array(
			'title' => 'TodayDeal – б/у вещи во Вьетнаме | Нячанг, Хошимин, Ханой, Дананг',
			'desc'  => 'Покупка и продажа б/у вещей при личной встрече в Нячанге, Хошимине, Ханое и Дананге: телефоны, ноутбуки, техника, байки. Чат с автопереводом на 4 языка.',
			'kw'    => 'б/у вещи Вьетнам, барахолка Нячанг, барахолка Хошимин, барахолка Ханой, барахолка Дананг, TodayDeal',
		),
	);

	const HOME_META = array( 'title' => 'rank_math_title', 'desc' => 'rank_math_description', 'kw' => 'rank_math_focus_keyword' );

	/** 홈에서 쓸 값 ('' 이면 Rank Math 값 그대로). $kind: title | desc | kw */
	public static function home( $kind ) {
		if ( ! is_front_page() || is_paged() ) {
			return '';
		}
		$lang = TD_Lang_URL::current();
		$id   = (int) get_queried_object_id();
		if ( TD_Lang_URL::BASE === $lang && $id && '' !== trim( (string) get_post_meta( $id, self::HOME_META[ $kind ], true ) ) ) {
			return ''; // 베트남어: Rank Math 에 저장한 값
		}
		$home = (array) apply_filters( 'todaydeal_seo_home', self::HOME );
		return (string) ( $home[ $lang ][ $kind ] ?? '' );
	}

	public static function home_title( $title ) {
		$v = self::home( 'title' );
		return '' !== $v ? $v : $title;
	}

	public static function home_description( $desc ) {
		$v = self::home( 'desc' );
		return '' !== $v ? $v : $desc;
	}

	/** <meta name="keywords"> 를 내보낸다 (끄려면 필터 todaydeal_seo_meta_keywords → false). */
	public static function show_keywords( $show ) {
		return (bool) apply_filters( 'todaydeal_seo_meta_keywords', true );
	}

	/** 키워드: 홈은 언어별 표, 거래글은 주소 언어의 상품명 + 도시 (베트남어 주소에서 직접 넣은 포커스 키워드는 그대로). */
	public static function keywords( $kw ) {
		$home = self::home( 'kw' );
		if ( '' !== $home ) {
			return $home;
		}
		if ( ! is_singular( TD_Post_Type::POST_TYPE ) ) {
			return $kw;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post ) {
			return $kw;
		}
		$lang = TD_Lang_URL::current();
		$own  = trim( (string) get_post_meta( $post->ID, 'rank_math_focus_keyword', true ) );
		if ( TD_Lang_URL::BASE === $lang && '' !== $own && $own !== (string) get_post_meta( $post->ID, self::META_KW_AUTO, true ) ) {
			return $kw;
		}
		$auto = self::auto_keywords( $post, $lang );
		return '' !== $auto ? $auto : $kw;
	}

	/** 상품명 + 도시 (주소 언어 번역, 없으면 원문). */
	public static function auto_keywords( $post, $lang ) {
		$parts = array();
		foreach ( array( 'td_product', 'td_city' ) as $id ) {
			$v = TD_Lang_URL::SOURCE === $lang ? TD_SEO_Vars::value( $id, $post ) : TD_SEO_Vars::value_lang( $id, $lang, $post );
			if ( '' !== trim( (string) $v ) ) {
				$parts[] = trim( (string) $v );
			}
		}
		return implode( ', ', array_unique( $parts ) );
	}

	/**
	 * Rank Math 포커스 키워드 기본값 = 베트남어 상품명. 비어 있거나 자동으로 넣은 값일 때만 바꾼다(직접 고친 값은 그대로).
	 * 베트남어 번역이 아직 없으면 건너뛴다. 바꿨으면 true.
	 */
	public static function sync_focus_keyword( $post_id ) {
		$post_id = (int) $post_id;
		$t       = self::get( $post_id, 'vi' );
		$new     = $t ? mb_substr( trim( (string) ( $t['product'] ?? '' ) ), 0, 100 ) : '';
		if ( '' === $new ) {
			return false;
		}
		$cur  = trim( (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ) );
		$auto = (string) get_post_meta( $post_id, self::META_KW_AUTO, true );
		if ( $cur === $new || ( '' !== $cur && $cur !== $auto ) ) {
			return false;
		}
		update_post_meta( $post_id, 'rank_math_focus_keyword', wp_slash( $new ) );
		update_post_meta( $post_id, self::META_KW_AUTO, wp_slash( $new ) );
		return true;
	}

	/* ---------------- settings ---------------- */

	public static function settings() {
		$s = wp_parse_args( (array) get_option( self::OPT, array() ), array(
			'langs'     => array( 'vi' ),
			'auto'      => 1,
			'title_tpl' => '%td_product_vi% %td_price_vi% %td_currency_vi% | %td_city_vi% %sep% %sitename%',
			'desc_tpl'  => 'Giao dịch tại %td_place_vi%, %td_city_vi% · Đăng ngày %td_date_vi% · %td_content_vi%',
		) );
		$s['langs'] = array_values( array_intersect( array_keys( self::LANGS ), array_merge( array( 'vi' ), (array) $s['langs'] ) ) );
		return $s;
	}

	public static function langs() {
		return self::settings()['langs'];
	}

	/** SEO 변수·현황에 쓰는 언어: 설정 언어 + 언어별 주소 언어(en·vi·ru, v0.5.0). */
	public static function all_langs() {
		return array_values( array_intersect( array_keys( self::LANGS ), array_merge( self::langs(), TD_Content_I18n::langs() ) ) );
	}

	/** 언어별 주소 언어는 거래글 내용 번역(TD_Content_I18n)에서 SEO 값을 만든다. */
	public static function from_content( $suffix ) {
		return in_array( $suffix, TD_Content_I18n::langs(), true );
	}

	/** 언어별 SEO 설명 템플릿 (언어 주소 페이지용). vi 는 설정값. */
	const DESC_TPL = array(
		'ko' => '%td_place%, %td_city% 거래 · %td_date% 등록 · %td_content%',
		'en' => 'Meet at %td_place_en%, %td_city_en% · Posted %td_date_en% · %td_content_en%',
		'ru' => 'Встреча: %td_place_ru%, %td_city_ru% · Опубликовано %td_date_ru% · %td_content_ru%',
	);

	/* ---------------- stored values ---------------- */

	/** 언어별 번역(없으면 null). */
	public static function get( $post_id, $suffix ) {
		if ( self::from_content( $suffix ) ) {
			$d = self::derive( $post_id, $suffix );
			if ( $d ) {
				return $d;
			}
		}
		$all = json_decode( (string) get_post_meta( $post_id, self::META, true ), true );
		return ( is_array( $all ) && ! empty( $all[ $suffix ] ) ) ? $all[ $suffix ] : null;
	}

	/** 내용 번역에서 SEO 값 만들기 (번역이 없거나 낡았으면 null). */
	private static function derive( $post_id, $suffix ) {
		$l = TD_Listings::to_response( (int) $post_id );
		if ( is_wp_error( $l ) || ! is_array( $l ) ) {
			return null;
		}
		$t = TD_Content_I18n::get( $post_id, $suffix, TD_Content_I18n::source_from( $l ) );
		if ( ! $t ) {
			return null;
		}
		$x       = TD_Content_I18n::localize( $l, $suffix );
		$product = ! empty( $x['items'] ) ? implode( ', ', array_filter( wp_list_pluck( $x['items'], 'name' ) ) ) : '';
		$product = '' !== $product ? $product : ( (string) $x['product_name'] ?: (string) $x['title'] );
		$content = trim( preg_replace( '/\s+/u', ' ', (string) $x['description'] ) );
		return array(
			'title'   => (string) $x['title'],
			'product' => $product,
			'city'    => (string) $x['location']['city'],
			'place'   => (string) $x['location']['place_name'] ?: (string) $x['preferred_place'],
			'content' => mb_substr( $content, 0, 600 ),
			'hash'    => $t['hash'],
			'at'      => $t['at'],
		);
	}

	/** 번역 대상 원문. */
	public static function source( $post_id ) {
		$l = TD_Listings::to_response( (int) $post_id );
		if ( is_wp_error( $l ) ) {
			return null;
		}
		$product = '';
		if ( ! empty( $l['items'] ) ) {
			$product = implode( ', ', array_filter( wp_list_pluck( $l['items'], 'name' ) ) );
		}
		if ( '' === $product ) {
			$product = ! empty( $l['product_name'] ) ? (string) $l['product_name'] : (string) $l['title'];
		}
		$content = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( (string) $l['description'] ) ) ) );
		return array(
			'title'   => (string) $l['title'],
			'product' => $product,
			'city'    => (string) ( $l['location']['city'] ?? '' ),
			'place'   => (string) ( $l['location']['place_name'] ?? '' ) ?: (string) ( $l['preferred_place'] ?? '' ),
			'content' => mb_substr( $content, 0, 600 ),
		);
	}

	private static function hash( array $src ) {
		return md5( wp_json_encode( $src ) );
	}

	/** 해당 언어 번역이 없거나 원문이 바뀌었는가. */
	public static function needs( $post_id, $suffix, $src = null ) {
		if ( self::from_content( $suffix ) ) {
			return TD_Content_I18n::needs( $post_id, $suffix );
		}
		$src = $src ?: self::source( $post_id );
		if ( ! $src ) {
			return false;
		}
		$t = self::get( $post_id, $suffix );
		return ! $t || ( $t['hash'] ?? '' ) !== self::hash( $src );
	}

	/* ---------------- translation ---------------- */

	public static function on_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || 'publish' !== $post->post_status ) {
			return;
		}
		if ( ! wp_next_scheduled( self::CRON_ONE, array( (int) $post_id ) ) ) {
			wp_schedule_single_event( time() + 15, self::CRON_ONE, array( (int) $post_id ) );
		}
	}

	public static function ai_ready() {
		if ( ! function_exists( 'wp_ai_client_prompt' ) || ! class_exists( 'WordPress\AiClient\AiClient' ) ) {
			return false;
		}
		try {
			return (bool) WordPress\AiClient\AiClient::isConfigured( 'anthropic' );
		} catch ( Exception $e ) {
			return false;
		}
	}

	/** 켜진 모든 언어로 번역(필요한 것만). 번역한 언어 수를 돌려준다. */
	public static function translate_post( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( ! $post || TD_Post_Type::POST_TYPE !== $post->post_type || ! self::ai_ready() ) {
			return 0;
		}
		$src = self::source( $post_id );
		if ( ! $src ) {
			return 0;
		}
		$done = TD_Content_I18n::translate_post( $post_id );
		$all  = json_decode( (string) get_post_meta( $post_id, self::META, true ), true );
		$all  = is_array( $all ) ? $all : array();
		$own  = 0;
		foreach ( self::langs() as $suffix ) {
			if ( self::from_content( $suffix ) || ! self::needs( $post_id, $suffix, $src ) ) {
				continue;
			}
			$out = self::call_ai( $src, self::LANGS[ $suffix ][0] );
			if ( ! $out ) {
				continue;
			}
			if ( 'vi' === $suffix && isset( self::CITY_VI[ strtolower( $src['city'] ) ] ) ) {
				$out['city'] = self::CITY_VI[ strtolower( $src['city'] ) ];
			}
			$out['hash']    = self::hash( $src );
			$out['at']      = gmdate( 'c' );
			$all[ $suffix ] = $out;
			++$own;
		}
		$done += $own;
		if ( $own ) {
			update_post_meta( $post_id, self::META, wp_slash( wp_json_encode( $all, JSON_UNESCAPED_UNICODE ) ) );
		}
		self::sync_focus_keyword( $post_id ); // v0.13.0: Rank Math 포커스 키워드 기본값(베트남어)
		return $done;
	}

	private static function call_ai( array $src, $lang ) {
		$system = 'You translate secondhand marketplace listing metadata for SEO. Translate every JSON value into ' . $lang . '. '
			. 'Keep brand names, model numbers, sizes and numbers as they are. Place names: use the common local name if one exists, otherwise keep the original. '
			. 'Return ONLY a JSON object with exactly the keys title, product, city, place, content. No markdown, no explanations.';
		try {
			$result = wp_ai_client_prompt( wp_json_encode( $src, JSON_UNESCAPED_UNICODE ) )
				->using_provider( self::ANTHROPIC )
				->using_system_instruction( $system )
				->using_temperature( 0 )
				->generate_text();
		} catch ( Exception $e ) {
			TD_Audit_Log::record( 'seo_translate', 'listing', 0, 'failure', array( 'error' => $e->getMessage() ) );
			return null;
		}
		if ( is_wp_error( $result ) ) {
			TD_Audit_Log::record( 'seo_translate', 'listing', 0, 'failure', array( 'error' => $result->get_error_message() ) );
			return null;
		}
		$text = trim( preg_replace( '/^```(?:json)?|```$/m', '', (string) $result ) );
		$data = json_decode( $text, true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		$out = array();
		foreach ( self::FIELDS as $f ) {
			$out[ $f ] = sanitize_text_field( (string) ( $data[ $f ] ?? '' ) );
		}
		return '' === $out['title'] ? null : $out;
	}

	/* ---------------- bulk ---------------- */

	/** 번역이 필요한 거래글 ID (최대 $limit 개). */
	public static function pending_ids( $limit = self::BATCH ) {
		$ids = get_posts( array( 'post_type' => TD_Post_Type::POST_TYPE, 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'date', 'order' => 'DESC' ) );
		$out = array();
		foreach ( $ids as $id ) {
			$src = self::source( $id );
			foreach ( self::all_langs() as $suffix ) {
				if ( self::needs( $id, $suffix, $src ) ) {
					$out[] = $id;
					break;
				}
			}
			if ( $limit && count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	public static function start_bulk() {
		if ( ! wp_next_scheduled( self::CRON_BULK ) ) {
			wp_schedule_single_event( time() + 5, self::CRON_BULK );
		}
	}

	public static function run_batch() {
		if ( ! self::ai_ready() ) {
			return;
		}
		foreach ( self::pending_ids( self::BATCH ) as $id ) {
			self::translate_post( $id );
		}
		if ( self::pending_ids( 1 ) ) {
			wp_schedule_single_event( time() + 30, self::CRON_BULK );
		}
	}

	/* ---------------- auto SEO title / description ---------------- */

	/** 자동 적용 대상 거래글(없으면 null): 거래글 상세 + 글별 설정 없음 + Rank Math 기본 템플릿 비어 있음. */
	private static function auto_post( $kind ) {
		$s = self::settings();
		if ( empty( $s['auto'] ) || ! is_singular( TD_Post_Type::POST_TYPE ) ) {
			return null;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || '' !== trim( (string) get_post_meta( $post->ID, 'rank_math_' . $kind, true ) ) ) {
			return null;
		}
		$titles = (array) get_option( 'rank_math_titles', array() );
		if ( '' !== trim( (string) ( $titles[ 'pt_' . TD_Post_Type::POST_TYPE . '_' . $kind ] ?? '' ) ) ) {
			return null;
		}
		return $post;
	}

	/**
	 * 주소 언어에 맞는 템플릿. 기본 주소(베트남어)는 설정 템플릿 그대로,
	 * /ko/ 는 원문 변수(%td_product% …), /en/ /ru/ 는 그 언어 변수로 바꾼다. (v0.13.0)
	 */
	public static function tpl( $kind ) {
		$s    = self::settings();
		$lang = TD_Lang_URL::current();
		if ( 'vi' === $lang ) {
			return $s[ $kind . '_tpl' ];
		}
		if ( 'desc' === $kind ) {
			return self::DESC_TPL[ $lang ] ?? $s['desc_tpl'];
		}
		return str_replace( '_vi%', TD_Lang_URL::SOURCE === $lang ? '%' : '_' . $lang . '%', $s['title_tpl'] );
	}

	public static function auto_title( $title ) {
		$post = self::auto_post( 'title' );
		if ( ! $post || ! class_exists( 'RankMath\Helper' ) ) {
			return $title;
		}
		$out = trim( RankMath\Helper::replace_vars( self::tpl( 'title' ), $post ) );
		return '' !== $out ? $out : $title;
	}

	public static function auto_description( $desc ) {
		$post = self::auto_post( 'description' );
		if ( ! $post || ! class_exists( 'RankMath\Helper' ) ) {
			return $desc;
		}
		$out = trim( RankMath\Helper::replace_vars( self::tpl( 'desc' ), $post ) );
		return '' !== $out ? $out : $desc;
	}
}
