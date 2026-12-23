<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 거래글 REST 응답에 앱 화면이 바로 쓰는 값을 붙인다: 사진 주소, 판매자 요약, 즐겨찾기.
 *
 * TD_Listings::to_response() 는 웹 템플릿·SEO·채팅도 쓰므로 그대로 두고, REST 응답에만 붙인다.
 * 한 페이지에 필요한 사진·회원·즐겨찾기를 먼저 한 번에 읽어 글 수만큼 쿼리가 늘지 않게 한다.
 */
class TD_Listing_Extras {

	/** 목록 카드용 축소본. 이 크기가 없는 작은 사진은 원본 주소가 나간다. */
	const THUMB_SIZE = 'medium_large';

	public static function add_to_one( array $listing, $viewer_user_id ) {
		return self::add_to_list( array( $listing ), $viewer_user_id )[0];
	}

	/**
	 * @param array[] $listings TD_Listings::to_response() 결과 목록.
	 */
	public static function add_to_list( array $listings, $viewer_user_id ) {
		if ( ! $listings ) {
			return $listings;
		}

		$listing_ids = array_column( $listings, 'listing_id' );
		$media_ids   = array();
		foreach ( $listings as $listing ) {
			$media_ids = array_merge( $media_ids, $listing['media_ids'], ...array_column( $listing['items'], 'media_ids' ) );
		}
		_prime_post_caches( array_unique( $media_ids ), false, true );
		cache_users( array_unique( array_column( $listings, 'owner_user_id' ) ) );
		TD_Favorites::prime( TD_Favorites::LISTING, $listing_ids );

		foreach ( $listings as &$listing ) {
			$listing['media'] = self::media( $listing['media_ids'] );
			foreach ( $listing['items'] as &$item ) {
				$item['media'] = self::media( $item['media_ids'] );
			}
			unset( $item );
			$listing['owner']          = TD_Users::owner_summary( $listing['owner_user_id'] );
			$listing['favorite_count'] = TD_Favorites::count( TD_Favorites::LISTING, $listing['listing_id'] );
			$listing['is_favorite']    = TD_Favorites::is_favorite( $viewer_user_id, TD_Favorites::LISTING, $listing['listing_id'] );
		}
		unset( $listing );

		return $listings;
	}

	/** 순서를 지키고, 지워진 사진은 뺀다. */
	private static function media( array $media_ids ) {
		$media = array();
		foreach ( $media_ids as $id ) {
			$url = wp_get_attachment_url( $id );
			if ( ! $url ) {
				continue;
			}
			$meta    = wp_get_attachment_metadata( $id );
			$media[] = array(
				'id'        => $id,
				'url'       => $url,
				'thumb_url' => wp_get_attachment_image_url( $id, self::THUMB_SIZE ) ?: $url,
				'width'     => $meta['width'] ?? null,
				'height'    => $meta['height'] ?? null,
			);
		}
		return $media;
	}
}
