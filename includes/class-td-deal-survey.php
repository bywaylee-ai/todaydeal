<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 딜 종료 설문 (v0.11.0). 종료 유형별 3문항, 방(=딜)당 사용자 1회.
 *
 *  normal   정상 완료(A1, C1, C3의 신고하지 않은 쪽): 만족도 · 약속 시간 준수 · (구매자) 설명 일치 / (판매자) 소통·매너
 *  nodeal   미거래 종료(B3~B7): 사유(선택형) · 대화 매너 · 다시 거래할 의향
 *  abnormal 비정상 완료(C2, C3의 신고한 쪽): 문제(선택형) · 문제의 정도 · 상대의 대응 태도
 *
 * 점수는 1~5 버튼, 기본값 3, 5점이 항상 좋은 쪽. 직접 고른 문항은 touched 비트(q1=1, q2=2, q3=4)로 남긴다.
 * 응답은 상대에게 보이지 않는다. 양쪽이 모두 내거나 종료 7일이 지나면 공개(revealed_at) 처리하고,
 * 그때 normal 의 q1(직접 고른 것만)이 프로필 평균 별점에 반영된다(C1은 가중치 50%).
 */
class TD_Deal_Survey {

	const WINDOW_SEC = 604800; // 종료 후 7일까지 응답
	const REMIND_SEC = 86400;  // 종료 24시간 뒤 1회 안내

	const SCALES = array(
		'overall'  => array(
			array( '이번 거래는 전체적으로 어떠셨나요?', 'Bạn đánh giá chung về giao dịch này thế nào?' ),
			array( '매우 불만', 'Rất không hài lòng' ), array( '불만', 'Không hài lòng' ), array( '보통', 'Bình thường' ), array( '만족', 'Hài lòng' ), array( '매우 만족', 'Rất hài lòng' ),
		),
		'punctual' => array(
			array( '상대방은 약속 시간을 지켰나요?', 'Bên kia có đúng giờ hẹn không?' ),
			array( '20분 넘게 늦음', 'Trễ hơn 20 phút' ), array( '10~20분 늦음', 'Trễ 10–20 phút' ), array( '10분 이내 늦음', 'Trễ dưới 10 phút' ), array( '정시 도착', 'Đúng giờ' ), array( '먼저 와 있었음', 'Đến trước' ),
		),
		'match'    => array(
			array( '물건·서비스가 설명과 같았나요?', 'Hàng/dịch vụ có đúng như mô tả không?' ),
			array( '전혀 다름', 'Khác hoàn toàn' ), array( '많이 다름', 'Khác nhiều' ), array( '대체로 같음', 'Gần giống' ), array( '거의 같음', 'Hầu như giống' ), array( '설명 그대로', 'Đúng như mô tả' ),
		),
		'manner'   => array(
			array( '상대방의 소통·매너는 어땠나요?', 'Cách trao đổi của bên kia thế nào?' ),
			array( '무례함', 'Thô lỗ' ), array( '불편함', 'Khó chịu' ), array( '보통', 'Bình thường' ), array( '친절함', 'Thân thiện' ), array( '매우 친절함', 'Rất thân thiện' ),
		),
		'again'    => array(
			array( '이 상대와 다시 거래할 의향이 있나요?', 'Bạn có muốn giao dịch lại với người này không?' ),
			array( '절대 안 함', 'Không bao giờ' ), array( '꺼려짐', 'Ngại' ), array( '모르겠음', 'Chưa biết' ), array( '할 수 있음', 'Có thể' ), array( '꼭 다시', 'Chắc chắn có' ),
		),
		'severity' => array(
			array( '문제는 어느 정도였나요?', 'Vấn đề nghiêm trọng đến mức nào?' ),
			array( '금전 피해 발생', 'Bị thiệt hại tiền' ), array( '큰 불편', 'Rất bất tiện' ), array( '불편했지만 거래는 됨', 'Bất tiện nhưng vẫn giao dịch' ), array( '사소함', 'Không đáng kể' ), array( '문제 없음', 'Không vấn đề' ),
		),
		'wait'     => array(
			array( '상대방을 얼마나 기다리셨나요?', 'Bạn đã chờ bên kia bao lâu?' ),
			array( '1시간 넘게', 'Hơn 1 giờ' ), array( '30분~1시간', '30 phút–1 giờ' ), array( '10~30분', '10–30 phút' ), array( '10분 이내', 'Dưới 10 phút' ), array( '기다리지 않음', 'Không phải chờ' ),
		),
		'reply'    => array(
			array( '상대방의 답장은 얼마나 빨랐나요?', 'Bên kia trả lời nhanh thế nào?' ),
			array( '답이 없었음', 'Không trả lời' ), array( '하루 넘게', 'Hơn một ngày' ), array( '몇 시간 뒤', 'Sau vài giờ' ), array( '1시간 이내', 'Trong 1 giờ' ), array( '바로 답함', 'Trả lời ngay' ),
		),
		'response' => array(
			array( '문제에 대한 상대방의 대응은 어땠나요?', 'Bên kia xử lý vấn đề thế nào?' ),
			array( '무시·회피', 'Phớt lờ' ), array( '비협조적', 'Không hợp tác' ), array( '보통', 'Bình thường' ), array( '협조적', 'Hợp tác' ), array( '적극 해결', 'Tích cực giải quyết' ),
		),
	);

