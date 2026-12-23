<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 신고 · 차단 (T-04, v0.17.0, 스키마 10).
 *
 * 신고: 거래글(listing) · 사용자(user) · 대화(room)를 회원이 신고한다. `{prefix}td_reports` 에 쌓이고
 *       운영자 화면(TodayDeal → 신고)에서 처리한다. 신고받은 쪽에는 알리지 않는다.
 * 차단: `{prefix}td_blocks` (user_id → blocked_user_id). 차단하면
 *       - 서로 새 대화를 시작할 수 없고, 이미 있는 방에서도 메시지를 보낼 수 없다.
 *       - 차단한 사람의 목록에서 상대 거래글이 빠진다(상세 주소로는 열린다).
 *       진행 중인 약속·딜 기록은 그대로 남는다.
 */
class TD_Reports {

	const LISTING = 'listing';
	const USER    = 'user';
	const ROOM    = 'room';
	const TYPES   = array( self::LISTING, self::USER, self::ROOM );

	const STATUS_OPEN      = 'open';
	const STATUS_RESOLVED  = 'resolved';
	const STATUS_DISMISSED = 'dismissed';

	const DETAIL_MAX      = 500;
	const SNAPSHOT_MSGS   = 20;
	const DAILY_LIMIT     = 10;
	const BLOCK_LIMIT     = 200;

	/** 사유 코드 => [한국어, 베트남어, 쓸 수 있는 대상]. */
	const REASONS = array(
		'fraud'      => array( '사기가 의심돼요', 'Nghi ngờ lừa đảo', array( 'listing', 'user', 'room' ) ),
		'prohibited' => array( '거래 금지 물품이에요', 'Hàng cấm giao dịch', array( 'listing' ) ),
		'fake'       => array( '가짜 상품이거나 내용이 사실과 달라요', 'Hàng giả hoặc thông tin sai', array( 'listing' ) ),
		'spam'       => array( '광고 · 도배예요', 'Quảng cáo · spam', array( 'listing', 'user', 'room' ) ),
		'abuse'      => array( '욕설 · 괴롭힘 · 성희롱이에요', 'Xúc phạm · quấy rối', array( 'user', 'room' ) ),
		'offsite'    => array( '다른 곳에서 결제 · 송금을 요구해요', 'Yêu cầu thanh toán ở nơi khác', array( 'user', 'room' ) ),
		'other'      => array( '기타', 'Khác', array( 'listing', 'user', 'room' ) ),
	);

