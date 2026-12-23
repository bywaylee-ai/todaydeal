<?php
/**
 * TodayDeal 언어 선택 버튼 (v0.6.0, 5단계).
 *
 * 서버가 화면 문구까지 번역한 페이지(html.td-ui-server)에서는 GTranslate 언어 버튼이
 * 지금 언어를 잘못(한국어로) 보여 주므로 숨기고, 같은 자리(오른쪽 아래)에 이 버튼을 보여 준다.
 * 각 언어는 그 페이지의 언어별 주소(/, /en/, /vi/, /ru/)로 가는 일반 링크라 검색엔진도 따라갈 수 있다.
 * 누르면 lang-detect.js 가 화면 언어 쿠키(td_lang)와 로그인 회원의 사용 언어를 함께 바꾼다.
 * 그 밖의 페이지(원문 주소, 화면 번역으로 돌아간 페이지)는 GTranslate 버튼을 그대로 쓴다.
 */

defined( 'ABSPATH' ) || exit;

class TD_Lang_Switch {

	const NATIVE = array(
		'ko' => '한국어',
		'en' => 'English',
		'vi' => 'Tiếng Việt',
		'ru' => 'Русский',
	);

	public static function init() {
		add_action( 'wp_footer', array( __CLASS__, 'render' ), 5 );
		add_filter( 'option_GTranslate', array( __CLASS__, 'gtranslate_position' ) );
	}

	/**
	 * GTranslate 언어 버튼은 헤더 아래(위쪽)에 놓이므로 목록이 버튼 아래로 열리게 한다 (v0.15.1).
	 * 위치 자체는 chrome.css 가 정한다. DB 설정에 기대지 않아 로컬·운영이 같게 동작한다.
	 *
	 * @param mixed $data GTranslate 설정.
	 * @return mixed
	 */
	public static function gtranslate_position( $data ) {
		if ( is_admin() || ! is_array( $data ) || 'float' !== ( $data['widget_look'] ?? '' ) ) {
			return $data;
		}
		$data['floating_language_selector']    = 'top_right';
		$data['float_switcher_open_direction'] = 'bottom';
		return $data;
	}

	public static function render() {
		if ( ! TD_Lang_URL::is_translated() || ! TD_Lang_URL::has_alternates() ) {
			return;
		}
		$current = TD_Lang_URL::current();
		$flags   = plugins_url( 'assets/flags/', TODAYDEAL_PLUGIN_FILE );
		$links   = TD_Lang_URL::alternates( true );
		echo '<details class="td-lang-switch notranslate" translate="no">';
		printf(
			'<summary aria-label="%1$s"><img src="%2$s" alt="" width="28" height="28" /><span class="td-sr-only">%1$s</span></summary><ul>',
			esc_attr( 'Language · ' . self::NATIVE[ $current ] ),
			esc_url( $flags . $current . '.svg' )
		);
		foreach ( self::NATIVE as $lang => $name ) {
			if ( empty( $links[ $lang ] ) ) {
				continue;
			}
			printf(
				'<li><a href="%1$s" hreflang="%2$s" lang="%2$s" data-td-lang="%2$s"%3$s><img src="%4$s" alt="" width="20" height="20" /> %5$s</a></li>',
				esc_url( $links[ $lang ] ),
				esc_attr( $lang ),
				$lang === $current ? ' aria-current="true"' : '',
				esc_url( $flags . $lang . '.svg' ),
				esc_html( $name )
			);
		}
		echo '</ul></details>';
	}
}
