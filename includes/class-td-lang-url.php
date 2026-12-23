<?php
/**
 * 언어별 주소 (v0.5.0, 다국어 1단계 · v0.13.0 기본 언어 베트남어)
 *
 * - 기본 언어(BASE = 베트남어)는 언어 코드 없는 주소, 다른 언어는 앞에 언어 코드가 붙는다:
 *   /listings/abc/ (vi)  →  /ko/listings/abc/  /en/listings/abc/  /ru/listings/abc/
 *   검색엔진 기본 노출(x-default)도 언어 코드 없는 베트남어 주소다. 예전 /vi/… 주소는 301 로 옮긴다.
 * - 글의 원문 언어(SOURCE)는 그대로 한국어다. /ko/ 는 번역 없이 원문을 보여 주고,
 *   베트남어(기본 주소)·영어·러시아어는 번역(TD_Content_I18n · TD_Page_I18n · TD_UI_I18n)을 보여 준다.
 * - REST API·로그인·관리자·크론·WP-CLI 는 언어 주소가 아니다 — 앱·편집 화면은 항상 원문(ko)을 다룬다.
 * - 화면에 쓰는 WordPress 언어 팩(WooCommerce 등 문구)도 주소 언어를 따른다(locale 필터).
 * - 요청이 들어오면 언어 코드를 떼어 WordPress가 원래 주소로 처리하게 하고(REQUEST_URI 교체),
 *   그 요청 안에서 만드는 사이트 주소(home_url)에는 같은 언어 코드를 붙인다.
 *   REST API(wp-json)·로그인 주소에는 붙이지 않는다 — 앱·편집 화면은 항상 원문을 다룬다.
 * - 거래글 상세·거래글 목록·홈은 언어별 페이지로 색인되도록 hreflang 을 넣고,
 *   그 밖의 페이지는 언어 주소로도 열리지만 canonical 을 기본(언어 코드 없는) 주소로 둔다.
 * - 화면 문구는 아직 GTranslate 가 번역한다. 거래글 내용은 TD_Content_I18n(2단계)이 서버에서 바꿔 넣는다.
 * - v0.6.0: 모든 언어 번역이 있는 페이지·글(TD_Page_I18n, 3단계)도 언어별 페이지로 색인하고,
 *   화면 문구는 TD_UI_I18n(4단계) 사전으로 서버가 번역한다(사전이 덜 차면 GTranslate).
 */

defined( 'ABSPATH' ) || exit;

class TD_Lang_URL {

	/** 원문 언어 (글·화면 문구를 쓴 언어). */
	const SOURCE = 'ko';
	/** 기본 언어: 언어 코드 없는 주소의 언어, 검색엔진 기본 노출(x-default). */
	const BASE = 'vi';
	/** 번역 언어 (원문 ko 제외). */
	const LANGS = array( 'en', 'vi', 'ru' );
	const OG_LOCALE = array( 'ko' => 'ko_KR', 'en' => 'en_US', 'vi' => 'vi_VN', 'ru' => 'ru_RU' );
	/** 주소 언어 → WordPress 언어 팩. */
	const WP_LOCALE = array( 'ko' => 'ko_KR', 'en' => 'en_US', 'vi' => 'vi', 'ru' => 'ru_RU' );

	/** 언어 주소가 아닌 요청(REST·관리자·크론·CLI)은 원문 그대로. */
	private static $lang = self::SOURCE;
	/** 방문자 화면 요청인가 (언어 주소 규칙 적용 대상). */
	private static $front = false;
	/** home 경로를 뺀 요청 경로(언어 코드 없음), 예: "/listings/abc/?q=1" */
	private static $rel = null;