	private static $block_cache = array();

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
	}

	/* ---------------------------------------------------------------
	 * 차단
	 * ------------------------------------------------------------- */

	/** 내가 차단한 회원 ID 목록. */
	public static function blocked_ids( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return array();
		}
		if ( ! isset( self::$block_cache[ $user_id ] ) ) {
			global $wpdb;
			$table = TD_DB::blocks();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from TD_DB.
			self::$block_cache[ $user_id ] = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT blocked_user_id FROM {$table} WHERE user_id = %d ORDER BY id DESC", $user_id ) ) );
		}
		return self::$block_cache[ $user_id ];
	}

	public static function is_blocked( $user_id, $other_id ) {
		return in_array( (int) $other_id, self::blocked_ids( $user_id ), true );
	}

	/**
	 * 두 회원 사이에 대화를 막아야 하는지. 내가 차단했으면 해제 방법을 알려 주고,
	 * 상대가 차단했으면 차단 사실을 드러내지 않는 문구로 막는다.
	 *
	 * @return true|WP_Error
	 */
	public static function chat_allowed( $user_id, $other_id ) {
		if ( self::is_blocked( $user_id, $other_id ) ) {
			return TD_Response::error( 'USER_BLOCKED', '차단한 사용자입니다. 차단을 해제하면 대화할 수 있어요. · Bạn đã chặn người này.' );
		}
		if ( self::is_blocked( $other_id, $user_id ) ) {
			return TD_Response::error( 'CHAT_NOT_AVAILABLE', '이 사용자와는 지금 대화할 수 없습니다. · Hiện không thể trò chuyện với người này.' );
		}
		return true;
	}

	/** 차단 설정/해제. $on = true 차단, false 해제. */
	public static function set_block( $user_id, $other_id, $on ) {
		global $wpdb;
		$user_id  = (int) $user_id;
		$other_id = (int) $other_id;
		if ( $user_id <= 0 ) {
			return TD_Response::error( 'AUTHENTICATION_REQUIRED', '로그인이 필요합니다.' );
		}
		if ( $other_id <= 0 || $other_id === $user_id ) {
			return TD_Response::error( 'VALIDATION_ERROR', '차단할 수 없는 대상입니다.' );
		}
		$table = TD_DB::blocks();
		if ( $on ) {
			if ( ! get_userdata( $other_id ) ) {
				return TD_Response::error( 'USER_NOT_FOUND', '사용자를 찾을 수 없습니다.' );
			}
			if ( ! self::is_blocked( $user_id, $other_id ) ) {
				if ( count( self::blocked_ids( $user_id ) ) >= self::BLOCK_LIMIT ) {
					return TD_Response::error( 'VALIDATION_ERROR', sprintf( '차단은 %d명까지 할 수 있습니다.', self::BLOCK_LIMIT ) );
				}
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from TD_DB.
				$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (user_id, blocked_user_id, created_at) VALUES (%d, %d, %s)", $user_id, $other_id, current_time( 'mysql', true ) ) );
				TD_Audit_Log::record( 'user_block', 'user', $other_id, 'success', array(), $user_id );
			}
		} else {
			$deleted = $wpdb->delete( $table, array( 'user_id' => $user_id, 'blocked_user_id' => $other_id ), array( '%d', '%d' ) );
			if ( $deleted ) {
				TD_Audit_Log::record( 'user_unblock', 'user', $other_id, 'success', array(), $user_id );
			}
		}
		unset( self::$block_cache[ $user_id ] );
		return array( 'user_id' => $other_id, 'blocked' => self::is_blocked( $user_id, $other_id ) );
	}

	/** 목록 쿼리에 붙이는 meta_query 절: 내가 차단한 회원의 글을 뺀다. 차단이 없으면 null. */
	public static function exclude_clause( $user_id = 0 ) {
		$ids = self::blocked_ids( $user_id ?: get_current_user_id() );
		if ( ! $ids ) {
			return null;
		}
		return array(
			'key'     => TD_Post_Type::META_OWNER,
			'value'   => $ids,
			'compare' => 'NOT IN',
			'type'    => 'NUMERIC',
		);
	}

	/* ---------------------------------------------------------------
	 * 신고
	 * ------------------------------------------------------------- */

	/** 대상 유형에 쓸 수 있는 사유 목록: [code => [ko, vi]]. */
	public static function reasons_for( $type ) {
		$out = array();
		foreach ( self::REASONS as $code => $r ) {
			if ( in_array( $type, $r[2], true ) ) {
				$out[ $code ] = array( $r[0], $r[1] );
			}
		}
		return $out;
	}

	private static function room_row( $room_id ) {
		global $wpdb;
		$table = TD_DB::chat_rooms();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from TD_DB.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $room_id ), ARRAY_A );
	}

	/**
	 * 신고 대상을 확인하고 [신고받는 회원 ID, 증거 스냅샷]을 돌려준다.
	 * 스냅샷은 나중에 글·대화가 바뀌거나 지워져도 운영자가 신고 시점 내용을 볼 수 있게 남긴다.
	 *
	 * @return array{0:int,1:array}|WP_Error
	 */
	private static function resolve_target( $type, $target_id, $reporter_id ) {
		global $wpdb;
		if ( self::LISTING === $type ) {
			$post = get_post( $target_id );
			if ( ! $post || TD_Post_Type::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
				return TD_Response::error( 'LISTING_NOT_FOUND', '거래글을 찾을 수 없습니다.' );
			}
			$owner = TD_Listings::owner_id( $target_id );
			if ( $owner === $reporter_id ) {
				return TD_Response::error( 'VALIDATION_ERROR', '내가 올린 글은 신고할 수 없습니다.' );
			}
			return array( $owner, array(
				'title'  => $post->post_title,
				'text'   => mb_substr( wp_strip_all_tags( $post->post_content ), 0, 1000 ),
				'status' => (string) get_post_meta( $target_id, TD_Post_Type::META_STATUS, true ),
			) );
		}
		if ( self::USER === $type ) {
			$user = get_userdata( $target_id );
			if ( ! $user ) {
				return TD_Response::error( 'USER_NOT_FOUND', '사용자를 찾을 수 없습니다.' );
			}
			if ( (int) $target_id === $reporter_id ) {
				return TD_Response::error( 'VALIDATION_ERROR', '나 자신은 신고할 수 없습니다.' );
			}
			return array( (int) $target_id, array(
				'nickname' => $user->display_name,
				'intro'    => mb_substr( (string) get_user_meta( $target_id, 'description', true ), 0, 500 ),
			) );
		}
		// 대화: 참여자만 신고할 수 있고, 신고받는 쪽은 상대방이다.
		$room = self::room_row( $target_id );
		if ( ! $room ) {
			return TD_Response::error( 'CHAT_ROOM_NOT_FOUND', '채팅방을 찾을 수 없습니다.' );
		}
		$owner = (int) $room['owner_user_id'];
		$cp    = (int) $room['counterpart_user_id'];
		if ( $reporter_id !== $owner && $reporter_id !== $cp ) {
			return TD_Response::error( 'FORBIDDEN', '이 채팅방의 참여자만 신고할 수 있습니다.' );
		}
		$other = $reporter_id === $owner ? $cp : $owner;
		$table = TD_DB::chat_messages();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from TD_DB.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT sender_user_id, type, content, created_at FROM {$table} WHERE room_id = %d ORDER BY id DESC LIMIT %d", (int) $target_id, self::SNAPSHOT_MSGS ), ARRAY_A );
		$msgs = array();
		foreach ( array_reverse( (array) $rows ) as $m ) {
			$msgs[] = array(
				'from' => $m['sender_user_id'] ? (int) $m['sender_user_id'] : 0,
				'text' => mb_substr( (string) $m['content'], 0, 300 ),
				'at'   => $m['created_at'],
			);
		}
		return array( $other, array(
			'listing_id' => (int) $room['listing_id'],
			'title'      => get_the_title( (int) $room['listing_id'] ),
			'messages'   => $msgs,
		) );
	}

	/**
	 * 신고 접수. 같은 대상에 처리 전(open) 신고가 이미 있으면 새로 만들지 않는다.
	 *
	 * @return array|WP_Error
	 */
	public static function create( $reporter_id, $type, $target_id, $reason, $detail = '' ) {
		global $wpdb;
		$reporter_id = (int) $reporter_id;
		$target_id   = (int) $target_id;
		$type        = (string) $type;
		$reason      = sanitize_key( (string) $reason );
		if ( $reporter_id <= 0 ) {
			return TD_Response::error( 'AUTHENTICATION_REQUIRED', '로그인이 필요합니다.' );
		}
		if ( ! in_array( $type, self::TYPES, true ) || $target_id <= 0 ) {
			return TD_Response::error( 'VALIDATION_ERROR', '신고 대상이 올바르지 않습니다.', array( 'field' => 'type' ) );
		}
		if ( ! isset( self::reasons_for( $type )[ $reason ] ) ) {
			return TD_Response::error( 'VALIDATION_ERROR', '신고 사유를 선택해주세요.', array( 'field' => 'reason' ) );
		}
		$detail = trim( sanitize_textarea_field( (string) $detail ) );
		if ( mb_strlen( $detail ) > self::DETAIL_MAX ) {
			return TD_Response::error( 'VALIDATION_ERROR', sprintf( '자세한 내용은 %d자까지 쓸 수 있습니다.', self::DETAIL_MAX ), array( 'field' => 'detail' ) );
		}
		if ( 'other' === $reason && '' === $detail ) {
			return TD_Response::error( 'VALIDATION_ERROR', '기타를 고르면 어떤 문제인지 적어주세요.', array( 'field' => 'detail' ) );
		}
		$target = self::resolve_target( $type, $target_id, $reporter_id );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$table = TD_DB::reports();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from TD_DB.
		$dup = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE reporter_user_id = %d AND target_type = %s AND target_id = %d AND status = %s LIMIT 1", $reporter_id, $type, $target_id, self::STATUS_OPEN ) );
		if ( $dup ) {
			return TD_Response::error( 'DUPLICATE_REQUEST', '이미 신고한 대상입니다. 운영자가 확인하고 있어요. · Bạn đã báo cáo rồi.', array( 'report_id' => $dup ) );
		}
		$limited = TD_Rate_Limiter::check( 'report', $reporter_id, self::DAILY_LIMIT, DAY_IN_SECONDS );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$ok = $wpdb->insert(
			$table,
			array(
				'reporter_user_id' => $reporter_id,
				'target_type'      => $type,
				'target_id'        => $target_id,
				'target_user_id'   => (int) $target[0],
				'reason'           => $reason,
				'detail'           => $detail,
				'snapshot'         => wp_json_encode( $target[1], JSON_UNESCAPED_UNICODE ),
				'status'           => self::STATUS_OPEN,
				'created_at'       => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( ! $ok ) {
			return TD_Response::error( 'INTERNAL_ERROR', '신고를 저장할 수 없습니다.' );
		}
		$report_id = (int) $wpdb->insert_id;
		TD_Audit_Log::record( 'report_create', $type, $target_id, 'success', array( 'report_id' => $report_id, 'reason' => $reason ), $reporter_id );
		self::notify_admin( $report_id, $type, $reason );
		return array( 'report_id' => $report_id, 'status' => self::STATUS_OPEN );
	}

	/** 운영자에게 새 신고를 메일로 알린다(본문에는 신고 내용을 싣지 않고 화면 링크만). */
	private static function notify_admin( $report_id, $type, $reason ) {
		$to = get_option( 'admin_email' );
		if ( ! $to || ! apply_filters( 'todaydeal_report_notify_admin', true, $report_id ) ) {
			return;
		}
		$names = array( self::LISTING => '거래글', self::USER => '사용자', self::ROOM => '대화' );
		wp_mail(
			$to,
			sprintf( '[TodayDeal] 새 신고 #%d (%s)', $report_id, $names[ $type ] ),
			sprintf( "새 신고가 접수되었습니다.\n\n대상: %s\n사유: %s\n\n신고 목록: %s\n", $names[ $type ], self::REASONS[ $reason ][0], admin_url( 'edit.php?post_type=' . TD_Post_Type::POST_TYPE . '&page=todaydeal-reports' ) )
		);
	}

	/** 처리 전 신고 수(관리자 메뉴 배지). */
	public static function open_count() {
		global $wpdb;
		$table = TD_DB::reports();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from TD_DB.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", self::STATUS_OPEN ) );
	}

	/* ---------------------------------------------------------------
	 * REST
	 * ------------------------------------------------------------- */

	public static function register_routes() {
		$auth = function () {
			return is_user_logged_in() ? true : TD_Response::error( 'AUTHENTICATION_REQUIRED', '로그인이 필요합니다.' );
		};
		register_rest_route( 'todaydeal/v1', '/reports', array(
			'methods'             => 'POST',
			'permission_callback' => $auth,
			'callback'            => function ( WP_REST_Request $request ) {
				$r = self::create( get_current_user_id(), (string) $request['type'], (int) $request['id'], (string) $request['reason'], (string) ( $request['detail'] ?? '' ) );
				return is_wp_error( $r ) ? $r : TD_Response::success( $r );
			},
			'args'                => array(
				'type'   => array( 'required' => true ),
				'id'     => array( 'required' => true ),
				'reason' => array( 'required' => true ),
			),
		) );
		register_rest_route( 'todaydeal/v1', '/blocks', array(
			array(
				'methods'             => 'GET',
				'permission_callback' => $auth,
				'callback'            => function () {
					return TD_Response::list( self::block_list( get_current_user_id() ) );
				},
			),
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => function ( WP_REST_Request $request ) {
					$limited = TD_Rate_Limiter::check( 'block', get_current_user_id(), 120, HOUR_IN_SECONDS );
					if ( is_wp_error( $limited ) ) {
						return $limited;
					}
					$on = ! isset( $request['blocked'] ) || rest_sanitize_boolean( $request['blocked'] );
					$r  = self::set_block( get_current_user_id(), (int) $request['user_id'], $on );
					return is_wp_error( $r ) ? $r : TD_Response::success( $r );
				},
				'args'                => array( 'user_id' => array( 'required' => true ) ),
			),
		) );
	}

	/** 내가 차단한 회원 목록(마이 화면 · 앱). 탈퇴한 회원도 해제할 수 있게 이름만 바꿔 남긴다. */
	public static function block_list( $user_id ) {
		$out = array();
		foreach ( self::blocked_ids( $user_id ) as $id ) {
			$p     = TD_Users::public_profile( $id );
			$out[] = array(
				'user_id'  => $id,
				'nickname' => is_wp_error( $p ) ? '탈퇴한 사용자' : $p['nickname'],
				'shop_url' => is_wp_error( $p ) ? '' : TD_Shop::url( $id ),
			);
		}
		return $out;
	}

	/* ---------------------------------------------------------------
	 * 화면
	 * ------------------------------------------------------------- */

	/** 신고 버튼(밑줄 글씨). 누르면 reports.js 가 사유 창을 연다. */
	public static function report_button( $type, $target_id, $extra_class = '' ) {
		if ( ! in_array( $type, self::TYPES, true ) || (int) $target_id <= 0 ) {
			return '';
		}
		return sprintf(
			'<button type="button" class="%s" data-td-report="%s" data-td-report-id="%d" aria-haspopup="dialog">%s</button>',
			esc_attr( trim( 'td-rp-link ' . $extra_class ) ),
			esc_attr( $type ),
			(int) $target_id,
			TD_Frontend_Views::label( '신고하기', 'Báo cáo' )
		);
	}

	/** 차단/차단 해제 버튼. 상태는 aria-pressed 와 글자로 함께 알린다. */
	public static function block_button( $user_id, $extra_class = '' ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || $user_id === get_current_user_id() ) {
			return '';
		}
		$on = self::is_blocked( get_current_user_id(), $user_id );
		return sprintf(
			'<button type="button" class="%s" data-td-block="%d" aria-pressed="%s"><span class="td-bk-off">%s</span><span class="td-bk-on">%s</span></button>',
			esc_attr( trim( 'td-rp-link ' . $extra_class ) ),
			$user_id,
			$on ? 'true' : 'false',
			TD_Frontend_Views::label( '차단하기', 'Chặn' ),
			TD_Frontend_Views::label( '차단 해제', 'Bỏ chặn' )
		);
	}

	public static function enqueue() {
		if ( is_admin() ) {
			return;
		}
		$reasons = array();
		foreach ( self::TYPES as $type ) {
			foreach ( self::reasons_for( $type ) as $code => $r ) {
				$reasons[ $type ][] = array( 'code' => $code, 'ko' => $r[0], 'vi' => $r[1] );
			}
		}
		wp_enqueue_script( 'todaydeal-reports', plugins_url( 'assets/js/reports.js', TODAYDEAL_PLUGIN_FILE ), array(), TODAYDEAL_VERSION, true );
		wp_localize_script( 'todaydeal-reports', 'tdReports', array(
			'root'      => esc_url_raw( rest_url( 'todaydeal/v1/' ) ),
			'nonce'     => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'loggedIn'  => is_user_logged_in(),
			'loginUrl'  => wp_login_url(),
			'reasons'   => $reasons,
			'detailMax' => self::DETAIL_MAX,
		) );
	}
}
