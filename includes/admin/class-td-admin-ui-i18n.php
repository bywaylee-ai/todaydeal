<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * TodayDeal → 화면 번역 화면 (v0.6.0, 3·4단계 관리).
 *
 * - 화면 문구 사전: 기본 사전(languages/ui-i18n.json) + 관리자 수정·AI 자동 추가분 검색·수정·되돌리기.
 * - 번역 대기 문구: 언어별 주소에서 사전에 없던 한국어 문구. AI 가 크론으로 채우며 "지금 채우기"로 바로 돌릴 수 있다.
 * - 페이지·글 번역 현황과 일괄 번역 시작 (각 글 편집 화면의 "TodayDeal 번역" 상자에서 고칠 수 있다).
 * - v0.12.0: 사전과 페이지·글 번역문은 GlotPress(todaydeal/ui, todaydeal/pages)에 보관한다. 이 화면은 현황과
 *   새 문구 추가·빠른 수정(→ GlotPress 에 저장), 번역 대기 문구를 맡고, 검토·기록·내보내기는 GlotPress 에서 한다.
 * 권한: manage_options (관리자).
 */
class TD_Admin_UI_I18n {
	const SLUG = 'todaydeal-ui-i18n';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'gp_redirect' ) );
		foreach ( array( 'save', 'reset', 'fill', 'clear', 'pages', 'migrate' ) as $a ) {
			add_action( 'admin_post_td_ui_i18n_' . $a, array( __CLASS__, 'action_' . $a ) );
		}
	}

	public static function gp_redirect() {
		$map = array( 'td-gp-all' => '', 'td-gp-ui' => 'ui', 'td-gp-pages' => 'pages' );
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( isset( $map[ $page ] ) && current_user_can( 'manage_options' ) && class_exists( 'TD_GlotPress' ) ) {
			wp_redirect( $map[ $page ] ? TD_GlotPress::url( $map[ $page ] ) : TD_GlotPress::url() );
			exit;
		}
	}

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=' . TD_Post_Type::POST_TYPE, '화면 번역', '화면 번역', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
		// GlotPress 는 관리자 메뉴를 만들지 않는다(번역 화면이 사이트 앞쪽 /glotpress/ 에 있음) → 바로가기 메뉴를 단다.
		if ( TD_GlotPress::ready() ) {
			// 외부 URL 을 메뉴 슬러그로 쓰면 코어가 file_exists() 를 호출해 open_basedir 경고가 난다 → 내부 슬러그 + admin_init 리디렉션.
			$top = 'td-gp-all';
			add_menu_page( 'GlotPress 번역', 'GlotPress 번역', 'manage_options', $top, '__return_null', 'dashicons-translation', 58 );
			add_submenu_page( $top, '전체 프로젝트', '전체 프로젝트', 'manage_options', $top, '__return_null' );
			add_submenu_page( $top, '화면 문구', '화면 문구', 'manage_options', 'td-gp-ui', '__return_null' );
			add_submenu_page( $top, '페이지·글', '페이지·글', 'manage_options', 'td-gp-pages', '__return_null' );
			add_submenu_page( $top, '화면 번역 현황', '화면 번역 현황', 'manage_options', self::url() );
		}
	}

	private static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'post_type' => TD_Post_Type::POST_TYPE, 'page' => self::SLUG ), $args ), admin_url( 'edit.php' ) );
	}

	private static function back( $msg, array $args = array() ) {
		wp_safe_redirect( self::url( array_merge( array( 'td_msg' => $msg ), $args ) ) );
		exit;
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '권한이 없습니다.', 403 );
		}
		check_admin_referer( 'td_ui_i18n_' . $action );
	}

	/** 문구 하나 저장 (빈 칸은 기본 사전 값 사용). 관리자가 고친 값은 src=admin. */
	public static function action_save() {
		self::guard( 'save' );
		$key = TD_UI_I18n::norm( wp_unslash( $_POST['key'] ?? '' ) );
		if ( '' === $key ) {
			self::back( 'nokey' );
		}
		$row = array( 'src' => 'admin' );
		foreach ( TD_UI_I18n::langs() as $l ) {
			$row[ $l ] = sanitize_text_field( wp_unslash( $_POST[ $l ] ?? '' ) );
		}
		if ( isset( $_POST['js'] ) ) {
			$row['js'] = empty( $_POST['js'] ) ? 0 : 1;
		}
		TD_UI_I18n::save_override( $key, $row );
		$missing = TD_UI_I18n::missing();
		if ( isset( $missing[ $key ] ) ) {
			unset( $missing[ $key ] );
			update_option( TD_UI_I18n::OPT_MISSING, $missing, false );
		}
		TD_Audit_Log::record( 'ui_dictionary_edit', 'system', 0, 'success', array( 'key' => $key ) );
		self::back( 'saved', array( 'q' => $key ) );
	}

	/** 관리자 수정·자동 추가분을 지워 기본 사전 값으로 되돌린다. */
	public static function action_reset() {
		self::guard( 'reset' );
		$key = TD_UI_I18n::norm( wp_unslash( $_POST['key'] ?? '' ) );
		TD_UI_I18n::delete_override( $key );
		TD_Audit_Log::record( 'ui_dictionary_edit', 'system', 0, 'success', array( 'key' => $key, 'reset' => 1 ) );
		self::back( 'reset', array( 'q' => $key ) );
	}

	/** 번역 대기 문구를 지금 AI 로 채운다 (한 번에 최대 FILL_BATCH 개). */
	public static function action_fill() {
		self::guard( 'fill' );
		if ( ! TD_SEO_I18n::ai_ready() ) {
			self::back( 'noai' );
		}
		$n = TD_UI_I18n::fill();
		self::back( 'filled', array( 'n' => (int) $n ) );
	}

	public static function action_clear() {
		self::guard( 'clear' );
		delete_option( TD_UI_I18n::OPT_MISSING );
		self::back( 'cleared' );
	}

	/** 번역이 없거나 원문이 바뀐 페이지·글을 30초 간격으로 크론 번역. */
	public static function action_pages() {
		self::guard( 'pages' );
		if ( ! TD_SEO_I18n::ai_ready() ) {
			self::back( 'noai' );
		}
		self::back( 'pages', array( 'n' => (int) TD_Page_I18n::start_bulk() ) );
	}

	/** 예전 보관 장소의 번역을 GlotPress 로 옮긴다 (다시 눌러도 안전). */
	public static function action_migrate() {
		self::guard( 'migrate' );
		$res = TD_GlotPress::migrate();
		if ( is_wp_error( $res ) ) {
			self::back( 'nogp' );
		}
		TD_Audit_Log::record( 'glotpress_migrate', 'system', 0, 'success', $res );
		self::back( 'migrated', array( 'n' => (int) $res['ui'] ) );
	}

	private static function button( $action, $label, $extra = '', $class = 'button' ) {
		printf( '<form method="post" action="%s" style="display:inline">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( 'td_ui_i18n_' . $action );
		printf( '<input type="hidden" name="action" value="td_ui_i18n_%s">%s<button class="%s">%s</button></form> ', esc_attr( $action ), $extra, esc_attr( $class ), esc_html( $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $extra is built from escaped parts.
	}

	const MESSAGES = array(
		'saved'   => '저장했습니다. 다음 페이지 요청부터 반영됩니다.',
		'reset'   => '기본 사전 값으로 되돌렸습니다.',
		'filled'  => '번역 대기 문구 %d개를 AI로 채웠습니다.',
		'cleared' => '번역 대기 목록을 비웠습니다.',
		'pages'   => '페이지·글 %d개의 번역을 예약했습니다 (30초 간격으로 진행).',
		'noai'    => 'AI 번역을 쓸 수 없습니다. AI Provider for Anthropic 플러그인과 API 키를 확인하세요.',
		'nokey'   => '문구(한국어 원문)를 입력하세요.',
		'migrated' => '화면 문구 %d개와 페이지·글 번역을 GlotPress 로 옮겼습니다.',
		'nogp'    => 'GlotPress 로 옮기지 못했습니다. GlotPress 플러그인이 켜져 있는지 확인하세요.',
	);

	public static function render() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$msg  = sanitize_key( wp_unslash( $_GET['td_msg'] ?? '' ) );
		$q    = TD_UI_I18n::norm( wp_unslash( $_GET['q'] ?? '' ) );
		$edit = TD_UI_I18n::norm( wp_unslash( $_GET['edit'] ?? '' ) );
		// phpcs:enable
		$entries   = TD_UI_I18n::entries();
		$overrides = TD_UI_I18n::overrides();
		$missing   = TD_UI_I18n::missing();
		$langs     = TD_UI_I18n::langs();
		$gp        = TD_GlotPress::ready();

		echo '<div class="wrap"><h1>화면 번역 (언어별 주소의 화면 문구·페이지)</h1>';
		if ( isset( self::MESSAGES[ $msg ] ) ) {
			$type = in_array( $msg, array( 'noai', 'nokey', 'nogp' ), true ) ? 'error' : 'success';
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( sprintf( self::MESSAGES[ $msg ], absint( $_GET['n'] ?? 0 ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		echo '<p>/en/ /vi/ /ru/ 주소에서는 서버가 이 사전으로 메뉴·버튼 같은 화면 문구를 번역해 보냅니다. 한 페이지에 사전에 없는 문구가 하나라도 있거나 거래글 번역이 아직 없으면 그 페이지는 예전처럼 GTranslate 화면 번역을 쓰고, 빠진 문구는 아래 대기 목록에 모여 AI 가 자동으로 채웁니다.</p>';
		$ai = TD_SEO_I18n::ai_ready() ? '사용 가능' : '<b style="color:#b32d2e">사용 불가</b>';
		if ( $gp ) {
			$links = array();
			foreach ( array( 'ui' => '화면 문구', 'pages' => '페이지·글' ) as $kind => $label ) {
				foreach ( $langs as $l ) {
					$links[] = sprintf( '<a class="button" href="%s" target="_blank" rel="noopener">%s %s</a>', esc_url( TD_GlotPress::url( $kind, $l ) ), esc_html( $label ), esc_html( strtoupper( $l ) ) );
				}
			}
			echo '<div class="notice notice-info inline"><p><b>번역 보관 장소: GlotPress</b> — 화면 문구 사전과 페이지·글 번역문은 GlotPress 에서 검색·수정·검토하고, 이전 번역 기록을 보고, PO 파일로 내보내거나 가져올 수 있습니다. 사이트는 "현재(current)" 상태의 번역만 씁니다.</p><p>' . implode( ' ', $links ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
			printf( '<p><b>사전</b> %d개 (GlotPress) · <b>번역 대기</b> %d개 · AI 번역 %s</p>', count( $entries ), count( $missing ), $ai ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		} else {
			printf(
				'<p><b>사전</b> %d개 (기본 %d + 수정·자동 추가 %d) · <b>번역 대기</b> %d개 · AI 번역 %s</p>',
				count( $entries ),
				count( TD_UI_I18n::base_entries() ),
				count( $overrides ),
				count( $missing ),
				$ai // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			);
			if ( TD_GlotPress::active() ) {
				echo '<p>GlotPress 가 켜져 있습니다. 화면 문구 사전과 페이지·글 번역을 GlotPress 로 옮겨 한곳에서 관리할 수 있습니다. ';
				self::button( 'migrate', 'GlotPress 로 옮기기', '', 'button button-primary' );
				echo '</p>';
			}
		}

		// 번역 대기 문구
		echo '<h2>번역 대기 문구</h2>';
		if ( $missing ) {
			echo '<p>';
			self::button( 'fill', '지금 AI로 채우기', '', 'button button-primary' );
			self::button( 'clear', '목록 비우기' );
			echo '</p><table class="widefat striped" style="max-width:1100px"><thead><tr><th>문구 (한국어)</th><th>베트남어 힌트</th><th>처음 본 곳</th><th>시도</th><th></th></tr></thead><tbody>';
			foreach ( array_slice( $missing, 0, 100, true ) as $key => $info ) {
				printf(
					'<tr><td>%s</td><td>%s</td><td>%s</td><td>%d</td><td><a href="%s">직접 입력</a></td></tr>',
					esc_html( $key ),
					esc_html( $info['hint'] ?? '' ),
					empty( $info['url'] ) ? '' : sprintf( '<a href="%1$s" target="_blank" rel="noopener">%1$s</a>', esc_url( $info['url'] ) ),
					(int) ( $info['try'] ?? 0 ),
					esc_url( self::url( array( 'edit' => $key ) ) . '#td-edit' )
				);
			}
			echo '</tbody></table>';
		} else {
			echo '<p>없음 — 지금까지 본 언어별 주소 화면 문구는 모두 사전에 있습니다.</p>';
		}

		// 사전 검색·수정
		echo '<h2 id="td-edit">화면 문구 사전</h2>';
		printf(
			'<form method="get" action="%s"><input type="hidden" name="post_type" value="%s"><input type="hidden" name="page" value="%s"><input type="search" name="q" value="%s" placeholder="한국어 또는 번역으로 찾기" style="width:320px"> <button class="button">찾기</button></form>',
			esc_url( admin_url( 'edit.php' ) ),
			esc_attr( TD_Post_Type::POST_TYPE ),
			esc_attr( self::SLUG ),
			esc_attr( $q )
		);

		$row  = $entries[ $edit ] ?? array();
		$base = TD_UI_I18n::base_entries();
		echo '<div style="background:#fff;border:1px solid #dcdcde;padding:10px 14px;margin:12px 0;max-width:1100px">';
		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( 'td_ui_i18n_save' );
		echo '<input type="hidden" name="action" value="td_ui_i18n_save">';
		printf( '<p><label><b>문구 (한국어 원문 그대로)</b><br><input type="text" class="widefat" name="key" value="%s"></label></p>', esc_attr( $edit ) );
		foreach ( $langs as $l ) {
			printf(
				'<p><label>%1$s<br><input type="text" class="widefat" name="%2$s" value="%3$s" placeholder="%4$s"></label></p>',
				esc_html( strtoupper( $l ) . ' ' . TD_UI_I18n::NAMES[ $l ] ),
				esc_attr( $l ),
				esc_attr( $gp ? ( $row[ $l ] ?? '' ) : ( $overrides[ $edit ][ $l ] ?? '' ) ),
				esc_attr( $row ? TD_UI_I18n::value( $edit, $row, $l ) : '' )
			);
		}
		printf( '<p><label><input type="hidden" name="js" value="0"><input type="checkbox" name="js" value="1"%s> 스크립트가 만드는 문구 (채팅·알림 창 등 브라우저에서도 번역)</label></p>', checked( ! empty( $row['js'] ), true, false ) );
		echo '<p class="description">숫자는 {0} {1}…, 이름·키워드 같은 자유 문구는 {a} {b}… 로 적습니다 (예: <code>{0}분 전</code> → <code>{0}m ago</code>). ' . ( $gp ? '저장하면 GlotPress 에 "현재" 번역으로 들어갑니다 (새 문구는 원문도 추가). 빈 칸은 그대로 둡니다.' : '빈 칸은 기본 사전 값(회색 글자)을 씁니다.' ) . '</p>';
		echo '<p><button class="button button-primary">저장</button></p></form></div>';

		if ( '' !== $q ) {
			$hits = array();
			foreach ( $entries as $k => $e ) {
				$hay = $k . ' ' . implode( ' ', array_map( 'strval', array_intersect_key( $e, array_flip( $langs ) ) ) );
				if ( false !== mb_stripos( $hay, $q ) ) {
					$hits[ $k ] = $e;
				}
				if ( count( $hits ) >= 100 ) {
					break;
				}
			}
			printf( '<p>"%s" 검색 결과 %d개</p>', esc_html( $q ), count( $hits ) );
		} elseif ( $gp ) {
			$hits = array_slice( array_filter( $entries, function ( $e ) {
				return 'auto' === ( $e['src'] ?? '' );
			} ), 0, 100, true );
			echo '<p>AI 가 자동으로 추가한 문구입니다 (검토 권장). 다른 문구는 검색하거나 GlotPress 에서 보세요.</p>';
		} else {
			$hits = array_slice( $overrides, 0, 100, true );
			$hits = array_intersect_key( $entries, $hits );
			echo '<p>관리자가 고친 문구와 AI 가 자동으로 추가한 문구입니다. 다른 문구는 검색하세요.</p>';
		}
		if ( $hits ) {
			echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th>문구</th>';
			foreach ( $langs as $l ) {
				echo '<th>' . esc_html( strtoupper( $l ) ) . '</th>';
			}
			echo '<th>출처</th><th></th></tr></thead><tbody>';
			foreach ( $hits as $k => $e ) {
				echo '<tr><td>' . esc_html( $k ) . ( empty( $e['js'] ) ? '' : ' <small>(JS)</small>' ) . '</td>';
				foreach ( $langs as $l ) {
					echo '<td>' . esc_html( TD_UI_I18n::value( $k, $e, $l ) ) . '</td>';
				}
				$src = isset( $overrides[ $k ] ) ? ( 'admin' === ( $overrides[ $k ]['src'] ?? '' ) ? '관리자' : 'AI 자동' ) : '기본';
				if ( $gp ) {
					$src = 'auto' === ( $e['src'] ?? '' ) ? 'AI 자동' : 'GlotPress';
				}
				echo '<td>' . esc_html( $src ) . '</td><td style="white-space:nowrap"><a class="button button-small" href="' . esc_url( self::url( array( 'edit' => $k ) ) . '#td-edit' ) . '">수정</a> ';
				if ( $gp ) {
					foreach ( $langs as $l ) {
						printf( '<a class="button button-small" href="%s" target="_blank" rel="noopener" title="GlotPress 에서 열기">GP %s</a> ', esc_url( TD_GlotPress::url( 'ui', $l, $k ) ), esc_html( strtoupper( $l ) ) );
					}
				} elseif ( isset( $overrides[ $k ] ) ) {
					self::button( 'reset', isset( $base[ $k ] ) ? '되돌리기' : '삭제', '<input type="hidden" name="key" value="' . esc_attr( $k ) . '">', 'button button-small' );
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}

		// 페이지·글 번역 현황
		echo '<h2>페이지·글 번역</h2><p>발행된 페이지와 글은 저장할 때 AI 가 자동으로 번역합니다. 세 언어가 모두 최신이면 언어별 주소가 검색엔진(hreflang·사이트맵)에 올라갑니다. 번역문은 ' . ( $gp ? 'GlotPress(페이지·글 프로젝트) 또는 ' : '' ) . '각 편집 화면의 "TodayDeal 번역" 상자에서 고칠 수 있고, 고친 언어는 고정됩니다. 상점·장바구니·결제·내 계정·거래글 등록 화면은 대상이 아닙니다.</p><p>';
		self::button( 'pages', '번역 안 된 페이지·글 모두 번역' );
		echo '</p>';
		$posts = get_posts( array( 'post_type' => TD_Page_I18n::TYPES, 'post_status' => 'publish', 'numberposts' => 100, 'has_password' => false, 'orderby' => 'type title', 'order' => 'ASC' ) );
		echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th>제목</th><th>종류</th>';
		foreach ( TD_Lang_URL::LANGS as $l ) {
			echo '<th>' . esc_html( strtoupper( $l ) ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$icon = array( 'fresh' => '✅', 'locked' => '🔒', 'stale' => '⚠️', 'none' => '—' );
		foreach ( $posts as $p ) {
			$ok = TD_Page_I18n::eligible( $p );
			printf( '<tr><td><a href="%s">%s</a></td><td>%s</td>', esc_url( (string) get_edit_post_link( $p->ID ) ), esc_html( get_the_title( $p ) ?: '(제목 없음)' ), esc_html( 'page' === $p->post_type ? '페이지' : '글' ) );
			foreach ( TD_Lang_URL::LANGS as $l ) {
				$st = $ok ? TD_Page_I18n::status( $p->ID, $l ) : '';
				echo '<td>' . ( $ok ? esc_html( $icon[ $st ] ) . ' ' . sprintf( '<a href="%s" target="_blank" rel="noopener">보기</a>', esc_url( TD_Lang_URL::localize_url( (string) get_permalink( $p ), $l ) ) ) : '<span style="color:#888">대상 아님</span>' ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table><p class="description">✅ 최신 · 🔒 직접 고친 번역(고정) · ⚠️ 원문이 바뀌어 다시 번역 대기 · — 번역 없음 (그동안은 GTranslate 화면 번역)</p>';

		echo '</div>';
	}
}
