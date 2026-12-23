<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 채팅 내 거래(딜) 확정 워크플로우.
 *
 * 상태: none(미제안) → awaiting(거래 대기중, 한쪽 확정) → confirmed(거래 예약 확정, 양쪽 확정)
 *      → cancelled(거래 취소) | completed(거래 완료) → ended(나가기로 거래 완전 종료).
 * 시간·장소 제안/수정 시 awaiting으로 되돌려 상대방 확인을 다시 받고,
 * 양측 확정이면 예약 확정이 된다. 거래시간이 지나면 완료/취소가 활성화된다.
 * 완료·취소 후 나가기하면 종료(ended)되고 평점 설문 후크를 발생시킨다(설문 UI는 추후).
 */
class TD_Chat_Deal {

	const STATUS_NONE      = 'none';      // 미제안
	const STATUS_AWAITING  = 'awaiting';  // 한쪽 확정, 상대방 확인 대기
	const STATUS_CONFIRMED = 'confirmed'; // 양쪽 확정(예약 확정)
	const STATUS_CANCELLED = 'cancelled'; // 거래 취소
	const STATUS_COMPLETED = 'completed'; // 거래 완료
	const STATUS_ENDED     = 'ended';     // 나가기 → 완전 종료
	// v0.11.0: 완료는 "요청 → 상대 확인/이의" 2단계. 종료 요건·자동 처리는 TD_Deal_Lifecycle 참고.
	const STATUS_COMPLETING = 'completing'; // 한쪽이 완료 요청, 상대 확인 대기
	const STATUS_DISPUTED   = 'disputed';   // 완료에 이의(거래 안 했어요) → 운영자 검토

	/** 참여자만 조회. 거래 상태와 현재 사용자 기준 가능한 동작(플래그)을 함께 반환. */
	public static function get( $room_id, $user_id ) {
		$room = self::room( $room_id );
		if ( ! $room ) {
			return TD_Response::error( 'CHAT_ROOM_NOT_FOUND', '채팅방을 찾을 수 없습니다.' );
		}
		$role = self::role_of( $room, $user_id );
		if ( ! $role ) {
			return TD_Response::error( 'FORBIDDEN', '이 채팅방의 참여자만 접근할 수 있습니다.' );
		}
		TD_Deal_Lifecycle::tick_room( $room ); // 약속 시간 기준 자동 처리(리마인드·만료·자동 확정)를 조회 시에도 반영.
		return self::to_response( self::deal_row( $room_id ), $room, $role );
	}