	/** 플러그인 로드 시점(요청 해석 전)에 언어 코드를 떼어 낸다. */
	public static function boot() {
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$uri  = (string) $_SERVER['REQUEST_URI']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$base = self::home_path();
		if ( '' !== $base && 0 !== strpos( $uri, $base ) ) {
			return;
		}
		$rel = substr( $uri, strlen( $base ) );
		// REST·로그인·wc-ajax 등은 언어 주소가 아니다 (원문).
		if ( preg_match( '#^/(?:wp-json(?:/|\?|$)|wp-login\.php|wp-cron\.php|xmlrpc\.php|wp-admin(?:/|$))#', $rel )
			|| false !== strpos( $rel, 'rest_route=' ) || false !== strpos( $rel, 'wc-ajax=' ) ) {
			return;
		}
		self::$front = true;
		self::$lang  = self::BASE;
		if ( preg_match( '#^/(' . implode( '|', self::all() ) . ')(?=/|\?|$)(.*)$#', $rel, $m ) ) {
			$rest = $m[2];
			if ( '' === $rest || '?' === $rest[0] ) {
				$rest = '/' . $rest;
			}
			// 예전 /vi/… 주소: 기본 언어는 언어 코드 없는 주소 하나만 쓴다.
			$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( self::BASE === $m[1] && in_array( $method, array( 'GET', 'HEAD' ), true ) && ! headers_sent() ) {
				header( 'Location: ' . $base . $rest, true, 301 );
				exit;
			}
			self::$lang             = $m[1];
			self::$rel              = $rest;
			$_SERVER['REQUEST_URI'] = $base . $rest;
		} else {
			self::$rel = '' === $rel ? '/' : $rel;
		}
		add_filter( 'locale', array( __CLASS__, 'locale' ) );
	}

	/** 화면 요청의 WordPress 언어 팩을 주소 언어에 맞춘다 (관리자·REST 는 사이트 언어 그대로). */
	public static function locale( $locale ) {
		return self::WP_LOCALE[ self::$lang ] ?? $locale;
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_flush_sitemap' ), 30 );
		if ( is_admin() ) {
			return;
		}
		if ( self::$front ) {
			if ( self::is_prefixed() ) {
				add_filter( 'home_url', array( __CLASS__, 'filter_home_url' ), 10, 3 );
				add_filter( 'redirect_canonical', array( __CLASS__, 'redirect_canonical' ), 10, 2 );
				add_filter( 'rank_math/frontend/canonical', array( __CLASS__, 'canonical' ) );
			}
			add_filter( 'language_attributes', array( __CLASS__, 'language_attributes' ) );
			add_filter( 'rank_math/opengraph/facebook/og_locale', array( __CLASS__, 'og_locale' ) );
			add_action( 'wp_head', array( __CLASS__, 'hreflang' ), 2 );
		}
		// 사이트맵: 거래글·홈 주소마다 언어별 주소와 hreflang 을 함께 싣는다.
		add_filter( 'rank_math/sitemap/url', array( __CLASS__, 'sitemap_url' ), 10, 2 );
		foreach ( array( 'page', 'post', TD_Post_Type::POST_TYPE ) as $t ) {
			add_filter( "rank_math/sitemap/{$t}_urlset", array( __CLASS__, 'sitemap_urlset' ) );
		}
	}

	/* ---------------- sitemap ---------------- */

	/** 플러그인 버전이 바뀌면 Rank Math 사이트맵 캐시를 한 번 비운다 (언어별 주소 반영). */
	public static function maybe_flush_sitemap() {
		if ( get_option( 'todaydeal_sitemap_ver' ) === TODAYDEAL_VERSION ) {
			return;
		}
		update_option( 'todaydeal_sitemap_ver', TODAYDEAL_VERSION, false );
		if ( class_exists( 'RankMath\Sitemap\Cache' ) ) {
			RankMath\Sitemap\Cache::invalidate_storage();
		}
	}

	public static function sitemap_urlset( $urlset ) {
		return false === strpos( $urlset, 'xmlns:xhtml' ) ? str_replace( '<urlset ', '<urlset xmlns:xhtml="http://www.w3.org/1999/xhtml" ', $urlset ) : $urlset;
	}

