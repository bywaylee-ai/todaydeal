<?php
/**
 * 개인샵 (public personal shop) — 주소: /tdshop/{아이디 슬러그}/
 *
 * - 거래글 상세(상품 화면)와 거래 대화(거래 화면)에서 프로필 ID를 누르면
 *   그 회원의 개인샵 주소로 이동한다.
 * - 별도 저장소 없이 회원 한 명으로 만들어진다: 요청마다 회원·평점·거래글을
 *   그대로 읽어서 프로필, 평점, 소개글, 거래중/거래완료 상품을 보여준다.
 * - 주소를 받는 실제 페이지(`tdshop`)를 하나 두고 리라이트 규칙으로
 *   `pagename=tdshop&td_shop={id}` 에 연결한다. 그래야 정식 페이지로 처리되어
 *   상태 코드·제목·canonical 이 정상이고, 언어별 주소(/vi/tdshop/1/)도 그대로 동작한다.
 */
defined( 'ABSPATH' ) || exit;

class TD_Shop {

	const PAGE_SLUG      = 'tdshop';
	const OPTION_PAGE    = 'todaydeal_shop_page_id';
	const OPTION_ROUTE   = 'todaydeal_shop_route_ver';
	const QUERY_VAR      = 'td_shop';
	const META_INTRO     = '_todaydeal_shop_intro';
	const INTRO_MAX      = 500;
	const ACTIVE_LIMIT   = 24;
	const DONE_LIMIT     = 12;
	const REVIEW_LIMIT   = 6;
	const DEALER_LIMIT   = 24;
	const DEALER_ITEMS   = 2; // 딜러 카드에 보여 줄 최신 상품 수

