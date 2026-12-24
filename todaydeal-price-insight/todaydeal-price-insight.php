<?php
/**
 * Plugin Name:       TodayDeal Price Insight
 * Description:       본체의 "가격 비교 · 판매 가능성" 패널(TD_Market_Insight)에 정밀 시세를 공급합니다. 지원 모델(스마트폰 20종)은 모델·용량 단위로 매칭해 베트남 중고(Chợ Tốt)·한국 중고(번개장터)·한국 출시가(관리자 입력)를 모으고, 환율을 매일 갱신하며, Chợ Tốt 매물의 7일 생존 관측으로 기준 판매율을 실측합니다. 지원하지 않는 상품은 본체 기본 수집기를 그대로 씁니다. todaydeal 0.17.0 이상의 child 플러그인.
 * Version:           0.1.0
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Requires Plugins:  todaydeal
 * Author:            TodayDeal
 * Text Domain:       todaydeal-price-insight
 * License:           GPL-2.0-or-later
 *
 * @package TodayDealPriceInsight
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-tdpi-matcher.php';
require_once __DIR__ . '/includes/class-tdpi-analyzer.php';
require_once __DIR__ . '/includes/class-tdpi-sources.php';
require_once __DIR__ . '/includes/class-tdpi-service.php';

/**
 * 본체 연결 지점 (todaydeal 0.17.0):
 * - 본체 수집 실행 훅 `todaydeal_market_run`(TD_Market_Collector::RUN_HOOK)을 가로채,
 *   지원 모델이면 이 플러그인이 수집하고 아니면 본체 TD_Market_Collector::run 을 그대로 부른다.
 *   글 저장 시 대기열 등록·하루 1회 갱신 일정은 본체 것을 그대로 쓴다.
 * - 필터 `todaydeal_fx_rates`: 고정 환율 대신 open.er-api.com 일별 환율.
 * - 결과는 TD_Market_Insight::save_stats 형식(_td_market_stats)으로 저장 → 화면은 본체 패널이 그린다.
 * - 하루 1회 Chợ Tốt 관측 매물 7일 생존 확인 → 모델별 base_rate.
 */
class TDPI_Plugin {

	const VERSION  = '0.1.0';
	const OPT      = 'todaydeal_price_insight';
	const CRON_DAY = 'tdpi_daily';

