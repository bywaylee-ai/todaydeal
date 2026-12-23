<?php
/**
 * Listing list body shared by the archive and [todaydeal_listings] pages:
 * search bar, category chips, type tabs + sort, list-style cards, pagination.
 *
 * Expects:
 *   $td_query WP_Query  listings to show (filters already applied)
 *   $td_base  string    URL the filter links/forms point at
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$filters     = TD_Frontend_Views::archive_filters();
$categories  = TD_Frontend_Views::top_categories();
$total       = (int) $td_query->found_posts;
$current_cat = $filters['category'] ? get_term( $filters['category'], TD_Taxonomy_Adapter::TAXONOMY ) : null;
$register    = TD_Frontend_Views::register_url();
$columns     = $filters['cols'] ?: TD_Frontend_Views::DEFAULT_COLUMNS;
// 공통 헤더([todaydeal_header])가 지역·검색·판매하기를 이미 보여 주면 본문에서는 생략한다.
$td_in_header = TD_Site_Chrome::header_rendered();
$td_place     = $filters['city'] ? TD_Listings::PLACE_PRESETS[ $filters['city'] ]['label'] : '';
?>
<div class="td-page td-list-page<?php echo $td_in_header ? ' has-td-header' : ''; ?>">
	<div class="td-wrap">
		<h1 class="td-sr-only">TodayDeal 거래글 목록 <span lang="vi">Danh sách tin đăng</span></h1>
		<?php if ( ! $td_in_header ) : ?>
		<nav class="td-crumbs" aria-label="현재 위치">
			<a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></a>
			<span class="sep" aria-hidden="true">›</span>
			<a href="<?php echo esc_url( $td_base ); ?>">TodayDeal</a>
			<?php if ( $filters['city'] ) : ?>
				<span class="sep" aria-hidden="true">›</span><span><?php echo esc_html( TD_Listings::PLACE_PRESETS[ $filters['city'] ]['label'] ); ?></span>
			<?php endif; ?>
			<?php if ( $current_cat && ! is_wp_error( $current_cat ) ) : ?>
				<span class="sep" aria-hidden="true">›</span><span><?php echo esc_html( $current_cat->name ); ?></span>
			<?php endif; ?>
		</nav>
		<?php endif; ?>

		<div class="td-box">
			<?php if ( ! $td_in_header ) : ?>
			<form class="td-search" method="get" action="<?php echo esc_url( $td_base ); ?>" role="search">
				<label class="td-sr-only" for="td-q">검색어 · Từ khóa</label>
				<input type="search" id="td-q" name="q" value="<?php echo esc_attr( $filters['q'] ); ?>" placeholder="찾는 물건을 검색하세요 · Tìm kiếm sản phẩm" />
				<label class="td-sr-only" for="td-city">지역 · Khu vực</label>
				<select name="city" id="td-city">
					<option value="">전체 지역 · Toàn quốc</option>
					<?php foreach ( TD_Listings::PLACE_PRESETS as $key => $preset ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['city'], $key ); ?>><?php echo esc_html( $preset['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php foreach ( array( 'category', 'type', 'sort', 'cols', 'safe' ) as $keep ) : ?>
					<?php if ( $filters[ $keep ] ) : ?><input type="hidden" name="<?php echo esc_attr( $keep ); ?>" value="<?php echo esc_attr( $filters[ $keep ] ); ?>" /><?php endif; ?>
				<?php endforeach; ?>
				<button type="submit" class="td-btn">검색 <span class="td-vi" lang="vi" style="color:inherit">Tìm</span></button>
				<?php echo TD_Keyword_Alerts::bell_html( 'td-btn is-ghost td-bell-search' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php if ( $register ) : ?>
					<a class="td-btn is-ghost" href="<?php echo esc_url( $register ); ?>">+ 판매 등록 <span class="td-vi" lang="vi">Đăng tin</span></a>
				<?php endif; ?>
			</form>
			<?php endif; ?>

			<?php if ( $categories ) : ?>
				<?php // 동그란 선 아이콘 + 이름. 고른 카테고리는 검정 채움. ?>
				<div class="td-chips td-cats" role="navigation" aria-label="카테고리 · Danh mục">
					<a class="td-cat <?php echo $filters['category'] ? '' : 'is-active'; ?>" <?php echo $filters['category'] ? '' : 'aria-current="true"'; ?> href="<?php echo esc_url( TD_Frontend_Views::archive_url( array_merge( $filters, array( 'category' => 0 ) ), $td_base ) ); ?>"><i aria-hidden="true"><?php echo TD_Site_Chrome::icon( 'tag', 24 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?></i><span><?php echo TD_Frontend_Views::label( '전체', 'Tất cả' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- label() escapes. ?></span></a>
					<?php foreach ( $categories as $cat ) : ?>
						<a class="td-cat <?php echo (int) $cat->term_id === $filters['category'] ? 'is-active' : ''; ?>" <?php echo (int) $cat->term_id === $filters['category'] ? 'aria-current="true"' : ''; ?> href="<?php echo esc_url( TD_Frontend_Views::archive_url( array_merge( $filters, array( 'category' => $cat->term_id ) ), $td_base ) ); ?>"><i aria-hidden="true"><?php echo TD_Site_Chrome::category_glyph( $cat ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?></i><span><?php echo esc_html( $cat->name ); ?></span></a>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>

		<div class="td-toolbar">
			<div class="td-tabs" role="navigation" aria-label="거래 유형 · Loại tin">
				<?php
				$tabs = array(
					''     => array( '전체', 'Tất cả' ),
					'sell' => array( '팔아요', 'Bán' ),
					'buy'  => array( '구해요', 'Cần mua' ),
				);
				foreach ( $tabs as $type => $text ) :
					?>
					<a class="<?php echo $filters['type'] === $type ? 'is-active' : ''; ?>" <?php echo $filters['type'] === $type ? 'aria-current="true"' : ''; ?> href="<?php echo esc_url( TD_Frontend_Views::archive_url( array_merge( $filters, array( 'type' => $type ) ), $td_base ) ); ?>"><?php echo esc_html( $text[0] . ' · ' . $text[1] ); ?></a>
				<?php endforeach; ?>
			</div>
			<?php // 안전거래(거점 거래)만 보기 스위치. 누르면 safe 값을 뒤집은 목록으로 이동한다. ?>
			<a class="td-switch<?php echo $filters['safe'] ? ' is-on' : ''; ?>" href="<?php echo esc_url( TD_Frontend_Views::archive_url( array_merge( $filters, array( 'safe' => $filters['safe'] ? 0 : 1 ) ), $td_base ) ); ?>" rel="nofollow">
				<span class="td-switch-track" aria-hidden="true"><span class="td-switch-thumb"></span></span>
				<?php echo TD_Frontend_Views::safe_icon( 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?>
				<span>안전거래만 <span class="td-vi" lang="vi">Giao dịch an toàn</span></span>
				<span class="td-sr-only"><?php echo $filters['safe'] ? '(켜짐 · Bật)' : '(꺼짐 · Tắt)'; ?></span>
			</a>
			<form class="td-sort" method="get" action="<?php echo esc_url( $td_base ); ?>">
				<span class="td-total"><?php echo TD_Frontend_Views::label( ( $td_place ? $td_place . ' ' : '' ) . "글 {$total}개", "{$total} tin" ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- label() escapes. ?></span>
				<span class="td-cols" role="group" aria-label="1행당 열 수 · Số cột">
					<span aria-hidden="true"><?php echo TD_Frontend_Views::label( '열', 'Cột' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
					<?php foreach ( TD_Frontend_Views::COLUMN_CHOICES as $n ) : ?>
						<a class="<?php echo $columns === $n ? 'is-active' : ''; ?>" <?php echo $columns === $n ? 'aria-current="true"' : ''; ?> aria-label="<?php echo esc_attr( "{$n}열" ); ?>" href="<?php echo esc_url( TD_Frontend_Views::archive_url( array_merge( $filters, array( 'cols' => TD_Frontend_Views::DEFAULT_COLUMNS === $n ? 0 : $n ) ), $td_base ) ); ?>"><?php echo (int) $n; ?></a>
					<?php endforeach; ?>
				</span>
				<?php foreach ( array( 'q', 'category', 'city', 'type', 'cols', 'safe' ) as $keep ) : ?>
					<?php if ( $filters[ $keep ] ) : ?><input type="hidden" name="<?php echo esc_attr( $keep ); ?>" value="<?php echo esc_attr( $filters[ $keep ] ); ?>" /><?php endif; ?>
				<?php endforeach; ?>
				<?php // 선택만으로 페이지가 바뀌지 않도록(WCAG 3.2.2) 자동 제출 대신 적용 버튼을 둔다. ?>
				<label class="td-sr-only" for="td-sort">정렬 · Sắp xếp</label>
				<select name="sort" id="td-sort">
					<option value="">최신순 · Mới nhất</option>
					<option value="price_asc" <?php selected( $filters['sort'], 'price_asc' ); ?>>가격 낮은순 · Giá thấp</option>
					<option value="price_desc" <?php selected( $filters['sort'], 'price_desc' ); ?>>가격 높은순 · Giá cao</option>
					<option value="fav" <?php selected( $filters['sort'], 'fav' ); ?>>즐겨찾기 많은순 · Yêu thích nhiều</option>
				</select>
				<button type="submit" class="td-btn">정렬 <span class="td-vi" lang="vi" style="color:inherit">Áp dụng</span></button>
			</form>
		</div>

		<?php if ( $td_query->have_posts() ) : ?>
			<?php TD_Favorites::prime( TD_Favorites::LISTING, wp_list_pluck( $td_query->posts, 'ID' ) ); ?>
			<div class="td-cards td-cols-<?php echo (int) $columns; ?>">
				<?php
				while ( $td_query->have_posts() ) :
					$td_query->the_post();
					TD_Frontend_Views::render_card( get_the_ID(), 'card' );
				endwhile;
				?>
			</div>

			<div class="td-pagination">
				<?php echo wp_kses_post( paginate_links( array( 'total' => $td_query->max_num_pages, 'current' => TD_Frontend_Views::current_page(), 'prev_text' => '‹', 'next_text' => '›' ) ) ?: '' ); ?>
			</div>
		<?php else : ?>
			<div class="td-empty">
				<?php echo TD_Frontend_Views::label( '조건에 맞는 거래글이 없습니다.', 'Không có tin đăng phù hợp.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<div class="td-empty-actions">
					<?php if ( is_user_logged_in() ) : ?>
						<button type="button" class="td-btn is-ghost td-alert-trigger" aria-haspopup="dialog" aria-controls="td-alert">
							<span aria-hidden="true">&#128276;</span> 원하는 제품 알림<span class="td-vi" lang="vi" style="color:inherit">Báo khi có hàng</span>
						</button>
					<?php else : ?>
						<a class="td-btn is-ghost" href="<?php echo esc_url( TD_Keyword_Alerts::login_url() ); ?>">
							<span aria-hidden="true">&#128276;</span> 원하는 제품 알림<span class="td-vi" lang="vi" style="color:inherit">Báo khi có hàng</span>
						</a>
						<p class="td-empty-hint">로그인하면 알림을 설정할 수 있습니다. · <span lang="vi">Đăng nhập để nhận thông báo.</span></p>
					<?php endif; ?>
				</div>
			</div>
		<?php endif; ?>
	</div>
	<?php TD_Keyword_Alerts::render_dialog( $filters['q'], $filters['city'] ); ?>
</div>
