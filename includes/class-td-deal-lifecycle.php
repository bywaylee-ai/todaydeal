<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 채팅 딜 종료 요건 (v0.11.0, 스키마 9).
 *
 * 모든 시간 기준은 "약속 시간"(약속 장소 시간대로 입력해 UTC로 저장한 time_gmt)이다.
 *
 * 종료 코드(end_code)
 *  A1 상호 확인 완료
 *  B1 제안 전 종료 · B2 글 마감 · B3 제안 미확정 · B4 사전 취소 · B5 임박 취소
 *  B6 만났으나 불발 · B7 노쇼·연락두절 · B8 운영자 취소
 *  C1 일방 완료(48시간 무응답 자동 확정) · C2 이의 있는 완료 · C3 문제 있는 완료
 *  C4 운영자 강제 완료 · C5 결과 미확인(약속 후 72시간 무조치)
 */
class TD_Deal_Lifecycle {

	const HOOK_TICK = 'todaydeal_cron_deal_tick';

	// 약속 시간 기준(초).
	const LATE_CANCEL_SEC    = 7200;   // 약속 2시간 이내 취소 = 임박 취소(B5)
	const REMIND_BEFORE_SEC  = 3600;   // 약속 1시간 전 재확인
	const CHECKIN_BEFORE_SEC = 1800;   // 약속 30분 전부터 도착 체크
	const NOSHOW_AFTER_SEC   = 1200;   // 약속 20분 후부터 "안 나왔어요"
	const CONTACT_BEFORE_SEC = 7200;   // 연락두절 판단 구간: 약속 2시간 전 ~
	const CONTACT_AFTER_SEC  = 1800;   // ~ 약속 30분 후
	const UNKNOWN_AFTER_SEC  = 259200; // 약속 후 72시간 무조치 = 결과 미확인(C5)
	// 사건 기준(초).
	const COMPLETE_AUTO_SEC  = 172800; // 완료 요청 후 48시간 무응답 = 일방 완료(C1)
	const NOSHOW_REPLY_SEC   = 172800; // 노쇼 신고 후 48시간 무응답 = 확정/추정
	const IDLE_CLOSE_SEC     = 1209600; // 제안 없이 14일 대화 없음 = B1
	const PROBLEM_WINDOW_SEC = 604800; // 완료 후 7일까지 문제 신고(C3)
	// 노쇼 제재: 최근 90일, 서로 다른 상대 기준(확정 1점, 추정 0.5점).
	const NOSHOW_WINDOW_DAYS = 90;
	const RESTRICT_AT        = 2; // 약속 잡기 제한
	const SUSPEND_AT         = 3; // 새 대화 시작까지 제한

	const CANCEL_REASONS = array(
		'time_place' => array( '시간·장소가 안 맞음', 'Không hợp thời gian/địa điểm' ),
		'terms'      => array( '조건 합의 실패', 'Không thỏa thuận được' ),
		'no_contact' => array( '상대 연락두절', 'Bên kia không liên lạc được' ),
		'no_show'    => array( '상대가 안 나옴', 'Bên kia không đến' ),
		'mine'       => array( '내 사정', 'Lý do cá nhân' ),
		'other'      => array( '기타', 'Khác' ),
	);

	const PROBLEM_REASONS = array(
		'mismatch'     => array( '설명과 다름', 'Khác với mô tả' ),
		'price_change' => array( '현장에서 가격·조건 변경', 'Đổi giá/điều kiện tại chỗ' ),
		'not_traded'   => array( '실제로는 거래 안 함', 'Thực tế không giao dịch' ),
		'fraud'        => array( '사기 의심', 'Nghi ngờ lừa đảo' ),
		'other'        => array( '기타', 'Khác' ),
	);

