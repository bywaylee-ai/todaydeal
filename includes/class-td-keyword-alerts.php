<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 원하는 제품 알림(키워드 알림).
 *
 * 검색 결과가 없을 때 사용자가 키워드·지역·기간을 지정해 두면, 그 키워드에
 * 맞는 거래글이 `open`(판매중)으로 등록될 때 이메일로 알려 준다. 지정한
 * 날짜(베트남 표준시 23:59)가 지나면 알림은 꺼진다(status=expired).
 *
 * 저장: 사용자 메타 `_todaydeal_keyword_alerts` (알림 배열). 스키마 변경 없음.
 * 매칭: 키워드를 공백으로 나눈 모든 단어가 제목·설명·상품명에 포함(대소문자 무시)
 *       + 지역을 지정했으면 그 도시. 작성자 본인 글과 이미 알린 글은 제외.
 */
class TD_Keyword_Alerts {

	const META          = '_todaydeal_keyword_alerts';
	const HOOK_CHECK    = 'todaydeal_keyword_alert_check';
	const HOOK_EXPIRE   = 'todaydeal_keyword_alerts_expire';
	const DURATIONS     = array( 1, 5, 7, 10 ); // 빠른 선택 칩(일)
	const MAX_DAYS      = 30;                   // 달력으로 고를 수 있는 최대 기간
	const MAX_ACTIVE    = 10;                   // 사용자당 활성 알림 수
	const MAX_KEYWORD   = 50;
	const TIMEZONE      = 'Asia/Ho_Chi_Minh';
	const ENDPOINT      = 'td-alerts';          // 내 계정 > 내 알림 (/my-account/td-alerts/)

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'added_post_meta', array( __CLASS__, 'on_status_meta' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_status_meta' ), 10, 4 );
		add_action( self::HOOK_CHECK, array( __CLASS__, 'check_listing' ) );
		add_action( self::HOOK_EXPIRE, array( __CLASS__, 'expire_all' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );

		// 내 계정(WooCommerce) › 내 알림 메뉴.
		add_action( 'init', array( __CLASS__, 'add_endpoint' ), 5 );
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu_item' ) );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', array( __CLASS__, 'endpoint_title' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( __CLASS__, 'render_account' ) );

		// 헤더: 계정 아이콘(WooCommerce 고객 계정 블록) 왼쪽에 🔔, 알림 창은 페이지 끝에 한 번.
		add_filter( 'render_block_woocommerce/customer-account', array( __CLASS__, 'header_bell' ) );
		add_action( 'wp_footer', array( __CLASS__, 'footer_dialog' ), 5 );
	}

	/** 이번 요청에서 알림 창을 이미 그렸는지(목록 화면 템플릿이 먼저 그릴 수 있다). */
	private static $dialog_rendered = false;

	/** 🔔 버튼. 로그인: 알림 창 열기 + 켜진 알림 수 배지, 비로그인: 로그인 후 돌아와 창을 연다. */
	public static function bell_html( $extra_class = '' ) {
		$label = '원하는 제품 알림 · Báo khi có hàng';
		$icon  = '<svg class="td-bell-icon" viewBox="0 0 24 24" width="1em" height="1em" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>';
		if ( ! is_user_logged_in() ) {
			return sprintf( '<a class="td-bell %s" href="%s" title="%s">%s<span class="td-sr-only">%s</span></a>', esc_attr( $extra_class ), esc_url( self::login_url() ), esc_attr( $label ), $icon, esc_html( $label ) . ' <span>' . esc_html( '(로그인)' ) . '</span>' );
		}
		$count = self::active_count( get_current_user_id() );
		return sprintf(
			'<button type="button" class="td-bell td-alert-trigger %s" aria-haspopup="dialog" aria-controls="td-alert" title="%s">%s<span class="td-sr-only">%s</span><span class="td-bell-count"%s>%d<span class="td-sr-only">개 켜짐</span></span></button>',
			esc_attr( $extra_class ),
			esc_attr( $label ),
			$icon,
			esc_html( $label ),
			$count ? '' : ' hidden',
			$count
		);
	}

	public static function header_bell( $html ) {
		if ( is_admin() || wp_is_json_request() ) {
			return $html;
		}
		return '<div class="td-hbell">' . self::bell_html() . '</div>' . $html;
	}

	public static function footer_dialog() {
		if ( self::$dialog_rendered || ! is_user_logged_in() || ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( self::ENDPOINT ) ) ) {
			return;
		}
		$q    = sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$city = sanitize_key( wp_unslash( $_GET['city'] ?? ( $_COOKIE[ TD_Region::COOKIE ] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<div class="td-page td-alert-host">';
		self::render_dialog( $q, $city );
		echo '</div>';
	}

	public static function add_endpoint() {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
		if ( '1' !== get_option( 'todaydeal_alerts_endpoint' ) ) {
			update_option( 'todaydeal_alerts_endpoint', '1' );
			update_option( 'todaydeal_needs_rewrite_flush', 1 ); // TD_Install::maybe_flush_rewrite_rules (init 20)
		}
	}

	public static function query_vars( $vars ) {
		$vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $vars;
	}

	public static function menu_item( $items ) {
		$new = array();
		foreach ( $items as $key => $label ) {
			if ( 'customer-logout' === $key ) {
				$new[ self::ENDPOINT ] = '내 알림 · Thông báo';
			}
			$new[ $key ] = $label;
		}
		if ( ! isset( $new[ self::ENDPOINT ] ) ) {
			$new[ self::ENDPOINT ] = '내 알림 · Thông báo';
		}
		return $new;
	}

	public static function endpoint_title() {
		return '원하는 제품 알림 · Báo khi có hàng';
	}

	/** 내 알림 관리 페이지 URL(로그인 안 되어 있으면 WooCommerce가 로그인 화면을 보여 준다). */
	public static function manage_url() {
		if ( function_exists( 'wc_get_account_endpoint_url' ) ) {
			return wc_get_account_endpoint_url( self::ENDPOINT );
		}
		return self::login_url();
	}

	public static function active_count( $user_id ) {
		return count( array_filter( self::get_alerts( $user_id ), fn( $a ) => 'active' === $a['status'] ) );
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK_EXPIRE ) ) {
			wp_schedule_event( time(), 'hourly', self::HOOK_EXPIRE );
		}
	}

	/* ---------------------------------------------------------------
	 * 저장소
	 * ------------------------------------------------------------- */

	/** 사용자의 알림 목록(만료 처리 반영). */
	public static function get_alerts( $user_id ) {
		$alerts  = get_user_meta( $user_id, self::META, true );
		$alerts  = is_array( $alerts ) ? $alerts : array();
		$changed = false;
		foreach ( $alerts as $i => $alert ) {
			if ( 'active' === $alert['status'] && (int) $alert['expires_at'] <= time() ) {
				$alerts[ $i ]['status'] = 'expired';
				$changed                = true;
			}
		}
		if ( $changed ) {
			update_user_meta( $user_id, self::META, $alerts );
		}
		return $alerts;
	}

	private static function save_alerts( $user_id, array $alerts ) {
		// 만료된 알림은 최근 20개만 남긴다.
		$active  = array_filter( $alerts, fn( $a ) => 'active' === $a['status'] );
		$expired = array_slice( array_filter( $alerts, fn( $a ) => 'active' !== $a['status'] ), -20 );
		update_user_meta( $user_id, self::META, array_values( array_merge( $expired, $active ) ) );
	}

	/** "Y-m-d" → 그날 23:59:59(베트남 표준시)의 UTC 타임스탬프. */
	public static function end_of_day( $ymd ) {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $ymd, new DateTimeZone( self::TIMEZONE ) );
		return $date ? $date->setTime( 23, 59, 59 )->getTimestamp() : 0;
	}