	/** 신뢰도(평균 별점) 구간 — 목록 필터 `trust`. */
	const TRUST_RANGES = array(
		'top'  => array( 'min' => 4.5, 'max' => 5.0, 'labels' => array( '4.5 이상', 'Từ 4.5' ) ),
		'good' => array( 'min' => 3.5, 'max' => 4.49, 'labels' => array( '3.5 ~ 4.4', '3.5 - 4.4' ) ),
		'low'  => array( 'min' => 0, 'max' => 3.49, 'labels' => array( '3.5 미만', 'Dưới 3.5' ) ),
		'none' => array( 'min' => null, 'max' => null, 'labels' => array( '평가 없음', 'Chưa có đánh giá' ) ),
	);

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_route' ), 5 );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_filter( 'template_include', array( __CLASS__, 'template_include' ), 5 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'document_title_parts', array( __CLASS__, 'document_title' ) );
		add_filter( 'pre_get_document_title', array( __CLASS__, 'shop_document_title' ) );
		// Rank Math가 제목을 직접 만들므로 같이 바꿔 준다.
		add_filter( 'rank_math/frontend/title', array( __CLASS__, 'shop_document_title' ) );
		add_filter( 'rank_math/frontend/canonical', array( __CLASS__, 'canonical' ) );
		add_filter( 'get_canonical_url', array( __CLASS__, 'canonical' ), 20 );
		add_action( 'admin_post_td_shop_intro', array( __CLASS__, 'handle_intro_save' ) );
	}

	/* ---------------- 라우팅 ---------------- */

	public static function register_route() {
		self::page_id(); // 샵 주소를 받을 페이지를 보장한다(없으면 한 번만 만든다).
		add_rewrite_rule(
			'^' . self::PAGE_SLUG . '/([^/]+)/?$',
			'index.php?pagename=' . self::PAGE_SLUG . '&' . self::QUERY_VAR . '=$matches[1]',
			'top'
		);
		// 규칙이 새로 생겼으니 다음 요청에서 한 번만 리라이트를 다시 만든다.
		if ( get_option( self::OPTION_ROUTE ) !== TODAYDEAL_VERSION ) {
			update_option( self::OPTION_ROUTE, TODAYDEAL_VERSION, false );
			update_option( 'todaydeal_needs_rewrite_flush', 1 );
		}
	}

	public static function query_vars( $vars ) {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/** 샵 주소를 받을 실제 페이지 ID (없으면 만든다). */
	public static function page_id() {
		static $id = null;
		if ( null !== $id ) {
			return $id;
		}
		$id = (int) get_option( self::OPTION_PAGE );
		if ( $id && 'page' === get_post_type( $id ) && 'trash' !== get_post_status( $id ) ) {
			return $id;
		}
		$existing = get_page_by_path( self::PAGE_SLUG, OBJECT, 'page' );
		if ( $existing && 'trash' !== $existing->post_status ) {
			$id = (int) $existing->ID;
			update_option( self::OPTION_PAGE, $id, false );
			return $id;
		}
		$id = (int) wp_insert_post(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_name'      => self::PAGE_SLUG,
				'post_title'     => '개인샵 · Shop',
				'post_content'   => '',
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
			)
		);
		update_option( self::OPTION_PAGE, $id, false );
		return $id;
	}

	public static function is_shop_request() {
		return is_page( self::PAGE_SLUG );
	}

	public static function template_include( $template ) {
		if ( is_404() || ! self::is_shop_request() ) {
			return $template;
		}
		return TODAYDEAL_PLUGIN_DIR . 'templates/shop.php';
	}

	public static function enqueue() {
		if ( ! self::is_shop_request() ) {
			return;
		}
		wp_enqueue_style( 'todaydeal-frontend', plugins_url( 'assets/css/frontend.css', TODAYDEAL_PLUGIN_FILE ), array(), TODAYDEAL_VERSION );
	}

	/** 제목에 쓰는 문구를 주소 언어로 (화면 문구 사전, 없으면 원문). v0.13.0 */
	private static function tt( $text ) {
		return class_exists( 'TD_UI_I18n' ) ? TD_UI_I18n::t( $text ) : $text;
	}

	public static function document_title( $parts ) {
		if ( ! self::is_shop_request() ) {
			return $parts; // v0.13.0: 샵 주소가 아닌 화면(홈 등)의 제목은 건드리지 않는다.
		}
		$shop = self::current_shop();
		if ( $shop ) {
			$parts['title'] = $shop->display_name . ' · ' . self::tt( '개인샵' );
		} elseif ( self::is_directory() ) {
			$parts['title'] = self::tt( '딜러 목록' ) . ' · ' . self::tt( '개인샵' );
		}
		return $parts;
	}

	/** <title>: "닉네임 · 개인샵 · TodayDeal" — 목록은 "딜러 목록 · 개인샵 · TodayDeal" */
	public static function shop_document_title( $title ) {
		if ( ! self::is_shop_request() ) {
			return $title;
		}
		$shop = self::current_shop();
		if ( $shop ) {
			return $shop->display_name . ' · ' . self::tt( '개인샵' ) . ' · TodayDeal';
		}
		return self::is_directory() ? self::tt( '딜러 목록' ) . ' · ' . self::tt( '개인샵' ) . ' · TodayDeal' : $title;
	}

	public static function canonical( $url ) {
		$shop = self::current_shop();
		return $shop ? self::url( $shop->ID ) : $url;
	}

	/* ---------------- 주소·회원 ---------------- */

	/** 아이디 없는 /tdshop/ — 딜러(개인샵) 목록 요청인지. */
	public static function is_directory() {
		return null === self::current_shop() && '' === (string) get_query_var( self::QUERY_VAR );
	}

	/**
	 * 주소에 쓰는 회원 키(아이디 슬러그). `user_nicename` 이 비었거나
	 * 중복 위험이 있으면 로그인 아이디를 슬러그로 바꿔 쓴다.
	 */
	public static function shop_key( $user_id ) {
		$user = is_object( $user_id ) ? $user_id : get_userdata( (int) $user_id );
		if ( ! $user ) {
			return '';
		}
		$key = sanitize_title( (string) $user->user_nicename );
		if ( '' === $key ) {
			$key = sanitize_title( (string) $user->user_login );
		}
		return $key;
	}

	/** 개인샵 주소 (/tdshop/{아이디}/). 회원 ID 하나로 만들어지며 저장소를 쓰지 않는다. */
	public static function url( $user_id ) {
		$key = self::shop_key( $user_id );
		return home_url( '/' . self::PAGE_SLUG . '/' . ( '' !== $key ? $key : (int) $user_id ) . '/' );
	}

	/** JS에서 주소를 조립할 때 쓰는 접두 주소 (/tdshop/). */
	public static function url_base() {
		return home_url( '/' . self::PAGE_SLUG . '/' );
	}

	/**
	 * 주소의 키(아이디 슬러그)로 회원을 찾는다.
	 * 슬러그를 기본으로 하고, 예전 숫자 ID 주소도 계속 열리게 남겨 둔다.
	 *
	 * @return WP_User|null
	 */
	public static function find_user( $key ) {
		$key = trim( (string) $key );
		if ( '' === $key ) {
			return null;
		}
		$user = get_user_by( 'slug', sanitize_title( $key ) );
		if ( ! $user && ctype_digit( $key ) ) {
			$user = get_userdata( (int) $key );
		}
		if ( ! $user ) {
			$user = get_user_by( 'login', $key );
		}
		if ( ! $user || get_user_meta( $user->ID, TD_Users::META_DELETED, true ) ) {
			return null;
		}
		return $user;
	}

	/** 지금 보고 있는 개인샵의 주인 (샵 주소가 아니면 null). */
	public static function current_shop() {
		static $shop = false;
		if ( false !== $shop ) {
			return $shop;
		}
		$shop = null;
		if ( ! self::is_shop_request() ) {
			return $shop;
		}
		$shop = self::find_user( get_query_var( self::QUERY_VAR ) );
		return $shop;
	}

	/* ---------------- 표시용 데이터 ---------------- */

	/** @return array{active:int, completed:int} */
	public static function stats( $user_id ) {
		return array(
			'active'    => self::count_listings( $user_id, TD_Listings::ACTIVE_STATUSES ),
			'completed' => self::count_listings( $user_id, array( 'completed' ) ),
		);
	}

	private static function count_listings( $user_id, array $statuses ) {
		$query = new WP_Query(
			array(
				'post_type'      => TD_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'author'         => (int) $user_id,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array( array( 'key' => TD_Post_Type::META_STATUS, 'value' => $statuses, 'compare' => 'IN' ) ),
			)
		);
		return (int) $query->found_posts;
	}

	/** @return int[] 거래글 ID 목록 */
	public static function listings( $user_id, array $statuses, $limit = self::ACTIVE_LIMIT ) {
		return get_posts(
			array(
				'post_type'      => TD_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'author'         => (int) $user_id,
				'posts_per_page' => (int) $limit,
				'fields'         => 'ids',
				'orderby'        => 'date',
				'order'          => 'DESC',
				'meta_query'     => array( array( 'key' => TD_Post_Type::META_STATUS, 'value' => $statuses, 'compare' => 'IN' ) ),
			)
		);
	}

	/** @return array{count:int, average:float} 평점 평균·개수(평가 테이블에서 바로 계산). */
	public static function rating_summary( $user_id ) {
		$map = self::rating_summaries( array( (int) $user_id ) );
		return $map[ (int) $user_id ] ?? array( 'count' => 0, 'average' => 0.0 );
	}

	/** 여러 회원의 평점을 한 번에(딜러 목록용). @return array user_id => {count, average} */
	public static function rating_summaries( array $user_ids ) {
		$user_ids = array_values( array_unique( array_map( 'absint', $user_ids ) ) );
		$out      = array();
		if ( ! $user_ids ) {
			return $out;
		}
		global $wpdb;
		$in   = implode( ',', $user_ids );
		$rows = $wpdb->get_results(
			'SELECT ratee_user_id, COUNT(*) AS c, AVG(rating) AS a FROM ' . TD_DB::ratings() . " WHERE ratee_user_id IN ({$in}) GROUP BY ratee_user_id", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- ids are absint()ed above, table name from TD_DB.
			ARRAY_A
		);
		foreach ( (array) $rows as $row ) {
			$count = (int) $row['c'];
			$out[ (int) $row['ratee_user_id'] ] = array(
				'count'   => $count,
				'average' => $count ? round( (float) $row['a'], 1 ) : 0.0,
			);
		}
		foreach ( $user_ids as $id ) {
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array( 'count' => 0, 'average' => 0.0 );
			}
		}
		return $out;
	}

	/* ---------------- 개인샵 목록(딜러 목록) ---------------- */

	/** 목록 주소의 페이지 번호. 목록은 메인 쿼리를 안 써서 paged를 직접 읽는다. */
	public static function current_page() {
		return isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination.
	}

	/** 공개 거래글(판매중·예약중·완료)을 가진 회원 수 — 필터를 주면 그 조건에 맞는 수. */
	public static function dealer_count( array $filters = array() ) {
		global $wpdb;
		list( $author_sql, $author_args ) = self::author_sql( self::filter_author_ids( $filters ) );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.post_author) FROM {$wpdb->posts} p
				  JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				 WHERE p.post_type = %s AND p.post_status = 'publish' AND m.meta_value IN ('open','reserved','completed'){$author_sql}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core tables.
				array_merge( array( TD_Post_Type::META_STATUS, TD_Post_Type::POST_TYPE ), $author_args )
			)
		);
	}

	/**
	 * 딜러(개인샵) 목록: 공개 거래글을 가진 회원을 거래중 건수 → 최근 활동 순으로.
	 *
	 * @return array<int, array{user:WP_User, key:string, active:int, completed:int, fav_count:int, rating:array, intro:string, city:string, country:string}>
	 */
	public static function dealers( $page = 1, $limit = self::DEALER_LIMIT, array $filters = array() ) {
		global $wpdb;
		$limit  = max( 1, (int) $limit );
		$offset = max( 0, ( (int) $page - 1 ) * $limit );
		list( $author_sql, $author_args ) = self::author_sql( self::filter_author_ids( $filters ) );
		// 정렬: 기본 최신등록순(최근 상품 등록 순), 최신거래순(최근 거래 완료 순), 즐겨찾기순(담긴 하트 많은 순).
		$sort      = (string) ( $filters['sort'] ?? '' );
		$fav_table = TD_DB::favorites();
		if ( 'fav' === $sort ) {
			$order_sql = 'fav_count DESC, last_date DESC';
		} elseif ( 'deal' === $sort ) {
			$order_sql = 'last_done DESC, last_date DESC';
		} else {
			$order_sql = 'last_date DESC';
		}
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.post_author AS user_id,
				        SUM(CASE WHEN m.meta_value IN ('open','reserved') THEN 1 ELSE 0 END) AS active_count,
				        SUM(CASE WHEN m.meta_value = 'completed' THEN 1 ELSE 0 END) AS done_count,
				        MAX(p.post_date) AS last_date,
				        MAX(CASE WHEN m.meta_value = 'completed' THEN p.post_date END) AS last_done,
				        COALESCE(MAX(td_fav.c), 0) AS fav_count
				   FROM {$wpdb->posts} p
				   JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				   LEFT JOIN ( SELECT object_id, COUNT(*) AS c FROM {$fav_table} WHERE object_type = %s GROUP BY object_id ) td_fav ON td_fav.object_id = p.post_author
				  WHERE p.post_type = %s AND p.post_status = 'publish' AND m.meta_value IN ('open','reserved','completed'){$author_sql}
				  GROUP BY p.post_author
				  ORDER BY {$order_sql}
				  LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core tables.
				array_merge( array( TD_Post_Type::META_STATUS, TD_Favorites::DEALER, TD_Post_Type::POST_TYPE ), $author_args, array( $limit, $offset ) )
			),
			ARRAY_A
		);

		$items = array();
		$ids   = array();
		foreach ( (array) $rows as $row ) {
			$user = get_userdata( (int) $row['user_id'] );
			if ( ! $user || get_user_meta( $user->ID, TD_Users::META_DELETED, true ) ) {
				continue;
			}
			$ids[]   = $user->ID;
			$items[] = array(
				'user'      => $user,
				'key'       => self::shop_key( $user ),
				'active'    => (int) $row['active_count'],
				'completed' => (int) $row['done_count'],
				'fav_count' => (int) $row['fav_count'],
				'intro'     => self::intro( $user->ID ),
				'city'      => (string) get_user_meta( $user->ID, TD_Users::META_CITY, true ),
				'country'   => (string) get_user_meta( $user->ID, TD_Region::META_COUNTRY_NAME, true ),
			);
		}

		$ratings = self::rating_summaries( $ids );
		$minis   = self::mini_listings( $ids, self::DEALER_ITEMS );
		TD_Favorites::prime( TD_Favorites::DEALER, $ids );
		foreach ( $items as &$item ) {
			$item['rating'] = $ratings[ $item['user']->ID ] ?? array( 'count' => 0, 'average' => 0.0 );
			$item['items']  = $minis[ $item['user']->ID ] ?? array();
		}
		unset( $item );

		return $items;
	}

	/** 목록 필터(검색어·지역·신뢰도·정렬)를 URL에서 읽어 정리한다. */
	public static function list_filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$sort   = sanitize_key( wp_unslash( $_GET['sort'] ?? '' ) );
		$trust  = sanitize_key( wp_unslash( $_GET['trust'] ?? '' ) );
		$region = sanitize_key( wp_unslash( $_GET['region'] ?? '' ) );
		$filters = array(
			'q'      => trim( sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) ) ),
			'region' => isset( TD_Listings::PLACE_PRESETS[ $region ] ) ? $region : '',
			'trust'  => isset( self::TRUST_RANGES[ $trust ] ) ? $trust : '',
			'sort'   => in_array( $sort, array( 'deal', 'new', 'fav' ), true ) ? $sort : '',
		);
		// phpcs:enable
		return $filters;
	}

	/** 필터를 유지한 목록 주소(빈 값은 지운다). */
	public static function list_url( array $filters = array(), $paged = 1 ) {
		$args = array_filter(
			array(
				'q'      => (string) ( $filters['q'] ?? '' ),
				'region' => (string) ( $filters['region'] ?? '' ),
				'trust'  => (string) ( $filters['trust'] ?? '' ),
				'sort'   => (string) ( $filters['sort'] ?? '' ),
			)
		);
		if ( (int) $paged > 1 ) {
			$args['paged'] = (int) $paged;
		}
		return add_query_arg( $args, self::url_base() );
	}

	/**
	 * 필터에 맞는 회원 ID 집합. 필터가 없으면 null(= 제한 없음),
	 * 조건에 맞는 회원이 없으면 빈 배열.
	 *
	 * @return int[]|null
	 */
	public static function filter_author_ids( array $filters ) {
		$q      = trim( (string) ( $filters['q'] ?? '' ) );
		$region = (string) ( $filters['region'] ?? '' );
		$trust  = (string) ( $filters['trust'] ?? '' );
		if ( '' === $q && '' === $region && '' === $trust ) {
			return null;
		}
		global $wpdb;
		$sets = array();

		// 지역: 그 지역으로 등록된 공개 거래글을 가진 회원.
		if ( '' !== $region && isset( TD_Listings::PLACE_PRESETS[ $region ] ) ) {
			$aliases = (array) TD_Listings::PLACE_PRESETS[ $region ]['aliases'];
			$holders = implode( ',', array_fill( 0, count( $aliases ), '%s' ) );
			$sets[]  = array_map(
				'absint',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT p.post_author FROM {$wpdb->posts} p
						   JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
						   JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = %s
						  WHERE p.post_type = %s AND p.post_status = 'publish'
						    AND m.meta_value IN ('open','reserved','completed') AND c.meta_value IN ({$holders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core tables.
						array_merge( array( TD_Post_Type::META_STATUS, TD_Post_Type::META_CITY, TD_Post_Type::POST_TYPE ), $aliases )
					)
				)
			);
		}

		// 검색어: 닉네임·로그인 아이디·슬러그, 또는 상품명·거래장소.
		if ( '' !== $q ) {
			$like    = '%' . $wpdb->esc_like( $q ) . '%';
			$by_name = (array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->users} WHERE display_name LIKE %s OR user_login LIKE %s OR user_nicename LIKE %s",
					$like,
					$like,
					$like
				)
			);
			$by_content = (array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT p.post_author FROM {$wpdb->posts} p
					   JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
					   LEFT JOIN {$wpdb->postmeta} pl ON pl.post_id = p.ID AND pl.meta_key IN (%s, %s)
					  WHERE p.post_type = %s AND p.post_status = 'publish'
					    AND m.meta_value IN ('open','reserved','completed')
					    AND (p.post_title LIKE %s OR pl.meta_value LIKE %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core tables.
					TD_Post_Type::META_STATUS,
					TD_Post_Type::META_PLACE_NAME,
					TD_Post_Type::META_PREFERRED_PLACE,
					TD_Post_Type::POST_TYPE,
					$like,
					$like
				)
			);
			$sets[] = array_values( array_map( 'absint', array_merge( $by_name, $by_content ) ) );
		}

		// 신뢰도: 평균 별점 구간 또는 “평가 없음”.
		if ( '' !== $trust && isset( self::TRUST_RANGES[ $trust ] ) ) {
			$range = self::TRUST_RANGES[ $trust ];
			$table = TD_DB::ratings();
			if ( null === $range['min'] ) {
				$sets[] = array_map( 'absint', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE ID NOT IN (SELECT ratee_user_id FROM {$table})" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from TD_DB.
			} else {
				$sets[] = array_map(
					'absint',
					(array) $wpdb->get_col(
						$wpdb->prepare( "SELECT ratee_user_id FROM {$table} GROUP BY ratee_user_id HAVING AVG(rating) BETWEEN %f AND %f", $range['min'], $range['max'] ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from TD_DB.
					)
				);
			}
		}

		if ( ! $sets ) {
			return null;
		}
		$ids = array_shift( $sets );
		foreach ( $sets as $set ) {
			$ids = array_intersect( $ids, $set );
		}
		return array_values( array_unique( array_map( 'absint', $ids ) ) );
	}

	/** 회원 제한 SQL 조각과 바인딩 값. null 이면 제한 없음. */
	private static function author_sql( $author_ids ) {
		if ( null === $author_ids ) {
			return array( '', array() );
		}
		if ( ! $author_ids ) {
			return array( ' AND 1 = 0', array() );
		}
		return array(
			' AND p.post_author IN (' . implode( ',', array_fill( 0, count( $author_ids ), '%d' ) ) . ')',
			$author_ids,
		);
	}

	/**
	 * 딜러 카드에 넣을 최신 상품(기본 2개). 거래중을 먼저, 그 다음 최신순.
	 *
	 * @return array<int, array<int, array{id:int, url:string, title:string, price:string, thumb:string, completed:bool}>>	 */
	public static function mini_listings( array $user_ids, $per_user = self::DEALER_ITEMS ) {
		$user_ids = array_values( array_unique( array_map( 'absint', $user_ids ) ) );
		$per_user = max( 1, (int) $per_user );
		if ( ! $user_ids ) {
			return array();
		}
		global $wpdb;
		$in    = implode( ',', $user_ids );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_author, m.meta_value AS status
				   FROM {$wpdb->posts} p
				   JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				  WHERE p.post_type = %s AND p.post_status = 'publish'
				    AND p.post_author IN ({$in}) AND m.meta_value IN ('open','reserved','completed')
				  ORDER BY (CASE WHEN m.meta_value IN ('open','reserved') THEN 0 ELSE 1 END), p.post_date DESC
				  LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ids are absint()ed.
				TD_Post_Type::META_STATUS,
				TD_Post_Type::POST_TYPE,
				count( $user_ids ) * ( $per_user * 4 )
			),
			ARRAY_A
		);

		$picked = array();
		foreach ( (array) $rows as $row ) {
			$author = (int) $row['post_author'];
			if ( count( $picked[ $author ] ?? array() ) >= $per_user ) {
				continue;
			}
			$picked[ $author ][] = $row;
		}

		$post_ids = array();
		foreach ( $picked as $list ) {
			foreach ( $list as $row ) {
				$post_ids[] = (int) $row['ID'];
			}
		}
		if ( $post_ids ) {
			update_meta_cache( 'post', $post_ids );
			TD_Favorites::prime( TD_Favorites::LISTING, $post_ids );
		}

		$out = array();
		foreach ( $picked as $author => $list ) {
			$out[ $author ] = array();
			foreach ( $list as $row ) {
				$id     = (int) $row['ID'];
				$media  = json_decode( (string) get_post_meta( $id, TD_Post_Type::META_MEDIA_IDS, true ) ?: '[]', true );
				$image  = $media ? wp_get_attachment_image_url( (int) $media[0], 'thumbnail' ) : get_the_post_thumbnail_url( $id, 'thumbnail' );
				$out[ $author ][] = array(
					'id'        => $id,
					'url'       => (string) get_permalink( $id ),
					'title'     => get_the_title( $id ),
					'price'     => TD_Frontend_Views::price_html(
						array(
							'listing_type' => (string) get_post_meta( $id, TD_Post_Type::META_LISTING_TYPE, true ),
							'price_min'    => (string) get_post_meta( $id, TD_Post_Type::META_PRICE_MIN, true ),
							'price_max'    => (string) get_post_meta( $id, TD_Post_Type::META_PRICE_MAX, true ),
							'currency'     => (string) get_post_meta( $id, TD_Post_Type::META_CURRENCY, true ) ?: TD_Listings::DEFAULT_CURRENCY,
						)
					),
					'thumb'     => (string) $image,
					'time'      => self::time_short( get_post_timestamp( $id ) ),
					'fav'       => TD_Favorites::count( TD_Favorites::LISTING, $id ),
					'completed' => 'completed' === (string) $row['status'],
				);
			}
		}
		return $out;
	}

	/**
	 * 등록 시각 표기: 1시간 이내 "12분 전", 24시간 이내 "3시간 전", 그 이후 "5일 전".
	 *
	 * @return string[] array( 한국어, 베트남어 )
	 */
	public static function time_short( $timestamp ) {
		$diff = max( 0, time() - (int) $timestamp );
		if ( $diff < HOUR_IN_SECONDS ) {
			$n = max( 1, (int) floor( $diff / MINUTE_IN_SECONDS ) );
			return array( "{$n}분 전", "{$n} phút trước" );
		}
		if ( $diff < DAY_IN_SECONDS ) {
			$n = (int) floor( $diff / HOUR_IN_SECONDS );
			return array( "{$n}시간 전", "{$n} giờ trước" );
		}
		$n = (int) floor( $diff / DAY_IN_SECONDS );
		return array( "{$n}일 전", "{$n} ngày trước" );
	}

	/** @return array 받은 평가(최신순). */	public static function reviews( $user_id, $limit = self::REVIEW_LIMIT ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . TD_DB::ratings() . ' WHERE ratee_user_id = %d ORDER BY created_at DESC, id DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from TD_DB.
				(int) $user_id,
				(int) $limit
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/** ★★★★☆ — 색만으로 전달하지 않도록 옆에 숫자·개수를 함께 표시한다. */
	public static function stars_html( $average ) {
		$full = max( 0, min( 5, (int) floor( (float) $average ) ) );
		$html = '<span class="td-stars" aria-hidden="true">' . str_repeat( '★', $full );
		if ( $full < 5 ) {
			$html .= '<span class="is-off">' . str_repeat( '★', 5 - $full ) . '</span>';
		}
		return $html . '</span>';
	}

	/** 소개글: 개인샵 소개 → 회원 소개(워드프레스 프로필 소개). */
	public static function intro( $user_id ) {
		$intro = trim( (string) get_user_meta( $user_id, self::META_INTRO, true ) );
		if ( '' === $intro ) {
			$user  = get_userdata( $user_id );
			$intro = $user ? trim( (string) $user->description ) : '';
		}
		return $intro;
	}

	/* ---------------- 소개글 저장 (샵 주인·관리자) ---------------- */

	public static function handle_intro_save() {
		$shop_user_id = isset( $_POST['shop_user_id'] ) ? absint( wp_unslash( $_POST['shop_user_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.
		check_admin_referer( 'td_shop_intro_' . $shop_user_id );

		$viewer = get_current_user_id();
		if ( ! $shop_user_id || ! $viewer || ( $viewer !== $shop_user_id && ! current_user_can( 'edit_users' ) ) ) {
			wp_die( esc_html__( '이 샵의 소개글을 수정할 권한이 없습니다.', 'todaydeal' ), 403 );
		}

		$intro = isset( $_POST['shop_intro'] ) ? sanitize_textarea_field( wp_unslash( $_POST['shop_intro'] ) ) : '';
		$intro = trim( mb_substr( $intro, 0, self::INTRO_MAX ) );
		if ( '' === $intro ) {
			delete_user_meta( $shop_user_id, self::META_INTRO );
		} else {
			update_user_meta( $shop_user_id, self::META_INTRO, $intro );
		}

		wp_safe_redirect( add_query_arg( 'td_shop_saved', '1', self::url( $shop_user_id ) ) );
		exit;
	}
}