	/** 사이트맵 주소가 언어별 주소 대상(홈·거래글 상세)인가. */
	private static function loc_covered( $loc ) {
		$root = self::home_root();
		if ( untrailingslashit( $loc ) === $root ) {
			return true;
		}
		$obj  = get_post_type_object( TD_Post_Type::POST_TYPE );
		$slug = $obj && ! empty( $obj->rewrite['slug'] ) ? $obj->rewrite['slug'] : TD_Post_Type::POST_TYPE;
		if ( 0 === strpos( $loc, $root . '/' . trim( $slug, '/' ) . '/' ) ) {
			return true;
		}
		// v0.6.0: 모든 언어로 번역된 페이지·글
		$id = url_to_postid( $loc );
		return $id && class_exists( 'TD_Page_I18n' ) && TD_Page_I18n::complete( $id );
	}

	public static function sitemap_url( $output, $url ) {
		$loc = (string) ( $url['loc'] ?? '' );
		if ( '' === $loc || ! self::loc_covered( $loc ) ) {
			return $output;
		}
		$links = '';
		foreach ( self::all() as $l ) {
			$links .= "\t\t<xhtml:link rel=\"alternate\" hreflang=\"{$l}\" href=\"" . esc_url( self::localize_url( $loc, $l ) ) . "\" />\n";
		}
		$links .= "\t\t<xhtml:link rel=\"alternate\" hreflang=\"x-default\" href=\"" . esc_url( $loc ) . "\" />\n";
		$entry  = preg_replace( '#(\s*)</url>#', "\n" . rtrim( $links ) . '$1</url>', $output, 1 );
		$out    = $entry;
		$root   = preg_quote( self::home_root(), '#' );
		foreach ( self::prefixed() as $l ) {
			$out .= preg_replace( '#<loc>(' . $root . ')#', '<loc>$1/' . $l, $entry, 1 );
		}
		return $out;
	}

	/* ---------------- state ---------------- */

	public static function current() {
		return self::$lang;
	}

	/** 번역을 보여 줄 요청인가 (원문 ko 가 아닌 화면 언어 — 기본 주소의 베트남어 포함). */
	public static function is_translated() {
		return self::SOURCE !== self::$lang;
	}

	/** 언어 코드가 붙은 주소로 들어온 요청인가 (/ko/ /en/ /ru/). */
	public static function is_prefixed() {
		return self::$front && self::BASE !== self::$lang;
	}

	/** 모든 언어 (원문 포함). */
	public static function all() {
		return array_merge( array( self::SOURCE ), self::LANGS );
	}

	/** 주소에 언어 코드가 붙는 언어 (기본 언어 vi 제외). */
	public static function prefixed() {
		return array_values( array_diff( self::all(), array( self::BASE ) ) );
	}

	private static function home_path() {
		return untrailingslashit( (string) wp_parse_url( get_option( 'home' ), PHP_URL_PATH ) );
	}

	private static function home_root() {
		return untrailingslashit( get_option( 'home' ) );
	}

	/** 현재 페이지의 언어별 주소. $query=false 면 검색 조건 없이(hreflang 용). */
	public static function url_for( $lang, $query = true ) {
		$rel = null === self::$rel ? '/' : self::$rel;
		if ( ! $query ) {
			$rel = strtok( $rel, '?' );
		}
		$prefix = self::BASE === $lang ? '' : '/' . $lang;
		return self::home_root() . $prefix . $rel;
	}

	public static function alternates( $query = true ) {
		$out = array();
		foreach ( self::all() as $l ) {
			$out[ $l ] = self::url_for( $l, $query );
		}
		return $out;
	}

	/** 언어별 페이지로 색인할 화면: 홈·거래글 목록·거래글 상세. */
	public static function is_covered() {
		return is_front_page() || is_singular( TD_Post_Type::POST_TYPE ) || is_post_type_archive( TD_Post_Type::POST_TYPE )
			|| ( class_exists( 'TD_Frontend_Views' ) && TD_Frontend_Views::is_listings_page() )
			|| ( is_singular( array( 'page', 'post' ) ) && class_exists( 'TD_Page_I18n' ) && TD_Page_I18n::complete( get_queried_object_id() ) );
	}

	/** 언어 버튼이 언어 주소로 이동할 화면 (색인 대상, 404 제외). */
	public static function has_alternates() {
		return self::is_covered() && ! is_404();
	}

