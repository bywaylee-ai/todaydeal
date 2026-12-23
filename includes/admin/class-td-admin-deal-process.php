<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 관리자 화면 "거래 프로세스" (v0.3.7).
 *
 * - 거래글 목록: "거래 진행" 열 (대화 수, 상태별 개수)
 * - 거래글 편집: "거래 프로세스 (대화·약속)" 메타박스 — 대화방별 단계, 약속 시간·장소, 전체 대화 내용,
 *   운영 조치(강제 완료·강제 취소, 사유 입력). 조치는 대화창에 운영자 안내 메시지로 남고 감사 로그에 기록된다.
 * - 권한: edit_others_todaydeal_deals (관리자, TodayDeal Staff, 편집자).
 */
class TD_Admin_Deal_Process {
	const CAP    = 'edit_others_todaydeal_deals';
	const ACTION = 'td_deal_admin_action';

	public static function init() {
		$pt = TD_Post_Type::POST_TYPE;
		add_filter( "manage_{$pt}_posts_columns", array( __CLASS__, 'add_column' ) );
		add_action( "manage_{$pt}_posts_custom_column", array( __CLASS__, 'render_column' ), 10, 2 );
		add_action( 'add_meta_boxes_' . $pt, array( __CLASS__, 'add_meta_box' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_head', array( __CLASS__, 'styles' ) );
	}

	private static function can() {
		return current_user_can( self::CAP );
	}

	/* ---------------- data ---------------- */

	private static function rooms( $listing_id ) {
		global $wpdb;
		$rooms = TD_DB::chat_rooms();
		$deals = TD_DB::chat_deals();
		$msgs  = TD_DB::chat_messages();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal tables.
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT r.*, d.status AS deal_status, (SELECT COUNT(*) FROM {$msgs} m WHERE m.room_id = r.id) AS msg_count
			 FROM {$rooms} r LEFT JOIN {$deals} d ON d.room_id = r.id
			 WHERE r.listing_id = %d ORDER BY r.updated_at DESC",
			$listing_id
		), ARRAY_A );
	}

	private static function messages( $room_id ) {
		global $wpdb;
		$table = TD_DB::chat_messages();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE room_id = %d ORDER BY id ASC", $room_id ), ARRAY_A );
	}

	private static function user_name( $user_id ) {
		$u = $user_id ? get_userdata( (int) $user_id ) : null;
		return $u ? $u->display_name : '(탈퇴 회원)';
	}

	/** owner/counterpart → 판매자/구매자 */
	private static function party( array $room, $role ) {
		$sells = 'sell' === $room['listing_type'];
		return ( ( 'owner' === $role ) === $sells ) ? '판매자' : '구매자';
	}

	/** UTC DATETIME → 거래 도시 현지 시각 문자열 */
	private static function local( $gmt, $tz ) {
		if ( ! $gmt ) {
			return '';
		}
		$d = date_create_immutable( $gmt, new DateTimeZone( 'UTC' ) );
		return $d ? $d->setTimezone( $tz )->format( 'Y-m-d H:i' ) : '';
	}

	/** 단계 번호: 0 제안 전, 1 확인 대기, 2 예약 확정, 3 완료/취소, 4 종료 */
	private static function step( $deal ) {
		$map = array( 'none' => 0, 'awaiting' => 1, 'confirmed' => 2, 'completing' => 2, 'disputed' => 3, 'completed' => 3, 'cancelled' => 3, 'ended' => 4 );
		return $map[ $deal ? $deal['status'] : 'none' ] ?? 0;
	}

	/* ---------------- list column ---------------- */

	public static function add_column( $cols ) {
		if ( ! self::can() ) {
			return $cols;
		}
		$out = array();
		foreach ( $cols as $k => $v ) {
			if ( 'date' === $k ) {
				$out['td_deal_process'] = '거래 진행';
			}
			$out[ $k ] = $v;
		}
		if ( ! isset( $out['td_deal_process'] ) ) {
			$out['td_deal_process'] = '거래 진행';
		}
		return $out;
	}

