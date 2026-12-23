<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 공유 미리보기 썸네일 (v0.4.2).
 *
 * 메신저(카카오톡·Zalo·Facebook·Telegram·WhatsApp 등)는 링크의 og:image 를 썸네일로 쓴다.
 * - 거래글: 대표 이미지 → 첫 번째 상품 사진 순으로, 1200×630 JPG 공유용 사본(약 100KB)을 og:image / twitter:image 로 넣는다.
 *   큰 PNG 원본은 메신저가 건너뛰는 경우가 있어서 사본을 쓴다. 글별로 지정한 Rank Math SNS 이미지가 있으면 그것이 우선.
 * - 그 밖의 페이지(홈·목록 등): 이미지가 없고 Rank Math 기본 OG 이미지도 없으면 TodayDeal 기본 공유 이미지(1200×630).
 */
class TD_Social_Image {
	const DEFAULT_FILE = 'assets/og/todaydeal-og.jpg';
	const DEFAULT_W    = 1200;
	const DEFAULT_H    = 630;
	const COPY_META    = '_todaydeal_og_jpg';

	public static function init() {
		foreach ( array( 'facebook', 'twitter' ) as $network ) {
			add_action( "rank_math/opengraph/{$network}/add_images", array( __CLASS__, 'add_listing_image' ), 20 );
			add_action( "rank_math/opengraph/{$network}/add_additional_images", array( __CLASS__, 'add_default_image' ), 20 );
		}
		add_action( 'delete_attachment', array( __CLASS__, 'delete_copy' ) );
	}

	/** 거래글의 첫 번째 상품 사진(첨부 ID, 없으면 0). */
	public static function listing_image_id( $post_id ) {
		$ids = json_decode( (string) get_post_meta( $post_id, TD_Post_Type::META_MEDIA_IDS, true ), true );
		foreach ( (array) $ids as $id ) {
			$id = (int) $id;
			if ( $id && wp_attachment_is_image( $id ) ) {
				return $id;
			}
		}
		return 0;
	}

	/**
	 * 공유용 1200×630 JPG 사본 [url, w, h]. 처음 한 번만 만들고 첨부 메타에 기록한다. 만들 수 없으면 null.
	 */
	public static function og_jpeg( $id ) {
		$uploads = wp_get_upload_dir();
		$rel     = (string) get_post_meta( $id, self::COPY_META, true );
		if ( $rel && file_exists( trailingslashit( $uploads['basedir'] ) . $rel ) ) {
			return array( trailingslashit( $uploads['baseurl'] ) . $rel, self::DEFAULT_W, self::DEFAULT_H );
		}
		$file = get_attached_file( $id );
		if ( ! $file || ! file_exists( $file ) ) {
			return null;
		}
		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return null;
		}
		$size = $editor->get_size();
		if ( empty( $size['width'] ) || $size['width'] < 300 ) {
			return null;
		}
		$editor->resize( self::DEFAULT_W, self::DEFAULT_H, true );
		$editor->set_quality( 82 );
		$dest  = preg_replace( '/\.[^.\/]+$/', '', $file ) . '-og.jpg';
		$saved = $editor->save( $dest, 'image/jpeg' );
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) ) {
			return null;
		}
		$rel = ltrim( str_replace( wp_normalize_path( $uploads['basedir'] ), '', wp_normalize_path( $saved['path'] ) ), '/' );
		update_post_meta( $id, self::COPY_META, $rel );
		return array( trailingslashit( $uploads['baseurl'] ) . $rel, (int) $saved['width'], (int) $saved['height'] );
	}

	/** 첨부 삭제 시 공유용 사본도 삭제. */
	public static function delete_copy( $id ) {
		$rel = (string) get_post_meta( $id, self::COPY_META, true );
		if ( $rel ) {
			wp_delete_file( trailingslashit( wp_get_upload_dir()['basedir'] ) . $rel );
		}
	}

	public static function default_url() {
		return file_exists( TODAYDEAL_PLUGIN_DIR . self::DEFAULT_FILE ) ? TODAYDEAL_PLUGIN_URL . self::DEFAULT_FILE : '';
	}

	/**
	 * 거래글: Rank Math 이미지 단계 시작 전에 공유용 사본을 먼저 넣는다.
	 *
	 * @param \RankMath\OpenGraph\Image $image
	 */
	public static function add_listing_image( $image ) {
		if ( ! is_object( $image ) || ! method_exists( $image, 'has_images' ) || $image->has_images() || ! is_singular( TD_Post_Type::POST_TYPE ) ) {
			return;
		}
		$post_id = get_queried_object_id();
		if ( get_post_meta( $post_id, 'rank_math_facebook_image_id', true ) || get_post_meta( $post_id, 'rank_math_twitter_image_id', true ) ) {
			return; // 글별로 직접 지정한 SNS 이미지 우선
		}
		$id = (int) get_post_thumbnail_id( $post_id );
		$id = $id ? $id : self::listing_image_id( $post_id );
		if ( ! $id ) {
			return;
		}
		$src = self::og_jpeg( $id );
		$src = $src ? $src : wp_get_attachment_image_src( $id, 'large' );
		if ( $src ) {
			$image->add_image( array(
				'url'    => $src[0],
				'width'  => (int) $src[1],
				'height' => (int) $src[2],
				'type'   => '.jpg' === substr( $src[0], -4 ) ? 'image/jpeg' : (string) get_post_mime_type( $id ),
				'alt'    => get_the_title( $post_id ),
			) );
		}
	}

	/**
	 * 이미지가 하나도 없는 페이지(홈·목록 등)에 기본 공유 이미지.
	 *
	 * @param \RankMath\OpenGraph\Image $image
	 */
	public static function add_default_image( $image ) {
		if ( ! is_object( $image ) || ! method_exists( $image, 'has_images' ) || $image->has_images() ) {
			return;
		}
		$titles = (array) get_option( 'rank_math_titles', array() );
		if ( ! empty( $titles['open_graph_image_id'] ) ) {
			return; // Rank Math 기본 OG 이미지가 설정되어 있으면 그쪽
		}
		$url = self::default_url();
		if ( $url ) {
			$image->add_image( array(
				'url'    => $url,
				'width'  => self::DEFAULT_W,
				'height' => self::DEFAULT_H,
				'type'   => 'image/jpeg',
				'alt'    => get_bloginfo( 'name' ),
			) );
		}
	}
}
