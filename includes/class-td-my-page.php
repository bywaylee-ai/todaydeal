<?php
/**
 * 마이 화면: 프로필·신뢰 점수, 판매중/예약중/거래완료 수, 메뉴 줄, 내 판매글, 찜한 상품.
 *
 * WooCommerce 내 계정의 첫 화면(대시보드)에 그려진다. 다른 내 계정 화면(계정 정보,
 * 키워드 알림 등)은 그대로 둔다. WooCommerce 없이 쓰려면 [todaydeal_my] 쇼트코드.
 *
 * @package TodayDeal
 */

defined( 'ABSPATH' ) || exit;

class TD_My_Page {

	const SHORTCODE  = 'todaydeal_my';
	const MINE_LIMIT = 20;
	const LIKE_LIMIT = 8;

	const ICONS = array(
		'heart'  => '<path d="M12 20s-7-4.4-9.2-9A4.9 4.9 0 0 1 12 6.6 4.9 4.9 0 0 1 21.2 11C19 15.6 12 20 12 20z"/>',
		'block'  => '<circle cx="12" cy="12" r="8.5"/><path d="m6 6 12 12"/>',
		'chev'   => '<path d="m9 5 7 7-7 7"/>',
		'gear'   => '<path d="M4 7h10M18 7h2M4 17h2M10 17h10"/><circle cx="16" cy="7" r="2"/><circle cx="8" cy="17" r="2"/>',
		'logout' => '<path d="M14 4h5.5v16H14M10 8l-4 4 4 4M6 12h9"/>',
		'info'   => '<circle cx="12" cy="12" r="8.5"/><path d="M12 11v5M12 8v.01"/>',
	);