	public static function render_column( $col, $post_id ) {
		if ( 'td_deal_process' !== $col || ! self::can() ) {
			return;
		}
		$rooms = self::rooms( $post_id );
		if ( ! $rooms ) {
			echo '<span class="td-dp-muted">대화 없음</span>';
			return;
		}
		$labels = array( 'awaiting' => '확인 대기', 'confirmed' => '예약 확정', 'completing' => '완료 확인 대기', 'disputed' => '이의 접수', 'completed' => '완료', 'cancelled' => '취소', 'ended' => '종료' );
		$count  = array();
		foreach ( $rooms as $r ) {
			$s = $r['deal_status'] ? $r['deal_status'] : 'none';
			$count[ $s ] = ( $count[ $s ] ?? 0 ) + 1;
		}
		echo '<a href="' . esc_url( get_edit_post_link( $post_id ) . '#td_deal_process' ) . '">대화 ' . count( $rooms ) . '</a>';
		foreach ( $labels as $s => $label ) {
			if ( ! empty( $count[ $s ] ) ) {
				echo ' <span class="td-dp-badge is-' . esc_attr( $s ) . '">' . esc_html( $label ) . ' ' . (int) $count[ $s ] . '</span>';
			}
		}
	}

	/* ---------------- meta box ---------------- */

	public static function add_meta_box() {
		if ( self::can() ) {
			add_meta_box( 'td_deal_process', '거래 프로세스 (대화·약속)', array( __CLASS__, 'render_box' ), TD_Post_Type::POST_TYPE, 'normal', 'high' );
		}
	}

	public static function render_box( $post ) {
		$rooms = self::rooms( $post->ID );
		$tzinf = TD_Listings::city_timezone( get_post_meta( $post->ID, TD_Post_Type::META_CITY, true ) );
		$tz    = $tzinf['timezone'];
		echo '<p class="td-dp-muted">시간은 거래 도시 현지 시간(' . esc_html( $tzinf['label'] ) . ') 기준입니다. 운영 조치는 대화창에 운영자 안내로 남고 감사 로그에 기록됩니다.</p>';
		if ( ! $rooms ) {
			echo '<p>아직 이 거래글에 시작된 대화가 없습니다.</p>';
			return;
		}
		foreach ( $rooms as $room ) {
			self::render_room( $room, $tz );
		}
		self::script();
	}

