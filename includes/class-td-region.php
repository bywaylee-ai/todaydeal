<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 접속 위치 기반 지역 설정.
 *
 * 1) 첫 방문 지역 자동 설정: 브라우저 위치(Geolocation API)로 PLACE_PRESETS의
 *    도시(호치민·나트랑·하노이·다낭) 중 가장 가까운 곳을 `td_city` 쿠키에 저장한다.
 *    목록 화면은 URL에 city가 없을 때 이 쿠키를 기본 지역으로 쓴다.
 *    - URL에 city가 있으면(지역 선택 변경) 쿠키를 그 값으로 갱신한다. "전체 지역"은 `all`.
 *    - 위치 권한을 거부하면 `all`로 저장해 다시 묻지 않는다.
 *
 * 2) 로그인 사용자 프로필 위치: 위치가 확인될 때마다(탭 세션당 10분 간격)
 *    좌표를 POST /todaydeal/v1/users/me/location 으로 보내 프로필의
 *    국가·도시를 갱신한다. 주요도시 반경(MAJOR_CITY_RADIUS_KM) 안이면 그
 *    도시, 아니면 역지오코딩한 국가명 + 도시 "기타". 좌표 자체는 저장하지 않는다.
 */
class TD_Region {

	const COOKIE               = 'td_city';
	const OTHER_CITY           = '기타';
	const MAJOR_CITY_RADIUS_KM = 50;
	const CHECK_INTERVAL_MS    = 600000; // 로그인 사용자 위치 재확인 간격(10분)

	const META_COUNTRY_NAME     = '_todaydeal_country_name';
	const META_LOCATION_UPDATED = '_todaydeal_location_updated';

