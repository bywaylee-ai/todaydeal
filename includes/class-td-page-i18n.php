<?php
/**
 * 페이지·글 번역 (v0.6.0, 다국어 3단계)
 *
 * - 공개된 페이지(page)·글(post)의 제목과 본문을 AI가 언어별(en/vi/ru)로 한 번 번역해 메타에 저장한다.
 *   본문은 블록 구조(<!-- wp:… --> 주석, HTML 태그, 속성, 쇼트코드)를 그대로 두고 보이는 글만 번역한다.
 * - /en/ /vi/ /ru/ 주소에서 번역이 있으면 제목·본문을 바꿔 보여 주고, hreflang·자기 canonical·사이트맵에 싣는다.
 *   번역이 없거나 원문이 바뀐 뒤(낡은 번역)면 원문 + 화면 번역(GTranslate)으로 보이고 canonical 은 한국어 주소.
 * - 관리자는 편집 화면의 "TodayDeal 번역" 상자에서 언어별 제목·본문을 직접 고치고 "고정"할 수 있다
 *   (고정한 번역은 원문이 바뀌어도 자동 번역이 덮어쓰지 않는다).
 * - 상점·장바구니·결제·내 계정 같은 WooCommerce 화면과 거래글 등록 폼 페이지는 대상이 아니다 (화면 번역 유지).
 * - v0.12.0부터 번역문(제목·본문)은 GlotPress 프로젝트 todaydeal/pages 에 보관한다 (class-td-glotpress.php).
 *   글 메타에는 상태(hash·at·by·locked)만 남는다. GlotPress 가 꺼져 있거나 너무 긴 글은 예전처럼 글 메타에 번역문도 둔다.
 */

defined( 'ABSPATH' ) || exit;

class TD_Page_I18n {

	const META      = '_todaydeal_page_i18n';
	const CRON_ONE  = 'todaydeal_page_translate';
	const TYPES     = array( 'page', 'post' );
	const MAX_CHARS = 20000;

	private static $served = null;

	public static function init() {
		add_action( self::CRON_ONE, array( __CLASS__, 'translate_post' ) );
		add_action( 'save_post', array( __CLASS__, 'on_save' ), 20, 2 );
		if ( is_admin() ) {
			add_action( 'add_meta_boxes', array( __CLASS__, 'add_box' ) );
			add_action( 'save_post', array( __CLASS__, 'save_box' ), 10, 2 );
			return;
		}
		if ( TD_Lang_URL::is_translated() ) {
			add_filter( 'the_title', array( __CLASS__, 'filter_title' ), 5, 2 );
			add_filter( 'single_post_title', array( __CLASS__, 'filter_single_title' ), 5, 2 );
			add_filter( 'the_content', array( __CLASS__, 'filter_content' ), 1 );
			add_filter( 'render_block_core/post-content', array( __CLASS__, 'mark_block' ) );
			add_filter( 'render_block_core/post-title', array( __CLASS__, 'mark_block' ) );
			add_filter( 'rank_math/frontend/title', array( __CLASS__, 'seo_title' ), 30 );
			add_filter( 'rank_math/frontend/description', array( __CLASS__, 'seo_description' ), 30 );
		}
	}

	/* ---------------- eligibility & storage ---------------- */