	public static function today() {
		return new DateTimeImmutable( 'now', new DateTimeZone( self::TIMEZONE ) );
	}

	public static function create( $user_id, $keyword, $city, $expires_on ) {
		$keyword = trim( preg_replace( '/\s+/u', ' ', sanitize_text_field( (string) $keyword ) ) );
		if ( '' === $keyword ) {
			return TD_Response::error( 'VALIDATION_ERROR', '알림 받을 키워드를 입력해주세요.', array( 'field' => 'keyword' ) );
		}
		if ( mb_strlen( $keyword ) > self::MAX_KEYWORD ) {
			return TD_Response::error( 'VALIDATION_ERROR', sprintf( '키워드는 %d자 이내로 입력해주세요.', self::MAX_KEYWORD ), array( 'field' => 'keyword' ) );
		}
		$city = sanitize_key( (string) $city );
		if ( '' !== $city && ! isset( TD_Listings::PLACE_PRESETS[ $city ] ) ) {
			$city = '';
		}

		$expires_at = self::end_of_day( $expires_on );
		$today      = self::today();
		$min        = self::end_of_day( $today->format( 'Y-m-d' ) );
		$max        = self::end_of_day( $today->modify( '+' . self::MAX_DAYS . ' days' )->format( 'Y-m-d' ) );
		if ( ! $expires_at || $expires_at < $min || $expires_at > $max ) {
			return TD_Response::error( 'VALIDATION_ERROR', sprintf( '알림 종료일은 오늘부터 %d일 이내로 선택해주세요.', self::MAX_DAYS ), array( 'field' => 'expires_on' ) );
		}

		$alerts = self::get_alerts( $user_id );
		$active = count( array_filter( $alerts, fn( $a ) => 'active' === $a['status'] ) );
		// 같은 키워드·지역의 알림이 있으면 기간만 바꾼다(끝난 알림이면 다시 켠다).
		foreach ( $alerts as $i => $alert ) {
			if ( $alert['city'] === $city && 0 === strcasecmp( $alert['keyword'], $keyword ) ) {
				if ( 'active' !== $alert['status'] && $active >= self::MAX_ACTIVE ) {
					break;
				}
				$alerts[ $i ]['expires_at'] = $expires_at;
				$alerts[ $i ]['status']     = 'active';
				self::save_alerts( $user_id, $alerts );
				return self::format( $alerts[ $i ] ) + array( 'updated' => true );
			}
		}
		if ( $active >= self::MAX_ACTIVE ) {
			return TD_Response::error( 'LIMIT_EXCEEDED', sprintf( '알림은 최대 %d개까지 설정할 수 있습니다. 기존 알림을 삭제해주세요.', self::MAX_ACTIVE ) );
		}

		$alert    = array(
			'id'         => wp_generate_uuid4(),
			'keyword'    => $keyword,
			'city'       => $city,
			'expires_at' => $expires_at,
			'created_at' => time(),
			'status'     => 'active',
			'notified'   => array(),
		);
		$alerts[] = $alert;
		self::save_alerts( $user_id, $alerts );
		return self::format( $alert ) + array( 'updated' => false );
	}

