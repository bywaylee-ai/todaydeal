/**
 * 원하는 제품 알림.
 * - 목록 화면: 🔔 버튼·빈 결과 버튼(.td-alert-trigger) → 대화상자(#td-alert)
 * - 내 계정 › 내 알림: 같은 폼 + 전체 목록(끝난 알림 포함, 기간 변경·다시 켜기·삭제)
 * 기간: 1/5/7/10일 칩 또는 달력.
 */
(function () {
	'use strict';
	var form = document.getElementById('td-alert-form');
	if (!form || typeof tdAlert === 'undefined') { return; }

	var dlg = document.getElementById('td-alert');
	var keyword = document.getElementById('td-alert-keyword');
	var dateInput = document.getElementById('td-alert-date');
	var statusEl = document.getElementById('td-alert-status');
	var submitBtn = document.getElementById('td-alert-submit');
	var mine = document.getElementById('td-alert-mine');
	var list = document.getElementById('td-alert-list');
	var badges = document.querySelectorAll('.td-bell-count');
	var full = mine && mine.getAttribute('data-full') === '1';
	var chips = form.querySelectorAll('.td-alert-chips .td-chip');
	var lastTrigger = null;

	function addDays(ymd, days) {
		var p = ymd.split('-');
		return new Date(Date.UTC(+p[0], +p[1] - 1, +p[2] + days)).toISOString().slice(0, 10);
	}
	var MIN = tdAlert.today, MAX = addDays(tdAlert.today, tdAlert.maxDays);
	dateInput.min = MIN; dateInput.max = MAX;

	function syncChips() {
		for (var i = 0; i < chips.length; i++) {
			var on = dateInput.value === addDays(MIN, +chips[i].getAttribute('data-days'));
			chips[i].classList.toggle('is-active', on);
			chips[i].setAttribute('aria-pressed', on ? 'true' : 'false');
		}
	}
	function selectDays(days) { dateInput.value = addDays(MIN, days); syncChips(); }
	for (var i = 0; i < chips.length; i++) {
		chips[i].addEventListener('click', function () { selectDays(+this.getAttribute('data-days')); });
	}
	dateInput.addEventListener('change', syncChips);
	selectDays(5);

	function setStatus(msg, ok) {
		statusEl.textContent = msg || '';
		statusEl.className = 'td-alert-status' + (msg ? (ok ? ' is-ok' : ' is-error') : '');
	}

	function api(method, url, body) {
		return fetch(url, {
			method: method,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': tdAlert.nonce, 'Content-Type': 'application/json' },
			body: body ? JSON.stringify(body) : undefined
		}).then(function (r) {
			return r.json().then(function (j) {
				if (!r.ok) { throw new Error((j && (j.error && j.error.message || j.message)) || '요청에 실패했습니다.'); }
				return j.data || j;
			});
		});
	}
	function save(kw, city, until) {
		return api('POST', tdAlert.endpoint, { keyword: kw, city: city || '', expires_on: until });
	}

	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text != null) { n.textContent = text; }
		return n;
	}

	/* 목록의 한 줄: 키워드 · 지역 · ~종료일 (+ 받은 알림 수) [기간 변경|다시 켜기] [삭제] */
	function row(a) {
		var active = a.status === 'active';
		var li = el('li', active ? '' : 'is-expired');
		var info = el('div', 'td-alert-info');
		info.appendChild(el('strong', '', '"' + a.keyword + '"'));
		// 조각마다 따로 넣어 언어 주소에서 문구별로 번역되게 한다 (v0.6.0, ui-i18n.js).
		var meta = el('span', 'td-alert-meta');
		meta.appendChild(el('span', '', a.city_label || '전체 · Toàn quốc'));
		meta.appendChild(document.createTextNode(' · '));
		meta.appendChild(el('span', '', active ? '~' + a.expires_on : '종료됨 · Đã tắt (' + a.expires_on + ')'));
		if (full) {
			meta.appendChild(document.createTextNode(' · '));
			meta.appendChild(el('span', '', '받은 알림 ' + a.notified_count + '건'));
		}
		info.appendChild(meta);
		li.appendChild(info);

		var acts = el('div', 'td-alert-acts');
		if (full) {
			var d = el('input'); d.type = 'date'; d.min = MIN; d.max = MAX;
			d.value = active && a.expires_on >= MIN && a.expires_on <= MAX ? a.expires_on : addDays(MIN, 5);
			d.setAttribute('aria-label', '"' + a.keyword + '" 종료일');
			var ok = el('button', 'td-alert-act', active ? '기간 변경' : '다시 켜기');
			ok.type = 'button';
			ok.addEventListener('click', function () {
				ok.disabled = true;
				save(a.keyword, a.city, d.value).then(function (r) {
					setStatus('"' + r.keyword + '" 알림이 ' + r.expires_on + '까지 켜졌습니다. · Đã cập nhật.', true);
					return loadList();
				}).catch(function (e) { setStatus(e.message); ok.disabled = false; });
			});
			acts.appendChild(d); acts.appendChild(ok);
		}
		var del = el('button', 'td-alert-act is-del', '삭제');
		del.type = 'button';
		del.setAttribute('aria-label', '"' + a.keyword + '" 알림 삭제');
		del.addEventListener('click', function () {
			del.disabled = true;
			api('DELETE', tdAlert.endpoint + '/' + a.alert_id).then(loadList).catch(function (e) { setStatus(e.message); del.disabled = false; });
		});
		acts.appendChild(del);
		li.appendChild(acts);
		return li;
	}

	function renderList(items) {
		var active = items.filter(function (a) { return a.status === 'active'; });
		var shown = full ? active.concat(items.filter(function (a) { return a.status !== 'active'; })) : active;
		for (var b = 0; b < badges.length; b++) {
			badges[b].hidden = !active.length;
			badges[b].firstChild.nodeValue = String(active.length);
		}
		if (!mine) { return; }
		list.textContent = '';
		if (full) {
			mine.hidden = false;
			if (!shown.length) { list.appendChild(el('li', 'td-alert-empty', '아직 설정한 알림이 없습니다. · Chưa có thông báo.')); }
		} else {
			mine.hidden = !shown.length;
		}
		shown.forEach(function (a) { list.appendChild(row(a)); });
	}
	function loadList() {
		return api('GET', tdAlert.endpoint).then(function (d) { renderList(d.items || []); }).catch(function () {});
	}

	/* 대화상자(목록 화면) */
	function open(trigger) {
		if (!dlg) { return; }
		lastTrigger = trigger || null;
		setStatus('');
		if (typeof dlg.showModal === 'function') { dlg.showModal(); } else { dlg.setAttribute('open', ''); }
		keyword.focus(); keyword.select();
		loadList();
	}
	function close() {
		if (typeof dlg.close === 'function') { dlg.close(); } else { dlg.removeAttribute('open'); }
		if (lastTrigger) { lastTrigger.focus(); }
	}
	if (dlg) {
		var triggers = document.querySelectorAll('.td-alert-trigger');
		for (var t = 0; t < triggers.length; t++) {
			triggers[t].addEventListener('click', function () { open(this); });
		}
		document.getElementById('td-alert-close').addEventListener('click', close);
		dlg.addEventListener('click', function (e) { if (e.target === dlg) { close(); } });
		if (/[?&]td_alert=1/.test(location.search)) { open(); }
	} else {
		loadList(); // 내 계정 페이지
	}

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		var kw = keyword.value.trim();
		if (!kw) { setStatus('키워드를 입력해주세요. · Vui lòng nhập từ khóa.'); keyword.focus(); return; }
		if (!dateInput.value || dateInput.value < MIN || dateInput.value > MAX) {
			setStatus('종료일은 오늘부터 ' + tdAlert.maxDays + '일 이내로 선택해주세요.'); dateInput.focus(); return;
		}
		submitBtn.disabled = true;
		setStatus('저장 중… · Đang lưu…', true);
		save(kw, form.elements.city.value, dateInput.value)
			.then(function (a) {
				setStatus((a.updated ? '기존 알림 기간을 변경했습니다. ' : '알림이 설정되었습니다. ') + a.expires_on + '까지 "' + a.keyword + '" 거래글이 올라오면 이메일로 알려드려요. · Đã bật thông báo.', true);
				if (full) { keyword.value = ''; }
				return loadList();
			})
			.catch(function (err) { setStatus(err.message); })
			.then(function () { submitBtn.disabled = false; });
	});
})();
