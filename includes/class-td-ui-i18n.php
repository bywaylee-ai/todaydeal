<?php
/**
 * 화면 문구 번역 사전 (v0.6.0, 다국어 4단계)
 *
 * - 버튼·안내·메뉴 같은 화면 문구를 언어 주소(/en/ /vi/ /ru/)에서 서버가 사전으로 바꿔 보낸다.
 *   GTranslate(브라우저 번역) 없이 완성된 번역 HTML → 빠르고, 검색엔진도 번역 화면을 읽는다.
 * - 사전 = GlotPress 프로젝트 todaydeal/ui 의 현재 번역 (v0.12.0부터, class-td-glotpress.php).
 *   GlotPress 가 꺼져 있으면 예전 보관 장소를 쓴다: 기본 사전 파일 languages/ui-i18n.json + 관리자 수정·자동 추가분(option todaydeal_ui_i18n).
 *   키는 화면에 보이는 원문(공백 정리, 끝의 " ·" 제거). 숫자는 {0},{1}… 로 바꿔서도 찾고,
 *   {a} {b} 가 들어간 키는 패턴(사용자 키워드 등 가변 부분)으로 찾는다.
 * - "한국어 <span lang="vi">베트남어</span>" 이중 표기는 언어 주소에서 베트남어 보조 표기를 빼고 한국어를 번역한다.
 * - .notranslate / translate="no" 안(서버가 번역한 거래글 내용, 닉네임 등)은 건드리지 않는다.
 * - 사전에 없는 한글 문구가 하나라도 있거나 아직 번역 안 된 거래글이 있으면, 그 요청은 v0.5.0 방식
 *   (원문 + GTranslate)으로 보내고, 빠진 문구는 대기열에 모아 크론이 AI로 번역해 사전에 넣는다(자동 보완).
 * - 브라우저에서 스크립트가 그리는 문구(채팅·알림 창)는 assets/js/ui-i18n.js 가 같은 사전으로 바꾼다.
 */

defined( 'ABSPATH' ) || exit;

class TD_UI_I18n {

