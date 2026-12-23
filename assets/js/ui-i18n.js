/**
 * TodayDeal 화면 문구 번역 — 브라우저 쪽 (v0.6.0, 다국어 4단계). class-td-ui-i18n.php 참고.
 * 서버가 화면 문구까지 번역해 보낸 언어 주소 페이지에서만 실린다.
 * 스크립트가 나중에 그리는 문구(채팅·약속잡기·알림 창·상단 대화 알림)와 확인 창(confirm/alert)을
 * 서버와 같은 사전(window.tdUiI18n)으로 바꾼다. 사전에 없는 문구는 그대로 둔다.
 * .notranslate / .td-ugc / translate="no" 안(대화 내용, 닉네임, 거래글 내용)은 건드리지 않는다. 시스템 안내 메시지는 번역한다.
 */
( function () {
	var cfg = window.tdUiI18n;
	var detect = window.tdLangDetect;
	if ( ! cfg || ! detect || ! detect.server ) {
		return;
	}
	var dict = cfg.d || {};
	var pats = ( cfg.p || [] ).map( function ( p ) {
		var names = [];
		var re = p[ 0 ].split( /(\{[a-e]\}|\{\d+\})/ ).map( function ( part ) {
			var m = part.match( /^\{([a-e]|\d+)\}$/ );
			if ( m ) {
				names.push( m[ 1 ] );
				return /\d/.test( m[ 1 ] ) ? '(\\d+)' : '(.+?)';
			}
			return part.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
		} ).join( '' );
		return { re: new RegExp( '^' + re + '$' ), names: names, out: p[ 1 ] };
	} );
	var HANGUL = /[\uAC00-\uD7A3]/;
	var ATTRS = [ 'placeholder', 'aria-label', 'title', 'alt' ];
	var SKIP = '.notranslate,.td-ugc,[translate="no"],script,style,textarea,.td-msg:not(.is-system) .td-msg-text,.td-ab-msg';

	function norm( s ) {
		return String( s ).replace( /[\s\u00a0]+/g, ' ' ).trim().replace( /\s*·$/, '' ).trim();
	}
	function fill( tpl, map ) {
		return tpl.replace( /\{([a-e]|\d+)\}/g, function ( all, k ) {
			return Object.prototype.hasOwnProperty.call( map, k ) ? map[ k ] : all;
		} );
	}
	/** 정리된 원문 → 번역 (없으면 null). */
	function lookup( text ) {
		if ( ! text || ! HANGUL.test( text ) ) {
			return null;
		}
		if ( Object.prototype.hasOwnProperty.call( dict, text ) ) {
			return dict[ text ];
		}
		var nums = [];
		var key = text.replace( /\d+/g, function ( n ) {
			nums.push( n );
			return '{' + ( nums.length - 1 ) + '}';
		} );
		if ( nums.length && Object.prototype.hasOwnProperty.call( dict, key ) ) {
			return fill( dict[ key ], nums );
		}
		for ( var i = 0; i < pats.length; i++ ) {
			var m = text.match( pats[ i ].re );
			if ( m ) {
				var map = {};
				pats[ i ].names.forEach( function ( n, j ) {
					map[ n ] = m[ j + 1 ];
				} );
				return fill( pats[ i ].out, map );
			}
		}
		return null;
	}
	function t( s ) {
		var v = lookup( norm( s ) );
		return null === v ? s : v;
	}
	window.tdT = t;

	function skipped( node ) {
		var elm = node.nodeType === 1 ? node : node.parentElement;
		return ! elm || !! elm.closest( SKIP );
	}
	function translateText( node ) {
		var raw = node.nodeValue;
		if ( ! raw || ! HANGUL.test( raw ) || skipped( node ) ) {
			return;
		}
		var v = lookup( norm( raw ) );
		if ( null !== v ) {
			var lead = raw.match( /^[\s\u00a0]*/ )[ 0 ];
			var trail = raw.match( /[\s\u00a0]*$/ )[ 0 ];
			node.nodeValue = lead + v + trail;
		}
	}
	function translateAttrs( elm ) {
		if ( elm.closest( SKIP ) ) {
			return;
		}
		ATTRS.forEach( function ( a ) {
			var raw = elm.getAttribute( a );
			if ( raw && HANGUL.test( raw ) ) {
				var v = lookup( norm( raw ) );
				if ( null !== v ) {
					elm.setAttribute( a, v );
				}
			}
		} );
		if ( elm.tagName === 'INPUT' && /^(submit|button|reset)$/i.test( elm.type ) && HANGUL.test( elm.value ) ) {
			elm.value = t( elm.value );
		}
	}
	function walk( root ) {
		if ( root.nodeType === 3 ) {
			translateText( root );
			return;
		}
		if ( root.nodeType !== 1 || root.closest( SKIP ) ) {
			return;
		}
		translateAttrs( root );
		root.querySelectorAll( '[placeholder],[aria-label],[title],[alt],input[type=submit],input[type=button]' ).forEach( translateAttrs );
		var tw = document.createTreeWalker( root, NodeFilter.SHOW_TEXT );
		var n;
		var list = [];
		while ( ( n = tw.nextNode() ) ) {
			list.push( n );
		}
		list.forEach( translateText );
	}

	// 확인 창·알림 창 문구
	[ 'confirm', 'alert', 'prompt' ].forEach( function ( fn ) {
		var orig = window[ fn ];
		if ( typeof orig === 'function' ) {
			window[ fn ] = function ( msg ) {
				var args = Array.prototype.slice.call( arguments );
				if ( typeof msg === 'string' ) {
					args[ 0 ] = t( msg );
				}
				return orig.apply( window, args );
			};
		}
	} );

	function start() {
		walk( document.body );
		new MutationObserver( function ( list ) {
			list.forEach( function ( m ) {
				if ( m.type === 'characterData' ) {
					translateText( m.target );
				} else if ( m.type === 'attributes' ) {
					translateAttrs( m.target );
				} else {
					m.addedNodes.forEach( walk );
				}
			} );
		} ).observe( document.body, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ATTRS } );
	}
	if ( document.body ) {
		start();
	} else {
		document.addEventListener( 'DOMContentLoaded', start );
	}
}() );
