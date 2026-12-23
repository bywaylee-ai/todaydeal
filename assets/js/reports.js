/**
 * 신고 · 차단 (T-04).
 *
 * 마크업: <button data-td-report="listing|user|room" data-td-report-id="123">
 *         <button data-td-block="{회원 ID}" aria-pressed="false">
 * 신고는 사유를 고르는 창을 띄우고, 차단은 무엇이 달라지는지 알린 뒤 확인을 받는다(해제는 바로).
 * 차단 상태가 바뀌면 document 에 `td:block` 이벤트({ userId, blocked })를 보낸다.
 */
( function () {
	'use strict';

	var cfg = window.tdReports || null;
	if ( ! cfg ) {
		return;
	}

	var TITLES = {
		listing: { ko: '거래글 신고', vi: 'Báo cáo tin đăng' },
		user: { ko: '사용자 신고', vi: 'Báo cáo người dùng' },
		room: { ko: '대화 신고', vi: 'Báo cáo cuộc trò chuyện' },
	};
	var dialog = null;
	var lastFocus = null;

	function el( tag, cls, text ) {
		var n = document.createElement( tag );
		if ( cls ) { n.className = cls; }
		if ( text ) { n.textContent = text; }
		return n;
	}

	/* 한국어 + 베트남어 병기 한 줄. */
	function bi( node, ko, vi ) {
		node.appendChild( document.createTextNode( ko ) );
		if ( vi ) {
			node.appendChild( document.createTextNode( ' ' ) );
			var s = el( 'span', 'td-vi', vi );
			s.lang = 'vi';
			node.appendChild( s );
		}
		return node;
	}

	function toLogin() {
		window.location.href = cfg.loginUrl + ( cfg.loginUrl.indexOf( '?' ) === -1 ? '?' : '&' ) + 'redirect_to=' + encodeURIComponent( window.location.href );
	}

	function api( path, body ) {
		return window
			.fetch( cfg.root + path, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
				body: JSON.stringify( body ),
			} )
			.then( function ( res ) {
				return res.json().then( function ( json ) {
					if ( ! res.ok || ! json || ! json.data ) {
						var err = new Error( ( json && json.error && json.error.message ) || ( json && json.message ) || '요청에 실패했습니다. 잠시 후 다시 시도해 주세요.' );
						err.auth = res.status === 401;
						throw err;
					}
					return json.data;
				} );
			} );
	}

	function closeDialog() {
		if ( ! dialog ) { return; }
		var d = dialog;
		dialog = null;
		if ( d.open ) { d.close(); }
		d.remove();
		if ( lastFocus && lastFocus.focus && document.contains( lastFocus ) ) { lastFocus.focus(); }
	}

	/* 창 뼈대: 제목 · 닫기 · 본문. 색 변수(.td-page)를 물려받도록 화면의 .td-page 안에 붙인다. */
	function openDialog( title, build ) {
		closeDialog();
		lastFocus = document.activeElement;
		var d = el( 'dialog', 'td-rp' );
		d.setAttribute( 'aria-labelledby', 'td-rp-title' );
		var head = el( 'div', 'td-rp-head' );
		var h = bi( el( 'h2', 'td-rp-title' ), title.ko, title.vi );
		h.id = 'td-rp-title';
		var x = el( 'button', 'td-rp-x', '×' );
		x.type = 'button';
		x.setAttribute( 'aria-label', '닫기 · Đóng' );
		x.addEventListener( 'click', closeDialog );
		head.appendChild( h );
		head.appendChild( x );
		var body = el( 'div', 'td-rp-body' );
		d.appendChild( head );
		d.appendChild( body );
		d.addEventListener( 'cancel', function ( e ) { e.preventDefault(); closeDialog(); } );
		d.addEventListener( 'click', function ( e ) { if ( e.target === d ) { closeDialog(); } } );
		// 채팅 패널의 Esc · Tab 처리가 이 창의 키 입력을 가로채지 않게 한다.
		d.addEventListener( 'keydown', function ( e ) { e.stopPropagation(); if ( e.key === 'Escape' ) { e.preventDefault(); closeDialog(); } } );
		( document.querySelector( '.td-page' ) || document.body ).appendChild( d );
		dialog = d;
		build( body, d );
		if ( d.showModal ) { d.showModal(); } else { d.setAttribute( 'open', '' ); }
		return d;
	}

	function actions( body, okLabel, okVi, onOk, cancelLabel ) {
		var msg = el( 'p', 'td-rp-msg' );
		msg.setAttribute( 'role', 'alert' );
		var row = el( 'div', 'td-rp-actions' );
		var cancel = bi( el( 'button', 'td-btn is-ghost' ), cancelLabel || '취소', cancelLabel ? '' : 'Hủy' );
		cancel.type = 'button';
		cancel.addEventListener( 'click', closeDialog );
		row.appendChild( cancel );
		var ok = null;
		if ( okLabel ) {
			ok = bi( el( 'button', 'td-btn' ), okLabel, okVi );
			ok.type = 'button';
			ok.addEventListener( 'click', function () { onOk( ok, msg ); } );
			row.appendChild( ok );
		}
		body.appendChild( msg );
		body.appendChild( row );
		return { msg: msg, ok: ok, cancel: cancel };
	}

	function done( body, ko, vi ) {
		body.textContent = '';
		var p = bi( el( 'p', 'td-rp-done' ), ko, vi );
		p.setAttribute( 'role', 'status' );
		body.appendChild( p );
		var a = actions( body, '', '', null, '닫기 · Đóng' );
		a.cancel.focus();
	}

	function openReport( type, id ) {
		var reasons = ( cfg.reasons && cfg.reasons[ type ] ) || [];
		if ( ! id || ! reasons.length ) { return; }
		openDialog( TITLES[ type ], function ( body ) {
			body.appendChild( bi( el( 'p', 'td-rp-note' ), '신고 내용은 운영자만 보고, 상대에게는 알리지 않아요.', 'Chỉ quản trị viên xem được báo cáo.' ) );
			var set = el( 'fieldset', 'td-rp-reasons' );
			set.appendChild( bi( el( 'legend', 'td-rp-legend' ), '어떤 문제인가요?', 'Vấn đề là gì?' ) );
			reasons.forEach( function ( r, i ) {
				var label = el( 'label', 'td-rp-reason' );
				var input = el( 'input' );
				input.type = 'radio';
				input.name = 'td-rp-reason';
				input.value = r.code;
				input.id = 'td-rp-r' + i;
				label.appendChild( input );
				label.appendChild( bi( el( 'span', 'td-rp-reason-text' ), r.ko, r.vi ) );
				set.appendChild( label );
			} );
			body.appendChild( set );

			var field = el( 'div', 'td-rp-field' );
			var lab = bi( el( 'label', 'td-rp-legend' ), '자세한 내용 (선택)', 'Chi tiết (không bắt buộc)' );
			lab.setAttribute( 'for', 'td-rp-detail' );
			var area = el( 'textarea', 'td-rp-detail' );
			area.id = 'td-rp-detail';
			area.rows = 3;
			area.maxLength = cfg.detailMax || 500;
			field.appendChild( lab );
			field.appendChild( area );
			body.appendChild( field );

			actions( body, '신고 보내기', 'Gửi báo cáo', function ( ok, msg ) {
				var picked = set.querySelector( 'input:checked' );
				var detail = area.value.trim();
				msg.textContent = '';
				if ( ! picked ) {
					msg.textContent = '신고 사유를 하나 골라 주세요. · Hãy chọn một lý do.';
					set.querySelector( 'input' ).focus();
					return;
				}
				if ( picked.value === 'other' && ! detail ) {
					msg.textContent = '기타를 고르면 어떤 문제인지 적어 주세요. · Hãy mô tả vấn đề.';
					area.focus();
					return;
				}
				ok.disabled = true;
				api( 'reports', { type: type, id: id, reason: picked.value, detail: detail } )
					.then( function () {
						done( body, '신고를 접수했어요. 운영자가 확인한 뒤 필요한 조치를 합니다.', 'Đã nhận báo cáo. Quản trị viên sẽ xem xét.' );
					} )
					.catch( function ( err ) {
						if ( err.auth ) { toLogin(); return; }
						ok.disabled = false;
						msg.textContent = err.message;
					} );
			} );
		} );
	}

	function paintBlock( userId, blocked ) {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-td-block="' + userId + '"]' ), function ( b ) {
			b.setAttribute( 'aria-pressed', blocked ? 'true' : 'false' );
		} );
		document.dispatchEvent( new CustomEvent( 'td:block', { detail: { userId: userId, blocked: blocked } } ) );
	}

	function sendBlock( userId, on ) {
		return api( 'blocks', { user_id: userId, blocked: on } ).then( function ( d ) {
			paintBlock( userId, !! d.blocked );
			return d;
		} );
	}

	function toggleBlock( userId, isOn ) {
		if ( ! userId ) { return; }
		if ( isOn ) {
			openDialog( { ko: '차단 해제', vi: 'Bỏ chặn' }, function ( body ) {
				body.appendChild( bi( el( 'p', 'td-rp-note' ), '차단을 해제하면 이 사용자의 글이 다시 보이고, 서로 대화할 수 있어요.', 'Bạn sẽ lại thấy tin đăng và có thể trò chuyện với người này.' ) );
				actions( body, '차단 해제', 'Bỏ chặn', function ( ok, msg ) {
					ok.disabled = true;
					sendBlock( userId, false )
						.then( function () { done( body, '차단을 해제했어요.', 'Đã bỏ chặn.' ); } )
						.catch( function ( err ) { if ( err.auth ) { toLogin(); return; } ok.disabled = false; msg.textContent = err.message; } );
				} );
			} );
			return;
		}
		openDialog( { ko: '이 사용자를 차단할까요?', vi: 'Chặn người này?' }, function ( body ) {
			var list = el( 'ul', 'td-rp-list' );
			list.appendChild( bi( el( 'li' ), '서로 메시지를 보내거나 새 대화를 시작할 수 없어요.', 'Hai bên không thể nhắn tin cho nhau.' ) );
			list.appendChild( bi( el( 'li' ), '이 사용자의 글이 내 목록에 나오지 않아요.', 'Tin đăng của người này sẽ bị ẩn khỏi danh sách của bạn.' ) );
			list.appendChild( bi( el( 'li' ), '상대에게는 차단했다고 알리지 않아요. 마이 화면에서 언제든 해제할 수 있어요.', 'Người này không được thông báo. Có thể bỏ chặn bất cứ lúc nào.' ) );
			body.appendChild( list );
			actions( body, '차단하기', 'Chặn', function ( ok, msg ) {
				ok.disabled = true;
				sendBlock( userId, true )
					.then( function () { done( body, '차단했어요.', 'Đã chặn.' ); } )
					.catch( function ( err ) { if ( err.auth ) { toLogin(); return; } ok.disabled = false; msg.textContent = err.message; } );
			} );
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		var t = event.target.closest ? event.target.closest( '[data-td-report],[data-td-block]' ) : null;
		if ( ! t ) { return; }
		event.preventDefault();
		event.stopPropagation();
		if ( ! cfg.loggedIn ) { toLogin(); return; }
		if ( t.hasAttribute( 'data-td-report' ) ) {
			openReport( t.getAttribute( 'data-td-report' ), parseInt( t.getAttribute( 'data-td-report-id' ), 10 ) || 0 );
		} else {
			toggleBlock( parseInt( t.getAttribute( 'data-td-block' ), 10 ) || 0, t.getAttribute( 'aria-pressed' ) === 'true' );
		}
	} );
} )();