	private static function render_room( array $room, $tz ) {
		$deal   = TD_Chat_Deal::admin_deal( $room['id'] );
		$status = $deal ? $deal['status'] : 'none';
		$step   = self::step( $deal );
		$owner  = self::user_name( $room['owner_user_id'] );
		$cp     = self::user_name( $room['counterpart_user_id'] );
		echo '<div class="td-dp-room">';
		echo '<div class="td-dp-head"><strong>대화 #' . (int) $room['id'] . '</strong> · '
			. esc_html( self::party( $room, 'owner' ) ) . ' ' . esc_html( $owner ) . ' ↔ '
			. esc_html( self::party( $room, 'counterpart' ) ) . ' ' . esc_html( $cp )
			. ' <span class="td-dp-badge is-' . esc_attr( $status ) . '">' . esc_html( TD_Chat_Deal::admin_status_label( $deal, $room ) ) . '</span></div>';

		// 단계 표시
		$steps = array( '제안 전', '확인 대기', '예약 확정', 'cancelled' === $status ? '취소' : '완료', '종료' );
		echo '<ol class="td-dp-steps">';
		foreach ( $steps as $i => $label ) {
			$cls = $i < $step ? 'is-done' : ( $i === $step ? 'is-current' : '' );
			echo '<li class="' . esc_attr( $cls ) . '">' . esc_html( $label ) . '</li>';
		}
		echo '</ol>';

		echo '<table class="td-dp-info"><tbody>';
		echo '<tr><th>약속 시간</th><td>' . esc_html( $deal && $deal['time_local'] ? str_replace( 'T', ' ', $deal['time_local'] ) . ( $deal['time_tz'] ? ' · ' . $deal['time_tz'] : '' ) : '–' ) . '</td></tr>';
		echo '<tr><th>약속 장소</th><td>' . esc_html( $deal && $deal['place'] ? $deal['place'] : '–' ) . '</td></tr>';
		if ( $deal && $deal['confirm_role'] && 'awaiting' === $status ) {
			echo '<tr><th>제안자</th><td>' . esc_html( self::party( $room, $deal['confirm_role'] ) ) . ' (상대 확정 대기)</td></tr>';
		}
		echo '<tr><th>대화 시작</th><td>' . esc_html( self::local( $room['created_at'], $tz ) ) . '</td></tr>';
		if ( $deal && $deal['confirmed_at'] ) {
			echo '<tr><th>예약 확정</th><td>' . esc_html( self::local( $deal['confirmed_at'], $tz ) ) . '</td></tr>';
		}
		if ( $deal && $deal['ended_at'] ) {
			echo '<tr><th>완료/취소</th><td>' . esc_html( self::local( $deal['ended_at'], $tz ) ) . '</td></tr>';
		}
		self::render_end_rows( $room, $deal, $tz );
		echo '</tbody></table>';

		if ( $deal && 'B7' === $deal['end_code'] && in_array( $deal['noshow_verdict'], array( 'pending', 'presumed', 'disputed', 'confirmed' ), true ) ) {
			$nbase = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&room=' . (int) $room['id'] . '&post=' . (int) $room['listing_id'] ), self::ACTION . '_' . (int) $room['id'] );
			echo '<p class="td-dp-actions">노쇼 판정: '
				. ( 'confirmed' === $deal['noshow_verdict'] ? '' : '<a href="' . esc_url( $nbase . '&do=noshow_confirm' ) . '" class="button">노쇼 확정</a> ' )
				. '<a href="' . esc_url( $nbase . '&do=noshow_clear' ) . '" class="button">기록 해제</a></p>';
		}

		if ( in_array( $status, array( 'awaiting', 'confirmed', 'completing', 'disputed' ), true ) ) {
			$base = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&room=' . (int) $room['id'] . '&post=' . (int) $room['listing_id'] ), self::ACTION . '_' . (int) $room['id'] );
			echo '<p class="td-dp-actions">운영 조치: '
				. '<a href="' . esc_url( $base . '&do=complete' ) . '" class="button td-dp-act" data-label="강제 완료">강제 완료</a> '
				. '<a href="' . esc_url( $base . '&do=cancel' ) . '" class="button td-dp-act td-dp-danger" data-label="강제 취소">강제 취소</a></p>';
		}

		$msgs = self::messages( $room['id'] );
		echo '<details class="td-dp-chat"><summary>전체 대화 보기 (' . count( $msgs ) . '건)</summary><table class="widefat striped"><thead><tr><th style="width:130px">시간</th><th style="width:150px">보낸 사람</th><th>내용</th></tr></thead><tbody>';
		foreach ( $msgs as $m ) {
			if ( 'system' === $m['type'] || ! $m['sender_user_id'] ) {
				$who = '시스템';
			} else {
				$role = (int) $m['sender_user_id'] === (int) $room['owner_user_id'] ? 'owner' : 'counterpart';
				$who  = self::party( $room, $role ) . ' ' . self::user_name( $m['sender_user_id'] );
			}
			echo '<tr class="' . ( '시스템' === $who ? 'td-dp-sys' : '' ) . '"><td>' . esc_html( self::local( $m['created_at'], $tz ) ) . '</td><td>' . esc_html( $who ) . '</td><td>' . nl2br( esc_html( $m['content'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></details>';
		echo '</div>';
	}

	/** 종료 유형·사유·도착 체크·노쇼 판정·문제 신고·설문 응답 (v0.11.0). 참여자에게는 보이지 않는 항목이 포함된다. */
	private static function render_end_rows( array $room, $deal, $tz ) {
		if ( ! $deal ) {
			return;
		}
		$tr = function ( $th, $td ) {
			echo '<tr><th>' . esc_html( $th ) . '</th><td>' . esc_html( $td ) . '</td></tr>';
		};
		$who = function ( $role ) use ( $room ) {
			return in_array( $role, array( 'owner', 'counterpart' ), true ) ? self::party( $room, $role ) : ( 'admin' === $role ? '운영자' : ( 'system' === $role ? '자동 처리' : '–' ) );
		};
		foreach ( array( 'owner', 'counterpart' ) as $role ) {
			if ( ! empty( $deal[ $role . '_checkin_at' ] ) || ! empty( $deal[ $role . '_reconfirm' ] ) ) {
				$bits = array();
				if ( ! empty( $deal[ $role . '_reconfirm' ] ) ) {
					$bits[] = '재확인: ' . ( 'yes' === $deal[ $role . '_reconfirm' ] ? '갈 수 있음' : '못 감' );
				}
				if ( ! empty( $deal[ $role . '_checkin_at' ] ) ) {
					$bits[] = '도착 체크 ' . self::local( $deal[ $role . '_checkin_at' ], $tz ) . ( $deal[ $role . '_checkin_geo' ] ? ' (위치 ' . $deal[ $role . '_checkin_geo' ] . ')' : ' (위치 없음)' );
				}
				$tr( self::party( $room, $role ) . ' 확인', implode( ' · ', $bits ) );
			}
		}
		if ( ! empty( $deal['complete_requested_at'] ) ) {
			$tr( '완료 요청', $who( $deal['complete_role'] ) . ' · ' . self::local( $deal['complete_requested_at'], $tz ) );
		}
		if ( ! empty( $deal['end_code'] ) ) {
			$label  = TD_Deal_Lifecycle::end_label( $deal['end_code'] );
			$reason = TD_Deal_Lifecycle::CANCEL_REASONS[ $deal['end_reason'] ][0] ?? $deal['end_reason'];
			$tr( '종료 유형', $deal['end_code'] . ' ' . ( $label ? $label['ko'] : '' ) . ' · 처리: ' . $who( $deal['ended_by'] ) . ( $reason ? ' · 사유: ' . $reason : '' ) );
			if ( ! empty( $deal['fault_role'] ) ) {
				$tr( '책임', $who( $deal['fault_role'] ) );
			}
		}
		if ( ! empty( $deal['noshow_verdict'] ) ) {
			$verdicts = array( 'pending' => '상대 응답 대기(48시간)', 'confirmed' => '확정', 'presumed' => '추정(절반 반영)', 'disputed' => '분쟁 · 운영자 검토 필요(미반영)', 'cleared' => '해제' );
			$tr( '노쇼 신고', '신고: ' . $who( $deal['noshow_reporter'] ) . ' · 판정: ' . ( $verdicts[ $deal['noshow_verdict'] ] ?? $deal['noshow_verdict'] ) );
		}
		if ( ! empty( $deal['problem_reason'] ) ) {
			$tr( '문제 신고', $who( $deal['problem_role'] ) . ' · ' . ( TD_Deal_Lifecycle::PROBLEM_REASONS[ $deal['problem_reason'] ][0] ?? $deal['problem_reason'] ) );
		}
		$types = array( 'normal' => '정상 완료', 'nodeal' => '미거래', 'abnormal' => '비정상 완료', 'left' => '약속 전 나가기' );
		foreach ( TD_Deal_Survey::for_room( (int) $room['id'] ) as $s ) {
			$role    = (int) $s['rater_user_id'] === (int) $room['owner_user_id'] ? 'owner' : 'counterpart';
			$answers = array();
			if ( $s['reason'] ) {
				$answers[] = '사유 ' . ( ( 'left' === $s['survey_type'] ? ( TD_Deal_Survey::LEAVE_REASONS[ $s['reason'] ][0] ?? null ) : null ) ?? TD_Deal_Lifecycle::CANCEL_REASONS[ $s['reason'] ][0] ?? TD_Deal_Lifecycle::PROBLEM_REASONS[ $s['reason'] ][0] ?? $s['reason'] );
			}
			foreach ( array( 'q1', 'q2', 'q3' ) as $i => $q ) {
				if ( null !== $s[ $q ] ) {
					$answers[] = strtoupper( $q ) . ' ' . (int) $s[ $q ] . '점' . ( ( (int) $s['touched'] >> $i ) & 1 ? '' : '(기본값)' );
				}
			}
			$tr( self::party( $room, $role ) . ' 설문', ( $types[ $s['survey_type'] ] ?? $s['survey_type'] ) . ' · ' . implode( ', ', $answers ) . ' · ' . ( $s['revealed_at'] ? '반영됨' : '미공개' ) );
		}
	}

	/* ---------------- action ---------------- */

	public static function handle_action() {
		$room_id = isset( $_GET['room'] ) ? absint( $_GET['room'] ) : 0;
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		$do      = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		if ( ! self::can() ) {
			wp_die( '권한이 없습니다.', 403 );
		}
		check_admin_referer( self::ACTION . '_' . $room_id );
		$reason = isset( $_GET['reason'] ) ? sanitize_text_field( wp_unslash( $_GET['reason'] ) ) : '';
		if ( in_array( $do, array( 'noshow_confirm', 'noshow_clear' ), true ) ) {
			$result = TD_Deal_Lifecycle::admin_noshow( $room_id, 'noshow_confirm' === $do ? 'confirmed' : 'cleared', get_current_user_id() );
		} else {
			$result = TD_Chat_Deal::admin_action( $room_id, $do, get_current_user_id(), $reason );
		}
		$code   = is_wp_error( $result ) ? 'error' : $do;
		$back   = $post_id ? get_edit_post_link( $post_id, 'url' ) : admin_url( 'edit.php?post_type=' . TD_Post_Type::POST_TYPE );
		wp_safe_redirect( add_query_arg( array( 'td_dp' => $code, 'td_dp_room' => $room_id ), $back ) . '#td_deal_process' );
		exit;
	}

	public static function notice() {
		if ( empty( $_GET['td_dp'] ) || ! self::can() ) {
			return;
		}
		$code = sanitize_key( wp_unslash( $_GET['td_dp'] ) );
		$room = isset( $_GET['td_dp_room'] ) ? absint( $_GET['td_dp_room'] ) : 0;
		$msgs = array(
			'complete' => array( 'success', '대화 #' . $room . ' 거래를 완료 처리했습니다.' ),
			'cancel'   => array( 'success', '대화 #' . $room . ' 거래를 취소했습니다.' ),
			'noshow_confirm' => array( 'success', '대화 #' . $room . ' 노쇼를 확정했습니다.' ),
			'noshow_clear'   => array( 'success', '대화 #' . $room . ' 노쇼 기록을 해제했습니다.' ),
			'error'    => array( 'error', '대화 #' . $room . ': 지금 상태에서는 이 조치를 할 수 없습니다.' ),
		);
		if ( isset( $msgs[ $code ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $msgs[ $code ][0] ) . ' is-dismissible"><p>' . esc_html( $msgs[ $code ][1] ) . '</p></div>';
		}
	}

	/* ---------------- assets ---------------- */

	private static function script() {
		?>
		<script>
		document.addEventListener('click', function (e) {
			var a = e.target.closest && e.target.closest('.td-dp-act');
			if (!a) { return; }
			e.preventDefault();
			var r = window.prompt(a.dataset.label + ' 사유를 입력하세요 (대화창에 표시됩니다). 취소하려면 [취소]를 누르세요.', '');
			if (r === null) { return; }
			location.href = a.href + '&reason=' + encodeURIComponent(r.trim());
		});
		</script>
		<?php
	}

	public static function styles() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || TD_Post_Type::POST_TYPE !== $screen->post_type || ! self::can() ) {
			return;
		}
		?>
		<style>
		.td-dp-muted{color:#646970}
		.td-dp-badge{display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;line-height:18px;background:#f0f0f1;color:#3c434a;white-space:nowrap}
		.td-dp-badge.is-awaiting{background:#fcf0e3;color:#8a4b00}
		.td-dp-badge.is-confirmed{background:#e6f4f1;color:#0f5f58}
		.td-dp-badge.is-completed{background:#e7f5e9;color:#1e6b2a}
		.td-dp-badge.is-cancelled{background:#fcebea;color:#a1251b}
		.column-td_deal_process{width:180px}
		.td-dp-room{border:1px solid #dcdcde;border-radius:6px;padding:12px 14px;margin:12px 0;background:#fff}
		.td-dp-head{font-size:14px;margin-bottom:8px}
		.td-dp-steps{display:flex;gap:4px;margin:8px 0 10px;padding:0;list-style:none;counter-reset:s}
		.td-dp-steps li{flex:1;text-align:center;padding:5px 4px;border-radius:4px;background:#f0f0f1;color:#646970;font-size:12px}
		.td-dp-steps li.is-done{background:#e6f4f1;color:#0f5f58}
		.td-dp-steps li.is-current{background:#0f766e;color:#fff;font-weight:600}
		.td-dp-info th{text-align:left;font-weight:600;padding:2px 14px 2px 0;width:90px;vertical-align:top}
		.td-dp-info td{padding:2px 0}
		.td-dp-actions{margin:10px 0 4px}
		.td-dp-actions .td-dp-danger{color:#b32d2e;border-color:#b32d2e}
		.td-dp-chat{margin-top:8px}
		.td-dp-chat summary{cursor:pointer;color:#2271b1;font-weight:600;padding:4px 0}
		.td-dp-chat table{margin-top:6px}
		.td-dp-chat .td-dp-sys td{color:#646970;font-style:italic}
		</style>
		<?php
	}
}
