<?php
/**
 * 시세 요약 통계와 7일 기준 판매율 (순수 함수, WordPress 비의존).
 *
 * 판정(저렴/합리적/높음)과 7일 판매 가능성 계산은 본체 TD_Market_Insight 가 한다.
 * 이 클래스는 그 입력인 시장 요약(p25·중앙값·p75·n)과 base_rate 를 만든다.
 *
 * @package TodayDealPriceInsight
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'TDPI_TESTING' ) ) {
	exit;
}

class TDPI_Analyzer {

	/** 실측 기준 판매율을 쓰기 시작하는 판정 완료 관측 수. 이보다 적으면 본체 기본값(0.5)을 쓴다. */
	const BASE_RATE_MIN = 30;

	/**
	 * 미끼가·이상치를 뺀 요약 통계.
	 * 1) 중앙값의 50% 미만·180% 초과 제거 (0단계 drop_price_outliers: 교환글 1,004원, 대여료 등)
	 * 2) 사분위 범위 1.5배 밖 제거
	 *
	 * @param float[] $values
	 * @return array{n:int,median:?float,p25:?float,p75:?float}
	 */
	public static function stats( array $values ) {
		$v = array_values( array_filter( array_map( 'floatval', $values ), function ( $x ) {
			return $x > 0;
		} ) );
		sort( $v );
		if ( count( $v ) >= 3 ) {
			$med = self::quantile( $v, 0.5 );
			$v   = array_values( array_filter( $v, function ( $x ) use ( $med ) {
				return $x >= 0.5 * $med && $x <= 1.8 * $med;
			} ) );
		}
		if ( count( $v ) >= 4 ) {
			$q1  = self::quantile( $v, 0.25 );
			$q3  = self::quantile( $v, 0.75 );
			$iqr = $q3 - $q1;
			$v   = array_values( array_filter( $v, function ( $x ) use ( $q1, $q3, $iqr ) {
				return $x >= $q1 - 1.5 * $iqr && $x <= $q3 + 1.5 * $iqr;
			} ) );
		}
		if ( ! $v ) {
			return array( 'n' => 0, 'median' => null, 'p25' => null, 'p75' => null );
		}
		return array(
			'n'      => count( $v ),
			'median' => self::quantile( $v, 0.5 ),
			'p25'    => self::quantile( $v, 0.25 ),
			'p75'    => self::quantile( $v, 0.75 ),
		);
	}

	/** 선형 보간 분위수 (정렬된 배열). */
	public static function quantile( array $sorted, $q ) {
		$n = count( $sorted );
		if ( 0 === $n ) {
			return null;
		}
		$pos = ( $n - 1 ) * $q;
		$lo  = (int) floor( $pos );
		$hi  = (int) ceil( $pos );
		return $sorted[ $lo ] + ( $sorted[ $hi ] - $sorted[ $lo ] ) * ( $pos - $lo );
	}

	/**
	 * 본체 TD_Market_Insight 의 시장 요약 형식으로.
	 *
	 * @return array|null 표본 3건 미만이면 null (본체 summarize 와 같은 기준).
	 */
	public static function market( array $prices, $currency, $basis, array $sources ) {
		$s = self::stats( $prices );
		if ( $s['n'] < 3 ) {
			return null;
		}
		return array(
			'currency' => $currency,
			'p25'      => round( $s['p25'] ),
			'median'   => round( $s['median'] ),
			'p75'      => round( $s['p75'] ),
			'n'        => $s['n'],
			'basis'    => $basis,
			'sources'  => $sources,
		);
	}

	/**
	 * 7일 기준 판매율: 시세 중간 가격대(중앙값 ±10%)에서 등록 7일 안에 사라진 매물 비율.
	 * 본체는 이것을 가격 위치 배수와 곱해 7일 판매 가능성을 낸다. 관측이 적으면 null.
	 *
	 * @param array $observations [ ['ratio' => 가격/현재 중앙값, 'gone_7d' => bool], ... ]
	 */
	public static function base_rate( array $observations ) {
		$n    = 0;
		$gone = 0;
		foreach ( $observations as $o ) {
			if ( abs( (float) $o['ratio'] - 1 ) <= 0.10 ) {
				$n++;
				$gone += empty( $o['gone_7d'] ) ? 0 : 1;
			}
		}
		if ( $n < self::BASE_RATE_MIN ) {
			return null;
		}
		return round( $gone / $n, 3 );
	}
}
