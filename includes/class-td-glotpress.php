<?php
/**
 * GlotPress 연결 (v0.12.0, 다국어 관리 통합)
 *
 * - 관리자가 관리하는 번역(화면 문구 사전, 페이지·글 번역)의 보관 장소를 GlotPress 로 옮긴다.
 *   GlotPress 프로젝트: TodayDeal(todaydeal) → 화면 문구(todaydeal/ui), 페이지·글(todaydeal/pages).
 *   번역 세트: en · vi · ru (slug default). 사이트는 "현재(current)" 상태의 번역만 쓴다.
 * - 화면 문구: 원문(singular) = 한국어 화면 문구(사전 키). 원문 설명(comment)의 [js] 는 스크립트가 그리는
 *   문구(브라우저 사전에도 실림), [auto] 는 AI 가 자동으로 추가한 문구.
 * - 페이지·글: 글마다 원문 2개 (context "post-123:title", "post-123:content"). 원문이 바뀌면 같은 원문 줄의
 *   singular 를 고쳐 쓰고, 번역이 최신인지는 글 메타(_todaydeal_page_i18n 의 hash)로 판단한다.
 *   GlotPress 화면에서 사람이 번역을 고치면 그 언어는 "고정(직접 수정)"이 된다.
 * - 회원이 쓰는 거래글 내용·SEO 번역과 채팅 번역은 대상이 아니다 (글마다 AI 자동 번역, 글 메타에 보관).
 * - GlotPress 가 꺼져 있거나 아직 옮기지 않았으면 ready() 가 false → 예전 보관 장소(사전 파일·옵션·글 메타)를 쓴다.
 */

defined( 'ABSPATH' ) || exit;

class TD_GlotPress {

	const OPT_IDS   = 'todaydeal_gp_ids';      // array( 'root' => id, 'ui' => array( 'project' => id, 'sets' => array( lang => id ) ), 'pages' => … )
	const OPT_CACHE = 'todaydeal_gp_ui_cache'; // array( 'at' => time, 'entries' => … )
	const CACHE_TTL = HOUR_IN_SECONDS;
	const SET_SLUG  = 'default';
	const MAX_BYTES = 60000; // MySQL TEXT 칸(65,535바이트)에 안전하게 들어가는 길이.
	const LOCALES   = array( 'en' => 'en', 'vi' => 'vi', 'ru' => 'ru' ); // 사이트 언어 => GlotPress 로케일 slug
	const PROJECTS  = array(
		'ui'    => array( 'slug' => 'ui', 'name' => '화면 문구 (UI)', 'description' => '메뉴·버튼·안내 같은 화면 문구. 원문은 화면에 보이는 한국어 문구입니다. 숫자는 {0} {1}…, 이름·키워드 같은 자유 문구는 {a} {b}… 로 적습니다.' ),
		'pages' => array( 'slug' => 'pages', 'name' => '페이지·글 (Pages)', 'description' => '공개된 페이지·글의 제목과 본문. 본문은 블록 코드(<!-- wp:… -->, HTML 태그)를 그대로 두고 글자만 번역합니다.' ),
	);

	private static $writing = 0;       // 이 플러그인이 쓰는 중 (사람이 GlotPress 에서 고친 것과 구분)
	private static $pages   = array(); // post_id => lang => array( title, content )