	const BASE_FILE   = 'languages/ui-i18n.json';
	const OPT         = 'todaydeal_ui_i18n';
	const OPT_MISSING = 'todaydeal_ui_i18n_missing';
	const CRON_FILL   = 'todaydeal_ui_i18n_fill';
	const MISSING_MAX = 300;
	const KEY_MAX     = 300;
	const FILL_BATCH  = 30;
	const ON_MARK     = '"server":"td-ui-on"';
	const OFF_MARK    = '"server":""';
	const NAMES       = array( 'en' => 'English', 'vi' => 'Vietnamese', 'ru' => 'Russian' );
	const ATTRS       = array( 'placeholder', 'aria-label', 'title', 'alt' );
	const VOID        = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );

	private static $entries  = null;
	private static $dict     = array();
	private static $patterns = array();
	private static $server   = false;

	public static function init() {
		add_action( self::CRON_FILL, array( __CLASS__, 'fill' ) );
		if ( is_admin() ) {
			return;
		}
		add_action( 'template_redirect', array( __CLASS__, 'start' ), 999 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 2 );
	}

	/* ---------------- dictionary ---------------- */

	public static function langs() {
		return TD_Lang_URL::LANGS;
	}

	public static function base_entries() {
		$file = TODAYDEAL_PLUGIN_DIR . self::BASE_FILE;
		$json = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
		return is_array( $json['entries'] ?? null ) ? $json['entries'] : array();
	}

	public static function overrides() {
		$o = get_option( self::OPT, array() );
		return is_array( $o ) ? $o : array();
	}

	/** 기본 사전 + 관리자/자동 추가분. key => [en,vi,ru,js?,src?] */
	public static function entries() {
		if ( null !== self::$entries ) {
			return self::$entries;
		}
		if ( TD_GlotPress::ready() ) {
			self::$entries = TD_GlotPress::ui_entries();
			return self::$entries;
		}
		$all = self::base_entries();
		foreach ( self::overrides() as $k => $row ) {
			$all[ $k ] = array_merge( $all[ $k ] ?? array(), array_filter( (array) $row, function ( $v ) {
				return '' !== $v && null !== $v;
			} ) );
		}
		self::$entries = $all;
		return $all;
	}

	public static function reset_cache() {
		self::$entries  = null;
		self::$dict     = array();
		self::$patterns = array();
	}

	/** 관리자 수정·자동 추가 저장. 빈 값은 기본 사전 값 사용. */
	public static function save_override( $key, array $row ) {
		$key = self::norm( $key );
		if ( '' === $key ) {
			return;
		}
		if ( TD_GlotPress::ready() ) {
			TD_GlotPress::ui_save( $key, $row );
			return;
		}
		$o         = self::overrides();
		$o[ $key ] = array_merge( $o[ $key ] ?? array(), $row );
		update_option( self::OPT, $o, false );
		self::reset_cache();
	}

	public static function delete_override( $key ) {
		if ( TD_GlotPress::ready() ) {
			return; // GlotPress 에서는 번역 기록(이전 번역)으로 되돌린다.
		}
		$o = self::overrides();
		unset( $o[ $key ] );
		update_option( self::OPT, $o, false );
		self::reset_cache();
	}

	/** 번역 값 (vi 는 "한국어 · Tiếng Việt" 의 베트남어 부분도 사용). */
	public static function value( $key, array $row, $lang ) {
		$v = trim( (string) ( $row[ $lang ] ?? '' ) );
		if ( '' === $v && 'vi' === $lang ) {
			$v = self::mixed_vi( $key );
		}
		return $v;
	}

	/** "한국어 · Tiếng Việt" 꼴이면 베트남어 부분. */
	public static function mixed_vi( $key ) {
		if ( preg_match( '/^(.*\p{Hangul}.*?) · ([^\p{Hangul}]*\p{Latin}[^\p{Hangul}]*)$/u', (string) $key, $m ) ) {
			// 한국어 앞의 이모지·기호(🎉 ✅ +)는 베트남어 쪽에도 붙인다.
			$vi = trim( $m[2] );
			if ( preg_match( '/^([^\p{L}\p{N}]+)/u', $m[1], $pre ) && 0 !== strpos( $vi, trim( $pre[1] ) ) ) {
				$vi = trim( $pre[1] ) . ' ' . $vi;
			}
			return $vi;
		}
		return '';
	}

	/** 한 언어의 사전: 일반 키 => 번역 (패턴 키는 self::$patterns). */
	public static function dict( $lang ) {
		if ( isset( self::$dict[ $lang ] ) ) {
			return self::$dict[ $lang ];
		}
		$d = array();
		$p = array();
		foreach ( self::entries() as $k => $row ) {
			$v = self::value( $k, (array) $row, $lang );
			if ( '' === $v ) {
				continue;
			}
			if ( preg_match( '/\{[a-e]\}/', $k ) ) {
				$p[] = array( self::pattern_regex( $k ), $v );
			} else {
				$d[ $k ] = $v;
			}
		}
		self::$dict[ $lang ]     = $d;
		self::$patterns[ $lang ] = $p;
		return $d;
	}

	private static function pattern_regex( $key ) {
		$parts = preg_split( '/(\{[a-e]\}|\{\d+\})/', $key, -1, PREG_SPLIT_DELIM_CAPTURE );
		$re    = '';
		foreach ( $parts as $part ) {
			if ( preg_match( '/^\{([a-e])\}$/', $part, $m ) ) {
				$re .= '(?P<' . $m[1] . '>.+?)';
			} elseif ( preg_match( '/^\{(\d+)\}$/', $part, $m ) ) {
				$re .= '(?P<n' . $m[1] . '>\d+)';
			} else {
				$re .= preg_quote( $part, '/' );
			}
		}
		return '/^' . $re . '$/u';
	}

	/** 화면 문구 정리: 엔티티 풀기, 공백 정리, 끝에 매달린 " ·" 제거. */
	public static function norm( $s ) {
		$s = html_entity_decode( (string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$s = trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $s ) );
		return trim( (string) preg_replace( '/\s*·$/u', '', $s ) );
	}

	/** 숫자를 {0},{1}… 로 바꾼 키와 숫자 목록. */
	public static function digit_key( $text ) {
		$nums = array();
		$key  = preg_replace_callback( '/\d+/', function ( $m ) use ( &$nums ) {
			$nums[] = $m[0];
			return '{' . ( count( $nums ) - 1 ) . '}';
		}, (string) $text );
		return array( $key, $nums );
	}

	/** 정리된 원문 → 번역 (없으면 null). */
	public static function lookup( $text, $lang ) {
		if ( '' === $text || ! in_array( $lang, self::langs(), true ) ) {
			return null;
		}
		$d = self::dict( $lang );
		if ( isset( $d[ $text ] ) ) {
			return $d[ $text ];
		}
		list( $key, $nums ) = self::digit_key( $text );
		if ( $nums && isset( $d[ $key ] ) ) {
			$map = array();
			foreach ( $nums as $i => $n ) {
				$map[ '{' . $i . '}' ] = $n;
			}
			return strtr( $d[ $key ], $map );
		}
		foreach ( self::$patterns[ $lang ] as $p ) {
			if ( preg_match( $p[0], $text, $m ) ) {
				$map = array();
				foreach ( $m as $name => $val ) {
					if ( is_string( $name ) ) {
						$map[ '{' . ( 'n' === $name[0] ? substr( $name, 1 ) : $name ) . '}' ] = $val;
					}
				}
				return strtr( $p[1], $map );
			}
		}
		return null;
	}

	/** 코드에서 쓰는 번역 함수: 원문 문구 → 지정 언어(기본: 주소 언어). 없으면 원문. */
	public static function t( $text, $lang = null ) {
		$lang = $lang ?: TD_Lang_URL::current();
		if ( TD_Lang_URL::SOURCE === $lang ) {
			return $text;
		}
		$v = self::lookup( self::norm( $text ), $lang );
		return null === $v ? $text : $v;
	}

	/* ---------------- request ---------------- */

	public static function is_server() {
		return self::$server;
	}

	/** 서버 번역 대상 화면: 홈·거래글 목록·상세 또는 번역된 페이지/글 (404·검색·피드 제외). */
	public static function server_page() {
		if ( is_404() || is_search() || is_feed() || is_embed() || is_preview() ) {
			return false;
		}
		if ( TD_Lang_URL::is_covered() ) {
			return true;
		}
		return class_exists( 'TD_Page_I18n' ) && TD_Page_I18n::server_page();
	}

	public static function start() {
		if ( ! TD_Lang_URL::is_translated() || wp_doing_ajax() || ! apply_filters( 'todaydeal_ui_i18n_enabled', true ) || ! self::server_page() ) {
			return;
		}
		self::$server = true;
		add_filter( 'get_term', array( __CLASS__, 'term_name' ), 10, 2 );
		add_filter( 'document_title_parts', array( __CLASS__, 'title_parts' ), 20 );
		ob_start( array( __CLASS__, 'filter_html' ) );
	}

	/** 카테고리 이름도 사전으로 ("골프용품 Hanoi" 같은 조합 문구가 자연스럽게 번역됨). */
	public static function term_name( $term, $taxonomy ) {
		if ( $term instanceof WP_Term && class_exists( 'TD_Taxonomy_Adapter' ) && TD_Taxonomy_Adapter::TAXONOMY === $taxonomy ) {
			$v = self::lookup( self::norm( $term->name ), TD_Lang_URL::current() );
			if ( null !== $v ) {
				$term->name = $v;
			}
		}
		return $term;
	}

	/** 문서 제목(<title>): 거래글은 번역된 제목, 사이트 이름·설명은 사전 (Rank Math 가 켜져 있으면 Rank Math 제목이 우선). */
	public static function title_parts( $parts ) {
		if ( is_singular( TD_Post_Type::POST_TYPE ) && class_exists( 'TD_Content_I18n' ) ) {
			$t = TD_Content_I18n::get( get_queried_object_id(), TD_Lang_URL::current() );
			if ( ! empty( $t['title'] ) ) {
				$parts['title'] = $t['title'];
			}
		}
		foreach ( array( 'title', 'site', 'tagline' ) as $k ) {
			if ( isset( $parts[ $k ] ) ) {
				$parts[ $k ] = self::t( $parts[ $k ] );
			}
		}
		return $parts;
	}

	/** 브라우저용 사전: 스크립트가 그리는 문구(js 표시된 항목)와 패턴만. */
	public static function enqueue() {
		if ( ! self::$server ) {
			return;
		}
		$lang = TD_Lang_URL::current();
		$d    = array();
		$p    = array();
		foreach ( self::entries() as $k => $row ) {
			$v = self::value( $k, (array) $row, $lang );
			if ( '' === $v || empty( $row['js'] ) ) {
				continue;
			}
			if ( preg_match( '/\{[a-e]\}/', $k ) ) {
				$p[] = array( $k, $v );
			} else {
				$d[ $k ] = $v;
			}
		}
		wp_enqueue_script( 'todaydeal-ui-i18n', TODAYDEAL_PLUGIN_URL . 'assets/js/ui-i18n.js', array( 'todaydeal-lang-detect' ), TODAYDEAL_VERSION, false );
		wp_add_inline_script( 'todaydeal-ui-i18n', 'window.tdUiI18n=' . wp_json_encode( array( 'd' => (object) $d, 'p' => $p ), JSON_UNESCAPED_UNICODE ) . ';', 'before' );
	}

	/** lang-detect.js 설정의 server 값 (출력 필터가 실패하면 '' 로 바뀐다). */
	public static function js_flag() {
		return self::$server ? 'td-ui-on' : '';
	}

	/* ---------------- HTML filter ---------------- */

	public static function filter_html( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<body' ) || false === strpos( $html, self::ON_MARK ) ) {
			return $html;
		}
		$missing = array();
		$out     = self::translate_html( $html, TD_Lang_URL::current(), $missing );
		if ( $missing ) {
			self::queue( $missing );
			return self::fallback( $html );
		}
		if ( class_exists( 'TD_Content_I18n' ) && TD_Content_I18n::has_pending() ) {
			return self::fallback( $html ); // 아직 번역 안 된 거래글 → 이번엔 화면 번역(GTranslate)
		}
		return $out;
	}

	private static function fallback( $html ) {
		return str_replace( self::ON_MARK, self::OFF_MARK, $html );
	}

	/**
	 * HTML 문서의 화면 문구를 번역한다. 사전에 없는 한글 문구는 $missing(키 => 베트남어 보조 표기)에 모은다.
	 * <head> 는 그대로(문서 제목은 document_title_parts 필터), script/style/주석도 그대로, textarea 는 여는 태그의 placeholder 만.
	 */
	public static function translate_html( $html, $lang, array &$missing ) {
		$tokens  = preg_split( '#(<!--.*?-->|<script\b.*?</script\s*>|<style\b.*?</style\s*>|<textarea\b.*?</textarea\s*>|<[^>]*>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$out     = array();
		$stack   = array(); // [name, skip, drop, quiet]
		self::$quiet = 0;
		$skip    = 0;
		$drop    = 0;
		$in_body = false;
		$prev    = null; // 바로 앞의 빠진 한글 문구 키 (뒤따르는 베트남어 보조 표기를 힌트로)
		$hint    = '';
		foreach ( $tokens as $tok ) {
			if ( '<' !== $tok[0] ) {
				if ( $drop ) {
					$hint .= $tok;
					continue;
				}
				$out[] = ( $skip || ! $in_body ) ? $tok : self::translate_text( $tok, $lang, $missing, $prev );
				continue;
			}
			if ( 0 === strpos( $tok, '<!--' ) || preg_match( '#^<(script|style)\b#i', $tok ) ) {
				if ( ! $drop ) {
					$out[] = $tok;
				}
				continue;
			}
			if ( preg_match( '#^<textarea\b[^>]*>#i', $tok, $open ) ) {
				if ( ! $drop ) {
					$out[] = ( $skip || ! $in_body ) ? $tok : self::translate_attrs( $open[0], $lang, $missing ) . substr( $tok, strlen( $open[0] ) );
				}
				continue;
			}
			if ( '/' === ( $tok[1] ?? '' ) ) {
				$name     = strtolower( (string) preg_replace( '#^</\s*([a-z0-9-]+).*$#is', '$1', $tok ) );
				$was_drop = $drop > 0;
				for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
					if ( $stack[ $i ][0] === $name ) {
						while ( count( $stack ) > $i ) {
							$e     = array_pop( $stack );
							$skip -= $e[1];
							$drop -= $e[2];
							self::$quiet -= $e[3];
						}
						break;
					}
				}
				if ( $was_drop ) {
					if ( ! $drop ) { // 베트남어 보조 표기 끝: 앞 문구의 힌트로
						if ( null !== $prev && isset( $missing[ $prev ] ) && '' === $missing[ $prev ] ) {
							$missing[ $prev ] = self::norm( $hint );
						}
						$hint = '';
						$prev = null;
					}
					continue;
				}
				$out[] = $tok;
				continue;
			}
			if ( ! preg_match( '#^<([a-z][a-z0-9-]*)#i', $tok, $m ) ) {
				if ( ! $drop ) {
					$out[] = $tok;
				}
				continue;
			}
			$name    = strtolower( $m[1] );
			$is_void = in_array( $name, self::VOID, true ) || '/>' === substr( $tok, -2 );
			$e_skip  = (int) ( preg_match( '#\sclass\s*=\s*"[^"]*\b(notranslate|td-ugc|gtranslate_wrapper|display-name|username)\b#i', $tok ) || preg_match( '#\stranslate\s*=\s*"no"#i', $tok ) );
			$e_drop  = (int) ( ! $skip && 'span' === $name && preg_match( '#\slang\s*=\s*"vi"#i', $tok ) );
			// v0.13.1: 베트남어 화면에서는 문단으로 쓴 베트남어 병기(<p class="td-vi" lang="vi">)도 뺀다 — 바로 앞 한국어 문단이 베트남어로 번역되므로 중복.
			if ( ! $e_drop && ! $skip && $in_body && 'vi' === $lang && preg_match( '#\slang\s*=\s*"vi"#i', $tok ) && preg_match( '#\sclass\s*=\s*"[^"]*\btd-vi\b#i', $tok ) ) {
				$e_drop = 1;
			}
			// 관리 막대(#wpadminbar): 사전에 있는 문구는 번역하되, 다른 플러그인 메뉴 문구는 사전에 모으지 않는다.
			$e_quiet = (int) preg_match( '#\sid\s*=\s*"wpadminbar"#i', $tok );
			if ( 'body' === $name ) {
				$in_body = true;
			}
			if ( ! $drop ) {
				if ( $e_drop ) {
					$hint = '';
				} else {
					$prev  = null;
					$out[] = ( $skip || $e_skip || ! $in_body ) ? $tok : self::translate_attrs( $tok, $lang, $missing );
				}
			}
			if ( ! $is_void ) {
				$stack[]      = array( $name, $e_skip, $e_drop, $e_quiet );
				$skip        += $e_skip;
				$drop        += $e_drop;
				self::$quiet += $e_quiet;
			}
		}
		return implode( '', $out );
	}

	private static $quiet = 0;

	private static function note_missing( $text, array &$missing ) {
		if ( self::$quiet || ! preg_match( '/\p{Hangul}/u', $text ) ) {
			return null;
		}
		$key = self::digit_key( $text )[0];
		if ( ! isset( $missing[ $key ] ) ) {
			$missing[ $key ] = '';
		}
		return $key;
	}

	private static function translate_text( $tok, $lang, array &$missing, &$prev ) {
		$text = self::norm( $tok );
		if ( '' === $text ) {
			return $tok;
		}
		$v = self::lookup( $text, $lang );
		if ( null === $v ) {
			$prev = self::note_missing( $text, $missing );
			return $tok;
		}
		$prev = null;
		preg_match( '/^[\s\x{00A0}]*/u', $tok, $lead );
		preg_match( '/[\s\x{00A0}]*$/u', $tok, $trail );
		return $lead[0] . esc_html( $v ) . $trail[0];
	}

	private static function translate_attrs( $tag, $lang, array &$missing ) {
		$names = self::ATTRS;
		if ( preg_match( '#^<input\b#i', $tag ) && preg_match( '#\stype\s*=\s*"(submit|button|reset)"#i', $tag ) ) {
			$names[] = 'value';
		}
		return preg_replace_callback( '#(\s(?:' . implode( '|', $names ) . ')\s*=\s*")([^"]*)(")#i', function ( $m ) use ( $lang, &$missing ) {
			$text = self::norm( $m[2] );
			if ( '' === $text ) {
				return $m[0];
			}
			$v = self::lookup( $text, $lang );
			if ( null === $v ) {
				self::note_missing( $text, $missing );
				return $m[0];
			}
			return $m[1] . esc_attr( $v ) . $m[3];
		}, $tag );
	}

	/* ---------------- missing → AI ---------------- */

	public static function missing() {
		$m = get_option( self::OPT_MISSING, array() );
		return is_array( $m ) ? $m : array();
	}

	/** 빠진 문구를 대기열에 넣고 번역 크론 예약. $found = 키 => 베트남어 힌트. */
	public static function queue( array $found, $js = false ) {
		$q     = self::missing();
		$added = 0;
		foreach ( $found as $key => $hint ) {
			$key = (string) $key;
			if ( '' === $key || mb_strlen( $key ) > self::KEY_MAX || isset( $q[ $key ] ) || count( $q ) >= self::MISSING_MAX || $added >= 50 ) {
				continue;
			}
			$q[ $key ] = array(
				'hint' => self::digit_key( (string) $hint )[0],
				'url'  => TD_Lang_URL::url_for( TD_Lang_URL::SOURCE, false ),
				'js'   => $js ? 1 : 0,
				'try'  => 0,
				'at'   => time(),
			);
			++$added;
		}
		if ( $added ) {
			update_option( self::OPT_MISSING, $q, false );
		}
		if ( $q && ! wp_next_scheduled( self::CRON_FILL ) && class_exists( 'TD_SEO_I18n' ) && TD_SEO_I18n::ai_ready() ) {
			wp_schedule_single_event( time() + 10, self::CRON_FILL );
		}
		return $added;
	}

	/** 크론: 대기열 문구를 AI로 번역해 사전(자동 추가분)에 넣는다. 넣은 개수를 돌려준다. */
	public static function fill() {
		if ( ! class_exists( 'TD_SEO_I18n' ) || ! TD_SEO_I18n::ai_ready() ) {
			return 0;
		}
		$q     = self::missing();
		$batch = array_slice( $q, 0, self::FILL_BATCH, true );
		if ( ! $batch ) {
			return 0;
		}
		$res = array();
		foreach ( self::langs() as $lang ) {
			$ask = array();
			foreach ( $batch as $key => $info ) {
				$hint = (string) ( $info['hint'] ?? '' );
				$mvi  = self::mixed_vi( $key );
				if ( 'vi' === $lang && ( '' !== $hint || '' !== $mvi ) ) {
					$res[ $key ]['vi'] = '' !== $hint ? $hint : $mvi;
					continue;
				}
				$ask[ $key ] = $hint;
			}
			if ( $ask ) {
				foreach ( (array) self::call_ai( $ask, $lang ) as $key => $v ) {
					if ( isset( $batch[ $key ] ) && is_string( $v ) && '' !== trim( $v ) ) {
						$res[ $key ][ $lang ] = sanitize_text_field( $v );
					}
				}
			}
		}
		$gp   = TD_GlotPress::ready();
		$o    = $gp ? array() : self::overrides();
		$done = 0;
		foreach ( $batch as $key => $info ) {
			$row = $res[ $key ] ?? array();
			if ( count( $row ) === count( self::langs() ) ) {
				$row = array_merge( $row, array( 'src' => 'auto', 'js' => (int) ( $info['js'] ?? 0 ) ) );
				if ( $gp ) {
					foreach ( self::langs() as $l ) { // 이미 번역이 있는 언어는 덮어쓰지 않는다
						if ( '' !== trim( (string) ( self::entries()[ $key ][ $l ] ?? '' ) ) ) {
							unset( $row[ $l ] );
						}
					}
					if ( isset( self::entries()[ $key ] ) ) {
						unset( $row['src'], $row['js'] );
					}
					TD_GlotPress::ui_save( $key, $row ); // AI 자동 추가분도 GlotPress 에 ([auto] 표시)
				} else {
					$o[ $key ] = array_merge( $o[ $key ] ?? array(), $row );
				}
				unset( $q[ $key ] );
				++$done;
			} elseif ( ++$q[ $key ]['try'] >= 3 ) {
				unset( $q[ $key ] );
				TD_Audit_Log::record( 'ui_translate', 'system', 0, 'failure', array( 'key' => mb_substr( $key, 0, 80 ) ) );
			}
		}
		if ( ! $gp ) {
			update_option( self::OPT, $o, false );
		}
		update_option( self::OPT_MISSING, $q, false );
		self::reset_cache();
		if ( $q && ! wp_next_scheduled( self::CRON_FILL ) ) {
			wp_schedule_single_event( time() + 30, self::CRON_FILL );
		}
		return $done;
	}

	/** @param array $ask 원문 => 베트남어 참고(없으면 '') */
	private static function call_ai( array $ask, $lang ) {
		$system = 'You translate user-interface strings of a secondhand marketplace website for Vietnam (buttons, labels, notices, menu items, category names). '
			. 'The input is a JSON object: each key is a source string (mostly Korean); the value is an optional Vietnamese reference with the same meaning. '
			. 'Translate each key into ' . self::NAMES[ $lang ] . '. Return ONLY a JSON object mapping every input key, exactly as given, to its translation. No markdown, no explanations. '
			. 'Rules: keep placeholders like {0} {1} {a} {b} exactly; keep emoji, symbols, arrows, brand and product names (TodayDeal, Zalo, Google, iPhone), currency codes and units; '
			. 'if a key has the form "Korean · Vietnamese" (both mean the same) output ONE phrase in the target language only, without the separator; '
			. 'use short, natural UI wording; when {0} is a count prefer number-neutral wording.';
		$timeout = function () {
			return 120; // 기본 30초로는 긴 번역이 끊긴다 (크론에서만 실행).
		};
		add_filter( 'wp_ai_client_default_request_timeout', $timeout );
		try {
			$result = wp_ai_client_prompt( wp_json_encode( (object) $ask, JSON_UNESCAPED_UNICODE ) )
				->using_provider( TD_SEO_I18n::ANTHROPIC )
				->using_system_instruction( $system )
				->using_temperature( 0 )
				->generate_text();
		} catch ( Exception $e ) {
			TD_Audit_Log::record( 'ui_translate', 'system', 0, 'failure', array( 'lang' => $lang, 'error' => $e->getMessage() ) );
			return null;
		} finally {
			remove_filter( 'wp_ai_client_default_request_timeout', $timeout );
		}
		if ( is_wp_error( $result ) ) {
			TD_Audit_Log::record( 'ui_translate', 'system', 0, 'failure', array( 'lang' => $lang, 'error' => $result->get_error_message() ) );
			return null;
		}
		$text = trim( (string) preg_replace( '/^```(?:json)?\s*|\s*```$/', '', trim( (string) $result ) ) );
		$data = json_decode( $text, true );
		return is_array( $data ) ? $data : null;
	}
}
