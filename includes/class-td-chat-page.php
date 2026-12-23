<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 채팅 화면 [todaydeal_chat] (디자인 시스템 1.0 웹 배치):
 * 왼쪽에 내 대화방 목록, 오른쪽에 고른 방(거래글 요약 · 약속 카드 · 메시지 · 입력).
 * 760px 이하에서는 목록과 방을 한 화면씩 보여 준다.
 * 동작은 거래글 상세의 대화 패널과 같은 assets/js/chat.js 가 맡는다(data-mode="inbox").
 */
class TD_Chat_Page {

	const SHORTCODE = 'todaydeal_chat';

	public static function init() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
	}

	/** 지금 화면이 [todaydeal_chat] 페이지인지. */
	public static function is_page() {
		$post = get_queried_object();
		return is_page() && $post instanceof WP_Post && has_shortcode( $post->post_content, self::SHORTCODE );
	}

	/** [todaydeal_chat] 페이지 주소, 없으면 ''. */
	public static function url() {
		static $url = null;
		if ( null === $url ) {
			$pages = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 's' => '[' . self::SHORTCODE, 'posts_per_page' => 1, 'fields' => 'ids' ) );
			$url   = $pages ? (string) get_permalink( $pages[0] ) : '';
		}
		return $url;
	}

	/** 내 안 읽은 메시지 수(헤더 배지). */
	public static function unread_count() {
		if ( ! is_user_logged_in() ) {
			return 0;
		}
		return (int) array_sum( wp_list_pluck( TD_Chat::rooms_for_user( get_current_user_id() ), 'unread_count' ) );
	}

	public static function body_class( $classes ) {
		if ( self::is_page() ) {
			$classes[] = 'td-chat-screen';
		}
		return $classes;
	}

	public static function enqueue() {
		if ( ! self::is_page() ) {
			return;
		}
		wp_enqueue_style( 'todaydeal-frontend', plugins_url( 'assets/css/frontend.css', TODAYDEAL_PLUGIN_FILE ), array(), TODAYDEAL_VERSION );
		if ( ! is_user_logged_in() ) {
			return;
		}
		wp_enqueue_script( 'todaydeal-chat', plugins_url( 'assets/js/chat.js', TODAYDEAL_PLUGIN_FILE ), array(), TODAYDEAL_VERSION, true );
		wp_enqueue_script( 'todaydeal-deal-survey', plugins_url( 'assets/js/deal-survey.js', TODAYDEAL_PLUGIN_FILE ), array( 'todaydeal-chat' ), TODAYDEAL_VERSION, true );
		wp_localize_script( 'todaydeal-chat', 'tdChat', array(
			'root'     => esc_url_raw( rest_url( 'todaydeal/v1/' ) ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'flags'    => plugins_url( 'assets/flags/', TODAYDEAL_PLUGIN_FILE ),
			'shopBase' => TD_Shop::url_base(),
			// 첫 화면에서 목록을 바로 그리도록 함께 내려 준다(이후에는 chat.js가 주기적으로 다시 받는다).
			'rooms'    => TD_Chat::rooms_for_user( get_current_user_id() ),
		) );
	}

	public static function render() {
		if ( is_admin() || wp_is_json_request() ) {
			return '';
		}
		ob_start();
		if ( ! is_user_logged_in() ) {
			?>
			<div class="td-page td-chatpage"><div class="td-wrap"><div class="td-empty">
				<?php echo TD_Frontend_Views::label( '채팅은 로그인한 뒤 볼 수 있어요.', 'Đăng nhập để xem tin nhắn.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- label() escapes. ?>
				<div class="td-empty-actions"><a class="td-btn" href="<?php echo esc_url( wp_login_url( get_permalink() ) ); ?>">로그인 · Đăng nhập</a></div>
			</div></div></div>
			<?php
			return self::flat( ob_get_clean() );
		}
		?>
		<div class="td-page td-chatpage" id="td-chatpage">
			<div class="td-wrap">
				<div class="td-chatgrid">
					<aside class="td-chatlist" aria-label="대화 목록 · Danh sách">
						<h1 class="td-chatlist-title"><?php echo TD_Frontend_Views::label( '채팅', 'Tin nhắn' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- label() escapes. ?></h1>
						<ul class="td-chat-rooms" id="td-chat-rooms"></ul>
						<p class="td-chatlist-empty" id="td-chat-empty" hidden><?php echo TD_Frontend_Views::label( '아직 대화가 없어요. 마음에 드는 글에서 「거래하기」를 눌러 보세요.', 'Chưa có cuộc trò chuyện.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
					</aside>
					<section class="td-chat is-page" id="td-chat" aria-labelledby="td-chat-title" data-listing="0" data-mode="inbox">
						<header class="td-chat-head">
							<button type="button" class="td-chat-icon" id="td-chat-back" aria-label="대화 목록 · Danh sách"><span aria-hidden="true">‹</span></button>
							<div class="td-chat-heading">
								<h2 id="td-chat-title">거래 대화 · <span lang="vi">Trò chuyện</span></h2>
								<p class="td-chat-sub" id="td-chat-sub"></p>
							</div>
							<button type="button" class="td-chat-icon" id="td-chat-close" hidden aria-label="닫기 · Đóng"><span aria-hidden="true">×</span></button>
						</header>
						<a class="td-chat-strip" id="td-chat-strip" hidden>
							<span class="td-chat-strip-ph" id="td-chat-strip-ph"></span>
							<span class="td-chat-strip-body"><span class="td-chat-strip-title notranslate" id="td-chat-strip-title"></span><strong class="td-chat-strip-price" id="td-chat-strip-price"></strong></span>
							<span class="td-chat-strip-go"><?php echo TD_Frontend_Views::label( '글 보기', 'Xem tin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
						</a>
						<div class="td-deal" id="td-deal" hidden aria-live="polite"></div>
						<p class="td-chat-blank" id="td-chat-blank"><?php echo TD_Frontend_Views::label( '왼쪽에서 대화를 골라 주세요.', 'Chọn một cuộc trò chuyện.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
						<ol class="td-chat-log" id="td-chat-log" role="log" aria-live="polite" aria-label="메시지 · Tin nhắn" hidden></ol>
						<p class="td-chat-status" id="td-chat-status" role="status"></p>
						<form class="td-chat-form" id="td-chat-form" hidden>
							<label for="td-chat-input" class="td-sr-only">메시지 입력 · Nhập tin nhắn</label>
							<textarea id="td-chat-input" rows="1" maxlength="<?php echo (int) TD_Chat::MAX_LENGTH; ?>" placeholder="메시지를 입력하세요 · Nhập tin nhắn"></textarea>
							<button type="submit" class="td-btn">전송 · Gửi</button>
						</form>
					</section>
				</div>
			</div>
		</div>
		<?php
		return self::flat( ob_get_clean() );
	}

	/** 페이지 본문은 wpautop를 거치므로 줄바꿈을 없애 <p>·<br>가 끼지 않게 한다. */
	private static function flat( $html ) {
		return preg_replace( '/\s*\n\s*/', ' ', trim( $html ) );
	}
}
