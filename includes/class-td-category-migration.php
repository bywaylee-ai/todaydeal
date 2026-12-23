<?php
/**
 * 카테고리 정리 (한 번만 실행, 여러 번 실행해도 안전).
 *
 * 로컬·운영의 term ID가 달라서 이름으로 찾는다. 합칠 카테고리의 글은 대상으로 옮기고,
 * 빈 카테고리는 삭제한 뒤 메인 상단 순서(term meta 'order')를 정한다.
 * 결과는 옵션 `todaydeal_cat_migration_v1` 에 남는다.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TD_Category_Migration {
	const OPTION = 'todaydeal_cat_migration_v1';

	const TOP = '휴대폰/태블릿/웨어러블';

	/** 합칠 카테고리 이름 => 대상 이름. */
	const MERGE = array(
		'휴대폰'                => '휴대폰/태블릿/웨어러블',
		'오토바이/차량'         => '오토바이',
		'자전거'                => '오토바이',
		'컴퓨터/노트북/PC부품'  => '노트북',
		'모니터/TV/영상가전'    => '가전제품',
		'생활가전'              => '가전제품',
		'골프'                  => '골프용품',
		'가구/인테리어'         => '생활용품/기타잡화',
	);

	/** 메인 상단 순서. */
	const ORDER = array( '휴대폰/태블릿/웨어러블', '노트북', '가전제품', '골프용품', '패션/의류/잡화', '생활용품/기타잡화', '부동산/점포', '기타', '오토바이' );

	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_run' ), 99 );
	}

	public static function maybe_run() {
		if ( get_option( self::OPTION ) || ! TD_Taxonomy_Adapter::is_available() ) {
			return;
		}
		update_option( self::OPTION, array( 'status' => 'running', 'time' => time() ), false );
		$log = self::run();
		update_option( self::OPTION, array( 'status' => 'done', 'time' => time(), 'log' => $log ), false );
	}

	private static function find( $name ) {
		$terms = get_terms( array( 'taxonomy' => TD_Taxonomy_Adapter::TAXONOMY, 'hide_empty' => false, 'name' => $name ) );
		return ( $terms && ! is_wp_error( $terms ) ) ? $terms[0] : null;
	}

	private static function ensure( $name ) {
		$t = self::find( $name );
		if ( $t ) {
			return (int) $t->term_id;
		}
		$r = wp_insert_term( $name, TD_Taxonomy_Adapter::TAXONOMY );
		return is_wp_error( $r ) ? 0 : (int) $r['term_id'];
	}

	public static function run() {
		$tax = TD_Taxonomy_Adapter::TAXONOMY;
		$log = array();

		foreach ( self::MERGE as $from_name => $to_name ) {
			$from = self::find( $from_name );
			if ( ! $from ) {
				continue;
			}
			$to = self::find( $to_name );
			if ( ! $to ) {
				// 대상이 아직 없으면 이름만 바꿔 하위 카테고리·글을 그대로 둔다.
				wp_update_term( $from->term_id, $tax, array( 'name' => $to_name ) );
				$log[] = "rename {$from_name} -> {$to_name}";
				continue;
			}
			foreach ( get_objects_in_term( $from->term_id, $tax ) as $pid ) {
				wp_set_object_terms( $pid, array( (int) $to->term_id ), $tax, true );
			}
			foreach ( get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false, 'parent' => $from->term_id ) ) as $child ) {
				wp_update_term( $child->term_id, $tax, array( 'parent' => $to->term_id ) );
			}
			$r       = wp_delete_term( $from->term_id, $tax, array( 'default' => $to->term_id ) );
			$log[]   = "merge {$from_name} -> {$to_name}: " . ( is_wp_error( $r ) ? $r->get_error_message() : 'ok' );
		}

		// Galaxy · iPhone 은 휴대폰/태블릿/웨어러블 아래, 글에는 상위도 함께 붙인다.
		$top_id = self::ensure( self::TOP );
		foreach ( array( 'Galaxy', 'iPhone' ) as $i => $child_name ) {
			$child = self::find( $child_name );
			if ( ! $child || ! $top_id ) {
				continue;
			}
			if ( (int) $child->parent !== $top_id ) {
				wp_update_term( $child->term_id, $tax, array( 'parent' => $top_id ) );
			}
			update_term_meta( $child->term_id, 'order', $i + 1 );
			foreach ( get_objects_in_term( $child->term_id, $tax ) as $pid ) {
				wp_set_object_terms( $pid, array( $top_id ), $tax, true );
			}
		}

		foreach ( self::ORDER as $i => $name ) {
			$id = self::ensure( $name );
			if ( $id ) {
				update_term_meta( $id, 'order', $i + 1 );
			}
		}
		clean_taxonomy_cache( $tax );
		return $log;
	}
}

TD_Category_Migration::init();