	public static function init() {
		add_action( 'wp_footer', array( __CLASS__, 'print_script' ), 20 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'profile_section' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile_section' ) );
	}

	/* ---------------------------------------------------------------
	 * 위치 판정
	 * ------------------------------------------------------------- */

	/** 하버사인 거리(km). */
	public static function distance_km( $lat1, $lng1, $lat2, $lng2 ) {
		$d_lat = deg2rad( $lat2 - $lat1 );
		$d_lng = deg2rad( $lng2 - $lng1 );
		$h     = sin( $d_lat / 2 ) ** 2 + cos( deg2rad( $lat1 ) ) * cos( deg2rad( $lat2 ) ) * sin( $d_lng / 2 ) ** 2;
		return 12742 * asin( min( 1, sqrt( $h ) ) );
	}

	/** 가장 가까운 주요도시. @return array{key: string, km: float}|null */
	public static function nearest_city( $lat, $lng ) {
		$best = null;
		foreach ( TD_Listings::PLACE_PRESETS as $key => $preset ) {
			if ( empty( $preset['center'] ) ) {
				continue;
			}
			$km = self::distance_km( $lat, $lng, $preset['center'][0], $preset['center'][1] );
			if ( ! $best || $km < $best['km'] ) {
				$best = array( 'key' => $key, 'km' => $km );
			}
		}
		return $best;
	}

	/**
	 * 좌표 → 프로필 위치. 주요도시 반경 안이면 그 도시, 아니면 국가명 + "기타".
	 *
	 * @return array{country: string, country_name: string, city: string, city_key: string}|WP_Error
	 */
	public static function resolve( $lat, $lng ) {
		$nearest = self::nearest_city( $lat, $lng );
		if ( $nearest && $nearest['km'] <= self::MAJOR_CITY_RADIUS_KM ) {
			$preset = TD_Listings::PLACE_PRESETS[ $nearest['key'] ];
			return array(
				'country'      => $preset['country'],
				'country_name' => self::country_name( $preset['country'] ),
				'city'         => $preset['city'],
				'city_key'     => $nearest['key'],
			);
		}

		$country = self::reverse_country( $lat, $lng );
		if ( is_wp_error( $country ) ) {
			return $country;
		}
		return array(
			'country'      => $country['code'],
			'country_name' => $country['name'],
			'city'         => self::OTHER_CITY,
			'city_key'     => '',
		);
	}

	/** 국가 코드 → 한국어 국가명(intl이 있으면 사용). */
	public static function country_name( $code ) {
		$code = strtoupper( (string) $code );
		$known = array( 'VN' => '베트남', 'KR' => '대한민국' );
		if ( isset( $known[ $code ] ) ) {
			return $known[ $code ];
		}
		if ( $code && class_exists( 'Locale' ) ) {
			$name = Locale::getDisplayRegion( '-' . $code, 'ko' );
			if ( $name && $name !== $code ) {
				return $name;
			}
		}
		return $code;
	}

	/**
	 * 좌표의 국가(OpenStreetMap Nominatim 역지오코딩, 한국어).
	 * 좌표를 소수 1자리(약 11km)로 묶어 30일 캐시한다.
	 *
	 * @return array{code: string, name: string}|WP_Error
	 */
	private static function reverse_country( $lat, $lng ) {
		$cache_key = 'td_geo_' . md5( round( $lat, 1 ) . ',' . round( $lng, 1 ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$url = add_query_arg( array(
			'format'          => 'jsonv2',
			'lat'             => $lat,
			'lon'             => $lng,
			'zoom'            => 3,
			'accept-language' => 'ko',
		), 'https://nominatim.openstreetmap.org/reverse' );
		$response = wp_remote_get( $url, array(
			'timeout' => 8,
			'headers' => array( 'User-Agent' => 'TodayDeal/' . TODAYDEAL_VERSION . ' (' . home_url() . ')' ),
		) );
		$body = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		$code = strtoupper( (string) ( $body['address']['country_code'] ?? '' ) );
		if ( ! $code ) {
			return TD_Response::error( 'GEOCODE_FAILED', '위치의 국가를 확인하지 못했습니다.' );
		}

		$country = array(
			'code' => $code,
			'name' => sanitize_text_field( $body['address']['country'] ?? '' ) ?: self::country_name( $code ),
		);
		set_transient( $cache_key, $country, 30 * DAY_IN_SECONDS );
		return $country;
	}

	/* ---------------------------------------------------------------
	 * REST: POST /users/me/location
	 * ------------------------------------------------------------- */

	public static function register_routes() {
		register_rest_route( 'todaydeal/v1', '/users/me/location', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest_update_location' ),
			'permission_callback' => function () {
				return is_user_logged_in() ? true : TD_Response::error( 'AUTHENTICATION_REQUIRED', '로그인이 필요합니다.' );
			},
			'args'                => array(
				'latitude'  => array( 'required' => true, 'type' => 'number', 'minimum' => -90, 'maximum' => 90 ),
				'longitude' => array( 'required' => true, 'type' => 'number', 'minimum' => -180, 'maximum' => 180 ),
			),
		) );
	}

	public static function rest_update_location( WP_REST_Request $request ) {
		$user_id = get_current_user_id();
		$limited = TD_Rate_Limiter::check( 'user_location', $user_id, 10, HOUR_IN_SECONDS );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		$location = self::resolve( (float) $request['latitude'], (float) $request['longitude'] );
		if ( is_wp_error( $location ) ) {
			return $location;
		}

		$changed = get_user_meta( $user_id, TD_Users::META_CITY, true ) !== $location['city']
			|| get_user_meta( $user_id, TD_Users::META_COUNTRY, true ) !== $location['country'];
		if ( $changed ) {
			update_user_meta( $user_id, TD_Users::META_COUNTRY, $location['country'] );
			update_user_meta( $user_id, TD_Users::META_CITY, $location['city'] );
		}
		update_user_meta( $user_id, self::META_COUNTRY_NAME, $location['country_name'] );
		update_user_meta( $user_id, self::META_LOCATION_UPDATED, gmdate( 'Y-m-d\TH:i:s\Z' ) );

		return TD_Response::success( array_merge( $location, array( 'changed' => $changed ) ) );
	}

	/* ---------------------------------------------------------------
	 * wp-admin 프로필 표시
	 * ------------------------------------------------------------- */

	public static function profile_section( WP_User $user ) {
		$country = get_user_meta( $user->ID, TD_Users::META_COUNTRY, true );
		$name    = get_user_meta( $user->ID, self::META_COUNTRY_NAME, true ) ?: ( $country ? self::country_name( $country ) : '' );
		$city    = get_user_meta( $user->ID, TD_Users::META_CITY, true );
		$updated = get_user_meta( $user->ID, self::META_LOCATION_UPDATED, true );
		?>
		<h2>TodayDeal 위치</h2>
		<table class="form-table" role="presentation">
			<tr><th>국가</th><td><?php echo esc_html( $name ?: '—' ); ?><?php echo $country ? ' (' . esc_html( $country ) . ')' : ''; ?></td></tr>
			<tr><th>도시</th><td><?php echo esc_html( $city ?: '—' ); ?></td></tr>
			<tr><th>마지막 위치 확인</th><td><?php echo $updated ? esc_html( wp_date( 'Y-m-d H:i', strtotime( $updated ) ) ) : '—'; ?>
				<p class="description">로그인한 상태로 사이트에 접속해 위치가 확인되면 자동으로 갱신됩니다. 주요도시(호치민·나트랑·하노이·다낭) <?php echo (int) self::MAJOR_CITY_RADIUS_KM; ?>km 밖이면 도시는 "<?php echo esc_html( self::OTHER_CITY ); ?>"입니다.</p>
			</td></tr>
		</table>
		<?php
	}

	/* ---------------------------------------------------------------
	 * 프런트엔드 스크립트
	 * ------------------------------------------------------------- */

	public static function print_script() {
		$cities = array();
		foreach ( TD_Listings::PLACE_PRESETS as $key => $preset ) {
			if ( ! empty( $preset['center'] ) ) {
				$cities[ $key ] = array_map( 'floatval', $preset['center'] );
			}
		}
		$config = array(
			'cookie'   => self::COOKIE,
			'cities'   => $cities,
			'isList'   => is_post_type_archive( TD_Post_Type::POST_TYPE ) || TD_Frontend_Views::is_listings_page(),
			'interval' => self::CHECK_INTERVAL_MS,
		);
		if ( is_user_logged_in() ) {
			$config['endpoint'] = esc_url_raw( rest_url( 'todaydeal/v1/users/me/location' ) );
			$config['nonce']    = wp_create_nonce( 'wp_rest' );
		}
		?>
		<script id="td-region-detect">
		(function(cfg){
			var NAME = cfg.cookie;
			function getCookie(){
				var m = document.cookie.match(new RegExp('(?:^|; )' + NAME + '=([^;]*)'));
				return m ? decodeURIComponent(m[1]) : '';
			}
			function setCookie(v){
				document.cookie = NAME + '=' + encodeURIComponent(v) + '; path=/; max-age=31536000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
			}
			var params = new URLSearchParams(location.search);
			if (params.has('city')) { setCookie(params.get('city') || 'all'); }

			// 로그인 사용자는 탭 세션당 cfg.interval마다 위치를 다시 확인해 프로필을 갱신한다.
			var needCookie = !getCookie();
			var needProfile = false;
			if (cfg.endpoint) {
				try {
					var last = +sessionStorage.getItem('td_loc_at') || 0;
					needProfile = Date.now() - last > cfg.interval;
				} catch (e) { needProfile = true; }
			}
			if ((!needCookie && !needProfile) || !navigator.geolocation) { return; }
			if (needProfile) { try { sessionStorage.setItem('td_loc_at', String(Date.now())); } catch (e) {} }

			function rad(d){ return d * Math.PI / 180; }
			function distance(a, b){ // 하버사인 거리(km)
				var dLat = rad(b[0] - a[0]), dLng = rad(b[1] - a[1]);
				var h = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(rad(a[0])) * Math.cos(rad(b[0])) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
				return 12742 * Math.asin(Math.sqrt(h));
			}
			navigator.geolocation.getCurrentPosition(function(pos){
				var here = [pos.coords.latitude, pos.coords.longitude];
				if (needProfile) {
					fetch(cfg.endpoint, {
						method: 'POST',
						credentials: 'same-origin',
						headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
						body: JSON.stringify({ latitude: here[0], longitude: here[1] })
					}).catch(function(){});
				}
				if (needCookie && !getCookie()) {
					var best = '', bestKm = Infinity;
					Object.keys(cfg.cities).forEach(function(key){
						var km = distance(here, cfg.cities[key]);
						if (km < bestKm) { bestKm = km; best = key; }
					});
					if (best) {
						setCookie(best);
						if (cfg.isList && !params.has('city')) { location.reload(); }
					}
				}
			}, function(err){
				// 권한 거부는 기억해 매번 묻지 않는다. 시간 초과 등은 다음 방문에 다시 시도.
				if (err && err.code === 1 && needCookie) { setCookie('all'); }
			}, { enableHighAccuracy: false, timeout: 15000, maximumAge: 300000 });
		})(<?php echo wp_json_encode( $config ); ?>);
		</script>
		<?php
	}
}