	public static function delete( $user_id, $alert_id ) {
		$alerts = self::get_alerts( $user_id );
		$left   = array_values( array_filter( $alerts, fn( $a ) => $a['id'] !== $alert_id ) );
		if ( count( $left ) === count( $alerts ) ) {
			return TD_Response::error( 'NOT_FOUND', '알림을 찾을 수 없습니다.' );
		}
		update_user_meta( $user_id, self::META, $left );
		return true;
	}

	public static function format( array $alert ) {
		return array(
			'alert_id'   => $alert['id'],
			'keyword'    => $alert['keyword'],
			'city'       => $alert['city'] ?: null,
			'city_label' => $alert['city'] ? TD_Listings::PLACE_PRESETS[ $alert['city'] ]['label'] : null,
			'expires_at' => gmdate( 'c', (int) $alert['expires_at'] ),
			'expires_on' => wp_date( 'Y-m-d', (int) $alert['expires_at'], new DateTimeZone( self::TIMEZONE ) ),
			'status'     => $alert['status'],
			'notified_count' => count( (array) $alert['notified'] ),
		);
	}

	/** 매일 정시: 기간이 지난 알림을 끈다. */
	public static function expire_all() {
		foreach ( get_users( array( 'meta_key' => self::META, 'fields' => 'ID' ) ) as $user_id ) {
			self::get_alerts( (int) $user_id );
		}
	}

	/* ---------------------------------------------------------------
	 * 매칭 · 발송
	 * ------------------------------------------------------------- */

