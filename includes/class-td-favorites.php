<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 즐겨찾기(♡) — 거래글과 딜러(개인샵)를 회원이 담아 둔다.
 *
 * 저장은 `{prefix}td_favorites` 한 테이블: (user_id, object_type, object_id) 유니크.
 * 개수는 저장하지 않고 매 요청 COUNT 로 계산한다(따로 동기화할 값이 없다).
 * 정렬에 쓰이는 목록(거래글 목록·딜러 목록)은 LEFT JOIN 파생 테이블로 개수를 붙인다.
 */
class TD_Favorites {

	const LISTING = 'listing';
	const DEALER  = 'dealer';

	/** 테이블에 넣을 수 있는 object_type 값. */
	const TYPES = array( self::LISTING, self::DEALER );

	/** 한 요청 안에서 읽은 개수·내 상태 캐시. */
	private static $count_cache   = array();
	private static $mine_cache    = array();
	private static $primed        = array();

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		// 헤더·목록·상세 어디에나 하트가 붙으므로 프런트 전체에서 스크립트를 쓴다.
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
		add_filter( 'posts_clauses', array( __CLASS__, 'sort_clauses' ), 10, 2 );
	}

	/* ---------------------------------------------------------------
	 * 저장·집계
	 * ------------------------------------------------------------- */

	private static function valid_type( $type ) {
		return in_array( (string) $type, self::TYPES, true );
	}

	/** 대상이 실제로 있는지: 거래글은 공개 거래글, 딜러는 삭제되지 않은 회원. */
	public static function target_exists( $type, $object_id ) {
		$object_id = (int) $object_id;
		if ( $object_id <= 0 ) {
			return false;
		}
		if ( self::DEALER === $type ) {
			$user = get_userdata( $object_id );
			return $user && ! get_user_meta( $object_id, TD_Users::META_DELETED, true );
		}
		$post = get_post( $object_id );
		return $post && TD_Post_Type::POST_TYPE === $post->post_type && 'publish' === $post->post_status;
	}

	/** 내가 담아 둔 상태인지. */
	public static function is_favorite( $user_id, $type, $object_id ) {
		$user_id   = (int) $user_id;
		$object_id = (int) $object_id;
		if ( $user_id <= 0 || ! self::valid_type( $type ) || $object_id <= 0 ) {
			return false;
		}
		$key = $type . ':' . $object_id;
		if ( isset( self::$mine_cache[ $key ] ) ) {
			return self::$mine_cache[ $key ];
		}
		global $wpdb;
		$table = TD_DB::favorites();
		$found = (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$table} WHERE user_id = %d AND object_type = %s AND object_id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from TD_DB.
				$user_id,
				$type,
				$object_id
			)
		);
		self::$mine_cache[ $key ] = $found;
		return $found;
	}

	/** 대상 하나의 즐겨찾기 수(회원 수). */
	public static function count( $type, $object_id ) {
		$counts = self::counts( $type, array( (int) $object_id ) );
		return (int) ( $counts[ (int) $object_id ] ?? 0 );
	}

	/**
	 * 여러 대상의 즐겨찾기 수를 한 번에. 결과는 [object_id => count] (0건도 포함).
	 *
	 * @param int[] $object_ids
	 * @return array<int,int>
	 */
	public static function counts( $type, array $object_ids ) {
		$object_ids = array_values( array_unique( array_filter( array_map( 'absint', $object_ids ) ) ) );
		$out        = array();
		$missing    = array();
		if ( ! self::valid_type( $type ) ) {
			return $out;
		}
		foreach ( $object_ids as $id ) {
			$key = $type . ':' . $id;
			if ( isset( self::$count_cache[ $key ] ) ) {
				$out[ $id ] = self::$count_cache[ $key ];
			} else {
				$missing[] = $id;
			}
		}
		if ( $missing ) {
			global $wpdb;
			$table = TD_DB::favorites();
			$in    = implode( ',', $missing );
			$rows  = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT object_id, COUNT(*) AS c FROM {$table} WHERE object_type = %s AND object_id IN ({$in}) GROUP BY object_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ids are absint()ed.
					$type
				),
				ARRAY_A
			);
			$found = array();
			foreach ( (array) $rows as $row ) {
				$found[ (int) $row['object_id'] ] = (int) $row['c'];
			}
			foreach ( $missing as $id ) {
				$value = (int) ( $found[ $id ] ?? 0 );
				self::$count_cache[ $type . ':' . $id ] = $value;
				$out[ $id ] = $value;
			}
		}
		return $out;
	}

	/**
	 * 담기/빼기 토글. REST 와 폼 폴백이 함께 쓴다.
	 *
	 * @return array{active:bool,count:int}|WP_Error
	 */
	public static function toggle( $user_id, $type, $object_id ) {
		$user_id   = (int) $user_id;
		$object_id = (int) $object_id;
		if ( $user_id <= 0 ) {
			return TD_Response::error( 'AUTHENTICATION_REQUIRED', '로그인이 필요합니다.' );
		}
		if ( ! self::valid_type( $type ) || $object_id <= 0 ) {
			return TD_Response::error( 'VALIDATION_ERROR', '즐겨찾기 대상이 올바르지 않습니다.' );
		}
		if ( ! self::target_exists( $type, $object_id ) ) {
			return TD_Response::error( 'NOT_FOUND', '대상을 찾을 수 없습니다.' );
		}
		global $wpdb;
		$table = TD_DB::favorites();
		$now   = current_time( 'mysql', true );
		$active = self::is_favorite( $user_id, $type, $object_id );
		if ( $active ) {
			$wpdb->delete( $table, array( 'user_id' => $user_id, 'object_type' => $type, 'object_id' => $object_id ), array( '%d', '%s', '%d' ) );
			$active = false;
		} else {
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$table} (user_id, object_type, object_id, created_at) VALUES (%d, %s, %d, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from TD_DB.
					$user_id,
					$type,
					$object_id,
					$now
				)
			);
			$active = true;
		}
		// 캐시는 요청 단위라 여기서 비우고 다시 센다.
		unset( self::$mine_cache[ $type . ':' . $object_id ], self::$count_cache[ $type . ':' . $object_id ] );
		return array(
			'active' => $active,
			'count'  => self::count( $type, $object_id ),
		);
	}

	/* ---------------------------------------------------------------
	 * 화면
	 * ------------------------------------------------------------- */

	/** 하트 버튼: aria-pressed 로 상태를, 배지로 개수를 알린다(색만으로 구분하지 않는다).
	 * $with_label 이 true면 아이콘 옆에 「즐겨찾기」 글자를 붙인다(상세 사이드바 같은 넓은 자리용).
	 */
	public static function button_html( $type, $object_id, $extra_class = '', $with_label = false ) {
		if ( ! self::valid_type( $type ) ) {
			return '';
		}
		$object_id = (int) $object_id;
		$count     = self::count( $type, $object_id );
		$active    = is_user_logged_in() ? self::is_favorite( get_current_user_id(), $type, $object_id ) : false;
		$class     = trim( 'td-fav ' . ( $active ? 'is-on ' : '' ) . $extra_class );
		$label     = $with_label ? '<span class="td-fav-label">' . esc_html( '즐겨찾기' ) . '</span>' : '';
		return sprintf(
			'<button type="button" class="%1$s" data-td-fav="%2$s" data-td-fav-id="%3$d" aria-pressed="%4$s" aria-label="%5$s" title="%6$s"><svg class="td-fav-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 20.9 3.6 12.5a5.2 5.2 0 0 1 7.4-7.4l1 1 1-1a5.2 5.2 0 0 1 7.4 7.4Z"/></svg>%8$s<span class="td-fav-count">%7$s</span></button>',
			esc_attr( $class ),
			esc_attr( $type ),
			$object_id,
			$active ? 'true' : 'false',
			esc_attr( sprintf( '즐겨찾기 %s · Yêu thích', number_format_i18n( $count ) ) ),
			esc_attr( '즐겨찾기 · Yêu thích' ),
			esc_html( number_format_i18n( $count ) ),
			$label // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above.
		);
	}

	/** 목록에서 카드마다 개수를 세지 않도록 미리 한 번에 읽어 둔다. */
	public static function prime( $type, array $object_ids ) {
		if ( ! $object_ids ) {
			return;
		}
		$key = $type . ':' . md5( implode( ',', array_map( 'absint', $object_ids ) ) );
		if ( isset( self::$primed[ $key ] ) ) {
			return;
		}
		self::$primed[ $key ] = true;
		self::counts( $type, $object_ids );
		if ( is_user_logged_in() ) {
			self::mine( $type, $object_ids, get_current_user_id() );
		}
	}

	/** 내가 담은 목록을 한 번에 표시(카드마다 쿼리하지 않도록). */
	private static function mine( $type, array $object_ids, $user_id ) {
		$object_ids = array_values( array_unique( array_filter( array_map( 'absint', $object_ids ) ) ) );
		if ( ! $object_ids ) {
			return;
		}
		global $wpdb;
		$table = TD_DB::favorites();
		$in    = implode( ',', $object_ids );
		$rows  = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT object_id FROM {$table} WHERE user_id = %d AND object_type = %s AND object_id IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ids are absint()ed.
				(int) $user_id,
				$type
			)
		);
		$set = array_flip( array_map( 'intval', (array) $rows ) );
		foreach ( $object_ids as $id ) {
			self::$mine_cache[ $type . ':' . $id ] = isset( $set[ $id ] );
		}
	}

	/* ---------------------------------------------------------------
	 * 정렬 (즐겨찾기 많은 순)
	 * ------------------------------------------------------------- */

	/**
	 * 거래글 목록 정렬: 개수 파생 테이블을 LEFT JOIN 해서 내림차순.
	 * `td_fav_sort` 쿼리 변수가 있을 때만 붙는다.
	 */
	public static function sort_clauses( $clauses, $query ) {
		if ( ! $query instanceof WP_Query || ! $query->get( 'td_fav_sort' ) ) {
			return $clauses;
		}
		global $wpdb;
		$table             = TD_DB::favorites();
		$clauses['join']  .= " LEFT JOIN ( SELECT object_id, COUNT(*) AS fav_count FROM {$table} WHERE object_type = '" . self::LISTING . "' GROUP BY object_id ) td_fav ON td_fav.object_id = {$wpdb->posts}.ID"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from TD_DB, constant type.
		$clauses['orderby'] = "COALESCE(td_fav.fav_count, 0) DESC, {$wpdb->posts}.post_date DESC";
		return $clauses;
	}

	/* ---------------------------------------------------------------
	 * REST
	 * ------------------------------------------------------------- */

	public static function register_routes() {
		register_rest_route(
			'todaydeal/v1',
			'/favorites',
			array(
				'methods'             => 'POST',
				'permission_callback' => function () {
					return is_user_logged_in() ? true : TD_Response::error( 'AUTHENTICATION_REQUIRED', '로그인이 필요합니다.' );
				},
				'callback'            => function ( WP_REST_Request $request ) {
					$user_id = get_current_user_id();
					$limited = TD_Rate_Limiter::check( 'favorite', $user_id, 240, HOUR_IN_SECONDS );
					if ( is_wp_error( $limited ) ) {
						return $limited;
					}
					$result = self::toggle( $user_id, (string) $request['type'], (int) $request['id'] );
					return is_wp_error( $result ) ? $result : TD_Response::success( $result );
				},
				'args'                => array(
					'type' => array( 'required' => true ),
					'id'   => array( 'required' => true ),
				),
			)
		);
	}

	public static function enqueue() {
		if ( is_admin() ) {
			return;
		}
		wp_enqueue_script( 'todaydeal-favorites', plugins_url( 'assets/js/favorites.js', TODAYDEAL_PLUGIN_FILE ), array(), TODAYDEAL_VERSION, true );
		wp_localize_script(
			'todaydeal-favorites',
			'tdFav',
			array(
				'endpoint' => esc_url_raw( rest_url( 'todaydeal/v1/favorites' ) ),
				'nonce'    => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
				'loggedIn' => is_user_logged_in(),
				'loginUrl' => wp_login_url(),
			)
		);
	}
}
