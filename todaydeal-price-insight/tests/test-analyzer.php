<?php
/**
 * 시세 요약·기준 판매율 단위 테스트. 실행: php tests/test-analyzer.php
 */
define( 'TDPI_TESTING', true );
require __DIR__ . '/../includes/class-tdpi-analyzer.php';

$fail = 0;
$n    = 0;
function check( $name, $cond ) {
	global $fail, $n;
	$n++;
	if ( ! $cond ) {
		$fail++;
		echo "FAIL {$name}\n";
	}
}

// 미끼가(1,004원 교환글)·터무니없는 고가 제거
$s = TDPI_Analyzer::stats( array( 1004, 15e6, 15.5e6, 16e6, 16.5e6, 17e6, 90e6 ) );
check( 'outliers trimmed', 5 === $s['n'] && 16e6 == $s['median'] );
check( 'empty stats', 0 === TDPI_Analyzer::stats( array() )['n'] );
check( 'quantile interp', 2.5 == TDPI_Analyzer::quantile( array( 1, 2, 3, 4 ), 0.5 ) );

// 본체 형식 (TD_Market_Insight: currency, p25, median, p75, n, basis, sources)
$m = TDPI_Analyzer::market( array( 600000, 650000, 700000, 720000 ), 'KRW', 'listed', array( '번개장터' ) );
check( 'market shape', array( 'currency', 'p25', 'median', 'p75', 'n', 'basis', 'sources' ) === array_keys( $m ) );
check( 'market values', 'KRW' === $m['currency'] && 675000 == $m['median'] && 4 === $m['n'] && $m['p25'] < $m['median'] && $m['median'] < $m['p75'] );
check( 'market too few', null === TDPI_Analyzer::market( array( 1, 2 ), 'VND', 'listed', array() ) );

// 기준 판매율: 시세 중간 가격대(±10%) 관측만, 30건 미만이면 null
$obs = array();
for ( $i = 0; $i < 40; $i++ ) {
	$obs[] = array( 'ratio' => 1.0, 'gone_7d' => $i < 24 ); // 60% 사라짐
}
for ( $i = 0; $i < 40; $i++ ) {
	$obs[] = array( 'ratio' => 1.5, 'gone_7d' => false ); // 비싼 매물은 제외되어야
}
check( 'base rate', 0.6 == TDPI_Analyzer::base_rate( $obs ) );
check( 'base rate too few', null === TDPI_Analyzer::base_rate( array_slice( $obs, 0, 29 ) ) );

printf( "analyzer: %d/%d\n", $n - $fail, $n );
exit( $fail ? 1 : 0 );