	/** 시간·장소 제안(또는 변경). 새 값으로 재제안하면 awaiting으로 되돌려 상대방 확인을 다시 받는다. */
	public static function propose( $room_id, $user_id, $place, $time_local ) {
		$room = self::room_checked( $room_id, $user_id );
		if ( is_wp_error( $room ) ) {
			return $room;
		}
		$role   = self::role_of( $room, $user_id );
		$place  = trim( sanitize_textarea_field( (string) $place ) );
		$time_local = trim( sanitize_text_field( (string) $time_local ) );
		if ( '' === $place ) {
			return TD_Response::error( 'VALIDATION_ERROR', '약속 장소를 입력해주세요.' );
		}
		$time_gmt = self::parse_time_gmt( $room, $time_local );
		if ( ! $time_gmt ) {
			return TD_Response::error( 'VALIDATION_ERROR', '약속 시간 형식이 올바르지 않습니다. (YYYY-MM-DDTHH:MM)', array( 'field' => 'time' ) );
		}
		if ( strtotime( $time_gmt . ' UTC' ) <= time() ) {
			return TD_Response::error( 'VALIDATION_ERROR', '약속 시간은 현재보다 이후여야 합니다.', array( 'field' => 'time' ) );
		}
		$tz_label = self::timezone_label( $room );
		$now      = current_time( 'mysql', true );
		$deal     = self::deal_row( $room_id );
		if ( $deal && ! TD_Deal_Lifecycle::can_propose( $deal ) ) {
			return TD_Response::error( 'DEAL_NOT_ACTIVE', '이미 종료된 거래입니다.' );
		}
		$restricted = TD_Deal_Lifecycle::restriction( $user_id );
		if ( is_wp_error( $restricted ) ) {
			return $restricted;
		}
		if ( $deal ) {
			// 나간 방(B1)을 다시 여는 제안이면 나가기 설문을 지운다(이 거래의 종료 설문을 새로 받는다).
			if ( 'B1' === ( $deal['end_code'] ?? '' ) ) {
				TD_Deal_Survey::reopen( $room_id );
			}
			self::deal_db()->update( TD_DB::chat_deals(), array(
				'status' => self::STATUS_AWAITING, 'place' => $place, 'time_local' => $time_local,
				'time_gmt' => $time_gmt, 'time_tz' => $tz_label, 'confirm_role' => $role, 'updated_at' => $now,
				// 시간·장소가 바뀌면 이전 약속에 매인 기록(재확인·도착·종료 코드)을 비운다.
				'confirmed_at' => null, 'outcome_type' => null, 'ended_at' => null, 'end_code' => null, 'end_reason' => null,
				'ended_by' => null, 'fault_role' => null, 'reminder_sent_at' => null,
				'owner_reconfirm' => null, 'counterpart_reconfirm' => null,
				'owner_checkin_at' => null, 'counterpart_checkin_at' => null, 'owner_checkin_geo' => null, 'counterpart_checkin_geo' => null,
			), array( 'room_id' => $room_id ) );
		} else {
			self::deal_db()->insert( TD_DB::chat_deals(), array(
				'room_id' => $room_id, 'status' => self::STATUS_AWAITING, 'place' => $place,
				'time_local' => $time_local, 'time_gmt' => $time_gmt, 'time_tz' => $tz_label,
				'confirm_role' => $role, 'created_at' => $now, 'updated_at' => $now,
			) );
		}
		self::system_message( $room_id, '📋 ' . self::party( $room, $role ) . '님이 거래를 제안했습니다 · ' . self::party_vi( $role, $room ) . ' đã đề xuất', $time_local . ' · ' . $place );
		return self::get( $room_id, $user_id );
	}

	/** 상대방 제안 확정. 제안자 자신이면 무시하고 현재 상태 반환. */
	public static function confirm( $room_id, $user_id ) {
		$room = self::room_checked( $room_id, $user_id );
		if ( is_wp_error( $room ) ) {
			return $room;
		}
		$role = self::role_of( $room, $user_id );
		$deal = self::deal_row( $room_id );
		if ( ! $deal || self::STATUS_AWAITING !== $deal['status'] ) {
			return TD_Response::error( 'DEAL_NOT_PROPOSED', '확정할 거래 제안이 없습니다.' );
		}
		if ( $deal['confirm_role'] === $role ) {
			return self::get( $room_id, $user_id ); // 이미 내가 제안한 대기중.
		}
		$restricted = TD_Deal_Lifecycle::restriction( $user_id );
		if ( is_wp_error( $restricted ) ) {
			return $restricted;
		}
		self::deal_db()->update( TD_DB::chat_deals(), array(
			'status' => self::STATUS_CONFIRMED, 'confirmed_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ),
		), array( 'room_id' => $room_id ) );
		self::system_message( $room_id, '✅ ' . self::party( $room, $role ) . '님이 확정! 거래 예약 확정 · Đặt lịch hoàn tất!' );
		return self::get( $room_id, $user_id );
	}

	// 취소·완료(요청/확인/이의)·도착 체크·재확인·노쇼 응답·문제 신고·나가기는 TD_Deal_Lifecycle 로 옮겼다(v0.11.0).


	/* ----------------------------------------------------------
	 * 관리자(운영자) 조치 — 참여자 검사 없이 권한(edit_others_posts)으로 판단
	 * -------------------------------------------------------- */

	/** 관리자 화면용: 대화방의 거래 행(없으면 null). */
	public static function admin_deal( $room_id ) {
		return self::deal_row( (int) $room_id );
	}

