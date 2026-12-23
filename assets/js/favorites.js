/**
 * 즐겨찾기(♡) 토글 — 카드의 하트 버튼을 눌러 담기/빼기.
 *
 * 마크업: <button data-td-fav="listing|dealer" data-td-fav-id="123">
 * 응답: { data: { active: bool, count: int } }
 */
( function () {
	'use strict';

	var cfg = window.tdFav || null;
	if ( ! cfg ) {
		return;
	}

	function labelFor( count ) {
		return '즐겨찾기 ' + count + ' · Yêu thích';
	}

	function paint( button, active, count ) {
		button.classList.toggle( 'is-on', !! active );
		button.setAttribute( 'aria-pressed', active ? 'true' : 'false' );
		var badge = button.querySelector( '.td-fav-count' );
		if ( badge ) {
			badge.textContent = count;
		}
		if ( count !== null ) {
			button.setAttribute( 'aria-label', labelFor( count ) );
		}
	}

	function toLogin() {
		window.location.href = cfg.loginUrl + ( cfg.loginUrl.indexOf( '?' ) === -1 ? '?' : '&' ) + 'redirect_to=' + encodeURIComponent( window.location.href );
	}

	function send( button ) {
		var type = button.getAttribute( 'data-td-fav' );
		var id = parseInt( button.getAttribute( 'data-td-fav-id' ), 10 ) || 0;
		if ( ! type || ! id ) {
			return Promise.resolve( null );
		}
		return window
			.fetch( cfg.endpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': cfg.nonce,
				},
				body: JSON.stringify( { type: type, id: id } ),
			} )
			.then( function ( res ) {
				return res.json().then( function ( body ) {
					if ( res.status === 401 ) {
						var err = new Error( 'auth' );
						err.auth = true;
						throw err;
					}
					if ( ! res.ok || ! body || ! body.data ) {
						throw new Error( ( body && body.error && body.error.message ) || 'fail' );
					}
					return body.data;
				} );
			} );
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '[data-td-fav]' ) : null;
		if ( ! button ) {
			return;
		}
		// 카드 링크 안에 있거나 근처에 있어도 이동하지 않는다.
		event.preventDefault();
		event.stopPropagation();

		if ( ! cfg.loggedIn ) {
			toLogin();
			return;
		}
		if ( button.classList.contains( 'is-busy' ) ) {
			return;
		}
		// 낙관적 표시: 먼저 상태를 뒤집고, 서버 값으로 맞춘다.
		var badge = button.querySelector( '.td-fav-count' );
		var wasOn = button.classList.contains( 'is-on' );
		var prevCount = badge ? parseInt( badge.textContent.replace( /[^\d]/g, '' ), 10 ) || 0 : 0;
		paint( button, ! wasOn, Math.max( 0, prevCount + ( wasOn ? -1 : 1 ) ) );
		button.classList.add( 'is-busy' );

		send( button )
			.then( function ( data ) {
				if ( data ) {
					paint( button, data.active, data.count );
				}
			} )
			.catch( function ( error ) {
				if ( error && error.auth ) {
					toLogin();
					return;
				}
				paint( button, wasOn, prevCount );
			} )
			.then( function () {
				button.classList.remove( 'is-busy' );
			} );
	} );
} )();
