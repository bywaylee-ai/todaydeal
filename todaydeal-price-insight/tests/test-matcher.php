<?php
/**
 * 매칭 규칙 회귀 테스트 (0단계 test_matcher.py 와 같은 수작업 예시).
 * 실행: php tests/test-matcher.php
 */
define( 'TDPI_TESTING', true );
require __DIR__ . '/../includes/class-tdpi-matcher.php';

// (제목, 기대 모델 id, 기대 용량GB, 제외 여부)
$cases = array(
	array( '아이폰15프로 256기가 S급 배터리 92%', 'iphone-15-pro', 256, false ),
	array( '아이폰 15 프로맥스 512GB 블랙티타늄 미개봉', 'iphone-15-pro-max', 512, false ),
	array( '아이폰15 128 핑크 깨끗합니다', 'iphone-15', null, false ),
	array( '아이폰 13 128기가 자급제', 'iphone-13', 128, false ),
	array( '아이폰14프로맥스 1테라 딥퍼플', 'iphone-14-pro-max', 1024, false ),
	array( '아이폰16 프로 256 데저트', 'iphone-16-pro', 256, false ),
	array( '갤럭시 S24 울트라 512 티타늄그레이', 'galaxy-s24-ultra', 512, false ),
	array( '갤s24 256기가 자급제 팝니다', 'galaxy-s24', 256, false ),
	array( '갤럭시 Z플립6 256 민트', 'galaxy-z-flip6', 256, false ),
	array( '갤럭시 폴드6 512GB 실버섀도우', 'galaxy-z-fold6', 512, false ),
	array( '갤럭시 S23울트라 256 그린', 'galaxy-s23-ultra', 256, false ),
	array( '아이폰15 프로 케이스 정품', null, null, true ),
	array( '아이폰 15 액정 파손 부품용', null, null, true ),
	array( '아이폰15프로 삽니다', null, null, true ),
	array( '갤럭시 S24 FE 128', null, null, false ),
	array( '아이폰 15 플러스 256', null, null, false ),
	array( 'iPhone 15 Pro Max 256GB VN/A đẹp 99%', 'iphone-15-pro-max', 256, false ),
	array( 'Bán iPhone 16 128GB nguyên seal', 'iphone-16', 128, false ),
	array( 'iphone 13 128gb quốc tế pin 88', 'iphone-13', 128, false ),
	array( 'Samsung Galaxy S25 Ultra 512GB xách tay', 'galaxy-s25-ultra', 512, false ),
	array( 'SS S24 Ultra 256G zin all', 'galaxy-s24-ultra', 256, false ),
	array( 'Redmi Note 13 Pro 8/256 còn bảo hành', 'redmi-note-13-pro', 256, false ),
	array( 'Redmi Note 13 Pro+ 5G 512GB', null, null, false ),
	array( 'OPPO Reno12 5G 256GB', 'oppo-reno12', 256, false ),
	array( 'Galaxy A55 5G 128GB xanh', 'galaxy-a55', 128, false ),
	array( 'Ốp lưng iPhone 15 Pro Max', null, null, true ),
	array( 'Thu mua iPhone 14 cũ giá cao', null, null, true ),
	array( 'ip 15 pro 128gb trắng', 'iphone-15-pro', 128, false ),
	array( 'iPhone 17 Pro Max 256GB cam', 'iphone-17-pro-max', 256, false ),
	array( 'Айфон 15 Про 256 ГБ', 'iphone-15-pro', 256, false ),
	array( 'iPhone 16 Pro Max 512 ГБ новый запечатан', 'iphone-16-pro-max', 512, false ),
	array( 'Samsung Galaxy S25 256Gb', 'galaxy-s25', 256, false ),
	array( 'Чехол для iPhone 15', null, null, true ),
	array( 'Samsung Z Fold6 1TB', 'galaxy-z-fold6', 1024, false ),
	array( 'iPhone 14 на запчасти', null, null, true ),
	array( 'Galaxy S24+ 256gb', null, null, false ),
);

$ok = 0;
foreach ( $cases as $c ) {
	list( $title, $mid, $gb, $excl ) = $c;
	$r    = TDPI_Matcher::match( $title );
	$good = $r['excluded'] === $excl && $r['model_id'] === $mid && ( null === $mid || null === $gb || $r['storage_gb'] === $gb );
	$ok  += $good ? 1 : 0;
	if ( ! $good ) {
		echo "FAIL {$title}: got " . json_encode( $r, JSON_UNESCAPED_UNICODE ) . " want model={$mid} gb={$gb}\n";
	}
}
printf( "matcher: %d/%d\n", $ok, count( $cases ) );
exit( $ok === count( $cases ) ? 0 : 1 );
