<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 거래 대화 API (Chomot 앱 기능정의서 7.3 /api/chat-rooms, /api/messages 대응).
 */
class TD_REST_Chat_Controller {

	const NS = 'todaydeal/v1';

	public function register_routes() {
		register_rest_route( self::NS, '/chat-rooms', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list_rooms' ),
				'permission_callback' => array( $this, 'require_login' ),
			),
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'open_room' ),
				'permission_callback' => array( $this, 'require_login' ),
			),
		) );

		register_rest_route( self::NS, '/chat-rooms/(?P<id>\d+)', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_room' ),
			'permission_callback' => array( $this, 'require_login' ),
			'args'                => array( 'id' => array( 'validate_callback' => fn( $param ) => is_numeric( $param ) ) ),
		) );

		register_rest_route( self::NS, '/chat-rooms/(?P<id>\d+)/messages', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list_messages' ),
				'permission_callback' => array( $this, 'require_login' ),
			),
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'send' ),
				'permission_callback' => array( $this, 'require_login' ),
			),
			'args' => array( 'id' => array( 'validate_callback' => fn( $param ) => is_numeric( $param ) ) ),
		) );

		register_rest_route( self::NS, '/chat-rooms/(?P<id>\d+)/read', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'mark_read' ),
			'permission_callback' => array( $this, 'require_login' ),
			'args'                => array( 'id' => array( 'validate_callback' => fn( $param ) => is_numeric( $param ) ) ),
		) );

		register_rest_route( self::NS, '/chat-rooms/(?P<id>\d+)/deal', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_deal' ),
				'permission_callback' => array( $this, 'require_login' ),
			),
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'deal_action' ),
				'permission_callback' => array( $this, 'require_login' ),
			),
			'args' => array( 'id' => array( 'validate_callback' => fn( $param ) => is_numeric( $param ) ) ),
		) );

		// 딜 종료 설문 (v0.11.0): GET = 유형·문항·상태, POST = 제출.
		register_rest_route( self::NS, '/chat-rooms/(?P<id>\d+)/survey', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_survey' ),
				'permission_callback' => array( $this, 'require_login' ),
			),
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'submit_survey' ),
				'permission_callback' => array( $this, 'require_login' ),
			),
			'args' => array( 'id' => array( 'validate_callback' => fn( $param ) => is_numeric( $param ) ) ),
		) );
	}

	public function require_login() {
		return is_user_logged_in() ? true : TD_Response::error( 'AUTHENTICATION_REQUIRED', '로그인이 필요합니다.' );
	}

	public function list_rooms( WP_REST_Request $request ) {
		return TD_Response::list( TD_Chat::rooms_for_user( get_current_user_id(), absint( $request->get_param( 'listing_id' ) ) ), null );
	}

	public function open_room( WP_REST_Request $request ) {
		$params = (array) $request->get_json_params();
		return $this->wrap( TD_Chat::open_room( get_current_user_id(), absint( $params['listing_id'] ?? 0 ) ) );
	}

	public function get_room( WP_REST_Request $request ) {
		return $this->wrap( TD_Chat::get_room( (int) $request['id'], get_current_user_id() ) );
	}

	public function list_messages( WP_REST_Request $request ) {
		$result = TD_Chat::messages( (int) $request['id'], get_current_user_id(), absint( $request->get_param( 'after' ) ) );
		return is_wp_error( $result ) ? $result : TD_Response::list( $result, null );
	}

	public function send( WP_REST_Request $request ) {
		$params = (array) $request->get_json_params();
		return $this->wrap( TD_Chat::send( (int) $request['id'], get_current_user_id(), $params['content'] ?? '', $params['client_message_id'] ?? '' ) );
	}

	public function mark_read( WP_REST_Request $request ) {
		$params = (array) $request->get_json_params();
		return $this->wrap( TD_Chat::mark_read( (int) $request['id'], get_current_user_id(), absint( $params['message_id'] ?? 0 ) ) );
	}

	public function get_deal( WP_REST_Request $request ) {
		return $this->wrap( TD_Chat_Deal::get( (int) $request['id'], get_current_user_id() ) );
	}

	public function deal_action( WP_REST_Request $request ) {
		$params = (array) $request->get_json_params();
		$action = $params['action'] ?? '';
		switch ( $action ) {
			case 'propose':
				$r = TD_Chat_Deal::propose( (int) $request['id'], get_current_user_id(), $params['place'] ?? '', $params['time'] ?? '' );
				break;
			case 'confirm':
				$r = TD_Chat_Deal::confirm( (int) $request['id'], get_current_user_id() );
				break;
			case 'cancel':
				$r = TD_Deal_Lifecycle::cancel( (int) $request['id'], get_current_user_id(), $params['reason'] ?? '' );
				break;
			case 'complete':
				$r = TD_Deal_Lifecycle::complete( (int) $request['id'], get_current_user_id() );
				break;
			case 'complete_confirm':
			case 'complete_dispute':
				$r = TD_Deal_Lifecycle::complete_answer( (int) $request['id'], get_current_user_id(), 'complete_confirm' === $action );
				break;
			case 'checkin':
				$r = TD_Deal_Lifecycle::checkin( (int) $request['id'], get_current_user_id(), $params['geo'] ?? '' );
				break;
			case 'reconfirm':
				$r = TD_Deal_Lifecycle::reconfirm( (int) $request['id'], get_current_user_id(), $params['answer'] ?? 'yes' );
				break;
			case 'noshow_respond':
				$r = TD_Deal_Lifecycle::noshow_respond( (int) $request['id'], get_current_user_id(), $params['answer'] ?? '' );
				break;
			case 'report_problem':
				$r = TD_Deal_Lifecycle::report_problem( (int) $request['id'], get_current_user_id(), $params['reason'] ?? '' );
				break;
			case 'reenter':
				$r = TD_Deal_Lifecycle::reenter( (int) $request['id'], get_current_user_id() );
				break;
			case 'exit':
				$r = TD_Deal_Lifecycle::leave( (int) $request['id'], get_current_user_id() );
				break;
			default:
				$r = TD_Response::error( 'VALIDATION_ERROR', '알 수 없는 동작입니다.', array( 'field' => 'action' ) );
		}
		// 취소·문제 신고 팝업에서 함께 받은 설문 답을 같은 요청에서 저장한다(설문 팝업을 다시 띄우지 않는다).
		// 설문 저장이 실패해도 취소·신고는 이미 처리된 것이라 오류로 돌리지 않는다.
		if ( ! is_wp_error( $r ) && in_array( $action, array( 'cancel', 'report_problem', 'exit' ), true ) && ! empty( $params['survey'] ) && is_array( $params['survey'] ) ) {
			TD_Deal_Survey::submit( (int) $request['id'], get_current_user_id(), $params['survey'] );
			$r = TD_Chat_Deal::get( (int) $request['id'], get_current_user_id() );
		}
		return is_wp_error( $r ) ? $r : TD_Response::success( $r );
	}

	public function get_survey( WP_REST_Request $request ) {
		return $this->wrap( TD_Deal_Survey::get( (int) $request['id'], get_current_user_id() ) );
	}

	public function submit_survey( WP_REST_Request $request ) {
		return $this->wrap( TD_Deal_Survey::submit( (int) $request['id'], get_current_user_id(), (array) $request->get_json_params() ) );
	}

	private function wrap( $result ) {
		return is_wp_error( $result ) ? $result : TD_Response::success( $result );
	}
}
