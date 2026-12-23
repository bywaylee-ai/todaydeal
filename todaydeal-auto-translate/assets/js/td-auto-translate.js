/* TodayDeal 자동번역 화면 연동.
 * 거래 채팅 패널(todaydeal chat.js)에 'AI 번역하기' 버튼을 더한다.
 * - 판매자·구매자의 선호 언어가 다를 때만(방 응답의 needs_translation) 버튼을 보여준다.
 * - 버튼을 켜면 상대방이 보낸 각 메시지 아래에, 원문은 그대로 둔 채 번역본을 동시에 표시한다.
 * - REST 응답에서 message_id → {content, translated} 사전을 수집해 뒤늦게 도착하는 번역도 반영한다.
 * (function(){ ... })()
 */
(function () {
	var panel = document.getElementById('td-chat');
	if (!panel || !window.fetch) { return; }

	var MSGS = window.__tdtMsgs = window.__tdtMsgs || {}; // message_id -> { content, translated }
	var needsTr = false;
	var btn = null;

	/* -------------------------------------------------------------
	 * 1) todaydeal REST 응답 가로채기: 번역 수집 + 방별 needs_translation
	 * ----------------------------------------------------------- */
	var origFetch = window.fetch.bind(window);
	window.fetch = function (input, init) {
		var url = typeof input === 'string' ? input : (input && input.url) || '';
		var promise = origFetch(input, init);
		if (url.indexOf('/chat-rooms') === -1) { return promise; }
		promise.then(function (res) {
			var clone;
			try { clone = res.clone(); } catch (e) { return; }
			clone.json().then(function (json) {
				var data = json && json.data;
				if (!data) { return; }
				// 단일 방 응답(POST 개설 / GET 상세): 번역 필요 여부를 현재 방에 반영
				if (typeof data.needs_translation === 'boolean' && typeof data.message_id === 'undefined') {
					setNeeds(data.needs_translation);
				} else if (data.items && data.items.length) {
					var first = data.items[0];
					if (first && 'message_id' in first) {
						// 메시지 목록 → 번역 수집
						data.items.forEach(colMsg);
					} else {
						// 방 목록 화면 → 현재 방이 없으므로 버튼 숨김
						setNeeds(false);
					}
				} else if (data.message_id) {
					// 메시지 전송(POST) 응답
					colMsg(data);
					// 전송 후 번역은 비동기 완료되어 폴링 목록에서 다시 수집된다.
				}
			}).catch(function () {});
		});
		return promise;
	};

	function colMsg(m) {
		if (!m || !m.message_id) { return; }
		MSGS[m.message_id] = { content: m.content, translated: m.translated_content };
	}

	/* -------------------------------------------------------------
	 * 2) 버튼 토글 → 번역 줄 동시 표시 / 숨김
	 * ----------------------------------------------------------- */
	function toggle() {
		var on = panel.classList.toggle('tdt-translating');
		if (btn) { btn.setAttribute('aria-pressed', on ? 'true' : 'false'); }
		if (on) { renderTranslations(); }
	}

	function setNeeds(v) {
		v = !!v;
		if (needsTr === v) { return; }
		needsTr = v;
		if (btn) { btn.style.display = needsTr ? '' : 'none'; }
	}

	function mountButton() {
		btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'tdt-translate-btn';
		btn.setAttribute('aria-pressed', 'false');
		btn.textContent = 'AI 번역하기 · Bản dịch AI';
		btn.addEventListener('click', toggle);
		var heading = panel.querySelector('.td-chat-head .td-chat-heading');
		(heading || panel).appendChild(btn);
		btn.style.display = 'none';
	}

	/* -------------------------------------------------------------
	 * 3) 버튼이 켜진 동안 상대방 메시지 아래 번역 줄을 (원문과 함께) 그린다.
	 *    내 메시지(is-mine)는 번역 대상이 아니어서 원문만 유지한다.
	 * ----------------------------------------------------------- */
	function renderTranslations() {
		var bubbles = panel.querySelectorAll('#td-chat-log li.td-msg.is-other');
		for (var i = 0; i < bubbles.length; i++) {
			var li = bubbles[i];
			var textEl = li.querySelector('.td-msg-text');
			if (!textEl) { continue; }
			var original = li.getAttribute('data-original') || textEl.textContent;
			var found = null;
			for (var id in MSGS) {
				var m = MSGS[id];
				if (m && m.content === original && m.translated) { found = m.translated; }
			}
			if (!found) { continue; }
			li.setAttribute('data-original', original);
			var tr = li.querySelector('.tdt-translation');
			if (tr) {
				if (tr.textContent !== found) { tr.textContent = found; }
			} else {
				tr = document.createElement('span');
				tr.className = 'tdt-translation';
				tr.textContent = found;
				li.appendChild(tr);
			}
		}
	}

	mountButton();
	renderTranslations();
	// 새 메시지 폴링과 번역 비동기 완료에 대응해 주기적으로 갱신.
	setInterval(function () { if (needsTr && panel.classList.contains('tdt-translating')) { renderTranslations(); } }, 700);
})();
