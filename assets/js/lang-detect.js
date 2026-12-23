/**
 * TodayDeal 방문자 화면 언어 감지 (v0.4.3) — class-td-lang-detect.php 참고.
 * <head>에서 GTranslate보다 먼저 실행돼 GTranslate 자체 감지를 끄고,
 * 처음 방문 때 한 번 언어를 골라 GTranslate 언어 버튼을 눌러 준다.
 * v0.13.0: 기본 주소(언어 코드 없음)는 베트남어, 원문 한국어는 /ko/. 방문자 언어가 베트남어가 아니면
 *   그 언어 주소(/ko/ /en/ /ru/)로 이동하고, 언어별 주소가 없는 페이지는 GTranslate 로 그 언어를 보여 준다.
 * v0.5.0: 언어별 주소(/ko/ /en/ /ru/)에서는 주소 언어가 항상 우선하고,
 * 언어 버튼을 누르면 (거래글·목록·홈이면) 그 언어 주소로 이동한다.
 * v0.6.0: 서버가 화면 문구까지 번역한 페이지(cfg.server)에서는 GTranslate 번역을 켜지 않는다.
 *   언어를 직접 고르면(GTranslate·TodayDeal 언어 버튼) 로그인 회원의 사용 언어도 바꾼다.
 *   처음 방문 때 고른 언어에 언어별 주소가 있으면 GTranslate 대신 그 주소로 이동한다.
 * v0.13.1: 베트남어로 보는 화면이 원문 + GTranslate 로 나갈 때, 한국어가 베트남어로 번역되면서
 *   베트남어 병기와 겹쳐 "베트남어 + 베트남어"가 되지 않게 한다 (dedupeVi). 한국어·영어·러시아어 화면의 병기는 그대로.
 */
