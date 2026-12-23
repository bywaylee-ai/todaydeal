<?php
/**
 * 방문자 언어 감지 (v0.4.3)
 *
 * 화면 언어 — 처음 방문 때 한 번, 브라우저(기기) 언어 목록을 순서대로 보고
 *   1) 지원 언어(ko·en·vi·ru)가 있으면 그 언어
 *   2) 언어 정보는 있지만 지원하지 않는 언어뿐이면 영어 (B)
 *   3) 언어 정보를 얻지 못하면 베트남어 (C)
 *   로그인 회원은 프로필 사용 언어가 있으면 그것이 우선.
 *   전환은 GTranslate 언어 선택 버튼을 눌러 주는 방식으로 하고, GTranslate 자체
 *   감지(gt_autoswitch)는 끈다. 방문자가 이미 언어를 고른 적이 있으면 건드리지 않는다.
 *   지금 보고 있는 화면 언어는 쿠키 td_lang 에 기록한다.
 *   v0.13.0: 사이트 기본 언어는 베트남어(언어 코드 없는 주소). 방문자 언어가 한국어·영어·러시아어면
 *   그 언어 주소(/ko/ /en/ /ru/)로 옮기고, 언어별 주소가 없는 페이지는 GTranslate 로 그 언어를 보여 준다.
 *
 * 회원 언어 (A) — 가입·로그인·로그인 상태 방문 때 프로필 사용 언어가 비어 있으면
 *   td_lang 쿠키(방문자가 보고 있는 화면 언어) → Accept-Language → 위 2)·3) 규칙 순으로
 *   정해 저장한다. 이미 있는 값은 바꾸지 않는다.
 */

defined( 'ABSPATH' ) || exit;

class TD_Lang_Detect {

	const COOKIE              = 'td_lang';
	const SOURCE_LANG         = 'ko';   // 사이트 원문 언어 (GTranslate default_language)
	const FALLBACK_UNSUPPORTED = 'en';  // B
	const FALLBACK_UNKNOWN     = 'vi';  // C

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 1 );
		add_action( 'user_register', array( __CLASS__, 'on_register' ), 20 );
		add_action( 'wp_login', array( __CLASS__, 'on_login' ), 10, 2 );
		add_action( 'init', array( __CLASS__, 'fill_current_user' ), 20 );
	}

	/** 지원 언어 (채팅 번역·GTranslate 공통). */
	public static function languages() {
		return (array) apply_filters( 'todaydeal_profile_languages', array( 'ko', 'en', 'vi', 'ru' ) );
	}

	public static function normalize( $code ) {
		$code = strtolower( substr( trim( (string) $code ), 0, 2 ) );
		return in_array( $code, self::languages(), true ) ? $code : '';
	}

	/**
	 * 현재 요청에서 방문자 언어를 정한다: 화면 언어 쿠키 → Accept-Language → B/C 규칙.
	 */
	public static function detect() {
		$cookie = self::normalize( wp_unslash( $_COOKIE[ self::COOKIE ] ?? '' ) );
		if ( $cookie ) {
			return $cookie;
		}
		$header = (string) wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '' );
		return self::from_accept_language( $header );
	}

	public static function from_accept_language( $header ) {
		$list = array();
		foreach ( explode( ',', $header ) as $i => $part ) {
			$bits = explode( ';', trim( $part ) );
			$tag  = trim( $bits[0] );
			if ( '' === $tag || '*' === $tag ) {
				continue;
			}
			$q = 1.0;
			if ( isset( $bits[1] ) && preg_match( '/q\s*=\s*([0-9.]+)/', $bits[1], $m ) ) {
				$q = (float) $m[1];
			}
			$list[] = array( $tag, $q, $i );
		}
		if ( ! $list ) {
			return self::FALLBACK_UNKNOWN;
		}
		usort( $list, function ( $a, $b ) {
			return $b[1] <=> $a[1] ?: $a[2] <=> $b[2];
		} );
		foreach ( $list as $item ) {
			$code = self::normalize( $item[0] );
			if ( $code ) {
				return $code;
			}
		}
		return self::FALLBACK_UNSUPPORTED;
	}

	/** 프로필 사용 언어가 비어 있을 때만 채운다. */
	public static function fill_user( $user_id, $lang = null ) {
		$user_id = (int) $user_id;
		if ( ! $user_id || '' !== (string) get_user_meta( $user_id, TD_Users::META_LANGUAGE, true ) ) {
			return;
		}
		$lang = $lang ? self::normalize( $lang ) : '';
		$lang = $lang ?: self::detect();
		update_user_meta( $user_id, TD_Users::META_LANGUAGE, $lang );
		TD_Audit_Log::record( 'language_autoset', 'user', $user_id, 'success', array( 'language' => $lang ) );
	}

	/** 방문자 본인이 가입할 때만 (관리자 화면·WP-CLI로 만든 계정은 만든 사람 언어가 들어가므로 제외 — 첫 로그인 때 채움). */
	public static function on_register( $user_id ) {
		if ( is_user_logged_in() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		self::fill_user( $user_id );
	}

	public static function on_login( $login, $user ) {
		if ( $user instanceof WP_User ) {
			self::fill_user( $user->ID );
		}
	}

	/** 로그인 상태로 사이트를 보는 기존 회원 (메타는 캐시돼 있어 부담 없음). */
	public static function fill_current_user() {
		if ( is_user_logged_in() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			self::fill_user( get_current_user_id() );
		}
	}

	public static function enqueue() {
		if ( is_admin() ) {
			return;
		}
		wp_enqueue_script( 'todaydeal-lang-detect', TODAYDEAL_PLUGIN_URL . 'assets/js/lang-detect.js', array(), TODAYDEAL_VERSION, false );
		$profile = is_user_logged_in() ? self::normalize( get_user_meta( get_current_user_id(), TD_Users::META_LANGUAGE, true ) ) : '';
		$config  = array(
			'langs'       => self::languages(),
			'source'      => self::SOURCE_LANG,
			// v0.13.0: 기본 언어(언어 코드 없는 주소의 언어) — 베트남어.
			'base'        => TD_Lang_URL::BASE,
			'unsupported' => self::FALLBACK_UNSUPPORTED,
			'unknown'     => self::FALLBACK_UNKNOWN,
			'profile'     => $profile,
			'cookie'      => self::COOKIE,
			'urlLang'     => TD_Lang_URL::current(),
			'alternates'  => TD_Lang_URL::has_alternates() ? TD_Lang_URL::alternates( false ) : null,
			// v0.6.0: 서버가 화면 문구까지 번역한 페이지면 'td-ui-on' (번역이 덜 됐으면 출력 필터가 '' 로 바꾼다).
			'server'      => class_exists( 'TD_UI_I18n' ) ? TD_UI_I18n::js_flag() : '',
			// v0.6.0: 로그인 회원이 언어를 직접 고르면 프로필 사용 언어도 저장 (PATCH /todaydeal/v1/users/me).
			'me'          => is_user_logged_in() ? rest_url( 'todaydeal/v1/users/me' ) : '',
			'nonce'       => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
		);
		wp_add_inline_script( 'todaydeal-lang-detect', 'window.tdLangDetect=' . wp_json_encode( $config ) . ';', 'before' );
	}
}