	/** 관리자 화면용 상태 라벨(한국어). */
	public static function admin_status_label( $deal, array $room ) {
		$status = $deal ? $deal['status'] : self::STATUS_NONE;
		if ( self::STATUS_NONE === $status ) {
			return '약속 제안 전';
		}
		$proposer = ( $deal && $deal['confirm_role'] ) ? self::party( $room, $deal['confirm_role'] ) : '';
		return self::status_label( $status, $proposer )['ko'];
	}

	/**
	 * 운영자 강제 조치. cancel = 대기·확정 → 취소, complete = 대기·확정 → 완료(약속 시간 무관).
	 * 대화창에 운영자 안내 메시지를 남기고 감사 로그에 기록한다.
	 */
	public static function admin_action( $room_id, $action, $admin_id, $reason = '' ) {
		global $wpdb;
		$room = self::room( (int) $room_id );
		if ( ! $room ) {
			return TD_Response::error( 'CHAT_ROOM_NOT_FOUND', '채팅방을 찾을 수 없습니다.' );
		}
		$deal = self::deal_row( (int) $room_id );
		if ( ! $deal || ! in_array( $deal['status'], array( self::STATUS_AWAITING, self::STATUS_CONFIRMED, self::STATUS_COMPLETING, self::STATUS_DISPUTED ), true ) ) {
			return TD_Response::error( 'DEAL_NOT_ACTIVE', '진행 중인 약속(확인 대기·예약 확정·완료 확인 대기·이의 접수)만 조치할 수 있습니다.' );
		}
		$now    = current_time( 'mysql', true );
		$reason = trim( wp_strip_all_tags( (string) $reason ) );
		$suffix = '' !== $reason ? ' (사유 · Lý do: ' . mb_substr( $reason, 0, 200 ) . ')' : '';
		if ( 'cancel' === $action ) {
			$status = self::STATUS_CANCELLED;
			$msg    = '🛡️ 운영자가 거래를 취소했습니다 · Quản trị viên đã hủy giao dịch' . $suffix;
		} elseif ( 'complete' === $action ) {
			$status = self::STATUS_COMPLETED;
			$msg    = '🛡️ 운영자가 거래를 완료 처리했습니다 · Quản trị viên đã xác nhận hoàn tất' . $suffix;
		} else {
			return TD_Response::error( 'VALIDATION_ERROR', '알 수 없는 조치입니다.' );
		}
		$wpdb->update( TD_DB::chat_deals(), array(
			'status' => $status, 'outcome_type' => $status, 'ended_at' => $now, 'updated_at' => $now,
			// B8 운영자 취소 / C4 운영자 강제 완료: 설문·평점 미반영.
			'end_code' => self::STATUS_CANCELLED === $status ? 'B8' : 'C4', 'ended_by' => 'admin',
		), array( 'room_id' => (int) $room_id ) );
		self::system_message( (int) $room_id, $msg );
		TD_Audit_Log::record( 'deal_admin_' . $action, 'chat_room', (int) $room_id, 'success', array(
			'listing_id' => (int) $room['listing_id'], 'from' => $deal['status'], 'to' => $status, 'reason' => $reason,
		), (int) $admin_id );
		do_action( 'todaydeal_deal_outcome', (int) $room_id, $status );
		return true;
	}

	/* ----------------------------------------------------------
	 * internals
	 * -------------------------------------------------------- */

