<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 운영자 신고 목록 (TodayDeal → 신고, T-04 v0.17.0).
 *
 * 처리 전 / 처리 완료 / 기각 탭으로 나눠 보고, 신고마다 메모를 남기며 상태를 바꾼다.
 * 거래글 신고는 「글 숨기고 처리 완료」로 글을 바로 숨길 수 있다(주인은 마이 화면에서 다시 열 수 있음에 주의).
 */
class TD_Admin_Reports {

	const CAP      = 'todaydeal_resolve_disputes';
	const ACTION   = 'td_report_admin_action';
	const PAGE     = 'todaydeal-reports';
	const PER_PAGE = 30;

	const STATUS_LABELS = array(
		'open'      => '처리 전',
		'resolved'  => '처리 완료',
		'dismissed' => '기각',
	);
	const TYPE_LABELS = array(
		'listing' => '거래글',
		'user'    => '사용자',
		'room'    => '대화',
	);

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_action' ) );
	}

	private static function can() {
		return current_user_can( self::CAP ) || current_user_can( 'manage_options' );
	}

	public static function page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'post_type' => TD_Post_Type::POST_TYPE, 'page' => self::PAGE ), $args ), admin_url( 'edit.php' ) );
	}

	public static function register_menu() {
		$open  = self::can() ? TD_Reports::open_count() : 0;
		$label = '신고' . ( $open ? ' <span class="awaiting-mod">' . (int) $open . '</span>' : '' );
		add_submenu_page(
			'edit.php?post_type=' . TD_Post_Type::POST_TYPE,
			'TodayDeal 신고',
			$label,
			current_user_can( self::CAP ) ? self::CAP : 'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/* ---------------- data ---------------- */

	private static function counts() {
		global $wpdb;
		$table = TD_DB::reports();
		$out   = array( 'open' => 0, 'resolved' => 0, 'dismissed' => 0 );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from TD_DB.
		foreach ( (array) $wpdb->get_results( "SELECT status, COUNT(*) AS c FROM {$table} GROUP BY status", ARRAY_A ) as $row ) {
			$out[ $row['status'] ] = (int) $row['c'];
		}
		return $out;
	}

	private static function rows( $status, $type, $paged ) {
		global $wpdb;
		$table = TD_DB::reports();
		$where = array( 'status = %s' );
		$args  = array( $status );
		if ( $type ) {
			$where[] = 'target_type = %s';
			$args[]  = $type;
		}
		$args[] = self::PER_PAGE;
		$args[] = ( max( 1, $paged ) - 1 ) * self::PER_PAGE;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name internal, values prepared.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d OFFSET %d', $args ), ARRAY_A );
	}

	/** 같은 회원이 받은 신고 수(전체 기간, 기각 제외) — 반복 신고 대상을 알아보는 용도. */
	private static function against_count( $user_id ) {
		global $wpdb;
		static $cache = array();
		$user_id = (int) $user_id;
		if ( ! isset( $cache[ $user_id ] ) ) {
			$table = TD_DB::reports();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from TD_DB.
			$cache[ $user_id ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE target_user_id = %d AND status <> 'dismissed'", $user_id ) );
		}
		return $cache[ $user_id ];
	}

	private static function user_link( $user_id ) {
		$user = $user_id ? get_userdata( $user_id ) : null;
		if ( ! $user ) {
			return '<em>탈퇴한 사용자</em> (#' . (int) $user_id . ')';
		}
		return sprintf( '<a href="%s">%s</a> <span class="description">#%d</span>', esc_url( get_edit_user_link( $user_id ) ), esc_html( $user->display_name ), (int) $user_id );
	}

	private static function local_time( $gmt ) {
		return $gmt ? esc_html( get_date_from_gmt( $gmt, 'Y-m-d H:i' ) ) : '';
	}

	/* ---------------- screen ---------------- */

	private static function target_cell( array $r, array $snap ) {
		$id = (int) $r['target_id'];
		if ( 'listing' === $r['target_type'] ) {
			$post  = get_post( $id );
			$title = $post ? $post->post_title : ( $snap['title'] ?? '' );
			$now   = $post ? (string) get_post_meta( $id, TD_Post_Type::META_STATUS, true ) : '삭제됨';
			$out   = '<strong>' . esc_html( $title ) . '</strong> <span class="description">#' . $id . ' · 지금 상태: ' . esc_html( $now ) . '</span>';
			if ( $post && 'trash' !== $post->post_status ) {
				$out .= '<br><a href="' . esc_url( get_permalink( $id ) ) . '" target="_blank" rel="noopener">글 보기</a> · <a href="' . esc_url( (string) get_edit_post_link( $id, 'url' ) ) . '">관리 화면</a>';
			}
			return $out;
		}
		if ( 'user' === $r['target_type'] ) {
			$out = '회원 프로필';
			if ( get_userdata( $id ) ) {
				$out .= '<br><a href="' . esc_url( TD_Shop::url( $id ) ) . '" target="_blank" rel="noopener">개인샵 보기</a>';
			}
			return $out;
		}
		$listing_id = (int) ( $snap['listing_id'] ?? 0 );
		$out        = '대화 #' . $id . ( ! empty( $snap['title'] ) ? ' · <strong>' . esc_html( $snap['title'] ) . '</strong>' : '' );
		if ( $listing_id && get_post( $listing_id ) ) {
			$out .= '<br><a href="' . esc_url( (string) get_edit_post_link( $listing_id, 'url' ) ) . '#td_deal_process">거래 진행 · 대화 전체 보기</a>';
		}
		return $out;
	}

	/** 신고 시점에 남긴 내용(글 본문 · 최근 대화). 접어 두고 필요할 때 펼친다. */
	private static function snapshot_html( array $r, array $snap ) {
		$body = '';
		if ( ! empty( $snap['messages'] ) ) {
			foreach ( $snap['messages'] as $m ) {
				$from = (int) $m['from'];
				$who  = ! $from ? '안내' : ( $from === (int) $r['reporter_user_id'] ? '신고자' : '상대' );
				$body .= '<li><span class="description">' . self::local_time( $m['at'] ) . ' · ' . esc_html( $who ) . '</span> ' . esc_html( $m['text'] ) . '</li>';
			}
			$body = '<ol class="td-rpa-msgs">' . $body . '</ol>';
		} elseif ( ! empty( $snap['text'] ) ) {
			$body = '<p>' . nl2br( esc_html( $snap['text'] ) ) . '</p>';
		} elseif ( ! empty( $snap['intro'] ) ) {
			$body = '<p>' . nl2br( esc_html( $snap['intro'] ) ) . '</p>';
		}
		return $body ? '<details><summary>신고 시점 내용 보기</summary>' . $body . '</details>' : '';
	}

	private static function action_form( array $r ) {
		$id  = (int) $r['id'];
		$out = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="td-rpa-form">';
		$out .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="report" value="' . $id . '">';
		$out .= wp_nonce_field( self::ACTION . '_' . $id, '_wpnonce', true, false );
		if ( 'open' !== $r['status'] ) {
			$out .= '<p class="description">' . esc_html( self::STATUS_LABELS[ $r['status'] ] ?? $r['status'] ) . ' · ' . self::local_time( $r['handled_at'] ) . ( $r['handled_by'] ? ' · ' . esc_html( (string) ( get_userdata( (int) $r['handled_by'] )->display_name ?? '' ) ) : '' ) . '</p>';
			if ( '' !== (string) $r['admin_note'] ) {
				$out .= '<p>' . nl2br( esc_html( $r['admin_note'] ) ) . '</p>';
			}
			return $out . '<button type="submit" name="do" value="reopen" class="button">처리 전으로 되돌리기</button></form>';
		}
		$out .= '<label class="screen-reader-text" for="td-rpa-note-' . $id . '">처리 메모</label>';
		$out .= '<textarea id="td-rpa-note-' . $id . '" name="note" rows="2" placeholder="처리 메모 (운영자만 봄)"></textarea>';
		$out .= '<span class="td-rpa-btns"><button type="submit" name="do" value="resolve" class="button button-primary">처리 완료</button>';
		if ( 'listing' === $r['target_type'] && get_post( (int) $r['target_id'] ) && 'hidden' !== get_post_meta( (int) $r['target_id'], TD_Post_Type::META_STATUS, true ) ) {
			$out .= '<button type="submit" name="do" value="hide_resolve" class="button" onclick="return confirm(\'이 글을 숨기고 신고를 처리 완료로 바꿀까요?\')">글 숨기고 처리 완료</button>';
		}
		return $out . '<button type="submit" name="do" value="dismiss" class="button">기각</button></span></form>';
	}

	public static function render() {
		if ( ! self::can() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'open';
		$status = isset( self::STATUS_LABELS[ $status ] ) ? $status : 'open';
		$type   = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
		$type   = isset( self::TYPE_LABELS[ $type ] ) ? $type : '';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$done   = isset( $_GET['td_rp'] ) ? sanitize_key( wp_unslash( $_GET['td_rp'] ) ) : '';
		// phpcs:enable
		$counts = self::counts();
		$rows   = self::rows( $status, $type, $paged );
		$msgs   = array(
			'resolve'      => array( 'success', '신고를 처리 완료로 바꿨습니다.' ),
			'hide_resolve' => array( 'success', '글을 숨기고 신고를 처리 완료로 바꿨습니다.' ),
			'dismiss'      => array( 'success', '신고를 기각했습니다.' ),
			'reopen'       => array( 'success', '신고를 처리 전으로 되돌렸습니다.' ),
			'error'        => array( 'error', '신고를 찾을 수 없거나 지금 상태에서는 할 수 없는 조치입니다.' ),
		);

		echo '<div class="wrap td-rpa"><h1>신고</h1>';
		echo '<style>.td-rpa td{vertical-align:top}.td-rpa-form textarea{width:100%;margin-bottom:6px}.td-rpa-btns{display:flex;flex-wrap:wrap;gap:6px}.td-rpa-msgs{margin:8px 0 0 18px;max-height:260px;overflow:auto}.td-rpa-msgs li{margin-bottom:4px}.td-rpa details{margin-top:6px}.td-rpa .col-act{width:24%}.td-rpa .col-when{width:11%}.td-rpa-many{color:#b32d2e;font-weight:600}</style>';
		if ( isset( $msgs[ $done ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $msgs[ $done ][0] ) . ' is-dismissible"><p>' . esc_html( $msgs[ $done ][1] ) . '</p></div>';
		}

		echo '<ul class="subsubsub">';
		$i = 0;
		foreach ( self::STATUS_LABELS as $key => $label ) {
			printf( '<li><a href="%s"%s>%s <span class="count">(%d)</span></a>%s</li>', esc_url( self::page_url( array( 'status' => $key, 'type' => $type ?: false ) ) ), $key === $status ? ' class="current" aria-current="page"' : '', esc_html( $label ), (int) $counts[ $key ], ++$i < count( self::STATUS_LABELS ) ? ' |' : '' );
		}
		echo '</ul>';

		echo '<form method="get" class="tablenav top" style="clear:both"><input type="hidden" name="post_type" value="' . esc_attr( TD_Post_Type::POST_TYPE ) . '"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><input type="hidden" name="status" value="' . esc_attr( $status ) . '">';
		echo '<label class="screen-reader-text" for="td-rpa-type">대상 유형</label><select name="type" id="td-rpa-type"><option value="">모든 대상</option>';
		foreach ( self::TYPE_LABELS as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $type, $key, false ), esc_html( $label ) );
		}
		echo '</select> <button type="submit" class="button">걸러 보기</button></form>';

		echo '<table class="widefat striped"><thead><tr><th class="col-when">접수</th><th>대상</th><th>신고받은 회원</th><th>사유</th><th>신고자</th><th class="col-act">처리</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="6">' . esc_html( 'open' === $status ? '처리할 신고가 없습니다.' : '해당하는 신고가 없습니다.' ) . '</td></tr>';
		}
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- cell helpers escape their own output.
		foreach ( $rows as $r ) {
			$snap    = json_decode( (string) $r['snapshot'], true );
			$snap    = is_array( $snap ) ? $snap : array();
			$against = self::against_count( (int) $r['target_user_id'] );
			$reason  = TD_Reports::REASONS[ $r['reason'] ][0] ?? $r['reason'];
			echo '<tr>';
			echo '<td>#' . (int) $r['id'] . '<br>' . self::local_time( $r['created_at'] ) . '</td>';
			echo '<td><span class="description">' . esc_html( self::TYPE_LABELS[ $r['target_type'] ] ?? $r['target_type'] ) . '</span><br>' . self::target_cell( $r, $snap ) . self::snapshot_html( $r, $snap ) . '</td>';
			echo '<td>' . self::user_link( (int) $r['target_user_id'] ) . '<br><span class="' . ( $against >= 3 ? 'td-rpa-many' : 'description' ) . '">받은 신고 ' . (int) $against . '건</span></td>';
			echo '<td><strong>' . esc_html( $reason ) . '</strong>' . ( '' !== (string) $r['detail'] ? '<br>' . nl2br( esc_html( $r['detail'] ) ) : '' ) . '</td>';
			echo '<td>' . self::user_link( (int) $r['reporter_user_id'] ) . '</td>';
			echo '<td>' . self::action_form( $r ) . '</td>';
			echo '</tr>';
		}
		// phpcs:enable
		echo '</tbody></table>';

		$total = (int) $counts[ $status ];
		if ( ! $type && $total > self::PER_PAGE ) {
			echo '<div class="tablenav bottom"><div class="tablenav-pages">' . wp_kses_post( (string) paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => (int) ceil( $total / self::PER_PAGE ) ) ) ) . '</div></div>';
		}
		echo '</div>';
	}

	/* ---------------- action ---------------- */

	public static function handle_action() {
		global $wpdb;
		$id = isset( $_POST['report'] ) ? absint( $_POST['report'] ) : 0;
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( ! self::can() ) {
			wp_die( '권한이 없습니다.', 403 );
		}
		check_admin_referer( self::ACTION . '_' . $id );
		$note  = isset( $_POST['note'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['note'] ) ), 0, 1000 ) : '';
		$table = TD_DB::reports();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from TD_DB.
		$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		$to   = array( 'resolve' => 'resolved', 'hide_resolve' => 'resolved', 'dismiss' => 'dismissed', 'reopen' => 'open' )[ $do ] ?? '';
		$ok   = $row && $to && ( 'reopen' === $do ? 'open' !== $row['status'] : 'open' === $row['status'] );
		if ( $ok && 'hide_resolve' === $do ) {
			$ok = 'listing' === $row['target_type'] && get_post( (int) $row['target_id'] );
			if ( $ok ) {
				TD_Listings::apply_status( (int) $row['target_id'], 'hidden', 'admin', get_current_user_id() );
			}
		}
		if ( $ok ) {
			$data = 'reopen' === $do
				? array( 'status' => 'open', 'handled_by' => null, 'handled_at' => null )
				: array( 'status' => $to, 'admin_note' => $note, 'handled_by' => get_current_user_id(), 'handled_at' => current_time( 'mysql', true ) );
			$wpdb->update( $table, $data, array( 'id' => $id ) );
			TD_Audit_Log::record( 'report_' . $do, 'report', $id, 'success', array( 'target_type' => $row['target_type'], 'target_id' => (int) $row['target_id'] ) );
		}
		$back = self::page_url( array( 'status' => $row ? $row['status'] : 'open', 'td_rp' => $ok ? $do : 'error' ) );
		wp_safe_redirect( $back );
		exit;
	}
}
