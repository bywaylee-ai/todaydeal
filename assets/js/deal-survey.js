/* 딜 종료 설문 레이어 팝업 + 사유 선택 시트 (v0.11.0).
 * 거래 대화 패널(#td-chat) 위에 뜨는 레이어. chat.js 가 window.tdDealSurvey 로 호출한다.
 *  - open(roomId, {skip:true})  설문(3~4문항, 답에 따라 조건부 문항이 나타난다). 'submitted' | 'later' | 'none' 으로 resolve.
 *  - autoOpen(roomId)           종료 뒤 방에 들어올 때 자동으로 한 번만 띄운다.
 *  - ask(title, questions, ok)  사유 + 설문을 한 팝업에서 받는다(취소·문제 신고). { answers, touched } 또는 null.
 *  - seen(roomId)               이 방의 설문 팝업을 이미 띄웠는지.
 *  - choose(title, options)     단일 선택 시트(취소 사유·문제 신고). 고른 key 또는 null.
 */
(function () {
	var host = document.getElementById('td-chat');
	if (!host || !window.tdChat) { return; }

	var AUTO_MAX = 1;
	var layer = null, lastFocus = null, done = null;

	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text !== undefined) { n.textContent = text; }
		return n;
	}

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

	function finish(result) {
		if (!layer) { return; }
		layer.remove(); layer = null;
		var cb = done; done = null;
		if (lastFocus && lastFocus.focus && document.contains(lastFocus)) { lastFocus.focus(); }
		if (cb) { cb(result); }
	}

	/* 레이어 뼈대: 제목(ko + vi) · 닫기 · 본문. 바깥 클릭·Esc 는 dismiss 값으로 닫는다. */
	function openLayer(title, dismiss, build) {
		if (layer) { finish(dismiss); }
		lastFocus = document.activeElement;
		layer = el('div', 'td-sv-layer');
		var sheet = el('div', 'td-sv');
		sheet.setAttribute('role', 'dialog'); sheet.setAttribute('aria-modal', 'true'); sheet.setAttribute('aria-labelledby', 'td-sv-title');
		var head = el('div', 'td-sv-head');
		var h = el('h3', 'td-sv-title', title.ko); h.id = 'td-sv-title';
		if (title.vi) { h.appendChild(document.createTextNode(' ')); var vi = el('span', 'td-vi', title.vi); vi.lang = 'vi'; h.appendChild(vi); }
		var x = el('button', 'td-chat-icon td-sv-x'); x.type = 'button'; x.setAttribute('aria-label', '닫기 · Đóng'); x.textContent = '×';
		x.addEventListener('click', function () { finish(dismiss); });
		head.appendChild(h); head.appendChild(x);
		var body = el('div', 'td-sv-body');
		sheet.appendChild(head); sheet.appendChild(body);
		layer.appendChild(sheet); host.appendChild(layer);
		layer.addEventListener('click', function (e) { if (e.target === layer) { finish(dismiss); } });
		layer.addEventListener('keydown', function (e) {
			e.stopPropagation(); // 패널의 Esc(패널 닫기)·Tab 처리보다 먼저 가로챈다.
			if (e.key === 'Escape') { finish(dismiss); return; }
			if (e.key !== 'Tab') { return; }
			var f = Array.prototype.filter.call(sheet.querySelectorAll('button'), function (n) { return !n.disabled && n.tabIndex !== -1 && n.offsetParent !== null; });
			if (!f.length) { return; }
			if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
			else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
		});
		build(body);
		var first = body.querySelector('[role="radiogroup"] [aria-checked="true"]') || body.querySelector('button');
		(first || x).focus();
	}

	function legend(index, title) {
		var p = el('p', 'td-sv-q');
		var s = el('strong', '');
		s.appendChild(el('span', 'td-sv-n', index ? index + '. ' : ''));
		s.appendChild(document.createTextNode(title.ko));
		p.appendChild(s);
		var vi = el('span', 'td-vi', title.vi); vi.lang = 'vi';
		p.appendChild(vi);
		return p;
	}

	/* 1~5 버튼. 기본 3점. 버튼마다 짧은 뜻을 달고, 고른 점수의 뜻을 아래 한 줄로 다시 보여 준다. */
	function scaleField(q, index, state) {
		var wrap = el('div', 'td-sv-field');
		wrap.appendChild(legend(index, q.title));
		var group = el('div', 'td-sv-scale'); group.setAttribute('role', 'radiogroup'); group.setAttribute('aria-label', q.title.ko);
		var meaning = el('p', 'td-sv-meaning'); meaning.setAttribute('aria-live', 'polite');
		var btns = [];
		function select(score, byUser) {
			state.answers[q.id] = score;
			if (byUser) { state.touched[q.id] = true; }
			btns.forEach(function (b, i) {
				var on = i + 1 === score;
				b.setAttribute('aria-checked', on ? 'true' : 'false'); b.tabIndex = on ? 0 : -1;
			});
			var l = q.labels[score - 1];
			meaning.textContent = score + '점 · ' + l.ko + ' · ' + l.vi;
			if (byUser && state.onChange) { state.onChange(); }
		}
		q.labels.forEach(function (l) {
			var b = el('button', 'td-sv-score'); b.type = 'button'; b.setAttribute('role', 'radio');
			b.setAttribute('aria-label', l.score + '점: ' + l.ko);
			b.appendChild(el('span', 'td-sv-num', String(l.score)));
			b.appendChild(el('span', 'td-sv-lab', l.ko));
			b.addEventListener('click', function () { select(l.score, true); });
			b.addEventListener('keydown', function (e) {
				var d = (e.key === 'ArrowRight' || e.key === 'ArrowUp') ? 1 : ((e.key === 'ArrowLeft' || e.key === 'ArrowDown') ? -1 : 0);
				if (!d) { return; }
				e.preventDefault();
				var next = Math.min(5, Math.max(1, state.answers[q.id] + d));
				select(next, true); btns[next - 1].focus();
			});
			btns.push(b); group.appendChild(b);
		});
		wrap.appendChild(group); wrap.appendChild(meaning);
		select(q['default'] || 3, false);
		return wrap;
	}

	/* 단일 선택(사유). 기본 선택 없음. */
	function choiceField(q, index, state, onPick) {
		var wrap = el('div', 'td-sv-field');
		wrap.appendChild(legend(index, q.title));
		var group = el('div', 'td-sv-chips'); group.setAttribute('role', 'radiogroup'); group.setAttribute('aria-label', q.title.ko);
		var btns = [];
		q.options.forEach(function (o) {
			var b = el('button', 'td-sv-chip'); b.type = 'button'; b.setAttribute('role', 'radio'); b.setAttribute('aria-checked', 'false');
			b.appendChild(el('span', '', o.ko));
			var vi = el('span', 'td-vi', o.vi); vi.lang = 'vi'; b.appendChild(vi);
			b.addEventListener('click', function () {
				state.answers[q.id] = o.key; state.touched[q.id] = true;
				btns.forEach(function (x) { x.setAttribute('aria-checked', x === b ? 'true' : 'false'); });
				if (onPick) { onPick(o.key); }
				if (state.onChange) { state.onChange(); }
			});
			btns.push(b); group.appendChild(b);
		});
		wrap.appendChild(group);
		return wrap;
	}

	function actions(body, okLabel, laterLabel, onOk, dismiss) {
		var msg = el('p', 'td-sv-msg'); msg.setAttribute('role', 'status');
		var row = el('div', 'td-sv-actions');
		var ok = el('button', 'td-btn', okLabel); ok.type = 'button';
		var later = el('button', 'td-btn is-ghost', laterLabel); later.type = 'button';
		ok.addEventListener('click', function () { onOk(ok, msg); });
		later.addEventListener('click', function () { finish(dismiss); });
		row.appendChild(ok); row.appendChild(later);
		body.appendChild(msg); body.appendChild(row);
		return ok;
	}

	/* 조건부 문항: when 조건 중 하나라도 맞으면 보인다. { id, max } = 점수가 max 이하, { id, in } = 고른 값이 목록 안. 서버(TD_Deal_Survey::applies)와 같은 규칙. */
	function shown(q, answers) {
		if (!q.when || !q.when.length) { return true; }
		return q.when.some(function (c) {
			var v = answers[c.id];
			return (c.max !== undefined && typeof v === 'number' && v <= c.max) || (!!c['in'] && c['in'].indexOf(v) !== -1);
		});
	}

	/* 문항을 모두 그려 두고, 답이 바뀔 때마다 조건부 문항을 보이거나 숨기고 번호를 다시 매긴다. */
	function fields(body, questions, state) {
		var rows = questions.map(function (q) {
			var wrap = q.kind === 'choice' ? choiceField(q, 1, state) : scaleField(q, 1, state);
			body.appendChild(wrap);
			return { q: q, wrap: wrap };
		});
		function refresh() {
			var n = 0;
			rows.forEach(function (r) {
				var on = shown(r.q, state.answers);
				r.wrap.hidden = !on;
				if (on) { n++; r.wrap.querySelector('.td-sv-n').textContent = n + '. '; }
			});
		}
		state.onChange = refresh;
		refresh();
		return {
			/* 보이는 문항의 답만 모은다. 필수 선택 문항이 비어 있으면 missing 에 담는다. */
			collect: function () {
				var out = { answers: {}, touched: [], missing: null };
				rows.forEach(function (r) {
					if (r.wrap.hidden) { return; }
					var v = state.answers[r.q.id];
					if (r.q.kind === 'choice' && !v) { if (r.q.required !== false && !out.missing) { out.missing = r.q; } return; }
					out.answers[r.q.id] = v;
					if (state.touched[r.q.id]) { out.touched.push(r.q.id); }
				});
				return out;
			}
		};
	}

	var NOTE = '응답은 상대방에게 보이지 않아요 · Bên kia không thấy câu trả lời';
	var PICK = '선택하지 않은 항목이 있어요 · Vui lòng chọn một mục';

	function open(roomId, opts) {
		opts = opts || {};
		return api('chat-rooms/' + roomId + '/survey').then(function (s) {
			if (!s.pending || !s.questions) { return 'none'; }
			mark(roomId);
			return new Promise(function (resolve) {
				openLayer(s.title, 'later', function (body) {
					var state = { answers: {}, touched: {} };
					body.appendChild(el('p', 'td-sv-note', NOTE));
					var form = fields(body, s.questions, state);
					actions(body, '제출 · Gửi', opts.skip ? '건너뛰기 · Bỏ qua' : '나중에 · Để sau', function (ok, msg) {
						var r = form.collect();
						if (r.missing) { msg.textContent = PICK; return; }
						ok.disabled = true;
						api('chat-rooms/' + roomId + '/survey', 'POST', { answers: r.answers, touched: r.touched })
							.then(function () { finish('submitted'); })
							.catch(function (e) { ok.disabled = false; msg.textContent = e.message; });
					}, 'later');
				});
				done = resolve;
			});
		}).catch(function () { return 'none'; });
	}

	/* 사유 + 설문을 한 팝업에서 받는다(거래 취소 · 문제 신고). 저장은 부른 쪽(chat.js)이 딜 요청과 함께 한다. */
	function ask(title, questions, okLabel, note) {
		return new Promise(function (resolve) {
			openLayer(title, null, function (body) {
				var state = { answers: {}, touched: {} };
				body.appendChild(el('p', 'td-sv-note', note || NOTE));
				var form = fields(body, questions, state);
				actions(body, okLabel || '확인 · Xác nhận', '닫기 · Đóng', function (ok, msg) {
					var r = form.collect();
					if (r.missing) { msg.textContent = PICK; return; }
					finish({ answers: r.answers, touched: r.touched });
				}, null);
			});
			done = resolve;
		});
	}

	function seenKey(roomId) { return 'tdSurveySeen:' + roomId; }

	function seenCount(roomId) {
		try { return Number(localStorage.getItem(seenKey(roomId))) || 0; } catch (e) { return 0; }
	}
	function mark(roomId) {
		try { localStorage.setItem(seenKey(roomId), String(seenCount(roomId) + 1)); } catch (e) {}
	}

	/* 자동 팝업은 방마다 한 번만. 그 뒤로는 대화창의 「설문 하기」 버튼으로만 연다. */
	function autoOpen(roomId) {
		if (layer || seenCount(roomId) >= AUTO_MAX) { return; }
		open(roomId);
	}

	function choose(title, options, okLabel) {
		return new Promise(function (resolve) {
			openLayer(title, null, function (body) {
				var state = { answers: {}, touched: {} }, ok;
				body.appendChild(choiceField({ id: 'pick', title: { ko: '하나를 선택해 주세요', vi: 'Chọn một mục' }, options: options }, 0, state, function () { ok.disabled = false; }));
				ok = actions(body, okLabel || '확인 · Xác nhận', '닫기 · Đóng', function () { finish(state.answers.pick || null); }, null);
				ok.disabled = true;
			});
			done = resolve;
		});
	}

	window.tdDealSurvey = { open: open, autoOpen: autoOpen, choose: choose, ask: ask, markSeen: mark, seen: function (roomId) { return seenCount(roomId) >= AUTO_MAX; }, isOpen: function () { return !!layer; } };
})();
