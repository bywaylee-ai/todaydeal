/* 거래 대화 슬라이드 패널 (single-todaydeal-deal.php) + 채팅 화면([todaydeal_chat], data-mode="inbox").
 * 채팅 화면에서는 왼쪽 목록(#td-chat-rooms)이 늘 보이고, 고른 방이 오른쪽 패널에 열린다.
 * WebSocket 대신 패널이 열려 있는 동안 POLL_MS 간격으로 새 메시지를 조회한다. */
(function () {
	var panel = document.getElementById('td-chat');
	var openBtn = document.getElementById('td-deal-btn');
	if (!panel || !window.tdChat) { return; }
	var isPage = panel.dataset.mode === 'inbox';
	if (!openBtn && !isPage) { return; }

	var POLL_MS = 3000;
	var $ = function (id) { return document.getElementById(id); };
	var backdrop = $('td-chat-backdrop'), backBtn = $('td-chat-back'), closeBtn = $('td-chat-close');
	var sub = $('td-chat-sub'), roomsEl = $('td-chat-rooms'), log = $('td-chat-log'), statusEl = $('td-chat-status');
	var dealEl = $('td-deal');
	var form = $('td-chat-form'), input = $('td-chat-input'), sendBtn = form.querySelector('button');
	var listingId = Number(panel.dataset.listing), isOwner = panel.dataset.mode === 'owner';
	var LANG_NAMES = { ko: '한국어', en: 'English', vi: 'Tiếng Việt', ru: 'Русский' };
	var defaultSub = sub.textContent, room = null, lastId = 0, seen = {}, timer = null, sending = false, currentDeal = null, editing = false;

	function api(path, method, body) {
		return fetch(tdChat.root + path, {
			method: method || 'GET',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': tdChat.nonce, 'Content-Type': 'application/json' },
			body: body ? JSON.stringify(body) : undefined
		}).then(function (res) {
			return res.json().then(function (json) {
				if (!res.ok) { throw new Error((json.error && json.error.message) || json.message || '요청에 실패했습니다.'); }
				return json.data;
			});
		});
	}

	function setStatus(text) { statusEl.textContent = text || ''; }

	function timeText(iso) {
		var d = new Date(iso);
		return isNaN(d) ? '' : d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
	}

	function el(tag, cls, text) {
		var node = document.createElement(tag);
		if (cls) { node.className = cls; }
		if (text !== undefined) { node.textContent = text; }
		return node;
	}

	function appendMessages(items) {
		var added = false;
		items.forEach(function (m) {
			if (seen[m.message_id]) { return; }
			seen[m.message_id] = true;
			lastId = Math.max(lastId, m.message_id);
			added = true;
			var li = el('li', 'td-msg ' + (m.type === 'system' ? 'is-system' : (m.is_mine ? 'is-mine' : 'is-other')));
			if (m.type !== 'system') {
				li.appendChild(el('span', 'td-sr-only', m.is_mine ? '나: ' : room.other_user.nickname + ': '));
			}
			li.appendChild(el('span', 'td-msg-text', m.content));
			if (m.type !== 'system') { li.appendChild(el('time', 'td-msg-time', timeText(m.created_at))); }
			log.appendChild(li);
		});
		if (added) {
			log.scrollTop = log.scrollHeight;
			api('chat-rooms/' + room.room_id + '/read', 'POST', { message_id: lastId }).catch(function () {});
		}
	}

	function poll() {
		if (!room) { return; }
		loadDeal();
		api('chat-rooms/' + room.room_id + '/messages?after=' + lastId).then(function (d) { appendMessages(d.items); }).catch(function () {});
	}

	function stopPolling() { clearInterval(timer); timer = null; }

	/* 거래(딜) 확정 패널: 헤더 아래(.td-deal)에 상태별 카드+버튼을 그린다. */
	function dealLine(text) { var s = el('span', 'td-deal-line'); s.textContent = text; return s; }
	function dealBtn(action, label, cls) { var b = el('button', cls); b.type = 'button'; b.dataset.action = action; b.textContent = label; return b; }
	function fmtDealTime(d) { return d.time_local ? d.time_local.replace('T', ' ') + (d.time_tz ? ' · ' + d.time_tz : '') : ''; }
	function toLocalInput(d) { function p(n) { return (n < 10 ? '0' : '') + n; } return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes()); }
	function renderDeal(d) {
		if (editing) { return; } // 약속잡기 폼을 편집 중이면 덮어쓰지 않는다.
		dealEl.hidden = !d; dealEl.textContent = '';
		if (!d) { return; }
		var closed = room && room.is_closed;
		currentDeal = d;
		var card = el('div', 'td-deal-card');
		if (d.status !== 'none') {
			var chip = d.status_label.ko + ' · ' + d.status_label.vi;
			// 종료된 딜은 종료 유형(상호 확인 완료·사전 취소 등)을 함께 보여 준다.
			if (d.end_label && d.status !== 'awaiting' && d.status !== 'confirmed') { chip = d.end_label.ko + ' · ' + d.end_label.vi; }
			card.appendChild(el('span', 'td-deal-chip', chip));
		}
		if (d.place || d.time_local) {
			var sum = el('div', 'td-deal-sum');
			if (d.time_local) { sum.appendChild(dealLine('📅 ' + fmtDealTime(d))); }
			if (d.place) { sum.appendChild(dealLine('📍 ' + d.place)); }
			card.appendChild(sum);
		}
		if (d.can_resume && !closed) {
			card.appendChild(el('p', 'td-deal-note', '나간 대화방이에요. 메시지를 보내면 대화가 다시 시작돼요. · Gửi tin nhắn để bắt đầu lại cuộc trò chuyện.'));
		}
		if (closed) {
			card.appendChild(el('p', 'td-deal-note', '거래가 종료되어 거래 진행이 불가합니다. · Giao dịch đã kết thúc.'));
			renderAfter(card, d); showDeal(card); return;
		}
		if (d.can_propose) {
			var btn = dealBtn('openForm', d.status === 'none' ? '약속 잡기 · Đặt lịch' : '변경하기 · Sửa', 'td-btn td-deal-cta');
			btn.dataset.place = d.place || ''; btn.dataset.time = d.time_local || '';
			card.appendChild(btn);
		}
		if (d.status === 'awaiting' && !d.is_proposer) {
			card.appendChild(el('p', 'td-deal-note', '상대방이 제안한 조건입니다. · Điều kiện bên kia đề xuất.'));
		}
		var actions = el('div', 'td-deal-actions');
		if (d.can_confirm) { actions.appendChild(dealBtn('confirm', '확정하기 · Xác nhận', 'td-btn')); }
		if (d.can_checkin) { actions.appendChild(dealBtn('checkin', '📍 도착했어요 · Tôi đã đến', 'td-btn')); }
		if (d.can_complete) { actions.appendChild(dealBtn('complete', '거래 완료 · Hoàn tất', 'td-btn')); }
		if (d.can_cancel) { actions.appendChild(dealBtn('cancel', '거래 취소 · Hủy', 'td-btn is-ghost')); }
		if (d.can_exit) { actions.appendChild(dealBtn('exit', '나가기 · Thoát', 'td-btn is-ghost')); }
		// 약속 1시간 전 재확인
		if (d.need_reconfirm) {
			card.appendChild(dealAsk('⏰ 약속 1시간 전이에요. 갈 수 있나요? · Còn 1 giờ, bạn đến được không?', [
				dealBtn('reconfirmYes', '갈 수 있어요 · Tôi sẽ đến', 'td-btn'), dealBtn('reconfirmNo', '못 가요 · Không đến được', 'td-btn is-ghost')]));
		}
		if (d.checked_in) { card.appendChild(el('p', 'td-deal-note', '✔ 도착 체크 완료 · Đã báo đến nơi')); }
		if (d.other_checked_in) { card.appendChild(el('p', 'td-deal-note', '📍 상대방이 약속 장소에 도착했어요 · Bên kia đã đến')); }
		// 완료 2단계: 요청한 쪽은 대기, 상대는 확인/이의
		if (d.complete_requested && d.is_complete_requester) {
			card.appendChild(el('p', 'td-deal-note', '상대방의 확인을 기다리고 있어요. 48시간 동안 답이 없으면 자동으로 완료됩니다. · Đang chờ bên kia xác nhận (tự động sau 48 giờ).'));
		}
		if (d.can_complete_confirm) {
			card.appendChild(dealAsk('상대방이 거래 완료를 요청했어요. 실제로 거래하셨나요? · Bên kia báo đã hoàn tất. Bạn đã giao dịch chưa?', [
				dealBtn('completeConfirm', '네, 거래했어요 · Có', 'td-btn'), dealBtn('completeDispute', '아니요 · Chưa', 'td-btn is-ghost')]));
		}
		if (actions.childNodes.length) { card.appendChild(actions); }
		renderAfter(card, d);
		showDeal(card);
	}
	function dealAsk(text, buttons, warn) {
		var box = el('div', 'td-deal-ask' + (warn ? ' is-warn' : ''));
		box.appendChild(el('p', '', text));
		var row = el('div', 'td-deal-actions');
		buttons.forEach(function (b) { row.appendChild(b); });
		box.appendChild(row);
		return box;
	}
	/* 종료 후 항목: 노쇼 신고에 대한 응답 · 설문 · 문제 신고. 설문 레이어는 방에 들어올 때마다 한 번 자동으로 뜬다. */
	function renderAfter(card, d) {
		if (d.can_noshow_respond) {
			card.appendChild(dealAsk('상대방이 “약속에 나오지 않았다”고 알렸어요. 48시간 안에 답해 주세요. · Bên kia báo bạn không đến. Hãy trả lời trong 48 giờ.', [
				dealBtn('noshowRebut', '저도 갔어요 · Tôi có đến', 'td-btn'), dealBtn('noshowAdmit', '못 갔어요 · Tôi không đến', 'td-btn is-ghost')], true));
		}
		var s = d.survey || {};
		if (s.pending) {
			card.appendChild(dealAsk('📝 거래는 어땠나요? 30초면 끝나요. · Khảo sát ngắn, chỉ 30 giây', [dealBtn('survey', '설문 하기 · Làm khảo sát', 'td-btn')]));
			if (window.tdDealSurvey && room && !surveyShown[room.room_id] && (isPage || panel.classList.contains('is-open'))) {
				surveyShown[room.room_id] = true;
				window.tdDealSurvey.autoOpen(room.room_id);
			}
		} else if (s.submitted) {
			card.appendChild(el('p', 'td-deal-note', '✔ 설문에 응답했어요. 고맙습니다. · Đã gửi khảo sát, cảm ơn bạn.'));
		}
		if (d.can_report_problem) { card.appendChild(dealBtn('problem', '거래에 문제가 있었나요? · Có vấn đề?', 'td-deal-link')); }
	}
	var surveyShown = {};
	function showDeal(card) { dealEl.appendChild(card); }
	function dealRequest(action, extra) {
		return api('chat-rooms/' + room.room_id + '/deal', 'POST', Object.assign({ action: action }, extra || {}))
			.then(function (d) { editing = false; renderDeal(d); return true; })
			.catch(function (e) { setStatus(e.message); return false; });
	}
	function loadDeal() {
		if (!room || editing) { return; }
		api('chat-rooms/' + room.room_id + '/deal').then(renderDeal).catch(function () {});
	}
	function openDealForm(place, time) {
		dealEl.textContent = '';
		editing = true;
		place = place || (currentDeal && currentDeal.default_place) || '';
		time = time || (currentDeal && currentDeal.default_time) || '';
		var f = el('form', 'td-deal-form');
		f.appendChild(el('label', 'td-deal-label', '약속 시간 · Thời gian'));
		var tIn = document.createElement('input'); tIn.type = 'datetime-local'; tIn.required = true; tIn.setAttribute('aria-label', '약속 시간 · Thời gian');
		// 10분 간격. min(거래 도시 현지 시각을 10분 올림)이 간격의 기준점이 된다.
		var minT = (currentDeal && currentDeal.min_time) || toLocalInput(new Date());
		tIn.step = 600; tIn.min = minT;
		if (time) { tIn.value = time; }
		f.appendChild(tIn);
		f.appendChild(el('label', 'td-deal-label', '약속 장소 · Nơi gặp'));
		var pIn = document.createElement('input'); pIn.type = 'text'; pIn.required = true; pIn.maxLength = 200; pIn.setAttribute('aria-label', '약속 장소 · Nơi gặp'); pIn.placeholder = '예: 중앙공원 정문 · Ví dụ: Cổng chính';
		if (place) { pIn.value = place; }
		f.appendChild(pIn);
		var row = el('div', 'td-deal-actions');
		var ok = el('button', 'td-btn'); ok.type = 'submit'; ok.textContent = '확정하기 · Xác nhận';
		var cx = dealBtn('closeForm', '닫기 · Đóng', 'td-btn td-btn-ghost');
		row.appendChild(ok); row.appendChild(cx);
		f.appendChild(row);
		var wrap = el('div', 'td-deal-card'); wrap.appendChild(f); dealEl.appendChild(wrap);
		f.addEventListener('submit', function (e) {
			e.preventDefault();
			var vp = pIn.value.trim(), vt = tIn.value.trim();
			if (!vp || !vt) { setStatus('시간과 장소를 입력해주세요. · Nhập thời gian và nơi gặp.'); return; }
			setStatus('');
			dealRequest('propose', { place: vp, time: vt }).then(function (ok) { editing = !ok; });
		});
	}
	dealEl.addEventListener('click', function (e) {
		var b = e.target.closest ? e.target.closest('button') : null;
		if (!b || !room) { return; }
		var a = b.dataset.action;
		if (a === 'openForm') { openDealForm(b.dataset.place, b.dataset.time); }
		else if (a === 'closeForm') { editing = false; loadDeal(); }
		else if (a === 'cancel') {
			// 취소 사유와 설문을 한 팝업에서 받는다. 사유는 상대방에게 보이지 않는다(노쇼·연락두절 제외).
			var cq = (currentDeal && currentDeal.cancel_survey) || [];
			if (window.tdDealSurvey && cq.length) {
				window.tdDealSurvey.ask({ ko: '거래 취소', vi: 'Hủy giao dịch' }, cq, '거래 취소 · Hủy')
					.then(function (r) { if (r) { dealRequest('cancel', { reason: r.answers.reason, survey: r }); } });
			} else {
				sheet({ ko: '거래를 취소하는 이유', vi: 'Lý do hủy' }, (currentDeal && currentDeal.cancel_reasons) || [], '거래 취소 · Hủy')
					.then(function (key) { if (key) { dealRequest('cancel', { reason: key }); } });
			}
		}
		else if (a === 'problem') {
			// 아직 설문에 답하지 않았으면 문제 신고와 설문을 한 팝업에서 받는다.
			var pq = (currentDeal && currentDeal.problem_survey) || [];
			if (window.tdDealSurvey && pq.length) {
				window.tdDealSurvey.ask({ ko: '거래에 문제가 있었나요?', vi: 'Giao dịch có vấn đề?' }, pq, '신고하기 · Báo cáo')
					.then(function (r) { if (r) { dealRequest('report_problem', { reason: r.answers.reason, survey: r }); } });
			} else {
				sheet({ ko: '어떤 문제가 있었나요?', vi: 'Vấn đề gì?' }, (currentDeal && currentDeal.problem_reasons) || [], '신고하기 · Báo cáo')
					.then(function (key) { if (key) { dealRequest('report_problem', { reason: key }); } });
			}
		}
		else if (a === 'survey') { openSurvey(false); }
		else if (a === 'complete') {
			if (window.confirm('거래 완료를 요청할까요? 상대방이 확인하면 완료됩니다. · Yêu cầu hoàn tất?')) { dealRequest('complete'); }
		}
		else if (a === 'completeConfirm') { dealRequest('complete_confirm'); }
		else if (a === 'completeDispute') {
			if (window.confirm('거래하지 않았다고 알릴까요? 운영자가 확인합니다. · Báo chưa giao dịch?')) { dealRequest('complete_dispute'); }
		}
		else if (a === 'reconfirmYes' || a === 'reconfirmNo') { dealRequest('reconfirm', { answer: a === 'reconfirmYes' ? 'yes' : 'no' }); }
		else if (a === 'noshowRebut' || a === 'noshowAdmit') { dealRequest('noshow_respond', { answer: a === 'noshowAdmit' ? 'admit' : 'rebut' }); }
		else if (a === 'checkin') { checkin(); }
		else if (a === 'exit') {
			// 약속 전 나가기: 확인과 설문을 한 팝업으로 받는다. 아무것도 고르지 않고 나가면 설문은 남겨 둔다(「설문 하기」 버튼).
			var eq = (currentDeal && currentDeal.exit_survey) || [];
			if (window.tdDealSurvey && eq.length) {
				var exitRoom = room.room_id;
				window.tdDealSurvey.ask({ ko: '대화방 나가기', vi: 'Rời phòng' }, eq, '나가기 · Thoát', '나가면 방이 종료됩니다. 응답은 상대방에게 보이지 않아요 · Phòng sẽ đóng. Bên kia không thấy câu trả lời').then(function (r) {
					if (!r) { return; }
					window.tdDealSurvey.markSeen(exitRoom);
					var answered = !!(r.answers.reason || r.touched.length);
					// 설문까지 마치고 나가면 대화창을 닫는다. 답하지 않았으면 「설문 하기」가 보이도록 열어 둔다.
					dealRequest('exit', answered ? { survey: r } : {}).then(function (ok) { if (ok && answered) { close(); } });
				});
				return;
			}
			if (!window.confirm('이 거래에서 나가시겠습니까? 방을 종료합니다. · Xác nhận?')) { return; }
			// 설문 팝업을 아직 한 번도 보지 못했을 때만 나가기 전에 보여 준다(건너뛸 수 있다).
			if (currentDeal && currentDeal.survey && currentDeal.survey.pending && window.tdDealSurvey && !window.tdDealSurvey.seen(room.room_id)) {
				window.tdDealSurvey.open(room.room_id, { skip: true }).then(function (res) {
					dealRequest('exit').then(function (ok) { if (ok && res === 'submitted') { close(); } });
				});
			} else {
				// 설문을 이미 냈으면(또는 대상이 아니면) 나간 뒤 대화창을 닫는다. 남은 설문이 있으면 열어 둔다.
				var done = !(currentDeal && currentDeal.survey && currentDeal.survey.pending);
				dealRequest('exit').then(function (ok) { if (ok && done) { close(); } });
			}
		}
		else if (a) { dealRequest(a); }
	});
	function sheet(title, options, okLabel) {
		if (!window.tdDealSurvey || !options.length) { return Promise.resolve(null); }
		return window.tdDealSurvey.choose(title, options, okLabel);
	}
	function openSurvey() {
		if (!window.tdDealSurvey || !room) { return; }
		window.tdDealSurvey.open(room.room_id).then(function (r) { if (r === 'submitted') { setStatus('설문이 제출되었습니다. · Đã gửi khảo sát.'); loadDeal(); } });
	}
	/* 도착 체크. 위치는 동의한 경우에만 함께 보내고, 거부·실패해도 도착 기록은 남긴다. */
	function checkin() {
		var share = navigator.geolocation && window.confirm('현재 위치도 함께 남길까요? (선택) 취소를 누르면 위치 없이 도착만 기록합니다. 위치는 상대방에게 보이지 않아요. · Gửi kèm vị trí? (không bắt buộc)');
		if (!share) { dealRequest('checkin'); return; }
		navigator.geolocation.getCurrentPosition(
			function (p) { dealRequest('checkin', { geo: p.coords.latitude.toFixed(6) + ',' + p.coords.longitude.toFixed(6) }); },
			function () { dealRequest('checkin'); },
			{ timeout: 8000, maximumAge: 60000 }
		);
	}


	function enterRoom(r) {
		stopPolling();
		room = r; lastId = 0; seen = {};
		window.tdChatOpenRoom = r.room_id; // chat-notify.js: 보고 있는 방은 알리지 않는다.
		log.textContent = '';
		roomsEl.hidden = !isPage; log.hidden = false;
		backBtn.hidden = !(isOwner || isPage);
		if (isPage) { pageEnter(r); }
		// 타이틀: [언어 플래그] 닉네임 (판매자) · 거래글 제목. 플래그는 글자 크기(1em)에 맞춘다.
		sub.textContent = '';
		var lang = r.other_user.language;
		if (lang && tdChat.flags) {
			var flag = el('img', 'td-flag');
			flag.src = tdChat.flags + lang + '.svg';
			flag.alt = LANG_NAMES[lang] || lang;
			flag.title = LANG_NAMES[lang] || lang;
			sub.appendChild(flag);
		}
		// 닉네임·제목은 번역하지 않고 (판매자) 같은 문구만 언어별 주소에서 번역되게 나눠 넣는다 (v0.6.0).
		// 제목은 이 페이지 제목(번역된 거래글이면 번역 제목)을 쓴다.
		var h1 = document.querySelector('h1.td-title');
		// 프로필 ID(닉네임)를 누르면 그 회원의 개인샵(/tdshop/{아이디}/)으로 이동한다.
		var nick = el('span', 'notranslate', r.other_user.nickname);
		var shopUrl = r.other_user.shop_url || (tdChat.shopBase && r.other_user.user_id ? tdChat.shopBase + r.other_user.user_id + '/' : '');
		if (shopUrl) {
			nick = el('a', 'notranslate', r.other_user.nickname);
			nick.href = shopUrl;
			nick.title = '개인샵 보기 · Xem shop';
		}
		sub.appendChild(nick);
		sub.appendChild(document.createTextNode(' ('));
		sub.appendChild(el('span', '', r.other_user.label));
		sub.appendChild(document.createTextNode(') · '));
		sub.appendChild(el('span', h1 && h1.classList.contains('notranslate') ? 'notranslate' : 'td-ugc', h1 ? h1.textContent.trim() : r.listing_title));
		// 신고 · 차단(v0.17.0): 버튼만 만들고 창과 요청은 reports.js 가 맡는다.
		var tools = el('span', 'td-chat-tools');
		var rp = el('button', 'td-rp-link', '신고'); rp.type = 'button'; rp.dataset.tdReport = 'room'; rp.dataset.tdReportId = r.room_id; rp.setAttribute('aria-label', '이 대화 신고하기 · Báo cáo'); rp.setAttribute('aria-haspopup', 'dialog');
		var bk = el('button', 'td-rp-link'); bk.type = 'button'; bk.dataset.tdBlock = r.other_user.user_id; bk.setAttribute('aria-pressed', r.other_user.blocked ? 'true' : 'false');
		bk.appendChild(el('span', 'td-bk-off', '차단')); bk.appendChild(el('span', 'td-bk-on', '차단 해제'));
		tools.appendChild(rp); tools.appendChild(bk);
		dropTools();
		sub.parentNode.appendChild(tools);
		form.hidden = false;
		editing = false; dealEl.hidden = false;
		input.disabled = sendBtn.disabled = r.is_closed;
		setStatus(r.is_closed ? '거래가 종료되어 메시지를 보낼 수 없습니다. · Giao dịch đã kết thúc.' : '');
		api('chat-rooms/' + r.room_id + '/deal', 'POST', { action: 'reenter' }).then(function (d) {
			if (room === r) { renderDeal(d); }
		}, function () { if (room === r) { loadDeal(); } }).then(function () {
			return api('chat-rooms/' + r.room_id + '/messages');
		}).then(function (d) {
			if (room !== r) { return; }
			appendMessages(d.items);
			if (!r.is_closed) { input.focus(); }
			timer = setInterval(poll, POLL_MS);
		}).catch(function (e) { setStatus(e.message); });
	}

	function dropTools() { var t = sub.parentNode.querySelector('.td-chat-tools'); if (t) { t.remove(); } }
	function showRooms() {
		if (isPage) { pageLeave(); return; }
		dropTools();
		stopPolling();
		room = null; window.tdChatOpenRoom = null;
		sub.textContent = defaultSub;
		backBtn.hidden = true; form.hidden = true; log.hidden = true;
		dealEl.hidden = true;
		roomsEl.hidden = false; roomsEl.textContent = '';
		setStatus('불러오는 중… · Đang tải…');
		api('chat-rooms?listing_id=' + listingId).then(function (d) {
			setStatus(d.items.length ? '' : '아직 대화가 없습니다. · Chưa có cuộc trò chuyện.');
			d.items.forEach(function (r) {
				var b = el('button', 'td-room');
				b.type = 'button';
				var head = el('span', 'td-room-head');
				var who = el('strong');
				who.appendChild(el('span', 'notranslate', r.other_user.nickname));
				who.appendChild(document.createTextNode(' ('));
				who.appendChild(el('span', '', r.other_user.label));
				who.appendChild(document.createTextNode(')'));
				head.appendChild(who);
				if (r.unread_count) { head.appendChild(el('span', 'td-room-badge', r.unread_count + '개 안 읽음')); }
				b.appendChild(head);
				b.appendChild(el('span', 'td-room-last', r.last_message ? r.last_message.content : ''));
				b.addEventListener('click', function () { enterRoom(r); });
				var li = el('li'); li.appendChild(b); roomsEl.appendChild(li);
			});
			var first = roomsEl.querySelector('button');
			(first || closeBtn).focus();
		}).catch(function (e) { setStatus(e.message); });
	}

	// roomId: 툴바 대화 목록·알림에서 온 경우(?td_room=) 그 방을 바로 연다.
	function open(roomId) {
		panel.classList.add('is-open'); backdrop.classList.add('is-open');
		document.documentElement.classList.add('td-chat-lock');
		closeBtn.focus();
		if (isOwner) {
			if (roomId) { api('chat-rooms/' + roomId).then(enterRoom).catch(function () { showRooms(); }); } else { showRooms(); }
			return;
		}
		setStatus('대화방을 여는 중… · Đang mở…');
		api('chat-rooms', 'POST', { listing_id: listingId }).then(enterRoom).catch(function (e) { setStatus(e.message); });
	}

	function close() {
		if (isPage) { pageLeave(); return; }
		stopPolling();
		window.tdChatOpenRoom = null;
		panel.classList.remove('is-open'); backdrop.classList.remove('is-open');
		document.documentElement.classList.remove('td-chat-lock');
		openBtn.focus();
	}

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		var text = input.value.trim();
		if (!text || !room || sending) { return; }
		sending = true; sendBtn.disabled = true;
		var clientId = 'c' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
		var sentRoom = room, before = lastId, resuming = !!(currentDeal && currentDeal.can_resume);
		api('chat-rooms/' + room.room_id + '/messages', 'POST', { content: text, client_message_id: clientId }).then(function (m) {
			input.value = '';
			setStatus('');
			if (!resuming) { appendMessages([m]); return; }
			return api('chat-rooms/' + sentRoom.room_id + '/messages?after=' + before).then(function (d) {
				if (room === sentRoom) { appendMessages(d.items); appendMessages([m]); loadDeal(); }
			}, function () { appendMessages([m]); loadDeal(); });
		}).catch(function (err) { setStatus(err.message); }).then(function () {
			sending = false; sendBtn.disabled = false; input.focus();
		});
	});

	// Enter 전송, Shift+Enter 줄바꿈 (한글 조합 중에는 전송하지 않음).
	input.addEventListener('keydown', function (e) {
		if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); form.requestSubmit(); }
	});

	panel.addEventListener('keydown', function (e) {
		if (isPage) { return; } // 화면 안에 놓인 패널이라 초점을 가두지 않는다.
		if (e.key === 'Escape') { close(); return; }
		if (e.key !== 'Tab') { return; }
		var f = Array.prototype.filter.call(panel.querySelectorAll('button, textarea'), function (n) { return !n.disabled && n.offsetParent !== null; });
		if (!f.length) { return; }
		if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
		else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
	});

	if (openBtn) { openBtn.addEventListener('click', function () { open(); }); }
	closeBtn.addEventListener('click', close);
	if (backdrop) { backdrop.addEventListener('click', close); }
	backBtn.addEventListener('click', showRooms);

	/* ---------- 채팅 화면(목록 + 방 2단) ---------- */
	var LIST_MS = 10000, listTimer = null, listSig = '';
	var pageEl = $('td-chatpage'), emptyEl = $('td-chat-empty'), blankEl = $('td-chat-blank');
	var strip = $('td-chat-strip'), stripPh = $('td-chat-strip-ph'), stripTitle = $('td-chat-strip-title'), stripPrice = $('td-chat-strip-price');

	function rowTime(iso) {
		var d = new Date(iso), now = new Date();
		if (isNaN(d)) { return ''; }
		return d.toDateString() === now.toDateString() ? timeText(iso) : (d.getMonth() + 1) + '.' + d.getDate();
	}

	function setRoomParam(id) {
		var p = new URLSearchParams(location.search);
		if (id) { p.set('room', id); } else { p.delete('room'); }
		history.replaceState(null, '', location.pathname + (p.toString() ? '?' + p : '') + location.hash);
	}

	function renderRooms(items) {
		var focused = document.activeElement && document.activeElement.dataset ? document.activeElement.dataset.room : '';
		roomsEl.textContent = '';
		emptyEl.hidden = !!items.length;
		items.forEach(function (r) {
			var active = room && room.room_id === r.room_id;
			var b = el('button', 'td-room' + (active ? ' is-active' : ''));
			b.type = 'button'; b.dataset.room = r.room_id;
			if (active) { b.setAttribute('aria-current', 'true'); }
			b.appendChild(el('span', 'td-room-avatar notranslate', (r.other_user.nickname || '?').charAt(0).toUpperCase()));
			var body = el('span', 'td-room-body');
			var head = el('span', 'td-room-head');
			head.appendChild(el('strong', 'notranslate', r.other_user.nickname));
			head.appendChild(el('span', 'td-room-time', r.last_message ? rowTime(r.last_message.created_at) : ''));
			body.appendChild(head);
			body.appendChild(el('span', 'td-room-listing notranslate', r.listing_title));
			var foot = el('span', 'td-room-foot');
			foot.appendChild(el('span', 'td-room-last', r.last_message ? r.last_message.content : ''));
			if (r.unread_count && !active) {
				var badge = el('span', 'td-room-badge', String(r.unread_count));
				badge.appendChild(el('span', 'td-sr-only', '개 안 읽음'));
				foot.appendChild(badge);
			}
			body.appendChild(foot);
			b.appendChild(body);
			b.addEventListener('click', function () { enterRoom(r); });
			var li = el('li'); li.appendChild(b); roomsEl.appendChild(li);
			if (focused && String(r.room_id) === focused) { b.focus(); }
		});
	}

	// 바뀐 것이 있을 때만 다시 그린다(초점·스크롤을 흔들지 않게).
	function loadRooms(force) {
		return api('chat-rooms').then(function (d) {
			var sig = (room ? room.room_id : 0) + '|' + d.items.map(function (r) { return r.room_id + ':' + (r.last_message ? r.last_message.message_id : 0) + ':' + r.unread_count; }).join(',');
			if (force || sig !== listSig) { listSig = sig; renderRooms(d.items); }
			return d.items;
		});
	}

	function pageEnter(r) {
		pageEl.classList.add('is-room');
		blankEl.hidden = true;
		stripPh.textContent = '';
		if (r.listing_thumb) { var im = el('img'); im.src = r.listing_thumb; im.alt = ''; stripPh.appendChild(im); }
		stripTitle.textContent = r.listing_title || '';
		stripPrice.textContent = r.listing_price || '';
		if (r.listing_url) { strip.href = r.listing_url.split('?')[0]; } else { strip.removeAttribute('href'); }
		strip.hidden = !r.listing_title;
		setRoomParam(r.room_id);
		Array.prototype.forEach.call(roomsEl.querySelectorAll('.td-room'), function (b) {
			var on = b.dataset.room === String(r.room_id);
			b.classList.toggle('is-active', on);
			if (on) { b.setAttribute('aria-current', 'true'); var bd = b.querySelector('.td-room-badge'); if (bd) { bd.remove(); } } else { b.removeAttribute('aria-current'); }
		});
	}

	// 방에서 목록으로(모바일 뒤로 가기 · 나가기 뒤).
	function pageLeave() {
		var last = room ? String(room.room_id) : '';
		stopPolling();
		room = null; window.tdChatOpenRoom = null; editing = false;
		pageEl.classList.remove('is-room');
		dropTools();
		form.hidden = true; log.hidden = true; dealEl.hidden = true; strip.hidden = true; blankEl.hidden = false;
		log.textContent = ''; sub.textContent = ''; setStatus('');
		setRoomParam(0);
		loadRooms(true).then(function () {
			var b = last && roomsEl.querySelector('.td-room[data-room="' + last + '"]');
			if (b) { b.focus(); }
		}).catch(function (e) { setStatus(e.message); });
	}

	// 화면 높이에서 위쪽(헤더·관리 막대)을 뺀 만큼만 쓰도록 실제 위치를 잰다.
	function fitPage() {
		var grid = pageEl.querySelector('.td-chatgrid');
		var top = grid.getBoundingClientRect().top + window.scrollY;
		grid.style.setProperty('--td-chat-top', Math.round(top) + 'px');
	}

	function pageInit() {
		fitPage(); window.addEventListener('resize', fitPage); window.addEventListener('load', fitPage);
		var want = Number(new URLSearchParams(location.search).get('room')) || 0;
		sub.textContent = '';
		setStatus('불러오는 중… · Đang tải…');
		var first = Array.isArray(tdChat.rooms) ? (renderRooms(tdChat.rooms), Promise.resolve(tdChat.rooms)) : loadRooms(true);
		first.then(function (items) {
			setStatus('');
			var pick = null;
			items.forEach(function (r) { if (r.room_id === want) { pick = r; } });
			// 방을 열면 읽음 처리·재입장 안내가 남으므로, 주소로 지정한 방만 바로 연다.
			if (pick) { enterRoom(pick); }
		}).catch(function (e) { setStatus(e.message); });
		listTimer = setInterval(function () { if (!document.hidden) { loadRooms().catch(function () {}); } }, LIST_MS);
	}

	if (isPage) { pageInit(); return; }

	// 로그인 후 복귀·툴바 대화 목록·알림(?td_deal={ID}[&td_room={방}]): 파라미터를 지우고 대화 패널을 바로 연다.
	var params = new URLSearchParams(location.search);
	if (params.get('td_deal') === String(listingId)) {
		var roomId = Number(params.get('td_room')) || 0;
		params.delete('td_deal'); params.delete('td_room');
		history.replaceState(null, '', location.pathname + (params.toString() ? '?' + params : '') + location.hash);
		open(roomId);
	}
})();
