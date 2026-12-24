<?php
/**
 * 거래글 API 응답 테스트 (사진 주소·판매자 요약·즐겨찾기).
 *
 * 실제 WordPress + DB 위에서 돈다. 글·회원·사진을 만들었다가 지우므로 운영 DB에서 실행하지 말 것.
 *
 *   TD_TEST_WP_ROOT=/path/to/wordpress php tests/listings-response-test.php
 */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
$root = getenv( 'TD_TEST_WP_ROOT' );
if ( ! $root || ! is_file( $root . '/wp-load.php' ) ) {
	fwrite( STDERR, "TD_TEST_WP_ROOT 에 테스트용 WordPress 경로를 지정하세요.\n" );
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'example.test';
$_SERVER['REQUEST_URI'] = '/';
require $root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

$failures = 0;
$passed   = 0;
$users    = array();
$posts    = array();

function check( $name, $expected, $actual ) {
	global $failures, $passed;
	if ( $expected === $actual ) {
		++$passed;
		echo "ok   {$name}\n";
		return;
	}
	++$failures;
	echo "FAIL {$name}\n     expected: " . wp_json_encode( $expected ) . "\n     actual:   " . wp_json_encode( $actual ) . "\n";
}

function make_user( $nickname ) {
	global $users;
	$login   = 'tdtest_' . wp_generate_password( 8, false );
	$id      = wp_insert_user( array( 'user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => $login . '@example.test', 'display_name' => $nickname, 'role' => 'subscriber' ) );
	foreach ( array( 'todaydeal_create_listings', 'todaydeal_edit_own_listings' ) as $cap ) {
		get_userdata( $id )->add_cap( $cap );
	}
	$users[] = $id;
	return $id;
}

/** 파일 없이 메타데이터만 가진 첨부. $medium_large 가 false 면 원본이 작아 축소본이 없는 사진이다. */
function make_photo( $owner_id, $name, $width, $height, $medium_large = true ) {
	global $posts;
	$id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => $name, 'post_status' => 'inherit', 'post_author' => $owner_id ), "2026/12/{$name}.jpg" );
	wp_update_attachment_metadata(
		$id,
		array(
			'width'  => $width,
			'height' => $height,
			'file'   => "2026/12/{$name}.jpg",
			'sizes'  => $medium_large ? array( 'medium_large' => array( 'file' => "{$name}-768.jpg", 'width' => 768, 'height' => 768, 'mime-type' => 'image/jpeg' ) ) : array(),
		)
	);
	update_post_meta( $id, TD_Media::META_UPLOADED_BY, $owner_id );
	$posts[] = $id;
	return $id;
}

function make_listing( $owner_id, array $media_ids, array $items = array() ) {
	global $posts;
	$id = wp_insert_post( array( 'post_type' => TD_Post_Type::POST_TYPE, 'post_title' => 'Test', 'post_status' => 'publish', 'post_author' => $owner_id ) );
	update_post_meta( $id, TD_Post_Type::META_OWNER, $owner_id );
	update_post_meta( $id, TD_Post_Type::META_LISTING_TYPE, 'sell' );
	update_post_meta( $id, TD_Post_Type::META_STATUS, 'open' );
	update_post_meta( $id, TD_Post_Type::META_MEDIA_IDS, wp_json_encode( $media_ids ) );
	foreach ( array( TD_Post_Type::META_COUNTRY => 'VN', TD_Post_Type::META_CITY => 'HCMC', TD_Post_Type::META_LAT => '+10.776900', TD_Post_Type::META_LNG => '+106.700900', TD_Post_Type::META_PRICE_MIN => '1000' ) as $key => $value ) {
		update_post_meta( $id, $key, $value );
	}
	if ( $items ) {
		update_post_meta( $id, TD_Post_Type::META_ITEMS, wp_json_encode( $items ) );
	}
	$posts[] = $id;
	return $id;
}

function api( $method, $path, array $query = array(), array $body = array() ) {
	$request = new WP_REST_Request( $method, '/todaydeal/v1' . $path );
	$request->set_query_params( $query );
	if ( $body ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
	}
	return rest_do_request( $request )->get_data()['data'] ?? null;
}

function listing_in( $data, $listing_id ) {
	foreach ( $data['items'] ?? array() as $item ) {
		if ( $listing_id === $item['listing_id'] ) {
			return $item;
		}
	}
	return null;
}

/** 요청 하나가 쓰는 DB 쿼리 수. 요청 사이에 남는 캐시를 모두 비우고 잰다. */
function query_count( $limit ) {
	global $wpdb;
	wp_cache_flush();
	foreach ( array( 'count_cache', 'mine_cache', 'primed' ) as $name ) {
		$property = new ReflectionProperty( 'TD_Favorites', $name );
		$property->setAccessible( true );
		$property->setValue( null, array() );
	}
	$before = $wpdb->num_queries;
	api( 'GET', '/listings', array( 'limit' => $limit ) );
	return $wpdb->num_queries - $before;
}

try {
	$uploads = wp_get_upload_dir()['baseurl'] . '/2026/12/';
	$seller  = make_user( 'Lan' );
	$buyer   = make_user( 'Minh' );
	update_user_meta( $seller, TD_Users::META_RATING_AVG, '4.5' );
	update_user_meta( $seller, TD_Users::META_RATING_COUNT, 12 );

	$big   = make_photo( $seller, 'big', 1600, 1200 );
	$small = make_photo( $seller, 'small', 400, 300, false );
	$gone  = make_photo( $seller, 'gone', 800, 800 );
	wp_delete_attachment( $gone, true );

	$listing = make_listing( $seller, array( $small, $gone, $big ), array( array( 'name' => 'A', 'media_ids' => array( $big ) ), array( 'name' => 'B', 'media_ids' => array() ) ) );
	$big_json   = array( 'id' => $big, 'url' => $uploads . 'big.jpg', 'thumb_url' => $uploads . 'big-768.jpg', 'width' => 1600, 'height' => 1200 );
	$small_json = array( 'id' => $small, 'url' => $uploads . 'small.jpg', 'thumb_url' => $uploads . 'small.jpg', 'width' => 400, 'height' => 300 );

	TD_Favorites::toggle( $buyer, TD_Favorites::LISTING, $listing );
	TD_Favorites::toggle( $seller, TD_Favorites::LISTING, $listing );

	wp_set_current_user( 0 );
	$row = listing_in( api( 'GET', '/listings' ), $listing );
	check( 'list: media keeps order and drops deleted photos', array( $small_json, $big_json ), $row['media'] ?? null );
	check( 'list: media_ids is unchanged for existing clients', array( $small, $gone, $big ), $row['media_ids'] ?? null );
	check( 'list: each product carries its own media', array( array( $big_json ), array() ), array_column( $row['items'] ?? array(), 'media' ) );
	check( 'list: owner summary has public fields only', array( 'user_id' => $seller, 'nickname' => 'Lan', 'rating_average' => 4.5, 'review_count' => 12 ), $row['owner'] ?? null );
	check( 'list: favorite_count', 2, $row['favorite_count'] ?? null );
	check( 'list: signed-out visitor has no favorite', false, $row['is_favorite'] ?? null );

	$one = api( 'GET', "/listings/{$listing}" );
	check( 'detail: same media as list', array( $small_json, $big_json ), $one['media'] ?? null );
	check( 'detail: same owner as list', $row['owner'] ?? 'missing', $one['owner'] ?? null );

	wp_set_current_user( $buyer );
	$other = make_listing( $seller, array() );
	$data  = api( 'GET', '/listings' );
	check( 'list: is_favorite true for a saved listing', true, listing_in( $data, $listing )['is_favorite'] ?? null );
	check( 'list: is_favorite false for an unsaved listing', false, listing_in( $data, $other )['is_favorite'] ?? null );
	check( 'list: listing without photos has empty media', array(), listing_in( $data, $other )['media'] ?? null );
	check( 'list: distance search has media too', array(), array_diff( array( 'media', 'owner', 'favorite_count', 'is_favorite' ), array_keys( (array) listing_in( api( 'GET', '/listings', array( 'lat' => '10.7769', 'lng' => '106.7009' ) ), $listing ) ) ) );

	wp_set_current_user( $seller );
	check( 'my listings: media', array( $small_json, $big_json ), listing_in( api( 'GET', '/users/me/listings' ), $listing )['media'] ?? null );
	check( 'edit: response has media', array( $small_json, $big_json ), api( 'PATCH', "/listings/{$listing}", array(), array( 'title' => 'Edited' ) )['media'] ?? null );
	check( 'status change: response has media', array( $small_json, $big_json ), api( 'PATCH', "/listings/{$listing}/status", array(), array( 'status' => 'hidden' ) )['media'] ?? null );
	check( 'status change to deleted still answers true', true, api( 'PATCH', "/listings/{$other}/status", array(), array( 'status' => 'deleted' ) ) );

	// 숨긴 글·작성 중인 글은 소유자와 관리자만 본다(기능정의서 9.1, 9.3).
	$drafted = make_listing( $seller, array() );
	wp_update_post( array( 'ID' => $drafted, 'post_status' => 'draft' ) );
	update_post_meta( $drafted, TD_Post_Type::META_STATUS, 'draft' );
	$expired = make_listing( $seller, array() );
	update_post_meta( $expired, TD_Post_Type::META_STATUS, 'expired' );
	$staff = make_user( 'Staff' );
	get_userdata( $staff )->add_cap( 'todaydeal_manage_all_listings' );
	$sees = function ( $user_id, $id ) {
		wp_set_current_user( $user_id );
		return isset( api( 'GET', "/listings/{$id}" )['listing_id'] );
	};
	$lists_hidden = function ( $user_id, $type ) use ( $listing ) {
		wp_set_current_user( $user_id );
		return null !== listing_in( api( 'GET', '/listings', array( 'type' => $type, 'status' => 'hidden' ) ), $listing );
	};
	foreach ( array( 'hidden' => $listing, 'draft' => $drafted ) as $status => $id ) {
		check( "detail: {$status} is not found for a signed-out visitor", false, $sees( 0, $id ) );
		check( "detail: {$status} is not found for another member", false, $sees( $buyer, $id ) );
		check( "detail: {$status} is visible to its owner", true, $sees( $seller, $id ) );
		check( "detail: {$status} is visible to staff", true, $sees( $staff, $id ) );
	}
	check( 'detail: expired stays public', true, $sees( 0, $expired ) );
	check( 'list: status=hidden is empty for a signed-out visitor', false, $lists_hidden( 0, 'sell' ) );
	check( 'list: status=hidden is empty for type=all too', false, $lists_hidden( $buyer, 'all' ) );
	check( 'list: status=hidden works for staff', true, $lists_hidden( $staff, 'sell' ) );

	$new_seller = make_user( 'New' );
	$first      = make_listing( $new_seller, array() );
	check( 'detail: unrated seller', array( 'user_id' => $new_seller, 'nickname' => 'New', 'rating_average' => null, 'review_count' => 0 ), api( 'GET', "/listings/{$first}" )['owner'] ?? null );
	wp_delete_user( $new_seller, $seller );
	check( 'detail: owner is null when the account row is gone', null, api( 'GET', "/listings/{$first}" )['owner'] ?? null );
	wp_delete_post( $first, true );

	// 운영에서는 WooCommerce 가 등록하는 분류. 카테고리 조회까지 쿼리 수에 넣는다.
	if ( ! taxonomy_exists( TD_Taxonomy_Adapter::TAXONOMY ) ) {
		register_taxonomy( TD_Taxonomy_Adapter::TAXONOMY, TD_Post_Type::POST_TYPE );
	}
	$term  = wp_insert_term( 'tdtest ' . wp_generate_password( 6, false ), TD_Taxonomy_Adapter::TAXONOMY )['term_id'];
	$last = 0;
	for ( $i = 0; $i < 20; $i++ ) {
		$owner = make_user( "S{$i}" );
		$last = make_listing( $owner, array( make_photo( $owner, "p{$i}", 900, 900 ) ) );
		wp_set_object_terms( $last, array( $term ), TD_Taxonomy_Adapter::TAXONOMY );
	}
	wp_set_current_user( $buyer );
	check( 'list: category_ids', array( $term ), listing_in( api( 'GET', '/listings' ), $last )['category_ids'] ?? null );
	query_count( 5 ); // 첫 요청에만 생기는 옵션 읽기를 빼기 위해 한 번 버린다.
	$five   = query_count( 5 );
	$twenty = query_count( 20 );
	check( "list: query count does not grow with page size (5: {$five}, 20: {$twenty})", $five, $twenty );
} finally {
	if ( isset( $term ) ) {
		wp_delete_term( $term, TD_Taxonomy_Adapter::TAXONOMY );
	}
	foreach ( $posts as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $users as $id ) {
		wp_delete_user( $id );
	}
}

echo "\n{$passed} passed, {$failures} failed\n";
exit( $failures ? 1 : 0 );
