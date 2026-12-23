<?php
/**
 * 가격 비교 · 7일 내 판매확률 (1단계: 규칙 기반).
 *
 * 거래글 상세 오른쪽 사이드바에 한국 출시가 · 한국 중고 · 베트남 중고 시세를 비교하고
 * 7일 안에 팔릴 확률을 보여 준다. 화면은 실시간 수집을 하지 않고 캐시된 시세 요약
 * (글 메타 `_td_market_stats`)만 읽는다. 시세는 수집기가 채운다:
 *
 *   - 글이 저장되면 do_action( 'todaydeal_market_collect', $post_id, $listing ) 가 호출된다.
 *   - 수집기는 TD_Market_Insight::save_stats( $post_id, $stats ) 로 요약을 저장한다.
 *   - 필터 `todaydeal_market_stats` 로 값을 덮어쓸 수도 있다.
 *
 * $stats 형식 (금액은 각 시장의 현지 통화):
 *   updated    => 수집 시각(unix)
 *   base_rate  => 카테고리 기준 7일 판매율(0~1), 없으면 0.5
 *   official   => [ price, currency, source ]                 한국 출시가
 *   kr_used    => [ currency, p25, median, p75, n, basis, sources ]   한국 중고
 *   vn_used    => [ currency, p25, median, p75, n, basis, sources ]   베트남 중고
 *   (basis: 'sold' 판매완료가 | 'listed' 호가)
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TD_Market_Insight {
	const META_STATS = '_td_market_stats';
	const MIN_SAMPLE = 10;
	const UP_AT      = 66;
	const DOWN_AT    = 40;

	public static function init() {
		add_action( 'save_post_' . TD_Post_Type::POST_TYPE, array( __CLASS__, 'on_save' ), 20, 2 );
	}

	/** 글이 저장되면 수집기에게 시세 갱신을 알린다(수집은 비동기). */
	public static function on_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || 'publish' !== $post->post_status ) {
			return;
		}
		$stats = self::load_stats( $post_id );
		if ( $stats && ! empty( $stats['updated'] ) && ( time() - (int) $stats['updated'] ) < DAY_IN_SECONDS ) {
			return;
		}
		do_action( 'todaydeal_market_collect', (int) $post_id );
	}

	public static function save_stats( $post_id, array $stats ) {
		$stats['updated'] = $stats['updated'] ?? time();
		update_post_meta( $post_id, self::META_STATS, wp_json_encode( $stats, JSON_UNESCAPED_UNICODE ) );
	}

	public static function load_stats( $post_id ) {
		$raw   = get_post_meta( $post_id, self::META_STATS, true );
		$stats = $raw ? json_decode( $raw, true ) : null;
		$stats = apply_filters( 'todaydeal_market_stats', is_array( $stats ) ? $stats : null, (int) $post_id );
		return is_array( $stats ) ? $stats : null;
	}

	/** 1 단위당 VND. 필터 `todaydeal_fx_rates` 로 일별 환율을 넣는다. */
	public static function rate( $currency ) {
		$rates = apply_filters( 'todaydeal_fx_rates', array( 'VND' => 1, 'KRW' => 18.5, 'USD' => 25400, 'RUB' => 280 ) );
		return (float) ( $rates[ strtoupper( (string) $currency ) ] ?? 0 );
	}

	public static function to_vnd( $amount, $currency ) {
		$r = self::rate( $currency );
		return $r > 0 ? (float) $amount * $r : 0.0;
	}

	public static function fmt( $amount, $currency ) {
		$sym = array( 'VND' => '₫', 'KRW' => '₩', 'USD' => '$', 'RUB' => '₽' );
		$c   = strtoupper( (string) $currency );
		$n   = number_format( round( $amount ) );
		return in_array( $c, array( 'VND', 'RUB' ), true ) ? $n . ( $sym[ $c ] ?? ' ' . $c ) : ( $sym[ $c ] ?? '' ) . $n;
	}

	/** 시장 분포 안에서의 백분위(0~99). */
	public static function percentile( $x, $p25, $med, $p75 ) {
		if ( $p25 <= 0 || $med <= $p25 || $p75 <= $med ) {
			return null;
		}
		$iqr = $p75 - $p25;
		if ( $x <= $p25 ) {
			$low = max( 0, $p25 - 1.5 * $iqr );
			return 25 * max( 0, min( 1, ( $x - $low ) / max( 1, $p25 - $low ) ) );
		}
		if ( $x <= $med ) {
			return 25 + 25 * ( $x - $p25 ) / ( $med - $p25 );
		}
		if ( $x <= $p75 ) {
			return 50 + 25 * ( $x - $med ) / ( $p75 - $med );
		}
		return min( 99, 75 + 25 * min( 1, ( $x - $p75 ) / ( 1.5 * $iqr ) ) );
	}

	public static function verdict( $pct ) {
		if ( $pct <= 25 ) {
			return array( 'cheap', '저렴' );
		}
		if ( $pct <= 65 ) {
			return array( 'fair', '합리적' );
		}
		if ( $pct <= 90 ) {
			return array( 'high', '다소 높음' );
		}
		return array( 'very-high', '높음' );
	}

	/** 가격 위치에 따른 기준 판매율 배수 (계획서 1단계 규칙). */
	public static function multiplier( $pct ) {
		$points = array( array( 0, 1.5 ), array( 25, 1.4 ), array( 65, 1.0 ), array( 90, 0.6 ), array( 100, 0.4 ) );
		for ( $i = 1; $i < count( $points ); $i++ ) {
			if ( $pct <= $points[ $i ][0] ) {
				list( $x0, $y0 ) = $points[ $i - 1 ];
				list( $x1, $y1 ) = $points[ $i ];
				return $y0 + ( $y1 - $y0 ) * ( $pct - $x0 ) / ( $x1 - $x0 );
			}
		}
		return 0.4;
	}

	public static function trend( $probability ) {
		if ( $probability >= self::UP_AT ) {
			return 'up';
		}
		if ( $probability <= self::DOWN_AT ) {
			return 'down';
		}
		return 'neutral';
	}

	/**
	 * 거래글 분석 결과. 분석할 수 없으면 null, 시세가 아직 없으면 ['pending' => true].
	 */
	public static function analyze( array $listing ) {
		if ( 'sell' !== $listing['listing_type'] || ! empty( $listing['items'] ) || '' === (string) $listing['price_min'] ) {
			return null;
		}
		$currency = $listing['currency'] ?: 'VND';
		$price    = (float) $listing['price_min'];
		$vnd      = self::to_vnd( $price, $currency );
		if ( $price <= 0 || $vnd <= 0 ) {
			return null;
		}
		$stats = self::load_stats( (int) $listing['listing_id'] );
		if ( ! $stats || ( empty( $stats['official'] ) && empty( $stats['kr_used'] ) && empty( $stats['vn_used'] ) ) ) {
			return array( 'pending' => true );
		}

		$rows = array();
		if ( ! empty( $stats['official']['price'] ) ) {
			$o      = $stats['official'];
			$rows[] = array(
				'key'      => 'official',
				'label'    => '한국 출시가',
				'vi'       => 'Giá ra mắt (Hàn Quốc)',
				'vnd'      => self::to_vnd( $o['price'], $o['currency'] ),
				'local'    => self::fmt( $o['price'], $o['currency'] ),
				'currency' => $o['currency'],
				'sub'      => $o['source'] ?? '',
				'n'        => 0,
				'ratio'    => null,
			);
		}
		$markets = array( 'kr_used' => array( '한국 중고', 'Đồ cũ Hàn Quốc' ), 'vn_used' => array( '베트남 중고', 'Đồ cũ Việt Nam' ) );
		$basis   = null;
		foreach ( $markets as $key => $names ) {
			$m = $stats[ $key ] ?? null;
			if ( ! $m || empty( $m['median'] ) ) {
				continue;
			}
			$cur    = $m['currency'] ?? 'VND';
			$med    = self::to_vnd( $m['median'], $cur );
			$p25    = self::to_vnd( $m['p25'] ?? 0, $cur );
			$p75    = self::to_vnd( $m['p75'] ?? 0, $cur );
			$row    = array(
				'key'      => $key,
				'label'    => $names[0],
				'vi'       => $names[1],
				'vnd'      => $med,
				'local'    => self::fmt( $m['median'], $cur ),
				'currency' => $cur,
				'p25'      => $p25,
				'p75'      => $p75,
				'n'        => (int) ( $m['n'] ?? 0 ),
				'sold'     => 'sold' === ( $m['basis'] ?? '' ),
				'sub'      => implode( ' · ', (array) ( $m['sources'] ?? array() ) ),
				'ratio'    => $med > 0 ? ( $vnd / $med - 1 ) * 100 : null,
				'pct'      => self::percentile( $vnd, $p25, $med, $p75 ),
			);
			$rows[] = $row;
			// 판매 시장은 베트남이므로 베트남 시세를 우선 기준으로 쓴다.
			if ( null !== $row['pct'] && ( null === $basis || 'vn_used' === $key ) ) {
				$basis = $row;
			}
		}
		if ( ! $basis ) {
			return array( 'pending' => true );
		}

		$base_rate   = isset( $stats['base_rate'] ) ? max( 0.05, min( 0.95, (float) $stats['base_rate'] ) ) : 0.5;
		$probability = (int) round( max( 3, min( 97, $base_rate * self::multiplier( $basis['pct'] ) * 100 ) ) );
		list( $vk, $vl ) = self::verdict( $basis['pct'] );

		return array(
			'pending'     => false,
			'rows'        => $rows,
			'basis'       => $basis,
			'percent'     => (int) round( $basis['pct'] ),
			'verdict'     => $vk,
			'verdict_ko'  => $vl,
			'probability' => $probability,
			'trend'       => self::trend( $probability ),
			'low_sample'  => $basis['n'] < self::MIN_SAMPLE,
			'updated'     => (int) ( $stats['updated'] ?? 0 ),
			'price_vnd'   => $vnd,
			'price_local' => self::fmt( $price, $currency ),
			'currency'    => $currency,
		);
	}

	private static function thumb_icon( $trend ) {
		$a = 'width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"';
		if ( 'up' === $trend ) {
			return '<svg ' . $a . '><path d="M7 10v12"/><path d="M15 5.88 14 10h5.83a2 2 0 0 1 1.92 2.56l-2.33 8A2 2 0 0 1 17.5 22H4a2 2 0 0 1-2-2v-8a2 2 0 0 1 2-2h2.76a2 2 0 0 0 1.79-1.11L12 2a3.13 3.13 0 0 1 3 3.88Z"/></svg>';
		}
		if ( 'down' === $trend ) {
			return '<svg ' . $a . '><path d="M17 14V2"/><path d="M9 18.12 10 14H4.17a2 2 0 0 1-1.92-2.56l2.33-8A2 2 0 0 1 6.5 2H20a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2h-2.76a2 2 0 0 0-1.79 1.11L12 22a3.13 3.13 0 0 1-3-3.88Z"/></svg>';
		}
		return '<svg ' . $a . '><circle cx="12" cy="12" r="10"/><line x1="8" x2="16" y1="15" y2="15"/><line x1="9" x2="9.01" y1="9" y2="9"/><line x1="15" x2="15.01" y1="9" y2="9"/></svg>';
	}

	/** 사이드바 패널 HTML. */
	public static function render( array $listing ) {
		$a = self::analyze( $listing );
		if ( null === $a ) {
			return '';
		}
		ob_start();
		?>
		<section class="td-box td-market" aria-labelledby="td-market-title">
			<h2 id="td-market-title">가격 비교 · 판매 가능성</h2>
			<?php if ( ! empty( $a['pending'] ) ) : ?>
				<p class="td-market-pending">시세를 모으고 있어요. 분석이 끝나면 여기에 가격 비교와 7일 내 판매 가능성이 나타나요.</p>
			<?php else : ?>
				<?php
				$trend_label = array( 'up' => '높음', 'down' => '낮음', 'neutral' => '보통' );
				$pct_pos     = max( 2, min( 98, $a['basis']['pct'] ) );
				?>
				<div class="td-market-prob is-<?php echo esc_attr( $a['trend'] ); ?>">
					<div class="td-market-prob-label">7일 내 판매 가능성</div>
					<div class="td-market-prob-val">
						<strong><?php echo (int) $a['probability']; ?>%</strong>
						<span class="td-market-thumb"><?php echo self::thumb_icon( $a['trend'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?><span class="td-sr-only"><?php echo esc_html( $trend_label[ $a['trend'] ] ); ?></span></span>
					</div>
					<div class="td-market-bar" role="img" aria-label="<?php echo esc_attr( '7일 내 판매 가능성 ' . $a['probability'] . '%' ); ?>"><span style="width:<?php echo (int) $a['probability']; ?>%"></span></div>
					<p class="td-market-verdict">
						<?php echo esc_html( $a['basis']['label'] ); ?> 시세 <?php echo $a['percent'] <= 50 ? '하위 ' . (int) max( 1, $a['percent'] ) : '상위 ' . (int) max( 1, 100 - $a['percent'] ); ?>% 위치 ·
						<strong class="is-<?php echo esc_attr( $a['verdict'] ); ?>"><?php echo esc_html( $a['verdict_ko'] ); ?></strong>
					</p>
				</div>

				<div class="td-market-pos" aria-hidden="true">
					<div class="td-market-track"><span class="td-market-mid"></span><span class="td-market-pin" style="left:<?php echo esc_attr( round( $pct_pos, 1 ) ); ?>%"></span></div>
					<div class="td-market-scale"><span>저렴</span><span>시세 중간</span><span>비쌈</span></div>
				</div>

				<ul class="td-market-rows">
					<li class="is-mine">
						<span class="td-market-name">이 글 가격</span>
						<span class="td-market-price"><strong><?php echo esc_html( self::fmt( $a['price_vnd'], 'VND' ) ); ?></strong><?php if ( 'VND' !== $a['currency'] ) : ?> <small>(<?php echo esc_html( $a['price_local'] ); ?>)</small><?php endif; ?></span>
					</li>
					<?php foreach ( $a['rows'] as $row ) : ?>
						<li>
							<span class="td-market-name"><?php echo esc_html( $row['label'] ); ?>
								<?php if ( ! empty( $row['sub'] ) ) : ?><small><?php echo esc_html( $row['sub'] ); ?></small><?php endif; ?>
							</span>
							<span class="td-market-price">
								<strong><?php echo esc_html( self::fmt( $row['vnd'], 'VND' ) ); ?></strong>
								<?php if ( 'VND' !== $row['currency'] ) : ?><small>(<?php echo esc_html( $row['local'] ); ?>)</small><?php endif; ?>
								<?php if ( null !== $row['ratio'] ) : ?>
									<small class="td-market-diff"><?php echo $row['ratio'] > 0 ? '+' : ''; ?><?php echo esc_html( round( $row['ratio'] ) ); ?>% · 매물 <?php echo (int) $row['n']; ?>건<?php echo ! empty( $row['sold'] ) ? ' · 판매완료가' : ' · 호가'; ?></small>
								<?php endif; ?>
							</span>
						</li>
					<?php endforeach; ?>
				</ul>

				<p class="td-market-note">
					<?php if ( $a['low_sample'] ) : ?><span class="td-tag">참고용</span> 비교 매물이 <?php echo (int) self::MIN_SAMPLE; ?>건보다 적어요. <?php endif; ?>
					중앙값 기준 · 환율 적용 · <?php echo $a['updated'] ? esc_html( wp_date( 'Y-m-d', $a['updated'] ) . ' 갱신' ) : ''; ?>
				</p>
			<?php endif; ?>
		</section>
		<?php
		return ob_get_clean();
	}
}

TD_Market_Insight::init();
