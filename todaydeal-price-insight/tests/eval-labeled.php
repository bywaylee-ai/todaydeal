<?php
/**
 * 0단계 라벨 데이터(번개장터·Chợ Tốt 실제 제목)로 PHP 매처 정확도를 잰다.
 * 실행: php tests/eval-labeled.php [tests/data/labeled_holdout_120.json]
 */
define( 'TDPI_TESTING', true );
require __DIR__ . '/../includes/class-tdpi-matcher.php';

$files = array_slice( $argv, 1 ) ?: array( __DIR__ . '/data/labeled_tuning_200.json', __DIR__ . '/data/labeled_holdout_120.json' );
$all_ok = true;
foreach ( $files as $f ) {
	$rows = json_decode( file_get_contents( $f ), true );
	$ok = 0; $gbn = 0; $gbok = 0;
	foreach ( $rows as $r ) {
		$m = TDPI_Matcher::match( $r['title'] );
		if ( $m['model_id'] === $r['gold_model'] ) {
			$ok++;
			if ( $r['gold_model'] ) {
				$gbn++;
				$gbok += $m['storage_gb'] === $r['gold_gb'] ? 1 : 0;
			}
		} else {
			echo '  오류: ' . mb_substr( $r['title'], 0, 60 ) . ' → ' . var_export( $m['model_id'], true ) . ' / 정답 ' . var_export( $r['gold_model'], true ) . "\n";
		}
	}
	printf( "%s: 모델 %d/%d, 용량 %d/%d\n", basename( $f ), $ok, count( $rows ), $gbok, $gbn );
}