	/** 번역 대상 글인가 (공개 페이지·글, WooCommerce 화면 제외). */
	public static function eligible( $post ) {
		$post = get_post( $post );
		if ( ! $post || ! in_array( $post->post_type, self::TYPES, true ) || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return false;
		}
		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( array( 'shop', 'cart', 'checkout', 'myaccount' ) as $p ) {
				if ( (int) wc_get_page_id( $p ) === (int) $post->ID ) {
					return false;
				}
			}
		}
		// 거래글 등록 폼 페이지는 스크립트 문구가 많아 화면 번역(GTranslate)을 유지한다.
		if ( has_shortcode( $post->post_content, 'todaydeal_listing_form' ) ) {
			return false;
		}
		return (bool) apply_filters( 'todaydeal_page_i18n_eligible', true, $post );
	}

	public static function source( $post ) {
		$post = get_post( $post );
		return array(
			'title'   => (string) $post->post_title,
			'content' => (string) $post->post_content,
		);
	}

	public static function hash( array $src ) {
		return md5( $src['title'] . "\n" . $src['content'] );
	}

	public static function all( $post_id ) {
		$all = self::meta( $post_id );
		if ( $all && TD_GlotPress::ready() ) {
			$gp = TD_GlotPress::page_get( $post_id );
			foreach ( $all as $lang => $row ) {
				if ( isset( $gp[ $lang ] ) ) { // 번역문은 GlotPress 의 현재 번역
					$all[ $lang ] = array_merge( (array) $row, $gp[ $lang ] );
				}
			}
		}
		return $all;
	}

	/** 글 메타 그대로 (GlotPress 를 쓰면 상태만: hash·at·by·locked·gp). */
	private static function meta( $post_id ) {
		$all = json_decode( (string) get_post_meta( $post_id, self::META, true ), true );
		return is_array( $all ) ? $all : array();
	}

	private static function store( $post_id, array $all ) {
		if ( TD_GlotPress::ready() ) {
			$src = self::source( $post_id );
			foreach ( $all as $lang => $row ) {
				if ( '' === (string) ( $row['title'] ?? '' ) ) {
					continue;
				}
				if ( TD_GlotPress::page_put( $post_id, $src, $lang, (string) $row['title'], (string) ( $row['content'] ?? '' ) ) ) {
					unset( $row['title'], $row['content'] );
					$row['gp']    = 1;
					$all[ $lang ] = $row;
				} else {
					unset( $all[ $lang ]['gp'] ); // GlotPress 에 못 넣은 긴 글: 메타에 보관
				}
			}
		}
		update_post_meta( (int) $post_id, self::META, wp_slash( wp_json_encode( $all, JSON_UNESCAPED_UNICODE ) ) );
	}

	/** 글 메타에 있던 번역문을 GlotPress 로 옮긴다 (옮길 번역문이 있었으면 true). */
	public static function move_to_glotpress( $post_id ) {
		$all = self::meta( $post_id );
		if ( ! TD_GlotPress::ready() || ! array_filter( $all, function ( $row ) {
			return '' !== (string) ( $row['title'] ?? '' );
		} ) ) {
			return false;
		}
		self::store( $post_id, $all );
		return true;
	}

	/** GlotPress 화면에서 사람이 고친 번역: 제목·본문이 다 있으면 그 언어를 고정(직접 수정)으로 표시한다. */
	public static function mark_manual( $post_id, $lang ) {
		$post_id = (int) $post_id;
		if ( ! in_array( $lang, TD_Lang_URL::LANGS, true ) || ! get_post( $post_id ) || ! isset( TD_GlotPress::page_get( $post_id )[ $lang ] ) ) {
			return;
		}
		$all          = self::meta( $post_id );
		$all[ $lang ] = array( 'hash' => self::hash( self::source( $post_id ) ), 'at' => time(), 'by' => 'glotpress', 'locked' => 1, 'gp' => 1 );
		update_post_meta( $post_id, self::META, wp_slash( wp_json_encode( $all, JSON_UNESCAPED_UNICODE ) ) );
	}

	/** 'fresh' | 'locked' | 'stale' | 'none' */
	public static function status( $post_id, $lang, $hash = null ) {
		$t = self::all( $post_id )[ $lang ] ?? null;
		if ( ! $t || '' === (string) ( $t['title'] ?? '' ) ) {
			return 'none';
		}
		if ( ! empty( $t['locked'] ) ) {
			return 'locked';
		}
		$hash = $hash ?: self::hash( self::source( $post_id ) );
		return ( $t['hash'] ?? '' ) === $hash ? 'fresh' : 'stale';
	}

	/** 보여 줄 번역 (최신이거나 고정된 것만). */
	public static function get( $post_id, $lang ) {
		if ( ! in_array( $lang, TD_Lang_URL::LANGS, true ) || ! self::eligible( $post_id ) ) {
			return null;
		}
		$st = self::status( $post_id, $lang );
		return in_array( $st, array( 'fresh', 'locked' ), true ) ? self::all( $post_id )[ $lang ] : null;
	}

	/** 이 요청 화면이 번역된 페이지/글인가 (언어 주소에서만). */
	public static function server_page() {
		if ( null !== self::$served ) {
			return self::$served;
		}
		self::$served = false;
		if ( TD_Lang_URL::is_translated() && is_singular( self::TYPES ) && ! is_front_page() ) {
			self::$served = (bool) self::get( get_queried_object_id(), TD_Lang_URL::current() );
		}
		return self::$served;
	}

	/** 모든 언어 번역이 있는 글인가 (hreflang·사이트맵용). */
	public static function complete( $post_id ) {
		foreach ( TD_Lang_URL::LANGS as $l ) {
			if ( ! in_array( self::status( $post_id, $l ), array( 'fresh', 'locked' ), true ) ) {
				return false;
			}
		}
		return self::eligible( $post_id );
	}

	/* ---------------- translate ---------------- */

	/** 저장하면 15초 뒤 크론으로 번역 (버전·자동 저장 제외). */
	public static function on_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! self::eligible( $post ) || ! TD_SEO_I18n::ai_ready() ) {
			return;
		}
		if ( self::needs( $post_id ) && ! wp_next_scheduled( self::CRON_ONE, array( (int) $post_id ) ) ) {
			wp_schedule_single_event( time() + 15, self::CRON_ONE, array( (int) $post_id ) );
		}
	}

	/** 번역이 필요한 언어 (없거나 낡았고, 고정되지 않은 것). */
	public static function needs( $post_id ) {
		$hash = self::hash( self::source( $post_id ) );
		return array_values( array_filter( TD_Lang_URL::LANGS, function ( $l ) use ( $post_id, $hash ) {
			return in_array( self::status( $post_id, $l, $hash ), array( 'none', 'stale' ), true );
		} ) );
	}

	/** 번역해 저장. $langs 를 주면 그 언어는 최신이어도 다시 번역(고정은 풀림). 번역한 언어 수. */
	public static function translate_post( $post_id, $langs = null ) {
		$post_id = (int) $post_id;
		if ( ! self::eligible( $post_id ) || ! TD_SEO_I18n::ai_ready() ) {
			return 0;
		}
		$src = self::source( $post_id );
		if ( mb_strlen( $src['content'] ) > self::MAX_CHARS ) {
			TD_Audit_Log::record( 'page_translate', 'post', $post_id, 'failure', array( 'error' => 'too long' ) );
			return 0;
		}
		$hash  = self::hash( $src );
		$langs = null === $langs ? self::needs( $post_id ) : array_intersect( (array) $langs, TD_Lang_URL::LANGS );
		$done  = 0;
		foreach ( $langs as $lang ) {
			$t = self::call_ai( $src, $lang, $post_id );
			if ( ! $t ) {
				continue;
			}
			$all          = self::all( $post_id ); // 다시 읽기 (긴 번역 중 관리자가 고쳤을 수 있음)
			$all[ $lang ] = array_merge( $t, array( 'hash' => $hash, 'at' => time(), 'by' => 'ai', 'locked' => 0 ) );
			self::store( $post_id, $all );
			++$done;
		}
		if ( $done ) {
			TD_Audit_Log::record( 'page_translate', 'post', $post_id, 'success', array( 'langs' => $done ) );
		}
		return $done;
	}

	/** 번역 안 된(또는 낡은) 페이지·글 모두 예약. 예약한 글 수. */
	public static function start_bulk() {
		$ids = get_posts( array( 'post_type' => self::TYPES, 'post_status' => 'publish', 'numberposts' => 200, 'fields' => 'ids', 'has_password' => false ) );
		$n   = 0;
		foreach ( $ids as $id ) {
			if ( self::eligible( $id ) && self::needs( $id ) && ! wp_next_scheduled( self::CRON_ONE, array( (int) $id ) ) ) {
				wp_schedule_single_event( time() + 5 + 30 * $n, self::CRON_ONE, array( (int) $id ) );
				++$n;
			}
		}
		return $n;
	}

	private static function call_ai( array $src, $lang, $post_id ) {
		$system = 'You translate a web page of a secondhand marketplace website for Vietnam into ' . TD_Content_I18n::NAMES[ $lang ] . '. '
			. 'The input is a JSON object {"title": …, "content": …}. "content" is WordPress block editor markup. '
			. 'Translate only human-readable text: text between tags, and the alt, title, aria-label and placeholder attribute values. '
			. 'Keep EXACTLY unchanged: every block comment (<!-- wp:… --> and <!-- /wp:… -->, including their JSON), every HTML tag, class, id, URL, shortcode in square brackets, line break and whitespace structure. '
			. 'Keep brand names (TodayDeal, Zalo, Google), numbers, prices, emails and phone numbers. '
			. 'Return ONLY a JSON object {"title": …, "content": …}. No markdown, no explanations.';
		$timeout = function () {
			return 240; // 기본 30초로는 긴 번역이 끊긴다 (크론에서만 실행).
		};
		add_filter( 'wp_ai_client_default_request_timeout', $timeout );
		try {
			$result = wp_ai_client_prompt( wp_json_encode( $src, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) )
				->using_provider( TD_SEO_I18n::ANTHROPIC )
				->using_system_instruction( $system )
				->using_temperature( 0 )
				->using_max_tokens( 16000 )
				->generate_text();
		} catch ( Exception $e ) {
			TD_Audit_Log::record( 'page_translate', 'post', $post_id, 'failure', array( 'lang' => $lang, 'error' => $e->getMessage() ) );
			return null;
		} finally {
			remove_filter( 'wp_ai_client_default_request_timeout', $timeout );
		}
		if ( is_wp_error( $result ) ) {
			TD_Audit_Log::record( 'page_translate', 'post', $post_id, 'failure', array( 'lang' => $lang, 'error' => $result->get_error_message() ) );
			return null;
		}
		$text = trim( (string) preg_replace( '/^```(?:json)?\s*|\s*```$/', '', trim( (string) $result ) ) );
		$data = json_decode( $text, true );
		$err  = '';
		if ( ! is_array( $data ) || '' === trim( (string) ( $data['title'] ?? '' ) ) ) {
			$err = 'invalid JSON';
		} elseif ( self::structure( $src['content'] ) !== self::structure( (string) ( $data['content'] ?? '' ) ) ) {
			$err = 'block structure changed';
		}
		if ( $err ) {
			TD_Audit_Log::record( 'page_translate', 'post', $post_id, 'failure', array( 'lang' => $lang, 'error' => $err ) );
			return null;
		}
		return array(
			'title'   => sanitize_text_field( $data['title'] ),
			'content' => current_user_can( 'unfiltered_html' ) || wp_doing_cron() ? (string) $data['content'] : wp_kses_post( (string) $data['content'] ),
		);
	}

	/** 블록 구조 지문: 블록 주석과 쇼트코드 이름의 순서. 번역 전후가 같아야 한다. */
	public static function structure( $content ) {
		preg_match_all( '#<!--\s*(/?wp:[a-z0-9/-]+)|\[(/?[a-z0-9_-]+)#i', (string) $content, $m );
		return implode( '|', array_map( function ( $a, $b ) {
			return $a . $b;
		}, $m[1], $m[2] ) );
	}

	/* ---------------- display ---------------- */

	/** 제목: 보고 있는 글뿐 아니라 메뉴·목록에 나오는 번역된 페이지 제목도. */
	public static function filter_title( $title, $post_id = 0 ) {
		if ( ! $post_id || ! in_array( get_post_type( $post_id ), self::TYPES, true ) ) {
			return $title;
		}
		$t = self::get( $post_id, TD_Lang_URL::current() );
		return $t ? $t['title'] : $title;
	}

	public static function filter_single_title( $title, $post = null ) {
		return $post instanceof WP_Post ? self::filter_title( $title, $post->ID ) : $title;
	}

	public static function filter_content( $content ) {
		$post = get_post();
		if ( ! $post || ! self::server_page() || (int) $post->ID !== (int) get_queried_object_id() ) {
			return $content;
		}
		$t = self::get( $post->ID, TD_Lang_URL::current() );
		return $t ? (string) $t['content'] : $content;
	}

	/** 번역된 제목·본문 블록은 화면 번역(GTranslate)이 다시 번역하지 않게. */
	public static function mark_block( $html ) {
		if ( ! self::server_page() || '' === trim( (string) $html ) ) {
			return $html;
		}
		if ( preg_match( '#^(\s*<[a-z0-9]+\b[^>]*?\bclass=")#i', $html ) ) {
			return preg_replace( '#^(\s*<[a-z0-9]+\b[^>]*?\bclass=")#i', '$1notranslate ', $html, 1 );
		}
		return preg_replace( '#^(\s*<[a-z0-9]+)#i', '$1 class="notranslate"', $html, 1 );
	}

	public static function seo_title( $title ) {
		if ( ! self::server_page() ) {
			return $title;
		}
		$id = get_queried_object_id();
		$t  = self::get( $id, TD_Lang_URL::current() );
		$o  = get_post_field( 'post_title', $id );
		return $t && '' !== $o ? str_replace( $o, $t['title'], (string) $title ) : $title;
	}

	public static function seo_description( $desc ) {
		if ( ! self::server_page() ) {
			return $desc;
		}
		$t = self::get( get_queried_object_id(), TD_Lang_URL::current() );
		if ( ! $t ) {
			return $desc;
		}
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( (string) preg_replace( '#<!--.*?-->#s', '', $t['content'] ) ) ) ) );
		return '' === $text ? $desc : wp_html_excerpt( $text, 155, '…' );
	}

	/* ---------------- admin box ---------------- */

	const STATUS_LABEL = array(
		'fresh'  => '✅ 최신',
		'locked' => '🔒 고정(직접 수정)',
		'stale'  => '⚠️ 원문이 바뀜 — 다시 번역 대기(그동안 화면 번역)',
		'none'   => '— 번역 없음(화면 번역)',
	);

	public static function add_box( $post_type ) {
		if ( in_array( $post_type, self::TYPES, true ) && current_user_can( 'edit_pages' ) ) {
			add_meta_box( 'todaydeal-page-i18n', 'TodayDeal 번역 (en · vi · ru)', array( __CLASS__, 'render_box' ), $post_type, 'normal', 'low' );
		}
	}

	public static function render_box( $post ) {
		wp_nonce_field( 'td_page_i18n', 'td_page_i18n_nonce' );
		if ( ! self::eligible( $post ) ) {
			echo '<p>공개된 페이지·글만 번역합니다. (장바구니·결제·내 계정 화면은 화면 번역을 씁니다.)</p>';
			return;
		}
		$all  = self::all( $post->ID );
		$hash = self::hash( self::source( $post ) );
		if ( TD_GlotPress::ready() ) {
			echo '<p><b>번역문 보관 장소: GlotPress</b> (페이지·글 프로젝트) — 여기서 고쳐도, GlotPress 에서 고쳐도 같은 번역이 바뀝니다. ';
			foreach ( TD_Lang_URL::LANGS as $l ) {
				printf( '<a class="button button-small" href="%s" target="_blank" rel="noopener">GlotPress %s</a> ', esc_url( add_query_arg( array( 'filters[term]' => 'post-' . (int) $post->ID . ':', 'filters[term_scope]' => 'context' ), TD_GlotPress::url( 'pages', $l ) ) ), esc_html( strtoupper( $l ) ) );
			}
			echo '</p>';
		}
		echo '<p class="description">저장하면 AI가 언어별로 한 번 번역합니다(약 1분). 번역을 직접 고치면 자동으로 <b>고정</b>되어, 원문을 바꿔도 AI가 덮어쓰지 않습니다. ';
		echo '주소: ' . esc_html( implode( ' · ', array_map( function ( $l ) use ( $post ) {
			return TD_Lang_URL::localize_url( get_permalink( $post ), $l );
		}, TD_Lang_URL::LANGS ) ) ) . '</p>';
		foreach ( TD_Lang_URL::LANGS as $l ) {
			$t  = $all[ $l ] ?? array();
			$st = self::status( $post->ID, $l, $hash );
			printf( '<fieldset style="border:1px solid #dcdcde;padding:8px 12px;margin:10px 0"><legend><b>%s</b> — %s</legend>', esc_html( strtoupper( $l ) . ' ' . TD_Content_I18n::NAMES[ $l ] ), esc_html( self::STATUS_LABEL[ $st ] ) );
			printf( '<p><label>제목<br><input type="text" class="widefat" name="td_page_i18n[%1$s][title]" value="%2$s"></label></p>', esc_attr( $l ), esc_attr( $t['title'] ?? '' ) );
			printf( '<p><label>본문 (블록 코드 그대로, 글자만 고치세요)<br><textarea class="widefat code" rows="6" name="td_page_i18n[%1$s][content]">%2$s</textarea></label></p>', esc_attr( $l ), esc_textarea( $t['content'] ?? '' ) );
			printf( '<label><input type="checkbox" name="td_page_i18n[%1$s][locked]" value="1"%2$s> 고정 (자동 번역이 덮어쓰지 않음)</label> &nbsp; ', esc_attr( $l ), checked( ! empty( $t['locked'] ), true, false ) );
			printf( '<label><input type="checkbox" name="td_page_i18n[%1$s][redo]" value="1"> AI로 다시 번역</label>', esc_attr( $l ) );
			echo '</fieldset>';
		}
	}

	public static function save_box( $post_id, $post ) {
		if ( ! isset( $_POST['td_page_i18n_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['td_page_i18n_nonce'] ), 'td_page_i18n' )
			|| wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! current_user_can( 'edit_post', $post_id ) || ! self::eligible( $post ) ) {
			return;
		}
		$in   = isset( $_POST['td_page_i18n'] ) && is_array( $_POST['td_page_i18n'] ) ? wp_unslash( $_POST['td_page_i18n'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$all  = self::all( $post_id );
		$hash = self::hash( self::source( $post ) );
		$redo = false;
		foreach ( TD_Lang_URL::LANGS as $l ) {
			$row = (array) ( $in[ $l ] ?? array() );
			if ( ! empty( $row['redo'] ) ) {
				unset( $all[ $l ] );
				$redo = true;
				continue;
			}
			$title   = sanitize_text_field( (string) ( $row['title'] ?? '' ) );
			$content = (string) ( $row['content'] ?? '' );
			$content = current_user_can( 'unfiltered_html' ) ? $content : wp_kses_post( $content );
			$old     = $all[ $l ] ?? array();
			$edited  = '' !== $title && ( $title !== ( $old['title'] ?? '' ) || str_replace( "\r\n", "\n", $content ) !== str_replace( "\r\n", "\n", (string) ( $old['content'] ?? '' ) ) );
			if ( $edited ) {
				$all[ $l ] = array( 'title' => $title, 'content' => str_replace( "\r\n", "\n", $content ), 'hash' => $hash, 'at' => time(), 'by' => 'admin', 'locked' => 1 );
			} elseif ( $old ) {
				$all[ $l ]['locked'] = empty( $row['locked'] ) ? 0 : 1;
			}
		}
		self::store( $post_id, $all );
		if ( $redo && TD_SEO_I18n::ai_ready() && ! wp_next_scheduled( self::CRON_ONE, array( (int) $post_id ) ) ) {
			wp_schedule_single_event( time() + 15, self::CRON_ONE, array( (int) $post_id ) );
		}
	}
}
