<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public single/archive views for `todaydeal_deal` (spec 9.1 "공개 전환",
 * user-requested full public conversion). Provides its own templates via
 * `template_include` so the feature works regardless of the active theme
 * (spec 기본 전제 #2), and enforces that `draft`/`hidden`/`deleted`
 * listings are never reachable here even by direct URL - `hidden` is
 * stored as WP post_status=publish + a meta flag (spec 9.3), so
 * `publicly_queryable` alone is not enough to keep it hidden.
 */
class TD_Frontend_Views {

	// 목록 1행당 열 수: 선택 가능 값과 기본값.
	const COLUMN_CHOICES  = array( 2, 3, 4, 5, 6 );
	const DEFAULT_COLUMNS = 4;

	// 비로그인 "거래하기": 로그인/가입 후 이 거래글로 돌아와 대화를 자동으로 연다.
	const DEAL_PARAM  = 'td_deal';
	const DEAL_COOKIE = 'td_deal_listing';

	public static function init() {
		add_action( 'login_init', array( __CLASS__, 'remember_deal_listing' ) );
		add_filter( 'login_redirect', array( __CLASS__, 'deal_login_redirect' ), 10, 3 );
		add_action( 'pre_get_posts', array( __CLASS__, 'restrict_visibility' ) );
		add_filter( 'template_include', array( __CLASS__, 'template_include' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_shortcode( 'todaydeal_listings', array( __CLASS__, 'shortcode_listings' ) );
	}

	public static function enqueue() {
		if ( is_singular( TD_Post_Type::POST_TYPE ) || is_post_type_archive( TD_Post_Type::POST_TYPE ) || self::is_listings_page() ) {
			wp_enqueue_style( 'todaydeal-frontend', plugins_url( 'assets/css/frontend.css', TODAYDEAL_PLUGIN_FILE ), array(), TODAYDEAL_VERSION );
		}
		if ( is_singular( TD_Post_Type::POST_TYPE ) && is_user_logged_in() ) {
			wp_enqueue_script( 'todaydeal-chat', plugins_url( 'assets/js/chat.js', TODAYDEAL_PLUGIN_FILE ), array(), TODAYDEAL_VERSION, true );
			// 딜 종료 설문 레이어·사유 선택 시트 (v0.11.0). chat.js 가 window.tdDealSurvey 로 부른다.
			wp_enqueue_script( 'todaydeal-deal-survey', plugins_url( 'assets/js/deal-survey.js', TODAYDEAL_PLUGIN_FILE ), array( 'todaydeal-chat' ), TODAYDEAL_VERSION, true );
			wp_localize_script( 'todaydeal-chat', 'tdChat', array(
				'root'     => esc_url_raw( rest_url( 'todaydeal/v1/' ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'flags'    => plugins_url( 'assets/flags/', TODAYDEAL_PLUGIN_FILE ),
				// 거래 상대의 프로필 ID를 누르면 열 개인샵 주소 접두 (/tdshop/).
				'shopBase' => TD_Shop::url_base(),
			) );
		}
	}

	/** 로그인 버튼 URL: 로그인 후 `?td_deal={ID}`로 돌아온다. */
	public static function deal_login_url( $listing_id ) {
		return wp_login_url( add_query_arg( self::DEAL_PARAM, (int) $listing_id, get_permalink( $listing_id ) ) );
	}

	/**
	 * wp-login.php 진입 시 redirect_to의 거래글 ID를 쿠키에 기억한다.
	 * 회원가입 화면으로 넘어가면 redirect_to가 사라지므로 쿠키로 유지한다.
	 */
	public static function remember_deal_listing() {
		$redirect = isset( $_REQUEST['redirect_to'] ) ? wp_unslash( $_REQUEST['redirect_to'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only an integer is extracted.
		parse_str( (string) wp_parse_url( $redirect, PHP_URL_QUERY ), $query );
		$listing_id = absint( $query[ self::DEAL_PARAM ] ?? 0 );
		if ( $listing_id && TD_Post_Type::POST_TYPE === get_post_type( $listing_id ) ) {
			// v0.5.0: 언어별 주소(/vi/ 등)에서 왔으면 로그인 후에도 같은 언어 주소로 돌려보낸다 ("214:vi").
			$lang = TD_Lang_URL::lang_of_url( $redirect );
			setcookie( self::DEAL_COOKIE, $listing_id . ( TD_Lang_URL::BASE !== $lang ? ':' . $lang : '' ), time() + DAY_IN_SECONDS, SITECOOKIEPATH, COOKIE_DOMAIN, is_ssl(), true );
		}
	}

	/** 로그인 성공 시 기억한 거래글로 보내고 쿠키를 지운다. */
	public static function deal_login_redirect( $redirect_to, $requested, $user ) {
		if ( ! $user instanceof WP_User || empty( $_COOKIE[ self::DEAL_COOKIE ] ) ) {
			return $redirect_to;
		}
		$parts      = explode( ':', sanitize_text_field( wp_unslash( $_COOKIE[ self::DEAL_COOKIE ] ) ) );
		$listing_id = absint( $parts[0] );
		$lang       = in_array( $parts[1] ?? '', TD_Lang_URL::prefixed(), true ) ? $parts[1] : TD_Lang_URL::BASE;
		setcookie( self::DEAL_COOKIE, '', time() - HOUR_IN_SECONDS, SITECOOKIEPATH, COOKIE_DOMAIN, is_ssl(), true );
		if ( TD_Post_Type::POST_TYPE !== get_post_type( $listing_id ) ) {
			return $redirect_to;
		}
		return add_query_arg( self::DEAL_PARAM, $listing_id, TD_Lang_URL::localize_url( get_permalink( $listing_id ), $lang ) );
	}

	public static function restrict_visibility( $query ) {
		if ( is_admin() || ! $query->is_main_query() ) {
			return;
		}

		$is_archive = $query->is_post_type_archive( TD_Post_Type::POST_TYPE );
		// Not `$query->is_singular( POST_TYPE )`: at this point (pre_get_posts,
		// before the query has actually run) get_queried_object() can't
		// resolve a slug-based singular query yet, so the post-type-specific
		// overload of is_singular() always returns false here. The plain
		// query var is already normalized by parse_query() though.
		$is_singular = $query->is_singular() && TD_Post_Type::POST_TYPE === $query->get( 'post_type' );

		if ( ! $is_archive && ! $is_singular ) {
			return;
		}

		$meta_query   = (array) $query->get( 'meta_query' );
		$meta_query[] = array(
			'key'     => TD_Post_Type::META_STATUS,
			'value'   => TD_Listings::PUBLIC_VISIBLE_STATUSES,
			'compare' => 'IN',
		);

		if ( $is_archive ) {
			$vars       = self::list_query_vars( self::archive_filters() );
			$meta_query = array_merge( $meta_query, $vars['meta_query'] );
			unset( $vars['meta_query'] );
			foreach ( $vars as $key => $value ) {
				$query->set( $key, $value );
			}
		}

		$query->set( 'meta_query', $meta_query );
	}

	/**
	 * Query vars for the listing list (archive and the [todaydeal_listings]
	 * page) from the sanitized filters: 검색어 q, 카테고리 category, 도시 city,
	 * 유형 type, 정렬 sort. Does not include the public-status clause.
	 */
	public static function list_query_vars( array $filters ) {
		$vars = array(
			'posts_per_page' => 24, // 2·3·4·6열에서 줄이 딱 맞는 개수
			'meta_query'     => array(),
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		if ( $filters['type'] ) {
			$vars['meta_query'][] = array( 'key' => TD_Post_Type::META_LISTING_TYPE, 'value' => $filters['type'] );
		}
		if ( $filters['city'] ) {
			$vars['meta_query'][] = array(
				'key'     => TD_Post_Type::META_CITY,
				'value'   => TD_Listings::PLACE_PRESETS[ $filters['city'] ]['aliases'],
				'compare' => 'IN',
			);
		}
		if ( ! empty( $filters['safe'] ) ) {
			// 안전거래만: 거래 장소가 거점인 글.
			$vars['meta_query'][] = array(
				'key'     => TD_Post_Type::META_PLACE_NAME,
				'value'   => TD_Listings::safe_place_names(),
				'compare' => 'IN',
			);
		}
		if ( '' !== $filters['q'] ) {
			$vars['s'] = $filters['q'];
		}
		// WooCommerce가 꺼져 product_cat이 없으면 카테고리 필터는 무시한다(0건 방지).
		if ( $filters['category'] && TD_Taxonomy_Adapter::is_available() ) {
			$vars['tax_query'] = array( array( 'taxonomy' => TD_Taxonomy_Adapter::TAXONOMY, 'field' => 'term_id', 'terms' => $filters['category'] ) );
		}
		if ( 'fav' === $filters['sort'] ) {
			// 즐겨찾기 많은 순: TD_Favorites::sort_clauses()가 LEFT JOIN으로 개수를 붙인다.
			$vars['td_fav_sort'] = true;
		} elseif ( $filters['sort'] ) {
			$vars['meta_key'] = TD_Post_Type::META_PRICE_MIN;
			$vars['orderby']  = 'meta_value_num';
			$vars['order']    = 'price_asc' === $filters['sort'] ? 'ASC' : 'DESC';
		}
		// 내가 차단한 회원의 글은 목록에서 뺀다(v0.17.0).
		$blocked = TD_Reports::exclude_clause();
		if ( $blocked ) {
			$vars['meta_query'][] = $blocked;
		}
		return $vars;
	}

	/** Builds the list query for a non-archive page ([todaydeal_listings]). */
	public static function page_list_query( array $filters ) {
		$vars = self::list_query_vars( $filters );
		$vars['meta_query'][] = array( 'key' => TD_Post_Type::META_STATUS, 'value' => TD_Listings::PUBLIC_VISIBLE_STATUSES, 'compare' => 'IN' );
		return new WP_Query( array_merge( $vars, array(
			'post_type'   => TD_Post_Type::POST_TYPE,
			'post_status' => 'publish',
			'paged'       => self::current_page(),
		) ) );
	}

	/** Current page number on archives, pages (`paged`) and a static front page (`page`). */
	public static function current_page() {
		return max( 1, (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );
	}

	/** Whether the current request is a page holding [todaydeal_listings]. */
	public static function is_listings_page() {
		$post = get_queried_object();
		return is_page() && $post instanceof WP_Post && has_shortcode( $post->post_content, 'todaydeal_listings' );
	}

	/**
	 * [todaydeal_listings] - the listing list as page content. Pages holding it
	 * normally use templates/page-todaydeal-listings.php (full width); this is
	 * the fallback when the content is rendered elsewhere.
	 */
	public static function shortcode_listings() {
		wp_enqueue_style( 'todaydeal-frontend', plugins_url( 'assets/css/frontend.css', TODAYDEAL_PLUGIN_FILE ), array(), TODAYDEAL_VERSION );
		$td_query = self::page_list_query( self::archive_filters() );
		$td_base  = get_permalink();
		ob_start();
		include TODAYDEAL_PLUGIN_DIR . 'templates/parts/listings.php';
		wp_reset_postdata();
		return ob_get_clean();
	}

	/**
	 * Sanitized archive filter values from the query string.
	 */
	public static function archive_filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		// URL에 city가 없으면 첫 방문 때 자동 설정된(또는 마지막으로 고른) 지역 쿠키를 쓴다.
		// "all"은 전체 지역이라 PLACE_PRESETS에 없어 빈 값이 된다.
		$city = sanitize_key( isset( $_GET['city'] ) ? wp_unslash( $_GET['city'] ) : ( $_COOKIE[ TD_Region::COOKIE ] ?? '' ) );
		$sort = sanitize_key( $_GET['sort'] ?? '' );
		$type = sanitize_key( $_GET['type'] ?? '' );
		$filters = array(
			'q'    => sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) ),
			'category' => absint( $_GET['category'] ?? 0 ),
			'city' => isset( TD_Listings::PLACE_PRESETS[ $city ] ) ? $city : '',
			'sort' => in_array( $sort, array( 'price_asc', 'price_desc', 'fav' ), true ) ? $sort : '',
			'type' => in_array( $type, TD_Listings::TYPES, true ) ? $type : '',
			// 안전거래(거점 거래)만 보기 스위치. 꺼지면 0이라 URL에 남지 않는다.
			'safe' => empty( $_GET['safe'] ) ? 0 : 1,
			// 1행당 열 수. 기본값(DEFAULT_COLUMNS)은 URL에 남기지 않도록 0으로 둔다.
			'cols' => in_array( absint( $_GET['cols'] ?? 0 ), self::COLUMN_CHOICES, true ) && self::DEFAULT_COLUMNS !== absint( $_GET['cols'] ) ? absint( $_GET['cols'] ) : 0,
		);
		// phpcs:enable
		return $filters;
	}

	/** List URL with the given filters (empty values dropped); defaults to the archive. */
	public static function archive_url( array $filters, $base = '' ) {
		return add_query_arg( array_filter( $filters ), $base ?: get_post_type_archive_link( TD_Post_Type::POST_TYPE ) );
	}

	/** "한국어 <베트남어>" 병기 라벨. */
	public static function label( $ko, $vi ) {
		return esc_html( $ko ) . ' <span class="td-vi" lang="vi">' . esc_html( $vi ) . '</span>';
	}

	public static function price_html( array $listing ) {
		if ( 'sell' === $listing['listing_type'] ) {
			return esc_html( number_format( (float) $listing['price_min'] ) . ' ' . $listing['currency'] );
		}
		return esc_html( number_format( (float) $listing['price_min'] ) . ' ~ ' . number_format( (float) $listing['price_max'] ) . ' ' . $listing['currency'] );
	}

	/** "3일 전 · 3 ngày trước" */
	public static function time_ago( $iso8601 ) {
		$diff = max( 0, time() - strtotime( $iso8601 ) );
		$units = array(
			array( YEAR_IN_SECONDS, '년', 'năm' ),
			array( MONTH_IN_SECONDS, '개월', 'tháng' ),
			array( WEEK_IN_SECONDS, '주', 'tuần' ),
			array( DAY_IN_SECONDS, '일', 'ngày' ),
			array( HOUR_IN_SECONDS, '시간', 'giờ' ),
			array( MINUTE_IN_SECONDS, '분', 'phút' ),
		);
		foreach ( $units as $unit ) {
			if ( $diff >= $unit[0] ) {
				$n = (int) floor( $diff / $unit[0] );
				return self::label( "{$n}{$unit[1]} 전", "{$n} {$unit[2]} trước" );
			}
		}
		return self::label( '방금 전', 'Vừa xong' );
	}

	/** Short location: "Nha Trang · Smile Jewelry" */
	public static function location_text( array $listing ) {
		return trim( implode( ' · ', array_filter( array( $listing['location']['city'], $listing['location']['place_name'] ) ) ) );
	}

	/** 방패+체크 라인 아이콘(lucide shield-check, 1.5px). */
	public static function safe_icon( $size = 14 ) {
		return sprintf(
			'<svg class="td-safe-ico" width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>',
			(int) $size
		);
	}

	/** 카드용 안전거래 배지(티커). */
	public static function safe_tag_html() {
		return '<span class="td-tag is-safe">' . self::safe_icon( 12 ) . '안전거래</span>';
	}

	/** Status flag for non-open listings (예약중/거래완료/기간만료), else ''. */
	public static function status_flag( array $listing ) {
		return 'open' === $listing['status'] ? '' : $listing['status_label'];
	}

	/** Top-level categories for the chip row (Uncategorized excluded). */
	public static function top_categories() {
		if ( ! TD_Taxonomy_Adapter::is_available() ) {
			return array();
		}
		$terms = get_terms( array( 'taxonomy' => TD_Taxonomy_Adapter::TAXONOMY, 'hide_empty' => false, 'parent' => 0 ) );
		if ( is_wp_error( $terms ) ) {
			return array();
		}
		$terms = array_values( array_filter( $terms, function ( $t ) {
			return 'uncategorized' !== $t->slug;
		} ) );
		// 정해진 순서(term meta 'order')대로. 순서가 없는 카테고리는 맨 뒤, 이름순.
		usort( $terms, function ( $a, $b ) {
			$oa = get_term_meta( $a->term_id, 'order', true );
			$ob = get_term_meta( $b->term_id, 'order', true );
			$oa = '' === $oa ? PHP_INT_MAX : (int) $oa;
			$ob = '' === $ob ? PHP_INT_MAX : (int) $ob;
			return $oa === $ob ? strcasecmp( $a->name, $b->name ) : $oa <=> $ob;
		} );
		return $terms;
	}

	/** URL of the page holding [todaydeal_listing_form], or ''. */
	public static function register_url() {
		$pages = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 's' => '[todaydeal_listing_form', 'posts_per_page' => 1, 'fields' => 'ids' ) );
		return $pages ? get_permalink( $pages[0] ) : '';
	}

	/**
	 * One listing card. `$layout` = 'row' (archive list) or 'grid' (similar listings).
	 */
	public static function render_card( $post_id, $layout = 'row' ) {
		$listing = TD_Content_I18n::localize( TD_Listings::to_response( $post_id ) );
		$nt      = TD_Content_I18n::nt( $listing ); // 번역된 거래글 값은 화면 번역 제외.
		$thumb   = $listing['media_ids'][0] ?? null;
		$img     = $thumb ? wp_get_attachment_image_url( $thumb, 'medium' ) : '';
		$flag    = self::status_flag( $listing );
		$cats    = wp_list_pluck( TD_Taxonomy_Adapter::get_listing_terms( $post_id ), 'name' );
		$thumb_html = sprintf(
			'<div class="td-thumb">%s%s%s</div>',
			$img ? '<img src="' . esc_url( $img ) . '" alt="" loading="lazy" />' : '',
			$flag ? '<span class="td-flag">' . esc_html( $flag ) . '</span>' : '',
			count( $listing['media_ids'] ) > 1 ? '<span class="td-count">' . count( $listing['media_ids'] ) . '</span>' : ''
		);
		$tags = '';
		if ( $listing['condition'] ) {
			$tags .= '<span class="td-tag' . $nt . '">' . esc_html( $listing['condition'] ) . '</span>';
		}
		if ( $cats ) {
			$tags .= '<span class="td-tag">' . esc_html( end( $cats ) ) . '</span>';
		}
		if ( 'buy' === $listing['listing_type'] ) {
			$tags = '<span class="td-tag">' . esc_html( $listing['type_label'] ) . '</span>' . $tags;
		}
		if ( ! empty( $listing['safe_trade'] ) ) {
			$tags = self::safe_tag_html() . $tags;
		}
		$link = get_permalink( $post_id );
		// 카드 링크(<a>) 안에 버튼을 넣을 수 없으므로 하트는 링크 밖 형제로 두고 겹쳐 놓는다.
		$fav = TD_Favorites::button_html( TD_Favorites::LISTING, $post_id, 'td-fav-card' );

		if ( 'grid' === $layout ) {
			printf(
				'<div class="td-cardwrap"><a class="td-gcard" href="%s">%s<div class="td-gbody"><h3 class="td-item-title' . $nt . '">%s</h3>%s<span class="td-price">%s</span><span class="td-item-meta' . $nt . '">%s</span></div></a>%s</div>',
				esc_url( $link ),
				$thumb_html, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
				esc_html( $listing['title'] ),
				! empty( $listing['safe_trade'] ) ? '<div class="td-item-tags">' . self::safe_tag_html() . '</div>' : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup.
				self::price_html( $listing ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				esc_html( $listing['location']['city'] ),
				$fav // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- button_html() escapes.
			);
			return;
		}

		if ( 'card' === $layout ) {
			printf(
				'<div class="td-cardwrap"><a class="td-gcard" href="%s">%s<div class="td-gbody"><h2 class="td-item-title' . $nt . '">%s</h2><div class="td-item-tags">%s</div><span class="td-price">%s</span><div class="td-item-meta"><span class="' . ltrim( $nt ) . '">%s</span><span>%s</span></div></div></a>%s</div>',
				esc_url( $link ),
				$thumb_html, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				esc_html( $listing['title'] ),
				$tags, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				self::price_html( $listing ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				esc_html( self::location_text( $listing ) ),
				self::time_ago( $listing['created_at'] ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				$fav // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			);
			return;
		}

		$owner = TD_Users::public_profile( $listing['owner_user_id'] );
		printf(
			'<div class="td-cardwrap td-cardwrap-row"><a class="td-item" href="%s">%s<div class="td-item-body"><p class="td-item-title' . $nt . '">%s</p><div class="td-item-tags">%s</div><span class="td-price">%s</span><div class="td-item-meta"><span class="' . ltrim( $nt ) . '">%s</span><span>%s</span><span class="notranslate">%s</span></div></div></a>%s</div>',
			esc_url( $link ),
			$thumb_html, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			esc_html( $listing['title'] ),
			$tags, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			self::price_html( $listing ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			esc_html( self::location_text( $listing ) ),
			self::time_ago( $listing['created_at'] ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			esc_html( is_wp_error( $owner ) ? '' : $owner['nickname'] ),
			$fav // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- button_html() escapes.
		);
	}

	/**
	 * get_header()/get_footer() when the theme has header.php/footer.php;
	 * otherwise (block themes) the plugin's default ones, which avoids the
	 * "Theme without header.php is deprecated" notice.
	 */
	public static function header() {
		if ( self::theme_has( 'header.php' ) ) {
			get_header();
		} else {
			require TODAYDEAL_PLUGIN_DIR . 'templates/header.php';
		}
	}

	public static function footer() {
		if ( self::theme_has( 'footer.php' ) ) {
			get_footer();
		} else {
			require TODAYDEAL_PLUGIN_DIR . 'templates/footer.php';
		}
	}

	// Not locate_template(): it falls back to wp-includes/theme-compat/, the
	// very files that trigger the deprecation notice.
	private static function theme_has( $file ) {
		return file_exists( get_stylesheet_directory() . '/' . $file )
			|| file_exists( get_template_directory() . '/' . $file );
	}

	public static function template_include( $template ) {
		if ( is_404() ) {
			return $template;
		}
		if ( is_singular( TD_Post_Type::POST_TYPE ) ) {
			return TODAYDEAL_PLUGIN_DIR . 'templates/single-todaydeal-deal.php';
		}
		if ( is_post_type_archive( TD_Post_Type::POST_TYPE ) ) {
			return TODAYDEAL_PLUGIN_DIR . 'templates/archive-todaydeal-deal.php';
		}
		if ( self::is_listings_page() ) {
			return TODAYDEAL_PLUGIN_DIR . 'templates/page-todaydeal-listings.php';
		}
		return $template;
	}
}
