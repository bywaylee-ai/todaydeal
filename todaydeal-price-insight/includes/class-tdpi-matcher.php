<?php
/**
 * 매물 제목 → 표준 모델·용량·신품 여부 추출 (한국어·베트남어·러시아어·영어).
 *
 * 0단계 검증용 Python matcher.py 를 그대로 옮긴 것이다. WordPress 함수에 의존하지 않아
 * tests/ 에서 단독으로 실행할 수 있다.
 *
 * @package TodayDealPriceInsight
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'TDPI_TESTING' ) ) {
	exit;
}

class TDPI_Matcher {

	/** 언어별 표기를 영어 토큰으로 통일 (긴 표기부터 치환). */
	const SYNONYMS = array(
		'/프로\s*맥스|promax|pro\s*max|про\s*макс/iu' => ' pro max ',
		'/아이폰|айфон|(?<![a-z])ip(?=\s?\d)/iu'      => ' iphone ',
		'/갤럭시|галакси/iu'                         => ' galaxy ',
		'/갤(?=\s?[sz]\d)/iu'                        => ' galaxy ',
		'/울트라|ультра/iu'                          => ' ultra ',
		'/프로|про/iu'                               => ' pro ',
		'/맥스|макс/iu'                              => ' max ',
		'/플러스|плюс/iu'                            => ' plus ',
		'/미니|мини/iu'                              => ' mini ',
		'/엣지|эдж/iu'                               => ' edge ',
		'/퀀텀\s*5/iu'                               => ' a55 ', // 갤럭시 퀀텀5 = A55 국내판(SM-A556)
		'/플립|флип/iu'                              => ' flip ',
		'/폴드|фолд/iu'                              => ' fold ',
		'/레드미|редми/iu'                           => ' redmi ',
		'/노트|ноут/iu'                              => ' note ',
		'/오포/iu'                                   => ' oppo ',
		'/샤오미|сяоми|xiaomi/iu'                    => ' xiaomi ',
		'/z\s*flip/iu'                               => ' z flip ',
		'/z\s*fold/iu'                               => ' z fold ',
		'/(*UCP)\bss\b/iu'                           => ' samsung ',
	);

	/** 비교 대상이 아닌 매물 (액세서리, 부품, 고장, 구매글, 박스만 등). */
	const EXCLUDE = '/(*UCP)케이스|필름|강화유리|충전기|거치대|부품|액정\s*(?:파손|깨짐|교체|불량|나감)|메인보드|빈\s*박스|공박스|재고정리|선착순\s*한정|대여|렌탈|\(\s*구매\s*\)|\b\d{1,2}\s*[\/,]\s*\d{1,2}\s*[\/,]\s*\d{1,2}\b|고장|파손|침수|삽니다|구매합니다|매입|구해요|박스만|공기계\s*삽|'
		. '\bcase\b|\bcover\b|charger|cable|broken|for parts|'
		. 'ốp|op lung|cường lực|sạc|linh kiện|hỏng|\bxác\b|cần mua|thu mua|mua lại|'
		. 'чехол|стекло|зарядк|запчаст|сломан|разбит|на запчасти|куплю|выкуп|коробка от/iu';

	const NEW_WORDS = '/(*UCP)미개봉|새상품|새제품|\bnew\b|nguyên seal|chưa kích hoạt|новый|запечатан/iu';
	const STORAGE   = '/(*UCP)(\d{2,4})\s*(?:gb|g|기가|гб)\b|(1|2)\s*(?:tb|테라|тб)\b/iu';
	const VALID_GB  = array( 64, 128, 256, 512, 1024, 2048 );

	/** @var array 모델 목록 (data/models.json). */
	private static $models = null;
	/** @var array [model_id, regex, token_count] 긴 모델부터. */
	private static $patterns = null;

	public static function models() {
		if ( null === self::$models ) {
			$raw          = file_get_contents( dirname( __DIR__ ) . '/data/models.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			self::$models = (array) json_decode( $raw, true );
		}
		return self::$models;
	}

	public static function model( $model_id ) {
		foreach ( self::models() as $m ) {
			if ( $m['id'] === $model_id ) {
				return $m;
			}
		}
		return null;
	}

	public static function normalize( $title ) {
		$t = mb_strtolower( self::nfc( (string) $title ), 'UTF-8' );
		foreach ( self::SYNONYMS as $pat => $rep ) {
			$t = preg_replace( $pat, $rep, $t );
		}
		$t = preg_replace( '/(?<=[a-z])(?=\d)|(?<=\d)(?=[a-z])/u', ' ', $t ); // iphone15pro → iphone 15 pro
		$t = preg_replace( '/(*UCP)(?<=\d)\s+(?=(?:gb|g|tb)\b)/u', '', $t );   // 256 gb → 256gb
		$t = str_replace( '+', ' plus ', $t );
		$t = preg_replace( '/(*UCP)\b(pro max)(?:\s+\1)+\b/u', '$1', $t ); // "프로맥스 promax" 중복 표기
		return trim( preg_replace( '/\s+/u', ' ', $t ) );
	}

	private static function nfc( $s ) {
		return class_exists( 'Normalizer' ) ? Normalizer::normalize( $s, Normalizer::FORM_C ) : $s;
	}

	private static function patterns() {
		if ( null === self::$patterns ) {
			$p = array();
			foreach ( self::models() as $m ) {
				$body = implode( '\s?', array_map( function ( $w ) {
					return preg_quote( $w, '/' );
				}, $m['tokens'] ) );
				// 뒤에 붙는 변형(pro/max/ultra/plus/fe 등)은 다른 모델이므로 금지.
				$tail = '(?!\s?(?:(?:pro|max|ultra|plus|fe|f|mini|e|edge)(?![a-z])|\+))';
				$p[]  = array( $m['id'], '/(?<![a-z0-9])' . $body . '(?![a-z0-9])' . $tail . '/u', count( $m['tokens'] ) );
			}
			usort( $p, function ( $a, $b ) {
				return $b[2] - $a[2];
			} );
			self::$patterns = $p;
		}
		return self::$patterns;
	}

	/** 통신사 잠금·iCloud 잠금 등 정상 시세와 다른 매물. 비교 표본에서만 뺀다. */
	const LOCKED = '/(*UCP)\block\b|khóa mạng|khoá mạng|icloud|\bmdm\b|통신사\s*잠금|залочен/iu';

	public static function is_locked( $text ) {
		return (bool) preg_match( self::LOCKED, (string) $text );
	}

	/** 제목에 용량이 없을 때 본문에서 용량만 찾는다. */
	public static function storage_from_text( $text ) {
		$norm = self::normalize( $text );
		if ( preg_match_all( self::STORAGE, $norm, $mm, PREG_SET_ORDER ) ) {
			foreach ( $mm as $g ) {
				$v = ( isset( $g[1] ) && '' !== $g[1] ) ? (int) $g[1] : (int) $g[2] * 1024;
				if ( in_array( $v, self::VALID_GB, true ) ) {
					return $v;
				}
			}
		}
		return null;
	}

	/**
	 * @return array{model_id:?string,storage_gb:?int,is_new:bool,excluded:bool,reason:string}
	 */
	public static function match( $title ) {
		$title = (string) $title;
		$out   = array( 'model_id' => null, 'storage_gb' => null, 'is_new' => false, 'excluded' => false, 'reason' => '' );
		if ( preg_match( self::EXCLUDE, $title ) ) {
			$out['excluded'] = true;
			$out['reason']   = 'excluded keyword';
			return $out;
		}
		$norm = self::normalize( $title );
		if ( preg_match_all( '/(*UCP)\ba\s?(\d{2})\b/u', $norm, $am ) && count( array_unique( $am[1] ) ) >= 3 ) {
			$out['excluded'] = true; // "A12 A13 A55 A56" 같은 다기종 판매글
			$out['reason']   = 'multi-model listing';
			return $out;
		}
		$found = array();
		foreach ( self::patterns() as $p ) {
			if ( preg_match( $p[1], $norm ) ) {
				$found[ $p[0] ] = true;
			}
		}
		if ( 1 !== count( $found ) ) {
			$out['reason'] = $found ? 'ambiguous: ' . implode( ',', array_keys( $found ) ) : 'no model';
			return $out;
		}
		$gb = null;
		if ( preg_match_all( self::STORAGE, $norm, $mm, PREG_SET_ORDER ) ) {
			foreach ( $mm as $g ) {
				$v = ( isset( $g[1] ) && '' !== $g[1] ) ? (int) $g[1] : (int) $g[2] * 1024;
				if ( in_array( $v, self::VALID_GB, true ) ) {
					$gb = $v;
					break;
				}
			}
		}
		if ( null === $gb && preg_match( '/(?<![\d.])(128|256|512)(?![\d.])/u', $norm, $m2 ) ) {
			$gb = (int) $m2[1]; // 단위 없이 "256", "8/256"
		}
		$out['model_id']   = key( $found );
		$out['storage_gb'] = $gb;
		$out['is_new']     = (bool) preg_match( self::NEW_WORDS, $title );
		return $out;
	}
}
