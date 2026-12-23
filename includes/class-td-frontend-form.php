<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `[todaydeal_listing_form]` shortcode: lets a logged-in member register a
 * listing from the site's front end. Added at the user's request - spec
 * section 8 basic premise #8 explicitly does not require a front-end
 * screen, so this is additive. It is a thin client over the existing,
 * already-validated REST API (same-origin fetch + the standard WP REST
 * cookie/nonce auth) rather than a second, parallel save path.
 */
class TD_Frontend_Form {

	public static function init() {
		add_shortcode( 'todaydeal_listing_form', array( __CLASS__, 'render' ) );
	}

	public static function render() {
		if ( ! is_user_logged_in() ) {
			return '<p>' . esc_html__( '거래글을 등록하려면 로그인이 필요합니다.', 'todaydeal' ) . '</p>'
				. '<p><a class="td-login-link" href="' . esc_url( wp_login_url( get_permalink() ) ) . '" style="display:inline-flex;align-items:center;height:48px;padding:0 20px;border-radius:8px;background:#d7263d;color:#fff;font-size:15px;font-weight:600;text-decoration:none">로그인 · Đăng nhập</a></p>';
		}
		// 수정 모드(v0.16.0): ?edit={거래글 ID}. 주인(또는 전체 관리 권한)만 열 수 있고, 저장은 기존 PATCH API를 쓴다.
		$edit    = null;
		$edit_id = isset( $_GET['edit'] ) ? absint( $_GET['edit'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 읽기 전용 화면.
		if ( $edit_id ) {
			$edit = self::edit_data( $edit_id );
			if ( is_string( $edit ) ) {
				return '<p>' . esc_html( $edit ) . '</p>';
			}
		} elseif ( ! current_user_can( 'todaydeal_create_listings' ) ) {
			return '<p>' . esc_html__( '거래글 등록 권한이 없습니다.', 'todaydeal' ) . '</p>';
		}

		ob_start();
		self::render_styles();
		self::render_markup( $edit );
		$html = ob_get_clean();

		// 스크립트는 본문이 아니라 푸터에서 내보낸다. 본문 안에 두면 콘텐츠 필터(wptexturize)가
		// `i < n` 같은 부등호를 태그로 잘못 읽어 뒤따르는 `&&`를 엔티티로 바꿔 폼 전체가 멈춘다.
		if ( ! has_action( 'wp_footer', array( __CLASS__, 'render_script' ) ) ) {
			add_action( 'wp_footer', array( __CLASS__, 'render_script' ), 20 );
		}
		return $html;
	}

	/** 수정 화면 URL. 등록 폼 페이지가 없으면 ''. */
	public static function edit_url( $post_id ) {
		$base = TD_Frontend_Views::register_url();
		return $base ? add_query_arg( 'edit', (int) $post_id, $base ) : '';
	}

	/**
	 * 수정 모드에 채울 값. 볼 수 없는 글이면 안내 문구(string)를 돌려준다.
	 *
	 * @return array|string
	 */
	private static function edit_data( $post_id ) {
		$post   = get_post( $post_id );
		$status = $post ? (string) get_post_meta( $post_id, TD_Post_Type::META_STATUS, true ) : '';
		if ( ! $post || TD_Post_Type::POST_TYPE !== $post->post_type || 'trash' === $post->post_status || 'deleted' === $status ) {
			return '거래글을 찾을 수 없어요. 이미 삭제된 글일 수 있어요.';
		}
		$uid = get_current_user_id();
		if ( TD_Listings::owner_id( $post_id ) !== $uid && ! current_user_can( 'todaydeal_manage_all_listings' ) ) {
			return '내가 올린 글만 수정할 수 있어요.';
		}
		$data          = TD_Listings::to_response( $post_id, $uid );
		$data['title'] = $post->post_title; // 필터를 거치지 않은 원문
		$data['media'] = array();
		foreach ( (array) $data['media_ids'] as $mid ) {
			$url = wp_get_attachment_image_url( $mid, 'medium' ) ?: wp_get_attachment_url( $mid );
			if ( $url ) {
				$data['media'][] = array( 'id' => (int) $mid, 'url' => $url );
			}
		}
		$data['transitions']      = TD_Listings::MANUAL_TRANSITIONS[ $status ] ?? array();
		$data['view_url']         = get_permalink( $post_id );
		$data['after_delete_url'] = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : home_url( '/' );
		return $data;
	}

	private static function render_styles() {
		?>
		<style>
			/* 디자인 시스템 1.0 · 3단계 등록(사진 → 상품 정보 → 가격·거래). 폭 600px, 아래에 붙는 단계 버튼 줄. */
			.td-sell{--s-ink:#111111;--s-muted:#6b6b6b;--s-line:#eaeaea;--s-surface:#f7f7f8;--s-primary:#d7263d;--s-primary-strong:#a3192c;max-width:600px;margin:0 auto;padding:24px 0 0;color:var(--s-ink);font-size:15px;line-height:22px}
			.td-sell .td-hidden,.td-sell [hidden]{display:none!important}
			.td-sell .td-sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap}
			.td-sell-title{margin:0 0 16px;font-size:22px;line-height:28px;font-weight:700;letter-spacing:-.01em}
			.td-sell .td-vi{font-weight:400;color:var(--s-muted);font-size:.87em}
			.td-steps{display:flex;align-items:center;gap:8px;list-style:none;margin:0 0 24px;padding:0}
			.td-step{display:flex;align-items:center;gap:8px;flex:0 0 auto;font-size:13px;line-height:18px;font-weight:600;color:var(--s-muted)}
			.td-step+.td-step::before{content:"";width:24px;height:1px;background:var(--s-line)}
			.td-step-n{flex:0 0 24px;width:24px;height:24px;border-radius:50%;border:1px solid var(--s-line);display:inline-flex;align-items:center;justify-content:center;font-size:12px;background:#fff}
			.td-step.is-on{color:var(--s-ink)}
			.td-step.is-on .td-step-n,.td-step.is-done .td-step-n{background:var(--s-ink);border-color:var(--s-ink);color:#fff}
			.td-step .td-vi{display:none}
			.td-pane-title{margin:0 0 20px;font-size:17px;line-height:24px;font-weight:700}
			.td-pane-title:focus{outline:0}
			.td-form .td-row{margin:0 0 20px}
			.td-form label,.td-form legend{display:block;font-size:13px;line-height:18px;font-weight:600;margin:0 0 6px;padding:0}
			.td-form fieldset{border:0;padding:0;min-width:0}
			.td-form .td-help{display:block;margin-top:2px;color:var(--s-muted);font-size:13px;font-weight:400}
			.td-form input[type=text],.td-form input[type=number],.td-form input[type=date],.td-form input[type=datetime-local],.td-form textarea,.td-form select{box-sizing:border-box;width:100%;max-width:none!important;height:48px;padding:0 12px;border:1px solid var(--s-line);border-radius:8px;background:#fff;color:var(--s-ink);font:inherit;font-size:15px}
			.td-form textarea{height:auto;min-height:120px;padding:12px;line-height:22px;resize:vertical}
			.td-form input:focus,.td-form textarea:focus,.td-form select:focus{border-color:var(--s-ink);outline:0}
			.td-form :focus-visible{outline:2px solid var(--s-ink);outline-offset:2px}
			.td-form .is-error{border-color:#a61b1b!important}
			.td-form .td-short{max-width:160px!important}
			.td-form .req{color:#a61b1b;font-weight:600}
			.td-opts{display:flex;flex-wrap:wrap;gap:8px}
			.td-form .td-opt,.td-form .td-cats-field>label{display:inline-flex!important;align-items:center;gap:6px;min-height:36px;margin:0 8px 8px 0!important;padding:0 14px;border:1px solid var(--s-line);border-radius:999px;font-size:14px;font-weight:400;cursor:pointer;background:#fff}
			.td-form .td-opt{margin:0!important}
			.td-form .td-opt input,.td-form .td-cats-field>label input{position:absolute;opacity:0;width:1px;height:1px}
			.td-form .td-opt:has(input:checked),.td-form .td-cats-field>label:has(input:checked){background:var(--s-ink);border-color:var(--s-ink);color:#fff;font-weight:600}
			.td-form .td-opt:has(input:checked) .td-vi{color:#fff}
			.td-form .td-opt:has(input:focus-visible),.td-form .td-cats-field>label:has(input:focus-visible){outline:2px solid var(--s-ink);outline-offset:2px}
			.td-form .td-cat-fields{border-left:2px solid var(--s-line);padding-left:12px;margin:4px 0 12px}
			.td-form .td-cat-fields .td-row{margin-bottom:12px}
			.td-photos{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px}
			.td-form .td-addph,.td-ph{position:relative;aspect-ratio:1;margin:0;border-radius:8px;overflow:hidden;background:var(--s-surface)}
			.td-form .td-addph{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;border:1px dashed #8a8a8a;color:var(--s-muted);font-size:13px;font-weight:600;cursor:pointer}
			.td-form .td-addph:hover{border-color:var(--s-ink);color:var(--s-ink)}
			.td-form .td-addph.is-full{display:none}
			.td-form:has(#td-media-input:focus-visible) .td-addph{outline:2px solid var(--s-ink);outline-offset:2px}
			.td-addph-plus{font-size:24px;line-height:24px;font-weight:400}
			.td-ph img{width:100%;height:100%;object-fit:cover;display:block}
			.td-ph-main{position:absolute;left:6px;bottom:6px;padding:2px 6px;border-radius:4px;background:var(--s-ink);color:#fff;font-size:11px;line-height:14px;font-weight:600}
			.td-form .td-ph-x{position:absolute;top:0;right:0;width:44px;height:44px;padding:0;border:0;background:transparent;cursor:pointer}
			.td-form .td-ph-x::before{content:"×";position:absolute;top:6px;right:6px;width:24px;height:24px;border-radius:50%;background:#111111cc;color:#fff;font-size:16px;line-height:24px;text-align:center}
			.td-price-row{display:flex;gap:8px}
			.td-price-input{font-weight:700;text-align:right}
			.td-expires-presets{display:flex;gap:8px;margin-bottom:8px}
			.td-form .td-expires-presets button{height:36px;padding:0 14px;border:1px solid var(--s-line);border-radius:999px;background:#fff;font:inherit;font-size:14px;cursor:pointer}
			.td-form .td-expires-presets button:hover{border-color:var(--s-ink)}
			.td-tz-label{display:block;margin-top:4px;font-size:13px;color:var(--s-muted)}
			.td-multi-note{color:var(--s-muted);font-size:13px}
			/* 수정 모드: 상태 줄과 안내 */
			.td-edit-status{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;margin:0 0 24px;padding:12px 16px;border-radius:8px;background:var(--s-surface)}
			.td-edit-status-now{display:flex;flex-direction:column;font-size:13px;line-height:18px;color:var(--s-muted)}
			.td-edit-status-now strong{font-size:15px;line-height:22px;color:var(--s-ink)}
			.td-edit-status-acts{display:flex;flex-wrap:wrap;gap:8px}
			.td-sell .td-sbtn{height:44px;padding:0 14px;border:1px solid var(--s-ink);border-radius:8px;background:#fff;color:var(--s-ink);font:inherit;font-size:14px;font-weight:600;cursor:pointer}
			.td-sell .td-sbtn:hover{background:var(--s-line)}
			.td-sell .td-sbtn.is-danger{border-color:transparent;background:transparent;color:#a61b1b;text-decoration:underline}
			.td-sell .td-sbtn[disabled]{opacity:.5;cursor:default}
			.td-sell .td-sbtn:focus-visible{outline:2px solid var(--s-ink);outline-offset:2px}
			.td-edit-status-note{flex:1 0 100%;margin:0;font-size:13px;line-height:18px;color:var(--s-muted)}
			.td-edit-note{margin:0 0 20px;padding:12px;border-radius:8px;background:var(--s-surface);font-size:14px;line-height:20px}
			/* 선호 장소: 도시·거점 한 줄, 위도·경도 한 줄 */
			.td-form .td-place-picker{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
			.td-form .td-place-picker br{display:none}
			.td-form .td-place-picker>:not(br):not([type=hidden]){margin-top:0!important;display:block!important}
			.td-form .td-place-picker input[name=place_name],.td-form .td-place-picker input[name=map_url],.td-form .td-place-map,.td-form .td-place-picker .description{grid-column:1/-1}
			.td-form .td-place-map{max-width:none!important;border:1px solid var(--s-line)!important;border-radius:8px;overflow:hidden}
			.td-form .td-place-picker .description{margin:0;font-size:13px;line-height:18px;color:var(--s-muted)}
			/* 멀티 상품 */
			.td-form .td-multi-item{border:1px solid var(--s-line);border-radius:8px;padding:16px;margin-bottom:12px;background:#fff}
			.td-form .td-multi-head{display:flex;align-items:center;gap:8px;margin-bottom:12px}
			.td-form .td-multi-order{flex:0 0 24px;height:24px;border-radius:50%;background:var(--s-ink);color:#fff;font-weight:600;display:inline-flex;align-items:center;justify-content:center;font-size:12px}
			.td-form .td-multi-title{font-weight:600}
			.td-form .td-multi-ctl{margin-left:auto;display:flex;gap:4px}
			.td-form .td-multi-ctl button{width:44px;height:44px;padding:0;border:1px solid var(--s-line);border-radius:8px;background:#fff;cursor:pointer;font-size:15px;line-height:1}
			.td-form .td-multi-ctl button:hover{background:var(--s-surface)}
			.td-form .td-multi-ctl .td-remove:hover{background:#fef1f1;color:#a61b1b}
			.td-form .td-multi-item .td-row{margin-bottom:12px}
			.td-form .td-multi-add{width:100%;height:48px;border:1px dashed var(--s-ink);color:var(--s-ink);background:#fff;border-radius:8px;cursor:pointer;font:inherit;font-weight:600}
			.td-form .td-multi-add:hover{background:var(--s-surface)}
			.td-form .td-item-media-badge{display:block;margin-top:4px;font-size:13px;color:var(--s-muted)}
			/* 알림 · 단계 버튼 줄 */
			.td-form .td-msg{margin:0 0 16px;padding:12px;border-radius:8px;font-size:14px;line-height:20px}
			.td-form .td-msg.error{background:#fef1f1;color:#a61b1b}
			.td-form .td-msg.success{background:#e3f3eb;color:#0b7a55}
			.td-footbar{position:sticky;bottom:0;z-index:20;display:flex;gap:8px;margin:8px -16px 0;padding:12px 16px calc(12px + env(safe-area-inset-bottom,0px));border-top:1px solid var(--s-line);background:#ffffffcc;-webkit-backdrop-filter:blur(20px) saturate(1.4);backdrop-filter:blur(20px) saturate(1.4)}
			.td-sell .td-fbtn{flex:1;display:inline-flex;align-items:center;justify-content:center;gap:6px;height:48px;padding:0 20px;border:1px solid transparent;border-radius:8px;font:inherit;font-size:15px;font-weight:600;text-decoration:none;cursor:pointer}
			.td-sell .td-fbtn.is-ghost{flex:0 0 auto;background:#fff;border-color:var(--s-ink);color:var(--s-ink)}
			.td-sell .td-fbtn.is-ghost:hover{background:var(--s-surface)}
			.td-sell .td-fbtn.is-ink{background:var(--s-ink);color:#fff}
			.td-sell .td-fbtn.is-ink:hover{background:#333}
			.td-sell .td-fbtn.is-primary{background:var(--s-primary);color:#fff}
			.td-sell .td-fbtn.is-primary:hover{background:var(--s-primary-strong)}
			.td-sell .td-fbtn[disabled]{background:var(--s-surface);border-color:var(--s-line);color:#8a8a8a;cursor:default}
			.td-sell .td-fbtn .td-vi{color:inherit;opacity:.8}
			.td-sell .td-fbtn:focus-visible{outline:2px solid var(--s-ink);outline-offset:2px}
			/* 완료 */
			.td-done{padding:48px 0 64px;text-align:center}
			.td-done-check{width:64px;height:64px;margin:0 auto 16px;border-radius:50%;background:#e3f3eb;color:#0b7a55;display:flex;align-items:center;justify-content:center}
			.td-done-title{margin:0 0 8px;font-size:22px;line-height:28px;font-weight:700}
			.td-done-title:focus{outline:0}
			.td-done-sub{margin:0 0 24px;color:var(--s-muted)}
			.td-done-actions{display:flex;flex-direction:column;gap:8px;max-width:320px;margin:0 auto}
			.td-done-actions .td-fbtn{flex:0 0 48px}
			/* 등록 화면에서는 탭바 대신 단계 버튼 줄을 쓴다 */
			body:has(.td-sell) .td-tabbar,body:has(.td-sell) .wp-block-template-part.is-style-sticky-bottom,body:has(.td-sell) .wp-block-post-title{display:none}
			@media (max-width:760px){
				body.td-has-chrome:has(.td-sell){padding-bottom:0}
				.td-sell{padding-top:16px}
				.td-photos{grid-template-columns:repeat(3,minmax(0,1fr))}
				.td-step+.td-step::before{width:12px}
			}
			@media (prefers-reduced-motion:no-preference){.td-sell .td-fbtn{transition:background-color .15s}}
		</style>
		<?php
	}

	private static function render_markup( $edit = null ) {
		$categories = TD_Taxonomy_Adapter::is_available() ? TD_Taxonomy_Adapter::get_categories() : array();
		$is_buy     = $edit && 'buy' === $edit['listing_type'];
		$st_labels  = array(
			'open'      => $edit && 'draft' === $edit['status'] ? array( '올리기', 'Đăng tin' ) : ( $is_buy ? array( '다시 구하기', 'Đăng lại' ) : array( '다시 판매하기', 'Mở bán lại' ) ),
			'hidden'    => array( '숨기기', 'Ẩn tin' ),
			'completed' => $is_buy ? array( '구매완료로 바꾸기', 'Đã mua' ) : array( '판매완료로 바꾸기', 'Đã bán' ),
		);
		?>
		<div class="td-page td-sell">
		<form class="td-form" id="td-listing-form" novalidate<?php echo $edit ? ' data-edit="' . esc_attr( wp_json_encode( $edit ) ) . '"' : ''; ?>>
			<?php if ( $edit ) : ?>
			<h1 class="td-sell-title">글 수정하기 <span class="td-vi" lang="vi">Sửa tin</span></h1>
			<div class="td-edit-status" id="td-edit-status">
				<div class="td-edit-status-now"><span>지금 상태 <span class="td-vi" lang="vi">Trạng thái</span></span><strong><?php echo esc_html( $edit['status_label'] ); ?></strong></div>
				<div class="td-edit-status-acts">
					<?php foreach ( $edit['transitions'] as $to ) : ?>
						<?php if ( isset( $st_labels[ $to ] ) ) : ?>
							<button type="button" class="td-sbtn" data-status="<?php echo esc_attr( $to ); ?>"<?php echo 'completed' === $to ? ' data-confirm="거래완료로 바꾸면 잡혀 있는 약속이 모두 취소돼요. 바꿀까요?"' : ''; ?>><?php echo esc_html( $st_labels[ $to ][0] ); ?> <span class="td-vi" lang="vi"><?php echo esc_html( $st_labels[ $to ][1] ); ?></span></button>
						<?php endif; ?>
					<?php endforeach; ?>
					<button type="button" class="td-sbtn is-danger" data-status="deleted" data-confirm="이 글을 삭제할까요? 삭제한 글은 되돌릴 수 없어요.">삭제하기 <span class="td-vi" lang="vi">Xóa tin</span></button>
				</div>
				<?php if ( 'reserved' === $edit['status'] ) : ?>
					<p class="td-edit-status-note">예약중인 글은 채팅에서 약속을 완료하거나 취소하면 상태가 바뀌어요. <span class="td-vi" lang="vi">Trạng thái sẽ đổi khi cuộc hẹn hoàn tất hoặc bị hủy.</span></p>
				<?php endif; ?>
			</div>
			<?php else : ?>
			<h1 class="td-sell-title">판매하기 <span class="td-vi" lang="vi">Đăng tin</span></h1>
			<?php endif; ?>
			<ol class="td-steps" id="td-steps" aria-label="등록 단계">
				<li class="td-step is-on" data-step="1" aria-current="step"><span class="td-step-n" aria-hidden="true">1</span><span class="td-step-t">사진 <span class="td-vi" lang="vi">Ảnh</span></span></li>
				<li class="td-step" data-step="2"><span class="td-step-n" aria-hidden="true">2</span><span class="td-step-t">상품 정보 <span class="td-vi" lang="vi">Thông tin</span></span></li>
				<li class="td-step" data-step="3"><span class="td-step-n" aria-hidden="true">3</span><span class="td-step-t">가격·거래 <span class="td-vi" lang="vi">Giá</span></span></li>
			</ol>

			<section class="td-pane" data-step="1" aria-labelledby="td-pane-1">
				<h2 class="td-pane-title" id="td-pane-1" tabindex="-1">사진을 올려 주세요 <span class="td-vi" lang="vi">Thêm ảnh</span></h2>

				<p class="td-edit-note" id="td-edit-multi-note" hidden>멀티 상품의 상품 목록·가격·사진은 아직 여기서 고칠 수 없어요. 제목·설명·카테고리·거래 장소를 바꿀 수 있어요. <span class="td-vi" lang="vi">Tin nhiều sản phẩm: chỉ sửa được tiêu đề, mô tả, danh mục và địa điểm.</span></p>

				<fieldset class="td-row td-edit-lock">
					<legend>거래 유형</legend>
					<div class="td-opts">
						<label class="td-opt"><input type="radio" name="listing_type" value="sell" checked /> 팔아요</label>
						<label class="td-opt"><input type="radio" name="listing_type" value="buy" /> 구해요</label>
					</div>
				</fieldset>

				<fieldset class="td-row td-edit-lock">
					<legend>상품 등록 방식 · <span class="td-vi" lang="vi">Hình thức đăng sản phẩm</span></legend>
					<div class="td-opts">
						<label class="td-opt"><input type="radio" name="registration_mode" value="single" checked /> 단일 상품 <span class="td-vi" lang="vi">Sản phẩm đơn</span></label>
						<label class="td-opt"><input type="radio" name="registration_mode" value="multi" /> 멀티 상품 <span class="td-vi" lang="vi">Nhiều sản phẩm</span></label>
					</div>
				</fieldset>

				<div class="td-row td-single-prod">
					<label for="td-media-input">이미지 <span class="td-help" id="td-media-help">팔아요 1~5장, 구해요 0~3장 (JPEG·PNG·WebP). 첫 사진이 대표 사진이에요.</span></label>
					<div class="td-photos" id="td-photos">
						<label class="td-addph" for="td-media-input"><span class="td-addph-plus" aria-hidden="true">+</span><span id="td-photo-count">0/5</span></label>
					</div>
					<input type="file" class="td-sr-only" name="media" id="td-media-input" aria-describedby="td-media-help" accept="image/jpeg,image/png,image/webp" multiple />
				</div>

				<div class="td-row td-multi-prod td-hidden" role="group" aria-label="멀티 상품 목록">
					<label>상품 목록 · <span class="td-vi" lang="vi">Danh sách sản phẩm</span> <span class="td-help" id="td-multi-help">상품을 순서대로 등록하세요. 각 상품에 상품명·스펙·상품구성·상태·희망가격(VND)·상품사진을 입력하고, ↑↓ 버튼으로 표시 순서를 바꿉니다.</span></label>
					<div id="td-multi-items"></div>
					<div class="td-multi-actions"><button type="button" class="td-multi-add" id="td-multi-add">＋ 상품 추가 · Thêm sản phẩm</button></div>
				</div>
			</section>

			<section class="td-pane" data-step="2" aria-labelledby="td-pane-2" hidden>
				<h2 class="td-pane-title" id="td-pane-2" tabindex="-1">어떤 물건인가요? <span class="td-vi" lang="vi">Thông tin sản phẩm</span></h2>

				<div class="td-row"><label for="td-f-title">제목 (필수)</label><input type="text" id="td-f-title" name="title" required /></div>
				<div class="td-row td-single-prod"><label for="td-f-product">상품 고유명</label><input type="text" id="td-f-product" name="product_name" placeholder="예: iPhone 15 Pro 256GB" /></div>
				<div class="td-row"><label for="td-f-desc">설명</label><textarea id="td-f-desc" name="description" rows="5"></textarea></div>

				<fieldset class="td-row td-cats-field">
					<legend>카테고리</legend>
				<?php foreach ( $categories as $cat ) : ?>
					<?php $extra_fields = TD_Category_Fields::get_fields_for_term( $cat->term_id ); ?>
					<label style="display:inline-block;margin-right:12px">
						<input type="checkbox" class="td-category-checkbox" name="category_ids[]" value="<?php echo esc_attr( $cat->term_id ); ?>" />
						<?php echo esc_html( $cat->name ); ?>
					</label>
					<?php if ( ! empty( $extra_fields ) ) : ?>
						<div class="td-cat-fields td-hidden" data-term-id="<?php echo esc_attr( $cat->term_id ); ?>">
							<?php foreach ( $extra_fields as $field ) : ?>
								<div class="td-row">
									<label><?php echo esc_html( $field['label'] . ( $field['required'] ? ' *' : '' ) ); ?></label>
									<?php if ( 'select' === $field['type'] ) : ?>
										<select name="extra_fields[<?php echo esc_attr( $field['key'] ); ?>]">
											<option value="">-- 선택 --</option>
											<?php foreach ( (array) ( $field['options'] ?? array() ) as $opt ) : ?>
												<option value="<?php echo esc_attr( $opt ); ?>"><?php echo esc_html( $opt ); ?></option>
											<?php endforeach; ?>
										</select>
									<?php elseif ( 'checkbox' === $field['type'] ) : ?>
										<input type="checkbox" name="extra_fields[<?php echo esc_attr( $field['key'] ); ?>]" value="1" />
									<?php else : ?>
										<input type="<?php echo esc_attr( 'date' === $field['type'] ? 'date' : ( 'number' === $field['type'] ? 'number' : 'text' ) ); ?>" name="extra_fields[<?php echo esc_attr( $field['key'] ); ?>]" />
									<?php endif; ?>
								</div>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
				<?php endforeach; ?>
				</fieldset>

				<div class="td-row td-single-prod"><label for="td-f-cond">물품 상태</label><input type="text" id="td-f-cond" name="condition" list="td-f-cond-list" placeholder="예: 사용감 적음" />
					<datalist id="td-f-cond-list"><option value="새 상품"></option><option value="사용감 적음"></option><option value="사용감 있음"></option></datalist></div>
				<div class="td-row td-only-buy td-hidden"><label for="td-f-condpref">희망 상태</label><input type="text" id="td-f-condpref" name="condition_preference" /></div>
				<div class="td-row td-only-buy td-hidden"><label for="td-f-qty">수량</label><input type="number" id="td-f-qty" name="quantity" value="1" min="1" /></div>
			</section>

			<section class="td-pane" data-step="3" aria-labelledby="td-pane-3" hidden>
				<h2 class="td-pane-title" id="td-pane-3" tabindex="-1">가격과 거래 장소 <span class="td-vi" lang="vi">Giá và địa điểm</span></h2>

				<div class="td-row td-single-prod">
					<label for="td-f-price">가격 (필수) <span class="td-only-buy td-hidden">— 최소 ~ 최대</span><span class="td-help" id="td-f-price-help">최대 2,000,000,000</span></label>
					<div class="td-price-row">
						<input type="text" inputmode="numeric" class="td-price-input" maxlength="13" id="td-f-price" name="price_min" aria-describedby="td-f-price-help" required />
						<input type="text" inputmode="numeric" class="td-price-input td-only-buy td-hidden" maxlength="13" name="price_max" placeholder="최대 가격" aria-label="최대 가격" />
					</div>
				</div>
				<div class="td-row td-single-prod">
					<label for="td-f-currency">통화</label>
					<select id="td-f-currency" name="currency" class="td-short">
						<option value="VND" selected>VND</option>
						<option value="USD">USD</option>
						<option value="KRW">KRW</option>
					</select>
				</div>
				<p class="td-row td-multi-note td-multi-prod td-hidden">멀티 상품은 1단계에서 상품마다 희망가격(VND)을 적었어요.</p>

				<div class="td-row td-only-buy td-hidden"><label for="td-f-expires">만료 일시 (필수)</label>
					<span class="td-expires-presets" role="group" aria-label="만료 일시 빠른 지정">
						<button type="button" data-weeks="1">1주</button>
						<button type="button" data-weeks="2">2주</button>
						<button type="button" data-weeks="4">4주</button>
					</span>
					<input type="datetime-local" id="td-f-expires" name="expires_at" />
					<span class="td-tz-label"></span></div>

				<fieldset class="td-row">
					<legend>선호 장소 (도시 / 거점)</legend>
					<?php self::render_place_picker( '', $edit ? array_filter( (array) $edit['location'] ) : array() ); ?>
				</fieldset>
				<div class="td-row td-only-buy td-hidden"><label for="td-f-radius">희망 거래 반경(km)</label><input type="number" id="td-f-radius" name="search_radius_km" class="td-short" /></div>
			</section>

			<div class="td-msg td-hidden" id="td-form-msg" role="status" aria-live="polite"></div>

			<div class="td-footbar">
				<button type="button" class="td-fbtn is-ghost" id="td-step-prev" hidden>이전 <span class="td-vi" lang="vi">Quay lại</span></button>
				<button type="button" class="td-fbtn is-ink" id="td-step-next">다음 <span class="td-vi" lang="vi">Tiếp</span></button>
				<button type="submit" class="td-fbtn is-primary" id="td-step-submit" hidden><?php echo $edit ? '수정 저장 <span class="td-vi" lang="vi">Lưu</span>' : '거래글 등록'; ?></button>
			</div>
		</form>

		<div class="td-done" id="td-done" hidden>
			<div class="td-done-check" aria-hidden="true"><svg viewBox="0 0 24 24" width="32" height="32" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></div>
			<h2 class="td-done-title" id="td-done-title" tabindex="-1"><?php echo $edit ? '글을 수정했어요 <span class="td-vi" lang="vi">Đã lưu thay đổi</span>' : '글을 올렸어요 <span class="td-vi" lang="vi">Đã đăng tin</span>'; ?></h2>
			<p class="td-done-sub" id="td-done-sub"></p>
			<div class="td-done-actions">
				<a class="td-fbtn is-primary" id="td-done-view" href="<?php echo esc_url( home_url( '/' ) ); ?>">내 글 보기 <span class="td-vi" lang="vi">Xem tin</span></a>
				<button type="button" class="td-fbtn is-ghost" id="td-done-again"><?php echo $edit ? '계속 수정하기 <span class="td-vi" lang="vi">Sửa tiếp</span>' : '하나 더 올리기 <span class="td-vi" lang="vi">Đăng thêm</span>'; ?></button>
			</div>
		</div>
		</div>
		<?php
	}

	/**
	 * 선호 장소 선택 UI (도시 → 거점 → 별도 지정). wp-admin 편집 화면도 같은
	 * 마크업을 쓰도록 공개한다. `$prefix`가 있으면 필드명이 `prefix[key]`가 된다.
	 * `$current`는 저장된 location 값(없으면 첫 도시의 첫 거점이 기본 선택).
	 */
	public static function render_place_picker( $prefix = '', array $current = array() ) {
		$name = function ( $key ) use ( $prefix ) {
			return $prefix ? $prefix . '[' . $key . ']' : $key;
		};
		?>
		<div class="td-place-picker" data-presets="<?php echo esc_attr( wp_json_encode( TD_Listings::PLACE_PRESETS ) ); ?>" data-current="<?php echo esc_attr( wp_json_encode( $current ) ); ?>">
			<select class="td-place-city" aria-label="도시" style="max-width:200px;display:inline-block">
				<?php foreach ( TD_Listings::PLACE_PRESETS as $key => $preset ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $preset['label'] ); ?></option>
				<?php endforeach; ?>
			</select>
			<select class="td-place-spot" aria-label="거점" style="max-width:260px;display:inline-block"></select>
			<input type="hidden" name="<?php echo esc_attr( $name( 'country' ) ); ?>" />
			<input type="hidden" name="<?php echo esc_attr( $name( 'city' ) ); ?>" />
			<br/>
			<input type="text" name="<?php echo esc_attr( $name( 'place_name' ) ); ?>" placeholder="장소명" aria-label="장소명" style="margin-top:6px" />
			<br/>
			<input type="text" name="<?php echo esc_attr( $name( 'map_url' ) ); ?>" placeholder="구글맵 링크 (https://maps.app.goo.gl/...)" aria-label="구글맵 링크" style="margin-top:6px" />
			<br/>
			<input type="text" name="<?php echo esc_attr( $name( 'latitude' ) ); ?>" placeholder="위도" aria-label="위도 (필수)" style="max-width:150px;display:inline-block;margin-top:6px" required />
			<input type="text" name="<?php echo esc_attr( $name( 'longitude' ) ); ?>" placeholder="경도" aria-label="경도 (필수)" style="max-width:150px;display:inline-block;margin-top:6px" required />
			<?php $maps_key = TD_Listings::google_maps_api_key(); ?>
			<?php if ( $maps_key ) : ?>
				<div class="td-place-map" role="application" aria-label="위치 선택 지도: 클릭하면 좌표가 입력됩니다. 키보드 사용자는 위도·경도 칸에 직접 입력하세요." data-key="<?php echo esc_attr( $maps_key ); ?>" style="height:320px;max-width:640px;margin-top:8px;border:1px solid #ddd"></div>
				<p class="description" style="margin-top:4px">지도를 클릭하면 그 위치가 "별도 지정"으로 선택되고 장소명(장소 이름 또는 주소, 뒤에 베트남어 이름)·좌표·구글맵 링크가 채워집니다. 장소명은 고칠 수 있습니다.</p>
			<?php elseif ( current_user_can( 'manage_options' ) ) : ?>
				<p class="description" style="margin-top:6px">지도에서 위치를 고르려면 TodayDeal &gt; Status Info에서 Google Maps API 키를 입력하세요.</p>
			<?php endif; ?>
		</div>
		<script>
		// 시간대 변환 도우미: 특정 IANA 시간대의 "벽시계" 시각(YYYY-MM-DDTHH:mm)과 UTC 간 변환.
		window.tdZoned = window.tdZoned || {
			local: function(ms, tz){
				var p = {};
				new Intl.DateTimeFormat('en-CA', { timeZone: tz, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
					.formatToParts(new Date(ms)).forEach(function(x){ p[x.type] = x.value; });
				return p.year + '-' + p.month + '-' + p.day + 'T' + p.hour + ':' + p.minute;
			},
			toIso: function(local, tz){
				var guess = Date.parse(local + 'Z');
				var offset = Date.parse(window.tdZoned.local(guess, tz) + 'Z') - guess;
				return new Date(guess - offset).toISOString();
			}
		};
		(function(root){
			var presets = JSON.parse(root.dataset.presets);
			var cityEl = root.querySelector('.td-place-city');
			var spotEl = root.querySelector('.td-place-spot');
			var field = function(key){ return root.querySelector('[name="' + <?php echo wp_json_encode( $prefix ? $prefix . '[' : '' ); ?> + key + <?php echo wp_json_encode( $prefix ? ']' : '' ); ?> + '"]'); };
			var editable = ['place_name', 'map_url', 'latitude', 'longitude'];

			function fillSpots(){
				spotEl.innerHTML = '';
				var places = presets[cityEl.value].places || {};
				Object.keys(places).forEach(function(key){ spotEl.add(new Option(places[key].place_name, key)); });
				spotEl.add(new Option('별도 지정', 'custom'));
			}
			function apply(values){
				var city = presets[cityEl.value];
				field('country').value = city.country;
				field('city').value = city.city;
				(root.closest('form') || document).querySelectorAll('.td-tz-label').forEach(function(el){ el.textContent = city.tz_label; });
				var place = (city.places || {})[spotEl.value];
				editable.forEach(function(key){
					var el = field(key);
					if (place) { el.value = place[key]; }
					else if (values) { el.value = values[key] || ''; }
					else if (el.readOnly) { el.value = ''; }
					el.readOnly = !!place;
				});
				syncMap();
			}

			// 지도: 현재 좌표에 마커를 두고, 좌표가 없으면 도시의 첫 거점을 중심으로 보여 준다.
			// 클릭하면 "별도 지정"으로 바꾸고 좌표와 구글맵 링크를 채운다.
			var mapEl = root.querySelector('.td-place-map'), map, marker;
			function currentLatLng(){
				var lat = parseFloat(field('latitude').value), lng = parseFloat(field('longitude').value);
				return isNaN(lat) || isNaN(lng) ? null : { lat: lat, lng: lng };
			}
			function syncMap(){
				if (!map) return;
				var pos = currentLatLng();
				if (!pos) {
					var places = presets[cityEl.value].places || {}, first = places[Object.keys(places)[0]];
					if (first) { map.setCenter({ lat: parseFloat(first.latitude), lng: parseFloat(first.longitude) }); }
				} else {
					map.setCenter(pos);
				}
				marker.setPosition(pos);
				marker.setVisible(!!pos);
			}
			var lookupSeq = 0;
			function pickOnMap(e){
				if (spotEl.value !== 'custom') { spotEl.value = 'custom'; apply(null); }
				var lat = e.latLng.lat().toFixed(7), lng = e.latLng.lng().toFixed(7);
				var url = 'https://www.google.com/maps/search/?api=1&query=' + lat + ',' + lng;
				field('latitude').value = lat;
				field('longitude').value = lng;
				field('map_url').value = e.placeId ? url + '&query_place_id=' + encodeURIComponent(e.placeId) : url;
				syncMap();

				// 장소명: 지도 위 장소(POI)를 찍었으면 그 장소 이름, 아니면 좌표의 주소(역지오코딩).
				// 사용자 언어 이름 뒤에 베트남어 이름을 괄호로 붙인다(같으면 생략).
				var seq = ++lookupSeq, nameEl = field('place_name');
				nameEl.value = '';
				nameEl.placeholder = '장소명 찾는 중...';
				function placeName(lang){
					return google.maps.importLibrary('places').then(function(lib){
						var place = new lib.Place(lang ? { id: e.placeId, requestedLanguage: lang } : { id: e.placeId });
						return place.fetchFields({ fields: ['displayName'] }).then(function(){ return place.displayName; });
					});
				}
				function addressName(lang){
					var req = { location: e.latLng };
					if (lang) { req.language = lang; }
					return new google.maps.Geocoder().geocode(req).then(function(res){ return res.results[0] && res.results[0].formatted_address; });
				}
				function multiLang(lookup){
					var soft = function(p){ return p.catch(function(){ return null; }); };
					return Promise.all([lookup(null), soft(lookup('vi'))]).then(function(r){
						var local = r[0], vi = r[1];
						if (!local) { throw new Error('no name'); }
						return vi && vi !== local ? local + ' (' + vi + ')' : local;
					});
				}
				(e.placeId ? multiLang(placeName) : Promise.reject()).catch(function(){
					return multiLang(addressName);
				}).then(function(name){
					if (seq !== lookupSeq) return;
					nameEl.value = name || '';
					nameEl.placeholder = name ? '장소명' : '장소명 (주소를 찾지 못했습니다. 직접 입력하세요)';
				}, function(){
					if (seq !== lookupSeq) return;
					nameEl.placeholder = '장소명 (주소를 찾지 못했습니다. 직접 입력하세요)';
				});
			}
			if (mapEl) {
				window.tdMapsReady = window.tdMapsReady || new Promise(function(resolve){
					window.tdMapsLoaded = resolve;
					var s = document.createElement('script');
					s.src = 'https://maps.googleapis.com/maps/api/js?key=' + encodeURIComponent(mapEl.dataset.key) + '&loading=async&callback=tdMapsLoaded';
					s.async = true;
					document.head.appendChild(s);
				});
				window.tdMapsReady.then(function(){ return google.maps.importLibrary('maps'); }).then(function(){ return google.maps.importLibrary('marker'); }).then(function(){
					map = new google.maps.Map(mapEl, { zoom: 16, center: { lat: 0, lng: 0 }, streetViewControl: false, mapTypeControl: false });
					marker = new google.maps.Marker({ map: map });
					map.addListener('click', function(e){
						if (e.placeId) { e.stop(); } // 기본 정보창 대신 우리가 선택 처리
						pickOnMap(e);
					});
					syncMap();
				});
				['latitude', 'longitude'].forEach(function(key){ field(key).addEventListener('change', syncMap); });
			}
			function init(current){
				cityEl.selectedIndex = 0;
				var cityName = (current && current.city || '').toLowerCase();
				Object.keys(presets).forEach(function(key){
					if (presets[key].aliases.some(function(a){ return a.toLowerCase() === cityName; })) { cityEl.value = key; }
				});
				fillSpots();
				if (current && current.city) {
					var places = presets[cityEl.value].places || {};
					var match = Object.keys(places).filter(function(key){ return places[key].place_name === current.place_name; })[0];
					spotEl.value = match || 'custom';
					apply(match ? null : current);
				} else {
					apply(null);
				}
			}
			root.tdTimezone = function(){ return presets[cityEl.value].timezone; };
			cityEl.addEventListener('change', function(){ fillSpots(); apply(null); });
			spotEl.addEventListener('change', function(){ apply(null); });
			var form = root.closest('form');
			if (form) { form.addEventListener('reset', function(){ setTimeout(function(){ init(null); }, 0); }); }
			init(JSON.parse(root.dataset.current));
		})(document.currentScript.previousElementSibling);
		</script>
		<?php
	}

	public static function render_script() {
		$rest_url = esc_url_raw( rest_url( 'todaydeal/v1' ) );
		$nonce    = wp_create_nonce( 'wp_rest' );
		?>
		<script>
		(function(){
			var form = document.getElementById('td-listing-form');
			if (!form) return;
			var REST_URL = <?php echo wp_json_encode( $rest_url ); ?>;
			var NONCE = <?php echo wp_json_encode( $nonce ); ?>;
			var HOME_URL = <?php echo wp_json_encode( home_url( '/' ) ); ?>;
			// 수정 모드면 고칠 거래글의 현재 값(없으면 null = 새 글 등록).
			var EDIT = JSON.parse(form.dataset.edit || 'null');

			function applyTypeVisibility(){
				var type = form.querySelector('input[name=listing_type]:checked').value;
				form.querySelectorAll('.td-only-sell').forEach(function(el){ el.classList.toggle('td-hidden', type !== 'sell'); });
				form.querySelectorAll('.td-only-buy').forEach(function(el){ el.classList.toggle('td-hidden', type !== 'buy'); });
			}
			form.querySelectorAll('input[name=listing_type]').forEach(function(r){ r.addEventListener('change', applyTypeVisibility); });
			applyTypeVisibility();

			// ── 멀티 상품 등록: 단일/멀티 토글, 상품 세트 추가·삭제·순서 변경 ──
			var itemsWrap = document.getElementById('td-multi-items');
			var multiWraps = form.querySelectorAll('.td-multi-prod');
			var singleProd = form.querySelectorAll('.td-single-prod');
			var MAX_PRICE = 2000000000;

			function itemHTML(i){
				return '<div class="td-multi-item" data-index="' + i + '">'
					+ '<div class="td-multi-head">'
					+ '<span class="td-multi-order">' + (i + 1) + '</span>'
					+ '<strong class="td-multi-title">상품 ' + (i + 1) + '</strong>'
					+ '<div class="td-multi-ctl">'
					+ '<button type="button" class="td-move-up" aria-label="위로 이동 \u2191">↑</button>'
					+ '<button type="button" class="td-move-down" aria-label="아래로 이동 \u2193">↓</button>'
					+ '<button type="button" class="td-remove" aria-label="상품 삭제 \u00d7">×</button>'
					+ '</div></div>'
					+ '<div class="td-row"><label>상품명 <span class="req">*</span> \u00b7 T\u00ean s\u1ea3n ph\u1ea9m</label><input type="text" name="item_name" /></div>'
					+ '<div class="td-row"><label>스펙 \u00b7 Th\u00f4ng s\u1ed1</label><input type="text" name="item_spec" /></div>'
					+ '<div class="td-row"><label>상품구성 \u00b7 Th\u00e0nh ph\u1ea7n</label><input type="text" name="item_composition" /></div>'
					+ '<div class="td-row"><label>상태 \u00b7 T\u00ecnh tr\u1ea1ng</label><input type="text" name="item_condition" /></div>'
					+ '<div class="td-row"><label>희망가격 (VND) <span class="req">*</span></label><input type="text" inputmode="numeric" class="td-price-input" maxlength="13" name="item_price" placeholder="0" aria-label="희망가격 VND" /></div>'
					+ '<div class="td-row"><label>상품사진 (1~5\uc7a5) <span class="req">*</span> · \u1ea2nh s\u1ea3n ph\u1ea9m</label><input type="file" class="td-item-media" accept="image/jpeg,image/png,image/webp" multiple /><span class="td-item-media-badge"></span></div>'
					+ '</div>';
			}

			function formatPrice(el){
				var digits = el.value.replace(/[^\d]/g, '');
				if (digits === '') { el.value = ''; return; }
				el.value = Math.min(parseInt(digits, 10), MAX_PRICE).toLocaleString('en-US');
			}

			function renumber(){
				Array.prototype.forEach.call(itemsWrap.children, function(el, i){
					el.querySelector('.td-multi-order').textContent = i + 1;
					el.querySelector('.td-multi-title').textContent = '상품 ' + (i + 1);
				});
			}

			function addItem(){
				itemsWrap.insertAdjacentHTML('beforeend', itemHTML(itemsWrap.children.length));
				var el = itemsWrap.lastElementChild;
				el.querySelector('.td-price-input').addEventListener('input', function(){ formatPrice(el.querySelector('.td-price-input')); });
				el.querySelector('.td-item-media').addEventListener('change', function(){
					el.querySelector('.td-item-media-badge').textContent = el.querySelector('.td-item-media').files.length
						? '선택한 사진 ' + el.querySelector('.td-item-media').files.length + '장' : '';
				});
				renumber();
			}

			itemsWrap.addEventListener('click', function(e){
				var btn = e.target.closest('button');
				if (!btn) return;
				var item = btn.closest('.td-multi-item');
				if (!item) return;
				if (btn.classList.contains('td-move-up') && item.previousElementSibling) {
					itemsWrap.insertBefore(item, item.previousElementSibling);
				} else if (btn.classList.contains('td-move-down') && item.nextElementSibling) {
					itemsWrap.insertBefore(item.nextElementSibling, item);
				} else if (btn.classList.contains('td-remove')) {
					item.remove();
					if (!itemsWrap.children.length) { addItem(); }
				}
				renumber();
			});
			form.querySelector('#td-multi-add').addEventListener('click', addItem);

			function applyMode(){
				var multi = form.querySelector('input[name=registration_mode]:checked').value === 'multi';
				singleProd.forEach(function(el){ el.classList.toggle('td-hidden', multi); });
				multiWraps.forEach(function(el){ el.classList.toggle('td-hidden', !multi || !!EDIT); });
				if (multi && !EDIT && !itemsWrap.children.length) { addItem(); }
			}
			form.querySelectorAll('input[name=registration_mode]').forEach(function(r){ r.addEventListener('change', applyMode); });
			applyMode();

			// 만료 일시 프리셋(1/2/4주). 기본값은 1주. 시각은 선택한 도시의 표준시 기준.
			var placePicker = form.querySelector('.td-place-picker');
			function setExpiresWeeks(weeks){
				form.querySelector('input[name=expires_at]').value = tdZoned.local(Date.now() + weeks * 7 * 86400000, placePicker.tdTimezone());
			}
			form.querySelectorAll('.td-expires-presets button').forEach(function(btn){
				btn.addEventListener('click', function(){ setExpiresWeeks(Number(btn.dataset.weeks)); });
			});
			setExpiresWeeks(1);

			form.querySelectorAll('.td-category-checkbox').forEach(function(cb){
				cb.addEventListener('change', function(){
					var group = form.querySelector('.td-cat-fields[data-term-id="' + cb.value + '"]');
					if (group) { group.classList.toggle('td-hidden', !cb.checked); }
				});
			});

			var MAX_PRICE = 2000000000;
			function formatPriceInput(el){
				var digits = el.value.replace(/[^\d]/g, '');
				if (digits === '') { el.value = ''; return; }
				var num = Math.min(parseInt(digits, 10), MAX_PRICE);
				el.value = num.toLocaleString('en-US');
			}
			form.querySelectorAll('.td-price-input').forEach(function(el){
				el.addEventListener('input', function(){ formatPriceInput(el); });
			});

			function showMsg(text, isError){
				var msg = document.getElementById('td-form-msg');
				msg.textContent = text;
				msg.className = text ? 'td-msg ' + (isError ? 'error' : 'success') : 'td-msg td-hidden';
			}

			// ── 사진 미리보기: 고른 사진을 타일로 보여 주고, 더 고르면 이어 붙이고, ×로 뺀다. 파일은 input.files에 그대로 둔다. ──
			var mediaInput = document.getElementById('td-media-input');
			var photosEl = document.getElementById('td-photos');
			var addPh = photosEl.querySelector('.td-addph');
			var picked = [];
			function listingType(){ return form.querySelector('input[name=listing_type]:checked').value; }
			function isMultiMode(){ return form.querySelector('input[name=registration_mode]:checked').value === 'multi'; }
			function maxPhotos(){ return listingType() === 'buy' ? 3 : 5; }
			function syncPhotos(){
				if (window.DataTransfer) {
					// picked 에는 새로 고른 File 과, 수정 모드에서 이미 올라가 있는 사진({id, url})이 순서대로 섞여 있다.
					try { var dt = new DataTransfer(); picked.forEach(function(f){ if (!f.id) { dt.items.add(f); } }); mediaInput.files = dt.files; } catch (e) {}
				}
				photosEl.querySelectorAll('.td-ph').forEach(function(n){ URL.revokeObjectURL(n.querySelector('img').src); n.remove(); });
				picked.forEach(function(f, i){
					var t = document.createElement('div'); t.className = 'td-ph';
					var im = document.createElement('img'); im.alt = '사진 ' + (i + 1); im.src = f.url || URL.createObjectURL(f); t.appendChild(im);
					if (i === 0) { var m = document.createElement('span'); m.className = 'td-ph-main'; m.textContent = '대표'; t.appendChild(m); }
					var x = document.createElement('button'); x.type = 'button'; x.className = 'td-ph-x'; x.setAttribute('aria-label', '사진 ' + (i + 1) + ' 빼기');
					x.addEventListener('click', function(){ picked.splice(i, 1); syncPhotos(); (photosEl.querySelector('.td-ph-x') || mediaInput).focus(); });
					t.appendChild(x);
					photosEl.insertBefore(t, addPh);
				});
				document.getElementById('td-photo-count').textContent = picked.length + '/' + maxPhotos();
				addPh.classList.toggle('is-full', picked.length >= maxPhotos());
			}
			mediaInput.addEventListener('change', function(){
				var over = false;
				Array.prototype.forEach.call(mediaInput.files, function(f){
					if (picked.indexOf(f) !== -1) { return; }
					if (picked.length >= maxPhotos()) { over = true; return; }
					picked.push(f);
				});
				syncPhotos();
				showMsg(over ? '사진은 ' + maxPhotos() + '장까지 올릴 수 있어요.' : '', true);
			});
			form.querySelectorAll('input[name=listing_type]').forEach(function(r){
				r.addEventListener('change', function(){ picked = picked.slice(0, maxPhotos()); syncPhotos(); });
			});

			// ── 3단계 이동: 다음을 누를 때 그 단계만 확인한다. 필드는 모두 한 폼에 남아 있어 등록 요청은 전과 같다. ──
			var step = 1;
			var panes = form.querySelectorAll('.td-pane');
			var stepEls = form.querySelectorAll('.td-step');
			var prevBtn = document.getElementById('td-step-prev');
			var nextBtn = document.getElementById('td-step-next');
			var submitBtn = document.getElementById('td-step-submit');

			function fail(el, text){
				showMsg(text, true);
				if (el) { el.classList.add('is-error'); el.setAttribute('aria-invalid', 'true'); el.focus(); }
				return false;
			}
			form.addEventListener('input', function(e){
				if (e.target.classList && e.target.classList.contains('is-error')) { e.target.classList.remove('is-error'); e.target.removeAttribute('aria-invalid'); }
			});

			function validateStep(n){
				showMsg('', false);
				if (n === 1) {
					if (EDIT && isMultiMode()) { return true; }
					if (isMultiMode()) {
						var its = itemsWrap.querySelectorAll('.td-multi-item');
						for (var i = 0; i < its.length; i++) {
							var nm = its[i].querySelector('[name=item_name]'), pr = its[i].querySelector('[name=item_price]'), ph = its[i].querySelector('.td-item-media');
							if (!nm.value.trim()) { return fail(nm, '상품 ' + (i + 1) + '의 상품명을 입력해주세요.'); }
							if (!pr.value.trim()) { return fail(pr, '상품 ' + (i + 1) + '의 희망가격을 입력해주세요.'); }
							if (!ph.files.length) { return fail(ph, '상품 ' + (i + 1) + '의 상품사진을 1장 이상 선택해주세요.'); }
						}
					} else if (listingType() === 'sell' && !picked.length) {
						return fail(mediaInput, '사진을 1장 이상 올려 주세요.');
					}
				} else if (n === 2) {
					var title = document.getElementById('td-f-title');
					if (!title.value.trim()) { return fail(title, '제목을 입력해 주세요.'); }
				} else if (n === 3) {
					var price = document.getElementById('td-f-price');
					if (!isMultiMode() && !price.value.trim()) { return fail(price, '가격을 입력해 주세요.'); }
					var exp = document.getElementById('td-f-expires');
					if (listingType() === 'buy' && !exp.value) { return fail(exp, '만료 일시를 정해 주세요.'); }
					var lat = form.querySelector('[name=latitude]'), lng = form.querySelector('[name=longitude]');
					if (!lat.value.trim()) { return fail(lat, '거래 장소의 위도를 입력해 주세요.'); }
					if (!lng.value.trim()) { return fail(lng, '거래 장소의 경도를 입력해 주세요.'); }
				}
				return true;
			}

			function goStep(n, focus){
				step = n;
				panes.forEach(function(p){ p.hidden = Number(p.dataset.step) !== n; });
				stepEls.forEach(function(s){
					var i = Number(s.dataset.step);
					s.classList.toggle('is-on', i === n);
					s.classList.toggle('is-done', i < n);
					if (i === n) { s.setAttribute('aria-current', 'step'); } else { s.removeAttribute('aria-current'); }
				});
				prevBtn.hidden = n === 1;
				nextBtn.hidden = n === panes.length;
				submitBtn.hidden = n !== panes.length;
				if (focus) {
					var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
					window.scrollTo({ top: 0, behavior: reduce ? 'auto' : 'smooth' });
					document.getElementById('td-pane-' + n).focus({ preventScroll: true });
				}
			}
			nextBtn.addEventListener('click', function(){ if (validateStep(step)) { goStep(step + 1, true); } });
			prevBtn.addEventListener('click', function(){ showMsg('', false); goStep(step - 1, true); });
			// 입력 칸에서 Enter를 눌러도 마지막 단계 전에는 등록되지 않고 다음 단계로 간다.
			form.addEventListener('keydown', function(e){
				if (e.key === 'Enter' && e.target.tagName === 'INPUT' && step < panes.length) { e.preventDefault(); nextBtn.click(); }
			});

			var doneEl = document.getElementById('td-done');
			function showDone(data){
				var title = form.querySelector('[name=title]').value;
				document.getElementById('td-done-sub').textContent = title;
				document.getElementById('td-done-view').href = EDIT ? EDIT.view_url : HOME_URL + '?p=' + data.listing_id;
				form.hidden = true; doneEl.hidden = false;
				window.scrollTo(0, 0);
				document.getElementById('td-done-title').focus({ preventScroll: true });
			}
			document.getElementById('td-done-again').addEventListener('click', function(){
				doneEl.hidden = true; form.hidden = false;
				goStep(1, true);
			});

			async function uploadMedia(files){
				var ids = [];
				for (var i = 0; i < files.length; i++) {
					var fd = new FormData();
					fd.append('file', files[i]);
					var res = await fetch(REST_URL + '/media', {
						method: 'POST',
						credentials: 'same-origin',
						headers: { 'X-WP-Nonce': NONCE },
						body: fd
					});
					var json = await res.json();
					if (!res.ok) { throw new Error(json.error ? json.error.message : '이미지 업로드 실패'); }
					ids.push(json.data.media_id);
				}
				return ids;
			}

			form.addEventListener('submit', async function(e){
				e.preventDefault();
				if (step < panes.length) { nextBtn.click(); return; }
				for (var s = 1; s <= panes.length; s++) {
					if (!validateStep(s)) { if (s !== step) { var m = document.getElementById('td-form-msg').textContent; goStep(s, false); showMsg(m, true); } return; }
				}
				if (submitBtn.disabled) { return; }
				submitBtn.disabled = true;
				showMsg(EDIT ? '저장 중...' : '등록 중...', false);
				try {
					var fd = new FormData(form);
					var type = fd.get('listing_type');
					var stripC = function(v){ return v ? v.replace(/,/g, '') : v; };
					var isMulti = form.querySelector('input[name=registration_mode]:checked').value === 'multi';
					var mediaIds = [], items = null;
					if (isMulti && !EDIT) {
						var itemEls = document.getElementById('td-multi-items').querySelectorAll('.td-multi-item');
						if (!itemEls.length) { throw new Error('멀티 상품을 1개 이상 입력해주세요.'); }
						items = [];
						for (var i = 0; i < itemEls.length; i++) {
							var it = itemEls[i];
							var iname = it.querySelector('[name=item_name]').value.trim();
							if (!iname) { throw new Error('상품 ' + (i + 1) + '의 상품명을 입력해주세요.'); }
							var iprice = stripC(it.querySelector('[name=item_price]').value);
							if (!iprice) { throw new Error('상품 ' + (i + 1) + '의 희망가격을 입력해주세요.'); }
							var imedia = await uploadMedia(it.querySelector('.td-item-media').files);
							if (!imedia.length) { throw new Error('상품 ' + (i + 1) + '의 상품사진을 1장 이상 선택해주세요.'); }
							items.push({
								name: iname,
								spec: it.querySelector('[name=item_spec]').value,
								composition: it.querySelector('[name=item_composition]').value,
								condition: it.querySelector('[name=item_condition]').value,
								price: iprice,
								currency: 'VND',
								media_ids: imedia
							});
						}
					} else {
						// 이미 올라간 사진은 ID 그대로, 새 사진만 올린다. 순서는 화면에 보이는 그대로.
						// (본문 필터가 스크립트를 망가뜨리지 않도록 여기서는 부등호 대신 !== 로 돈다.)
						for (var pi = 0; !isMulti && pi !== picked.length; pi++) {
							mediaIds.push(picked[pi].id ? picked[pi].id : (await uploadMedia([picked[pi]]))[0]);
						}
					}

					var extraFields = {};
					form.querySelectorAll('[name^="extra_fields["]').forEach(function(el){
						var key = el.name.match(/extra_fields\[(.+)\]/)[1];
						if (el.type === 'checkbox') { extraFields[key] = el.checked; }
						else if (el.value !== '') { extraFields[key] = el.value; }
					});

					var stripCommas = function(v){ return v ? v.replace(/,/g, '') : v; };

					var payload = {
						listing_type: type,
						title: fd.get('title'),
						description: fd.get('description'),
						price_min: isMulti ? undefined : (stripCommas(fd.get('price_min')) || undefined),
						currency: isMulti ? 'VND' : (fd.get('currency') || undefined),
						product_name: isMulti ? undefined : (fd.get('product_name') || undefined),
						condition: type === 'sell' && !isMulti ? (fd.get('condition') || undefined) : undefined,
						condition_preference: type === 'buy' ? (fd.get('condition_preference') || undefined) : undefined,
						quantity: type === 'buy' ? Number(fd.get('quantity') || 1) : undefined,
						expires_at: type === 'buy' ? (fd.get('expires_at') ? tdZoned.toIso(fd.get('expires_at'), placePicker.tdTimezone()) : undefined) : undefined,
						category_ids: fd.getAll('category_ids[]').map(Number),
						media_ids: isMulti ? undefined : mediaIds,
						multi_items: items,
						extra_fields: extraFields,
						location: {
							country: fd.get('country'),
							city: fd.get('city'),
							place_name: fd.get('place_name') || undefined,
							map_url: fd.get('map_url') || undefined,
							latitude: Number(fd.get('latitude')),
							longitude: Number(fd.get('longitude')),
							search_radius_km: type === 'buy' && fd.get('search_radius_km') ? Number(fd.get('search_radius_km')) : undefined
						}
					};
					if (type === 'buy' && fd.get('price_max')) { payload.price_max = stripCommas(fd.get('price_max')); }

					if (EDIT) {
						// 부분 수정(PATCH)은 빠진 값을 그대로 두므로, 비운 칸은 빈 문자열로 보내야 지워진다.
						if (!isMulti) {
							payload.product_name = fd.get('product_name') || '';
							if (type === 'sell') { payload.condition = fd.get('condition') || ''; }
						}
						if (type === 'buy') { payload.condition_preference = fd.get('condition_preference') || ''; }
						payload.location.place_name = fd.get('place_name') || '';
						payload.location.map_url = fd.get('map_url') || '';
						delete payload.multi_items;
						if (isMulti) { delete payload.currency; }
					}

					var res = await fetch(REST_URL + '/listings' + (EDIT ? '/' + EDIT.listing_id : ''), {
						method: EDIT ? 'PATCH' : 'POST',
						credentials: 'same-origin',
						headers: { 'X-WP-Nonce': NONCE, 'Content-Type': 'application/json' },
						body: JSON.stringify(payload)
					});
					var json = await res.json();
					if (!res.ok) { throw new Error((json.error ? json.error.message : '등록 실패') + (json.error && json.error.details && json.error.details.field ? ' (' + json.error.details.field + ')' : '')); }

					showMsg('', false);
					showDone(json.data);
					if (EDIT) {
						// 올린 사진은 이제 저장된 사진이다(계속 수정할 때 다시 올리지 않게).
						if (!isMulti) { picked = picked.map(function(f, i){ return f.id ? f : { id: mediaIds[i], url: URL.createObjectURL(f) }; }); syncPhotos(); }
					} else {
						form.reset();
						picked = []; syncPhotos();
						setExpiresWeeks(1);
						itemsWrap.innerHTML = '';
						applyMode();
						applyTypeVisibility();
					}
				} catch (err) {
					showMsg(err.message, true);
				} finally {
					submitBtn.disabled = false;
				}
			});

			// ── 수정 모드: 현재 값을 채우고, 유형·등록 방식은 잠그고, 상태 버튼을 잇는다. ──
			if (EDIT) {
				var setVal = function(name, v){
					var el = form.querySelector('[name="' + name + '"]');
					if (el && v !== null && v !== undefined) { el.value = v; }
					return el;
				};
				form.querySelector('input[name=listing_type][value="' + EDIT.listing_type + '"]').checked = true;
				form.querySelector('input[name=registration_mode][value="' + (EDIT.is_multi ? 'multi' : 'single') + '"]').checked = true;
				form.querySelectorAll('.td-edit-lock').forEach(function(el){ el.classList.add('td-hidden'); });
				document.getElementById('td-edit-multi-note').hidden = !EDIT.is_multi;
				applyTypeVisibility();
				applyMode();

				setVal('title', EDIT.title);
				setVal('description', EDIT.description);
				setVal('product_name', EDIT.product_name);
				setVal('condition', EDIT.condition);
				setVal('condition_preference', EDIT.condition_preference);
				setVal('quantity', EDIT.quantity || 1);
				setVal('currency', EDIT.currency);
				setVal('search_radius_km', EDIT.search_radius_km);
				formatPriceInput(setVal('price_min', EDIT.price_min));
				if (EDIT.listing_type === 'buy') { formatPriceInput(setVal('price_max', EDIT.price_max)); }
				if (EDIT.expires_at) {
					var expMs = Date.parse(String(EDIT.expires_at).replace(' ', 'T') + 'Z');
					if (!isNaN(expMs)) { setVal('expires_at', tdZoned.local(expMs, placePicker.tdTimezone())); }
				}
				(EDIT.category_ids || []).forEach(function(id){
					var cb = form.querySelector('.td-category-checkbox[value="' + id + '"]');
					if (cb) { cb.checked = true; cb.dispatchEvent(new Event('change')); }
				});
				var extra = EDIT.extra_fields && typeof EDIT.extra_fields === 'object' ? EDIT.extra_fields : {};
				Object.keys(extra).forEach(function(key){
					var el = form.querySelector('[name="extra_fields[' + key + ']"]');
					if (!el) { return; }
					if (el.type === 'checkbox') { el.checked = !!extra[key]; } else { el.value = extra[key]; }
				});
				picked = (EDIT.media || []).slice(0, maxPhotos());
				syncPhotos();

				document.querySelectorAll('#td-edit-status .td-sbtn').forEach(function(btn){
					btn.addEventListener('click', async function(){
						var st = btn.dataset.status, del = st === 'deleted';
						if (btn.dataset.confirm && !window.confirm(btn.dataset.confirm)) { return; }
						btn.disabled = true;
						try {
							var res = await fetch(REST_URL + '/listings/' + EDIT.listing_id + (del ? '' : '/status'), {
								method: del ? 'DELETE' : 'PATCH',
								credentials: 'same-origin',
								headers: { 'X-WP-Nonce': NONCE, 'Content-Type': 'application/json' },
								body: del ? undefined : JSON.stringify({ status: st })
							});
							var json = await res.json();
							if (!res.ok) { throw new Error(json.error ? json.error.message : '상태를 바꾸지 못했어요. 잠시 뒤 다시 해 주세요.'); }
							if (del) { window.location.href = EDIT.after_delete_url; } else { window.location.reload(); }
						} catch (err) {
							showMsg(err.message, true);
							btn.disabled = false;
						}
					});
				});
			}
		})();
		</script>
		<?php
	}
}