	public static function init() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'render' ) );
		add_action( 'woocommerce_account_dashboard', array( __CLASS__, 'dashboard' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
	}

	/** 지금 화면이 마이 첫 화면인지(로그인한 내 계정 대시보드 또는 쇼트코드 페이지). */
	public static function is_screen() {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		if ( function_exists( 'is_account_page' ) && is_account_page() && function_exists( 'WC' ) && '' === (string) WC()->query->get_current_endpoint() ) {
			return true;
		}
		$post = get_queried_object();
		return is_page() && $post instanceof WP_Post && has_shortcode( $post->post_content, self::SHORTCODE );
	}

	public static function body_class( $classes ) {
		if ( self::is_screen() ) {
			$classes[] = 'td-my-screen';
		}
		return $classes;
	}

	public static function enqueue() {
		if ( self::is_screen() ) {
			wp_enqueue_style( 'todaydeal-frontend', plugins_url( 'assets/css/frontend.css', TODAYDEAL_PLUGIN_FILE ), array(), TODAYDEAL_VERSION );
		}
	}

	public static function dashboard() {
		echo self::render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render().
	}

	/** label()·time_ago() 가 돌려주는 이미 이스케이프된 문구(베트남어 병기 span 포함)를 그대로 낸다. */
	private static function html( $html ) {
		return wp_kses( (string) $html, array( 'span' => array( 'class' => true, 'lang' => true ) ) );
	}

	private static function icon( $name, $size = 20 ) {
		if ( ! isset( self::ICONS[ $name ] ) ) {
			return TD_Site_Chrome::icon( $name, $size );
		}
		return sprintf(
			'<svg class="td-ic" width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">%2$s</svg>',
			(int) $size,
			self::ICONS[ $name ]
		);
	}

	/** 내가 찜한 거래글 ID(공개 상태만, 최근 것부터). */
	private static function liked_ids( $user_id ) {
		global $wpdb;
		$table = TD_DB::favorites();
		$ids   = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT object_id FROM {$table} WHERE user_id = %d AND object_type = %s ORDER BY object_id DESC LIMIT 200", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from TD_DB.
				(int) $user_id,
				TD_Favorites::LISTING
			)
		);
		$ids = array_map( 'absint', (array) $ids );
		if ( ! $ids ) {
			return array();
		}
		return get_posts(
			array(
				'post_type'      => TD_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'post__in'       => $ids,
				'orderby'        => 'post__in',
				'posts_per_page' => 200,
				'fields'         => 'ids',
				'meta_query'     => array( array( 'key' => TD_Post_Type::META_STATUS, 'value' => TD_Listings::PUBLIC_VISIBLE_STATUSES, 'compare' => 'IN' ) ),
			)
		);
	}

	private static function count_status( $user_id, $status ) {
		return count( TD_Shop::listings( $user_id, array( $status ), 500 ) );
	}

	private static function row( $url, $icon, $label, $value = '' ) {
		return sprintf(
			'<a class="td-my-row" href="%s">%s<span class="td-my-row-label">%s</span><span class="td-my-row-value">%s</span>%s</a>',
			esc_url( $url ),
			self::icon( $icon ),
			self::html( $label ),
			esc_html( (string) $value ),
			self::icon( 'chev' )
		);
	}

	public static function render() {
		$l = array( 'TD_Frontend_Views', 'label' );
		if ( ! is_user_logged_in() ) {
			return '<div class="td-page td-my"><div class="td-chat-login"><p>' . self::html( $l( '마이 화면은 로그인한 뒤 볼 수 있어요.', 'Đăng nhập để xem trang của bạn.' ) ) . '</p><a class="td-btn-primary" href="' . esc_url( TD_Keyword_Alerts::login_url() ) . '">' . self::html( $l( '로그인', 'Đăng nhập' ) ) . '</a></div></div>';
		}

		$uid    = get_current_user_id();
		$user   = wp_get_current_user();
		$rating = TD_Shop::rating_summary( $uid );
		$mine   = TD_Shop::listings( $uid, array( 'open', 'reserved', 'completed', 'hidden', 'expired' ), self::MINE_LIMIT ); // 숨긴 글·만료된 글도 여기서 다시 열 수 있어야 한다.
		$liked  = self::liked_ids( $uid );
		$alerts = TD_Keyword_Alerts::active_count( $uid );
		$blocks = TD_Reports::block_list( $uid );
		$chat   = TD_Chat_Page::url();
		$unread = $chat ? TD_Chat_Page::unread_count() : 0;
		$sell   = TD_Frontend_Views::register_url();
		$nums   = array(
			array( self::count_status( $uid, 'open' ), $l( '판매중', 'Đang bán' ) ),
			array( self::count_status( $uid, 'reserved' ), $l( '예약중', 'Đã đặt' ) ),
			array( self::count_status( $uid, 'completed' ), $l( '거래완료', 'Đã xong' ) ),
		);
		$fav_counts = $mine ? TD_Favorites::counts( TD_Favorites::LISTING, $mine ) : array();

		ob_start();
		?>
<div class="td-page td-my">
<div class="td-my-grid">
<div class="td-my-side">
<div class="td-my-prof">
<div class="td-my-avatar notranslate" aria-hidden="true"><?php echo esc_html( mb_strtoupper( mb_substr( $user->display_name, 0, 1 ) ) ); ?></div>
<div class="td-my-who"><div class="td-my-name notranslate"><?php echo esc_html( $user->display_name ); ?></div><div class="td-my-meta"><span class="notranslate"><?php echo esc_html( mysql2date( 'Y.m', $user->user_registered ) ); ?></span><span><?php echo self::html( $l( '가입', 'tham gia' ) ); ?></span></div></div>
<div class="td-my-score"><b><?php echo esc_html( $rating['count'] ? number_format( (float) $rating['average'], 1 ) : '-' ); ?></b><span><?php echo self::html( $l( '신뢰 점수', 'Điểm tin cậy' ) . ( $rating['count'] ? ' (' . (int) $rating['count'] . ')' : '' ) ); ?></span></div>
</div>
<div class="td-my-nums"><?php foreach ( $nums as $n ) : ?><div><b><?php echo (int) $n[0]; ?></b><span><?php echo self::html( $n[1] ); ?></span></div><?php endforeach; ?></div>
<nav class="td-my-menu" aria-label="<?php echo esc_attr( wp_strip_all_tags( $l( '마이 메뉴', 'Menu của tôi' ) ) ); ?>">
		<?php
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- row() escapes.
		echo self::row( '#td-my-likes', 'heart', $l( '찜한 상품', 'Đã thích' ), count( $liked ) );
		echo self::row( TD_Keyword_Alerts::manage_url(), 'bell', $l( '키워드 알림', 'Thông báo từ khóa' ), $alerts ? $alerts : '' );
		if ( $chat ) {
			echo self::row( $chat, 'chat', $l( '채팅 · 거래 약속', 'Tin nhắn · Lịch hẹn' ), $unread ? $unread : '' );
		}
		echo self::row( '#td-my-blocks', 'block', $l( '차단한 사용자', 'Người đã chặn' ), $blocks ? count( $blocks ) : '' );
		echo self::row( TD_Shop::url( $uid ), 'store', $l( '내 샵', 'Cửa hàng của tôi' ) );
		if ( function_exists( 'wc_get_account_endpoint_url' ) ) {
			echo self::row( wc_get_account_endpoint_url( 'edit-account' ), 'gear', $l( '계정 정보', 'Tài khoản' ) );
		}
		echo self::row( wp_logout_url( home_url( '/' ) ), 'logout', $l( '로그아웃', 'Đăng xuất' ) );
		// phpcs:enable
		?>
</nav>
</div>
<div class="td-my-main">
<div class="td-my-sec"><h2><?php echo self::html( $l( '내 판매글', 'Tin của tôi' ) ); ?></h2><?php if ( $sell ) : ?><a href="<?php echo esc_url( $sell ); ?>"><?php echo self::html( $l( '새 글 쓰기', 'Đăng tin mới' ) ); ?></a><?php endif; ?></div>
		<?php if ( $mine ) : ?>
<div class="td-my-list">
			<?php
			foreach ( $mine as $id ) :
				$item  = TD_Content_I18n::localize( TD_Listings::to_response( $id ) );
				$thumb = ! empty( $item['media_ids'][0] ) ? wp_get_attachment_image_url( $item['media_ids'][0], 'thumbnail' ) : '';
				$flag  = TD_Frontend_Views::status_flag( $item );
				$edit  = TD_Frontend_Form::edit_url( $id );
				?>
<div class="td-my-own">
<a class="td-my-item" href="<?php echo esc_url( get_permalink( $id ) ); ?>">
<span class="td-my-thumb"><?php if ( $thumb ) : ?><img src="<?php echo esc_url( $thumb ); ?>" alt="" loading="lazy"><?php endif; ?></span>
<span class="td-my-item-main"><span class="td-my-item-title"><?php echo esc_html( $item['title'] ); ?></span><b><?php echo wp_kses_post( TD_Frontend_Views::price_html( $item ) ); ?></b><span class="td-my-meta"><?php echo self::icon( 'heart', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo (int) ( $fav_counts[ $id ] ?? 0 ); ?> · <?php echo self::html( TD_Frontend_Views::time_ago( $item['created_at'] ) ); ?></span></span>
				<?php if ( $flag ) : ?><span class="td-my-flag is-<?php echo esc_attr( $item['status'] ); ?>"><?php echo esc_html( $flag ); ?></span><?php endif; ?>
</a>
				<?php if ( $edit ) : ?><a class="td-my-edit" href="<?php echo esc_url( $edit ); ?>" aria-label="<?php echo esc_attr( $item['title'] . ' 수정 · Sửa' ); ?>"><?php echo self::html( $l( '수정', 'Sửa' ) ); ?></a><?php endif; ?>
</div>
			<?php endforeach; ?>
</div>
		<?php else : ?>
<div class="td-my-note"><?php echo self::icon( 'info' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><span><?php echo self::html( $l( '「판매하기」 버튼으로 첫 판매글을 올려 보세요.', 'Hãy đăng tin đầu tiên bằng nút "Đăng tin".' ) ); ?></span></div>
		<?php endif; ?>
<div class="td-my-sec" id="td-my-likes"><h2><?php echo self::html( $l( '찜한 상품', 'Đã thích' ) ); ?></h2><?php if ( count( $liked ) > self::LIKE_LIMIT ) : ?><span class="td-my-meta"><?php echo self::html( sprintf( $l( '최근 %d개', '%d tin gần đây' ), self::LIKE_LIMIT ) ); ?></span><?php endif; ?></div>
		<?php if ( $liked ) : ?>
<div class="td-cards td-cols-4 td-my-cards">
			<?php
			foreach ( array_slice( $liked, 0, self::LIKE_LIMIT ) as $id ) {
				TD_Frontend_Views::render_card( $id, 'card' );
			}
			?>
</div>
		<?php else : ?>
<p class="td-my-meta"><?php echo self::html( $l( '아직 찜한 상품이 없어요. 상품 사진의 하트를 눌러 모아 보세요.', 'Chưa có tin đã thích.' ) ); ?></p>
		<?php endif; ?>
<div class="td-my-sec" id="td-my-blocks"><h2><?php echo self::html( $l( '차단한 사용자', 'Người đã chặn' ) ); ?></h2></div>
		<?php if ( $blocks ) : ?>
<ul class="td-my-blocks">
			<?php foreach ( $blocks as $b ) : ?>
<li class="td-my-block"><?php if ( $b['shop_url'] ) : ?><a class="td-my-block-name notranslate" href="<?php echo esc_url( $b['shop_url'] ); ?>"><?php echo esc_html( $b['nickname'] ); ?></a><?php else : ?><span class="td-my-block-name"><?php echo esc_html( $b['nickname'] ); ?></span><?php endif; ?><?php echo TD_Reports::block_button( $b['user_id'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- block_button() escapes. ?></li>
			<?php endforeach; ?>
</ul>
		<?php else : ?>
<p class="td-my-meta"><?php echo self::html( $l( '차단한 사용자가 없어요. 샵이나 채팅에서 차단할 수 있어요.', 'Chưa chặn ai.' ) ); ?></p>
		<?php endif; ?>
</div>
</div>
</div>
		<?php
		return preg_replace( '/>\s*\n\s*</', '><', trim( (string) ob_get_clean() ) );
	}
}
