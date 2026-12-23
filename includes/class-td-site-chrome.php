<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 사이트 공통 틀 (디자인 시스템 1.0 웹 배치):
 *  - [todaydeal_header] : 워드마크 · 지역+검색 · 아이콘 메뉴 · 판매하기. 테마의 header 템플릿 파트에 넣어 쓴다.
 *  - 모바일(760px 이하) 하단 탭바: 홈 · 채팅(없으면 개인샵) · 판매 · 알림 · 마이.
 *  - 카테고리 선 아이콘(목록 화면의 동그란 카테고리 줄).
 * 색은 전역 스타일 프리셋(--wp--preset--color--*)을 쓰고, 모양은 assets/css/chrome.css 에 둔다.
 */
class TD_Site_Chrome {

	/** 이번 요청에서 헤더(검색창 포함)를 그렸는지. 목록 화면이 자체 검색창을 생략할지 정한다. */
	private static $header_rendered = false;

	const ICONS = array(
		'home'   => '<path d="M3.5 10.5 12 3.5l8.5 7V20a.5.5 0 0 1-.5.5h-5v-6h-6v6H4a.5.5 0 0 1-.5-.5z"/>',
		'plus'   => '<path d="M12 5v14M5 12h14"/>',
		'user'   => '<circle cx="12" cy="8" r="4"/><path d="M4.5 20.5c1.5-3.8 4.3-5.5 7.5-5.5s6 1.7 7.5 5.5"/>',
		'search' => '<circle cx="11" cy="11" r="6.5"/><path d="M20 20l-4.2-4.2"/>',
		'bell'   => '<path d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.5 1.5h-15zM10 20.5h4"/>',
		'chat'   => '<path d="M4 5.5h16v11H12l-4.5 3.5v-3.5H4z"/>',
		'store'  => '<path d="M4 9.5 5.5 4.5h13L20 9.5M5 9.5V20h14V9.5M4 9.5h16M10 20v-5.5h4V20"/>',
		'tag'    => '<path d="M3.5 12.5V4h8.5l8.5 8.5-8 8z"/><circle cx="8" cy="8.5" r="1.3"/>',
		'pin'    => '<path d="M12 21s-6.5-5.8-6.5-11a6.5 6.5 0 0 1 13 0c0 5.2-6.5 11-6.5 11z"/><circle cx="12" cy="10" r="2.3"/>',
	);

	/** 카테고리 글리프(64 격자, 1.5px 선). 키는 slug·이름에서 찾는 낱말. */
	const GLYPHS = array(
		'phone'   => '<rect x="22" y="9" width="20" height="46" rx="4"/><path d="M29 14h6"/><circle cx="32" cy="49" r="1.4"/>',
		'laptop'  => '<rect x="14" y="15" width="36" height="25" rx="2"/><path d="M8 45h48l-3 4H11z"/>',
		'golf'    => '<path d="M42 7 25 44"/><path d="M25 44c-4 0-11 1.5-12 5s4 4.5 9 3.5 6-4.5 3-8.5z"/><circle cx="47" cy="51" r="3"/>',
		'scooter' => '<circle cx="15" cy="46" r="7"/><circle cx="49" cy="46" r="7"/><path d="M15 46h14l5-13h8l7 13M34 33l-3-15h-6M37 18h8"/>',
		'fridge'  => '<rect x="20" y="7" width="24" height="50" rx="3"/><path d="M20 25h24M25 13v7M25 31v9"/>',
		'bike'    => '<circle cx="16" cy="42" r="9"/><circle cx="48" cy="42" r="9"/><path d="M16 42l10-15h14l8 15M26 27l8 15 6-15M23 22h7M40 27l-2-6h5"/>',
		'tv'      => '<rect x="9" y="13" width="46" height="30" rx="2"/><path d="M24 51h16M32 43v8"/>',
		'sofa'    => '<path d="M14 30v-8a4 4 0 0 1 4-4h28a4 4 0 0 1 4 4v8"/><path d="M8 34a4 4 0 0 1 8 0v6h32v-6a4 4 0 0 1 8 0v12H8zM14 46v5M50 46v5"/>',
		'house'   => '<path d="M10 28 32 10l22 18M15 24v29h34V24M27 53V38h10v15"/>',
		'shirt'   => '<path d="M24 10 9 18l5 10 6-3v29h24V25l6 3 5-10-15-8a8 8 0 0 1-16 0z"/>',
		'fan'     => '<rect x="18" y="8" width="28" height="40" rx="4"/><circle cx="32" cy="24" r="8"/><path d="M26 40h12M24 56h16M32 48v8"/>',
		'box'     => '<path d="M10 22 32 11l22 11v22L32 55 10 44zM10 22l22 11 22-11M32 33v22"/>',
	);