	/** 거래글 상태가 open이 되면 30초 뒤 매칭(제목·카테고리 저장이 끝난 뒤). */
	public static function on_status_meta( $meta_id, $post_id, $meta_key, $meta_value ) {
		if ( TD_Post_Type::META_STATUS !== $meta_key || 'open' !== $meta_value ) {
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK_CHECK, array( (int) $post_id ) ) ) {
			wp_schedule_single_event( time() + 30, self::HOOK_CHECK, array( (int) $post_id ) );
		}
	}

	public static function matches( array $alert, array $listing, $haystack ) {
		if ( $alert['city'] ) {
			$aliases = array_map( 'strtolower', TD_Listings::PLACE_PRESETS[ $alert['city'] ]['aliases'] ?? array() );
			if ( ! in_array( strtolower( (string) $listing['location']['city'] ), $aliases, true ) ) {
				return false;
			}
		}
		foreach ( preg_split( '/\s+/u', mb_strtolower( $alert['keyword'] ) ) as $word ) {
			if ( '' !== $word && false === mb_strpos( $haystack, $word ) ) {
				return false;
			}
		}
		return true;
	}

	public static function check_listing( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || 'open' !== get_post_meta( $post_id, TD_Post_Type::META_STATUS, true ) ) {
			return;
		}
		$listing = TD_Listings::get( $post_id );
		if ( is_wp_error( $listing ) || ! is_array( $listing ) ) {
			return;
		}
		$item_names = implode( ' ', wp_list_pluck( (array) $listing['items'], 'name' ) );
		$haystack   = mb_strtolower( wp_strip_all_tags( $listing['title'] . ' ' . $listing['description'] . ' ' . $listing['product_name'] . ' ' . $item_names ) );
		$sent     = 0;

		foreach ( get_users( array( 'meta_key' => self::META, 'fields' => 'ID' ) ) as $user_id ) {
			$user_id = (int) $user_id;
			if ( $user_id === (int) $listing['owner_user_id'] ) {
				continue;
			}
			$alerts  = self::get_alerts( $user_id );
			$changed = false;
			foreach ( $alerts as $i => $alert ) {
				if ( 'active' !== $alert['status'] || in_array( (int) $post_id, (array) $alert['notified'], true ) ) {
					continue;
				}
				if ( ! self::matches( $alert, $listing, $haystack ) ) {
					continue;
				}
				if ( self::send( $user_id, $alert, $listing ) ) {
					$alerts[ $i ]['notified'][] = (int) $post_id;
					$changed                    = true;
					$sent++;
				}
			}
			if ( $changed ) {
				update_user_meta( $user_id, self::META, $alerts );
			}
		}
		if ( $sent ) {
			TD_Audit_Log::record( 'keyword_alert_sent', 'listing', $post_id, 'success', array( 'count' => $sent ) );
		}
	}

	private static function send( $user_id, array $alert, array $listing ) {
		$user = get_userdata( $user_id );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			return false;
		}
		$link    = get_permalink( $listing['listing_id'] );
		$price   = number_format( (float) $listing['price_min'] ) . ' ' . $listing['currency'];
		$until   = wp_date( 'Y-m-d', (int) $alert['expires_at'], new DateTimeZone( self::TIMEZONE ) );
		$site    = get_bloginfo( 'name' );
		$subject = sprintf( '[%s] "%s" 알림: 원하는 제품이 등록되었습니다 · Có tin đăng mới', $site, $alert['keyword'] );
		$body    = implode( "\n", array(
			sprintf( '%s님, 알림을 설정한 키워드 "%s"에 맞는 거래글이 등록되었습니다.', $user->display_name, $alert['keyword'] ),
			sprintf( 'Có tin đăng mới phù hợp với từ khóa "%s".', $alert['keyword'] ),
			'',
			'■ ' . $listing['title'],
			'   ' . $price . ' · ' . trim( $listing['location']['city'] . ' ' . $listing['location']['place_name'] ),
			'   ' . $link,
			'',
			sprintf( '이 알림은 %s까지 유지됩니다. · Thông báo có hiệu lực đến %s.', $until, $until ),
			'',
			'알림 관리(기간 변경·끄기) · Quản lý thông báo:',
			self::manage_url(),
		) );
		return (bool) wp_mail( $user->user_email, $subject, $body );
	}

	/* ---------------------------------------------------------------
	 * REST
	 * ------------------------------------------------------------- */

	public static function register_routes() {
		$login = function () {
			return is_user_logged_in() ? true : TD_Response::error( 'AUTHENTICATION_REQUIRED', '로그인이 필요합니다.' );
		};
		register_rest_route( 'todaydeal/v1', '/keyword-alerts', array(
			array(
				'methods'             => 'GET',
				'permission_callback' => $login,
				'callback'            => function () {
					return TD_Response::success( array( 'items' => array_map( array( __CLASS__, 'format' ), array_reverse( self::get_alerts( get_current_user_id() ) ) ) ) );
				},
			),
			array(
				'methods'             => 'POST',
				'permission_callback' => $login,
				'callback'            => function ( WP_REST_Request $request ) {
					$limited = TD_Rate_Limiter::check( 'keyword_alert', get_current_user_id(), 20, HOUR_IN_SECONDS );
					if ( is_wp_error( $limited ) ) {
						return $limited;
					}
					$result = self::create( get_current_user_id(), $request['keyword'], $request['city'], $request['expires_on'] );
					return is_wp_error( $result ) ? $result : TD_Response::success( $result );
				},
			),
		) );
		register_rest_route( 'todaydeal/v1', '/keyword-alerts/(?P<id>[a-f0-9-]{36})', array(
			'methods'             => 'DELETE',
			'permission_callback' => $login,
			'callback'            => function ( WP_REST_Request $request ) {
				$result = self::delete( get_current_user_id(), (string) $request['id'] );
				return is_wp_error( $result ) ? $result : TD_Response::success( array( 'deleted' => true ) );
			},
		) );
	}

	/* ---------------------------------------------------------------
	 * 프런트엔드
	 * ------------------------------------------------------------- */

	public static function enqueue() {
		// 헤더 🔔가 모든 페이지에 있으므로 스타일·스크립트도 전 페이지에서 불러온다.
		wp_enqueue_style( 'todaydeal-frontend', plugins_url( 'assets/css/frontend.css', TODAYDEAL_PLUGIN_FILE ), array(), TODAYDEAL_VERSION );
		wp_enqueue_script( 'todaydeal-keyword-alert', plugins_url( 'assets/js/keyword-alert.js', TODAYDEAL_PLUGIN_FILE ), array(), TODAYDEAL_VERSION, true );
		wp_localize_script( 'todaydeal-keyword-alert', 'tdAlert', array(
			'endpoint' => esc_url_raw( rest_url( 'todaydeal/v1/keyword-alerts' ) ),
			'nonce'    => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'loggedIn' => is_user_logged_in(),
			'today'    => self::today()->format( 'Y-m-d' ),
			'maxDays'  => self::MAX_DAYS,
		) );
	}

	/**
	 * 알림 만들기 폼 + 내 알림 목록. 목록 화면의 대화상자와 내 계정 페이지가 함께 쓴다.
	 * $with_city_select: true면 지역을 고를 수 있는 select, false면 현재 지역 고정 표시.
	 */
	public static function render_form( $keyword = '', $city = '', $with_city_select = false ) {
		$city = isset( TD_Listings::PLACE_PRESETS[ $city ] ) ? $city : '';
		?>
		<form class="td-alert-form" id="td-alert-form" novalidate>
			<label class="td-alert-label" for="td-alert-keyword">키워드 · <span lang="vi">Từ khóa</span></label>
			<input type="text" id="td-alert-keyword" name="keyword" maxlength="<?php echo (int) self::MAX_KEYWORD; ?>" required value="<?php echo esc_attr( $keyword ); ?>" placeholder="예: 아이폰 13 · VD: iPhone 13">
			<?php if ( $with_city_select ) : ?>
				<label class="td-alert-label" for="td-alert-city">지역 · <span lang="vi">Khu vực</span></label>
				<select id="td-alert-city" name="city">
					<option value="">전체 · Toàn quốc</option>
					<?php foreach ( TD_Listings::PLACE_PRESETS as $slug => $preset ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $city, $slug ); ?>><?php echo esc_html( $preset['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
			<?php else : ?>
				<input type="hidden" name="city" value="<?php echo esc_attr( $city ); ?>">
				<p class="td-alert-note">지역 · <span lang="vi">Khu vực</span>: <strong><?php echo esc_html( $city ? TD_Listings::PLACE_PRESETS[ $city ]['label'] : '전체 · Toàn quốc' ); ?></strong></p>
			<?php endif; ?>

			<fieldset class="td-alert-period">
				<legend class="td-alert-label">알림 기간 · <span lang="vi">Thời hạn</span></legend>
				<div class="td-chips td-alert-chips">
					<?php foreach ( self::DURATIONS as $days ) : ?>
						<button type="button" class="td-chip" data-days="<?php echo (int) $days; ?>" aria-pressed="false"><?php echo (int) $days; ?>일</button>
					<?php endforeach; ?>
				</div>
				<label class="td-alert-date">
					<span>종료일 · <span lang="vi">Đến ngày</span></span>
					<input type="date" id="td-alert-date" name="expires_on" required>
				</label>
			</fieldset>

			<p class="td-alert-status" id="td-alert-status" role="status" aria-live="polite"></p>
			<button type="submit" class="td-btn is-block" id="td-alert-submit">알림 받기 · <span lang="vi">Nhận thông báo</span></button>
		</form>
		<?php
	}

	/** 내 알림 목록 자리(내용은 JS가 채운다). $full: 끝난 알림까지 표시. */
	public static function render_list( $full = false ) {
		?>
		<div class="td-alert-mine" id="td-alert-mine" data-full="<?php echo $full ? '1' : '0'; ?>" <?php echo $full ? '' : 'hidden'; ?>>
			<h3>내 알림 · <span lang="vi">Thông báo của tôi</span></h3>
			<ul id="td-alert-list"></ul>
			<?php if ( ! $full ) : ?>
				<a class="td-alert-manage" href="<?php echo esc_url( self::manage_url() ); ?>">내 계정에서 전체 관리 → · <span lang="vi">Quản lý</span></a>
			<?php endif; ?>
		</div>
		<?php
	}

	/** 목록 화면용 대화상자(로그인 사용자). */
	public static function render_dialog( $keyword, $city ) {
		if ( ! is_user_logged_in() || self::$dialog_rendered ) {
			return;
		}
		self::$dialog_rendered = true;
		?>
		<dialog class="td-alert" id="td-alert" aria-labelledby="td-alert-title">
			<div class="td-alert-inner">
				<header class="td-alert-head">
					<h2 id="td-alert-title">원하는 제품 알림 · <span lang="vi">Báo khi có hàng</span></h2>
					<button type="button" class="td-alert-close" id="td-alert-close" aria-label="닫기 · Đóng">&times;</button>
				</header>
				<p class="td-alert-desc">키워드에 맞는 거래글이 등록되면 이메일로 알려드려요. 종료일이 지나면 알림은 자동으로 꺼집니다.<br><span lang="vi">Chúng tôi sẽ gửi email khi có tin đăng phù hợp.</span></p>
				<?php self::render_form( $keyword, $city ); ?>
				<?php self::render_list( false ); ?>
			</div>
		</dialog>
		<?php
	}

	/** 내 계정 › 내 알림. */
	public static function render_account() {
		?>
		<div class="td-page td-alert-account">
			<p class="td-alert-desc">키워드에 맞는 거래글이 등록되면 이메일로 알려드려요. 종료일이 지나면 알림은 자동으로 꺼집니다. · <span lang="vi">Chúng tôi sẽ gửi email khi có tin đăng phù hợp.</span></p>
			<?php self::render_list( true ); ?>
			<section class="td-alert-new">
				<h3>새 알림 만들기 · <span lang="vi">Tạo thông báo</span></h3>
				<?php self::render_form( '', sanitize_key( $_COOKIE[ TD_Region::COOKIE ] ?? '' ), true ); ?>
			</section>
		</div>
		<?php
	}

	/** 로그인 후 이 화면으로 돌아와 알림 창을 자동으로 연다. */
	public static function login_url() {
		$back = add_query_arg( 'td_alert', 1, home_url( add_query_arg( array() ) ) );
		return wp_login_url( $back );
	}
}
