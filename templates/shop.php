<?php
/**
 * 개인샵 페이지 — /tdshop/{아이디 슬러그}/
 *
 * 샵 주인 프로필, 개인 평점, 소개글, 거래중인 상품, 거래 완료된 상품을
 * 한 화면에 보여준다. 데이터는 TD_Shop 이 회원으로 바로 읽어 온다.
 * 거래글 카드는 목록·상세와 같은 TD_Frontend_Views::render_card() 를 써서
 * 다른 화면과 생김새가 같다.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$td_shop = TD_Shop::current_shop();
$td_key  = (string) get_query_var( TD_Shop::QUERY_VAR );
// 아이디 없는 /tdshop/ 는 딜러(개인샵) 목록이다.
$td_is_directory = ! $td_shop && '' === $td_key;

// 없는 아이디는 404로 알린다(출력 전에 보내야 상태 코드가 적용된다).
if ( ! $td_shop && ! $td_is_directory ) {
	status_header( 404 );
	nocache_headers();
}

TD_Frontend_Views::header();

$td_archive = get_post_type_archive_link( TD_Post_Type::POST_TYPE );
?>
<div class="td-page">
	<div class="td-wrap">
		<nav class="td-crumbs" aria-label="breadcrumb">
			<a href="<?php echo esc_url( home_url( '/' ) ); ?>">TodayDeal</a>
			<span class="sep" aria-hidden="true">›</span>
			<a href="<?php echo esc_url( $td_archive ); ?>"><?php echo TD_Frontend_Views::label( '거래글', 'Tin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a>
			<span class="sep" aria-hidden="true">›</span>
			<span><?php echo TD_Frontend_Views::label( '개인샵', 'Shop' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
		</nav>

		<?php if ( $td_is_directory ) : ?>
			<?php
			$td_filters      = TD_Shop::list_filters();
			$td_dealer_page  = TD_Shop::current_page();
			$td_dealer_total = TD_Shop::dealer_count( $td_filters );
			$td_dealers      = TD_Shop::dealers( $td_dealer_page, TD_Shop::DEALER_LIMIT, $td_filters );
			$td_dealer_pages = max( 1, (int) ceil( $td_dealer_total / TD_Shop::DEALER_LIMIT ) );
			$td_has_filter   = '' !== $td_filters['q'] || '' !== $td_filters['region'] || '' !== $td_filters['trust'] || '' !== $td_filters['sort'];
			?>
			<div class="td-box">
				<form class="td-search td-shop-search" method="get" action="<?php echo esc_url( TD_Shop::url_base() ); ?>" role="search">
					<label class="td-sr-only" for="td-shop-q"><?php echo TD_Frontend_Views::label( '검색어', 'Từ khóa' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></label>
					<input type="search" id="td-shop-q" name="q" value="<?php echo esc_attr( $td_filters['q'] ); ?>" placeholder="닉네임·아이디·상품명·거래장소 · Tên, ID, sản phẩm, địa điểm" />

					<label class="td-sr-only" for="td-shop-region"><?php echo TD_Frontend_Views::label( '거래 지역', 'Khu vực giao dịch' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></label>
					<select name="region" id="td-shop-region">
						<option value=""><?php echo TD_Frontend_Views::label( '전체 지역', 'Toàn quốc' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></option>
						<?php foreach ( TD_Listings::PLACE_PRESETS as $td_region_key => $td_region ) : ?>
							<option value="<?php echo esc_attr( $td_region_key ); ?>" <?php selected( $td_filters['region'], $td_region_key ); ?>><?php echo esc_html( $td_region['label'] ); ?></option>
						<?php endforeach; ?>
					</select>

					<label class="td-sr-only" for="td-shop-trust"><?php echo TD_Frontend_Views::label( '신뢰도', 'Độ tin cậy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></label>
					<select name="trust" id="td-shop-trust">
						<option value=""><?php echo TD_Frontend_Views::label( '신뢰도 전체', 'Mọi mức tin cậy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></option>
						<?php foreach ( TD_Shop::TRUST_RANGES as $td_trust_key => $td_trust ) : ?>
							<option value="<?php echo esc_attr( $td_trust_key ); ?>" <?php selected( $td_filters['trust'], $td_trust_key ); ?>>★ <?php echo esc_html( $td_trust['labels'][0] . ' · ' . $td_trust['labels'][1] ); ?></option>
						<?php endforeach; ?>
					</select>

					<label class="td-sr-only" for="td-shop-sort"><?php echo TD_Frontend_Views::label( '정렬', 'Sắp xếp' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></label>
					<select name="sort" id="td-shop-sort">
						<option value="" <?php selected( $td_filters['sort'], '' ); ?>><?php echo TD_Frontend_Views::label( '최신등록순', 'Đăng mới nhất' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></option>
						<option value="deal" <?php selected( $td_filters['sort'], 'deal' ); ?>><?php echo TD_Frontend_Views::label( '최신거래순', 'Giao dịch mới nhất' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></option>
						<option value="fav" <?php selected( $td_filters['sort'], 'fav' ); ?>><?php echo TD_Frontend_Views::label( '즐겨찾기 많은순', 'Yêu thích nhiều nhất' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></option>
					</select>

					<?php // 선택만으로 페이지가 바뀌지 않도록(WCAG 3.2.2) 자동 제출 대신 적용 버튼을 둔다. ?>
					<button type="submit" class="td-btn"><?php echo TD_Frontend_Views::label( '적용', 'Áp dụng' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></button>
					<?php if ( $td_has_filter ) : ?>
						<a class="td-btn is-ghost" href="<?php echo esc_url( TD_Shop::list_url() ); ?>"><?php echo TD_Frontend_Views::label( '초기화', 'Xóa lọc' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a>
					<?php endif; ?>
				</form>
			</div>

			<header class="td-shop-list-head">
				<div class="td-shop-list-intro">
					<h1 class="td-shop-list-title"><?php echo TD_Frontend_Views::label( '딜러', 'Người bán' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <span class="td-count-badge"><?php echo (int) $td_dealer_total; ?></span></h1>
					<p class="td-shop-list-desc"><?php echo TD_Frontend_Views::label( '거래글을 올린 회원의 개인샵입니다. 이름을 누르면 샵으로, 상품을 누르면 거래글로 이동합니다.', 'Shop của thành viên có tin giao dịch. Chạm tên để mở shop, chạm sản phẩm để mở tin đăng.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
				</div>
				<?php if ( is_user_logged_in() ) : ?>
					<a class="td-btn is-ghost" href="<?php echo esc_url( TD_Shop::url( get_current_user_id() ) ); ?>"><span aria-hidden="true">👤</span> <?php echo TD_Frontend_Views::label( '내 샵', 'Shop của tôi' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a>
				<?php endif; ?>
			</header>

			<?php if ( $td_dealers ) : ?>
				<div class="td-dealer-grid">
					<?php foreach ( $td_dealers as $td_dealer ) : ?>
						<?php
						$td_du            = $td_dealer['user'];
						$td_du_place      = array_filter( array( $td_dealer['city'], $td_dealer['country'] ) );
						$td_du_intro      = $td_dealer['intro'];
						$td_du_intro_trim = mb_strlen( $td_du_intro ) > 90 ? mb_substr( $td_du_intro, 0, 90 ) . '…' : $td_du_intro;
						?>
						<article class="td-dealer-card">
							<a class="td-dealer-profile" href="<?php echo esc_url( TD_Shop::url( $td_du->ID ) ); ?>">
								<div class="td-dealer-top">
									<div class="td-avatar td-dealer-avatar notranslate" aria-hidden="true"><?php echo esc_html( mb_strtoupper( mb_substr( $td_du->display_name, 0, 1 ) ) ); ?></div>
									<div class="td-dealer-id">
										<strong class="td-dealer-name notranslate"><?php echo esc_html( $td_du->display_name ); ?></strong>
										<span class="td-dealer-handle notranslate">@<?php echo esc_html( TD_Shop::shop_key( $td_du ) ); ?><?php if ( $td_du_place ) : ?> · <span class="td-dealer-place"><span aria-hidden="true">📍</span><?php echo esc_html( implode( ', ', $td_du_place ) ); ?></span><?php endif; ?></span>
									</div>
								</div>

								<?php if ( $td_dealer['rating']['count'] ) : ?>
									<p class="td-dealer-rating">
										<?php echo TD_Shop::stars_html( $td_dealer['rating']['average'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
										<strong><?php echo esc_html( number_format_i18n( $td_dealer['rating']['average'], 1 ) ); ?></strong>
										<span class="td-shop-meta">(<?php echo (int) $td_dealer['rating']['count']; ?><?php echo TD_Frontend_Views::label( '개', ' đánh giá' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>)</span>
									</p>
								<?php else : ?>
									<p class="td-dealer-rating is-empty"><?php echo TD_Frontend_Views::label( '아직 평가가 없습니다.', 'Chưa có đánh giá.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
								<?php endif; ?>

								<?php if ( '' !== $td_du_intro ) : ?>
									<p class="td-dealer-intro"><?php echo esc_html( $td_du_intro_trim ); ?></p>
								<?php else : ?>
									<p class="td-dealer-intro is-empty"><?php echo TD_Frontend_Views::label( '아직 소개글이 없습니다.', 'Chưa có giới thiệu.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
								<?php endif; ?>
							</a>

							<?php if ( ! empty( $td_dealer['items'] ) ) : ?>
								<div class="td-dealer-items">
									<?php foreach ( $td_dealer['items'] as $td_item ) : ?>
										<div class="td-dealer-item-wrap">
										<a class="td-dealer-item" href="<?php echo esc_url( $td_item['url'] ); ?>">
											<span class="td-dealer-item-thumb" aria-hidden="true">
												<?php if ( $td_item['thumb'] ) : ?>
													<img src="<?php echo esc_url( $td_item['thumb'] ); ?>" alt="" loading="lazy" />
												<?php endif; ?>
											</span>
											<span class="td-dealer-item-body">
												<span class="td-dealer-item-title"><?php echo esc_html( $td_item['title'] ); ?></span>
												<span class="td-dealer-item-footer">
													<span class="td-dealer-item-price"><?php echo $td_item['price']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- price_html() escapes. ?></span>
													<span class="td-dealer-item-time"><span aria-hidden="true">·</span> <?php echo TD_Frontend_Views::label( $td_item['time'][0], $td_item['time'][1] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
												</span>
											</span>
											<?php if ( $td_item['completed'] ) : ?>
												<span class="td-dealer-item-state"><?php echo TD_Frontend_Views::label( '완료', 'Xong' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
											<?php endif; ?>
										</a>
										<?php echo TD_Favorites::button_html( TD_Favorites::LISTING, $td_item['id'], 'td-fav-row' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- button_html() escapes. ?>
										</div>
									<?php endforeach; ?>
								</div>
							<?php endif; ?>

							<div class="td-dealer-foot">
								<span class="td-counter-chip"><?php echo TD_Frontend_Views::label( '거래중', 'Đang GD' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <strong><?php echo (int) $td_dealer['active']; ?></strong></span>
								<span class="td-counter-chip"><?php echo TD_Frontend_Views::label( '완료', 'Xong' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <strong><?php echo (int) $td_dealer['completed']; ?></strong></span>
								<?php echo TD_Favorites::button_html( TD_Favorites::DEALER, $td_du->ID, 'td-fav-dealer' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- button_html() escapes. ?>
							</div>
						</article>
					<?php endforeach; ?>
				</div>

				<?php if ( $td_dealer_pages > 1 ) : ?>
					<nav class="td-pagination" aria-label="페이지 · Trang">
						<?php
						echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core markup.
							array(
								'base'      => add_query_arg( 'paged', '%#%', TD_Shop::list_url( $td_filters ) ),
								'format'    => '',
								'current'   => $td_dealer_page,
								'total'     => $td_dealer_pages,
								'type'      => 'plain',
								'prev_text' => '‹',
								'next_text' => '›',
							)
						);
						?>
					</nav>
				<?php endif; ?>
			<?php else : ?>
				<p class="td-empty"><?php echo $td_has_filter
					? TD_Frontend_Views::label( '조건에 맞는 딜러가 없습니다. 검색어나 필터를 바꿔 보세요.', 'Không có người bán phù hợp. Hãy thử từ khóa hoặc bộ lọc khác.' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					: TD_Frontend_Views::label( '아직 거래글을 올린 회원이 없습니다.', 'Chưa có thành viên nào đăng tin.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
				<?php if ( $td_has_filter ) : ?>
					<p class="td-empty-actions"><a class="td-btn" href="<?php echo esc_url( TD_Shop::list_url() ); ?>"><?php echo TD_Frontend_Views::label( '필터 초기화', 'Xóa bộ lọc' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a></p>
				<?php endif; ?>
			<?php endif; ?>
		<?php elseif ( ! $td_shop ) : ?>
			<div class="td-empty td-shop-missing">
				<h1 class="td-shop-missing-title"><?php echo TD_Frontend_Views::label( '샵을 찾을 수 없습니다.', 'Không tìm thấy shop.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></h1>
				<p class="td-note"><?php echo TD_Frontend_Views::label( '주소의 아이디를 확인해 주세요.', 'Vui lòng kiểm tra mã thành viên trong địa chỉ.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
				<div class="td-empty-actions">
					<a class="td-btn" href="<?php echo esc_url( TD_Shop::url_base() ); ?>"><?php echo TD_Frontend_Views::label( '딜러 목록 보기', 'Xem danh sách người bán' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a>
					<a class="td-btn is-ghost" href="<?php echo esc_url( $td_archive ); ?>"><?php echo TD_Frontend_Views::label( '거래글 둘러보기', 'Xem tin giao dịch' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a>
				</div>
			</div>
		<?php else : ?>
			<?php
			$td_uid      = (int) $td_shop->ID;
			$td_profile  = TD_Users::public_profile( $td_uid );
			$td_profile  = is_wp_error( $td_profile ) ? array() : $td_profile;
			$td_rating   = TD_Shop::rating_summary( $td_uid );
			$td_stats    = TD_Shop::stats( $td_uid );
			$td_intro    = TD_Shop::intro( $td_uid );
			$td_active   = TD_Shop::listings( $td_uid, TD_Listings::ACTIVE_STATUSES, TD_Shop::ACTIVE_LIMIT );
			$td_done     = TD_Shop::listings( $td_uid, array( 'completed' ), TD_Shop::DONE_LIMIT );
			$td_reviews  = TD_Shop::reviews( $td_uid, TD_Shop::REVIEW_LIMIT );
			$td_viewer   = get_current_user_id();
			$td_is_owner = $td_viewer && ( $td_viewer === $td_uid || current_user_can( 'edit_users' ) );
			$td_initial  = mb_strtoupper( mb_substr( $td_shop->display_name, 0, 1 ) );
			$td_place    = array_filter( array( $td_profile['city'] ?? '', $td_profile['country_name'] ?? '' ) );
			$td_joined   = mysql2date( 'Y.m', $td_shop->user_registered );
			?>
			<header class="td-shop-head">
				<div class="td-avatar td-shop-avatar notranslate" aria-hidden="true"><?php echo esc_html( $td_initial ); ?></div>
				<div class="td-shop-body">
					<h1 class="td-shop-name notranslate"><?php echo esc_html( $td_shop->display_name ); ?></h1>
					<p class="td-shop-handle notranslate">@<?php echo esc_html( $td_shop->user_login ); ?> · ID <?php echo (int) $td_uid; ?></p>

					<ul class="td-shop-facts">
						<li>
							<?php if ( $td_rating['count'] ) : ?>
								<?php echo TD_Shop::stars_html( $td_rating['average'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<strong><?php echo esc_html( number_format_i18n( $td_rating['average'], 1 ) ); ?></strong>
								<span class="td-sr-only">평점 · Điểm</span>
								<span class="td-shop-meta">(<?php echo (int) $td_rating['count']; ?>개) · <?php echo (int) $td_rating['count']; ?> đánh giá</span>
							<?php else : ?>
								<span class="td-shop-meta"><?php echo TD_Frontend_Views::label( '아직 받은 평가가 없습니다.', 'Chưa có đánh giá.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
							<?php endif; ?>
						</li>
						<?php if ( $td_place ) : ?>
							<li><span class="ico" aria-hidden="true">📍</span><span class="notranslate"><?php echo esc_html( implode( ', ', $td_place ) ); ?></span></li>
						<?php endif; ?>
						<li><span class="ico" aria-hidden="true">🗓</span><span class="td-shop-meta"><?php echo TD_Frontend_Views::label( "{$td_joined} 가입", "Tham gia {$td_joined}" ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span></li>
					</ul>

					<div class="td-shop-counters">
						<span class="td-counter-chip"><?php echo TD_Frontend_Views::label( '거래중', 'Đang giao dịch' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <strong><?php echo (int) $td_stats['active']; ?></strong></span>
						<span class="td-counter-chip"><?php echo TD_Frontend_Views::label( '거래완료', 'Đã hoàn tất' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <strong><?php echo (int) $td_stats['completed']; ?></strong></span>
						<?php echo TD_Favorites::button_html( TD_Favorites::DEALER, $td_uid, 'td-fav-dealer' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- button_html() escapes. ?>
					</div>
					<?php if ( (int) $td_uid !== get_current_user_id() ) : ?>
						<p class="td-rp-row"><?php echo TD_Reports::report_button( TD_Reports::USER, $td_uid ) . TD_Reports::block_button( $td_uid ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both escape. ?></p>
					<?php endif; ?>

					<h2 class="td-shop-intro-title"><?php echo TD_Frontend_Views::label( '소개', 'Giới thiệu' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></h2>
					<?php if ( '' !== $td_intro ) : ?>
						<p class="td-shop-intro"><?php echo nl2br( esc_html( $td_intro ) ); ?></p>
					<?php elseif ( $td_is_owner ) : ?>
						<p class="td-shop-intro is-empty"><?php echo TD_Frontend_Views::label( '소개글을 적어 방문자에게 샵을 알려 주세요.', 'Hãy viết giới thiệu để khách biết về shop.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
					<?php else : ?>
						<p class="td-shop-intro is-empty"><?php echo TD_Frontend_Views::label( '아직 소개글이 없습니다.', 'Chưa có giới thiệu.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
					<?php endif; ?>

					<?php if ( $td_is_owner ) : ?>
						<details class="td-shop-edit">
							<summary><?php echo TD_Frontend_Views::label( '소개글 수정', 'Sửa giới thiệu' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></summary>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="td_shop_intro" />
								<input type="hidden" name="shop_user_id" value="<?php echo (int) $td_uid; ?>" />
								<?php wp_nonce_field( 'td_shop_intro_' . $td_uid ); ?>
								<label class="td-sr-only" for="td-shop-intro">소개글 · Giới thiệu</label>
								<textarea id="td-shop-intro" name="shop_intro" rows="4" maxlength="<?php echo (int) TD_Shop::INTRO_MAX; ?>" placeholder="거래하는 물건, 주로 만나는 장소, 연락 방식 등을 적어 주세요."><?php echo esc_textarea( $td_intro ); ?></textarea>
								<button type="submit" class="td-btn"><?php echo TD_Frontend_Views::label( '저장', 'Lưu' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></button>
							</form>
						</details>
						<?php if ( isset( $_GET['td_shop_saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice. ?>
							<p class="td-shop-saved" role="status"><?php echo TD_Frontend_Views::label( '소개글을 저장했습니다.', 'Đã lưu giới thiệu.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			</header>

			<section class="td-shop-section" aria-labelledby="td-shop-active">
				<h2 id="td-shop-active">
					<?php echo TD_Frontend_Views::label( '거래중인 상품', 'Sản phẩm đang giao dịch' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<span class="td-count-badge"><?php echo (int) $td_stats['active']; ?></span>
				</h2>
				<?php if ( $td_active ) : ?>
					<div class="td-cards td-cols-4">
						<?php foreach ( $td_active as $td_listing_id ) : ?>
							<?php TD_Frontend_Views::render_card( $td_listing_id, 'grid' ); ?>
						<?php endforeach; ?>
					</div>
					<?php if ( $td_stats['active'] > count( $td_active ) ) : ?>
						<p class="td-note"><?php echo sprintf( esc_html__( '최근 %d개만 표시합니다.', 'todaydeal' ), count( $td_active ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
					<?php endif; ?>
				<?php else : ?>
					<p class="td-empty is-inline"><?php echo TD_Frontend_Views::label( '거래중인 상품이 없습니다.', 'Không có sản phẩm đang giao dịch.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
				<?php endif; ?>
			</section>

			<section class="td-shop-section" aria-labelledby="td-shop-done">
				<h2 id="td-shop-done">
					<?php echo TD_Frontend_Views::label( '거래 완료된 상품', 'Sản phẩm đã hoàn tất' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<span class="td-count-badge"><?php echo (int) $td_stats['completed']; ?></span>
				</h2>
				<?php if ( $td_done ) : ?>
					<div class="td-cards td-cols-4">
						<?php foreach ( $td_done as $td_listing_id ) : ?>
							<?php TD_Frontend_Views::render_card( $td_listing_id, 'grid' ); ?>
						<?php endforeach; ?>
					</div>
				<?php else : ?>
					<p class="td-empty is-inline"><?php echo TD_Frontend_Views::label( '거래 완료된 상품이 없습니다.', 'Chưa có sản phẩm đã hoàn tất.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
				<?php endif; ?>
			</section>

			<section class="td-shop-section" aria-labelledby="td-shop-reviews">
				<h2 id="td-shop-reviews">
					<?php echo TD_Frontend_Views::label( '받은 평가', 'Đánh giá nhận được' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<span class="td-count-badge"><?php echo (int) $td_rating['count']; ?></span>
				</h2>
				<?php if ( $td_reviews ) : ?>
					<ul class="td-reviews">
						<?php foreach ( $td_reviews as $td_review ) : ?>
							<?php
							$td_rater       = get_userdata( (int) $td_review['rater_user_id'] );
							$td_rater_name  = $td_rater ? $td_rater->display_name : '탈퇴한 사용자';
							$td_review_item = get_post( (int) $td_review['listing_id'] );
							$td_comment     = trim( (string) $td_review['comment'] );
							?>
							<li class="td-review">
								<div class="td-review-head">
									<strong class="notranslate"><?php echo esc_html( $td_rater_name ); ?></strong>
									<span class="td-review-score"><?php echo TD_Shop::stars_html( (int) $td_review['rating'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php echo (int) $td_review['rating']; ?>/5</span>
									<?php if ( ! empty( $td_review['created_at'] ) ) : ?>
										<time datetime="<?php echo esc_attr( mysql2date( 'c', $td_review['created_at'], false ) ); ?>"><?php echo TD_Frontend_Views::time_ago( mysql2date( 'c', $td_review['created_at'], false ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></time>
									<?php endif; ?>
								</div>
								<?php if ( '' !== $td_comment ) : ?>
									<p class="td-review-comment"><?php echo nl2br( esc_html( $td_comment ) ); ?></p>
								<?php endif; ?>
								<?php if ( $td_review_item && 'publish' === $td_review_item->post_status ) : ?>
									<a class="td-review-item" href="<?php echo esc_url( get_permalink( $td_review_item ) ); ?>"><?php echo esc_html( get_the_title( $td_review_item ) ); ?></a>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
					<?php if ( $td_rating['count'] > count( $td_reviews ) ) : ?>
						<p class="td-note"><?php echo sprintf( esc_html__( '최근 %d개만 표시합니다.', 'todaydeal' ), count( $td_reviews ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
					<?php endif; ?>
				<?php else : ?>
					<p class="td-empty is-inline"><?php echo TD_Frontend_Views::label( '아직 받은 평가가 없습니다.', 'Chưa có đánh giá.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
				<?php endif; ?>
			</section>
		<?php endif; ?>
	</div>
</div>
<?php
TD_Frontend_Views::footer();