	/** slug·이름의 낱말 → 글리프. 위에서부터 먼저 맞는 것을 쓴다. */
	const GLYPH_WORDS = array(
		'phone' => 'phone', '휴대폰' => 'phone',
		'computer' => 'laptop', 'laptop' => 'laptop', '노트북' => 'laptop',
		'golf' => 'golf', '골프' => 'golf',
		'monitor' => 'tv', 'tv' => 'tv',
		'living' => 'fan', '생활가전' => 'fan',
		'appliance' => 'fridge', '가전' => 'fridge',
		'motor' => 'scooter', '오토바이' => 'scooter',
		'bicycle' => 'bike', 'bike' => 'bike', '자전거' => 'bike',
		'furniture' => 'sofa', '가구' => 'sofa',
		'real-estate' => 'house', '부동산' => 'house',
		'fashion' => 'shirt', '패션' => 'shirt',
	);

	public static function init() {
		add_shortcode( 'todaydeal_header', array( __CLASS__, 'shortcode_header' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_footer', array( __CLASS__, 'tabbar' ), 4 );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
	}

	public static function enqueue() {
		wp_enqueue_style( 'todaydeal-chrome', plugins_url( 'assets/css/chrome.css', TODAYDEAL_PLUGIN_FILE ), array(), TODAYDEAL_VERSION );
	}

	public static function body_class( $classes ) {
		$classes[] = 'td-has-chrome';
		return $classes;
	}

	public static function header_rendered() {
		return self::$header_rendered;
	}

	public static function icon( $name, $size = 24 ) {
		return sprintf(
			'<svg class="td-ic" width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">%2$s</svg>',
			(int) $size,
			self::ICONS[ $name ] ?? ''
		);
	}

	/** 카테고리(term) 글리프 SVG. 맞는 낱말이 없으면 상자. */
	public static function category_glyph( $term, $size = 34 ) {
		$hay   = strtolower( urldecode( $term->slug ) . ' ' . $term->name );
		$glyph = 'box';
		foreach ( self::GLYPH_WORDS as $word => $name ) {
			if ( false !== strpos( $hay, (string) $word ) ) {
				$glyph = $name;
				break;
			}
		}
		return sprintf(
			'<svg class="td-glyph" width="%1$d" height="%1$d" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">%2$s</svg>',
			(int) $size,
			self::GLYPHS[ $glyph ]
		);
	}

	/** 목록(검색 결과)을 보여 주는 주소: 목록 페이지가 지금 화면이면 그 주소, 아니면 홈. */
	public static function list_url() {
		return TD_Frontend_Views::is_listings_page() ? get_permalink( get_queried_object_id() ) : home_url( '/' );
	}

	private static function account_url() {
		return function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : wp_login_url();
	}

	/** 메뉴 항목 목록: key => [url, icon, ko, vi, current?]. */
	private static function items() {
		$is_list = is_front_page() || TD_Frontend_Views::is_listings_page() || is_post_type_archive( TD_Post_Type::POST_TYPE );
		$chat    = TD_Chat_Page::url();
		return array(
			// 채팅 화면 페이지([todaydeal_chat])가 없으면 항목을 내지 않는다. 6번째 값은 안 읽은 수.
			'chat' => $chat ? array( $chat, 'chat', '채팅', 'Tin nhắn', TD_Chat_Page::is_page(), TD_Chat_Page::unread_count() ) : null,
			'home' => array( home_url( '/' ), 'home', '홈', 'Trang chủ', $is_list ),
			'shop' => array( TD_Shop::url_base(), 'store', '개인샵', 'Cửa hàng', false !== strpos( (string) wp_parse_url( add_query_arg( array() ), PHP_URL_PATH ), '/tdshop' ) ),
			'me'   => array( self::account_url(), 'user', '마이', 'Tôi', function_exists( 'is_account_page' ) && is_account_page() ),
		);
	}

	private static function link( $item, $class ) {
		if ( ! $item ) {
			return '';
		}
		$badge = empty( $item[5] ) ? '' : '<span class="td-unread">' . (int) $item[5] . '<span class="td-sr-only">개 안 읽음</span></span>';
		return sprintf(
			'<a class="%s%s" href="%s"%s>%s<span>%s</span>' . $badge . '</a>',
			esc_attr( $class ),
			$item[4] ? ' is-on' : '',
			esc_url( $item[0] ),
			$item[4] ? ' aria-current="page"' : '',
			self::icon( $item[1] ),
			TD_Frontend_Views::label( $item[2], $item[3] )
		);
	}

	private static function bell( $class ) {
		return '<span class="' . esc_attr( $class ) . ' td-chrome-bell">' . TD_Keyword_Alerts::bell_html() . '<span>' . TD_Frontend_Views::label( '알림', 'Thông báo' ) . '</span></span>';
	}

	public static function shortcode_header() {
		if ( is_admin() || wp_is_json_request() ) {
			return '';
		}
		self::$header_rendered = true;
		$filters  = TD_Frontend_Views::archive_filters();
		$items    = self::items();
		$register = TD_Frontend_Views::register_url();
		$on_list  = TD_Frontend_Views::is_listings_page();
		ob_start();
		?>
		<div class="td-hdr">
			<div class="td-hdr-in">
				<a class="td-wordmark" href="<?php echo esc_url( home_url( '/' ) ); ?>" aria-label="TodayDeal <?php echo esc_attr( '홈' ); ?>"><span class="notranslate" translate="no">Today<b>Deal</b></span></a>
				<form class="td-hsearch" method="get" action="<?php echo esc_url( self::list_url() ); ?>" role="search">
					<label class="td-sr-only" for="td-hcity">지역 · Khu vực</label>
					<select name="city" id="td-hcity">
						<option value="">전체 지역 · Toàn quốc</option>
						<?php foreach ( TD_Listings::PLACE_PRESETS as $key => $preset ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['city'], $key ); ?>><?php echo esc_html( $preset['label'] ); ?></option>
						<?php endforeach; ?>
					</select>
					<span class="td-hsearch-sep" aria-hidden="true"></span>
					<label class="td-sr-only" for="td-hq">검색어 · Từ khóa</label>
					<input type="search" id="td-hq" name="q" value="<?php echo esc_attr( $filters['q'] ); ?>" placeholder="어떤 물건을 찾으세요? · Bạn tìm gì?" />
					<?php if ( $on_list ) : ?>
						<?php foreach ( array( 'category', 'type', 'sort', 'cols', 'safe' ) as $keep ) : ?>
							<?php if ( $filters[ $keep ] ) : ?><input type="hidden" name="<?php echo esc_attr( $keep ); ?>" value="<?php echo esc_attr( $filters[ $keep ] ); ?>" /><?php endif; ?>
						<?php endforeach; ?>
					<?php endif; ?>
					<button type="submit" class="td-hsearch-go"><?php echo self::icon( 'search', 20 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?><span class="td-sr-only">검색 · Tìm</span></button>
				</form>
				<nav class="td-hnav" aria-label="주 메뉴 · Menu chính">
					<?php
					// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- link()/bell() escape their parts.
					echo self::link( $items['shop'], 'td-hlink' );
					echo self::link( $items['chat'], 'td-hlink' );
					echo self::bell( 'td-hlink' );
					echo self::link( $items['me'], 'td-hlink' );
					// phpcs:enable
					?>
					<?php if ( $register ) : ?>
						<a class="td-hsell" href="<?php echo esc_url( $register ); ?>"><?php echo self::icon( 'plus', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><span><?php echo TD_Frontend_Views::label( '판매하기', 'Đăng tin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- label() escapes. ?></span></a>
					<?php endif; ?>
				</nav>
			</div>
		</div>
		<?php
		// 숏코드 블록이 wpautop를 거치므로 줄바꿈을 없애 <p>·<br>가 끼지 않게 한다.
		return preg_replace( '/\s*\n\s*/', ' ', trim( ob_get_clean() ) );
	}

	/** 모바일 하단 탭바. 헤더를 그린 화면에서만 낸다. */
	public static function tabbar() {
		if ( ! self::$header_rendered ) {
			return;
		}
		$items    = self::items();
		$register = TD_Frontend_Views::register_url();
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- link()/bell()/icon() escape their parts.
		echo '<nav class="td-tabbar" aria-label="' . esc_attr( '탭 · Thanh điều hướng' ) . '">';
		echo self::link( $items['home'], 'td-tab' );
		// 채팅 화면이 있으면 채팅, 없으면 개인샵(탭은 다섯 칸).
		echo self::link( $items['chat'] ?: $items['shop'], 'td-tab' );
		if ( $register ) {
			echo '<a class="td-tab-sell" href="' . esc_url( $register ) . '"><span>' . self::icon( 'plus', 26 ) . '</span><span class="td-sr-only">판매하기 · Đăng tin</span></a>';
		}
		echo self::bell( 'td-tab' );
		echo self::link( $items['me'], 'td-tab' );
		echo '</nav>';
		// phpcs:enable
	}
}
