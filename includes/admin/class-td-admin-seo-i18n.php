<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * TodayDeal → SEO 번역 화면 (v0.4.1): 번역 언어, 자동 SEO 템플릿, 번역 현황·일괄 번역.
 * 권한: manage_options (관리자).
 */
class TD_Admin_SEO_I18n {
	const SLUG = 'todaydeal-seo-i18n';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_td_seo_i18n_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_td_seo_i18n_bulk', array( __CLASS__, 'bulk' ) );
	}

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=' . TD_Post_Type::POST_TYPE, 'SEO 번역', 'SEO 번역', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	private static function back( $msg ) {
		wp_safe_redirect( add_query_arg( array( 'post_type' => TD_Post_Type::POST_TYPE, 'page' => self::SLUG, 'td_msg' => $msg ), admin_url( 'edit.php' ) ) );
		exit;
	}

	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '권한이 없습니다.', 403 );
		}
		check_admin_referer( 'td_seo_i18n_save' );
		$langs = isset( $_POST['langs'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['langs'] ) ) : array();
		$langs = array_values( array_intersect( array_keys( TD_SEO_I18n::LANGS ), array_merge( array( 'vi' ), $langs ) ) );
		update_option( TD_SEO_I18n::OPT, array(
			'langs'     => $langs,
			'auto'      => empty( $_POST['auto'] ) ? 0 : 1,
			'title_tpl' => sanitize_text_field( wp_unslash( $_POST['title_tpl'] ?? '' ) ),
			'desc_tpl'  => sanitize_textarea_field( wp_unslash( $_POST['desc_tpl'] ?? '' ) ),
		) );
		self::back( 'saved' );
	}

	public static function bulk() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '권한이 없습니다.', 403 );
		}
		check_admin_referer( 'td_seo_i18n_bulk' );
		TD_SEO_I18n::start_bulk();
		self::back( 'bulk' );
	}

	public static function render() {
		$s     = TD_SEO_I18n::settings();
		$ids   = get_posts( array( 'post_type' => TD_Post_Type::POST_TYPE, 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids' ) );
		$total = count( $ids );
		$msg   = isset( $_GET['td_msg'] ) ? sanitize_key( wp_unslash( $_GET['td_msg'] ) ) : '';
		echo '<div class="wrap"><h1>SEO 번역 (거래글 메타데이터·내용)</h1>';
		if ( 'saved' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>저장했습니다.</p></div>';
		} elseif ( 'bulk' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>일괄 번역을 시작했습니다. 10개씩 백그라운드에서 번역하며, 이 화면을 새로고침하면 진행 현황이 갱신됩니다.</p></div>';
		}
		if ( ! TD_SEO_I18n::ai_ready() ) {
			echo '<div class="notice notice-warning"><p>AI(Anthropic) 연결이 설정되지 않아 번역할 수 없습니다. 번역이 없으면 변수는 원문을 사용합니다.</p></div>';
		}

		echo '<h2>번역 현황</h2><table class="widefat striped" style="max-width:640px"><thead><tr><th>언어</th><th>변수 예</th><th>번역 완료</th><th>필요(없음·원문 변경)</th><th>번역 범위</th></tr></thead><tbody>';
		foreach ( TD_SEO_I18n::all_langs() as $suffix ) {
			$need = 0;
			foreach ( $ids as $id ) {
				$need += TD_SEO_I18n::needs( $id, $suffix ) ? 1 : 0;
			}
			echo '<tr><td>' . esc_html( TD_SEO_I18n::LANGS[ $suffix ][1] ) . '</td><td><code>%td_title_' . esc_html( $suffix ) . '%</code></td><td>' . (int) ( $total - $need ) . ' / ' . (int) $total . '</td><td>' . (int) $need . '</td><td>' . ( TD_SEO_I18n::from_content( $suffix ) ? '내용 전체 · <code>/' . esc_html( $suffix ) . '/</code> 주소' : 'SEO 메타만' ) . '</td></tr>';
		}
		echo '</tbody></table><p class="description">영어·베트남어·러시아어는 언어별 주소(<code>/en/</code> <code>/vi/</code> <code>/ru/</code>)에 거래글 내용 전체(제목·설명·상품 목록 등)를 번역해 보여주며, SEO 변수도 이 번역에서 만듭니다.</p>';
		$running = wp_next_scheduled( TD_SEO_I18n::CRON_BULK );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:12px 0 24px">';
		wp_nonce_field( 'td_seo_i18n_bulk' );
		echo '<input type="hidden" name="action" value="td_seo_i18n_bulk">';
		submit_button( $running ? '일괄 번역 진행 중…' : '번역 안 된 거래글 일괄 번역', 'secondary', 'submit', false, $running ? array( 'disabled' => 'disabled' ) : array() );
		echo ' <span class="description">새로 등록·수정한 거래글은 저장 15초 뒤 자동 번역됩니다.</span></form>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'td_seo_i18n_save' );
		echo '<input type="hidden" name="action" value="td_seo_i18n_save"><h2>설정</h2><table class="form-table"><tbody>';

		echo '<tr><th>번역 언어</th><td>';
		foreach ( TD_SEO_I18n::LANGS as $suffix => $l ) {
			$fixed = 'vi' === $suffix || TD_SEO_I18n::from_content( $suffix );
			$on    = $fixed || in_array( $suffix, $s['langs'], true );
			$dis   = $fixed ? ' disabled' : '';
			echo '<label style="margin-right:16px"><input type="checkbox" name="langs[]" value="' . esc_attr( $suffix ) . '"' . checked( $on, true, false ) . $dis . '> ' . esc_html( $l[1] ) . ' <code>_' . esc_html( $suffix ) . '</code></label>';
		}
		echo '<p class="description">베트남어·영어·러시아어는 언어별 주소 언어라 항상 켜져 있습니다. 켠 언어마다 변수 8개가 생깁니다: <code>%td_title_xx%</code> <code>%td_product_xx%</code> <code>%td_price_xx%</code>(금액만) <code>%td_currency_xx%</code> <code>%td_city_xx%</code> <code>%td_place_xx%</code> <code>%td_date_xx%</code> <code>%td_content_xx%</code></p></td></tr>';

		echo '<tr><th>SEO 자동 적용</th><td><label><input type="checkbox" name="auto" value="1"' . checked( ! empty( $s['auto'] ), true, false ) . '> 거래글 SEO 제목·설명에 아래 템플릿을 자동으로 넣기</label>';
		echo '<p class="description">글별 Rank Math 제목·설명을 직접 입력한 글, 또는 Rank Math → 제목 &amp; 메타 → TodayDeal 거래글 기본 템플릿이 있으면 그쪽이 우선합니다.</p></td></tr>';
		echo '<tr><th><label for="td-title-tpl">SEO 제목 템플릿</label></th><td><input id="td-title-tpl" class="large-text" name="title_tpl" value="' . esc_attr( $s['title_tpl'] ) . '"></td></tr>';
		echo '<tr><th><label for="td-desc-tpl">SEO 설명 템플릿</label></th><td><textarea id="td-desc-tpl" class="large-text" rows="3" name="desc_tpl">' . esc_textarea( $s['desc_tpl'] ) . '</textarea></td></tr>';
		echo '</tbody></table>';
		submit_button( '저장' );
		echo '</form></div>';
	}
}