	const TITLES = array(
		'normal'   => array( '거래는 어떠셨나요?', 'Giao dịch thế nào?' ),
		'nodeal'   => array( '거래가 성사되지 않았어요', 'Giao dịch không thành' ),
		'abnormal' => array( '거래에 문제가 있었나요?', 'Giao dịch có vấn đề?' ),
		'left'     => array( '대화는 어떠셨나요?', 'Cuộc trò chuyện thế nào?' ),
	);

	/** 약속을 잡기 전에 대화방을 나가는 이유(left 설문 1번). */
	const LEAVE_REASONS = array(
		'price'      => array( '가격이 맞지 않음', 'Không hợp giá' ),
		'time_place' => array( '시간·장소가 안 맞음', 'Không hợp thời gian/địa điểm' ),
		'no_reply'   => array( '상대가 답이 없음', 'Bên kia không trả lời' ),
		'elsewhere'  => array( '다른 곳에서 거래함', 'Đã giao dịch nơi khác' ),
		'changed'    => array( '마음이 바뀜 · 문의만 함', 'Đổi ý / chỉ hỏi thông tin' ),
		'other'      => array( '기타', 'Khác' ),
	);

	/** 이 사용자가 받을 설문 유형. 대상이 아니면 ''. */
	public static function type_for( $deal, $role ) {
		if ( ! $deal || empty( $deal['ended_at'] ) ) {
			return '';
		}
		$code = (string) ( $deal['end_code'] ?? '' );
		// 약속 전에 직접 나간 사람만(상대방·14일 무대화 자동 종료는 대상 아님).
		if ( 'B1' === $code ) {
			return ( $deal['ended_by'] ?? '' ) === $role ? 'left' : '';
		}
		if ( in_array( $code, array( 'A1', 'C1' ), true ) ) {
			return 'normal';
		}
		if ( 'C3' === $code ) {
			return $deal['problem_role'] === $role ? 'abnormal' : 'normal';
		}
		if ( 'C2' === $code ) {
			return 'abnormal';
		}
		return in_array( $code, array( 'B3', 'B4', 'B5', 'B6', 'B7' ), true ) ? 'nodeal' : '';
	}

	private static function row( $room_id, $user_id ) {
		global $wpdb;
		$table = TD_DB::deal_surveys();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE room_id = %d AND rater_user_id = %d", $room_id, $user_id ), ARRAY_A );
	}

	/** 나간 방이 새 제안으로 다시 열리면 나가기 설문(left)을 지워, 그 뒤 거래의 종료 설문을 받을 수 있게 한다. */
	public static function reopen( $room_id ) {
		global $wpdb;
		$wpdb->delete( TD_DB::deal_surveys(), array( 'room_id' => (int) $room_id, 'survey_type' => 'left' ) );
	}