	public static function room( $room_id ) {
		global $wpdb;
		$table = TD_DB::chat_rooms();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $room_id ), ARRAY_A );
	}

	public static function room_checked( $room_id, $user_id ) {
		$room = self::room( $room_id );
		if ( ! $room ) {
			return TD_Response::error( 'CHAT_ROOM_NOT_FOUND', '채팅방을 찾을 수 없습니다.' );
		}
		if ( ! self::role_of( $room, $user_id ) ) {
			return TD_Response::error( 'FORBIDDEN', '이 채팅방의 참여자만 접근할 수 있습니다.' );
		}
		$post = get_post( (int) $room['listing_id'] );
		$closed = ! $post || 'trash' === $post->post_status
			|| ! in_array( get_post_meta( (int) $room['listing_id'], TD_Post_Type::META_STATUS, true ), TD_Listings::ACTIVE_STATUSES, true );
		if ( $closed ) {
			return TD_Response::error( 'CHAT_ROOM_CLOSED', '거래가 종료된 글입니다.' );
		}
		return $room;
	}

	public static function deal_db() {
		global $wpdb;
		return $wpdb;
	}

	public static function deal_row( $room_id ) {
		global $wpdb;
		$table = TD_DB::chat_deals();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE room_id = %d", $room_id ), ARRAY_A );
	}

	public static function role_of( array $room, $user_id ) {
		if ( (int) $room['owner_user_id'] === $user_id ) {
			return 'owner';
		}
		return (int) $room['counterpart_user_id'] === $user_id ? 'counterpart' : '';
	}

	/** "YYYY-MM-DDTHH:MM" 로컬 문자열을 리스팅 도시 시간대로 UTC DATETIME 변환. */
	private static function parse_time_gmt( array $room, $time_local ) {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/', $time_local, $m ) ) {
			return null;
		}
		$tz = self::timezone( $room );
		$dt = new DateTime( sprintf( '%s-%s-%s %s:%s', $m[1], $m[2], $m[3], $m[4], $m[5] ), $tz );
		$dt->setTimezone( new DateTimeZone( 'UTC' ) );
		return $dt->format( 'Y-m-d H:i:s' );
	}

	public static function timezone( array $room ) {
		$listing = TD_Listings::to_response( (int) $room['listing_id'] );
		if ( ! is_wp_error( $listing ) && ! empty( $listing['location']['city'] ) ) {
			return TD_Listings::city_timezone( $listing['location']['city'] )['timezone'];
		}
		return wp_timezone();
	}

	private static function timezone_label( array $room ) {
		$listing = TD_Listings::to_response( (int) $room['listing_id'] );
		if ( ! is_wp_error( $listing ) && ! empty( $listing['location']['city'] ) ) {
			return TD_Listings::city_timezone( $listing['location']['city'] )['label'];
		}
		return wp_timezone_string();
	}

	public static function time_passed( array $deal ) {
		return ! empty( $deal['time_gmt'] ) && time() >= strtotime( $deal['time_gmt'] . ' UTC' );
	}

	/** 약속 시간 간격(분). */
	const TIME_STEP_MIN = 10;

	/**
	 * 약속잡기 기본 시간(거래 도시 현지 시간, datetime-local 형식).
	 * 06:00~20:59 → 지금부터 2시간 뒤를 10분 단위로 내림 (예: 19:45 → 21:40).
	 * 21:00~05:59 → 다음 아침 06:00 (00:00~05:59면 같은 날 06:00).
	 */
	private static function default_time_local( array $room ) {
		$now = new DateTime( 'now', self::timezone( $room ) );
		$h   = (int) $now->format( 'G' );
		if ( $h >= 6 && $h < 21 ) {
			$t = clone $now;
			$t->modify( '+2 hours' );
			$m = (int) $t->format( 'i' );
			$t->setTime( (int) $t->format( 'G' ), $m - ( $m % self::TIME_STEP_MIN ) );
			return $t->format( 'Y-m-d\TH:i' );
		}
		$t = clone $now;
		if ( $h >= 21 ) {
			$t->modify( '+1 day' );
		}
		$t->setTime( 6, 0 );
		return $t->format( 'Y-m-d\TH:i' );
	}

	/** 고를 수 있는 가장 이른 시간: 지금을 10분 단위로 올림(도시 현지 시간). 10분 간격 입력의 기준점이 된다. */
	private static function min_time_local( array $room ) {
		$t = new DateTime( 'now', self::timezone( $room ) );
		$m = (int) $t->format( 'i' );
		$t->setTime( (int) $t->format( 'G' ), $m - ( $m % self::TIME_STEP_MIN ) + self::TIME_STEP_MIN );
		return $t->format( 'Y-m-d\TH:i' );
	}

	/** 약속잡기 기본 장소: 거래글의 거래 장소(거점/지정 장소명). 없으면 예전 필드 preferred_place. */
	private static function default_place( array $listing ) {
		if ( ! empty( $listing['location']['place_name'] ) ) {
			return (string) $listing['location']['place_name'];
		}
		return ! empty( $listing['preferred_place'] ) ? (string) $listing['preferred_place'] : '';
	}

	public static function system_message( $room_id, $content ) {
		global $wpdb;
		$wpdb->insert( TD_DB::chat_messages(), array(
			'room_id' => $room_id, 'sender_user_id' => null, 'type' => 'system',
			'content' => $content, 'created_at' => current_time( 'mysql', true ),
		) );
		$mid = (int) $wpdb->insert_id;
		if ( $mid ) {
			$wpdb->update( TD_DB::chat_rooms(), array( 'last_message_id' => $mid, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $room_id ) );
		}
	}

	/* ---- bilingual copy ---- */

	public static function party( array $room, $role ) {
		$sells = 'sell' === $room['listing_type'];
		return ( ( 'owner' === $role ) === $sells ) ? '판매자' : '구매자';
	}

	public static function party_vi( $role, array $room ) {
		return ( '판매자' === self::party( $room, $role ) ) ? 'Người bán' : 'Người mua';
	}

	private static function status_label( $status, $proposer_name ) {
		switch ( $status ) {
			case self::STATUS_AWAITING:
				return array( 'ko' => $proposer_name . '님의 제안 · 상대 확인 대기', 'vi' => 'Đang chờ xác nhận' );
			case self::STATUS_CONFIRMED:
				return array( 'ko' => '거래 예약 확정', 'vi' => 'Đã xác nhận đặt lịch' );
			case self::STATUS_CANCELLED:
				return array( 'ko' => '거래 취소됨', 'vi' => 'Giao dịch đã hủy' );
			case self::STATUS_COMPLETED:
				return array( 'ko' => '거래 완료', 'vi' => 'Giao dịch hoàn tất' );
			case self::STATUS_COMPLETING:
				return array( 'ko' => '완료 확인 대기', 'vi' => 'Chờ xác nhận hoàn tất' );
			case self::STATUS_DISPUTED:
				return array( 'ko' => '이의 접수 · 운영자 검토 중', 'vi' => 'Đang được xem xét' );
			case self::STATUS_ENDED:
				return array( 'ko' => '거래 종료됨', 'vi' => 'Giao dịch đã kết thúc' );
		}
		return array( 'ko' => '', 'vi' => '' );
	}

	private static function to_response( $deal, array $room, $role ) {
		$status = $deal ? $deal['status'] : self::STATUS_NONE;
		$other_role = 'owner' === $role ? 'counterpart' : 'owner';
		$other = TD_Users::public_profile( (int) $room[ $other_role . '_user_id' ] );
		$other_name = is_wp_error( $other ) ? '상대방' : $other['nickname'];
		$proposer = ( $deal && $deal['confirm_role'] ) ? ( ( $deal['confirm_role'] === $role ) ? '나' : $other_name ) : '';
		$labels = self::status_label( $status, $proposer );
		$listing = TD_Listings::to_response( (int) $room['listing_id'] );
		$default_place = ! is_wp_error( $listing ) ? self::default_place( $listing ) : '';
		$default_time  = self::default_time_local( $room );
		$min_time      = self::min_time_local( $room );
		return array(
			'room_id' => (int) $room['id'],
			'status' => $status,
			'status_label' => $labels,
			'place' => $deal ? $deal['place'] : null,
			'time_local' => $deal ? $deal['time_local'] : null,
			'time_tz' => $deal ? $deal['time_tz'] : null,
			'confirm_role' => $deal ? $deal['confirm_role'] : null,
			'my_role' => $role,
			'is_proposer' => $role !== '' && $deal && $deal['confirm_role'] === $role,
			'time_passed' => $deal ? self::time_passed( $deal ) : false,
			'outcome_type' => $deal ? $deal['outcome_type'] : null,
			'default_place' => $default_place,
			'default_time' => $default_time,
			'min_time' => $min_time,
			'can_confirm' => self::STATUS_AWAITING === $status && $deal['confirm_role'] !== $role,
		) + TD_Deal_Lifecycle::flags( $deal, $room, $role );
	}
}