	/** 사이트 주소의 언어 (언어 코드가 없거나 사이트 밖 주소면 기본 언어 vi). */
	public static function lang_of_url( $url ) {
		$root = preg_quote( preg_replace( '#^https?://#', '', self::home_root() ), '#' );
		return preg_match( '#^(?:https?:)?//' . $root . '/(' . implode( '|', self::prefixed() ) . ')(?:/|\?|\#|$)#', (string) $url, $m ) ? $m[1] : self::BASE;
	}

	/** 주소에 언어 코드 붙이기 (이미 붙어 있거나 사이트 밖 주소면 그대로). */
	public static function localize_url( $url, $lang = null ) {
		$lang = $lang ?: ( self::$front ? self::$lang : self::BASE );
		if ( self::BASE === $lang ) {
			return $url;
		}
		$host = preg_quote( (string) wp_parse_url( get_option( 'home' ), PHP_URL_HOST ), '#' );
		$port = wp_parse_url( get_option( 'home' ), PHP_URL_PORT );
		$root = '#^(https?://' . $host . ( $port ? ':' . (int) $port : '' ) . preg_quote( self::home_path(), '#' ) . ')';
		if ( preg_match( $root . '/(' . implode( '|', self::prefixed() ) . ')(/|\?|\#|$)#', $url ) ) {
			return $url;
		}
		return preg_replace( $root . '(/|\?|\#|$)#', '$1/' . $lang . '$2', $url, 1 );
	}

	/* ---------------- filters ---------------- */

	public static function filter_home_url( $url, $path, $scheme ) {
		$p = ltrim( (string) $path, '/' );
		if ( 'rest' === $scheme || 0 === strpos( $p, 'wp-json' ) || false !== strpos( $url, 'rest_route=' )
			|| 0 === strpos( $p, 'wp-login' ) || 0 === strpos( $p, 'wp-admin' ) || false !== strpos( $url, 'wc-ajax=' ) ) {
			return $url;
		}
		return self::localize_url( $url );
	}

	/** 언어 코드만 다른 같은 주소로 보내는 정규화 리다이렉트는 막는다(무한 반복 방지). */
	public static function redirect_canonical( $redirect_url, $requested_url ) {
		if ( ! $redirect_url ) {
			return $redirect_url;
		}
		$strip = preg_replace( '#^(https?://[^/]+' . preg_quote( self::home_path(), '#' ) . ')/' . preg_quote( self::$lang, '#' ) . '(/|\?|$)#', '$1$2', $redirect_url );
		$norm  = function ( $u ) {
			return preg_replace( '#^https?://#', '', untrailingslashit( (string) $u ) );
		};
		if ( $norm( $strip ) === $norm( $requested_url ) || $norm( $redirect_url ) === $norm( $requested_url ) ) {
			return false;
		}
		return self::localize_url( $redirect_url );
	}

	public static function language_attributes( $output ) {
		return preg_replace( '/lang="[^"]*"/', 'lang="' . esc_attr( self::$lang ) . '"', $output );
	}

	public static function og_locale( $locale ) {
		return self::OG_LOCALE[ self::$lang ] ?? $locale;
	}

	/** 색인 대상이 아닌 페이지는 기본(언어 코드 없는) 주소를 대표 주소로. */
	public static function canonical( $canonical ) {
		if ( ! $canonical || self::is_covered() ) {
			return $canonical;
		}
		return preg_replace( '#^(https?://[^/]+' . preg_quote( self::home_path(), '#' ) . ')/' . preg_quote( self::$lang, '#' ) . '(/|\?|$)#', '$1$2', $canonical );
	}

	public static function hreflang() {
		if ( ! self::is_covered() || is_404() || ( function_exists( 'is_search' ) && is_search() ) ) {
			return;
		}
		foreach ( self::alternates( false ) as $l => $u ) {
			printf( '<link rel="alternate" hreflang="%s" href="%s" />' . "\n", esc_attr( $l ), esc_url( $u ) );
		}
		printf( '<link rel="alternate" hreflang="x-default" href="%s" />' . "\n", esc_url( self::url_for( self::BASE, false ) ) );
	}
}