( function () {
	var cfg = window.tdLangDetect;
	if ( ! cfg || ! window.localStorage ) {
		return;
	}
	var INIT_KEY = 'td_lang_init';
	var ls = window.localStorage;

	function setCookie( lang ) {
		document.cookie = cfg.cookie + '=' + lang + ';path=/;max-age=31536000;SameSite=Lax' + ( location.protocol === 'https:' ? ';Secure' : '' );
	}
	function getCookie() {
		var m = document.cookie.match( new RegExp( '(?:^|;\\s*)' + cfg.cookie + '=([^;]+)' ) );
		return m ? norm( decodeURIComponent( m[ 1 ] ) ) : '';
	}
	function norm( code ) {
		code = String( code || '' ).toLowerCase().slice( 0, 2 );
		return cfg.langs.indexOf( code ) > -1 ? code : '';
	}
	/** 방문자가 GTranslate에서 이미 고른 화면 언어 (없으면 ''). */
	function storedLang() {
		try {
			var s = JSON.parse( ls.getItem( '__GT_TRANSLATE_LANGS' ) );
			return s && typeof s.tgtLang === 'string' ? norm( s.tgtLang ) : '';
		} catch ( e ) {
			return '';
		}
	}
	function pick() {
		if ( norm( cfg.profile ) ) {
			return norm( cfg.profile );
		}
		var list = ( navigator.languages && navigator.languages.length ) ? navigator.languages : ( navigator.language ? [ navigator.language ] : [] );
		for ( var i = 0; i < list.length; i++ ) {
			if ( norm( list[ i ] ) ) {
				return norm( list[ i ] );
			}
		}
		return list.length ? cfg.unsupported : cfg.unknown;
	}

	/** GTranslate 가 지금 보여주는 언어 (googtrans 쿠키, 없으면 원문). */
	function gtLang() {
		var m = document.cookie.match( /(?:^|;\s*)googtrans=\/[^/]*\/([^;]+)/ );
		return m ? norm( decodeURIComponent( m[ 1 ] ) ) : cfg.source;
	}
	// 기본 언어(언어 코드 없는 주소의 언어, 베트남어)와 지금 주소의 언어.
	var base = norm( cfg.base ) || cfg.source;
	var urlLang = norm( cfg.urlLang ) || base;
	var auto = false;
	function switchTo( lang ) {
		var tries = 0;
		var timer = setInterval( function () {
			var a = document.querySelector( 'a[data-gt-lang="' + lang + '"]' );
			if ( a || ++tries > 60 ) {
				clearInterval( timer );
				if ( a ) {
					// 아직 안 불러온 국기 이미지를 먼저 채운다 (안 그러면 GTranslate 가 현재 국기를 src="null" 로 바꿈).
					document.querySelectorAll( 'img[data-gt-lazy-src]:not([src])' ).forEach( function ( img ) {
						img.setAttribute( 'src', img.getAttribute( 'data-gt-lazy-src' ) );
					} );
					auto = true;
					a.click();
					auto = false;
				}
			}
		}, 250 );
	}

	/** 로그인 회원이 직접 고른 언어를 프로필 사용 언어로 저장 (채팅 번역·알림 메일 언어). */
	function saveProfile( lang ) {
		if ( ! cfg.me || ! cfg.nonce || ! lang || lang === norm( cfg.profile ) || ! window.fetch ) {
			return;
		}
		cfg.profile = lang;
		fetch( cfg.me, {
			method: 'PATCH',
			credentials: 'same-origin',
			keepalive: true,
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: JSON.stringify( { language: lang } )
		} ).catch( function () {} );
	}

	// 방문자가 언어 버튼을 누르면 화면 언어 쿠키 갱신 (회원 언어 자동 설정에 사용),
	// 언어별 주소가 있는 페이지면 그 언어 주소로 이동.
	document.addEventListener( 'click', function ( e ) {
		var a = e.target && e.target.closest ? e.target.closest( 'a[data-gt-lang],a[data-td-lang]' ) : null;
		var lang = a ? norm( a.getAttribute( 'data-gt-lang' ) || a.getAttribute( 'data-td-lang' ) ) : '';
		if ( ! lang ) {
			return;
		}
		setCookie( lang );
		if ( ! auto ) {
			saveProfile( lang );
		}
		if ( a.hasAttribute( 'data-td-lang' ) ) {
			return; // TodayDeal 버튼은 일반 링크 — 그 언어 주소로 그대로 이동.
		}
		if ( ! auto && cfg.alternates && cfg.alternates[ lang ] && lang !== urlLang ) {
			setTimeout( function () {
				location.href = cfg.alternates[ lang ] + location.search + location.hash;
			}, 50 );
		} else if ( ! auto && viOn && lang !== 'vi' ) {
			// 베트남어 중복 정리로 한국어 쪽을 뺀 화면이므로, 다른 언어로 바꿀 때는 원문을 다시 받아 온다.
			setTimeout( function () {
				location.reload();
			}, 50 );
		}
	}, true );

	// GTranslate 자체 감지는 끄고 TodayDeal 규칙을 쓴다.
	ls.setItem( 'gt_autoswitch', '1' );

	var isBot = /bot|spider|slurp|crawl|facebook|preview/i.test( navigator.userAgent );

	/** GTranslate 가 기억한 화면 번역을 지운다 (쿠키 + localStorage) — 서버가 준 화면을 그대로 보여 줄 때. */
	function clearGt() {
		[ '', ';domain=' + location.hostname, ';domain=.' + location.hostname.replace( /^www\./, '' ) ].forEach( function ( d ) {
			document.cookie = 'googtrans=;path=/;expires=Thu, 01 Jan 1970 00:00:00 GMT' + d;
		} );
		ls.removeItem( '__GT_TRANSLATE_LANGS' );
	}

	/**
	 * v0.13.1: 베트남어 중복 정리 — 원문(한국어 + 베트남어 병기)을 GTranslate 가 베트남어로 번역하는 화면에서만 켠다.
	 * - 한국어 <span lang="vi">베트남어</span> : 앞의 한국어를 빼고, 손으로 쓴 베트남어만 남긴다 (번역 제외).
	 * - <p>한국어</p><p class="td-vi" lang="vi">베트남어</p> : 한국어 문단을 숨긴다.
	 * - "한국어 · Tiếng Việt" (한 문구 안, 스크립트가 그리는 채팅·알림 문구 포함) : 베트남어 부분만 남긴다.
	 * .notranslate / .td-ugc / translate="no" 안(거래글 내용, 닉네임, 대화 내용)은 건드리지 않는다.
	 */
	var viOn = false;
	function dedupeVi() {
		if ( viOn || ! window.MutationObserver ) {
			return;
		}
		viOn = true;
		var HANGUL = /[\uAC00-\uD7A3]/;
		var MIXED = /^([\s\S]*[\uAC00-\uD7A3][\s\S]*?) · ([^\uAC00-\uD7A3]*[A-Za-z\u00C0-\u1EF9][^\uAC00-\uD7A3]*)$/;
		var ATTRS = [ 'placeholder', 'aria-label', 'title', 'alt' ];
		var PAIR = 'span[lang="vi"],.td-vi[lang="vi"]';
		var SKIP = '.notranslate,.td-ugc,[translate="no"],script,style,textarea,.gtranslate_wrapper,.display-name,.username,.td-msg:not(.is-system) .td-msg-text,.td-ab-msg';
		var PRE = null;
		try {
			PRE = new RegExp( '^[^\\p{L}\\p{N}]+', 'u' );
		} catch ( e ) {}

		/** "한국어 · Tiếng Việt" 의 베트남어 부분 (한국어 앞의 이모지·기호는 붙여 준다). 아니면 ''. */
		function viPart( raw ) {
			var m = String( raw ).replace( /[\s\u00a0]+/g, ' ' ).trim().match( MIXED );
			if ( ! m ) {
				return '';
			}
			var vi = m[ 2 ].trim();
			var pre = PRE ? m[ 1 ].match( PRE ) : null;
			if ( pre && pre[ 0 ].trim() && vi.indexOf( pre[ 0 ].trim() ) !== 0 ) {
				vi = pre[ 0 ].trim() + ' ' + vi;
			}
			return vi;
		}
		function mixedText( node ) {
			var raw = node.nodeValue;
			var par = node.parentElement;
			if ( ! raw || ! par || ! HANGUL.test( raw ) || par.closest( SKIP ) ) {
				return;
			}
			var vi = viPart( raw );
			if ( ! vi ) {
				return;
			}
			var lead = raw.match( /^[\s\u00a0]*/ )[ 0 ];
			var trail = raw.match( /[\s\u00a0]*$/ )[ 0 ];
			if ( /^(OPTION|TITLE)$/.test( par.tagName ) ) {
				node.nodeValue = lead + vi + trail; // 안에 태그를 둘 수 없는 자리
				return;
			}
			var span = document.createElement( 'span' );
			span.className = 'notranslate';
			span.setAttribute( 'lang', 'vi' );
			span.textContent = vi;
			var frag = document.createDocumentFragment();
			if ( lead ) {
				frag.appendChild( document.createTextNode( lead ) );
			}
			frag.appendChild( span );
			if ( trail ) {
				frag.appendChild( document.createTextNode( trail ) );
			}
			par.replaceChild( frag, node );
		}
		function mixedAttrs( elm ) {
			if ( elm.closest( SKIP ) ) {
				return;
			}
			ATTRS.forEach( function ( a ) {
				var raw = elm.getAttribute( a );
				var vi = raw && HANGUL.test( raw ) ? viPart( raw ) : '';
				if ( vi ) {
					elm.setAttribute( a, vi );
				}
			} );
		}
		function pair( elm ) {
			if ( elm.closest( SKIP ) ) {
				return; // 이미 정리했거나 번역 제외 영역
			}
			var prev = elm.previousSibling;
			if ( prev && prev.nodeType === 3 && HANGUL.test( prev.nodeValue ) ) {
				prev.nodeValue = ( prev.previousSibling && /^[\s\u00a0]/.test( prev.nodeValue ) ) ? ' ' : '';
				// "1일 전 <span lang="vi">1 ngày trước</span> 등록" 처럼 병기 뒤로 이어지는 한국어 꼬리도 같은 문구다.
				var next = elm.nextSibling;
				if ( next && next.nodeType === 3 && /^[\s\u00a0]*[\uAC00-\uD7A3]{1,6}[\s\u00a0]*$/.test( next.nodeValue ) ) {
					next.nodeValue = '';
				}
			} else {
				var sib = elm.previousElementSibling;
				if ( elm.tagName === 'SPAN' || ! sib || sib.tagName !== elm.tagName || ! HANGUL.test( sib.textContent ) || sib.querySelector( '[lang="vi"]' ) ) {
					return; // 짝이 되는 한국어를 못 찾으면 그대로 둔다
				}
				sib.style.display = 'none';
			}
			elm.classList.add( 'notranslate', 'td-vi-solo' );
		}
		function walk( root ) {
			if ( root.nodeType === 3 ) {
				mixedText( root );
				return;
			}
			if ( root.nodeType !== 1 ) {
				return;
			}
			if ( root.matches( PAIR ) ) {
				pair( root );
			}
			root.querySelectorAll( PAIR ).forEach( pair );
			if ( root.closest( SKIP ) ) {
				return;
			}
			mixedAttrs( root );
			root.querySelectorAll( '[placeholder],[aria-label],[title],[alt]' ).forEach( mixedAttrs );
			var tw = document.createTreeWalker( root, NodeFilter.SHOW_TEXT );
			var list = [];
			var n;
			while ( ( n = tw.nextNode() ) ) {
				list.push( n );
			}
			list.forEach( mixedText );
		}
		function start() {
			walk( document.body );
			new MutationObserver( function ( list ) {
				list.forEach( function ( m ) {
					if ( m.type === 'characterData' ) {
						mixedText( m.target );
					} else if ( m.type === 'attributes' ) {
						mixedAttrs( m.target );
					} else {
						m.addedNodes.forEach( walk );
					}
				} );
			} ).observe( document.body, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ATTRS } );
		}
		if ( document.body && document.readyState !== 'loading' ) {
			start();
		} else {
			document.addEventListener( 'DOMContentLoaded', start );
		}
	}

	/**
	 * 화면을 lang 으로 보여 준다.
	 * 서버가 준 HTML 의 언어: 화면 문구까지 서버가 번역한 페이지(cfg.server)는 주소 언어, 아니면 원문(한국어).
	 * 같은 언어면 GTranslate 를 끄고, 다르면 GTranslate 로 번역한다 (봇은 서버가 준 내용만 읽는다).
	 * strict: 주소에 언어 코드가 있는 페이지 — GTranslate 가 기억한 언어와 상관없이 주소 언어로 맞춘다.
	 */
	function show( lang, strict ) {
		var htmlLang = cfg.server ? urlLang : cfg.source;
		if ( lang === htmlLang ) {
			clearGt();
			if ( cfg.server ) {
				document.documentElement.classList.add( 'td-ui-server' );
			}
			return;
		}
		if ( isBot ) {
			return;
		}
		if ( 'vi' === lang ) {
			dedupeVi(); // 원문의 베트남어 병기와 GTranslate 번역이 겹치지 않게
		}
		if ( gtLang() !== lang && ( strict || storedLang() !== lang ) ) {
			// GTranslate 가 번역하도록 서버 HTML 의 실제 언어를 알려 준다.
			// 서버 HTML 의 lang 은 주소 언어 그대로(검색엔진용), 번역이 끝나면 GTranslate 가 다시 바꾼다.
			document.documentElement.setAttribute( 'lang', htmlLang );
			switchTo( lang );
		}
	}

	// 언어 코드가 붙은 주소(/ko/ /en/ /ru/): 주소 언어가 항상 우선.
	if ( urlLang !== base ) {
		ls.setItem( INIT_KEY, '1' );
		setCookie( urlLang );
		show( urlLang, true );
		return;
	}

	// 기본 주소 = 베트남어 (v0.13.0). 검색엔진·봇은 서버가 준 베트남어 화면을 그대로 읽는다.
	if ( isBot ) {
		if ( cfg.server ) {
			document.documentElement.classList.add( 'td-ui-server' );
		}
		return;
	}
	// 방문자 언어: 다시 온 방문자는 마지막으로 보던 언어(td_lang),
	// 처음 온 방문자는 GTranslate 에서 고른 언어 → 회원 프로필 언어 → 브라우저(기기) 언어 규칙.
	var want;
	if ( ls.getItem( INIT_KEY ) ) {
		want = getCookie() || storedLang() || base;
	} else {
		ls.setItem( INIT_KEY, '1' );
		want = storedLang() || pick();
	}
	setCookie( want );
	// 이 페이지에 그 언어 주소가 있으면 그 주소로 이동 (서버 번역 화면, 검색엔진과 같은 주소).
	if ( want !== base && cfg.alternates && cfg.alternates[ want ] ) {
		location.replace( cfg.alternates[ want ] + location.search + location.hash );
		return;
	}
	// 언어별 주소가 없는 페이지(내 계정 등)나 베트남어 방문자: 이 주소에서 그 언어로 보여 준다.
	show( want, false );
}() );