	/** 운영자 화면용: 방의 설문 응답 전체. */
	public static function for_room( $room_id ) {
		global $wpdb;
		$table = TD_DB::deal_surveys();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE room_id = %d ORDER BY id ASC", $room_id ), ARRAY_A ) ?: array();
	}

	/** 딜 응답에 붙는 요약(팝업을 띄울지 판단). */
	public static function state( $deal, array $room, $role ) {
		$type = self::type_for( $deal, $role );
		if ( ! $type ) {
			return array( 'type' => null, 'pending' => false, 'submitted' => false, 'closes_at' => null );
		}
		$closes    = strtotime( $deal['ended_at'] . ' UTC' ) + self::WINDOW_SEC;
		$submitted = (bool) self::row( (int) $room['id'], (int) $room[ $role . '_user_id' ] );
		return array(
			'type'      => $type,
			'pending'   => ! $submitted && time() <= $closes,
			'submitted' => $submitted,
			'closes_at' => gmdate( 'c', $closes ),
		);
	}

	private static function scale( $id, $key, $when = null ) {
		$s      = self::SCALES[ $key ];
		$labels = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$labels[] = array( 'score' => $i, 'ko' => $s[ $i ][0], 'vi' => $s[ $i ][1] );
		}
		return array( 'id' => $id, 'kind' => 'scale', 'key' => $key, 'title' => array( 'ko' => $s[0][0], 'vi' => $s[0][1] ), 'default' => 3, 'labels' => $labels, 'when' => $when );
	}

	private static function choice( $id, array $title, array $reasons, $when = null, $required = true ) {
		$options = array();
		foreach ( $reasons as $key => $l ) {
			$options[] = array( 'key' => $key, 'ko' => $l[0], 'vi' => $l[1] );
		}
		return array( 'id' => $id, 'kind' => 'choice', 'title' => array( 'ko' => $title[0], 'vi' => $title[1] ), 'options' => $options, 'when' => $when, 'required' => (bool) $required );
	}

	/**
	 * 조건부 문항이 지금 답에서 보이는지. when 은 조건 목록(하나라도 맞으면 표시)이고,
	 * 조건은 { id, max }(점수가 max 이하) 또는 { id, in }(고른 값이 목록 안). 화면(deal-survey.js)도 같은 규칙을 쓴다.
	 */
	public static function applies( array $q, array $values ) {
		if ( empty( $q['when'] ) ) {
			return true;
		}
		foreach ( $q['when'] as $c ) {
			$v = $values[ $c['id'] ] ?? null;
			if ( isset( $c['max'] ) && is_int( $v ) && $v <= (int) $c['max'] ) {
				return true;
			}
			if ( isset( $c['in'] ) && in_array( $v, $c['in'], true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 이 사용자가 취소·문제 신고 때 이미 고른 사유. 있으면 설문에서 사유 문항(q1)을 다시 묻지 않는다.
	 * 상대방(사유를 고르지 않은 쪽)과 시스템 종료·C2 는 '' 이라 그대로 묻는다.
	 */
	public static function known_reason( $type, $deal, $role ) {
		if ( ! $deal ) {
			return '';
		}
		if ( 'nodeal' === $type && ( $deal['ended_by'] ?? '' ) === $role ) {
			$reason = (string) ( $deal['end_reason'] ?? '' );
			return isset( TD_Deal_Lifecycle::CANCEL_REASONS[ $reason ] ) ? $reason : '';
		}
		if ( 'abnormal' === $type && ( $deal['problem_role'] ?? '' ) === $role ) {
			$reason = (string) ( $deal['problem_reason'] ?? '' );
			return isset( TD_Deal_Lifecycle::PROBLEM_REASONS[ $reason ] ) ? $reason : '';
		}
		return '';
	}

	/**
	 * 유형별 문항: 기본 3문항 + 답에 따라 나타나는 조건부 1문항(when). 문항 id 는 저장 컬럼(reason·q1·q2·q3)과 같다.
	 *  normal   만족도(q1) · 시간 준수(q2) · 설명 일치/매너(q3) + [q1 또는 q3 가 2점 이하] 아쉬웠던 점(reason, 선택)
	 *  nodeal   사유(reason) + [사유가 안 나옴·연락두절] 기다린 시간(q1) · 매너(q2) · 재거래 의향(q3)
	 *  abnormal 문제(reason) · 정도(q2) · 대응(q3) + [정도가 2점 이하] 재거래 의향(q1)
	 * $known_reason(취소·신고 때 이미 고른 사유)이 있으면 사유 문항을 빼고, 사유에 걸린 조건은 여기서 미리 판정한다.
	 */
	public static function questions( $type, $rater_is_buyer, $known_reason = '' ) {
		if ( $known_reason ) {
			$out = array();
			foreach ( self::questions( $type, $rater_is_buyer ) as $q ) {
				if ( 'reason' === $q['id'] ) {
					continue;
				}
				if ( $q['when'] && in_array( 'reason', wp_list_pluck( $q['when'], 'id' ), true ) ) {
					if ( ! self::applies( $q, array( 'reason' => $known_reason ) ) ) {
						continue;
					}
					$q['when'] = null;
				}
				$out[] = $q;
			}
			return $out;
		}
		switch ( $type ) {
			case 'normal':
				return array(
					self::scale( 'q1', 'overall' ),
					self::scale( 'q2', 'punctual' ),
					self::scale( 'q3', $rater_is_buyer ? 'match' : 'manner' ),
					self::choice(
						'reason',
						array( '어떤 점이 아쉬웠나요? (선택)', 'Điều gì chưa tốt? (không bắt buộc)' ),
						array_intersect_key( TD_Deal_Lifecycle::PROBLEM_REASONS, array( 'mismatch' => 1, 'price_change' => 1, 'other' => 1 ) ),
						array( array( 'id' => 'q1', 'max' => 2 ), array( 'id' => 'q3', 'max' => 2 ) ),
						false
					),
				);
			case 'nodeal':
				return array(
					self::choice( 'reason', array( '거래가 성사되지 않은 이유는 무엇인가요?', 'Vì sao giao dịch không thành?' ), TD_Deal_Lifecycle::CANCEL_REASONS ),
					self::scale( 'q1', 'wait', array( array( 'id' => 'reason', 'in' => array( 'no_show', 'no_contact' ) ) ) ),
					self::scale( 'q2', 'manner' ),
					self::scale( 'q3', 'again' ),
				);
			case 'left':
				// 나가기를 막지 않도록 사유도 선택 사항이다.
				return array(
					self::choice( 'reason', array( '대화를 마치는 이유는 무엇인가요?', 'Vì sao bạn kết thúc trò chuyện?' ), self::LEAVE_REASONS, null, false ),
					self::scale( 'q1', 'reply', array( array( 'id' => 'reason', 'in' => array( 'no_reply' ) ) ) ),
					self::scale( 'q2', 'manner' ),
					self::scale( 'q3', 'again' ),
				);
			case 'abnormal':
				return array(
					self::choice( 'reason', array( '무엇이 문제였나요?', 'Vấn đề là gì?' ), TD_Deal_Lifecycle::PROBLEM_REASONS ),
					self::scale( 'q2', 'severity' ),
					self::scale( 'q3', 'response' ),
					self::scale( 'q1', 'again', array( array( 'id' => 'q2', 'max' => 2 ) ) ),
				);
		}
		return array();
	}

	private static function context( $room_id, $user_id ) {
		$room = TD_Chat_Deal::room( (int) $room_id );
		if ( ! $room ) {
			return TD_Response::error( 'CHAT_ROOM_NOT_FOUND', '채팅방을 찾을 수 없습니다.' );
		}
		$role = TD_Chat_Deal::role_of( $room, (int) $user_id );
		if ( ! $role ) {
			return TD_Response::error( 'FORBIDDEN', '이 채팅방의 참여자만 접근할 수 있습니다.' );
		}
		$deal = TD_Chat_Deal::deal_row( (int) $room_id );
		return array( $room, $role, $deal, self::state( $deal, $room, $role ) );
	}

	/** 설문 정의 + 상태. */
	public static function get( $room_id, $user_id ) {
		$c = self::context( $room_id, $user_id );
		if ( is_wp_error( $c ) ) {
			return $c;
		}
		list( $room, $role, $deal, $state ) = $c;
		if ( $state['type'] ) {
			$state['title']     = array( 'ko' => self::TITLES[ $state['type'] ][0], 'vi' => self::TITLES[ $state['type'] ][1] );
			$state['questions'] = self::questions( $state['type'], '구매자' === TD_Chat_Deal::party( $room, $role ), self::known_reason( $state['type'], $deal, $role ) );
		}
		return $state;
	}

	/**
	 * @param array $input { answers: { q1, q2, q3 }, touched: [ 'q1', ... ] }
	 */
	public static function submit( $room_id, $user_id, array $input ) {
		global $wpdb;
		$c = self::context( $room_id, $user_id );
		if ( is_wp_error( $c ) ) {
			return $c;
		}
		list( $room, $role, $deal, $state ) = $c;
		if ( ! $state['type'] ) {
			return TD_Response::error( 'SURVEY_NOT_AVAILABLE', '이 거래는 설문 대상이 아닙니다.' );
		}
		if ( $state['submitted'] ) {
			return TD_Response::error( 'DUPLICATE_REQUEST', '이미 설문에 응답했습니다.' );
		}
		if ( ! $state['pending'] ) {
			return TD_Response::error( 'SURVEY_CLOSED', '설문 기간(종료 후 7일)이 지났습니다.' );
		}
		$answers = (array) ( $input['answers'] ?? array() );
		$touched = array_map( 'strval', (array) ( $input['touched'] ?? array() ) );
		$data    = array( 'reason' => null, 'q1' => null, 'q2' => null, 'q3' => null );
		$bits    = 0;
		$known   = self::known_reason( $state['type'], $deal, $role );
		if ( $known ) {
			// 취소·신고 때 직접 고른 사유를 그대로 기록한다.
			$data['reason'] = $known;
		}
		// 예전 화면은 사유를 q1 로 보냈다.
		if ( 'normal' !== $state['type'] && ! isset( $answers['reason'] ) && isset( $answers['q1'] ) && ! is_numeric( $answers['q1'] ) ) {
			$answers['reason'] = $answers['q1'];
			unset( $answers['q1'] );
		}
		$questions = self::questions( $state['type'], '구매자' === TD_Chat_Deal::party( $room, $role ), $known );
		$values    = array();
		foreach ( $questions as $q ) {
			$value              = $answers[ $q['id'] ] ?? null;
			$values[ $q['id'] ] = 'choice' === $q['kind'] ? sanitize_key( (string) $value ) : ( null === $value ? 3 : (int) $value );
		}
		foreach ( $questions as $q ) {
			// 조건에 맞지 않아 화면에 나오지 않은 문항은 저장하지 않는다.
			if ( ! self::applies( $q, $values ) ) {
				continue;
			}
			$value = $values[ $q['id'] ];
			if ( 'choice' === $q['kind'] ) {
				if ( ! in_array( $value, wp_list_pluck( $q['options'], 'key' ), true ) ) {
					if ( $q['required'] ) {
						return TD_Response::error( 'VALIDATION_ERROR', '항목을 선택해주세요.', array( 'field' => $q['id'] ) );
					}
					continue;
				}
				$data['reason'] = $value;
				continue;
			}
			if ( $value < 1 || $value > 5 ) {
				return TD_Response::error( 'VALIDATION_ERROR', '점수는 1~5 사이여야 합니다.', array( 'field' => $q['id'] ) );
			}
			$data[ $q['id'] ] = $value;
			// touched 비트는 저장 컬럼 기준(q1=1, q2=2, q3=4). 직접 고른 점수만 켠다.
			if ( isset( $answers[ $q['id'] ] ) && in_array( $q['id'], $touched, true ) ) {
				$bits |= 1 << ( (int) substr( $q['id'], 1 ) - 1 );
			}
		}
		$other_id = (int) $room[ ( 'owner' === $role ? 'counterpart' : 'owner' ) . '_user_id' ];
		$weight   = 'normal' !== $state['type'] ? 0 : ( 'C1' === $deal['end_code'] ? 50 : 100 );
		$ok       = $wpdb->insert( TD_DB::deal_surveys(), $data + array(
			'room_id' => (int) $room_id, 'listing_id' => (int) $room['listing_id'], 'rater_user_id' => (int) $user_id,
			'ratee_user_id' => $other_id, 'survey_type' => $state['type'], 'end_code' => $deal['end_code'],
			'touched' => $bits, 'weight_pct' => $weight, 'created_at' => current_time( 'mysql', true ),
		) );
		if ( ! $ok ) {
			return TD_Response::error( 'DUPLICATE_REQUEST', '이미 설문에 응답했습니다.' );
		}
		TD_Audit_Log::record( 'deal_survey_submit', 'chat_room', (int) $room_id, 'success', array( 'type' => $state['type'] ), (int) $user_id );
		// 양쪽 모두 응답했으면 즉시 공개(평점 반영).
		if ( self::row( (int) $room_id, $other_id ) ) {
			self::reveal( (int) $room_id );
		}
		return self::state( $deal, $room, $role );
	}

	/** 방의 미공개 응답을 공개 처리하고 평가받은 사용자의 평균 별점을 다시 계산한다. */
	public static function reveal( $room_id ) {
		global $wpdb;
		$table = TD_DB::deal_surveys();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
		$ratees = $wpdb->get_col( $wpdb->prepare( "SELECT ratee_user_id FROM {$table} WHERE room_id = %d AND revealed_at IS NULL", $room_id ) );
		if ( ! $ratees ) {
			return;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET revealed_at = %s WHERE room_id = %d AND revealed_at IS NULL", current_time( 'mysql', true ), $room_id ) );
		foreach ( array_unique( array_map( 'intval', $ratees ) ) as $ratee ) {
			TD_Ratings::recompute( $ratee );
		}
	}

	/** 평균 별점에 더할 값: 공개된 normal 설문의 q1 중 직접 고른 것만. @return array [가중합, 가중치 합, 건수] */
	public static function rating_totals( $user_id ) {
		global $wpdb;
		$table = TD_DB::deal_surveys();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT q1, touched, weight_pct FROM {$table} WHERE ratee_user_id = %d AND survey_type = 'normal' AND revealed_at IS NOT NULL AND weight_pct > 0", $user_id ), ARRAY_A );
		$sum     = 0.0;
		$weights = 0.0;
		$count   = 0;
		foreach ( (array) $rows as $row ) {
			if ( ! ( (int) $row['touched'] & 1 ) || ! $row['q1'] ) {
				continue; // 기본값 3점을 그대로 낸 응답은 평균에서 제외.
			}
			$w        = (int) $row['weight_pct'] / 100;
			$sum     += (int) $row['q1'] * $w;
			$weights += $w;
			$count++;
		}
		return array( $sum, $weights, $count );
	}

	/** 자동 처리: 종료 24시간 뒤 안내 1회, 7일 뒤 공개. TD_Deal_Lifecycle::tick_room 에서 호출. */
	public static function tick( array $room, array $deal ) {
		global $wpdb;
		if ( empty( $deal['ended_at'] ) || ! in_array( (string) $deal['end_code'], array( 'A1', 'C1', 'C2', 'C3', 'B3', 'B4', 'B5', 'B6', 'B7' ), true ) ) {
			return;
		}
		$ended   = strtotime( $deal['ended_at'] . ' UTC' );
		$now     = time();
		$room_id = (int) $room['id'];
		if ( $now >= $ended + self::WINDOW_SEC ) {
			self::reveal( $room_id );
			return;
		}
		if ( empty( $deal['survey_reminded_at'] ) && $now >= $ended + self::REMIND_SEC && count( self::for_room( $room_id ) ) < 2 ) {
			$table = TD_DB::chat_deals();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
			$sent = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET survey_reminded_at = %s WHERE room_id = %d AND survey_reminded_at IS NULL", current_time( 'mysql', true ), $room_id ) );
			if ( $sent ) {
				TD_Chat_Deal::system_message( $room_id, '📝 거래 설문이 아직 남아 있어요. 30초면 끝나요 · Vẫn còn khảo sát giao dịch, chỉ mất 30 giây' );
			}
		}
	}
}