	public static function init() {
		foreach ( array( 'gp_translation_created', 'gp_translation_saved', 'gp_translation_deleted', 'gp_original_created', 'gp_original_saved', 'gp_original_deleted', 'gp_originals_imported', 'gp_translations_imported' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'flush' ), 10, 0 );
		}
		add_action( 'gp_translation_created', array( __CLASS__, 'on_human_edit' ), 20 );
		add_action( 'gp_translation_saved', array( __CLASS__, 'on_human_edit' ), 20 );
		add_action( 'deleted_post', array( __CLASS__, 'page_obsolete' ) );
	}

	/* ---------------- state ---------------- */

	public static function active() {
		return class_exists( 'GP' ) && isset( GP::$project, GP::$original, GP::$translation, GP::$translation_set );
	}

	public static function ids() {
		$ids = get_option( self::OPT_IDS, array() );
		return is_array( $ids ) ? $ids : array();
	}

	/** GlotPress 가 켜져 있고 프로젝트가 준비됐는가 (번역을 GlotPress 에서 읽고 쓴다). */
	public static function ready() {
		$ids = self::ids();
		return self::active() && ! empty( $ids['ui']['project'] ) && ! empty( $ids['pages']['project'] ) && ! empty( $ids['migrated'] );
	}

	private static function table( $name ) {
		global $wpdb;
		$prop = 'gp_' . $name;
		return isset( $wpdb->$prop ) ? $wpdb->$prop : $wpdb->prefix . 'gp_' . $name;
	}

	private static function user_id() {
		$id = get_current_user_id();
		if ( $id ) {
			return $id;
		}
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ) );
		return $admins ? (int) $admins[0] : 1;
	}

	/** GlotPress 주소 (프로젝트 kind, 언어, 찾을 문구). */
	public static function url( $kind = '', $lang = '', $search = '' ) {
		if ( ! function_exists( 'gp_url' ) ) {
			return '';
		}
		$path = '/projects/todaydeal';
		if ( isset( self::PROJECTS[ $kind ] ) ) {
			$path .= '/' . self::PROJECTS[ $kind ]['slug'];
			if ( isset( self::LOCALES[ $lang ] ) ) {
				$path .= '/' . self::LOCALES[ $lang ] . '/' . self::SET_SLUG;
			}
		}
		$url = home_url( gp_url( $path . '/' ) );
		return '' === $search ? $url : add_query_arg( array( 'filters[term]' => rawurlencode( $search ), 'filters[status]' => 'current_or_waiting_or_fuzzy_or_untranslated' ), $url );
	}

	/* ---------------- setup ---------------- */

	/** 프로젝트와 번역 세트를 만든다 (이미 있으면 그대로). ids 를 돌려준다. */
	public static function setup() {
		if ( ! self::active() ) {
			return array();
		}
		$ids  = self::ids();
		$root = GP::$project->by_path( 'todaydeal' );
		if ( ! $root ) {
			$root = GP::$project->create_and_select( array( 'name' => 'TodayDeal', 'slug' => 'todaydeal', 'description' => 'TodayDeal.app 번역 (원문: 한국어 → en · vi · ru)', 'active' => 1 ) );
		}
		if ( ! $root ) {
			return array();
		}
		$ids['root'] = (int) $root->id;
		foreach ( self::PROJECTS as $kind => $def ) {
			$p = GP::$project->by_path( 'todaydeal/' . $def['slug'] );
			if ( ! $p ) {
				$p = GP::$project->create_and_select( array( 'name' => $def['name'], 'slug' => $def['slug'], 'description' => $def['description'], 'parent_project_id' => (int) $root->id, 'active' => 1 ) );
			}
			if ( ! $p ) {
				return array();
			}
			$ids[ $kind ] = array( 'project' => (int) $p->id, 'sets' => array() );
			foreach ( self::LOCALES as $lang => $locale ) {
				$set = GP::$translation_set->by_project_id_slug_and_locale( (int) $p->id, self::SET_SLUG, $locale );
				if ( ! $set ) {
					$gl  = GP_Locales::by_slug( $locale );
					$set = GP::$translation_set->create_and_select( array( 'name' => $gl ? $gl->english_name : strtoupper( $lang ), 'slug' => self::SET_SLUG, 'project_id' => (int) $p->id, 'locale' => $locale ) );
				}
				if ( $set ) {
					$ids[ $kind ]['sets'][ $lang ] = (int) $set->id;
				}
			}
		}
		update_option( self::OPT_IDS, $ids, true );
		return $ids;
	}

	public static function mark_migrated() {
		$ids             = self::ids();
		$ids['migrated'] = time();
		update_option( self::OPT_IDS, $ids, true );
		self::flush();
	}

	/**
	 * 예전 보관 장소(사전 파일 + 옵션, 글 메타)의 번역을 GlotPress 로 옮긴다. 여러 번 돌려도 안전하다.
	 * 예전 사전 파일·옵션은 지우지 않는다 (GlotPress 를 끄면 다시 쓰인다).
	 *
	 * @return array|WP_Error array( 'ui' => 옮긴 문구 수, 'ui_failed' => 실패, 'pages' => 옮긴 글 수 )
	 */
	public static function migrate() {
		if ( ! self::active() ) {
			return new WP_Error( 'td_gp_inactive', 'GlotPress 플러그인이 켜져 있지 않습니다.' );
		}
		// 1) 예전 사전을 먼저 읽는다 (ready() 가 되기 전의 entries() = 사전 파일 + 옵션).
		$ids = self::ids();
		unset( $ids['migrated'] );
		update_option( self::OPT_IDS, $ids, true );
		TD_UI_I18n::reset_cache();
		$old       = TD_UI_I18n::entries();
		$overrides = TD_UI_I18n::overrides();
		if ( ! self::setup() ) {
			return new WP_Error( 'td_gp_setup', 'GlotPress 프로젝트를 만들지 못했습니다.' );
		}
		$out = array( 'ui' => 0, 'ui_failed' => 0, 'pages' => 0 );
		foreach ( $old as $key => $e ) {
			$row = array( 'js' => empty( $e['js'] ) ? 0 : 1, 'src' => 'auto' === ( $overrides[ $key ]['src'] ?? '' ) ? 'auto' : 'base' );
			foreach ( array_keys( self::LOCALES ) as $lang ) {
				$row[ $lang ] = TD_UI_I18n::value( $key, (array) $e, $lang );
			}
			self::ui_save( (string) $key, $row ) ? ++$out['ui'] : ++$out['ui_failed'];
		}
		// 2) 이제부터 GlotPress 가 보관 장소. 페이지·글 번역문을 글 메타에서 옮긴다.
		self::mark_migrated();
		$posts = get_posts( array( 'post_type' => TD_Page_I18n::TYPES, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => TD_Page_I18n::META ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		foreach ( $posts as $post_id ) {
			if ( TD_Page_I18n::move_to_glotpress( (int) $post_id ) ) {
				++$out['pages'];
			}
		}
		self::flush();
		return $out;
	}

	/* ---------------- originals & translations ---------------- */

	/** 살아 있는 원문 한 줄 (context 가 있으면 context 로, 없으면 원문 글자 그대로). */
	public static function original( $kind, $singular, $context = null ) {
		global $wpdb;
		$pid = (int) ( self::ids()[ $kind ]['project'] ?? 0 );
		if ( ! $pid ) {
			return null;
		}
		$t = self::table( 'originals' );
		if ( null !== $context ) {
			return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE project_id = %d AND status = '+active' AND context = %s ORDER BY id DESC LIMIT 1", $pid, $context ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE project_id = %d AND status = '+active' AND singular = %s", $pid, $singular ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $row ) {
			if ( (string) $row->singular === (string) $singular && null === $row->context ) { // 대소문자·악센트까지 같은 줄만
				return $row;
			}
		}
		return null;
	}

	/** 원문을 만들거나 고친다. 원문 id (실패하면 0). $fields: comment, references. */
	public static function put_original( $kind, $singular, $context = null, array $fields = array() ) {
		$pid = (int) ( self::ids()[ $kind ]['project'] ?? 0 );
		if ( ! $pid || ! self::active() || '' === (string) $singular || strlen( (string) $singular ) > self::MAX_BYTES ) {
			return 0;
		}
		$fields = array_intersect_key( $fields, array( 'comment' => 1, 'references' => 1 ) );
		$row    = self::original( $kind, $singular, $context );
		++self::$writing;
		if ( $row ) {
			$change = array();
			foreach ( array_merge( array( 'singular' => (string) $singular ), $fields ) as $k => $v ) {
				if ( (string) $row->$k !== (string) $v ) {
					$change[ $k ] = $v;
				}
			}
			if ( $change ) {
				$o = new GP_Original( (array) $row );
				$o->save( $change );
			}
			$id = (int) $row->id;
		} else {
			$o  = GP::$original->create( array_merge( array( 'project_id' => $pid, 'singular' => (string) $singular, 'context' => $context, 'status' => '+active', 'priority' => 0 ), $fields ) );
			$id = $o ? (int) $o->id : 0;
		}
		--self::$writing;
		return $id;
	}

	/** 번역을 "현재" 상태로 넣는다 (같은 번역이 이미 현재면 그대로). */
	public static function put_translation( $kind, $original_id, $lang, $text ) {
		global $wpdb;
		$sid  = (int) ( self::ids()[ $kind ]['sets'][ $lang ] ?? 0 );
		$text = (string) $text;
		if ( ! $sid || ! $original_id || ! self::active() || '' === $text || strlen( $text ) > self::MAX_BYTES ) {
			return false;
		}
		$t   = self::table( 'translations' );
		$cur = $wpdb->get_var( $wpdb->prepare( "SELECT translation_0 FROM {$t} WHERE original_id = %d AND translation_set_id = %d AND status = 'current' ORDER BY id DESC LIMIT 1", $original_id, $sid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( null !== $cur && (string) $cur === $text ) {
			return true;
		}
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'old' WHERE original_id = %d AND translation_set_id = %d AND status IN ('current','waiting','fuzzy','changesrequested')", $original_id, $sid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$uid = self::user_id();
		++self::$writing;
		$ok = GP::$translation->create( array(
			'original_id'           => (int) $original_id,
			'translation_set_id'    => $sid,
			'translation_0'         => $text,
			'user_id'               => $uid,
			'user_id_last_modified' => $uid,
			'status'                => 'current',
			'date_modified'         => gmdate( 'Y-m-d H:i:s' ),
		) );
		--self::$writing;
		return (bool) $ok;
	}

	/** 한 프로젝트의 살아 있는 원문과 현재 번역: 원문 id => array( singular, context, comment, lang => 번역 ). */
	public static function rows( $kind, $context_like = '' ) {
		global $wpdb;
		$ids = self::ids()[ $kind ] ?? array();
		if ( empty( $ids['project'] ) || empty( $ids['sets'] ) ) {
			return array();
		}
		$by_set = array_flip( array_map( 'intval', $ids['sets'] ) );
		$o      = self::table( 'originals' );
		$t      = self::table( 'translations' );
		$in     = implode( ',', array_map( 'intval', $ids['sets'] ) );
		$sql    = "SELECT o.id, o.singular, o.context, o.comment, t.translation_set_id, t.translation_0 FROM {$o} o LEFT JOIN {$t} t ON t.original_id = o.id AND t.status = 'current' AND t.translation_set_id IN ({$in}) WHERE o.project_id = %d AND o.status = '+active'";
		$args   = array( (int) $ids['project'] );
		if ( '' !== $context_like ) {
			$sql   .= ' AND o.context LIKE %s';
			$args[] = $context_like;
		}
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY o.id ASC, t.id ASC', $args ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$id = (int) $r->id;
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array( 'singular' => (string) $r->singular, 'context' => $r->context, 'comment' => (string) $r->comment );
			}
			if ( null !== $r->translation_set_id && isset( $by_set[ (int) $r->translation_set_id ] ) ) {
				$out[ $id ][ $by_set[ (int) $r->translation_set_id ] ] = (string) $r->translation_0;
			}
		}
		return $out;
	}

	public static function flush() {
		self::$pages = array();
		if ( false !== get_option( self::OPT_CACHE, false ) ) {
			delete_option( self::OPT_CACHE );
		}
		if ( class_exists( 'TD_UI_I18n' ) ) {
			TD_UI_I18n::reset_cache();
		}
	}

	/* ---------------- UI dictionary ---------------- */

	/** 화면 문구 사전: 원문 => array( en, vi, ru, js?, src? ). */
	public static function ui_entries() {
		$c = get_option( self::OPT_CACHE, array() );
		if ( is_array( $c ) && isset( $c['entries'], $c['at'] ) && time() - (int) $c['at'] < self::CACHE_TTL ) {
			return $c['entries'];
		}
		$entries = array();
		foreach ( self::rows( 'ui' ) as $r ) {
			$e = array();
			foreach ( array_keys( self::LOCALES ) as $lang ) {
				$e[ $lang ] = trim( (string) ( $r[ $lang ] ?? '' ) );
			}
			if ( false !== strpos( $r['comment'], '[js]' ) ) {
				$e['js'] = 1;
			}
			if ( false !== strpos( $r['comment'], '[auto]' ) ) {
				$e['src'] = 'auto';
			}
			$entries[ $r['singular'] ] = $e;
		}
		update_option( self::OPT_CACHE, array( 'at' => time(), 'entries' => $entries ), false );
		return $entries;
	}

	public static function ui_comment( $js, $auto ) {
		return trim( ( $js ? '[js] 스크립트가 그리는 문구 (채팅·알림 창 등 브라우저에서도 번역). ' : '' ) . ( $auto ? '[auto] AI 가 자동으로 추가한 문구 — 검토해 주세요.' : '' ) );
	}

	/** 화면 문구 하나 저장. $row: en/vi/ru(빈 값은 건드리지 않음), js(있을 때만 바꿈), src('auto' 면 AI 추가 표시). */
	public static function ui_save( $key, array $row ) {
		$old  = self::original( 'ui', $key );
		$js   = isset( $row['js'] ) ? ! empty( $row['js'] ) : ( $old && false !== strpos( (string) $old->comment, '[js]' ) );
		$auto = isset( $row['src'] ) ? 'auto' === $row['src'] : ( $old && false !== strpos( (string) $old->comment, '[auto]' ) );
		$id   = self::put_original( 'ui', $key, null, array( 'comment' => self::ui_comment( $js, $auto ) ) );
		if ( ! $id ) {
			return false;
		}
		foreach ( array_keys( self::LOCALES ) as $lang ) {
			$v = trim( (string) ( $row[ $lang ] ?? '' ) );
			if ( '' !== $v ) {
				self::put_translation( 'ui', $id, $lang, $v );
			}
		}
		self::flush();
		return true;
	}

	/* ---------------- pages & posts ---------------- */

	private static function page_context( $post_id, $field ) {
		return 'post-' . (int) $post_id . ':' . $field;
	}

	/** 글 하나의 번역: lang => array( title, content ) (제목과 본문이 다 있는 언어만). */
	public static function page_get( $post_id ) {
		$post_id = (int) $post_id;
		if ( isset( self::$pages[ $post_id ] ) ) {
			return self::$pages[ $post_id ];
		}
		$by = array();
		foreach ( self::rows( 'pages', 'post-' . $post_id . ':%' ) as $r ) {
			$field = substr( (string) $r['context'], strlen( 'post-' . $post_id . ':' ) );
			foreach ( array_keys( self::LOCALES ) as $lang ) {
				if ( isset( $r[ $lang ] ) && in_array( $field, array( 'title', 'content' ), true ) ) {
					$by[ $lang ][ $field ] = $r[ $lang ];
				}
			}
		}
		$src_has_content = '' !== trim( (string) get_post_field( 'post_content', $post_id ) );
		$out             = array();
		foreach ( $by as $lang => $t ) {
			if ( isset( $t['title'] ) && ( isset( $t['content'] ) || ! $src_has_content ) ) {
				$out[ $lang ] = array( 'title' => $t['title'], 'content' => (string) ( $t['content'] ?? '' ) );
			}
		}
		self::$pages[ $post_id ] = $out;
		return $out;
	}

	/** 글의 원문 2줄을 맞추고 한 언어의 번역을 넣는다. 못 넣으면(너무 긴 글 등) false → 호출한 쪽이 글 메타에 보관. */
	public static function page_put( $post_id, array $src, $lang, $title, $content ) {
		$post_id = (int) $post_id;
		$meta    = array(
			'comment'    => sprintf( '%s — %s', get_post_type( $post_id ) === 'page' ? '페이지' : '글', (string) $src['title'] ),
			'references' => (string) get_permalink( $post_id ),
		);
		if ( strlen( (string) $src['content'] ) > self::MAX_BYTES || strlen( (string) $content ) > self::MAX_BYTES ) {
			return false;
		}
		$tid = self::put_original( 'pages', $src['title'], self::page_context( $post_id, 'title' ), $meta );
		$ok  = $tid && self::put_translation( 'pages', $tid, $lang, $title );
		if ( $ok && '' !== trim( (string) $src['content'] ) ) {
			$meta['comment'] .= ' (본문: 블록 코드와 HTML 태그는 그대로 두고 글자만 번역)';
			$cid              = self::put_original( 'pages', $src['content'], self::page_context( $post_id, 'content' ), $meta );
			$ok               = $cid && self::put_translation( 'pages', $cid, $lang, $content );
		}
		unset( self::$pages[ $post_id ] );
		return (bool) $ok;
	}

	/** 글이 지워지면 그 글의 원문을 GlotPress 에서 내린다(obsolete). */
	public static function page_obsolete( $post_id ) {
		global $wpdb;
		$pid = (int) ( self::ids()['pages']['project'] ?? 0 );
		if ( ! $pid ) {
			return;
		}
		$t = self::table( 'originals' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = '-obsolete' WHERE project_id = %d AND context LIKE %s", $pid, 'post-' . (int) $post_id . ':%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		unset( self::$pages[ (int) $post_id ] );
	}

	/** GlotPress 화면에서 사람이 페이지·글 번역을 고쳤다 → 그 언어를 고정(직접 수정)으로 표시. */
	public static function on_human_edit( $translation ) {
		global $wpdb;
		if ( self::$writing || ! is_object( $translation ) || 'current' !== ( $translation->status ?? '' ) || ! class_exists( 'TD_Page_I18n' ) ) {
			return;
		}
		$ids  = self::ids()['pages'] ?? array();
		$lang = array_search( (int) $translation->translation_set_id, array_map( 'intval', (array) ( $ids['sets'] ?? array() ) ), true );
		if ( false === $lang ) {
			return;
		}
		$t       = self::table( 'originals' );
		$context = $wpdb->get_var( $wpdb->prepare( "SELECT context FROM {$t} WHERE id = %d AND project_id = %d", (int) $translation->original_id, (int) $ids['project'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $context && preg_match( '/^post-(\d+):/', (string) $context, $m ) ) {
			unset( self::$pages[ (int) $m[1] ] );
			TD_Page_I18n::mark_manual( (int) $m[1], $lang );
		}
	}
}