	const END_LABELS = array(
		'A1' => array( '정상 거래 완료', 'Giao dịch hoàn tất' ),
		'B1' => array( '제안 전 종료', 'Kết thúc trước khi đề xuất' ),
		'B2' => array( '거래글 마감', 'Tin đã đóng' ),
		'B3' => array( '제안 미확정', 'Đề xuất không được xác nhận' ),
		'B4' => array( '사전 취소', 'Hủy trước hẹn' ),
		'B5' => array( '임박 취소', 'Hủy sát giờ hẹn' ),
		'B6' => array( '만났으나 불발', 'Gặp nhưng không giao dịch' ),
		'B7' => array( '노쇼·연락두절', 'Không đến / mất liên lạc' ),
		'B8' => array( '운영자 취소', 'Quản trị viên hủy' ),
		'C1' => array( '일방 완료(자동 확정)', 'Hoàn tất một phía' ),
		'C2' => array( '이의 있는 완료', 'Hoàn tất có khiếu nại' ),
		'C3' => array( '문제 있는 완료', 'Hoàn tất có vấn đề' ),
		'C4' => array( '운영자 강제 완료', 'Quản trị viên hoàn tất' ),
		'C5' => array( '결과 미확인 종료', 'Kết thúc, chưa rõ kết quả' ),
	);

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( self::HOOK_TICK, array( __CLASS__, 'run' ) );
	}

	public static function schedules( $schedules ) {
		$schedules['td_five_minutes'] = array( 'interval' => 300, 'display' => 'TodayDeal: 5분마다' );
		return $schedules;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK_TICK ) ) {
			wp_schedule_event( time() + 60, 'td_five_minutes', self::HOOK_TICK );
		}
	}

	/* ----------------------------------------------------------
	 * helpers
	 * -------------------------------------------------------- */

	/** 약속 시간(UTC timestamp). 없으면 0. */
	public static function appointment_ts( $deal ) {
		return ( $deal && ! empty( $deal['time_gmt'] ) ) ? (int) strtotime( $deal['time_gmt'] . ' UTC' ) : 0;
	}

	private static function ts( $mysql_gmt ) {
		return $mysql_gmt ? (int) strtotime( $mysql_gmt . ' UTC' ) : 0;
	}

	private static function now() {
		return current_time( 'mysql', true );
	}

	private static function other( $role ) {
		return 'owner' === $role ? 'counterpart' : 'owner';
	}

	public static function end_label( $code ) {
		$l = self::END_LABELS[ $code ] ?? null;
		return $l ? array( 'ko' => $l[0], 'vi' => $l[1] ) : null;
	}

	/** 참여자 확인만 한다(거래글이 마감돼도 약속 이후 절차·설문은 계속되어야 한다). */
	private static function participant( $room_id, $user_id ) {
		$room = TD_Chat_Deal::room( (int) $room_id );
		if ( ! $room ) {
			return TD_Response::error( 'CHAT_ROOM_NOT_FOUND', '채팅방을 찾을 수 없습니다.' );
		}
		$role = TD_Chat_Deal::role_of( $room, (int) $user_id );
		if ( ! $role ) {
			return TD_Response::error( 'FORBIDDEN', '이 채팅방의 참여자만 접근할 수 있습니다.' );
		}
		return array( $room, $role );
	}

	/**
	 * 상태 전이. 현재 상태가 $from 일 때만 갱신해 동시 요청(양쪽 폴링·크론)의 중복 처리를 막는다.
	 * @return bool 실제로 전이했는지.
	 */
	private static function move( $room_id, $from, array $fields ) {
		global $wpdb;
		$fields['updated_at'] = self::now();
		return (bool) $wpdb->update( TD_DB::chat_deals(), $fields, array( 'room_id' => (int) $room_id, 'status' => $from ) );
	}

	private static function set( $room_id, array $fields ) {
		global $wpdb;
		$fields['updated_at'] = self::now();
		return $wpdb->update( TD_DB::chat_deals(), $fields, array( 'room_id' => (int) $room_id ) );
	}

	private static function listing_closed( array $room ) {
		$post = get_post( (int) $room['listing_id'] );
		return ! $post || 'trash' === $post->post_status
			|| ! in_array( get_post_meta( (int) $room['listing_id'], TD_Post_Type::META_STATUS, true ), TD_Listings::ACTIVE_STATUSES, true );
	}

	private static function outcome( $room_id, $status, $code ) {
		do_action( 'todaydeal_deal_outcome', (int) $room_id, $status, $code );
	}

	/** 새 약속을 제안할 수 있는 상태인지(진행 중이거나, 제안 전에 닫힌 B1). */
	public static function can_propose( $deal ) {
		$status = $deal ? $deal['status'] : TD_Chat_Deal::STATUS_NONE;
		if ( in_array( $status, array( TD_Chat_Deal::STATUS_NONE, TD_Chat_Deal::STATUS_AWAITING, TD_Chat_Deal::STATUS_CONFIRMED ), true ) ) {
			return true;
		}
		return TD_Chat_Deal::STATUS_ENDED === $status && 'B1' === ( $deal['end_code'] ?? '' );
	}

	/** 지금 고를 수 있는 취소 사유. "안 나옴"은 예약 확정 + 약속 20분 후부터. */
	public static function cancel_reasons( $deal ) {
		$t      = self::appointment_ts( $deal );
		$noshow = $deal && TD_Chat_Deal::STATUS_CONFIRMED === $deal['status'] && $t && time() >= $t + self::NOSHOW_AFTER_SEC;
		$out    = array();
		foreach ( self::CANCEL_REASONS as $key => $l ) {
			if ( 'no_show' === $key && ! $noshow ) {
				continue;
			}
			$out[] = array( 'key' => $key, 'ko' => $l[0], 'vi' => $l[1] );
		}
		return $out;
	}

	/** 딜 응답에 붙는 사용자별 가능 동작·종료 정보. */
	public static function flags( $deal, array $room, $role ) {
		$status = $deal ? $deal['status'] : TD_Chat_Deal::STATUS_NONE;
		$t      = self::appointment_ts( $deal );
		$now    = time();
		$other  = self::other( $role );
		$code   = $deal ? (string) ( $deal['end_code'] ?? '' ) : '';
		$active = in_array( $status, array( TD_Chat_Deal::STATUS_AWAITING, TD_Chat_Deal::STATUS_CONFIRMED ), true );
		$conf   = TD_Chat_Deal::STATUS_CONFIRMED === $status;
		$doing  = TD_Chat_Deal::STATUS_COMPLETING === $status;
		$done   = TD_Chat_Deal::STATUS_COMPLETED === $status
			|| ( TD_Chat_Deal::STATUS_ENDED === $status && 'completed' === ( $deal['outcome_type'] ?? '' ) );
		$reasons = array();
		foreach ( self::PROBLEM_REASONS as $key => $l ) {
			$reasons[] = array( 'key' => $key, 'ko' => $l[0], 'vi' => $l[1] );
		}
		// 취소·문제 신고 팝업 하나에 사유와 설문을 함께 담기 위한 문항(팝업을 두 번 띄우지 않는다).
		$is_buyer       = '구매자' === TD_Chat_Deal::party( $room, $role );
		$survey         = TD_Deal_Survey::state( $deal, $room, $role );
		$can_report     = $done && in_array( $code, array( 'A1', 'C1' ), true ) && empty( $deal['problem_role'] )
			&& $now <= self::ts( $deal['ended_at'] ) + self::PROBLEM_WINDOW_SEC;
		$cancel_survey  = array();
		if ( $active ) {
			$cancel_survey = TD_Deal_Survey::questions( 'nodeal', $is_buyer );
			foreach ( $cancel_survey as &$q ) {
				if ( 'reason' === $q['id'] ) {
					$q['title']   = array( 'ko' => '거래를 취소하는 이유는 무엇인가요?', 'vi' => 'Vì sao bạn hủy giao dịch?' );
					$q['options'] = self::cancel_reasons( $deal );
				}
			}
			unset( $q );
		}
		$problem_survey = ( $can_report && ! $survey['submitted'] ) ? TD_Deal_Survey::questions( 'abnormal', $is_buyer ) : array();
		// 약속 전 나가기: 확인과 설문을 한 팝업으로 받는다.
		$exit_survey    = TD_Chat_Deal::STATUS_NONE === $status ? TD_Deal_Survey::questions( 'left', $is_buyer ) : array();
		return array(
			'can_resume'           => self::can_resume( $deal, $role ),
			'exit_survey'          => $exit_survey,
			'cancel_survey'        => $cancel_survey,
			'problem_survey'       => $problem_survey,
			'can_propose'          => self::can_propose( $deal ),
			'can_cancel'           => $active,
			'cancel_reasons'       => $active ? self::cancel_reasons( $deal ) : array(),
			'can_complete'         => $conf && $t && $now >= $t,
			'complete_requested'   => $doing,
			'is_complete_requester' => $doing && $deal['complete_role'] === $role,
			'can_complete_confirm' => $doing && $deal['complete_role'] !== $role,
			'need_reconfirm'       => $conf && ! empty( $deal['reminder_sent_at'] ) && empty( $deal[ $role . '_reconfirm' ] ) && $now < $t,
			'can_checkin'          => $conf && $t && $now >= $t - self::CHECKIN_BEFORE_SEC && empty( $deal[ $role . '_checkin_at' ] ),
			'checked_in'           => $deal && ! empty( $deal[ $role . '_checkin_at' ] ),
			'other_checked_in'     => $deal && ! empty( $deal[ $other . '_checkin_at' ] ),
			'can_noshow_respond'   => 'B7' === $code && 'pending' === ( $deal['noshow_verdict'] ?? '' ) && $deal['noshow_reporter'] !== $role,
			'can_report_problem'   => $can_report,
			'problem_reasons'      => $reasons,
			'can_exit'             => in_array( $status, array( TD_Chat_Deal::STATUS_NONE, TD_Chat_Deal::STATUS_CANCELLED, TD_Chat_Deal::STATUS_COMPLETED ), true ),
			'end_code'             => $code ?: null,
			'end_label'            => self::end_label( $code ),
			'survey'               => $survey,
		);
	}

	/* ----------------------------------------------------------
	 * 참여자 동작
	 * -------------------------------------------------------- */

	/** 거래 취소. 사유와 약속 시간 대비 시점으로 종료 코드(B3~B7)를 정한다. */
	public static function cancel( $room_id, $user_id, $reason ) {
		$p = self::participant( $room_id, $user_id );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		list( $room, $role ) = $p;
		$deal = TD_Chat_Deal::deal_row( $room_id );
		if ( ! $deal || ! in_array( $deal['status'], array( TD_Chat_Deal::STATUS_AWAITING, TD_Chat_Deal::STATUS_CONFIRMED ), true ) ) {
			return TD_Response::error( 'DEAL_NOT_ACTIVE', '취소할 진행 중인 거래가 없습니다.' );
		}
		$reason = sanitize_key( (string) $reason );
		if ( ! in_array( $reason, wp_list_pluck( self::cancel_reasons( $deal ), 'key' ), true ) ) {
			return TD_Response::error( 'VALIDATION_ERROR', '취소 사유를 선택해주세요.', array( 'field' => 'reason' ) );
		}
		$other  = self::other( $role );
		$t      = self::appointment_ts( $deal );
		$now    = time();
		$fields = array(
			'status' => TD_Chat_Deal::STATUS_CANCELLED, 'outcome_type' => 'cancelled', 'ended_at' => self::now(),
			'end_reason' => $reason, 'ended_by' => $role, 'fault_role' => null,
		);
		$absent = in_array( $reason, array( 'no_show', 'no_contact' ), true );
		if ( TD_Chat_Deal::STATUS_AWAITING === $deal['status'] ) {
			$fields['end_code'] = 'B3';
		} elseif ( $now < $t ) {
			// 약속 전 취소: 2시간 이전이면 사전(B4), 이내면 임박(B5). 책임은 취소한 쪽.
			$fields['end_code']   = ( $t - $now > self::LATE_CANCEL_SEC ) ? 'B4' : 'B5';
			$fields['fault_role'] = $role;
			if ( 'no_contact' === $reason && self::contact_lost( $room, $deal, $other ) ) {
				$fields = array_merge( $fields, array(
					'end_code' => 'B7', 'fault_role' => $other, 'noshow_reporter' => $role,
					'noshow_verdict' => 'presumed', 'noshow_reported_at' => self::now(),
				) );
			}
		} elseif ( $absent ) {
			// 약속 시간 이후 "안 나옴/연락 안 됨": 노쇼 판정표.
			$verdict = 'pending';
			if ( ! empty( $deal[ $other . '_checkin_at' ] ) ) {
				$verdict = 'disputed';
			} elseif ( ! empty( $deal[ $role . '_checkin_at' ] ) && self::contact_lost( $room, $deal, $other ) ) {
				$verdict = 'confirmed';
			}
			$fields = array_merge( $fields, array(
				'end_code' => 'B7', 'noshow_reporter' => $role, 'noshow_verdict' => $verdict,
				'noshow_reported_at' => self::now(), 'fault_role' => 'confirmed' === $verdict ? $other : null,
			) );
		} else {
			$fields['end_code'] = 'B6';
		}
		if ( ! self::move( $room_id, $deal['status'], $fields ) ) {
			return TD_Response::error( 'DEAL_NOT_ACTIVE', '거래 상태가 바뀌었습니다. 다시 확인해주세요.' );
		}
		$who = TD_Chat_Deal::party( $room, $role );
		if ( 'B7' === $fields['end_code'] ) {
			// 상대가 응답(인정/반박)할 수 있게 이 사유만 대화창에 알린다. 다른 사유는 상대에게 보이지 않는다.
			$l = self::CANCEL_REASONS[ $reason ];
			TD_Chat_Deal::system_message( $room_id, '🚫 ' . $who . '님이 거래를 취소했습니다 (' . $l[0] . ') · đã hủy giao dịch (' . $l[1] . ')' );
		} else {
			TD_Chat_Deal::system_message( $room_id, '🚫 ' . $who . '님이 거래를 취소했습니다 · đã hủy giao dịch' );
		}
		TD_Audit_Log::record( 'deal_cancel', 'chat_room', (int) $room_id, 'success', array(
			'end_code' => $fields['end_code'], 'reason' => $reason, 'verdict' => $fields['noshow_verdict'] ?? null,
		), (int) $user_id );
		self::outcome( $room_id, TD_Chat_Deal::STATUS_CANCELLED, $fields['end_code'] );
		return TD_Chat_Deal::get( $room_id, $user_id );
	}

	/** 완료 1단계: 예약 확정 + 약속 시간 경과 후 한쪽이 완료를 요청한다. */
	public static function complete( $room_id, $user_id ) {
		$p = self::participant( $room_id, $user_id );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		list( $room, $role ) = $p;
		$deal = TD_Chat_Deal::deal_row( $room_id );
		if ( ! $deal || TD_Chat_Deal::STATUS_CONFIRMED !== $deal['status'] ) {
			return TD_Response::error( 'DEAL_NOT_CONFIRMED', '예약 확정된 거래만 완료할 수 있습니다.' );
		}
		if ( ! TD_Chat_Deal::time_passed( $deal ) ) {
			return TD_Response::error( 'DEAL_TIME_NOT_PASSED', '거래시간이 지난 후 완료할 수 있습니다.' );
		}
		$ok = self::move( $room_id, TD_Chat_Deal::STATUS_CONFIRMED, array(
			'status' => TD_Chat_Deal::STATUS_COMPLETING, 'complete_role' => $role, 'complete_requested_at' => self::now(),
		) );
		if ( $ok ) {
			TD_Chat_Deal::system_message( $room_id, '🤝 ' . TD_Chat_Deal::party( $room, $role ) . '님이 거래 완료를 요청했습니다. 상대방이 확인하면 완료됩니다 · Chờ bên kia xác nhận hoàn tất' );
		}
		return TD_Chat_Deal::get( $room_id, $user_id );
	}

	/** 완료 2단계: 상대가 "거래했어요"(A1) 또는 "거래 안 했어요"(C2 이의)로 답한다. */
	public static function complete_answer( $room_id, $user_id, $agree ) {
		$p = self::participant( $room_id, $user_id );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		list( $room, $role ) = $p;
		$deal = TD_Chat_Deal::deal_row( $room_id );
		if ( ! $deal || TD_Chat_Deal::STATUS_COMPLETING !== $deal['status'] || $deal['complete_role'] === $role ) {
			return TD_Response::error( 'DEAL_NOT_COMPLETING', '확인할 완료 요청이 없습니다.' );
		}
		if ( $agree ) {
			$ok = self::move( $room_id, TD_Chat_Deal::STATUS_COMPLETING, array(
				'status' => TD_Chat_Deal::STATUS_COMPLETED, 'outcome_type' => 'completed', 'ended_at' => self::now(),
				'end_code' => 'A1', 'ended_by' => $role,
			) );
			if ( $ok ) {
				TD_Chat_Deal::system_message( $room_id, '🎉 거래가 완료되었습니다 · Giao dịch hoàn tất!' );
				self::outcome( $room_id, TD_Chat_Deal::STATUS_COMPLETED, 'A1' );
			}
		} else {
			$ok = self::move( $room_id, TD_Chat_Deal::STATUS_COMPLETING, array(
				'status' => TD_Chat_Deal::STATUS_DISPUTED, 'outcome_type' => 'disputed', 'ended_at' => self::now(),
				'end_code' => 'C2', 'ended_by' => $role,
			) );
			if ( $ok ) {
				TD_Chat_Deal::system_message( $room_id, '⚠️ ' . TD_Chat_Deal::party( $room, $role ) . '님이 완료에 이의를 제기했습니다. 운영자가 확인합니다 · Có khiếu nại, quản trị viên sẽ xem xét' );
				TD_Audit_Log::record( 'deal_dispute', 'chat_room', (int) $room_id, 'success', array( 'by' => $role ), (int) $user_id );
				self::outcome( $room_id, TD_Chat_Deal::STATUS_DISPUTED, 'C2' );
			}
		}
		return TD_Chat_Deal::get( $room_id, $user_id );
	}

	/** 도착 체크: 약속 30분 전부터. 위치("위도,경도")는 동의한 경우에만 함께 온다. */
	public static function checkin( $room_id, $user_id, $geo = '' ) {
		$p = self::participant( $room_id, $user_id );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		list( $room, $role ) = $p;
		$deal = TD_Chat_Deal::deal_row( $room_id );
		$t    = self::appointment_ts( $deal );
		if ( ! $deal || TD_Chat_Deal::STATUS_CONFIRMED !== $deal['status'] || time() < $t - self::CHECKIN_BEFORE_SEC ) {
			return TD_Response::error( 'CHECKIN_NOT_OPEN', '도착 체크는 약속 30분 전부터 할 수 있습니다.' );
		}
		if ( empty( $deal[ $role . '_checkin_at' ] ) ) {
			$geo = preg_match( '/^-?\d{1,3}\.\d{1,7},-?\d{1,3}\.\d{1,7}$/', (string) $geo ) ? (string) $geo : null;
			self::set( $room_id, array( $role . '_checkin_at' => self::now(), $role . '_checkin_geo' => $geo ) );
			TD_Chat_Deal::system_message( $room_id, '📍 ' . TD_Chat_Deal::party( $room, $role ) . '님이 약속 장소에 도착했습니다 · đã đến nơi hẹn' );
		}
		return TD_Chat_Deal::get( $room_id, $user_id );
	}

	/** 약속 1시간 전 재확인에 대한 답(갈 수 있어요 / 못 가요). */
	public static function reconfirm( $room_id, $user_id, $answer ) {
		$p = self::participant( $room_id, $user_id );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		list( $room, $role ) = $p;
		$deal   = TD_Chat_Deal::deal_row( $room_id );
		$answer = 'no' === $answer ? 'no' : 'yes';
		if ( ! $deal || TD_Chat_Deal::STATUS_CONFIRMED !== $deal['status'] || empty( $deal['reminder_sent_at'] ) ) {
			return TD_Response::error( 'DEAL_NOT_CONFIRMED', '재확인할 약속이 없습니다.' );
		}
		if ( empty( $deal[ $role . '_reconfirm' ] ) ) {
			self::set( $room_id, array( $role . '_reconfirm' => $answer ) );
			$who = TD_Chat_Deal::party( $room, $role );
			TD_Chat_Deal::system_message( $room_id, 'yes' === $answer
				? '👍 ' . $who . '님: 약속에 갈 수 있어요 · Tôi sẽ đến'
				: '🙏 ' . $who . '님: 약속에 못 가요. 시간을 바꾸거나 취소해 주세요 · Tôi không đến được' );
		}
		return TD_Chat_Deal::get( $room_id, $user_id );
	}

	/** 노쇼 신고를 받은 쪽의 응답: admit(인정) 또는 rebut(나도 갔어요 → 분쟁, 미반영). */
	public static function noshow_respond( $room_id, $user_id, $answer ) {
		$p = self::participant( $room_id, $user_id );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		list( $room, $role ) = $p;
		$deal = TD_Chat_Deal::deal_row( $room_id );
		if ( ! $deal || 'B7' !== $deal['end_code'] || 'pending' !== $deal['noshow_verdict'] || $deal['noshow_reporter'] === $role ) {
			return TD_Response::error( 'NOSHOW_NOT_PENDING', '응답할 신고가 없습니다.' );
		}
		$admit = 'admit' === $answer;
		self::set( $room_id, array( 'noshow_verdict' => $admit ? 'confirmed' : 'disputed', 'fault_role' => $admit ? $role : null ) );
		TD_Audit_Log::record( 'deal_noshow_respond', 'chat_room', (int) $room_id, 'success', array( 'answer' => $admit ? 'admit' : 'rebut' ), (int) $user_id );
		return TD_Chat_Deal::get( $room_id, $user_id );
	}

	/** C3: 완료된 거래의 문제 신고. 상대에게는 보이지 않고 운영자 화면·감사 로그에만 남는다. */
	public static function report_problem( $room_id, $user_id, $reason ) {
		$p = self::participant( $room_id, $user_id );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		list( $room, $role ) = $p;
		$deal   = TD_Chat_Deal::deal_row( $room_id );
		$flags  = self::flags( $deal, $room, $role );
		$reason = sanitize_key( (string) $reason );
		if ( ! $flags['can_report_problem'] ) {
			return TD_Response::error( 'PROBLEM_NOT_ALLOWED', '문제 신고는 거래 완료 후 7일 안에 한 번만 할 수 있습니다.' );
		}
		if ( ! isset( self::PROBLEM_REASONS[ $reason ] ) ) {
			return TD_Response::error( 'VALIDATION_ERROR', '신고 사유를 선택해주세요.', array( 'field' => 'reason' ) );
		}
		self::set( $room_id, array( 'end_code' => 'C3', 'problem_role' => $role, 'problem_reason' => $reason ) );
		TD_Audit_Log::record( 'deal_problem_report', 'chat_room', (int) $room_id, 'success', array( 'reason' => $reason, 'by' => $role ), (int) $user_id );
		return TD_Chat_Deal::get( $room_id, $user_id );
	}

	/**
	 * 약속 전에 닫힌 방(B1)을 이 사람이 다시 열 수 있는지: 직접 나간 사람,
	 * 또는 14일 무대화로 자동 종료된 방의 참여자. 상대가 나간 방은 남은 사람이 다시 열지 못한다.
	 */
	public static function can_resume( $deal, $role ) {
		return $deal && TD_Chat_Deal::STATUS_ENDED === $deal['status'] && 'B1' === ( $deal['end_code'] ?? '' )
			&& in_array( (string) ( $deal['ended_by'] ?? '' ), array( (string) $role, 'system' ), true );
	}

	/** 재입장: 직접 나간 사람이 방에 다시 들어오면 안내를 남긴다(나간 뒤 한 번만). 거래는 메시지를 보낼 때 다시 시작된다. */
	public static function reenter( $room_id, $user_id ) {
		global $wpdb;
		$p = self::participant( $room_id, $user_id );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		list( $room, $role ) = $p;
		$deal = TD_Chat_Deal::deal_row( $room_id );
		if ( $deal && self::can_resume( $deal, $role ) && $role === $deal['ended_by'] && ! empty( $deal['ended_at'] ) ) {
			$text  = TD_Chat_Deal::party( $room, $role ) . '님이 다시 입장했습니다 · ' . TD_Chat_Deal::party_vi( $role, $room ) . ' đã quay lại';
			$table = TD_DB::chat_messages();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
			$posted = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE room_id = %d AND type = 'system' AND content = %s AND created_at >= %s LIMIT 1", $room_id, $text, $deal['ended_at'] ) );
			if ( ! $posted ) {
				TD_Chat_Deal::system_message( $room_id, $text );
			}
		}
		return TD_Chat_Deal::get( $room_id, $user_id );
	}

	/**
	 * 나간 방에서 메시지를 보내면 거래를 다시 시작한다(B1 → none). TD_Chat::send 가 메시지를 저장하기 전에 부른다.
	 * 대화 시작 안내가 보낸 메시지보다 앞에 놓이고, 나가기 버튼이 다시 보인다.
	 */
	public static function resume_on_message( array $room, $user_id ) {
		$room_id = (int) $room['id'];
		$role    = TD_Chat_Deal::role_of( $room, (int) $user_id );
		$deal    = TD_Chat_Deal::deal_row( $room_id );
		if ( ! $role || ! self::can_resume( $deal, $role ) ) {
			return false;
		}
		$ok = self::move( $room_id, TD_Chat_Deal::STATUS_ENDED, array(
			'status' => TD_Chat_Deal::STATUS_NONE, 'outcome_type' => null, 'end_code' => null, 'end_reason' => null,
			'ended_by' => null, 'ended_at' => null, 'fault_role' => null, 'survey_reminded_at' => null,
		) );
		if ( ! $ok ) {
			return false;
		}
		// 이전 나가기 설문은 지운다(다시 나갈 때 새로 받는다).
		TD_Deal_Survey::reopen( $room_id );
		TD_Chat_Deal::system_message( $room_id, TD_Chat_Deal::party( $room, $role ) . '님이 대화를 다시 시작했습니다 · ' . TD_Chat_Deal::party_vi( $role, $room ) . ' đã bắt đầu lại cuộc trò chuyện' );
		TD_Audit_Log::record( 'deal_resume', 'chat_room', $room_id, 'success', array( 'by' => $role ), (int) $user_id );
		return true;
	}

	/** 나가기: 완료·취소 후에는 방을 종료(ended)하고, 제안 전이면 B1로 닫는다(메시지를 보내거나 다시 제안하면 재개). */
	public static function leave( $room_id, $user_id ) {
		global $wpdb;
		$p = self::participant( $room_id, $user_id );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		list( $room, $role ) = $p;
		$deal   = TD_Chat_Deal::deal_row( $room_id );
		$status = $deal ? $deal['status'] : TD_Chat_Deal::STATUS_NONE;
		$who    = TD_Chat_Deal::party( $room, $role );
		if ( TD_Chat_Deal::STATUS_NONE === $status ) {
			$fields = array( 'status' => TD_Chat_Deal::STATUS_ENDED, 'outcome_type' => 'no_deal', 'end_code' => 'B1', 'ended_by' => $role, 'ended_at' => self::now() );
			if ( $deal ) {
				self::set( $room_id, $fields );
			} else {
				$wpdb->insert( TD_DB::chat_deals(), $fields + array( 'room_id' => (int) $room_id, 'created_at' => self::now(), 'updated_at' => self::now() ) );
			}
			TD_Chat_Deal::system_message( $room_id, '👋 ' . $who . '님이 나갔습니다 · đã rời đi' );
			do_action( 'todaydeal_deal_ended', (int) $room_id, array( 'outcome' => 'no_deal', 'by' => $role, 'end_code' => 'B1' ) );
			return TD_Chat_Deal::get( $room_id, $user_id );
		}
		if ( ! in_array( $status, array( TD_Chat_Deal::STATUS_CANCELLED, TD_Chat_Deal::STATUS_COMPLETED ), true ) ) {
			return TD_Response::error( 'DEAL_NOT_ENDED', '거래 종료(완료/취소) 후에 나가기할 수 있습니다.' );
		}
		if ( self::move( $room_id, $status, array( 'status' => TD_Chat_Deal::STATUS_ENDED ) ) ) {
			TD_Chat_Deal::system_message( $room_id, '👋 ' . $who . '님이 나갔습니다. 거래 종료 · đã rời đi' );
			do_action( 'todaydeal_deal_ended', (int) $room_id, array(
				'outcome' => $deal['outcome_type'] ?: $status, 'by' => $role, 'end_code' => $deal['end_code'],
			) );
		}
		return TD_Chat_Deal::get( $room_id, $user_id );
	}

	/* ----------------------------------------------------------
	 * 자동 처리 (딜 조회 시 + 5분 크론)
	 * -------------------------------------------------------- */

	/** 시스템에 의한 종료. 상태가 $from 일 때만 적용한다. */
	private static function auto_end( $room_id, $from, $status, $outcome, $code, $reason, $message ) {
		$ok = self::move( $room_id, $from, array(
			'status' => $status, 'outcome_type' => $outcome, 'ended_at' => self::now(),
			'end_code' => $code, 'end_reason' => $reason, 'ended_by' => 'system',
		) );
		if ( $ok ) {
			TD_Chat_Deal::system_message( $room_id, $message );
			TD_Audit_Log::record( 'deal_auto_end', 'chat_room', (int) $room_id, 'success', array( 'end_code' => $code, 'from' => $from ), 0 );
			self::outcome( $room_id, $status, $code );
		}
		return $ok;
	}

	/** 한 방의 딜에 약속 시간 기준 자동 처리를 적용한다(멱등). */
	public static function tick_room( array $room ) {
		global $wpdb;
		$room_id = (int) $room['id'];
		$deal    = TD_Chat_Deal::deal_row( $room_id );
		if ( ! $deal ) {
			return;
		}
		$t     = self::appointment_ts( $deal );
		$now   = time();
		$table = TD_DB::chat_deals();
		switch ( $deal['status'] ) {
			case TD_Chat_Deal::STATUS_AWAITING:
				if ( self::listing_closed( $room ) ) {
					self::auto_end( $room_id, 'awaiting', 'cancelled', 'cancelled', 'B2', 'listing_closed', '📪 거래글이 마감되어 제안이 종료되었습니다 · Tin đã đóng, đề xuất kết thúc' );
				} elseif ( $t && $now >= $t ) {
					self::auto_end( $room_id, 'awaiting', 'cancelled', 'cancelled', 'B3', 'expired', '⌛ 약속 시간까지 확정되지 않아 제안이 만료되었습니다 · Đề xuất đã hết hạn' );
				}
				break;
			case TD_Chat_Deal::STATUS_CONFIRMED:
				if ( $t && $now >= $t + self::UNKNOWN_AFTER_SEC ) {
					self::auto_end( $room_id, 'confirmed', 'cancelled', 'unknown', 'C5', 'no_action', '⌛ 약속 후 72시간 동안 결과가 확인되지 않아 거래를 종료했습니다 · Kết thúc, chưa rõ kết quả' );
				} elseif ( $t && empty( $deal['reminder_sent_at'] ) && $now >= $t - self::REMIND_BEFORE_SEC && $now < $t ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
					$sent = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET reminder_sent_at = %s WHERE room_id = %d AND reminder_sent_at IS NULL", self::now(), $room_id ) );
					if ( $sent ) {
						$when = str_replace( 'T', ' ', (string) $deal['time_local'] ) . ( $deal['time_tz'] ? ' ' . $deal['time_tz'] : '' );
						TD_Chat_Deal::system_message( $room_id, '⏰ 약속 1시간 전입니다 (' . $when . '). 갈 수 있는지 알려 주세요 · Còn 1 giờ nữa đến giờ hẹn, bạn có đến được không?' );
					}
				}
				break;
			case TD_Chat_Deal::STATUS_COMPLETING:
				if ( $now >= self::ts( $deal['complete_requested_at'] ) + self::COMPLETE_AUTO_SEC ) {
					self::auto_end( $room_id, 'completing', 'completed', 'completed', 'C1', 'no_reply', '🎉 상대방 응답이 없어 거래가 완료 처리되었습니다 · Tự động hoàn tất' );
				}
				break;
		}
		// 노쇼 신고 후 48시간 무응답: 신고자에게 도착 체크가 있으면 확정, 없으면 추정(절반 가중).
		if ( 'B7' === $deal['end_code'] && 'pending' === $deal['noshow_verdict'] && $now >= self::ts( $deal['noshow_reported_at'] ) + self::NOSHOW_REPLY_SEC ) {
			$reporter = $deal['noshow_reporter'];
			$verdict  = empty( $deal[ $reporter . '_checkin_at' ] ) ? 'presumed' : 'confirmed';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET noshow_verdict = %s, fault_role = %s, updated_at = %s WHERE room_id = %d AND noshow_verdict = 'pending'", $verdict, self::other( $reporter ), self::now(), $room_id ) );
		}
		TD_Deal_Survey::tick( $room, $deal );
	}

	/** 5분 크론: 진행 중·최근 종료 딜을 훑고, 제안 없이 14일 멈춘 대화를 B1로 닫는다. */
	public static function run() {
		global $wpdb;
		$deals = TD_DB::chat_deals();
		$rooms = TD_DB::chat_rooms();
		$since = gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT room_id FROM {$deals} WHERE status IN ('awaiting','confirmed','completing') OR noshow_verdict = 'pending' OR ended_at >= %s LIMIT 500", $since ) );
		foreach ( (array) $ids as $room_id ) {
			$room = TD_Chat_Deal::room( (int) $room_id );
			if ( $room ) {
				self::tick_room( $room );
			}
		}
		$idle = gmdate( 'Y-m-d H:i:s', time() - self::IDLE_CLOSE_SEC );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal tables.
		$stale = $wpdb->get_col( $wpdb->prepare( "SELECT r.id FROM {$rooms} r LEFT JOIN {$deals} d ON d.room_id = r.id WHERE d.room_id IS NULL AND r.updated_at < %s LIMIT 200", $idle ) );
		foreach ( (array) $stale as $room_id ) {
			$wpdb->insert( $deals, array(
				'room_id' => (int) $room_id, 'status' => TD_Chat_Deal::STATUS_ENDED, 'outcome_type' => 'no_deal', 'end_code' => 'B1',
				'end_reason' => 'idle', 'ended_by' => 'system', 'ended_at' => self::now(), 'created_at' => self::now(), 'updated_at' => self::now(),
			) );
		}
	}

	/* ----------------------------------------------------------
	 * 노쇼·연락두절 판단과 제재
	 * -------------------------------------------------------- */

	/**
	 * 연락두절 신호: 약속 2시간 전 ~ 약속 30분 후 사이, 상대($silent_role)의 마지막 메시지 이후
	 * 내가 2번 이상 보냈는데 답이 없는 경우.
	 */
	public static function contact_lost( array $room, array $deal, $silent_role ) {
		global $wpdb;
		$t = self::appointment_ts( $deal );
		if ( ! $t ) {
			return false;
		}
		$table  = TD_DB::chat_messages();
		$from   = gmdate( 'Y-m-d H:i:s', $t - self::CONTACT_BEFORE_SEC );
		$to     = gmdate( 'Y-m-d H:i:s', min( time(), $t + self::CONTACT_AFTER_SEC ) );
		$silent = (int) $room[ $silent_role . '_user_id' ];
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
		$senders = $wpdb->get_col( $wpdb->prepare( "SELECT sender_user_id FROM {$table} WHERE room_id = %d AND sender_user_id IS NOT NULL AND created_at >= %s AND created_at <= %s ORDER BY id ASC", $room['id'], $from, $to ) );
		$unanswered = 0;
		foreach ( (array) $senders as $sender ) {
			$unanswered = ( (int) $sender === $silent ) ? 0 : $unanswered + 1;
		}
		return $unanswered >= 2;
	}

	/** 최근 90일 노쇼 점수: 서로 다른 상대별로 확정 1점, 추정 0.5점(상대당 최댓값). */
	public static function noshow_points( $user_id ) {
		global $wpdb;
		$deals = TD_DB::chat_deals();
		$rooms = TD_DB::chat_rooms();
		$since = gmdate( 'Y-m-d H:i:s', time() - self::NOSHOW_WINDOW_DAYS * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal tables.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT d.noshow_verdict, d.fault_role, r.owner_user_id, r.counterpart_user_id FROM {$deals} d JOIN {$rooms} r ON r.id = d.room_id
			 WHERE d.end_code = 'B7' AND d.noshow_verdict IN ('confirmed','presumed') AND d.ended_at >= %s
			 AND ( ( d.fault_role = 'owner' AND r.owner_user_id = %d ) OR ( d.fault_role = 'counterpart' AND r.counterpart_user_id = %d ) )",
			$since, $user_id, $user_id
		), ARRAY_A );
		$by_other = array();
		foreach ( (array) $rows as $row ) {
			$other = 'owner' === $row['fault_role'] ? (int) $row['counterpart_user_id'] : (int) $row['owner_user_id'];
			$by_other[ $other ] = max( $by_other[ $other ] ?? 0, 'confirmed' === $row['noshow_verdict'] ? 1 : 0.5 );
		}
		return array_sum( $by_other );
	}

	/**
	 * 노쇼 누적 제재. $level 'restrict' = 약속 잡기(2점 이상), 'suspend' = 새 대화 시작(3점 이상).
	 * 90일 창이라 시간이 지나면 자동으로 풀린다. 관리자(edit_others_posts)는 제외.
	 * @return true|WP_Error
	 */
	public static function restriction( $user_id, $level = 'restrict' ) {
		if ( user_can( $user_id, 'edit_others_posts' ) ) {
			return true;
		}
		$points = self::noshow_points( (int) $user_id );
		if ( $points >= ( 'suspend' === $level ? self::SUSPEND_AT : self::RESTRICT_AT ) ) {
			return TD_Response::error( 'DEAL_RESTRICTED', '최근 약속 불이행(노쇼) 기록이 누적되어 이용이 제한되었습니다. 이의가 있으면 운영자에게 문의해주세요. · Tài khoản bị hạn chế do không đến hẹn nhiều lần.' );
		}
		return true;
	}

	/** 운영자 노쇼 판정(이의 처리): confirmed = 노쇼 확정, cleared = 기록 해제. */
	public static function admin_noshow( $room_id, $verdict, $admin_id ) {
		$deal = TD_Chat_Deal::deal_row( (int) $room_id );
		if ( ! $deal || 'B7' !== $deal['end_code'] || ! in_array( $verdict, array( 'confirmed', 'cleared' ), true ) ) {
			return TD_Response::error( 'VALIDATION_ERROR', '노쇼 신고가 있는 거래만 판정할 수 있습니다.' );
		}
		self::set( $room_id, array(
			'noshow_verdict' => $verdict,
			'fault_role'     => 'confirmed' === $verdict ? self::other( $deal['noshow_reporter'] ) : null,
		) );
		TD_Audit_Log::record( 'deal_admin_noshow', 'chat_room', (int) $room_id, 'success', array( 'from' => $deal['noshow_verdict'], 'to' => $verdict ), (int) $admin_id );
		return true;
	}
}