	public static function init() {
		register_activation_hook( __FILE__, array( __CLASS__, 'activate' ) );
		register_deactivation_hook( __FILE__, array( __CLASS__, 'deactivate' ) );
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_install' ) );
		add_action( 'init', array( __CLASS__, 'take_over_collector' ), 20 );
		add_filter( 'todaydeal_fx_rates', array( __CLASS__, 'fx_rates' ) );
		add_action( self::CRON_DAY, array( 'TDPI_Service', 'check_observations' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
	}

	public static function ready() {
		return class_exists( 'TD_Market_Insight' ) && class_exists( 'TD_Market_Collector' ) && class_exists( 'TD_Post_Type' );
	}

	/* ---------------------------------------------------------------
	 * 설정
	 * ------------------------------------------------------------- */

	public static function options() {
		$o = (array) get_option( self::OPT, array() );
		$d = array(
			'enabled'       => 1,
			'sources'       => TDPI_Sources::defaults(),
			'launch_prices' => '',
		);
		$o            = wp_parse_args( $o, $d );
		$o['sources'] = array_replace_recursive( $d['sources'], (array) $o['sources'] );
		return $o;
	}

	/* ---------------------------------------------------------------
	 * 설치·크론
	 * ------------------------------------------------------------- */

	public static function activate() {
		TDPI_Service::install();
		update_option( self::OPT . '_schema_version', self::VERSION );
		if ( ! wp_next_scheduled( self::CRON_DAY ) ) {
			wp_schedule_event( time() + 2 * HOUR_IN_SECONDS, 'daily', self::CRON_DAY );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_DAY );
	}

	public static function maybe_install() {
		if ( get_option( self::OPT . '_schema_version' ) !== self::VERSION ) {
			self::activate();
		}
	}

	/* ---------------------------------------------------------------
	 * 본체 연결
	 * ------------------------------------------------------------- */

	public static function take_over_collector() {
		if ( ! self::ready() || ! self::options()['enabled'] ) {
			return;
		}
		remove_action( TD_Market_Collector::RUN_HOOK, array( 'TD_Market_Collector', 'run' ), 10 );
		add_action( TD_Market_Collector::RUN_HOOK, array( __CLASS__, 'run' ), 10, 1 );
	}

	public static function run( $post_id ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );
		if ( ! $post || TD_Post_Type::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return;
		}
		if ( ! TDPI_Service::collect( $post_id ) ) {
			TD_Market_Collector::run( $post_id ); // 지원 모델이 아니면 본체 기본 수집.
		}
	}

	/** 본체 형식: 1 단위당 VND. 가져오지 못하면 본체 고정값을 그대로 둔다. */
	public static function fx_rates( $rates ) {
		$fx = TDPI_Sources::fx_rates();
		if ( ! $fx ) {
			return $rates;
		}
		foreach ( array( 'KRW', 'USD', 'RUB' ) as $c ) {
			if ( ! empty( $fx[ $c ] ) ) {
				$rates[ $c ] = 1 / (float) $fx[ $c ];
			}
		}
		$rates['VND'] = 1;
		return $rates;
	}

	/* ---------------------------------------------------------------
	 * 관리자 설정
	 * ------------------------------------------------------------- */

	public static function admin_menu() {
		add_options_page( 'TodayDeal 시세 수집', 'TodayDeal 시세', 'manage_options', 'todaydeal-price-insight', array( __CLASS__, 'render_admin' ) );
	}

	public static function render_admin() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( isset( $_POST['_tdpi_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_tdpi_nonce'] ) ), 'tdpi_save' ) ) {
			$o            = self::options();
			$o['enabled'] = empty( $_POST['enabled'] ) ? 0 : 1;
			foreach ( array_keys( TDPI_Sources::defaults() ) as $s ) {
				$o['sources'][ $s ]['enabled'] = empty( $_POST['src'][ $s ]['enabled'] ) ? 0 : 1;
				$url                           = esc_url_raw( wp_unslash( $_POST['src'][ $s ]['url'] ?? '' ) );
				if ( $url ) {
					$o['sources'][ $s ]['url'] = str_replace( '%7Bq%7D', '{q}', $url );
				}
			}
			$o['launch_prices'] = sanitize_textarea_field( wp_unslash( $_POST['launch_prices'] ?? '' ) );
			update_option( self::OPT, $o );
			echo '<div class="notice notice-success"><p>저장되었습니다.</p></div>';
		}
		$o      = self::options();
		$fx     = TDPI_Sources::fx_rates();
		$counts = TDPI_Service::observation_counts();
		$labels = array(
			'chotot'      => 'Chợ Tốt (베트남 중고)',
			'bunjang'     => '번개장터 (한국 중고)',
			'wildberries' => 'Wildberries (러시아, 참고용)',
		);
		?>
		<div class="wrap">
			<h1>TodayDeal 시세 수집 (정밀)</h1>
			<p>지원 모델 거래글은 여기서 모델·용량 단위로 수집하고, 그 밖의 상품은 본체 기본 수집기를 씁니다. 화면 표시는 본체 "가격 비교 · 판매 가능성" 패널이 합니다.</p>
			<p>환율(open.er-api.com): <?php echo $fx ? esc_html( sprintf( '1 KRW = %s ₫ · 1 USD = %s ₫ · 1 RUB = %s ₫', number_format( 1 / $fx['KRW'], 2 ), number_format( 1 / $fx['USD'] ), number_format( 1 / $fx['RUB'], 1 ) ) ) : '<b style="color:#b00000">가져오지 못함 — 본체 고정 환율 사용</b>'; ?></p>
			<p>7일 판매 관측(Chợ Tốt): 전체 <?php echo (int) ( $counts['total'] ?? 0 ); ?>건, 판정 완료 <?php echo (int) ( $counts['judged'] ?? 0 ); ?>건 (7일 안에 사라짐 <?php echo (int) ( $counts['gone'] ?? 0 ); ?>건). 모델·용량별로 시세 중간 가격대 판정 완료가 <?php echo (int) TDPI_Analyzer::BASE_RATE_MIN; ?>건을 넘으면 기준 판매율을 실측값으로 바꿉니다(그 전엔 본체 기본 50%).</p>
			<form method="post">
				<?php wp_nonce_field( 'tdpi_save', '_tdpi_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr><th scope="row">정밀 수집</th><td><label><input name="enabled" type="checkbox" value="1" <?php checked( $o['enabled'] ); ?> /> 사용 (끄면 모든 글이 본체 기본 수집기로)</label></td></tr>
					<?php foreach ( $o['sources'] as $s => $conf ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( $labels[ $s ] ); ?></th>
							<td>
								<label><input name="src[<?php echo esc_attr( $s ); ?>][enabled]" type="checkbox" value="1" <?php checked( $conf['enabled'] ); ?> /> 수집</label><br />
								<input name="src[<?php echo esc_attr( $s ); ?>][url]" type="url" class="large-text code" value="<?php echo esc_attr( $conf['url'] ); ?>" />
								<p class="description">검색어 자리는 {q}.<?php echo 'wildberries' === $s ? ' 2026-12-21 확인 시 403으로 막혀 있어 기본으로 꺼 두었습니다. 본체 패널은 러시아 행을 표시하지 않습니다.' : ''; ?></p>
							</td>
						</tr>
					<?php endforeach; ?>
					<tr>
						<th scope="row"><label for="launch_prices">한국 출시가 (원)</label></th>
						<td>
							<textarea name="launch_prices" id="launch_prices" rows="8" class="large-text code" placeholder="iphone-16-pro:256=1700000&#10;galaxy-s25=1155000"><?php echo esc_textarea( $o['launch_prices'] ); ?></textarea>
							<p class="description">한 줄에 <code>모델id:용량GB=원</code> 또는 <code>모델id=원</code>. 모델 id: <?php echo esc_html( implode( ', ', array_column( TDPI_Matcher::models(), 'id' ) ) ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( '변경사항 저장' ); ?>
			</form>
		</div>
		<?php
	}
}

TDPI_Plugin::init();
