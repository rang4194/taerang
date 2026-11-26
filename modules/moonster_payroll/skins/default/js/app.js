/* moonster_payroll 화면 (index.html 의 #mpx-data 자료로 그림) */
(function () {
	'use strict';

	var APP_VER = '0.18.2'; // conf/info.xml 버전과 같게 (다르면 제목 옆 버전이 빨갛게 + 경고 줄)
	var app, D, SCREEN, MID, PAY, ADMIN, BASE, GOOGLE;
	var C = {};

	/* ── 작은 도구 ── */
	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function num(n) { return (Number(n) || 0).toLocaleString('ko-KR'); }
	function mon(attr) { return parseInt(String(attr).slice(4), 10) + '월'; }
	function ymDash(attr) { return String(attr).slice(0, 4) + '-' + String(attr).slice(4); }
	function dt(s) { s = String(s || ''); return s.length >= 12 ? s.slice(0, 4) + '-' + s.slice(4, 6) + '-' + s.slice(6, 8) + ' ' + s.slice(8, 10) + ':' + s.slice(10, 12) : ''; }
	function url(params) {
		var u = BASE;
		Object.keys(params || {}).forEach(function (k) {
			if (params[k] !== '' && params[k] != null) {
				u += (u.indexOf('?') >= 0 ? '&' : '?') + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
			}
		});
		return u;
	}
	function detailUrl(bizno) { return url({ biz: bizno }); }
	function csrf() {
		var m = document.querySelector('meta[name="csrf-token"]');
		return m ? m.getAttribute('content') : '';
	}
	function hidden(fields) {
		var h = '<input type="hidden" name="_rx_csrf_token" value="' + esc(csrf()) + '"><input type="hidden" name="mid" value="' + esc(MID) + '"><input type="hidden" name="pay" value="' + esc(PAY) + '">';
		Object.keys(fields || {}).forEach(function (k) {
			h += '<input type="hidden" name="' + esc(k) + '" value="' + esc(fields[k]) + '">';
		});
		return h;
	}
	function form(act, fields, inner, attrs) {
		return '<form action="./" method="post" ' + (attrs || '') + '>' + hidden(Object.assign({ act: act }, fields || {})) + inner + '</form>';
	}
	function call(act, params, ok, fail) {
		params = Object.assign({ mid: MID, pay: PAY }, params || {});
		if (typeof window.exec_json !== 'function') {
			if (fail) fail({ message: '화면 스크립트를 불러오지 못했습니다. 새로 고쳐 주세요.' });
			return;
		}
		window.exec_json('moonster_payroll.' + act, params, function (d) { ok && ok(d); }, function (d) {
			if (fail) fail(d || {});
			return false;
		});
	}
	function badge(status, text, extra) {
		var c = C[status] || C['미분류'] || ['#eceef2', '#4a5263', '#8a92a1'];
		return '<span class="mpx-badge' + (extra ? ' ' + extra : '') + '" style="background:' + c[0] + ';color:' + c[1] + '">' + esc(text) + '</span>';
	}
	function dot(status) {
		var c = C[status] || ['', '', '#8a92a1'];
		return '<span class="mpx-cdot" style="background:' + c[2] + '" aria-hidden="true"></span>';
	}
	function obBadge(ob) {
		if (!ob) return '';
		return '<span class="mpx-ob is-' + ({ '월별': 'm', '반기': 'h', '해지': 'x' }[ob] || 'o') + '">' + esc(ob) + '</span>';
	}
	function statusOptions(cur, first) {
		var h = first ? '<option value="">' + esc(first) + '</option>' : '';
		(D.statuses || []).forEach(function (s) { h += '<option' + (s === cur ? ' selected' : '') + '>' + esc(s) + '</option>'; });
		return h;
	}
	function typeOptions(cur, first) {
		var h = first ? '<option value="">' + esc(first) + '</option>' : '';
		(D.allow_types || []).forEach(function (s) { h += '<option' + (s === cur ? ' selected' : '') + '>' + esc(s) + '</option>'; });
		return h;
	}
	function sheetNote() {
		var s = D.sheet || {};
		if (s.error === 'not_ready') {
			return '<div class="mpx-flash is-warn"><p>구글 시트 설정이 아직 없어요.' + (ADMIN ? ' <a href="' + esc(url({ view: 'config', tab: 'sheet' })) + '">설정 › 구글 시트</a>에서 시트 주소를 넣어 주세요.' : ' 관리자에게 설정을 부탁해 주세요.') + '</p></div>';
		}
		if (s.error === 'not_loaded') {
			return '<div class="mpx-flash is-warn mpx-first"><p>아직 시트를 불러오지 않았어요. 오른쪽 위 ⟳ <b>시트 업데이트하기</b>를 누르면 내 구글 계정으로 불러와요.</p><button type="button" class="mpx-btn is-primary is-small" data-sact="first">지금 불러오기</button></div>';
		}
		if (s.error) {
			return '<div class="mpx-flash is-danger"><p>' + esc(s.error) + '</p></div>';
		}
		return '';
	}
	/* ── 시트 업데이트하기 (머리 ⟳ · 노란 줄 · 파란 알약 · 팝업) ── */
	var S = { modal: null, check: null, other: null, timer: 0 };
	var ICON_OK = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12l5 5L20 7"></path></svg>';
	function syncOn() { return (SCREEN === 'list' || SCREEN === 'upload' || SCREEN === 'detail') && D.me && D.me.sheet_ready; }
	function emptyWord(v) { return v === '' ? '빈칸' : v; }
	function changeItems(items) {
		return items.map(function (it) {
			return '<span class="mpx-chg"><span class="mpx-chg-c">' + (it.m ? esc(it.m) + ' ' : '') + esc(it.col) + '</span><s>' + esc(emptyWord(it.from)) + '</s><span aria-hidden="true">→</span><b>' + esc(emptyWord(it.to)) + '</b>'
				+ (it.tag ? '<span class="mpx-chg-tag is-' + esc(it.tone || 'gray') + '">' + esc(it.tag) + '</span>' : '') + '</span>';
		}).join('');
	}
	function checksBlock(checks) {
		if (!checks || !checks.length) return '';
		var h = '<div class="mpx-sbox is-red"><div class="mpx-sbox-h"><b>점검 필요 ' + checks.length + '곳</b><span>DB에는 소득이 있는데 시트 칸이 비어 있어요</span></div>';
		checks.forEach(function (k) {
			h += '<div class="mpx-srow is-check"><b>' + esc(k.company) + '</b><span class="mpx-hint">' + esc(k.m) + '</span><span class="mpx-chg-col"><span>DB <b>' + esc(k.db) + '</b></span><span class="mpx-red is-xs">시트 ' + esc(k.col) + ' 칸 빈칸</span></span><a href="' + esc(detailUrl(k.bizno)) + '">상세 보기</a></div>';
		});
		return h + '</div>';
	}
	/* 저장 전 확인 (개선안 6·15): 이미 저장된 자료를 바꾸는 곳 + 머리 줄로 짐작한 탭 */
	function saveChoiceFields(form, choices) {
		['replace_teams', 'skip_teams'].forEach(function (name) {
			var field = form.querySelector('input[name="' + name + '"]');
			if (!field) {
				field = document.createElement('input');
				field.type = 'hidden'; field.name = name; form.appendChild(field);
			}
			field.value = JSON.stringify(choices[name]);
		});
	}
	function saveCheckHtml(m) {
		var h = '<span class="mpx-sm-h"><b id="mpx-sm-t" class="mpx-sm-t">' + esc(m.title) + '</b></span>';
		if (m.found.some(function (f) { return f.source === 'teams'; })) {
			h += '<div class="mpx-actions"><button type="button" class="mpx-btn is-small" data-sact="sc-replace">모두 엑셀로 바꾸기</button><button type="button" class="mpx-btn is-small" data-sact="sc-skip">팀스 자료 둔 곳 건너뛰기</button></div>';
		}
		if (m.found.length) {
			h += '<div class="mpx-sc"><b class="mpx-sc-t">이미 저장된 자료 ' + m.found.length + '곳을 바꿔요</b>';
			m.found.forEach(function (f) {
				if (f.source === 'teams') {
					h += '<div class="mpx-sc-r"><b>' + esc(f.company || bizFmt(f.bizno)) + ' · ' + esc(mon(f.attr)) + ' 귀속</b><span class="mpx-warn">팀스 자료(' + esc(shortDt(f.at)) + ') 있음</span><select data-team-choice="' + esc(f.bizno + f.attr) + '" data-file="' + esc(f.file_srl) + '" aria-label="팀스 자료 ' + esc(f.company) + ' 처리"><option value="">골라 주세요</option><option value="replace">엑셀로 바꾸기</option><option value="skip">건너뛰기</option></select></div>';
					return;
				}
				h += '<div class="mpx-sc-r"><b>' + esc(f.company || bizFmt(f.bizno)) + '</b><span>' + esc(mon(f.attr)) + ' 귀속</span><span class="mpx-hint">지금: ' + esc(countsText(f.counts)) + ' (' + esc(f.nick || '') + ' ' + esc(shortDt(f.at)) + ')' + (f.next ? ' → 새 파일: ' + esc(f.next) : ' → 새 파일로 바뀜') + '</span></div>';
			});
			h += '</div>';
		}
		if (m.tabs.length) {
			h += '<div class="mpx-sc is-tab"><b class="mpx-sc-t">확인할 탭이 있어요 (' + m.tabs.length + '개 파일)</b>';
			m.tabs.forEach(function (t) { h += '<div class="mpx-sc-r"><b>' + esc(t.name) + '</b><span class="mpx-hint">' + esc(t.text) + '</span></div>'; });
			h += '</div>';
		}
		if (m.blocked.length) h += '<span class="mpx-desc mpx-red">' + esc(m.blocked.join(', ')) + ' : 같은 소득 탭을 고르기 전엔 저장하지 않아요.</span>';
		if (m.note) h += '<span class="mpx-hint">' + esc(m.note) + '</span>';
		h += '<span class="mpx-actions is-end"><button type="button" class="mpx-btn" data-sact="close">' + (m.go ? '취소' : '닫기') + '</button>' + (m.go ? '<button type="button" class="mpx-btn is-primary" data-sact="sc-go">' + esc(m.ok) + '</button>' : '') + '</span>';
		return h;
	}
	function checkExisting(items, done) {
		if (!items.length) { done([]); return; }
		call('procMoonsterPayrollExisting', { items: JSON.stringify(items) }, function (d) { done((d && d.found) || []); }, function () { done([]); });
	}
	function tabText(p) {
		var st = planOf(p), parts = [];
		(p.plan || []).forEach(function (x, i) { if (!x.skip) parts.push('"' + x.sheet + '" → ' + (st.types[i] ? TAB_KO[st.types[i]] : '안 읽음')); });
		var dup = planDup(p);
		return parts.join(' · ') + (dup ? ' · ' + TAB_KO[dup] + ' 탭 2개 → 아직 안 고름' : st.merge ? ' · 합쳐서 읽음' : '');
	}
	function renderModal() {
		var root = document.getElementById('mpx-modal-root');
		if (!root) return;
		var m = S.modal;
		if (!m) { root.innerHTML = ''; return; }
		var h = '<div class="mpx-modal" data-sact="bg"><div class="mpx-dialog is-sync" role="dialog" aria-modal="true" aria-labelledby="mpx-sm-t" tabindex="-1">';
		if (m.kind === 'loading') {
			h += '<b id="mpx-sm-t" class="mpx-sm-t">시트 읽는 중…</b><span class="mpx-hint">내 구글 계정으로 시트를 읽고 있어요. 바뀐 사업장이 있으면 골라서 반영할 수 있어요.</span>';
		} else if (m.kind === 'need') {
			h += '<b id="mpx-sm-t" class="mpx-sm-t">구글 계정을 연결해 주세요</b><span class="mpx-desc">시트는 누른 사람의 구글 계정으로 읽어요. 처음 한 번만 연결하면 다음부터는 버튼만 누르면 돼요. 시트를 볼 수 있는 계정이어야 해요.</span>';
			if (D.me.oauth_ready) h += '<span class="mpx-actions is-end"><button type="button" class="mpx-btn" data-sact="close">취소</button><a class="mpx-btn is-primary" href="' + esc(GOOGLE) + '">구글 계정 연결</a></span>';
			else h += '<span class="mpx-hint">관리자가 설정 › 권한에서 구글 OAuth 클라이언트를 먼저 넣어야 해요.</span><span class="mpx-actions is-end"><button type="button" class="mpx-btn" data-sact="close">닫기</button></span>';
		} else if (m.kind === 'error') {
			h += '<b id="mpx-sm-t" class="mpx-sm-t">시트를 읽지 못했어요</b><span class="mpx-desc mpx-red">' + esc(m.text) + '</span><span class="mpx-actions is-end"><button type="button" class="mpx-btn is-primary" data-sact="close">닫기</button></span>';
		} else if (m.kind === 'first') {
			h += '<div class="mpx-sm-ok"><span class="mpx-okdot">' + ICON_OK + '</span><span><b id="mpx-sm-t" class="mpx-sm-t">시트를 처음 불러왔어요</b><span class="mpx-hint">' + esc(mon(PAY.replace('-', ''))) + ' 지급 사업장 ' + num(m.rows) + '곳 · 화면을 새로 고쳐요</span></span></div><span class="mpx-actions is-end"><button type="button" class="mpx-btn is-primary" data-sact="reload">새로 보기</button></span>';
		} else if (m.kind === 'nochg') {
			h += '<b id="mpx-sm-t" class="mpx-sm-t">시트에서 바뀐 것이 없어요</b><span class="mpx-hint">' + esc(m.fetched) + ' 내 구글 계정으로 확인 · 탭 ' + esc(m.tab) + '</span>' + checksBlock(m.checks)
				+ '<span class="mpx-actions is-end"><button type="button" class="mpx-btn is-primary" data-sact="' + (m.reload ? 'reload' : 'close') + '">닫기</button></span>';
		} else if (m.kind === 'pick') {
			var n = m.changes.filter(function (c) { return m.on[c.bizno]; }).length;
			h += '<span class="mpx-sm-h"><b id="mpx-sm-t" class="mpx-sm-t">시트에서 바뀐 사업장 ' + m.changes.length + '곳</b><span class="mpx-hint">' + esc(m.fetched) + ' 내 구글 계정으로 읽음 · 체크한 사업장만 화면에 반영해요</span></span>';
			h += '<div class="mpx-sbox"><label class="mpx-sbox-h is-all"><input type="checkbox" data-sact="all"' + (n === m.changes.length ? ' checked' : '') + '>전체 선택</label>';
			m.changes.forEach(function (c) {
				h += '<label class="mpx-srow"><input type="checkbox" data-sact="one" data-v="' + esc(c.bizno) + '"' + (m.on[c.bizno] ? ' checked' : '') + '><b>' + esc(c.company) + (c.req ? ' <span class="mpx-chg-tag is-red">요청</span>' : '') + '</b><span class="mpx-chg-col">' + changeItems(c.items) + '</span></label>';
			});
			h += '</div>' + checksBlock(m.checks);
			h += '<span class="mpx-hint">고르지 않은 사업장은 지금 화면 그대로 두고, 노란 줄에 계속 남아요. 점검 필요는 시트나 업로드 자료를 확인하라는 표시예요(반영과 상관없음).</span>';
			h += '<span class="mpx-actions is-end"><button type="button" class="mpx-btn" data-sact="close">취소</button><button type="button" class="mpx-btn is-primary" data-sact="apply"' + (n && !m.busy ? '' : ' disabled') + '>' + (m.busy ? '반영하는 중…' : '고른 ' + n + '곳 반영하기') + '</button></span>';
		} else if (m.kind === 'done') {
			h += '<div class="mpx-sm-ok"><span class="mpx-okdot">' + ICON_OK + '</span><span><b id="mpx-sm-t" class="mpx-sm-t">' + num(m.applied) + '곳 반영했어요</b><span class="mpx-hint">' + (m.all && m.forced ? '시트 머리글이 바뀌어 전체를 반영했어요' : (m.left ? '고르지 않은 ' + num(m.left) + '곳은 노란 줄에 남아요' : '시트와 화면이 같아요')) + '</span></span></div><span class="mpx-actions is-end"><button type="button" class="mpx-btn is-primary" data-sact="reload">새로 보기</button></span>';
		} else if (m.kind === 'save-check') {
			h += saveCheckHtml(m);
		} else if (m.kind === 'other') {
			var c = m.cache, list = c.applied || [];
			h += '<span class="mpx-sm-h"><b id="mpx-sm-t" class="mpx-sm-t">' + esc(c.by_nick || '다른 사람') + ' 님이 ' + esc(c.saved_at) + '에 시트를 업데이트했어요</b><span class="mpx-hint">' + (list.length ? '반영된 사업장 ' + list.length + '곳' + (c.pay && c.pay !== PAY.replace('-', '') ? ' · ' + esc(mon(c.pay)) + ' 지급 화면에서 반영' : '') : '이 지급월에 바뀐 사업장은 없어요') + ' · 지금 화면은 그 전 내용이에요</span></span>';
			if (list.length) {
				h += '<div class="mpx-sbox">';
				list.forEach(function (x) { h += '<div class="mpx-srow is-ro"><b>' + esc(x.company) + '</b><span class="mpx-chg-col">' + changeItems(x.items || []) + '</span></div>'; });
				h += '</div>';
			}
			h += '<span class="mpx-actions is-end"><button type="button" class="mpx-btn" data-sact="close">닫기</button><button type="button" class="mpx-btn is-primary" data-sact="reload">같이 반영하기' + (list.length ? ' (' + list.length + '곳)' : '') + '</button></span>';
		}
		h += '</div></div>';
		root.innerHTML = h;
		var dlg = root.querySelector('.mpx-dialog');
		if (dlg && !dlg.contains(document.activeElement)) dlg.focus();
	}
	function closeModal() { S.modal = null; renderModal(); }
	function openSync(opts) {
		opts = opts || {};
		if (!D.me.gauth_on) { S.modal = { kind: 'need' }; renderModal(); return; }
		S.modal = { kind: 'loading' };
		renderModal();
		call('procMoonsterPayrollSheetDiff', { reuse: opts.reuse ? 'Y' : '' }, function (d) {
			if (!S.modal) return;
			if (d.need_google) { S.modal = { kind: 'need' }; renderModal(); return; }
			if (d.first) { S.modal = { kind: 'first', rows: d.rows || 0 }; renderModal(); return; }
			var ch = d.changes || [];
			if (!ch.length) { S.modal = { kind: 'nochg', fetched: d.fetched, tab: d.tab, checks: d.checks || [], reload: !!S.check && S.check.changed > 0 }; renderModal(); return; }
			var on = {};
			ch.forEach(function (c) { on[c.bizno] = opts.only === 'req' ? !!c.req : true; });
			S.modal = { kind: 'pick', changes: ch, checks: d.checks || [], on: on, hash: d.hash, fetched: d.fetched };
			renderModal();
		}, function (x) { S.modal = { kind: 'error', text: (x && x.message) || '처리하지 못했습니다.' }; renderModal(); });
	}
	function applySync() {
		var m = S.modal;
		var pick = m.changes.filter(function (c) { return m.on[c.bizno]; }).map(function (c) { return c.bizno; });
		if (!pick.length) return;
		m.busy = true;
		renderModal();
		call('procMoonsterPayrollSheetApply', { biznos: pick.join(','), hash: m.hash }, function (d) {
			S.modal = { kind: 'done', applied: d.applied || 0, left: d.left || 0, all: !!d.all, forced: !!d.all && pick.length < m.changes.length };
			renderModal();
		}, function (x) { S.modal = { kind: 'error', text: (x && x.message) || '반영하지 못했습니다.' }; renderModal(); });
	}
	function renderNotice() {
		var el = document.getElementById('mpx-notice');
		if (!el) return;
		var c = S.check;
		if (!c || !c.changed) { el.hidden = true; el.innerHTML = ''; return; }
		el.hidden = false;
		el.className = 'mpx-notice';
		el.setAttribute('role', 'status');
		el.innerHTML = '<span class="mpx-notice-i" aria-hidden="true">!</span><b>시트가 바뀌었어요</b><span class="mpx-notice-s">' + esc(c.checked) + ' 확인 · ⟳ 시트 업데이트하기로 고른 사업장만 반영돼요</span><span class="mpx-notice-b">'
			+ '<button type="button" data-sact="see-all">바뀜 <b>' + num(c.changed) + '</b>곳 ›</button>'
			+ (c.req ? '<button type="button" class="is-red" data-sact="see-req">요청 <b>' + num(c.req) + '</b>곳 ›</button>' : '') + '</span>';
	}
	function renderSyncAt() {
		var el = document.getElementById('mpx-sync');
		if (!el) return;
		var o = S.other;
		if (o) {
			var n = (o.applied || []).length;
			el.innerHTML = '<button type="button" class="mpx-pill-other" data-sact="see-other" title="다른 사람이 시트를 업데이트했어요 · 눌러서 보고 같이 반영"><span aria-hidden="true"></span>' + esc(o.by_nick || '다른 사람') + ' 님 ' + esc(o.saved_at) + ' 업데이트' + (n ? ' · ' + n + '곳 보기' : ' · 보기') + ' ›</button>';
		}
	}
	function runCheck() {
		if (!syncOn() || document.hidden) return;
		S.last = Date.now();
		call('procMoonsterPayrollSheetCheck', {}, function (d) {
			var c = d.cache || {};
			var mine = D.sheet || {};
			if (c.saved && c.saved > (mine.saved || 0) && c.hash !== mine.hash) {
				if (c.by_member !== D.me.srl) { S.other = c; renderSyncAt(); }
			}
			S.check = d.skip ? null : { changed: d.changed || 0, req: d.req || 0, checked: d.checked || '' };
			renderNotice();
		}, function () { });
	}
	function bindSync() {
		var root = document.getElementById('mpx-modal-root');
		var btn = document.getElementById('mpx-sync-btn');
		if (btn) btn.addEventListener('click', function () { closePops(); openSync({}); });
		var gb = document.getElementById('mpx-gbtn'), gp = document.getElementById('mpx-gpop');
		if (gb && gp) {
			gb.addEventListener('click', function (e) {
				e.stopPropagation();
				var open = gp.hidden;
				closePops();
				gp.hidden = !open;
				gb.setAttribute('aria-expanded', String(open));
			});
		}
		document.addEventListener('click', function (e) {
			var b = e.target.closest('[data-sact]');
			if (b) {
				var a = b.getAttribute('data-sact');
				if (a === 'bg') { if (e.target === b) { var cb = S.modal && S.modal.cancel; closeModal(); if (cb) cb(); } return; }
				if (a === 'close') { var cc = S.modal && S.modal.cancel; closeModal(); if (cc) cc(); return; }
				if (a === 'reload') { location.reload(); return; }
				if (a === 'apply') { applySync(); return; }
				if (a === 'see-all') { openSync({ reuse: true }); return; }
				if (a === 'see-req') { openSync({ reuse: true, only: 'req' }); return; }
				if (a === 'see-other') { S.modal = { kind: 'other', cache: S.other }; renderModal(); return; }
				if (a === 'first') { openSync({}); return; }
				if (a === 'sc-replace' || a === 'sc-skip') {
					root.querySelectorAll('[data-team-choice]').forEach(function (sel) { sel.value = a === 'sc-replace' ? 'replace' : 'skip'; });
					return;
				}
				if (a === 'sc-go') {
					var go = S.modal && S.modal.go, choices = {replace_teams:{}, skip_teams:[]};
					var selects = Array.from(root.querySelectorAll('[data-team-choice]'));
					var missing = selects.find(function (sel) { return !sel.value; });
					if (missing) { missing.focus(); return; }
					selects.forEach(function (sel) {
						var key = sel.getAttribute('data-team-choice');
						if (sel.value === 'replace') choices.replace_teams[key] = Number(sel.getAttribute('data-file'));
						else choices.skip_teams.push(key);
					});
					closeModal(); if (go) go(choices); return;
				}
				if (a === 'all' || a === 'one') return; // change 에서 처리
			}
			if (gp && !gp.hidden && !e.target.closest('.mpx-gwrap')) { gp.hidden = true; gb.setAttribute('aria-expanded', 'false'); }
			var menu = document.querySelector('.mpx-menu[open]');
			if (menu && !e.target.closest('.mpx-menu')) menu.removeAttribute('open');
		});
		document.addEventListener('change', function (e) {
			var t = e.target, a = t.getAttribute && t.getAttribute('data-sact');
			if (!a || !S.modal || S.modal.kind !== 'pick') return;
			var m = S.modal;
			if (a === 'all') m.changes.forEach(function (c) { m.on[c.bizno] = t.checked; });
			if (a === 'one') m.on[t.getAttribute('data-v')] = t.checked;
			renderModal();
		});
		if (syncOn()) {
			setTimeout(runCheck, 4000);
			S.timer = setInterval(runCheck, 600000);
			document.addEventListener('visibilitychange', function () { if (!document.hidden && S.last && Date.now() - S.last > 600000) runCheck(); });
		}
	}
	/* 화면 전체 Esc: 큰 팝업 → 구글 창 → 계정 메뉴 → 화면별 작은 창 */
	var escHooks = [];
	function closePops() {
		var gp = document.getElementById('mpx-gpop'), gb = document.getElementById('mpx-gbtn');
		if (gp && !gp.hidden) { gp.hidden = true; if (gb) gb.setAttribute('aria-expanded', 'false'); return true; }
		var menu = document.querySelector('.mpx-menu[open]');
		if (menu) { menu.removeAttribute('open'); return true; }
		return false;
	}
	function bindEsc() {
		document.addEventListener('keydown', function (e) {
			if (e.key !== 'Escape' && e.key !== 'Esc') return;
			if (S.modal) { if (!(S.modal.kind === 'pick' && S.modal.busy)) { var cx = S.modal.cancel; closeModal(); if (cx) cx(); } return; }
			if (closePops()) return;
			for (var i = 0; i < escHooks.length; i++) { if (escHooks[i]()) return; }
		});
	}
	function attrsPrevCur() { return D.attrs || []; }

	/* ── 1. 사업장 현황 ── */
	var L = { q: '', ob: 'all', w: 'all', g: {}, k: {} };
	try { var saved = JSON.parse(sessionStorage.getItem('mpx-list') || 'null'); if (saved) { L.ob = saved.ob || 'all'; L.g = saved.g || {}; L.k = saved.k || {}; L.w = saved.w || 'all'; } } catch (e) { }
	function saveL() { try { sessionStorage.setItem('mpx-list', JSON.stringify({ ob: L.ob, g: L.g, k: L.k, w: L.w })); } catch (e) { } }

	function hitQ(r, q) {
		if (!q) return true;
		var qd = q.replace(/[-\s]/g, '');
		return r.company.indexOf(q) >= 0 || r.bizno_fmt.indexOf(q) >= 0 || (qd !== '' && r.bizno.indexOf(qd) >= 0) || (r.ceo && r.ceo.indexOf(q) >= 0);
	}
	function inOb(r, ob) { return ob === 'all' || r.ob === ob; }
	function cellKeys(r) {
		var keys = {};
		r.cells.forEach(function (c) { if (c.status !== '') keys[c.status === '미분류' ? '미분류' : c.key] = true; });
		return Object.keys(keys);
	}
	function kwHit(r, g) {
		var sel = Object.keys(L.k).filter(function (id) { return L.k[id] && id.indexOf(g + ':') === 0; }).map(function (id) { return id.slice(g.length + 1); });
		if (!sel.length) return true;
		var tags = g === 'mmemo' ? r.mk : r.sk;
		return sel.some(function (t) { return tags.indexOf(t) >= 0; });
	}
	function groupHit(r, g) {
		if (g === 'sum') return !!r.sum;
		if (g === 'note') return !!r.note;
		if (g === 'mmemo') return !!r.mmemo && kwHit(r, 'mmemo');
		if (g === 'memo') return !!r.memo && kwHit(r, 'memo');
		return false;
	}

	function renderList(soft) {
		var rows = D.rows || [];
		var at = attrsPrevCur();
		var m = mon(at[1]);
		var obs = [['all', '전체'], ['월별', '월별'], ['반기', '반기'], ['해지', '해지']];
		var obCount = {};
		obs.forEach(function (o) { obCount[o[0]] = rows.filter(function (r) { return inOb(r, o[0]); }).length; });
		var inTab = rows.filter(function (r) { return inOb(r, L.ob); });

		// 상태 칩 (탭 기준)
		var wN = {}, wStatus = {};
		inTab.forEach(function (r) {
			cellKeys(r).forEach(function (k) { wN[k] = (wN[k] || 0) + 1; });
			r.cells.forEach(function (c) { var k = c.status === '미분류' ? '미분류' : c.key; wStatus[k] = c.status; });
		});
		var wSel = (L.w !== 'all' && !wN[L.w]) ? 'all' : L.w;
		var order = (D.statuses || []).concat(['미분류']);
		var wKeys = Object.keys(wN).sort(function (a, b) {
			var sa = order.indexOf(wStatus[a]), sb = order.indexOf(wStatus[b]);
			if (sa !== sb) return sa - sb;
			if (a === '날짜') return -1;
			if (b === '날짜') return 1;
			return wN[b] - wN[a];
		});

		var groups = [['sum', '합산신고'], ['mmemo', m + ' 메모'], ['memo', '신고팀 메모'], ['note', '참고 (중도퇴사)']];
		var gOn = groups.map(function (g) { return g[0]; }).filter(function (g) { return L.g[g]; });

		var q = L.q.trim();
		var list = inTab.filter(function (r) {
			if (!hitQ(r, q)) return false;
			if (gOn.length && !gOn.some(function (g) { return groupHit(r, g); })) return false;
			if (wSel === 'all') return true;
			return cellKeys(r).indexOf(wSel) >= 0;
		});

		var h = '';
		h += sheetNote();
		h += '<div class="mpx-search"><label for="mpx-q" class="mpx-sr">사업장 검색</label><div class="mpx-search-box">'
			+ '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#5b6475" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="M20 20l-3.5-3.5"></path></svg>'
			+ '<input id="mpx-q" type="search" value="' + esc(L.q) + '" autocomplete="off" placeholder="사업장 이름 또는 사업자번호 (하이픈 없이도 됨)">'
			+ '<button type="button" class="mpx-x" data-act="clearq" aria-label="검색어 지우기"' + (q ? '' : ' hidden') + '>×</button></div>';
		var dropH = '';
		L.sel = 0;
		if (q) {
			var sugg = rows.filter(function (r) { return hitQ(r, q); }).slice(0, 6);
			dropH += '<div class="mpx-drop" role="listbox" aria-label="비슷한 사업장">';
			sugg.forEach(function (r, i) {
				dropH += '<a role="option" href="' + esc(detailUrl(r.bizno)) + '"' + (i === 0 ? ' class="is-sel" aria-selected="true"' : '') + '><b>' + esc(r.company) + '</b><span>' + esc(r.bizno_fmt) + '</span>' + obBadge(r.ob) + '</a>';
			});
			if (!sugg.length) dropH += '<span class="mpx-drop-none">맞는 사업장이 없어요</span>';
			dropH += '<span class="mpx-drop-foot">Enter = 파랗게 칠한 사업장 상세로 · ↑↓ 로 고르기 · 아래 목록도 검색어로 걸러짐</span></div>';
		}
		h += '<div id="mpx-qdrop">' + dropH + '</div></div>';
		var cut = h.length;

		h += '<p class="mpx-intro">' + esc(m) + ' 지급 · 당월 사업장은 ' + esc(m) + ' 귀속, 익월 사업장은 ' + esc(mon(at[0])) + ' 귀속을 읽음 · 두 귀속월에 다 자료가 있으면 <b>합산신고</b>로 한 줄에'
			+ (D.sheet && D.sheet.hidden ? ' · 수집 칸이 빈 ' + num(D.sheet.hidden) + '곳은 숨김' : '') + '</p>';

		h += '<div class="mpx-tabs" role="tablist" aria-label="원천의무">';
		obs.forEach(function (o) {
			h += '<button type="button" role="tab" aria-selected="' + (L.ob === o[0]) + '" class="' + (L.ob === o[0] ? 'is-on' : '') + '" data-act="ob" data-v="' + esc(o[0]) + '">' + esc(o[1]) + ' <b>' + num(obCount[o[0]]) + '</b></button>';
		});
		h += '</div>';

		h += '<div class="mpx-chips" role="group" aria-label="상태 단어로 거르기"><span class="mpx-chips-h">상태</span>';
		h += '<button type="button" class="mpx-chip' + (wSel === 'all' ? ' is-on' : '') + '" data-act="w" data-v="all">전체 <b>' + num(inTab.length) + '</b></button>';
		wKeys.forEach(function (k) {
			var label = k === '날짜' ? '자료 받음(날짜)' : k;
			h += '<button type="button" class="mpx-chip' + (wSel === k ? ' is-on' : '') + '" data-act="w" data-v="' + esc(k) + '">' + dot(wStatus[k]) + esc(label) + ' <b>' + num(wN[k]) + '</b></button>';
		});
		h += '</div>';

		h += '<div class="mpx-groups" role="group" aria-label="모아 보기"><span class="mpx-chips-h">모아 보기</span>';
		groups.forEach(function (g) {
			var n = inTab.filter(function (r) { return g[0] === 'mmemo' ? !!r.mmemo : g[0] === 'memo' ? !!r.memo : groupHit(r, g[0]); }).length;
			var on = !!L.g[g[0]];
			h += '<button type="button" aria-pressed="' + on + '" class="mpx-grp' + (on ? ' is-on' : '') + '" data-act="g" data-v="' + g[0] + '"><span class="mpx-box" aria-hidden="true">' + (on ? '✓' : '') + '</span>' + esc(g[1]) + ' <b>' + num(n) + '</b></button>';
		});
		h += '<span class="mpx-hint">여러 개 켜면 하나라도 해당하는 곳을 모음 · 원천의무 탭·상태와 함께 걸러짐</span>';
		['mmemo', 'memo'].forEach(function (g) {
			if (!L.g[g]) return;
			var cnt = {};
			inTab.forEach(function (r) { var memo = g === 'mmemo' ? r.mmemo : r.memo; if (!memo) return; (g === 'mmemo' ? r.mk : r.sk).forEach(function (t) { cnt[t] = (cnt[t] || 0) + 1; }); });
			var keys = Object.keys(cnt).sort(function (a, b) { if (a === '키워드 없음') return 1; if (b === '키워드 없음') return -1; return cnt[b] - cnt[a]; });
			h += '<div class="mpx-sub"><span class="mpx-sub-h">' + esc(g === 'mmemo' ? m + ' 메모' : '신고팀 메모') + ' 키워드</span>';
			keys.forEach(function (t) {
				var id = g + ':' + t, on = !!L.k[id];
				h += '<button type="button" aria-pressed="' + on + '" class="mpx-kw' + (on ? ' is-on' : '') + '" data-act="k" data-v="' + esc(id) + '">' + esc(t) + ' <b>' + num(cnt[t]) + '</b></button>';
			});
			h += '<span class="mpx-hint">안 고르면 메모 있는 곳 전부 · 키워드는 <a href="' + esc(url({ view: 'dict', tab: 'memo' })) + '">분류 관리</a>에서 추가</span></div>';
		});
		h += '</div>';

		h += '<div class="mpx-table"><div class="mpx-tin"><div class="mpx-tr is-head"><span>사업장</span><span>사업자번호</span><span>원천의무</span><span>귀속월 · 상태 (시트 단어)</span><span></span></div>';
		var shown = list.slice(0, 600);
		shown.forEach(function (r) {
			h += '<div class="mpx-tr" data-href="' + esc(detailUrl(r.bizno)) + '">';
			h += '<span class="mpx-name"><a href="' + esc(detailUrl(r.bizno)) + '">' + esc(r.company) + '</a>' + (r.sum ? '<span class="mpx-sum">합산신고</span>' : '') + (r.extra ? '<span class="mpx-extra">시트 목록에 없음</span>' : '') + '</span>';
			h += '<span class="mpx-num">' + esc(r.bizno_fmt) + '</span>';
			h += '<span>' + obBadge(r.ob) + '</span>';
			h += '<span class="mpx-cells">';
			r.cells.forEach(function (c) {
				h += '<span class="mpx-cell"><span class="mpx-attr">' + esc(c.label) + '</span>' + badge(c.status, c.word) + (c.nextm ? '<span class="mpx-tag">익월</span>' : '') + (c.up ? '<span class="mpx-up" title="급여 파일 올림">올림</span>' : '') + '</span>';
				if (c.status === '미분류') {
					h += '<details class="mpx-classify"><summary>이 단어 분류하기</summary><div><span>"' + esc(c.word) + '" →</span><label><span class="mpx-sr">상태</span><select data-word="' + esc(c.word) + '">' + statusOptions('', '상태 고르기') + '</select></label><button type="button" class="mpx-btn is-primary is-small" data-act="classify">저장</button><span class="mpx-hint">분류 관리 › 수집 단어에도 같이 들어감</span></div></details>';
				}
			});
			if (!r.cells.length && r.extra) {
				Object.keys(r.up || {}).forEach(function (a) { h += '<span class="mpx-cell"><span class="mpx-attr">' + esc(mon(a)) + ' 귀속</span><span class="mpx-up">올림</span></span>'; });
			}
			if (r.mmemo) {
				h += '<span class="mpx-mmemo"><b>' + esc(m) + ' 메모 :</b> <span>' + esc(r.mmemo) + '</span>' + r.mk.map(function (t) { return '<span class="mpx-pill">#' + esc(t) + '</span>'; }).join('') + '</span>';
			}
			if (r.note) {
				h += '<span class="mpx-note">참고 : ' + esc(r.note) + '</span>';
			}
			if (r.memo) {
				var first = r.memo.split('\n')[0];
				var short = first.length > 40 ? first.slice(0, 40) + '…' : first + (r.memo.indexOf('\n') >= 0 ? ' …' : '');
				h += '<details class="mpx-memo"><summary><b>신고팀 메모 :</b> ' + esc(short) + ' ' + r.sk.map(function (t) { return '<span class="mpx-pill is-gray">#' + esc(t) + '</span>'; }).join('') + '</summary><div>' + esc(r.memo) + '</div></details>';
			}
			h += '</span><span class="mpx-arrow" aria-hidden="true">›</span></div>';
		});
		if (!list.length) {
			h += '<p class="mpx-empty">' + (rows.length ? '조건에 맞는 사업장이 없어요.' : '이 지급월에 보여 줄 사업장이 없어요.') + '</p>';
		}
		if (list.length > shown.length) {
			h += '<p class="mpx-empty">' + num(list.length) + '곳 중 앞의 ' + num(shown.length) + '곳만 보여요 · 검색이나 상태 칩으로 좁혀 주세요</p>';
		}
		h += '</div></div>';

		// 검색 칸은 그대로 두고 아래만 바꿈 (칸을 새로 그리면 한글 조합이 끊겨 "ㅇㅗㄱ" 처럼 갈라짐)
		var qEl = document.getElementById('mpx-q');
		if (soft && qEl && document.getElementById('mpx-lrest')) {
			document.getElementById('mpx-qdrop').innerHTML = dropH;
			document.getElementById('mpx-lrest').innerHTML = h.slice(cut);
			var x = app.querySelector('[data-act=clearq]');
			if (x) x.hidden = !q;
			return;
		}
		var focus = document.activeElement && document.activeElement.id === 'mpx-q';
		var pos = focus ? document.activeElement.selectionStart : null;
		app.innerHTML = h.slice(0, cut) + '<div id="mpx-lrest">' + h.slice(cut) + '</div>';
		if (focus) {
			var qi = document.getElementById('mpx-q');
			qi.focus();
			try { qi.setSelectionRange(pos, pos); } catch (e) { }
		}
	}

	function bindList() {
		app.addEventListener('input', function (e) {
			if (e.target.id === 'mpx-q') { L.q = e.target.value; renderList(true); }
		});
		app.addEventListener('keydown', function (e) {
			if (e.target.id !== 'mpx-q' || e.isComposing || e.keyCode === 229) return;
			var qd = document.getElementById('mpx-qdrop');
			if ((e.key === 'Escape' || e.key === 'Esc') && qd && qd.innerHTML) { e.preventDefault(); e.stopPropagation(); qd.innerHTML = ''; return; }
			var opts = app.querySelectorAll('#mpx-qdrop a[role=option]');
			if (!opts.length) return;
			if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
				e.preventDefault();
				L.sel = (L.sel + (e.key === 'ArrowDown' ? 1 : opts.length - 1)) % opts.length;
				opts.forEach(function (o, i) { o.classList.toggle('is-sel', i === L.sel); o.setAttribute('aria-selected', i === L.sel ? 'true' : 'false'); });
			} else if (e.key === 'Enter') {
				e.preventDefault();
				location.href = opts[Math.min(L.sel, opts.length - 1)].getAttribute('href');
			}
		});
		app.addEventListener('click', function (e) {
			var b = e.target.closest('[data-act]');
			if (b) {
				var a = b.getAttribute('data-act'), v = b.getAttribute('data-v');
				if (a === 'clearq') { L.q = ''; renderList(); document.getElementById('mpx-q').focus(); return; }
				if (a === 'ob') { L.ob = v; saveL(); renderList(); return; }
				if (a === 'w') { L.w = v; saveL(); renderList(); return; }
				if (a === 'g') { L.g[v] = !L.g[v]; saveL(); renderList(); return; }
				if (a === 'k') { L.k[v] = !L.k[v]; saveL(); renderList(); return; }
				if (a === 'classify') {
					var sel = b.parentNode.querySelector('select');
					if (!sel.value) { sel.focus(); return; }
					b.disabled = true;
					call('procMoonsterPayrollDictSet', { kind: 'word', name: sel.getAttribute('data-word'), value: sel.value }, function () { location.reload(); }, function (d) { b.disabled = false; alertMsg(d); });
					return;
				}
			}
			if (e.target.closest('a, button, input, select, details, summary, label')) return;
			var tr = e.target.closest('.mpx-tr[data-href]');
			if (tr) location.href = tr.getAttribute('data-href');
		});
	}

	function alertMsg(d) { window.alert((d && d.message) || '처리하지 못했습니다.'); }

	/* ── 2. 급여 파일 업로드 ── */
	var U = { open: '' };
	function uploadInput(bizno, attr, label, back) {
		return '<label class="mpx-filebtn">' + esc(label) + form('procMoonsterPayrollUpload', { target_bizno: bizno, attr_ym: ymDash(attr), back: back || 'upload' },
			'<input type="file" name="payroll_files" accept=".xlsx" data-autosubmit>', 'enctype="multipart/form-data" class="mpx-inline-form"') + '</label>';
	}
	var TAB_KO = { wage: '근로', biz: '사업', etc: '기타', daily: '일용' };
	function shortDt(s) { s = String(s || ''); return s.length >= 12 ? s.slice(4, 6) + '-' + s.slice(6, 8) + ' ' + s.slice(8, 10) + ':' + s.slice(10, 12) : ''; }
	function countsText(c) {
		var t = Object.keys(c || {}).filter(function (k) { return c[k] > 0; }).map(function (k) { return (TAB_KO[k] || k) + ' ' + num(c[k]) + '명'; });
		return t.length ? t.join(' · ') : '사람 없음';
	}
	// 줄마다 탭 고르기 상태 (다시 그려도 유지): P[n] = { types: [..], merge: bool }
	var P = {};
	function planOf(p) {
		if (!P[p.n]) P[p.n] = { types: (p.plan || []).map(function (x) { return x.type || ''; }), merge: false };
		return P[p.n];
	}
	function planNeedsCheck(p) {
		return (p.plan || []).some(function (x) { return !x.skip && x.by !== 'name'; }) || !!planDup(p);
	}
	function planDup(p) {
		var st = planOf(p), seen = {}, dup = '';
		st.types.forEach(function (t, i) { if (t && !(p.plan[i] || {}).skip) { if (seen[t] && !dup) dup = t; seen[t] = true; } });
		return st.merge ? '' : dup;
	}
	function planBlock(p) {
		var plan = p.plan || [], st = planOf(p);
		if (!plan.length) return '';
		if (!planNeedsCheck(p)) {
			var got = plan.filter(function (x) { return x.type && !x.skip; }).map(function (x) { return TAB_KO[x.type] + ' ' + num(x.count) + '명'; });
			return '<small class="mpx-plan-ok">읽은 탭: ' + (got.length ? esc(got.join(' · ')) : '<b class="mpx-warn">읽을 탭 없음</b>') + '</small>';
		}
		var dup = planDup(p);
		var h = '<div class="mpx-plan' + (dup ? ' is-dup' : '') + '"><b class="mpx-plan-t">⚠ 확인 필요 · ' + (dup ? '두 탭이 모두 ' + TAB_KO[dup] + '로 보여요 · 하나를 고르거나 합쳐 주세요' : '소득 이름이 아닌 탭이 있어요 · 머리 줄로 짐작했어요') + '</b>';
		plan.forEach(function (x, i) {
			if (x.skip) {
				h += '<span class="mpx-plan-r is-skip"><span>탭 "' + esc(x.sheet) + '"</span><span class="mpx-hint">' + (x.skip === 'empty' ? '빈 탭 · 자동으로 건너뜀' : '신고서 탭 · 읽지 않음') + '</span></span>';
				return;
			}
			var t = st.types[i] || '';
			h += '<span class="mpx-plan-r"><span>탭 "' + esc(x.sheet) + '"</span><select name="tabs[' + p.n + '][' + i + ']" data-plan="' + p.n + '" data-i="' + i + '" aria-label="탭 ' + esc(x.sheet) + ' 소득">'
				+ [['wage', '근로'], ['biz', '사업'], ['etc', '기타'], ['daily', '일용'], ['', '안 읽음']].map(function (o) { return '<option value="' + o[0] + '"' + (o[0] === t ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('')
				+ '</select><span class="mpx-hint">' + (x.by === 'name' ? '탭 이름으로' : x.by === 'head' ? '머리 줄로 짐작' : '<b class="mpx-warn">소득을 몰라요 · 골라 주세요</b>') + (x.type ? ' · ' + num(x.count) + '명 · 합계 ' + num(x.pay) : '') + '</span></span>';
		});
		if (dup) {
			var n = 0;
			plan.forEach(function (x, i) { if (st.types[i] === dup) n += x.count || 0; });
			h += '<span class="mpx-actions"><button type="button" class="mpx-btn is-small" data-act="plan-first" data-v="' + p.n + '">앞 탭만 읽기</button><button type="button" class="mpx-btn is-small" data-act="plan-merge" data-v="' + p.n + '">둘 다 합치기 (' + num(n) + '명)</button><button type="button" class="mpx-btn is-small" data-act="plan-pick" data-v="' + p.n + '">직접 고르기</button></span>';
		} else if (st.merge) {
			h += '<span class="mpx-hint">같은 소득 탭을 합쳐서 읽어요 · <button type="button" class="mpx-link" data-act="plan-unmerge" data-v="' + p.n + '">합치기 취소</button></span><input type="hidden" name="merge[' + p.n + ']" value="Y">';
		}
		return h + '</div>';
	}
	function suggBlock(p) {
		if (p.sugg && p.sugg.length) {
			var h = '<span class="mpx-sugg"><span class="mpx-hint">지난달 같은 직원 있던 곳</span>';
			p.sugg.forEach(function (x) {
				var all = x.hit === x.total;
				h += '<button type="button" class="mpx-sugg-b' + (all ? ' is-all' : '') + '" data-act="sugg" data-n="' + p.n + '" data-v="' + esc(x.value) + '"><b>' + esc(x.company) + '</b> ' + esc(bizFmt(x.bizno)) + '<span>' + (all ? '이 파일 ' + num(x.total) + '명 모두 ' : '이 파일 ' + num(x.total) + '명 중 ' + num(x.hit) + '명이 ') + (x.back === 2 ? '두 달 전에' : '지난달에') + ' 있었음</span></button>';
			});
			return h + '</span>';
		}
		return p.sugg_none ? '<span class="mpx-sugg"><span class="mpx-hint">추천 없음</span></span>' : '';
	}
	function bizFmt(b) { b = String(b || ''); return b.length === 10 ? b.slice(0, 3) + '-' + b.slice(3, 5) + '-' + b.slice(5) : b; }
	function pendRow(p) {
		var note = p.value === '' ? '<b class="mpx-warn">못 찾음 · 골라 주세요</b>' : (p.how === 'name' ? '업체명으로 짐작 · 확인' : '파일 이름 번호로 찾음') + (!p.in_sheet ? ' · <b class="mpx-warn">이 지급월 시트 목록에 없음</b>' : '');
		if (p.exist) note += ' · <b class="mpx-warn">⚠ 이미 있음 · ' + esc(shortDt(p.exist.at)) + ' ' + esc(p.exist.nick || '') + ' 저장 (' + esc(countsText(p.exist.counts)) + ') → 새 파일로 바뀜</b>';
		return '<div class="mpx-ptr"><span class="mpx-fname">' + esc(p.name) + '</span><span><span class="mpx-combo"><span class="mpx-combo-box"><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="2"/><path d="M20 20l-3.5-3.5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input type="text" name="assign[' + p.n + ']" value="' + esc(p.value) + '" data-combo autocomplete="off" placeholder="사업자번호 또는 업체명"><button type="button" class="mpx-x" data-combo-clear aria-label="지우기"' + (p.value ? '' : ' hidden') + '>×</button></span><span class="mpx-combo-drop" hidden></span></span>'
			+ suggBlock(p) + '<small>' + note + '</small>' + planBlock(p) + '</span><span><input type="month" name="attr[' + p.n + ']" value="' + esc(p.attr ? ymDash(p.attr) : '') + '"></span><span><button type="submit" name="one" value="' + p.n + '" class="mpx-btn is-small" formnovalidate>이 파일 저장</button></span></div>';
	}
	function renderUpload() {
		var rows = D.rows || [];
		var at = attrsPrevCur();
		var h = sheetNote();

		if (D.unknown && D.unknown.length) {
			h += '<section class="mpx-card mpx-unknown" role="dialog" aria-label="확인 필요"><div class="mpx-card-h"><div><b class="mpx-red">확인 필요 · 처음 본 수당 ' + D.unknown.length + '개</b><span class="mpx-hint">방금 올린 ' + (D.unknown_attr ? esc(mon(D.unknown_attr)) + ' 귀속 ' : '') + '파일에서 찾음 · 정하기 전까지는 과세로 계산됨</span></div><button type="button" class="mpx-btn" data-act="later">나중에</button></div>';
			D.unknown.forEach(function (n) {
				h += '<div class="mpx-urow"><b>' + esc(n.w) + '</b><span class="mpx-hint">' + num(n.n) + '곳</span><select aria-label="' + esc(n.w) + ' 종류" data-allow="' + esc(n.w) + '">' + typeOptions('', '종류 고르기') + '</select></div>';
			});
			h += '<div class="mpx-urow is-foot"><span class="mpx-hint">저장하면 분류 관리 › 수당 항목에도 들어감</span><button type="button" class="mpx-btn is-primary" data-act="save-unknown">저장</button></div></section>';
		}

		var stat = {}, sumT = 0, sumU = 0, sumM = 0, sumR = 0;
		at.forEach(function (a) {
			var x = { target: [], up: [], miss: [], redo: [] };
			rows.forEach(function (r) {
				var c = r.cells.filter(function (y) { return y.attr === a; })[0];
				if (!c || c.status === '' || c.status === '대상 아님') return;
				x.target.push([r, c]);
				if (r.up[a]) x.up.push([r, c]); else x.miss.push([r, c]);
				if (c.status === '재작업') x.redo.push([r, c]);
			});
			stat[a] = x;
			sumT += x.target.length; sumU += x.up.length; sumM += x.miss.length; sumR += x.redo.length;
		});
		var uOpen = U.open !== '' || (D.prefs || {}).upload_open === 'Y';
		var sumPct = sumT ? Math.round(sumU / sumT * 100) : 0;
		h += '<section class="mpx-card mpx-ustat' + (uOpen ? ' is-open' : '') + '"><button type="button" class="mpx-fold" data-act="fold" aria-expanded="' + uOpen + '"><span class="mpx-fold-a" aria-hidden="true">' + (uOpen ? '▾' : '▸') + '</span><h2>귀속월별 업로드 현황</h2>'
			+ '<span class="mpx-fold-chips"><span class="mpx-fchip">진행 <b>' + sumPct + '%</b></span><span class="mpx-fchip is-warn">미업로드 <b>' + num(sumM) + '</b></span><span class="mpx-fchip is-red">재신고 <b>' + num(sumR) + '</b></span></span>'
			+ '<span class="mpx-hint mpx-fold-h">' + (uOpen ? '접기' : '눌러서 펼치기') + '</span></button>';
		if (uOpen) {
		h += '<p class="mpx-hint">시트 대상 = 그 귀속월 수집 칸에 글자가 있는 곳 (대상 아님 단어 제외)</p>';
		h += '<div class="mpx-utable"><div class="mpx-utr is-head"><span>귀속월</span><span>시트 대상</span><span>올림</span><span>미업로드</span><span>재신고 필요</span><span>진행</span></div>';
		at.slice().reverse().forEach(function (a) {
			var target = stat[a].target, up = stat[a].up, miss = stat[a].miss, redo = stat[a].redo;
			var other = rows.filter(function (r) { return r.up[a] && !target.some(function (t) { return t[0] === r; }); }).length;
			var pct = target.length ? Math.round(up.length / target.length * 100) : 0;
			h += '<div class="mpx-utr"><b>' + esc(mon(a)) + ' 귀속</b><span>' + num(target.length) + '</span><span>' + num(up.length) + (other ? '<small> + 그 밖 ' + other + '</small>' : '') + '</span>'
				+ '<span><button type="button" class="mpx-nbtn is-warn" data-act="open" data-v="miss:' + a + '" aria-expanded="' + (U.open === 'miss:' + a) + '">' + num(miss.length) + '</button></span>'
				+ '<span><button type="button" class="mpx-nbtn is-red" data-act="open" data-v="redo:' + a + '" aria-expanded="' + (U.open === 'redo:' + a) + '">' + num(redo.length) + '</button></span>'
				+ '<span class="mpx-prog"><span><span style="width:' + pct + '%"></span></span>' + pct + '%</span></div>';
			if (U.open === 'miss:' + a || U.open === 'redo:' + a) {
				var isMiss = U.open.indexOf('miss') === 0;
				var lst = isMiss ? miss : redo;
				h += '<div class="mpx-ulist"><div class="mpx-ulist-h"><b>' + esc(mon(a)) + ' 귀속 · ' + (isMiss ? '미업로드' : '재신고 필요') + ' ' + lst.length + '곳</b><button type="button" class="mpx-btn is-small" data-act="open" data-v="">닫기</button></div>';
				lst.forEach(function (x) {
					var r = x[0], c = x[1];
					h += '<div class="mpx-ulist-r"><a href="' + esc(detailUrl(r.bizno)) + '">' + esc(r.company) + ' ›</a><span class="mpx-num">' + esc(r.bizno_fmt) + '</span><span>' + badge(c.status, c.word) + '</span><span class="mpx-hint">' + esc((r.mmemo || '').slice(0, 30)) + '</span>' + uploadInput(r.bizno, a, r.up[a] ? '다시 올리기' : '+ 올리기') + '</div>';
				});
				if (!lst.length) h += '<p class="mpx-empty">없어요</p>';
				h += '</div>';
			}
		});
		h += '</div><p class="mpx-hint">재신고 필요 = 수집 칸이 재작업 상태(요청·코드오류 등)인 곳 · 숫자를 누르면 바로 아래에 사업장 목록과 올리기 칸이 펼쳐짐 · 펼침/접힘은 내 계정에 기억</p>';
		}
		h += '</section>';

		// 자료 넣는 방법: 팀스 가져오기(기본) / 엑셀 업로드 · 회원별 기억
		var mode = (D.prefs || {}).upload_mode === 'excel' ? 'excel' : 'teams';
		var npend = (D.pending || []).length;
		h += '<div class="mpx-useg"><div class="mpx-seg" role="tablist" aria-label="자료 넣는 방법">'
			+ '<button type="button" role="tab" data-act="umode" data-v="teams" aria-selected="' + (mode === 'teams') + '" class="' + (mode === 'teams' ? 'is-on' : '') + '">팀스 가져오기' + teamsBadge() + '</button>'
			+ '<button type="button" role="tab" data-act="umode" data-v="excel" aria-selected="' + (mode === 'excel') + '" class="' + (mode === 'excel' ? 'is-on' : '') + '">엑셀 업로드' + (npend ? ' <span class="mpx-cnt">사업장 정하기 ' + npend + '</span>' : '') + '</button>'
			+ '</div><span class="mpx-hint">고른 쪽은 내 계정에 기억돼요</span></div>';
		if (mode === 'teams') h += teamsPane();
		if (mode === 'excel') {
		h += '<section class="mpx-card"><h2>급여 파일 올리기</h2>';
		h += form('procMoonsterPayrollUpload', {}, '<div class="mpx-urow"><label for="mpx-attr"><b>귀속월</b></label><input id="mpx-attr" type="month" name="attr_ym" value="' + esc(ymDash(at[1] || '')) + '" required>'
			+ '<span class="mpx-hint">이번 지급월: ' + at.map(function (a) { return mon(a) + ' 귀속'; }).join(' · ') + ' · 올린 뒤 파일마다 바꿀 수 있음</span></div>'
			+ '<label class="mpx-drop"><input type="file" name="payroll_files[]" accept=".xlsx,.xls,.xlsm,.xlsb,.csv,.ods" multiple required data-files><b>급여 엑셀 여러 개 끌어다 놓기 또는 눌러서 고르기</b><span data-files-label>파일 이름 "사업자번호_업체명" 으로 사업장을 알아봄 · .xls 등 다른 엑셀은 자동으로 .xlsx 로 바꿈 · 파일당 10MB · 100개까지</span></label>'
			+ '<button type="submit" class="mpx-btn is-primary">올리고 사업장 정하기</button>', 'enctype="multipart/form-data" data-busy');
		h += '<p class="mpx-hint">읽은 값만 DB에 저장하고 원본 엑셀은 바로 지움 · 같은 사업장·귀속월을 다시 올리면 새 값으로 바뀜</p></section>';

		if (D.pending && D.pending.length) {
			var dl = '';
			var inner = '<div class="mpx-ptable"><div class="mpx-ptr is-head"><span>파일</span><span>넣을 사업장 (사업자번호 업체명)</span><span>귀속월</span><span>하나씩</span></div>';
			D.pending.forEach(function (p) { inner += pendRow(p); });
			inner += '</div>' + dl + '<div class="mpx-pall"><div><b>한번에 저장</b><span class="mpx-hint">사업장을 고른 ' + D.pending.length + '개 파일을 모두 저장 · 비어 있는 줄은 건너뜀 · Enter 로는 저장되지 않아요</span></div><div class="mpx-actions"><button type="submit" name="all" value="Y" class="mpx-btn is-primary">한번에 저장 · ' + D.pending.length + '개</button><button type="submit" name="cancel" value="Y" class="mpx-btn" formnovalidate data-confirm="대기 중인 파일을 모두 지울까요?">모두 취소</button></div></div>';
			var popen = (D.prefs || {}).pending_open !== 'N';
			h += '<section class="mpx-card mpx-pend' + (popen ? ' is-open' : '') + '" id="mp-pending"><button type="button" class="mpx-fold" data-act="fold-pend" aria-expanded="' + popen + '"><span class="mpx-fold-a" aria-hidden="true">' + (popen ? '▾' : '▸') + '</span><h2>사업장 정하기 · ' + D.pending.length + '개</h2><span class="mpx-hint">아직 저장 안 됨 · 24시간 보관</span><span class="mpx-hint mpx-fold-h">' + (popen ? '눌러서 접기' : '눌러서 펼치기') + '</span></button><div class="mpx-pend-b"' + (popen ? '' : ' hidden') + '>' + form('procMoonsterPayrollAssign', {}, inner, 'data-busy') + '</div></section>';
		}
		}
		// 다시 그려도 사업장 정하기 칸에 쓰던 값은 그대로
		var keep = {};
		app.querySelectorAll('#mp-pending input[name]:not([type=hidden])').forEach(function (i) { keep[i.name] = i.value; });
		app.innerHTML = h;
		app.querySelectorAll('#mp-pending input[name]:not([type=hidden])').forEach(function (i) {
			if (keep.hasOwnProperty(i.name)) { i.value = keep[i.name]; var x = i.closest('.mpx-combo'); x = x && x.querySelector('[data-combo-clear]'); if (x) x.hidden = !i.value; }
		});
	}
	// 설정 › 저장 기록 (관리자 · 누가·언제·사업장·귀속월 · 기본 10건)
	/* 팀스 가져오기와 결과 확인 */
	var TM = { run:false, stop:false, list:[], res:{}, pick:{}, fold:{}, filter:{}, modal:null, pay:'', loading:false, applying:false };
	var TEAM_GROUPS = { saved:'저장함', ask:'확인 필요', err:'오류', skip:'안 가져옴' };
	var TEAM_BADGES = { saved:'저장함', ask:'확인 필요', err:'오류', none:'자료 없음', open:'마감 전', same:'같음', skip:'가져오지 않음' };

	function tGroup(result) {
		return result.kind === 'missing' ? 'ask' : (TEAM_GROUPS[result.kind] ? result.kind : 'skip');
	}
	function tSites(indices) {
		return new Set(indices.map(function (i) { return TM.list[i].bizno; })).size;
	}
	function tIndices() { return Object.keys(TM.res).map(Number); }
	function tPicked() {
		return Object.keys(TM.pick).map(Number).filter(function (i) { return TM.res[i].kind === 'ask'; });
	}
	function teamsBadge() {
		var n = tSites(tIndices().filter(function (i) { return tGroup(TM.res[i]) === 'ask' || TM.res[i].kind === 'err'; }));
		return TM.run ? ' <span class="mpx-cnt">가져오는 중</span>' : (n ? ' <span class="mpx-cnt">확인 ' + n + '</span>' : '');
	}
	function teamsPane() {
		var t = D.teams || {}, targets = t.targets || [], pay = t.pay || PAY.replace('-', ''), attrs = t.attrs || attrsPrevCur();
		var current = attrs[1], previous = attrs[0];
		var count = function (month) { return new Set(targets.filter(function (row) { return row.attr === month; }).map(function (row) { return row.bizno; })).size; };
		var h = '<section class="mpx-card" id="mpx-teams"><h2>팀스에서 가져오기</h2>'
			+ '<div class="mpx-actions"><label for="mpx-team-pay"><b>지급월</b></label><button type="button" class="mpx-btn is-small" data-tact="previous" aria-label="이전 지급월"' + (TM.run ? ' disabled' : '') + '>‹</button>'
			+ '<input type="month" id="mpx-team-pay" value="' + esc(TM.requested || ymDash(pay)) + '" min="2000-01" max="2099-12"' + (TM.run ? ' disabled' : '') + '>'
			+ '<button type="button" class="mpx-btn is-small" data-tact="next" aria-label="다음 지급월"' + (TM.run ? ' disabled' : '') + '>›</button></div>'
			+ '<p class="mpx-hint">시트 수집 칸에 글자가 있는 곳을 가져와요. 설정에서 ‘대상 아님’으로 정한 단어는 빼요.</p>'
			+ '<p class="mpx-hint">문제 없는 자료는 바로 저장하고, 저장된 자료와 다른 마감·신고완료 칸만 결과 창에서 확인해요.</p>';
		var notice = TM.previewError || (t.error ? '이 지급월의 시트 자료를 읽지 못했어요.' : '');
		h += '<p class="mpx-team-preview" aria-live="polite">' + (TM.loading ? '불러오는 중…' : notice ? esc(notice) :
			esc(mon(pay)) + ' 지급 · ' + esc(mon(current)) + ' 귀속 ' + count(current) + '곳 + ' + esc(mon(previous)) + ' 귀속 ' + count(previous) + '곳 (합산 ' + (t.combined || 0) + '곳) · 대상 아님 ' + (t.skipped || 0) + '칸 제외') + '</p>';
		if (TM.run) {
			var currentRow = TM.list[TM.cur];
			h += '<div class="mpx-actions"><span class="mpx-prog"><span><span style="width:' + Math.round(TM.i / TM.total * 100) + '%"></span></span>' + TM.i + ' / ' + TM.total + '건</span>'
				+ '<button type="button" class="mpx-btn" data-tact="stop"' + (TM.stop ? ' disabled' : '') + '>' + (TM.stop ? '멈추는 중…' : '멈추기') + '</button></div>';
			if (currentRow) h += '<p class="mpx-hint">지금 ' + esc(currentRow.company) + ' · ' + esc(mon(currentRow.attr)) + ' 귀속</p>';
		} else {
			h += '<div class="mpx-actions"><button type="button" class="mpx-btn is-primary" data-tact="go"' + (t.ready && targets.length && !TM.loading && !notice && !TM.applying ? '' : ' disabled') + '>'
				+ esc(mon(pay)) + ' 지급 자료 가져오기 (' + new Set(targets.map(function (row) { return row.bizno; })).size + '곳)</button>';
			if (tIndices().length) h += '<button type="button" class="mpx-btn is-small" data-tact="open">결과 보기</button>';
			if (!t.ready) h += '<span class="mpx-hint">팀스 토큰이 아직 없어요.</span>';
			h += '</div>';
			if (t.last) h += '<p class="mpx-hint">' + (t.last.at ? '지난번 ' + esc(dt(t.last.at).slice(5)) + ' · ' : '이번에 ') + num(t.last.applied) + '곳 저장</p>';
		}
		return h + '</section>';
	}
	function tUpdateLast() {
		var saved = tSites(tIndices().filter(function (i) { return TM.res[i].kind === 'saved'; }));
		if (saved && (D.teams || {}).pay === TM.pay) D.teams.last = {at:'', applied:saved};
	}
	function tPaint() {
		var pane = document.getElementById('mpx-teams');
		if (pane) pane.outerHTML = teamsPane();
		var tab = document.querySelector('[data-act="umode"][data-v="teams"]');
		if (tab) tab.innerHTML = '팀스 가져오기' + teamsBadge();
	}
	function tPreview(month) {
		if (!/^20[0-9]{2}-(0[1-9]|1[0-2])$/.test(month) || TM.run) return;
		TM.requested = month;
		var request = TM.previewRequest = (TM.previewRequest || 0) + 1;
		TM.loading = true;
		TM.previewError = '';
		tPaint();
		call('procMoonsterPayrollTeamsTargets', {teams_pay:month}, function (d) {
			if (request !== TM.previewRequest) return;
			D.teams = d.teams || {};
			TM.loading = false;
			TM.requested = '';
			tPaint();
		}, function () {
			if (request !== TM.previewRequest) return;
			TM.loading = false;
			TM.previewError = '조회 대상을 불러오지 못했어요. 지급월을 다시 골라 주세요.';
			tPaint();
		});
	}
	function tShift(delta) {
		var month = (document.getElementById('mpx-team-pay') || {}).value || ymDash((D.teams || {}).pay || PAY.replace('-', ''));
		var year = +month.slice(0,4), number = +month.slice(5) + delta;
		if (number === 0) { year--; number = 12; }
		if (number === 13) { year++; number = 1; }
		tPreview(year + '-' + String(number).padStart(2,'0'));
	}
	function tRun() {
		var t = D.teams || {};
		if (TM.run || TM.loading || !t.ready || !t.targets || !t.targets.length) return;
		TM.runId = Array.from(crypto.getRandomValues(new Uint8Array(16)), function (n) { return ('0' + n.toString(16)).slice(-2); }).join('');
		TM.pay = t.pay;
		TM.list = t.targets.slice();
		TM.res = {}; TM.pick = {}; TM.filter = {}; TM.fold = {};
		TM.run = true; TM.stop = false; TM.i = 0; TM.total = TM.list.length;
		function step() {
			if (TM.stop || TM.i >= TM.total) {
				TM.run = false;
				tUpdateLast();
				tPaint();
				tPop();
				return;
			}
			var i = TM.cur = TM.i, row = TM.list[i];
			tPaint();
			call('procMoonsterPayrollTeamsFetch', {bizno:row.bizno, attr:row.attr, teams_pay:TM.pay, run:TM.runId, first:i === 0 ? 'Y' : ''}, function (d) {
				TM.res[i] = {kind:d.kind || 'err', why:d.why || '', key:d.key || '', sums:d.sums || {}, requestId:d.request_id || ''};
				TM.i++;
				setTimeout(step,150);
			}, function (d) {
				TM.res[i] = {kind:'err', why:d.message || '불러오지 못했어요'};
				TM.i++;
				setTimeout(step,150);
			});
		}
		step();
	}
	function teamTotals(sums) {
		var all = Object.values(sums || {});
		return ['n','pay','tax'].map(function (key) {
			return all.reduce(function (total, sum) { return total + (+sum[key] || 0); }, 0);
		});
	}
	function tMatch(i, except) {
		var row = TM.list[i], f = TM.filter;
		return (except === 'category' || !f.category || f.category === tGroup(TM.res[i])) &&
			(except === 'state' || !f.state || f.state === row.state) &&
			(except === 'word' || !f.word || f.word === row.word) &&
			(except === 'attr' || !f.attr || f.attr === row.attr) &&
			(!f.search || (row.company + ' ' + row.bizno).toLocaleLowerCase().includes(f.search.trim().toLocaleLowerCase()));
	}
	function tOptions(all, field, label) {
		var eligible = all.filter(function (i) { return tMatch(i,field); });
		var values = Array.from(new Set(eligible.map(function (i) { return TM.list[i][field]; }).filter(Boolean)));
		if (field === 'attr') values.sort().reverse();
		return (label ? '<small>' + label + '</small>' : '') + [''].concat(values).map(function (value) {
			var count = tSites(value ? eligible.filter(function (i) { return TM.list[i][field] === value; }) : eligible);
			var on = (TM.filter[field] || '') === value;
			return count ? '<button type="button" class="mpx-tg' + (on ? ' is-on' : '') + '" data-tact="filter" data-field="' + field + '" data-v="' + esc(value) + '" aria-pressed="' + on + '">' +
				esc(value ? (field === 'attr' ? mon(value) + ' 귀속' : value) : '전체') + ' ' + count + '곳</button>' : '';
		}).join('');
	}
	function tMenu(key, title, value, content) {
		var label = title + (value ? ' · ' + value : '') + ' ▾';
		return '<div class="mpx-team-menu"><button type="button" class="mpx-tg' + (value ? ' is-on' : '') + '" data-tact="menu" data-menu="' + key + '" aria-expanded="false" title="' +
			esc(label) + '">' + esc(label) + '</button><div class="mpx-team-options" hidden>' + content + '</div></div>';
	}
	function tTable(indices, checks) {
		var h = '<div class="mpx-scroll mpx-team-table"><table class="mpx-tbl2"><thead><tr>' + (checks ? '<th>선택</th>' : '') +
			'<th>사업장</th><th>귀속월</th><th>수집 칸</th><th>결과</th><th class="mpx-num">인원</th><th class="mpx-num">지급액</th><th class="mpx-num">소득세</th></tr></thead><tbody>';
		indices.forEach(function (i) {
			var row = TM.list[i], result = TM.res[i], has = Object.keys(result.sums || {}).length;
			var missing = result.kind === 'missing';
			var tone = result.kind === 'err' ? ' is-red' : tGroup(result) === 'ask' ? ' is-warn' : '';
			var desc = result.kind === 'ask' ? '저장 자료와 다름 · ' + row.word : TEAM_BADGES[result.kind] || result.kind;
			var href = new URL(detailUrl(row.bizno), location.href);
			href.searchParams.set('pay', ymDash(TM.pay));
			h += '<tr>' + (checks && result.kind === 'ask' ? '<td><input type="checkbox" data-tact="pick" data-i="' + i + '"' + (TM.pick[i] ? ' checked' : '') + (TM.applying ? ' disabled' : '') +
				' aria-label="' + esc(row.company + ' · ' + mon(row.attr) + ' 귀속 선택') + '"></td>' : checks ? '<td>–</td>' : '') +
				'<td><a href="' + esc(href.href) + '" target="_blank" rel="noopener">' + esc(row.company) + '</a></td><td>' + esc(mon(row.attr)) + ' 귀속</td>' +
				'<td>' + badge(row.status,row.word) + '</td><td>' + (missing ?
					'<span class="mpx-fchip' + tone + '"' + (result.requestId ? ' title="요청번호 ' + esc(result.requestId) + '"' : '') + '>' +
					esc(result.why) + '</span><div class="mpx-hint">시트 수집 ' + esc(row.word) + '</div>' :
					'<span class="mpx-fchip' + tone + '">' + esc(desc) + '</span>' + (result.why ? '<div class="mpx-hint">' + esc(result.why) + '</div>' : '')) + '</td>' +
				teamTotals(result.sums).map(function (value) { return '<td class="mpx-num">' + (has ? num(value) : '–') + '</td>'; }).join('') + '</tr>';
		});
		return h + '</tbody></table></div>';
	}
	function tFold(key,label) {
		return '<button type="button" class="mpx-team-fold" data-tact="fold" data-v="' + key + '" aria-expanded="' + !!TM.fold[key] + '">' + (TM.fold[key] ? '▲ 접기' : '▶ ' + label) + '</button>';
	}
	function tPop() {
		var all = tIndices();
		if (!all.length) return;
		var fresh = !TM.modal;
		if (fresh) {
			TM.modal = document.createElement('div');
			TM.modal.className = 'mpx-modal';
			TM.modal.setAttribute('data-tact','bg');
			TM.modal.innerHTML = '<div class="mpx-dialog is-sync mpx-tdlg" role="dialog" aria-modal="true" aria-label="팀스 가져오기 결과" tabindex="-1"></div>';
			document.getElementById('moonster-payroll').appendChild(TM.modal);
		}
		var dialog = TM.modal.firstChild, searchInput = dialog.querySelector('[data-tact="search"]');
		var keepSearch = searchInput === document.activeElement, cursor = keepSearch ? searchInput.selectionStart : 0;
		var oldBody = dialog.querySelector('.mpx-team-results'), scroll = oldBody ? oldBody.scrollTop : 0;
		var eligible = all.filter(function (i) { return tMatch(i,'category'); });
		var visible = eligible.filter(function (i) { return tMatch(i); });
		var review = visible.filter(function (i) { return tGroup(TM.res[i]) === 'ask'; });
		var other = visible.filter(function (i) { return tGroup(TM.res[i]) !== 'ask'; });
		other.sort(function (a,b) { return ['saved','err','skip'].indexOf(tGroup(TM.res[a])) - ['saved','err','skip'].indexOf(tGroup(TM.res[b])); });
		var pick = tPicked(), hidden = tSites(pick.filter(function (i) { return !tMatch(i); }));
		var h = '<div class="mpx-dialog-h"><b>팀스 가져오기 결과 · ' + tSites(all) + '곳</b></div><div class="mpx-seg mpx-team-tabs" role="group" aria-label="결과 분류">';
		h += ['','saved','ask','err','skip'].map(function (key) {
			var items = key ? eligible.filter(function (i) { return tGroup(TM.res[i]) === key; }) : eligible;
			var count = tSites(items.filter(function (i) { return TM.res[i].kind !== 'missing'; }));
			var on = (TM.filter.category || '') === key;
			return items.length ? '<button type="button" class="' + (on ? 'is-on' : '') + '" data-tact="category" data-v="' + key + '" aria-pressed="' + on + '">' + (TEAM_GROUPS[key] || '전체') + (count ? ' ' + count : '') + '</button>' : '';
		}).join('');
		h += '</div><div class="mpx-svr mpx-team-filters">' +
			tMenu('state','사업장 상태',[TM.filter.state,TM.filter.word].filter(Boolean).join(' · '),tOptions(all,'state','고객상태') + tOptions(all,'word','수집 칸')) +
			tMenu('attr','귀속월',TM.filter.attr ? mon(TM.filter.attr) + ' 귀속' : '',tOptions(all,'attr','')) +
			'<input type="search" data-tact="search" aria-label="사업장 검색" placeholder="사업장 검색" value="' + esc(TM.filter.search || '') + '">' +
			'<button type="button" class="mpx-tg" data-tact="clear"' + (Object.values(TM.filter).some(Boolean) ? '' : ' disabled') + '>필터 지우기</button></div>';
		h += '<div class="mpx-team-results">';
		if (!visible.length) h += '<p class="mpx-hint">고른 필터에 맞는 사업장이 없어요.</p>';
		if (review.length) h += '<section class="mpx-team-block"><b>확인 필요 · ' + tSites(review) + '곳</b>' + tTable(TM.fold.review ? review : review.slice(0,3),true) +
			(review.length > 3 ? tFold('review','자세히 보기 (나머지 ' + tSites(review.slice(3)) + '곳)') : '') + '</section>';
		if (other.length) h += '<section class="mpx-team-block">' + (TM.fold.other ? tTable(other,false) : '') +
			tFold('other','자세히 보기 (저장함·오류·안 가져옴 ' + tSites(other) + '곳)') + '</section>';
		h += '</div>' + (TM.errors && TM.errors.length ? '<p class="mpx-red" role="status">' + TM.errors.map(esc).join(' · ') + '</p>' : '') +
			'<div class="mpx-team-footer"><span class="mpx-hint">' + (hidden ? '필터 밖 체크 ' + hidden + '곳 포함' : '') + '</span><div class="mpx-actions">' +
			'<button type="button" class="mpx-btn" data-tact="close"' + (TM.applying ? ' disabled' : '') + '>닫기</button>' +
			(all.some(function (i) { return TM.res[i].kind === 'ask'; }) ? '<button type="button" class="mpx-btn is-primary" data-tact="apply"' + (pick.length && !TM.applying ? '' : ' disabled') +
				'>' + (TM.applying ? '저장하는 중…' : '체크한 ' + tSites(pick) + '곳 저장') + '</button>' : '') + '</div></div>';
		dialog.innerHTML = h;
		dialog.querySelector('.mpx-team-results').scrollTop = scroll;
		if (fresh) dialog.focus();
		if (keepSearch) {
			var next = dialog.querySelector('[data-tact="search"]');
			next.focus({preventScroll:true}); next.setSelectionRange(cursor,cursor);
		}
	}
	function tClose() {
		if (!TM.modal || TM.applying) return false;
		TM.modal.remove();
		TM.modal = null;
		var trigger = document.querySelector('[data-tact="open"]');
		if (trigger) trigger.focus({preventScroll:true});
		return true;
	}
	function tMenus(except) {
		if (!TM.modal) return;
		TM.modal.querySelectorAll('[data-tact="menu"]').forEach(function (b) {
			if (b === except) return;
			b.setAttribute('aria-expanded','false');
			b.nextElementSibling.hidden = true;
		});
	}
	function bindTeams() {
		var root = document.getElementById('moonster-payroll');
		if (TM.bound) return;
		TM.bound = true;
		root.addEventListener('input',function (e) {
			if (e.target.dataset.tact !== 'search') return;
			TM.filter.search = e.target.value;
			tPop();
		});
		root.addEventListener('change',function (e) {
			if (e.target.id === 'mpx-team-pay') tPreview(e.target.value);
			if (e.target.dataset.tact === 'pick') {
				var i = +e.target.dataset.i;
				if (e.target.checked) TM.pick[i] = true; else delete TM.pick[i];
				tPop();
				TM.modal.querySelector('[data-tact="pick"][data-i="' + i + '"]')?.focus({preventScroll:true});
			}
		});
		root.addEventListener('click',function (e) {
			var b = e.target.closest('[data-tact]');
			if (!e.target.closest('.mpx-team-menu')) tMenus();
			if (!b) return;
			var a = b.dataset.tact;
			if (a === 'previous' || a === 'next') { tShift(a === 'previous' ? -1 : 1); return; }
			if (a === 'go') { TM.errors = []; tRun(); return; }
			if (a === 'stop') { TM.stop = true; tPaint(); return; }
			if (a === 'open') { tPop(); return; }
			if (a === 'close' || (a === 'bg' && b === e.target)) { tClose(); return; }
			if (a === 'menu') {
				var open = b.nextElementSibling.hidden;
				tMenus(b);
				b.nextElementSibling.hidden = !open;
				b.setAttribute('aria-expanded',String(open));
				if (open) b.nextElementSibling.querySelector('button')?.focus({preventScroll:true});
				return;
			}
			if (a === 'category' || a === 'filter' || a === 'clear' || a === 'fold') {
				if (a === 'clear') TM.filter = {};
				else if (a === 'fold') TM.fold[b.dataset.v] = !TM.fold[b.dataset.v];
				else TM.filter[a === 'category' ? 'category' : b.dataset.field] = b.dataset.v;
				var focus = a === 'filter' ? '[data-menu="' + b.closest('.mpx-team-menu').querySelector('[data-menu]').dataset.menu + '"]' :
					'[data-tact="' + a + '"]' + (b.hasAttribute('data-v') ? '[data-v="' + b.dataset.v + '"]' : '');
				tPop();
				TM.modal.querySelector(focus)?.focus({preventScroll:true});
				return;
			}
			if (a === 'apply' && !TM.applying) {
				var keys = tPicked().map(function (i) { return TM.res[i].key; }).filter(Boolean);
				if (!keys.length) return;
				TM.applying = true; TM.errors = []; tPop();
				call('procMoonsterPayrollTeamsApply', {keys:keys.join(',')}, function (d) {
					var saved = d.saved_keys || [];
					tPicked().forEach(function (i) {
						if (saved.includes(TM.res[i].key)) {
							TM.res[i].kind = 'saved'; TM.res[i].why = '팀스 자료를 바꿔 저장했어요.'; delete TM.pick[i];
						}
					});
					TM.errors = d.fail || []; TM.applying = false; tUpdateLast(); tPaint(); tPop();
				}, function (d) { TM.errors = [d.message || '저장하지 못했어요.']; TM.applying = false; tPop(); });
			}
		});
		escHooks.push(function () {
			var menu = TM.modal && TM.modal.querySelector('[data-menu][aria-expanded=true]');
			if (menu) { tMenus(); menu.focus({preventScroll:true}); return true; }
			return !TM.run && tClose();
		});
		window.addEventListener('beforeunload',function (e) { if (TM.run || TM.applying) { e.preventDefault(); e.returnValue = ''; } });
	}

	function savesTab(s) {
		var list = s.saves || [], n = s.saves_n || 10;
		var HOW = { 'new': '새로 저장', replace: '덮어씀', same: '같음' };
		var h = '<section class="mpx-card"><div class="mpx-card-h"><h2>최근 저장 기록</h2><span class="mpx-hint">저장 한 번 = 한 줄 · 엑셀 업로드와 팀스 가져오기가 같이 남아요 · 모든 직원</span></div>';
		h += '<div class="mpx-seg-n" role="group" aria-label="보는 개수"><span class="mpx-hint">보기</span>' + [10, 50, 100, 500, 1000].map(function (k) {
			return '<a class="' + (k === n ? 'is-on' : '') + '" href="' + esc(url({ view: 'config', tab: 'saves', n: k })) + '">' + k + '건</a>';
		}).join('') + '</div>';
		if (!list.length) h += '<p class="mpx-empty">아직 저장한 기록이 없어요</p>';
		else {
			h += '<div class="mpx-saves2">';
			list.forEach(function (x) {
				var t = x.source === 'teams';
				h += '<details><summary><span class="mpx-num">' + esc(dt(x.at).slice(2)) + '</span><span>' + esc(x.nick || '-') + '</span><span class="mpx-src ' + (t ? 'is-t' : 'is-x') + '">' + (t ? '팀스' : '엑셀') + '</span><b>' + x.items.length + '곳 저장</b><span class="mpx-hint">상세 보기 ▾</span></summary><div class="mpx-scroll"><table class="mpx-tbl2"><tbody>';
				x.items.forEach(function (it) {
					h += '<tr><td><a href="' + esc(detailUrl(it.bizno)) + '">' + esc(it.company || it.bizno) + ' ›</a></td><td>' + (it.attr ? esc(mon(it.attr)) + ' 귀속' : '') + '</td><td class="mpx-hint">' + esc(HOW[it.how] || '') + (it.filename ? ' · ' + esc(it.filename) : '') + '</td></tr>';
				});
				h += '</tbody></table></div></details>';
			});
			h += '</div><p class="mpx-hint">' + list.length + '번 저장 보는 중' + (list.length >= n && n < 1000 ? ' · 더 보려면 위에서 개수를 늘려 주세요' : '') + ' · 사업장을 누르면 상세</p>';
		}
		return h + '</section>';
	}
	// 사업장 고르는 칸 (검색 드롭다운: 한글 그대로 · Enter = 파란 줄 · ↑↓ · Esc 닫기 · 누르면 채움)
	function bindCombo() {
		var pool = function () { return (D.rows || []).filter(function (r) { return !r.extra; }); };
		function dropOf(inp) { var c = inp.closest('.mpx-combo'); return c && c.querySelector('.mpx-combo-drop'); }
		function xOf(inp) { var c = inp.closest('.mpx-combo'); return c && c.querySelector('[data-combo-clear]'); }
		function syncX(inp) { var x = xOf(inp); if (x) x.hidden = !inp.value; }
		app.addEventListener('click', function (e) {
			var x = e.target.closest('[data-combo-clear]');
			if (!x) return;
			var inp = x.closest('.mpx-combo').querySelector('input[data-combo]');
			pick(inp, ''); inp.focus();
		});
		function show(inp) {
			var d = dropOf(inp), q = inp.value.trim();
			if (!d) return;
			var hit = q ? pool().filter(function (r) { return hitQ(r, q) || (r.bizno_fmt + ' ' + r.company) === q; }).slice(0, 8) : [];
			inp._sel = 0;
			if (!q) { d.hidden = true; d.innerHTML = ''; return; }
			d.innerHTML = hit.map(function (r, i) {
				return '<a role="option" href="#" data-v="' + esc(r.bizno_fmt + ' ' + r.company) + '"' + (i === 0 ? ' class="is-sel"' : '') + '><b>' + esc(r.company) + '</b><span>' + esc(r.bizno_fmt) + '</span>' + obBadge(r.ob) + '</a>';
			}).join('') + (hit.length ? '' : '<span class="mpx-drop-none">맞는 사업장이 없어요 · 시트에 없는 곳은 사업자번호 10자리를 그대로 넣어도 돼요</span>')
				+ '<span class="mpx-drop-foot">Enter = 파란 줄로 채우기 · ↑↓ 고르기 · Esc 닫기</span>';
			d.hidden = false;
		}
		function pick(inp, v) {
			inp.value = v;
			syncX(inp);
			var d = dropOf(inp);
			if (d) { d.hidden = true; d.innerHTML = ''; }
		}
		app.addEventListener('input', function (e) { if (e.target.matches('input[data-combo]')) { syncX(e.target); show(e.target); } });
		app.addEventListener('focusin', function (e) { if (e.target.matches('input[data-combo]') && e.target.value && !/^[0-9]{3}-[0-9]{2}-[0-9]{5} /.test(e.target.value)) show(e.target); });
		app.addEventListener('focusout', function (e) {
			var t = e.target;
			if (t.matches && t.matches('input[data-combo]')) setTimeout(function () { var d = dropOf(t); if (d && !d.contains(document.activeElement)) d.hidden = true; }, 150);
		});
		app.addEventListener('mousedown', function (e) {
			var a = e.target.closest('.mpx-combo-drop a[data-v]');
			if (!a) return;
			e.preventDefault();
			pick(a.closest('.mpx-combo').querySelector('input[data-combo]'), a.getAttribute('data-v'));
		});
		app.addEventListener('click', function (e) { if (e.target.closest('.mpx-combo-drop a')) e.preventDefault(); });
		app.addEventListener('keydown', function (e) {
			var inp = e.target;
			// 사업장 정하기 칸에서는 Enter 로 저장되지 않게 (저장은 버튼으로만)
			if (e.key === 'Enter' && inp.matches && inp.matches('#mp-pending input') && !inp.matches('input[data-combo]')) { e.preventDefault(); return; }
			if (!inp.matches || !inp.matches('input[data-combo]') || e.isComposing || e.keyCode === 229) return;
			var d = dropOf(inp);
			var opts = d && !d.hidden ? d.querySelectorAll('a[data-v]') : [];
			if (e.key === 'Escape' && d && !d.hidden) { e.preventDefault(); e.stopPropagation(); d.hidden = true; return; }
			if (!opts.length) { if (e.key === 'Enter') e.preventDefault(); return; }
			if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
				e.preventDefault();
				inp._sel = ((inp._sel || 0) + (e.key === 'ArrowDown' ? 1 : opts.length - 1)) % opts.length;
				opts.forEach(function (o, i) { o.classList.toggle('is-sel', i === inp._sel); });
			} else if (e.key === 'Enter') {
				e.preventDefault();
				pick(inp, opts[Math.min(inp._sel || 0, opts.length - 1)].getAttribute('data-v'));
			}
		});
	}
	function bindUpload() {
		bindCombo();
		bindTeams();
		app.addEventListener('change', function (e) {
			var t = e.target;
			if (!t.matches || !t.matches('select[data-plan]')) return;
			var pn = +t.getAttribute('data-plan'), pp = (D.pending || []).filter(function (x) { return x.n === pn; })[0];
			if (!pp) return;
			planOf(pp).types[+t.getAttribute('data-i')] = t.value;
			renderUpload();
		});
		// 사업장 정하기 저장 전 확인 (덮어쓰기·탭)
		app.addEventListener('submit', function (e) {
			var f = e.target;
			if (!f.closest || !f.closest('#mp-pending') || f._mpxOk) return;
			var btn = e.submitter;
			if (!btn || (btn.name !== 'one' && btn.name !== 'all')) return;
			e.preventDefault();
			e.stopImmediatePropagation();
			var list = (D.pending || []).filter(function (p) { return btn.name === 'all' || String(p.n) === btn.value; });
			var items = [], byKey = {}, tabs = [], blocked = [], chosen = 0;
			list.forEach(function (p) {
				var v = (f.querySelector('input[name="assign[' + p.n + ']"]') || {}).value || '';
				var dg = v.replace(/[^0-9]/g, '').slice(0, 10);
				var at = ((f.querySelector('input[name="attr[' + p.n + ']"]') || {}).value || '').replace('-', '');
				if (dg.length !== 10) return;
				chosen++;
				if (planDup(p)) { blocked.push(p.name); return; }
				if (planNeedsCheck(p)) tabs.push({ name: p.name, text: tabText(p) });
				if (at) { items.push({ bizno: dg, attr: at }); byKey[dg + at] = p; }
			});
			if (btn.name === 'one' && !chosen) { f._mpxOk = true; submitWith(f, btn); return; }
			checkExisting(items, function (found) {
				found.forEach(function (x) {
					var p = byKey[x.bizno + x.attr];
					if (p) { var c = {}; (p.plan || []).forEach(function (pl, i) { var t = planOf(p).types[i]; if (t && !pl.skip) c[t] = (c[t] || 0) + (pl.count || 0); }); if (Object.keys(c).length) x.next = countsText(c); }
				});
				var simple = !found.length && !tabs.length && !blocked.length;
				if (simple && btn.name === 'one') { f._mpxOk = true; submitWith(f, btn); return; }
				var rest = chosen - found.length - blocked.length;
				S.modal = {
					kind: 'save-check', found: found, tabs: tabs, blocked: blocked,
					title: found.length ? '이미 저장한 자료를 바꿔요' : tabs.length ? '확인할 탭이 있어요' : btn.name === 'all' ? chosen + '개 파일을 한번에 저장할까요?' : '저장할 수 없어요',
					note: (btn.name === 'all' ? (rest > 0 && found.length ? '나머지 ' + rest + '곳은 새로 저장돼요. ' : '') + (list.length > chosen ? '사업장을 고르지 않은 ' + (list.length - chosen) + '개 파일은 지워져요. ' : '') : '') + (found.length ? '바꾼 뒤에는 되돌릴 수 없어요.' : tabs.length ? '짐작한 대로 저장해요. 다르면 [취소] 후 줄에서 소득을 바꿔 주세요.' : ''),
					ok: found.length ? '바꾸고 저장' : '이대로 저장',
					go: (btn.name === 'one' && blocked.length) || (btn.name === 'all' && !chosen) ? null : function (choices) { saveChoiceFields(f, choices); f._mpxOk = true; submitWith(f, btn); }
				};
				renderModal();
			});
		}, true);
		app.addEventListener('click', function (e) {
			var b = e.target.closest('[data-act]');
			if (!b) return;
			var a = b.getAttribute('data-act');
			if (a === 'open') { U.open = U.open === b.getAttribute('data-v') ? '' : b.getAttribute('data-v'); renderUpload(); return; }
			if (a === 'fold') {
				var now = U.open !== '' || (D.prefs || {}).upload_open === 'Y';
				U.open = '';
				D.prefs = D.prefs || {};
				D.prefs.upload_open = now ? 'N' : 'Y';
				renderUpload();
				call('procMoonsterPayrollSavePref', { key: 'upload_open', value: D.prefs.upload_open });
				return;
			}
			if (a === 'umode') {
				D.prefs = D.prefs || {};
				D.prefs.upload_mode = b.getAttribute('data-v') === 'excel' ? 'excel' : 'teams';
				renderUpload();
				call('procMoonsterPayrollSavePref', { key: 'upload_mode', value: D.prefs.upload_mode });
				return;
			}
			if (a === 'fold-pend') {
				D.prefs = D.prefs || {};
				D.prefs.pending_open = D.prefs.pending_open === 'N' ? 'Y' : 'N';
				renderUpload();
				call('procMoonsterPayrollSavePref', { key: 'pending_open', value: D.prefs.pending_open });
				return;
			}
			if (a === 'sugg') {
				var inp = app.querySelector('input[name="assign[' + b.getAttribute('data-n') + ']"]');
				if (inp) { inp.value = b.getAttribute('data-v'); var xb = inp.closest('.mpx-combo').querySelector('[data-combo-clear]'); if (xb) xb.hidden = false; }
				return;
			}
			if (a === 'plan-first' || a === 'plan-merge' || a === 'plan-unmerge' || a === 'plan-pick') {
				var pn = +b.getAttribute('data-v'), pp = (D.pending || []).filter(function (x) { return x.n === pn; })[0];
				if (!pp) return;
				var st = planOf(pp);
				if (a === 'plan-pick') { var s1 = app.querySelector('select[data-plan="' + pn + '"]'); if (s1) s1.focus(); return; }
				if (a === 'plan-merge') st.merge = true;
				if (a === 'plan-unmerge') st.merge = false;
				if (a === 'plan-first') { var seen = {}; st.types = st.types.map(function (t, i) { if (!t || (pp.plan[i] || {}).skip) return t; if (seen[t]) return ''; seen[t] = true; return t; }); }
				renderUpload();
				return;
			}
			if (a === 'later') { call('procMoonsterPayrollUnknownLater', {}, function () { D.unknown = []; renderUpload(); }); return; }
			if (a === 'save-unknown') {
				var items = [];
				app.querySelectorAll('select[data-allow]').forEach(function (s) { if (s.value) items.push({ name: s.getAttribute('data-allow'), value: s.value }); });
				if (!items.length) { window.alert('종류를 하나 이상 골라 주세요.'); return; }
				b.disabled = true;
				call('procMoonsterPayrollDictSet', { kind: 'allow', items: JSON.stringify(items), clear_unknown: 'Y' }, function () { location.reload(); }, function (d) { b.disabled = false; alertMsg(d); });
			}
		});
	}

	/* ── 사업장 상세 ── */
	var T = { view: '', pop: '', close: '', chk: null, got: {}, closeAt: '', saved: '' };
	function formBar() {
		var f = (D.prefs || {}).detail_form === 'table' ? 'table' : 'card';
		var h = '<div class="mpx-formbar"><div class="mpx-formbar-r"><span class="mpx-formbar-l">화면 양식</span><div class="mpx-seg" role="radiogroup" aria-label="상세 화면 양식">';
		[['card', '기존 양식'], ['table', '팀스 양식']].forEach(function (x) {
			h += '<button type="button" role="radio" aria-checked="' + (f === x[0]) + '" class="' + (f === x[0] ? 'is-on' : '') + '" data-act="form" data-v="' + x[0] + '">' + x[1] + '</button>';
		});
		return h + '</div></div><span class="mpx-hint is-xs">' + (T.saved ? esc(T.saved) : '고른 양식은 내 계정에 저장돼요') + '</span></div>';
	}
	function filesSection(d, at) {
		var h = '<section class="mpx-card"><h2>저장된 자료</h2><div class="mpx-files">';
		at.forEach(function (a) {
			if ((d.other_attrs || []).indexOf(a) >= 0) {
				h += '<div class="mpx-file mpx-hint"><b>' + esc(mon(a)) + ' 귀속</b><span>다른 신고월 자료</span></div>';
				return;
			}
			var f = d.files[a];
			h += '<div class="mpx-file"><b>' + esc(mon(a)) + ' 귀속</b>';
			if (f) {
				h += '<span>' + esc(f.filename) + ' · ' + num(f.people) + '명 · ' + esc(dt(f.regdate)) + ' 저장</span><span class="mpx-actions">' + uploadInput(d.bizno, a, '다시 올리기', 'detail')
					+ form('procMoonsterPayrollSetAttr', { bizno: d.bizno, from_ym: ymDash(a) }, '<label><span class="mpx-sr">바꿀 귀속월</span><input type="month" name="attr_ym" value="' + esc(ymDash(a)) + '" required></label><button type="submit" class="mpx-btn is-small">귀속월 바꾸기</button>', 'class="mpx-inline-form"')
					+ form('procMoonsterPayrollRemove', { bizno: d.bizno, attr_ym: ymDash(a) }, '<button type="submit" class="mpx-btn is-small is-danger" data-confirm="' + esc(mon(a)) + ' 귀속 저장 자료를 지울까요? 되돌릴 수 없어요.">지우기</button>', 'class="mpx-inline-form"') + '</span>';
			} else {
				h += '<span class="mpx-hint">없음</span><span class="mpx-actions">' + uploadInput(d.bizno, a, '+ 올리기', 'detail') + '</span>';
			}
			h += '</div>';
		});
		return h + '</div></section>';
	}
	function amountOrMissing(t, key, amount) {
		return (t.missing || {})[key] ? '– <small class="mpx-warn">확인 필요 · 팀스에서 빈 값으로 옴</small>' : num(amount);
	}
	function incomeDetails(t) {
		if (!t.details || !t.details.length) return '';
		return t.details.map(function (row) {
			var parts = [];
			if (row.person) parts.push(esc(row.person));
			if (row.name) parts.push(esc(row.name));
			if (row.missing_name) parts.push('<b class="mpx-red">확인 필요 · 소득구분</b>');
			if (t.key === 'etc' && row.cost != null && row.cost !== '') parts.push('필요경비 ' + num(row.cost) + ' · 소득금액 ' + num(row.pay - row.cost));
			if (t.key === 'daily') parts.push('근무일수 ' + esc(row.work_days || '–') + ' · 최종근무일 ' + esc(row.last_day || '–'));
			if (+row.employment && t.key !== 'daily') parts.push('<b class="mpx-red">확인 필요 · 고용보험 ' + num(row.employment) + '</b>');
			if (+row.industrial) parts.push('<b class="mpx-red">확인 필요 · 산재보험 ' + num(row.industrial) + '</b>');
			return parts.length ? '<div class="mpx-hint">' + parts.join(' · ') + '</div>' : '';
		}).join('');
	}
	function wageItems(t) {
		var h = '<div class="mpx-items"><div class="mpx-irow"><span class="mpx-ih">수당</span>';
		t.allow.forEach(function (it) { h += allowChip(t, it); });
		if (!t.allow.length) h += '<span class="mpx-hint">금액 있는 수당 없음</span>';
		h += '</div><div class="mpx-irow"><span class="mpx-ih">공제</span>' + insChip(t);
		t.ded.forEach(function (it) { h += '<span class="mpx-ichip is-unk"><span class="k">' + esc(it.k) + '</span> <b>' + (it.v === null ? '–' : num(it.v)) + '</b><span class="tag">확인 필요</span></span>'; });
		return h + '</div></div>';
	}
	function emptyPayroll() {
		return '<div class="mpx-tempty"><span>이 귀속월 저장 자료가 없어요</span><div class="mpx-actions">' +
			'<a class="mpx-btn is-primary is-small" href="' + esc(url({part:'upload', upload_mode:'teams'})) + '">팀스에서 가져오기</a>' +
			'<a class="mpx-btn is-small" href="' + esc(url({part:'upload', upload_mode:'excel'})) + '">급여 파일 올리기</a></div></div>';
	}
	function taxDivision(r, at) {
		var division = r.state === '해지' || r.ob === '해지' ? '해지' : (r.ob === '월별' ? '매월' : r.ob || '–');
		var label = '<span class="mpx-fchip">' + esc(division) + '</span>';
		if (division === '해지') return label;
		if (r.when !== '당월' && r.when !== '익월') return label + '<span class="mpx-fchip is-red">당/익월 미입력 · 확인 필요</span>';
		return label + '<span class="mpx-fchip">' + esc(r.when + ' · ' + mon(at[1]) + ' 지급=' + mon(at[r.when === '당월' ? 1 : 0]) + ' 귀속') + '</span>';
	}
	/* 팀스 양식: 사업자 정보 / 인건비 작업 관리 / 원천세 작업 관리 */
	function detailTable(d, r, at, views, vkeys) {
		var plain = d.bizno, fmt = plain.length === 10 ? plain.slice(0, 3) + '-' + plain.slice(3, 5) + '-' + plain.slice(5) : plain;
		var v = views[T.view] || { types: [], total: { people: 0, pay: 0, tax: 0, local: 0, nosub: 0 }, attrs: [] };
		var live = (r.cells || []).filter(function (c) { return c.word && c.status !== '대상 아님'; });
		var hasPeople = v.types.some(function (t) { return t.people > 0; });
		var h = '<div class="mpx-tms">';
		var info = [
			['사업자명', '<b>' + esc(d.company) + '</b>' + (r.sum ? '<span class="mpx-sum">합산신고</span>' : '') + (!d.row ? '<b class="mpx-warn">이 지급월 시트 목록에 없음</b>' : '')],
			['사업자등록번호', '<span class="mpx-tcopy">' + esc(fmt) + '<button type="button" data-act="copy" data-v="' + esc(fmt) + '">복사</button><span class="mpx-hint">·</span>' + esc(plain) + '<button type="button" data-act="copy" data-v="' + esc(plain) + '">복사</button></span>'],
			['귀속월 / 지급월', (live.length ? esc(live.map(function (c) { return mon(c.attr); }).join('·')) + ' 귀속 → ' : '') + esc(mon(at[1])) + ' 지급'],
			['원천세 신고 구분', taxDivision(r, at)],
			[mon(at[1]) + ' 메모', r.mmemo ? esc(r.mmemo) : '<span class="mpx-hint">-</span>'],
			['신고팀 메모', r.memo ? '<span class="mpx-pre">' + esc(r.memo) + '</span>' : '<span class="mpx-hint">-</span>']
		];
		if (r.ceo || r.note) info.push(['대표', r.ceo ? esc(r.ceo) : '<span class="mpx-hint">-</span>'], ['참고', r.note ? esc(r.note) : '<span class="mpx-hint">-</span>']);
		h += '<section class="mpx-tsec"><h2 class="mpx-th2"><span aria-hidden="true"></span>사업자 정보</h2><div class="mpx-scroll"><div class="mpx-tinfo">';
		info.forEach(function (x) { h += '<div class="mpx-tth">' + esc(x[0]) + '</div><div class="mpx-ttd">' + x[1] + '</div>'; });
		h += '</div></div>' + detailSource(d) + '</section>';

		h += '<section class="mpx-tsec"><div class="mpx-tsec-h"><h2 class="mpx-th2"><span aria-hidden="true"></span>인건비 작업 관리</h2>';
		if (vkeys.length) {
			h += '<div class="mpx-seg" role="tablist" aria-label="귀속월">';
			vkeys.forEach(function (k) { h += '<button type="button" role="tab" aria-selected="' + (T.view === k) + '" class="' + (T.view === k ? 'is-on' : '') + '" data-act="view" data-v="' + esc(k) + '">' + (k === 'sum' ? '합계' : esc(mon(k)) + ' 귀속') + '</button>'; });
			h += '</div>';
		}
		h += '</div><div class="mpx-scroll"><div class="mpx-twrap"><div class="mpx-tmain">';
		h += '<div class="mpx-tgrid is-pay"><div class="mpx-tth c">구분</div><div class="mpx-tth c">인원</div><div class="mpx-tth c">총 지급액</div><div class="mpx-tth c">소득세</div><div class="mpx-tth c">지방 소득세</div><div class="mpx-tth c">차인 지급액</div><div class="mpx-tth c">엑셀 받기</div></div>';
		v.types.forEach(function (t) {
			if (!t.people) return;
			h += '<div class="mpx-tgrid is-pay"><div class="mpx-ttd c b">' + esc(t.label) + '</div><div class="mpx-ttd c">' + num(t.people) + '</div>'
				+ '<div class="mpx-ttd r b">' + amountOrMissing(t, t.key === 'wage' ? '지급액계' : t.key === 'daily' ? '총지급액' : '지급총액', t.pay) + '</div><div class="mpx-ttd r">' + amountOrMissing(t, '소득세', t.tax) + '</div><div class="mpx-ttd r">' + amountOrMissing(t, '지방소득세', t.local) + '</div><div class="mpx-ttd r">' + amountOrMissing(t, '차인지급액', t.net) + '</div>'
				+ '<div class="mpx-ttd c mpx-dl">' + dlButtons(t) + '</div></div>';
			h += '<div class="mpx-titems">' + (t.key === 'wage' ? wageItems(t) : incomeDetails(t)) + '</div>';
		});
		h += '</div><div class="mpx-tside"><div class="mpx-tth c">작업 상태</div>';
		if (hasPeople) {
			h += '<div class="mpx-ttd c is-col">';
			var keys = T.view === 'sum' ? v.attrs : [T.view];
			live.filter(function (c) { return keys.indexOf(c.attr) >= 0; }).forEach(function (c) {
				h += '<span class="mpx-tst">' + badge(c.status, c.word, 'is-round') + '</span>';
			});
			h += '<span class="mpx-hint is-xs">시트 수집 칸</span></div>';
		}
		h += '</div></div></div>' + (hasPeople ? '' : emptyPayroll()) + '</section>';

		var tot = v.total;
		h += '<section class="mpx-tsec"><h2 class="mpx-th2"><span aria-hidden="true"></span>원천세 작업 관리<small>원천징수이행상황신고서 기준 · 일용 제외</small></h2><div class="mpx-scroll"><div class="mpx-twrap"><div class="mpx-tmain">';
		h += '<div class="mpx-tgrid is-tax"><div class="mpx-tth c">구분</div><div class="mpx-tth c">인원</div><div class="mpx-tth c">총 지급액</div><div class="mpx-tth c">소득세</div><div class="mpx-tth c">지방 소득세</div>';
		if (hasPeople && tot.people) h += '<div class="mpx-ttd c b">국세</div><div class="mpx-ttd c">' + num(tot.people) + '</div><div class="mpx-ttd r is-col"><b>' + amountOrMissing(tot, 'pay', tot.pay) + '</b>' + (tot.nosub ? '<small class="mpx-nosub">미제출비과세 ' + num(tot.nosub) + ' 제외</small>' : '') + (tot.allow_warning ? '<small class="mpx-warn">확인 필요 수당 있음 · 금액이 바뀔 수 있어요</small>' : '') + '</div><div class="mpx-ttd r b">' + amountOrMissing(tot, 'tax', tot.tax) + '</div><div class="mpx-ttd is-blank"></div>'
			+ '<div class="mpx-ttd c b">지방세</div><div class="mpx-ttd is-blank"></div><div class="mpx-ttd is-blank"></div><div class="mpx-ttd is-blank"></div><div class="mpx-ttd r b">' + amountOrMissing(tot, 'local', tot.local) + '</div>';
		h += '</div>';
		h += '</div><div class="mpx-tside is-wide"><div class="mpx-tth c">작업 상태</div>' +
			(hasPeople ? '<div class="mpx-ttd c is-col mpx-close">' + closeBox(d, r) + '</div>' : '') +
			'</div></div></div>' + (hasPeople ? '' : emptyPayroll()) + '</section>';
		return h + '</div>';
	}
	function detailSource(d) {
		var keys = T.view === 'sum' ? Object.keys(d.files || {}) : [T.view];
		var files = keys.map(function (k) { return (d.files || {})[k]; }).filter(Boolean);
		if (!files.length) return '';
		return '<p class="mpx-saved-source">저장 자료 · ' + files.map(function (f) { return (f.source === 'teams' ? '팀스' : '엑셀') + ' · ' + esc(dt(f.regdate).slice(5, 16)); }).join(' / ') + '</p>'
			+ (files.some(function (f) { return f.snapshot_incomplete; }) ? '<p class="mpx-warn">팀스 마감 자료 중 빠진 소득이 있어요</p>' : '');
	}
	function renderDetail() {
		var d = D.detail, r = d.row || {};
		var at = attrsPrevCur();
		var views = d.views || {};
		var vkeys = Object.keys(views).filter(function (k) { return k !== 'sum'; }).sort();
		if (views.sum) vkeys.unshift('sum');
		if (!T.view || !views[T.view]) T.view = vkeys[0] || '';
		var h = '<div class="mpx-dtop"><a class="mpx-back" href="' + esc(url({})) + '">← 사업장 현황</a>' + formBar() + '</div>';
		h += sheetNote();
		if ((D.prefs || {}).detail_form === 'table' || !views[T.view] || !views[T.view].types.length) {
			h += detailTable(d, r, at, views, vkeys) + filesSection(d, at);
			if (T.chk) h += checkModal();
			app.innerHTML = h;
			return;
		}
		h += cardDetail(d, r, at, views, vkeys);
		if (T.chk) h += checkModal();
		app.innerHTML = h;
	}
	function cardDetail(d, r, at, views, vkeys) {
		var h = '';
		var cur = (r.cells || []).slice().reverse().filter(function (c) { return c.status !== '' && c.status !== '대상 아님'; })[0] || (r.cells || [])[0];
		var plain = d.bizno, fmt = plain.length === 10 ? plain.slice(0, 3) + '-' + plain.slice(3, 5) + '-' + plain.slice(5) : plain;
		h += '<header class="mpx-dhead"><div class="mpx-dh-l"><div class="mpx-dh-t"><h2>' + esc(d.company) + '</h2>' + (r.sum ? '<span class="mpx-sum is-big">합산신고</span>' : '') + (cur ? badge(cur.status, cur.word, 'is-round') : '') + '</div>';
		h += '<div class="mpx-copies"><span>' + esc(fmt) + '<button type="button" data-act="copy" data-v="' + esc(fmt) + '">복사</button></span><span>' + esc(plain) + '<button type="button" data-act="copy" data-v="' + esc(plain) + '">복사</button></span></div>';
		h += '<p class="mpx-hint">' + taxDivision(r, at) + (r.ceo ? ' · 대표 ' + esc(r.ceo) : '') + (!d.row ? ' · <b class="mpx-warn">이 지급월 시트 목록에 없음</b>' : '') + '</p>';
		if (r.cells && r.cells.length) {
			h += '<p class="mpx-dcells">' + r.cells.map(function (c) { return '<span>' + esc(c.label) + ' ' + badge(c.status, c.word) + '</span>'; }).join('') + '</p>';
		}
		h += '</div><div class="mpx-dh-r">';
		if (r.mmemo) h += '<div class="mpx-dmemo is-m"><b>' + esc(mon(at[1])) + ' 메모 :</b> ' + esc(r.mmemo) + '</div>';
		if (r.memo) h += '<div class="mpx-dmemo"><b>신고팀 메모 :</b> ' + esc(r.memo) + '</div>';
		if (r.note) h += '<div class="mpx-note">참고 : ' + esc(r.note) + '</div>';
		h += '</div></header>' + detailSource(d);

		if (!vkeys.length) {
			h += '<section class="mpx-card"><h2>인건비</h2><p>아직 올린 급여 파일이 없어요.</p><div class="mpx-actions">';
			at.forEach(function (a) { h += uploadInput(d.bizno, a, mon(a) + ' 귀속 올리기', 'detail'); });
			h += '</div></section>';
			return h;
		}

		var v = views[T.view];
		h += '<section class="mpx-card is-flush"><div class="mpx-card-h is-pad"><h2>인건비</h2><div class="mpx-seg" role="tablist" aria-label="귀속월">';
		vkeys.forEach(function (k) {
			h += '<button type="button" role="tab" aria-selected="' + (T.view === k) + '" class="' + (T.view === k ? 'is-on' : '') + '" data-act="view" data-v="' + esc(k) + '">' + (k === 'sum' ? '합계' : esc(mon(k)) + ' 귀속') + '</button>';
		});
		h += '</div></div><div class="mpx-scroll"><div class="mpx-dt">';
		h += '<div class="mpx-dtr is-head"><span>소득</span><span class="r">인원</span><span class="r">총 지급액</span><span class="r">소득세</span><span class="r">지방소득세</span><span class="r">차인 지급액</span><span class="c">엑셀 받기</span></div>';
		v.types.forEach(function (t) {
			h += '<div class="mpx-dblock"><div class="mpx-dtr"><b>' + esc(t.label) + '</b><span class="r">' + num(t.people) + '명</span><span class="r b">' + amountOrMissing(t, t.key === 'wage' ? '지급액계' : t.key === 'daily' ? '총지급액' : '지급총액', t.pay) + '</span><span class="r">' + amountOrMissing(t, '소득세', t.tax) + '</span><span class="r">' + amountOrMissing(t, '지방소득세', t.local) + '</span><span class="r">' + amountOrMissing(t, '차인지급액', t.net) + '</span><span class="c mpx-dl">' + dlButtons(t) + '</span></div>';
			h += t.key === 'wage' ? wageItems(t) : incomeDetails(t);
			h += '</div>';
		});
		var tot = v.total;
		h += '<div class="mpx-dtr is-total"><span class="mpx-tlabel"><b>합계</b><small>원천징수이행상황<br>신고서 기준 · 일용 제외</small></span><span class="r">' + num(tot.people) + '명</span><span class="r"><b>' + amountOrMissing(tot, 'pay', tot.pay) + '</b>' + (tot.nosub ? '<small class="mpx-nosub">미제출비과세 ' + num(tot.nosub) + ' 제외</small>' : '') + (tot.allow_warning ? '<small class="mpx-warn">확인 필요 수당 있음 · 금액이 바뀔 수 있어요</small>' : '') + '</span><span class="r b">' + amountOrMissing(tot, 'tax', tot.tax) + '</span><span class="r b">' + amountOrMissing(tot, 'local', tot.local) + '</span><span class="mpx-close">' + closeBox(d, r) + '</span></div>';
		h += '</div></div></section>';

		h += filesSection(d, at);
		return h;
	}
	function dlButtons(t) {
		var v = D.detail.views[T.view];
		if (t.key === 'etc') {
			return '<span class="mpx-dlrow"><button type="button" class="mpx-dlb is-off" disabled>' + esc(T.view === 'sum' ? '합산 ' + rangeLabel(t.attrs) : mon(T.view)) + '</button></span><span class="mpx-dlnote is-gray">엑셀 만들기 막힘 · 양식 준비 전</span>';
		}
		var btns = [];
		if (T.view !== 'sum') btns.push([mon(T.view), [T.view]]);
		else if (t.key === 'wage') t.attrs.forEach(function (a) { btns.push([mon(a), [a]]); });
		else btns.push([t.attrs.length > 1 ? '합산 ' + rangeLabel(t.attrs) : mon(t.attrs[0]), t.attrs]);
		var h = '<span class="mpx-dlrow">' + btns.map(function (b) { return '<button type="button" class="mpx-dlb" data-act="dl" data-type="' + t.key + '" data-attrs="' + esc(b[1].join(',')) + '" data-label="' + esc(b[0]) + '">' + esc(b[0]) + '</button>'; }).join('') + '</span>';
		var got = T.got[t.key + ':' + T.view];
		if (got) h += '<span class="mpx-dlnote' + (got.bad ? ' is-amber' : '') + '">' + esc(got.text) + '</span>';
		return h;
	}
	function rangeLabel(attrs) { var a = attrs.slice().sort(); return a.length > 1 ? parseInt(a[0].slice(4), 10) + '~' + mon(a[a.length - 1]) : mon(a[0]); }
	function allowChip(t, it) {
		var id = 'a:' + it.k, open = T.pop === id;
		var ty = it.type, cls = ty === '' ? 'is-unk' : ty === '제출비과세' ? 'is-sub' : ty === '미제출비과세' ? 'is-nosub' : '';
		var tag = ty === '' ? '확인 필요' + (it.reason ? ' · ' + it.reason : '') : ty === '제출비과세' ? '제출' : ty === '미제출비과세' ? '미제출' : '';
		var h = '<span class="mpx-ipop"><button type="button" class="mpx-ichip ' + cls + '" aria-expanded="' + open + '" data-act="pop" data-v="' + esc(id) + '"><span class="k">' + esc(it.k) + '</span> <b>' + (it.v === null ? '–' : num(it.v)) + '</b><span class="tag">' + esc(it.v === null ? '확인 필요 · 팀스에서 빈 값으로 옴' : tag) + ' ▾</span></button>';
		if (open) {
			h += '<span class="mpx-popbox"><span class="mpx-hint">"' + esc(it.k) + '" ' + (ty === '' ? '종류 정하기' : '종류 바꾸기') + ' · Esc로 닫기</span><span class="mpx-poprow"><select aria-label="' + esc(it.k) + ' 종류" data-allow="' + esc(it.k) + '">' + typeOptions(ty || '', ty ? '' : '종류 고르기') + '</select><button type="button" class="mpx-btn is-primary is-small" data-act="allow-save">저장</button></span><span class="mpx-hint is-xs">이 사업장의 예외로 저장해요.</span></span>';
		}
		return h + '</span>';
	}
	function insChip(t) {
		var open = T.pop === 'ins', missing = t.ins.some(function (x) { return x.v === null; });
		var h = '<span class="mpx-ipop"><button type="button" class="mpx-ichip' + (missing ? ' is-unk' : '') + '" aria-expanded="' + open + '" data-act="pop" data-v="ins"><span class="k">보험료</span> <b>' + (missing ? '– · 확인 필요' : t.ins_sum ? num(t.ins_sum) : '없음') + '</b><span class="tag">▾</span></button>';
		if (open) {
			h += '<span class="mpx-popbox is-narrow">' + t.ins.map(function (x) { return '<span class="mpx-insr"><span>' + esc(x.k) + '</span><b class="' + (x.v ? '' : 'is-none') + '">' + (x.v === null ? '– · 확인 필요' : x.v ? num(x.v) : '없음') + '</b></span>'; }).join('') + '</span>';
		}
		return h + '</span>';
	}
	function closeTargets(d, r) {
		var keys = T.view === 'sum' ? (d.views.sum.attrs || []) : [T.view];
		return (r.cells || []).filter(function (c) { return keys.indexOf(c.attr) >= 0 && c.status !== '' && c.status !== '대상 아님'; });
	}
	function closeBox(d, r) {
		if (!ADMIN) return '';
		var cells = closeTargets(d, r);
		var labels = cells.map(function (c) { return mon(c.attr); }).join('·');
		var closed = cells.length && cells.every(function (c) { return d.closed[c.attr]; });
		if (!d.row || !cells.length) return '<span class="mpx-hint is-xs">시트에 마감 표시할 수집 칸이 없음</span>';
		if (T.close === 'busy') return '<span class="mpx-hint">시트에 쓰는 중…</span>';
		if (closed || T.close === 'done') {
			var olds = cells.map(function (c) { return (d.closed[c.attr] || {}).old; }).filter(Boolean).join(' · ');
			return '<b class="mpx-okt">시트에 "' + esc((d.closed[cells[0].attr] || {}).value || '마감') + '" 반영됨</b>' + (T.closeAt ? '<span class="mpx-hint is-xs">이 사업장 시트 정보도 바로 업데이트됨 · ' + esc(T.closeAt) + '</span>' : '') + '<button type="button" class="mpx-linkbtn" data-act="close-undo">되돌리기' + (olds ? ' (원래 글자: ' + esc(olds) + ')' : '') + '</button>';
		}
		if (!d.oauth_ready || !d.gauth) {
			return '<button type="button" class="mpx-cbtn" disabled>먼저 내 구글 계정을 연결하세요</button><span class="mpx-hint is-xs">' + (d.oauth_ready ? '<a href="' + esc(GOOGLE) + '">구글 계정 연결</a> (오른쪽 위 사람 아이콘)' : '설정 › 권한에서 구글 OAuth 클라이언트를 먼저 넣어야 함') + '</span>';
		}
		var value = (r.when === '익월' ? '익월' : '') + (r.ob === '반기' ? '반기' : '') + '마감';
		if (T.close === 'ask') {
			return '<span class="mpx-hint is-dark">시트의 ' + esc(labels) + ' 귀속 수집 칸을<br>"' + esc(value) + '"(으)로 바꿀까요?</span><span class="mpx-actions"><button type="button" class="mpx-btn" data-act="close-cancel">취소</button><button type="button" class="mpx-cbtn" data-act="close-ok">바꾸기</button></span>';
		}
		return '<button type="button" class="mpx-cbtn" data-act="close-ask">작업 끝 · 시트에 마감 표시</button><span class="mpx-hint is-xs">관리자만 보임 · ' + esc(labels) + ' 귀속 수집 칸 → "' + esc(value) + '" · 내 구글 계정으로 기록</span>';
	}
	function checkModal() {
		var c = T.chk;
		var h = '<div class="mpx-modal" data-act="modal-bg"><div role="dialog" aria-modal="true" aria-labelledby="mpx-chk-t" class="mpx-dialog">';
		h += '<div class="mpx-dialog-h"><span class="mpx-badge" style="background:#fbe4e4;color:#9b1c1c">DB와 다름</span><b id="mpx-chk-t">' + esc(c.title) + '</b></div>';
		h += '<span class="mpx-hint">만든 엑셀을 다시 읽어 DB와 맞춰 본 결과예요.</span><div class="mpx-chk">';
		c.checks.forEach(function (x) { h += '<div><span class="k">' + esc(x.k) + '</span><span>' + esc(x.v) + '</span><span class="' + (x.ok ? 'is-ok' : 'is-bad') + '">' + (x.ok ? '같음' : '다름') + '</span></div>'; });
		h += '</div><span class="mpx-hint">그래도 받으면 받은 사람·시각과 다른 칸이 기록에 남아요.</span><div class="mpx-actions is-end"><button type="button" class="mpx-btn" data-act="chk-cancel">취소</button><button type="button" class="mpx-btn is-danger" data-act="chk-go">그래도 받기</button></div></div></div>';
		return h;
	}
	function download(u) {
		var a = document.createElement('a');
		a.href = u;
		document.body.appendChild(a);
		a.click();
		a.remove();
	}
	function bindDetail() {
		escHooks.push(function () {
			if (T.chk) { T.chk = null; renderDetail(); return true; }
			if (T.pop) { T.pop = ''; renderDetail(); return true; }
			if (T.close === 'ask') { T.close = ''; renderDetail(); return true; }
			return false;
		});
		app.addEventListener('click', function (e) {
			var b = e.target.closest('[data-act]');
			if (!b) {
				if (T.pop && !e.target.closest('.mpx-popbox')) { T.pop = ''; renderDetail(); }
				return;
			}
			var a = b.getAttribute('data-act'), d = D.detail;
			if (a === 'view') { T.view = b.getAttribute('data-v'); T.pop = ''; T.close = ''; renderDetail(); return; }
			if (a === 'form') {
				D.prefs = D.prefs || {};
				D.prefs.detail_form = b.getAttribute('data-v');
				T.pop = '';
				T.saved = '저장 중…';
				renderDetail();
				call('procMoonsterPayrollSavePref', { key: 'detail_form', value: D.prefs.detail_form }, function () { T.saved = '내 계정에 저장됨 · 바꿀 때까지 이 양식으로 보여요'; renderDetail(); }, function () { T.saved = '저장하지 못했어요 (이번에만 이 양식)'; renderDetail(); });
				return;
			}
			if (a === 'pop') { var v = b.getAttribute('data-v'); T.pop = T.pop === v ? '' : v; renderDetail(); return; }
			if (a === 'copy') {
				var txt = b.getAttribute('data-v');
				var done = function () { b.textContent = '복사됨'; setTimeout(function () { b.textContent = '복사'; }, 1500); };
				if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(txt).then(done, function () { window.prompt('복사해 주세요', txt); });
				else window.prompt('복사해 주세요', txt);
				return;
			}
			if (a === 'allow-save') {
				var s = b.parentNode.querySelector('select');
				if (!s.value) { s.focus(); return; }
				b.disabled = true;
				call('procMoonsterPayrollDictSet', { kind: 'allow', scope: 'exception', bizno: d.bizno, name: s.getAttribute('data-allow'), value: s.value }, function () { location.reload(); }, function (x) { b.disabled = false; alertMsg(x); });
				return;
			}
			if (a === 'dl') {
				var type = b.getAttribute('data-type'), attrs = b.getAttribute('data-attrs'), label = b.getAttribute('data-label');
				var key = type + ':' + T.view;
				b.disabled = true;
				b.textContent = '만드는 중…';
				call('procMoonsterPayrollExport', { type: type, bizno: d.bizno, attrs: attrs }, function (res) {
					if (res.ok) {
						T.got[key] = { text: label + ' · DB와 일치 · 받음' };
						renderDetail();
						download(res.url);
					} else {
						var tl = { wage: '근로소득', biz: '사업소득', daily: '일용소득' }[type] || '';
						T.chk = { key: key, label: label, url: res.url + (res.url.indexOf('?') >= 0 ? '&' : '?') + 'force=Y', checks: res.checks || [], title: tl + ' · ' + label + ' 엑셀' };
						renderDetail();
						var go = app.querySelector('[data-act="chk-cancel"]');
						if (go) go.focus();
					}
				}, function (x) { alertMsg(x); renderDetail(); });
				return;
			}
			if (a === 'chk-cancel' || (a === 'modal-bg' && e.target === b)) { T.chk = null; renderDetail(); return; }
			if (a === 'chk-go') {
				T.got[T.chk.key] = { text: 'DB와 다름 · 그래도 받음 · 기록됨', bad: true };
				var u = T.chk.url;
				T.chk = null;
				renderDetail();
				download(u);
				return;
			}
			if (a === 'close-ask') { T.close = 'ask'; renderDetail(); return; }
			if (a === 'close-cancel') { T.close = ''; renderDetail(); return; }
			if (a === 'close-ok' || a === 'close-undo') {
				var undo = a === 'close-undo';
				var cells = closeTargets(d, d.row || {});
				T.close = 'busy';
				renderDetail();
				call('procMoonsterPayrollSheetClose', { bizno: d.bizno, attrs: cells.map(function (c) { return c.attr; }).join(','), undo: undo ? 'Y' : '' }, function (res) {
					(res.cells || []).forEach(function (c) {
						if (undo) delete d.closed[c.attr];
						else d.closed[c.attr] = { value: c.value, old: c.old };
					});
					T.close = '';
					T.closeAt = undo ? '' : (res.at || '');
					// 보관본 그 칸도 바뀌었으니 화면 줄도 바로 고침
					(res.cells || []).forEach(function (c) {
						(d.row && d.row.cells || []).forEach(function (rc) { if (rc.attr === c.attr) rc.word = c.value; });
					});
					renderDetail();
				}, function (x) { T.close = ''; renderDetail(); alertMsg(x); });
			}
		});
	}

	/* ── 분류 관리 ── */
	var K = { rows: [] };
	function exceptionList(dd, name, common) {
		var entries = (dd.exceptions || {})[name] || {}, sites = Object.keys(entries);
		if (!sites.length) return '–';
		return '<details><summary>' + sites.length + '곳</summary>' + sites.map(function (site) {
			return '<div class="mpx-urow"><span>' + esc((dd.exception_companies || {})[site] || bizFmt(site)) + ' · ' + esc(entries[site]) + '</span><button type="button" class="mpx-btn is-small" data-act="except-delete" data-name="' + esc(name) + '" data-site="' + esc(site) + '">지우기</button></div>';
		}).join('') + '<button type="button" class="mpx-btn is-small" data-act="except-delete" data-name="' + esc(name) + '" data-count="' + sites.length + '" data-common="' + esc(common) + '">예외 전체 지우기</button></details>';
	}
	function renderDict() {
		var dd = D.dict, tab = dd.tab;
		var h = '<nav class="mpx-subnav" aria-label="분류 관리">'
			+ [['word', '수집 단어'], ['memo', '메모 키워드'], ['allow', '수당 항목']].map(function (x) { return '<a class="' + (tab === x[0] ? 'is-on' : '') + '" href="' + esc(url({ view: 'dict', tab: x[0] })) + '"' + (tab === x[0] ? ' aria-current="page"' : '') + '>' + x[1] + '</a>'; }).join('')
			+ '<span class="mpx-hint">로그인한 사람 누구나 고칠 수 있음 · 고친 사람·시각 기록</span></nav>';
		if (tab === 'word') {
			h += '<p class="mpx-desc">시트 수집 칸 글자를 상태로 바꾸는 표 · 글자가 정확히 같아야 맞음(기본) · 드물게 "포함"을 켠 단어만 그 글자가 들어간 칸도 맞춤 · 빈칸은 항상 숨김, 날짜(예 10/27)는 항상 작업 필요 · 표에 없는 글자는 미분류로 뜸 · "대상 아님" 단어는 합산신고로 세지 않음</p>';
		} else if (tab === 'memo') {
			h += '<p class="mpx-desc">지급월 메모·신고팀 메모에 이 글자가 들어 있으면 그 묶음으로 모아 보기 · 한 메모가 여러 묶음에 들어갈 수 있음 · 아무 묶음에도 안 들면 "키워드 없음"</p>';
		} else {
			h += '<p class="mpx-desc">근로소득 엑셀의 수당 칸 이름으로 종류를 정함 · 같은 이름 먼저 찾고, 없으면 "이름 포함"을 켠 수당은 그 글자가 들어간 칸도 같은 수당으로 봄(예: 식대 → 중식대) · 표에 없는 수당은 과세로 보고 "처음 본 수당"에 뜸 · 미제출비과세는 상세 합계 줄의 총 지급액에서만 뺌</p>';
		}
		if (dd.unknown && dd.unknown.length && tab !== 'memo') {
			h += '<div class="mpx-card is-red"><div><b>' + (tab === 'word' ? '시트에서 찾은 미분류 단어' : '처음 본 수당') + '</b> · ' + (tab === 'word' ? '상태' : '종류') + '를 고르고 [추가]를 누르면 바로 표에 저장됨</div>';
			dd.unknown.forEach(function (u) {
				h += '<div class="mpx-urow"><b>' + esc(u.w) + '</b><span class="mpx-hint">' + num(u.n) + '곳</span><select data-unk="' + esc(u.w) + '">' + (tab === 'word' ? statusOptions('', '상태 고르기') : typeOptions('', '종류 고르기')) + '</select><button type="button" class="mpx-btn is-primary is-small" data-act="unk-add">추가</button></div>';
			});
			h += '</div>';
		}
		var heads = tab === 'word' ? ['단어', '상태', '꼬리표', '포함(드물게)', '고친 사람·시각', ''] : tab === 'memo' ? ['묶음 이름', '들어 있으면 (쉼표로 구분)', '고친 사람·시각', ''] : ['수당 이름', '공통 종류', '사업장 예외', '고친 사람·시각', ''];
		h += '<div class="mpx-card is-flush"><div class="mpx-ktable is-' + tab + '"><div class="mpx-ktr is-head">' + heads.map(function (x) { return '<span>' + x + '</span>'; }).join('') + '</div>';
		K.rows.forEach(function (r, i) {
			h += '<div class="mpx-ktr" data-i="' + i + '"><input type="text" data-f="name" value="' + esc(r.name) + '" aria-label="' + heads[0] + '">';
			if (tab === 'word') {
				h += '<span class="mpx-sel">' + dot(r.value) + '<select data-f="value" aria-label="상태">' + statusOptions(r.value, r.value ? '' : '상태 고르기') + '</select></span>';
				h += '<span class="mpx-tags"><label><input type="checkbox" data-f="t-반기"' + (/반기/.test(r.tags) ? ' checked' : '') + '>반기</label><label><input type="checkbox" data-f="t-익월"' + (/익월/.test(r.tags) ? ' checked' : '') + '>익월</label></span>';
				h += '<label class="mpx-inc"><input type="checkbox" data-f="inc"' + (r.inc === 'Y' ? ' checked' : '') + '>켜기</label>';
			} else if (tab === 'memo') {
				h += '<input type="text" data-f="words" value="' + esc(r.words) + '" aria-label="키워드">';
			} else {
				h += '<span class="mpx-sel"><button type="button" class="mpx-ichip" data-act="allow-edit">' + esc(r.value) + ' ▾</button><select hidden data-f="value" aria-label="공통 종류">' + typeOptions(r.value) + '</select></span>';
				h += '<span>' + exceptionList(dd, r.name, r.value) + '</span>';
			}
			h += '<span class="mpx-who">' + (r.nick ? esc(r.nick) + '<br>' : '') + esc(dt(r.updated)) + '</span><button type="button" class="mpx-btn is-small" data-act="k-del">삭제</button></div>';
		});
		h += '<div class="mpx-actions is-pad"><button type="button" class="mpx-btn" data-act="k-add">+ ' + (tab === 'word' ? '단어' : tab === 'memo' ? '묶음' : '수당') + ' 추가</button>'
			+ form('procMoonsterPayrollDictSave', { tab: tab, rows: '' }, '<button type="submit" class="mpx-btn is-primary">저장</button>', 'id="mpx-kform" class="mpx-inline-form"') + '</div></div></div>';
		if (tab === 'allow') {
			Object.keys(dd.exceptions || {}).filter(function (name) { return !K.rows.some(function (r) { return r.name === name; }); }).forEach(function (name) {
				h += '<div class="mpx-urow"><b>' + esc(name) + '</b>' + exceptionList(dd, name, '') + '</div>';
			});
		}
		if (dd.log && dd.log.length) {
			h += '<section class="mpx-card"><h2>최근 고친 기록</h2><ul class="mpx-log">' + dd.log.map(function (l) { return '<li><b>' + esc(l.nick || '?') + '</b> · ' + esc(dt(l.regdate)) + ' · ' + esc(l.changes.slice(0, 6).join(' / ')) + (l.changes.length > 6 ? ' 외 ' + (l.changes.length - 6) + '곳' : '') + '</li>'; }).join('') + '</ul></section>';
		}
		app.innerHTML = h;
	}
	function bindDict() {
		K.rows = (D.dict.rows || []).map(function (r) { return Object.assign({}, r); });
		var tab = D.dict.tab;
		function pull(el) {
			var tr = el.closest('.mpx-ktr[data-i]');
			if (!tr) return;
			var r = K.rows[+tr.getAttribute('data-i')], f = el.getAttribute('data-f');
			if (!f) return;
			if (f === 'inc') r.inc = el.checked ? 'Y' : 'N';
			else if (f.indexOf('t-') === 0) {
				var t = (r.tags || '').split(',').filter(Boolean), w = f.slice(2);
				t = t.filter(function (x) { return x !== w; });
				if (el.checked) t.push(w);
				r.tags = t.join(',');
			} else r[f] = el.value;
			K.dirty = true;
		}
		app.addEventListener('input', function (e) { pull(e.target); });
		app.addEventListener('change', function (e) { pull(e.target); if (e.target.getAttribute('data-f') === 'value') renderDict(); });
		app.addEventListener('click', function (e) {
			var b = e.target.closest('[data-act]');
			if (!b) return;
			var a = b.getAttribute('data-act');
			if (a === 'allow-edit') {
				var select = b.parentNode.querySelector('select'); b.hidden = true; select.hidden = false; select.focus();
				if (typeof select.showPicker === 'function') { try { select.showPicker(); } catch (_) {} }
				return;
			}
			if (a === 'except-delete') {
				var name = b.getAttribute('data-name'), site = b.getAttribute('data-site') || '';
				if (!site && !window.confirm(name + ' 수당의 사업장 예외 ' + b.getAttribute('data-count') + '곳을 모두 지울까요? ' + (b.getAttribute('data-common') ? '모두 공통 종류로 돌아가요.' : '모두 확인 필요로 돌아가요.'))) return;
				b.disabled = true;
				call('procMoonsterPayrollDictSet', {kind:'allow', scope:'exception', name:name, bizno:site, delete_all:site ? '' : 'Y'}, function () {
					var entries = D.dict.exceptions[name];
					if (site) delete entries[site]; else delete D.dict.exceptions[name];
					renderDict();
				}, function (d) { b.disabled = false; alertMsg(d); });
				return;
			}
			if (a === 'k-add') { K.rows.push({ name: '', value: tab === 'word' ? '작업 필요' : tab === 'allow' ? '과세' : '', tags: '', inc: 'N', words: '' }); K.dirty = true; renderDict(); var ins = app.querySelectorAll('.mpx-ktr[data-i] input[data-f="name"]'); if (ins.length) ins[ins.length - 1].focus(); return; }
			if (a === 'k-del') { K.rows.splice(+b.closest('.mpx-ktr').getAttribute('data-i'), 1); K.dirty = true; renderDict(); return; }
			if (a === 'unk-add') {
				var s = b.parentNode.querySelector('select');
				if (!s.value) { s.focus(); return; }
				if (K.dirty && !window.confirm('표에 저장하지 않은 고침이 있어요. 추가하면 화면을 새로 고쳐 그 고침은 사라져요. 계속할까요?')) return;
				b.disabled = true;
				call('procMoonsterPayrollDictSet', { kind: tab === 'word' ? 'word' : 'allow', name: s.getAttribute('data-unk'), value: s.value }, function () { location.reload(); }, function (x) { b.disabled = false; alertMsg(x); });
			}
		});
		app.addEventListener('submit', function (e) {
			if (e.target.id !== 'mpx-kform') return;
			e.target.querySelector('input[name="rows"]').value = JSON.stringify(K.rows);
			K.dirty = false;
		});
		window.addEventListener('beforeunload', function (e) { if (K.dirty) { e.preventDefault(); e.returnValue = ''; } });
	}

	/* ── 내 구글 계정 ── */
	function renderGoogle() {
		var g = D.google;
		var h = '<section class="mpx-card"><h2>내 구글 계정</h2><p class="mpx-desc">사이트에 로그인한 사람마다 따로 연결 · 시트에 "마감" 표시처럼 시트를 고칠 때 이 계정 이름으로 기록됨 · 구글 비밀번호는 저장하지 않음(허가 정보만 암호화 보관) · 이 계정으로 ⟳ 시트 업데이트하기(시트 읽기)와 관리자 마감 표시를 함</p>';
		if (!g.ready) {
			h += '<div class="mpx-flash is-warn"><p>관리자가 아직 구글 OAuth 클라이언트를 넣지 않아 연결할 수 없어요.' + (ADMIN ? ' <a href="' + esc(url({ view: 'config', tab: 'access' })) + '">설정 › 권한</a>' : '') + '</p></div>';
		}
		if (g.mine) {
			h += '<div class="mpx-gbox"><span class="mpx-g" aria-hidden="true">G</span><div><b>' + esc(g.mine.email || '(이메일 모름)') + '</b><span class="mpx-hint">' + esc(dt(g.mine.connected)) + ' 연결' + (g.mine.last_used ? ' · 마지막 사용 ' + esc(dt(g.mine.last_used)) : '') + '</span></div><span class="mpx-badge" style="background:#e3f4e8;color:#1d6b3a">연결됨</span></div>';
			h += '<p class="mpx-hint">허용: 시트 보기·수정 · 쓰는 곳: 오른쪽 위 ⟳ 시트 업데이트하기, 사업장 상세 › 시트에 마감 표시 (관리자만)</p><div class="mpx-actions">' + (g.ready ? '<a class="mpx-btn" href="' + esc(url({ act: 'dispMoonsterPayrollGoogleStart' })) + '">다른 계정으로 바꾸기</a>' : '') + form('procMoonsterPayrollGoogleDisconnect', {}, '<button type="submit" class="mpx-btn is-danger" data-confirm="구글 계정 연결을 끊을까요?">연결 끊기</button>', 'class="mpx-inline-form"') + '</div>';
		} else {
			h += '<div class="mpx-gbox is-off"><div><b>아직 연결한 구글 계정이 없어요</b><span class="mpx-hint">연결하지 않으면 시트를 새로 불러올 수 없고(다른 사람이 불러온 보관본만 보임), 마감 표시 버튼도 눌러지지 않아요.</span></div></div>';
			if (g.ready) h += '<div class="mpx-actions"><a class="mpx-btn is-primary" href="' + esc(url({ act: 'dispMoonsterPayrollGoogleStart' })) + '">구글 계정 연결하기</a><span class="mpx-hint">누르면 구글 로그인 창 → "스프레드시트 보기·수정" 허용 → 이 화면으로 돌아옴</span></div>';
		}
		h += '</section>';
		if (g.all) {
			h += '<section class="mpx-card"><div class="mpx-card-h"><h2>연결 현황</h2><span class="mpx-hint">관리자에게만 보임 · 끊기만 가능(다른 사람 계정으로 연결은 못 함)</span></div><div class="mpx-gtable"><div class="mpx-gtr is-head"><span>사이트 회원</span><span>구글 계정</span><span>마지막 사용</span><span></span></div>';
			g.all.forEach(function (p) {
				h += '<div class="mpx-gtr"><b>' + esc(p.name) + '</b><span>' + esc(p.email) + '</span><span>' + esc(dt(p.last_used) || '아직 없음') + '</span>' + form('procMoonsterPayrollGoogleDisconnect', { member_srl: p.member_srl }, '<button type="submit" class="mpx-btn is-small" data-confirm="' + esc(p.name) + ' 님의 구글 연결을 끊을까요?">끊기</button>', 'class="mpx-inline-form"') + '</div>';
			});
			if (!g.all.length) h += '<p class="mpx-empty">연결한 사람이 없어요</p>';
			h += '</div></section>';
		}
		app.innerHTML = h;
	}

	/* ── 설정 (관리자) ── */
	function renderConfig() {
		var s = D.settings, tab = s.tab;
		var h = '<nav class="mpx-subnav" aria-label="설정">' + [['page', '기본'], ['store', '저장소'], ['sheet', '구글 시트'], ['teams', '팀스 연결'], ['access', '권한'], ['saves', '저장 기록']].map(function (x) { return '<a class="' + (tab === x[0] ? 'is-on' : '') + '" href="' + esc(url({ view: 'config', tab: x[0] })) + '">' + x[1] + '</a>'; }).join('') + '<span class="mpx-hint">관리자만 · 수집 단어·메모 키워드·수당 항목은 메인 탭 "분류 관리"</span></nav>';
		if (tab === 'page') {
			var inner = '<div class="mpx-field"><label for="mpx-title-in">화면 제목</label><input id="mpx-title-in" type="text" name="page_title" value="' + esc(s.page_title) + '" maxlength="60"></div>';
			inner += '<h3>사업·기타 지급일</h3><div class="mpx-field is-row"><label>전달 귀속분 <input type="number" name="biz_day_prev" min="1" max="31" value="' + esc(s.biz_day_prev) + '">일</label><label>그 달 귀속분 <input type="number" name="biz_day_cur" min="1" max="31" value="' + esc(s.biz_day_cur) + '">일</label></div><p class="mpx-hint">예: 9월 귀속 10월 지급분 → 10월 ' + esc(s.biz_day_prev) + '일, 10월 귀속 → 10월 ' + esc(s.biz_day_cur) + '일 · 영수일자도 같은 날</p>';
			inner += '<h3>엑셀 양식 4개</h3><p class="mpx-hint">모듈에 빈 양식이 들어 있음 · 바꿔 올리면 그 양식으로 만듦 · 칸은 머리글 이름으로 찾음</p><div class="mpx-tpls">';
			s.templates.forEach(function (t) {
				inner += '<div class="mpx-tpl"><b>' + esc(t.name) + '</b><span class="mpx-hint">' + (t.uploaded ? '바꾼 양식: ' + esc(t.uploaded.filename) + ' · ' + esc(t.uploaded.at) : '모듈 기본 양식') + ' · <a href="' + esc(t.download) + '">받기</a></span><input type="file" name="tpl_' + t.type + '" accept=".xlsx" aria-label="' + esc(t.label) + ' 양식 바꾸기">' + (t.uploaded ? '<label><input type="checkbox" name="tpl_delete[' + t.type + ']" value="Y">기본 양식으로 되돌리기</label>' : '') + (t.type === 'etc' ? '<span class="mpx-hint is-xs">기타소득 엑셀 만들기는 지금 막혀 있음 (양식 준비 전)</span>' : '') + '</div>';
			});
			inner += '</div><div class="mpx-actions"><button type="submit" class="mpx-btn is-primary">저장</button></div>';
			h += '<section class="mpx-card">' + form('procMoonsterPayrollSaveConfig', { tab: 'page' }, inner, 'enctype="multipart/form-data"') + '</section>';
		} else if (tab === 'sheet') {
			var inner2 = s.check ? '<div class="mpx-flash ' + (s.check.ok ? 'is-ok' : 'is-danger') + '"><p>' + esc(s.check.text) + '</p></div>' : '';
			inner2 += '<div class="mpx-field"><label for="mpx-sid">구글 시트 주소 또는 ID</label><input id="mpx-sid" type="text" name="sheet_id" value="' + esc(s.sheet_id) + '"></div>';
			inner2 += '<div class="mpx-field"><label for="mpx-stab">탭 이름</label><input id="mpx-stab" type="text" name="sheet_tab" value="' + esc(s.sheet_tab) + '"><span class="mpx-hint">{Y} 는 지급 연도로 바뀜 (예: {Y} → 2026)</span></div>';
			inner2 += '<p class="mpx-hint">시트는 ⟳ 시트 업데이트하기를 누른 회원의 구글 계정으로 읽어요(서비스 계정 키 없음). 그 계정이 이 시트를 볼 수 있어야 해요 · 마감 표시는 편집 권한까지</p>';
			inner2 += '<div class="mpx-actions"><button type="submit" class="mpx-btn is-primary">저장</button><a class="mpx-btn" href="' + esc(url({ view: 'config', tab: 'sheet', check: 'Y' })) + '">연결 확인 (내 구글 계정으로 읽어 보기)</a></div>';
			h += '<section class="mpx-card">' + form('procMoonsterPayrollSaveConfig', { tab: 'sheet' }, inner2) + '</section>';
		} else if (tab === 'store') {
			h += storeTab(s.store || {});
		} else if (tab === 'teams') {
			h += teamsTab(s.teams || {});
		} else if (tab === 'saves') {
			h += savesTab(s);
		} else {
			var inner3 = '<h3>급여 화면을 쓸 그룹</h3><p class="mpx-hint">하나도 안 고르면 페이지 "관리" 권한자만 · 최고관리자는 늘 사용</p><div class="mpx-checks">' + s.groups.map(function (g) { return '<label><input type="checkbox" name="manager_groups[]" value="' + g.srl + '"' + (g.on ? ' checked' : '') + '>' + esc(g.title) + '</label>'; }).join('') + '</div>';
			inner3 += '<h3>관리자 그룹</h3><p class="mpx-hint">시트 마감 표시, 구글 계정 연결 현황, 이 설정 · 최고관리자는 늘 관리자</p><div class="mpx-checks">' + s.groups.map(function (g) { return '<label><input type="checkbox" name="admin_groups[]" value="' + g.srl + '"' + (g.admin ? ' checked' : '') + '>' + esc(g.title) + '</label>'; }).join('') + '</div>';
			inner3 += '<label class="mpx-check"><input type="checkbox" name="use_signup" value="Y"' + (s.use_signup === 'Y' ? ' checked' : '') + '>로그인 화면에 회원가입 링크 보이기' + (!s.site_join ? ' <small>(사이트 회원가입이 꺼져 있어 지금은 안 보임)</small>' : '') + '</label>';
			inner3 += '<h3>구글 OAuth 클라이언트 (회원 구글 계정 연결: 시트 읽기·마감 표시)</h3><p class="mpx-hint">구글 클라우드 콘솔 › API 및 서비스 › 사용자 인증 정보 › OAuth 클라이언트 ID(웹 애플리케이션). 아래 "승인된 리디렉션 URI"를 그대로 등록 · 동의 화면은 "게시" 상태로(테스트 모드는 7일마다 연결이 풀림) · Google Sheets API 사용 설정</p>';
			inner3 += '<div class="mpx-field"><label>승인된 리디렉션 URI</label><input type="text" readonly value="' + esc(s.oauth_redirect) + '" onclick="this.select()"></div>';
			inner3 += '<div class="mpx-field"><label for="mpx-ocid">클라이언트 ID</label><input id="mpx-ocid" type="text" name="oauth_client_id" value="' + esc(s.oauth_client_id) + '"></div>';
			inner3 += '<div class="mpx-field"><label for="mpx-osec">클라이언트 보안 비밀번호</label><input id="mpx-osec" type="password" name="oauth_secret" value="" autocomplete="new-password" placeholder="' + (s.oauth_secret_saved ? '저장됨 · 바꿀 때만 입력' : '') + '">' + (s.oauth_secret_saved ? '<label><input type="checkbox" name="oauth_secret_remove" value="Y">저장된 값 지우기</label>' : '') + '</div>';
			inner3 += '<div class="mpx-actions"><button type="submit" class="mpx-btn is-primary">저장</button></div>';
			h += '<section class="mpx-card">' + form('procMoonsterPayrollSaveConfig', { tab: 'access' }, inner3) + '</section>';
		}
		app.innerHTML = h;
	}

	/* ── 급여 자료 DB 파일 (0.18.0) ── */
	var DB_EX = 'C:\\급여자료\\급여자료.db';
	function bytes(n) { n = Number(n) || 0; return n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : n >= 1024 ? Math.round(n / 1024) + ' KB' : n + ' B'; }
	function storeTab(st) {
		var h = '<section class="mpx-card"><div class="mpx-card-h"><h2>급여 자료 DB 파일</h2><span class="mpx-hint">급여·분류 관리·저장 기록·팀스 설정이 모두 이 파일 하나에 들어가요</span></div>';
		if (!st.driver) h += '<div class="mpx-flash is-danger"><p>PHP에 SQLite(pdo_sqlite)가 꺼져 있어요. XAMPP 제어판 › Apache [Config] › php.ini 에서 <b>;extension=pdo_sqlite</b> 앞의 ; 를 지우고 Apache를 다시 켜 주세요.</p></div>';
		h += '<div class="mpx-kv"><span>상태</span><b class="' + (st.ok ? 'mpx-okt' : 'mpx-red') + '">' + (st.ok ? '● 연결됨' : (st.path ? '● 열 수 없음' : '● 연결 안 됨')) + '</b>';
		if (st.path) h += '<span>파일 위치</span><b><code>' + esc(st.path) + '</code></b>';
		if (st.protected_dir) h += '<span>웹 접근 차단</span><b class="' + (st.htaccess ? '' : 'mpx-red') + '">.htaccess ' + (st.htaccess ? '있음' : '없음') + '</b>';
		if (st.error) h += '<span>문제</span><b class="mpx-red">' + esc(st.error) + '</b>';
		if (st.ok) {
			h += '<span>크기</span><b>' + bytes(st.size) + ' · 사업장 ' + num(st.biz) + '곳 · 귀속월 ' + num(st.attrs) + '개 · 사업장×귀속월 ' + num(st.files) + '개</b>';
			h += '<span>마지막 백업</span><b>' + (st.backup ? esc(st.backup.at) + ' · <code>' + esc(st.backup.path) + '</code>' : '아직 없음') + '</b>';
		}
		h += '</div>';
		h += form('procMoonsterPayrollStore', { op: 'connect' }, '<div class="mpx-field"><label for="mpx-dbp">DB 파일 위치 (이 PC 안의 경로)</label><input id="mpx-dbp" type="text" name="db_path" value="' + esc(st.path || st.default_path || DB_EX) + '" required><span class="mpx-hint">다른 PC에서 받은 DB 파일은 이 PC 폴더에 복사한 뒤 위치를 적고 [연결] · 사이트 폴더 안에는 둘 수 없어요(잠근 보호 폴더 files/moonster_payroll_db만 예외) · 한 번에 한 PC에서만 쓰기</span></div><div class="mpx-actions"><button type="submit" class="mpx-btn is-primary">연결</button><button type="submit" class="mpx-btn" name="op" value="create">이 위치에 빈 DB 새로 만들기</button></div>');
		if (st.ok) {
			h += '<div class="mpx-actions">' + form('procMoonsterPayrollStore', { op: 'backup' }, '<button type="submit" class="mpx-btn">DB 백업 만들기</button>', 'class="mpx-inline-form"') + form('procMoonsterPayrollStore', { op: 'disconnect' }, '<button type="submit" class="mpx-btn is-danger" data-confirm="DB 파일 연결을 끊을까요? 파일은 지우지 않아요. 다시 연결할 때까지 급여 화면이 처음 설정 화면으로 바뀌어요.">연결 끊기</button>', 'class="mpx-inline-form"') + '</div><p class="mpx-hint">' + (st.protected_dir ? '백업은 보호 폴더 바로 아래에 시각을 붙여 만들어요' : '백업은 DB 파일과 같은 폴더의 "백업" 폴더에 시각을 붙여 만들어요') + '</p>';
		}
		h += '</section>';
		if (st.ok && st.old) {
			h += '<section class="mpx-card"><div class="mpx-card-h"><h2>예전 자료 옮기기 (0.17 이전)</h2><span class="mpx-hint">라이믹스 DB에 남아 있는 사업장×귀속월 ' + num(st.old) + '개</span></div><p class="mpx-hint">이 DB 파일로 복사해요 · 같은 사업장·귀속월이 이미 있으면 건너뜀 · 예전 표는 지우지 않아요(옮긴 뒤 확인하고 따로 정리)</p>' + form('procMoonsterPayrollStore', { op: 'import' }, '<div class="mpx-actions"><button type="submit" class="mpx-btn" data-confirm="예전 자료를 이 DB 파일로 옮길까요?">예전 자료 옮기기</button></div>') + '</section>';
		}
		h += '<section class="mpx-card"><div class="mpx-card-h"><h2>이 DB에 들어 있는 것</h2></div><div class="mpx-scroll"><table class="mpx-tbl2"><thead><tr><th>무엇</th><th>어디서 옴</th><th>비고</th></tr></thead><tbody>' +
			[['급여 자료(사람별)', '엑셀 업로드 · 팀스 가져오기', '사업장×귀속월'], ['주민번호', '급여 자료', '지금은 잠금 없이 저장 (나중에 잠금)'], ['분류 관리 (수집 단어·메모 키워드·수당)', '분류 관리 화면', ''], ['팀스 토큰·규칙', '설정 › 팀스 연결', ''], ['저장 기록', '저장할 때마다', '']].map(function (r) { return '<tr><td>' + r[0] + '</td><td>' + r[1] + '</td><td class="mpx-hint">' + r[2] + '</td></tr>'; }).join('') +
			'</tbody></table></div><p class="mpx-hint">라이믹스 DB에는 회원 계정·구글 계정 연결·이 파일 위치만 있어요 · 시트 보관본은 files/moonster_payroll 에 있어요(다음 단계에서 DB로)</p></section>';
		h += '<div class="mpx-flash is-warn"><p>DB 파일에 주민번호가 그대로 들어 있어요. 이 PC는 BitLocker(드라이브 암호화)를 켜 두고, 백업·옮기는 USB도 같은 방법으로 보관해 주세요.</p></div>';
		return h;
	}
	function teamsTab(t) {
		if (!t.ready) return '<div class="mpx-flash is-warn"><p>먼저 설정 › 저장소에서 DB 파일을 연결해 주세요. 팀스 설정은 DB 파일에 저장돼요.</p></div>';
		var inner = '<div class="mpx-field"><label for="mpx-ttok">T-7 토큰</label><input id="mpx-ttok" type="password" name="teams_token" autocomplete="new-password" placeholder="' + (t.token_saved ? '저장됨 (끝 4자리 ' + esc(t.token_tail) + ') · 바꿀 때만 입력' : '담당자에게 받은 토큰') + '">' + (t.token_saved ? '<label class="mpx-check"><input type="checkbox" name="teams_token_remove" value="Y">저장된 토큰 지우기</label>' : '') + '<span class="mpx-hint">여기에만 넣어 주세요 (채팅·메일·GitHub에 붙이지 않기) · DB 파일에 저장돼요</span></div>';
		inner += '<p class="mpx-hint">문제 없는 자료는 바로 저장하고, 저장된 자료와 다른 마감·신고완료 칸만 결과 창에서 확인해요.</p>';
		inner += '<div class="mpx-actions"><button type="submit" class="mpx-btn is-primary">저장</button></div>';
		var h = '<section class="mpx-card"><div class="mpx-card-h"><h2>팀스(택스앤톡) 연결</h2><span class="mpx-hint">급여대장 상세 조회(T-7)만 써요 · 팀스에 이 PC(사무실) 외부 IP가 미리 등록돼 있어야 해요</span></div>' + form('procMoonsterPayrollSaveConfig', { tab: 'teams' }, inner) + '</section>';
		return h;
	}
	function renderSetup() {
		var st = D.store || {};
		var h = '<section class="mpx-card"><div class="mpx-card-h"><h2>급여 자료 DB 파일을 연결해 주세요</h2></div><p>이 모듈에는 급여 정보가 없어요. 자료는 이 PC의 DB 파일 하나에 담겨요.' + (st.path ? ' <b class="mpx-red">지금 설정된 파일을 열 수 없어요: ' + esc(st.error || st.path) + '</b>' : '') + '</p>';
		if (!st.driver) h += '<div class="mpx-flash is-danger"><p>PHP에 SQLite(pdo_sqlite)가 꺼져 있어요. XAMPP 제어판 › Apache [Config] › php.ini 에서 <b>;extension=pdo_sqlite</b> 앞의 ; 를 지우고 Apache를 다시 켜 주세요.</p></div>';
		if (!ADMIN) return h + '<p class="mpx-hint">관리자에게 DB 파일 연결을 부탁해 주세요.</p></section>';
		var pathHint = st.web_host ? '<span class="mpx-hint">웹 서버에서는 사이트 밖에 폴더를 만들 수 없어 웹에서 열 수 없게 잠근 폴더에 둬요</span>' : '';
		h += '<div class="mpx-two">';
		h += '<div class="mpx-box2"><b>새로 만들기 (빈 DB)</b><p class="mpx-hint">처음 쓰는 PC · 사업장·급여 자료가 하나도 없는 상태로 시작</p>' + form('procMoonsterPayrollStore', { op: 'create', from: 'setup' }, '<div class="mpx-field"><label for="mpx-db1">만들 위치</label><input id="mpx-db1" type="text" name="db_path" value="' + esc(st.path || st.default_path || DB_EX) + '" required>' + pathHint + '</div><button type="submit" class="mpx-btn is-primary">빈 DB 만들기</button>') + '</div>';
		h += '<div class="mpx-box2"><b>받은 DB 파일 연결하기</b><p class="mpx-hint">다른 PC에서 쓰던 DB 파일을 USB 등으로 옮겨 온 경우 · 먼저 이 PC 폴더에 복사</p>' + form('procMoonsterPayrollStore', { op: 'connect', from: 'setup' }, '<div class="mpx-field"><label for="mpx-db2">파일 위치</label><input id="mpx-db2" type="text" name="db_path" value="' + esc(st.path || st.default_path || DB_EX) + '" required>' + pathHint + '</div><button type="submit" class="mpx-btn">연결하기</button>') + '</div>';
		h += '</div><p class="mpx-hint">사이트 폴더 안에는 둘 수 없어요(잠근 보호 폴더 files/moonster_payroll_db만 예외) · 0.17 이전에 올린 자료는 연결한 뒤 설정 › 저장소에서 옮길 수 있어요</p></section>';
		app.innerHTML = h;
	}

	/* ── 내 정보 ── */
	function renderAccount() {
		var a = D.account;
		var h = '<nav class="mpx-subnav">' + [['email', '로그인 이메일'], ['password', '비밀번호']].map(function (x) { return '<a class="' + (a.tab === x[0] ? 'is-on' : '') + '" href="' + esc(url({ view: 'account', tab: x[0] })) + '">' + x[1] + '</a>'; }).join('') + '</nav>';
		if (a.tab === 'email') {
			h += '<section class="mpx-card">' + form('procMoonsterPayrollSaveAccount', { tab: 'email' }, '<p class="mpx-hint">지금 이메일: <b>' + esc(a.email || '없음') + '</b>' + (!a.email_login && a.user_id ? ' · 로그인 아이디 <b>' + esc(a.user_id) + '</b>' : '') + '</p><div class="mpx-field"><label for="mpx-em">새 이메일</label><input id="mpx-em" type="email" name="email_address" value="' + esc(a.typed) + '" required autocomplete="email"></div><div class="mpx-field"><label for="mpx-cp">지금 비밀번호</label><input id="mpx-cp" type="password" name="current_password" required autocomplete="current-password"></div><p class="mpx-hint">바꾸면 바로 적용 · 다음 로그인부터 새 이메일로 로그인' + (!a.email_login ? ' (이 사이트는 아이디로 로그인)' : '') + '</p><div class="mpx-actions"><button type="submit" class="mpx-btn is-primary">이메일 바꾸기</button></div>') + '</section>';
		} else {
			h += '<section class="mpx-card">' + form('procMoonsterPayrollSaveAccount', { tab: 'password' }, '<div class="mpx-field"><label for="mpx-cp2">지금 비밀번호</label><input id="mpx-cp2" type="password" name="current_password" required autocomplete="current-password"></div><div class="mpx-field"><label for="mpx-p1">새 비밀번호</label><input id="mpx-p1" type="password" name="password1" required autocomplete="new-password"></div><div class="mpx-field"><label for="mpx-p2">새 비밀번호 한 번 더</label><input id="mpx-p2" type="password" name="password2" required autocomplete="new-password"></div><p class="mpx-hint">' + esc(a.rule) + (a.others_out ? ' · 바꾸면 다른 기기 로그인은 풀림' : '') + '</p><div class="mpx-actions"><button type="submit" class="mpx-btn is-primary">비밀번호 바꾸기</button></div>') + '</section>';
		}
		app.innerHTML = h;
	}

	function submitWith(f, btn) {
		if (f.requestSubmit && btn) { f.requestSubmit(btn); return; }
		if (btn && btn.name) { var hi = document.createElement('input'); hi.type = 'hidden'; hi.name = btn.name; hi.value = btn.value; f.appendChild(hi); }
		f.submit();
	}
	/* ── 공통: 파일 고르면 바로 올리기, 확인 창, 처리 중 표시, 스크롤 위치 ── */
	function bindCommon() {
		app.addEventListener('change', function (e) {
			var t = e.target;
			if (t.matches('input[type=file][data-autosubmit]') && t.files.length) {
				var f = t.closest('form');
				var lab = t.closest('.mpx-filebtn');
				var go = function () { if (lab) lab.classList.add('is-busy'); keepScroll(); f.submit(); };
				var bz = (f.querySelector('input[name=target_bizno]') || {}).value || '', am = ((f.querySelector('input[name=attr_ym]') || {}).value || '').replace('-', '');
				// 이미 저장된 사업장·귀속월이면 한 번 더 묻기 (개선안 6)
				checkExisting(bz && am ? [{ bizno: bz, attr: am }] : [], function (found) {
					if (!found.length) { go(); return; }
					S.modal = { kind: 'save-check', found: found, tabs: [], blocked: [], title: '이미 저장한 자료를 바꿔요', note: '파일: ' + t.files[0].name + ' · 바꾼 뒤에는 되돌릴 수 없어요.', ok: '바꾸고 저장', go: function (choices) { if (choices.skip_teams.length) { t.value = ''; return; } saveChoiceFields(f, choices); go(); }, cancel: function () { t.value = ''; } };
					renderModal();
				});
			}
			if (t.matches('input[data-files]')) {
				if (!t._mpxOk && needConvert(t.files)) { takeFiles(t, t.files); return; }
				t._mpxOk = false;
				var l = t.closest('label').querySelector('[data-files-label]');
				if (l) l.textContent = t.files.length ? t.files.length + '개 고름: ' + Array.prototype.slice.call(t.files, 0, 3).map(function (x) { return x.name; }).join(', ') + (t.files.length > 3 ? ' …' : '') : '';
			}
		});
		// 다른 엑셀 형식(.xls·.xlsm·.xlsb·.csv·.ods)은 올리기 전에 브라우저에서 .xlsx 로 바꿈 (SheetJS, 처음 한 번 불러옴)
		var CONV = /\.(xls|xlsm|xlsb|csv|ods)$/i;
		function needConvert(list) {
			return Array.prototype.some.call(list || [], function (f) { return !/\.xlsx$/i.test(f.name); });
		}
		var sheetjs = null;
		function loadSheetJS() {
			if (window.XLSX) return Promise.resolve(window.XLSX);
			if (sheetjs) return sheetjs;
			// 모듈 안에 넣어 둔 변환 도구(js/xlsx.full.min.js)를 먼저, 안 되면 cdnjs
			var srcs = [app.getAttribute('data-xlsx'), 'https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js'].filter(Boolean);
			sheetjs = new Promise(function (ok, no) {
				(function next(i) {
					if (i >= srcs.length) { sheetjs = null; no(); return; }
					var sc = document.createElement('script');
					sc.src = srcs[i];
					sc.onload = function () { window.XLSX ? ok(window.XLSX) : next(i + 1); };
					sc.onerror = function () { next(i + 1); };
					document.head.appendChild(sc);
				})(0);
			});
			return sheetjs;
		}
		function toXlsx(X, f) {
			return f.arrayBuffer().then(function (buf) {
				var wb = X.read(buf, { type: 'array', cellDates: false, raw: /\.csv$/i.test(f.name) });
				var out = X.write(wb, { bookType: 'xlsx', type: 'array', bookSST: true, compression: true });
				return new File([out], f.name.replace(CONV, '') + '.xlsx', { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
			});
		}
		function takeFiles(inp, list) {
			var all = Array.prototype.slice.call(list || []);
			var keep = all.filter(function (f) { return /\.xlsx$/i.test(f.name); });
			var conv = all.filter(function (f) { return CONV.test(f.name); });
			var skip = all.length - keep.length - conv.length;
			var form = inp.form;
			var btn = form && form.querySelector('button[type=submit]');
			var l = inp.closest('label').querySelector('[data-files-label]');
			function done(made, failed) {
				var dt = new DataTransfer();
				keep.concat(made).forEach(function (f) { dt.items.add(f); });
				inp.files = dt.files;
				inp._mpxOk = true;
				inp.dispatchEvent(new Event('change', { bubbles: true }));
				if (btn) btn.disabled = false;
				var notes = [];
				if (made.length) notes.push(made.length + '개는 .xlsx 로 바꿔서 올림');
				if (failed) notes.push(failed + '개는 바꾸지 못해 뺐어요 (엑셀에서 .xlsx 로 저장해 주세요)');
				if (skip) notes.push('엑셀이 아닌 파일 ' + skip + '개는 뺐어요');
				if (l && notes.length) l.textContent += (dt.files.length ? ' · ' : '') + notes.join(' · ');
			}
			if (!conv.length) { done([], 0); return; }
			if (btn) btn.disabled = true;
			if (l) l.textContent = conv.length + '개 파일을 .xlsx 로 바꾸는 중…';
			loadSheetJS().then(function (X) {
				var made = [], failed = 0;
				return conv.reduce(function (p, f) {
					return p.then(function () { return toXlsx(X, f).then(function (nf) { made.push(nf); }, function () { failed++; }); });
				}, Promise.resolve()).then(function () { done(made, failed); });
			}, function () { done([], conv.length); });
		}
		// 급여 엑셀 끌어다 놓기: 놓은 파일을 숨은 파일 칸에 넣음 (그냥 두면 브라우저가 파일을 열어 버림)
		['dragenter', 'dragover'].forEach(function (ev) {
			app.addEventListener(ev, function (e) {
				var d = e.target.closest && e.target.closest('label.mpx-drop');
				if (!d) return;
				e.preventDefault();
				d.classList.add('is-over');
			});
		});
		app.addEventListener('dragleave', function (e) {
			var d = e.target.closest && e.target.closest('label.mpx-drop');
			if (d && !d.contains(e.relatedTarget)) d.classList.remove('is-over');
		});
		app.addEventListener('drop', function (e) {
			var d = e.target.closest && e.target.closest('label.mpx-drop');
			if (!d) return;
			e.preventDefault();
			d.classList.remove('is-over');
			var inp = d.querySelector('input[type=file]');
			var files = e.dataTransfer && e.dataTransfer.files;
			if (!inp || !files || !files.length) return;
			takeFiles(inp, files);
		});
		// 칸 밖에 잘못 놓아도 브라우저가 파일을 열지 않게
		['dragover', 'drop'].forEach(function (ev) {
			window.addEventListener(ev, function (e) {
				if (e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') >= 0 && !(e.target.closest && e.target.closest('label.mpx-drop'))) e.preventDefault();
			});
		});
		app.addEventListener('click', function (e) {
			var b = e.target.closest('[data-confirm]');
			if (b && !window.confirm(b.getAttribute('data-confirm'))) e.preventDefault();
		});
		app.addEventListener('submit', function (e) {
			keepScroll();
			if (e.target.hasAttribute('data-busy')) {
				var btn = e.submitter || e.target.querySelector('button[type=submit]');
				setTimeout(function () { if (btn) { btn.disabled = true; btn.textContent = '처리 중…'; } }, 0);
			}
		});
		var p = document.querySelector('[data-mpx-autosubmit]');
		if (p) p.addEventListener('change', function () { if (p.value) p.form.submit(); });
		try {
			var y = sessionStorage.getItem('mpx-scroll:' + SCREEN);
			if (y !== null && !location.hash) { sessionStorage.removeItem('mpx-scroll:' + SCREEN); window.scrollTo(0, +y); }
		} catch (e) { }
	}
	function keepScroll() { try { sessionStorage.setItem('mpx-scroll:' + SCREEN, String(window.scrollY)); } catch (e) { } }

	/* ── 3. 저장 자료 (0.18.0) ── */
	var V = null;
	function ymOf(dash) { return String(dash || '').replace('-', ''); }
	function ymShift(ym, d) { var y = +ym.slice(0, 4), m = +ym.slice(4) - 1 + d; y += Math.floor(m / 12); m = ((m % 12) + 12) % 12 + 1; return y + (m < 10 ? '0' : '') + m; }
	function vInit() {
		var sv = D.saved || {};
		var tps = Object.keys(sv.types || {});
		var all = function (list) { var o = {}; list.forEach(function (k) { o[k] = true; }); return o; };
		V = { sub: 'one', types: sv.types || {}, blocked: sv.blocked || [], m: sv.from, mRows: sv.rows || [], from: sv.from, to: sv.to, oRows: sv.rows || [], busy: false,
			o: { t: all(tps), s: all((D.statuses || []).concat(['기타'])), b: all(['월별', '반기', '해지', '기타']) },
			f: { s: all((D.statuses || []).concat(['기타'])), b: all(['월별', '반기', '해지', '기타']) }, q: '', sel: {}, base: sv.from };
		try { var k = sessionStorage.getItem('mpx-saved-sub'); if (k === 'biz') V.sub = 'biz'; } catch (e) { }
	}
	function vSt(r) { return r.status || '기타'; }
	function vOb(r) { return r.ob || '기타'; }
	function vTypeName(t) { return V.types[t] || '자료 없음'; }
	function vPills(group, key, list, labels) {
		return '<span class="mpx-tgs">' + list.map(function (k) {
			var on = !!(group === 'inc' ? V.inc : V[group][key])[k];
			return '<button type="button" class="mpx-tg' + (on ? ' is-on' : '') + '" aria-pressed="' + on + '" data-vact="tg" data-g="' + group + '" data-k="' + key + '" data-v="' + esc(k) + '">' + esc(labels ? labels[k] || k : k) + '</button>';
		}).join('') + '</span>';
	}
	function vRangeLabel() {
		var f = V.from, t = V.to;
		if (f === t) return mon(f);
		if (f.slice(0, 4) === t.slice(0, 4)) return parseInt(f.slice(4), 10) + '~' + mon(t);
		return f.slice(2, 4) + '년' + mon(f) + '~' + t.slice(2, 4) + '년' + mon(t);
	}
	function vOneRows() {
		return V.oRows.filter(function (r) { return V.o.t[r.type] && V.o.s[vSt(r)] && V.o.b[vOb(r)]; });
	}
	function vOne() {
		var rows = vOneRows(), biz = {}, amt = 0, tax = 0, tseen = {};
		rows.forEach(function (r) { biz[r.bizno] = 1; amt += r.amt; tax += r.tax; tseen[r.type] = 1; });
		var y = V.from.slice(0, 4);
		var q = function (k, f, t, label) { var on = V.from === f && V.to === t; return '<button type="button" class="mpx-tg' + (on ? ' is-on' : '') + '" data-vact="qr" data-f="' + f + '" data-t="' + t + '">' + label + '</button>'; };
		var tlist = Object.keys(V.types);
		var offs = [];
		if (tlist.some(function (k) { return !V.o.t[k]; })) offs.push('소득 일부');
		if (Object.keys(V.o.s).some(function (k) { return !V.o.s[k]; })) offs.push('수집 일부');
		if (Object.keys(V.o.b).some(function (k) { return !V.o.b[k]; })) offs.push('상태 일부');
		var h = '<section class="mpx-card"><h2>한 파일로 받기</h2><p class="mpx-hint">신고월(지급월) 범위의 저장 자료를 사업장 × 귀속월 × 소득 한 줄씩 엑셀 표 하나로 받아요 · 시트 수집 칸에 글자가 있는 귀속월만 셈</p>';
		h += '<div class="mpx-svf"><div class="mpx-svl"><span>신고월</span><span class="mpx-svr"><input type="month" data-vact="from" value="' + esc(ymDash(V.from)) + '" aria-label="시작 신고월"> ~ <input type="month" data-vact="to" value="' + esc(ymDash(V.to)) + '" aria-label="끝 신고월">'
			+ '<span class="mpx-tgs">' + q('cur', V.base, V.base, '작업 중인 달') + q('h1', y + '01', y + '06', '상반기') + q('h2', y + '07', y + '12', '하반기') + q('all', y + '01', y + '12', '1년 전체') + '</span></span></div>';
		h += '<details class="mpx-svmore"' + (V.moreOpen ? ' open' : '') + '><summary>상세 선택 <span class="mpx-hint">' + (offs.length ? esc(offs.join(' · ')) + ' 뺌' : '모두 포함') + '</span></summary>'
			+ '<div class="mpx-svl"><span>소득</span>' + vPills('o', 't', tlist, V.types) + '</div>'
			+ '<div class="mpx-svl"><span>시트 수집</span>' + vPills('o', 's', Object.keys(V.o.s)) + '</div>'
			+ '<div class="mpx-svl"><span>사업장 상태</span>' + vPills('o', 'b', Object.keys(V.o.b)) + '</div></details></div>';
		var tn = tlist.filter(function (k) { return tseen[k]; }).map(function (k) { return V.types[k].slice(0, 2); }).join('·');
		h += '<div class="mpx-svbar"><span class="mpx-chip">' + (V.busy ? '불러오는 중…' : Object.keys(biz).length + '곳 · ' + rows.length + '줄 · 지급액 ' + num(amt) + ' · 소득세 ' + num(tax)) + '</span>'
			+ '<button type="button" class="mpx-btn is-primary" data-vact="one-go"' + (rows.length && !V.busy ? '' : ' disabled') + '>받기</button>'
			+ (rows.length ? '<span class="mpx-hint">' + esc(vRangeLabel() + ' 급여자료_' + Object.keys(biz).length + '곳_' + tn + '.xlsx') + '</span>' : '') + '</div>';
		h += '<div class="mpx-scroll"><table class="mpx-tbl2"><thead><tr><th>지급월</th><th>소득</th><th>사업자번호</th><th>사업장</th><th>귀속월</th><th class="mpx-num">인원</th><th class="mpx-num">지급액</th><th class="mpx-num">소득세</th></tr></thead><tbody>';
		rows.slice(0, 60).forEach(function (r) {
			h += '<tr><td>' + esc(mon(r.pay)) + '</td><td>' + esc(vTypeName(r.type)) + '</td><td>' + esc(r.bizno) + '</td><td>' + esc(r.company) + '</td><td>' + esc(ymDash(r.attr)) + '</td><td class="mpx-num">' + num(r.n) + '</td><td class="mpx-num">' + num(r.amt) + '</td><td class="mpx-num">' + num(r.tax) + '</td></tr>';
		});
		if (!rows.length) h += '<tr><td colspan="8" class="mpx-hint">' + (V.busy ? '불러오는 중…' : '고른 조건에 맞는 저장 자료가 없어요') + '</td></tr>';
		h += '</tbody></table></div>' + (rows.length > 60 ? '<p class="mpx-hint">미리 보기는 앞 60줄만 · 받은 파일에는 ' + rows.length + '줄 모두 들어감</p>' : '') + '</section>';
		return h;
	}
	function vGroups() {
		var q = V.q.trim().toLowerCase().replace(/-/g, ''), map = {}, out = [];
		V.mRows.forEach(function (r) {
			if (!V.f.s[vSt(r)] || !V.f.b[vOb(r)]) return;
			if (q && r.company.toLowerCase().indexOf(q) < 0 && r.bizno.indexOf(q) < 0) return;
			var k = r.bizno + ':' + r.attr;
			if (!map[k]) { map[k] = { key: k, bizno: r.bizno, company: r.company, ob: r.ob, attr: r.attr, word: r.word, status: r.status, pay: r.pay, types: [], n: 0, amt: 0, src: r.src }; out.push(map[k]); }
			if (r.type) map[k].types.push(r.type);
			map[k].n += r.n; map[k].amt += r.amt;
		});
		return out;
	}
	function vBiz() {
		var g = vGroups(), nsel = g.filter(function (x) { return V.sel[x.key]; }).length;
		var h = '<section class="mpx-card"><div class="mpx-card-h"><h2>사업장별</h2><div class="mpx-svbar"><span class="mpx-hint">' + (nsel ? nsel + '개 고름' : '고른 것 없음 · 걸러진 ' + g.length + '개 대상') + '</span>'
			+ '<button type="button" class="mpx-btn is-primary" data-vact="inc"' + (g.length ? '' : ' disabled') + '>소득별로 받기</button>'
			+ '<span class="mpx-gwrap"><button type="button" class="mpx-btn is-danger" data-vact="delmenu" aria-expanded="' + !!V.delOpen + '">지우기 ▾</button>' + (V.delOpen ? '<span class="mpx-menu-pop mpx-svdel"><button type="button" data-vact="del" data-why="sel"' + (nsel ? '' : ' disabled') + '>고른 것 지우기</button><button type="button" data-vact="del" data-why="month">이 달 전체 지우기</button><button type="button" data-vact="del" data-why="end">해지 사업장 지우기</button></span>' : '') + '</span></div></div>';
		h += '<div class="mpx-svf"><div class="mpx-svl"><span>신고월</span><span class="mpx-svr"><button type="button" class="mpx-btn is-small" data-vact="m" data-d="-1" aria-label="이전 달">‹</button><b>' + esc(V.m.slice(0, 4) + '년 ' + mon(V.m)) + '</b><button type="button" class="mpx-btn is-small" data-vact="m" data-d="1" aria-label="다음 달">›</button>' + (V.busy ? '<span class="mpx-hint">불러오는 중…</span>' : '') + '</span></div>'
			+ '<div class="mpx-svl"><span>시트 수집</span>' + vPills('f', 's', Object.keys(V.f.s)) + '</div>'
			+ '<div class="mpx-svl"><span>사업장 상태</span>' + vPills('f', 'b', Object.keys(V.f.b)) + '</div>'
			+ '<div class="mpx-svl"><span>찾기</span><input type="search" class="mpx-search" data-vact="q" value="' + esc(V.q) + '" placeholder="사업장 이름·사업자번호"></div></div>';
		h += '<div class="mpx-scroll"><table class="mpx-tbl2"><thead><tr><th><input type="checkbox" data-vact="all" aria-label="전체 고르기"' + (g.length && nsel === g.length ? ' checked' : '') + '></th><th>사업장</th><th>귀속월</th><th>소득</th><th>시트 수집</th><th class="mpx-num">인원</th><th class="mpx-num">총 지급액</th><th></th></tr></thead><tbody>';
		g.forEach(function (x) {
			h += '<tr><td><input type="checkbox" data-vact="sel" data-k="' + esc(x.key) + '"' + (V.sel[x.key] ? ' checked' : '') + ' aria-label="' + esc(x.company + ' ' + mon(x.attr)) + ' 고르기"></td>'
				+ '<td><b>' + esc(x.company) + '</b> ' + obBadge(x.ob) + '<br><span class="mpx-hint">' + esc(x.bizno) + '</span></td><td>' + esc(mon(x.attr)) + ' 귀속</td>'
				+ '<td>' + (x.types.length ? x.types.map(function (t) { return '<span class="mpx-pill is-gray">' + esc(vTypeName(t).slice(0, 2)) + '</span>'; }).join('') : '<span class="mpx-hint">없음</span>') + ' <span class="mpx-src ' + (x.src === 'teams' ? 'is-t">팀스' : 'is-x">엑셀') + '</span></td>'
				+ '<td>' + (x.word ? badge(x.status, x.word) : '<span class="mpx-hint">시트에 없음</span>') + '</td><td class="mpx-num">' + num(x.n) + '</td><td class="mpx-num">' + num(x.amt) + '</td>'
				+ '<td><a class="mpx-btn is-small" href="' + esc(url({ biz: x.bizno, pay: ymDash(x.pay) })) + '" target="_blank" rel="noopener">상세 ↗</a></td></tr>';
		});
		if (!g.length) h += '<tr><td colspan="8" class="mpx-hint">' + (V.busy ? '불러오는 중…' : '이 신고월에 저장된 자료가 없어요') + '</td></tr>';
		h += '</tbody></table></div></section>';
		return h;
	}
	function vModal(inner) {
		vClose();
		var el = document.createElement('div');
		el.className = 'mpx-modal';
		el.setAttribute('data-vact', 'bg');
		el.innerHTML = '<div class="mpx-dialog is-sync" role="dialog" aria-modal="true" tabindex="-1">' + inner + '</div>';
		document.getElementById('moonster-payroll').appendChild(el);
		V.modal = el;
		el.querySelector('.mpx-dialog').focus();
		return el;
	}
	function vClose() { if (V && V.modal) { V.modal.parentNode.removeChild(V.modal); V.modal = null; return true; } return false; }
	function vTargets() {
		var g = vGroups(), s = g.filter(function (x) { return V.sel[x.key]; });
		return s.length ? s : g;
	}
	function vIncFiles() {
		// 근로는 귀속월마다 한 파일, 나머지 소득은 사업장마다 합산
		var files = [], map = {};
		vTargets().forEach(function (x) {
			x.types.forEach(function (t) {
				if (!V.inc[t]) return;
				var k = t === 'wage' ? x.bizno + ':' + t + ':' + x.attr : x.bizno + ':' + t;
				if (!map[k]) { map[k] = { bizno: x.bizno, company: x.company, type: t, pay: x.pay, attrs: [] }; files.push(map[k]); }
				if (map[k].attrs.indexOf(x.attr) < 0) map[k].attrs.push(x.attr);
			});
		});
		files.forEach(function (f) { f.attrs.sort(); });
		return files;
	}
	function vIncName(f) { return f.bizno + '_' + f.company + '_' + mon(f.pay) + '신고_' + (f.attrs.length > 1 ? '합산' : (f.attrs[0] === f.pay ? '당월' : '익월')) + '_' + V.types[f.type] + '.xlsx'; }
	function vIncShow() {
		var files = vIncFiles(), tl = Object.keys(V.types);
		var h = '<div class="mpx-dialog-h"><b>소득별로 받기 · ' + esc(mon(V.m)) + ' 신고</b></div>';
		h += '<div class="mpx-svl"><span>소득</span>' + vPills('inc', 'inc', tl, V.types) + '</div>';
		h += '<p class="mpx-hint">근로는 귀속월마다 한 파일, 사업·일용은 귀속월 합산 한 파일' + (V.blocked.length ? ' · ' + V.blocked.map(function (t) { return V.types[t]; }).join('·') + '는 양식 준비 전이라 빠짐' : '') + '</p>';
		h += '<div class="mpx-scroll"><table class="mpx-tbl2"><thead><tr><th>파일 이름</th><th>소득</th><th>귀속월</th></tr></thead><tbody>';
		files.forEach(function (f, i) {
			var r = (V.incRes || {})[i];
			h += '<tr><td>' + esc(vIncName(f)) + (r ? '<br>' + r : '') + '</td><td>' + esc(V.types[f.type]) + '</td><td>' + f.attrs.map(mon).join('·') + '</td></tr>';
		});
		if (!files.length) h += '<tr><td colspan="3" class="mpx-hint">받을 파일이 없어요</td></tr>';
		h += '</tbody></table></div><div class="mpx-svbar"><button type="button" class="mpx-btn is-primary" data-vact="inc-go"' + (files.length && !V.incBusy ? '' : ' disabled') + '>' + (V.incBusy ? '만드는 중…' : files.length + '개 받기') + '</button><button type="button" class="mpx-btn" data-vact="close">닫기</button></div>';
		if (V.modal) V.modal.querySelector('.mpx-dialog').innerHTML = h; else vModal(h);
	}
	function vDownload(u) {
		var f = document.createElement('iframe');
		f.style.display = 'none';
		f.src = u;
		document.body.appendChild(f);
		setTimeout(function () { if (f.parentNode) f.parentNode.removeChild(f); }, 60000);
	}
	function vIncGo() {
		var files = vIncFiles(), i = 0;
		V.incBusy = true; V.incRes = {};
		vIncShow();
		var next = function () {
			if (i >= files.length) { V.incBusy = false; vIncShow(); return; }
			var f = files[i], idx = i++;
			if (V.blocked.indexOf(f.type) >= 0) { V.incRes[idx] = '<span class="mpx-hint">양식 준비 전이라 건너뜀</span>'; next(); return; }
			call('procMoonsterPayrollExport', { pay: ymDash(f.pay), bizno: f.bizno, type: f.type, attrs: f.attrs.join(',') }, function (d) {
				if (d.ok) { vDownload(d.url); V.incRes[idx] = '<span class="mpx-okt">받음</span>'; }
				else { V.incRes[idx] = '<span class="mpx-red">DB와 다름</span> <a href="' + esc(d.url + (d.url.indexOf('?') >= 0 ? '&' : '?') + 'force=Y') + '">그래도 받기</a> <span class="mpx-hint">상세 화면에서 다른 곳을 볼 수 있음</span>'; }
				vIncShow(); setTimeout(next, 400);
			}, function (d) { V.incRes[idx] = '<span class="mpx-red">' + esc(d.message || '못 만듦') + '</span>'; vIncShow(); next(); });
		};
		next();
	}
	function vDelAsk(why) {
		var g = why === 'sel' ? vGroups().filter(function (x) { return V.sel[x.key]; }) : V.mRows.filter(function (r) { return why === 'month' || r.ob === '해지'; });
		var items = {}, biz = {};
		g.forEach(function (x) { items[x.bizno + ':' + x.attr] = 1; biz[x.bizno] = 1; });
		var n = Object.keys(items).length;
		V.delOpen = false; vRender();
		var what = { sel: '고른 것', month: mon(V.m) + ' 신고 전체', end: mon(V.m) + ' 신고 해지 사업장' }[why];
		var h = '<div class="mpx-dialog-h"><span class="mpx-badge" style="background:#fbe4e4;color:#9b1c1c">지우기</span><b>' + esc(what) + '</b></div>';
		h += n ? '<p>' + Object.keys(biz).length + '곳 · 사업장×귀속월 ' + n + '개의 저장 자료(사람별 줄 포함)를 DB 파일에서 지워요. 되돌릴 수 없어요. 필요하면 먼저 설정 › 저장소에서 백업을 만들어 주세요.</p>' : '<p>지울 자료가 없어요.</p>';
		h += '<div class="mpx-svbar">' + (n ? '<button type="button" class="mpx-btn is-danger" data-vact="del-go" data-why="' + why + '">' + n + '개 지우기</button>' : '') + '<button type="button" class="mpx-btn" data-vact="close">취소</button></div>';
		V.delItems = Object.keys(items);
		vModal(h);
	}
	function vLoad(which, from, to) {
		V.busy = true; vRender();
		call('procMoonsterPayrollSavedData', { from: ymDash(from), to: ymDash(to) }, function (d) {
			V.busy = false;
			if (which === 'm') { if (V.m !== d.from) return; V.mRows = d.rows || []; V.sel = {}; }
			else { if (V.from !== d.from || V.to !== d.to) return; V.oRows = d.rows || []; }
			if (V.from === V.m && V.to === V.m) V.oRows = which === 'm' ? V.mRows : V.oRows;
			vRender();
		}, function (d) { V.busy = false; vRender(); alertBox(d.message || '저장 자료를 불러오지 못했어요'); });
	}
	function alertBox(msg) { vModal('<p>' + esc(msg) + '</p><div class="mpx-svbar"><button type="button" class="mpx-btn" data-vact="close">닫기</button></div>'); }
	function vRender() {
		var h = '<div class="mpx-useg"><div class="mpx-seg" role="tablist" aria-label="받는 방법">'
			+ '<button type="button" role="tab" data-vact="sub" data-v="one" aria-selected="' + (V.sub === 'one') + '" class="' + (V.sub === 'one' ? 'is-on' : '') + '">한 파일로 받기</button>'
			+ '<button type="button" role="tab" data-vact="sub" data-v="biz" aria-selected="' + (V.sub === 'biz') + '" class="' + (V.sub === 'biz' ? 'is-on' : '') + '">사업장별</button></div></div>';
		h += V.sub === 'one' ? vOne() : vBiz();
		var ae = document.activeElement, fq = ae && ae.tagName === 'INPUT' && ae.getAttribute('data-vact') === 'q';
		app.innerHTML = h;
		if (fq) { var qi = app.querySelector('[data-vact="q"]'); if (qi) { qi.focus(); qi.setSelectionRange(qi.value.length, qi.value.length); } }
	}
	function renderSaved() { vInit(); vRender(); }
	function bindSaved() {
		var root = document.getElementById('moonster-payroll');
		root.addEventListener('click', function (e) {
			var b = e.target.closest('[data-vact]');
			if (!b || !V) return;
			var a = b.getAttribute('data-vact');
			if (a === 'bg' && e.target === b) { vClose(); return; }
			if (a === 'close') { vClose(); return; }
			if (a === 'sub') { V.sub = b.getAttribute('data-v'); try { sessionStorage.setItem('mpx-saved-sub', V.sub); } catch (x) { } vRender(); return; }
			if (a === 'tg') {
				var g = b.getAttribute('data-g'), k = b.getAttribute('data-k'), v = b.getAttribute('data-v');
				var box = g === 'inc' ? V.inc : V[g][k];
				box[v] = !box[v];
				if (g === 'inc') { V.incRes = null; vIncShow(); return; }
				if (g === 'o') V.moreOpen = true;
				vRender(); return;
			}
			if (a === 'qr') { V.from = b.getAttribute('data-f'); V.to = b.getAttribute('data-t'); vLoad('o', V.from, V.to); return; }
			if (a === 'm') { V.m = ymShift(V.m, +b.getAttribute('data-d')); V.mRows = []; vLoad('m', V.m, V.m); return; }
			if (a === 'all') { var gs = vGroups(), on = b.checked; gs.forEach(function (x) { if (on) V.sel[x.key] = true; else delete V.sel[x.key]; }); vRender(); return; }
			if (a === 'sel') { var sk = b.getAttribute('data-k'); if (b.checked) V.sel[sk] = true; else delete V.sel[sk]; vRender(); return; }
			if (a === 'delmenu') { V.delOpen = !V.delOpen; vRender(); return; }
			if (a === 'del') { vDelAsk(b.getAttribute('data-why')); return; }
			if (a === 'del-go') {
				b.disabled = true; b.textContent = '지우는 중…';
				call('procMoonsterPayrollSavedDelete', { items: V.delItems.join(','), why: b.getAttribute('data-why') }, function (d) {
					vClose(); V.sel = {}; vLoad('m', V.m, V.m);
				}, function (d) { vClose(); alertBox(d.message || '지우지 못했어요'); });
				return;
			}
			if (a === 'inc') { V.inc = {}; Object.keys(V.types).forEach(function (t) { V.inc[t] = V.blocked.indexOf(t) < 0; }); V.incRes = null; vIncShow(); return; }
			if (a === 'inc-go') { vIncGo(); return; }
			if (a === 'one-go') {
				b.disabled = true; b.textContent = '만드는 중…';
				var on = function (o) { return Object.keys(o).filter(function (k) { return o[k]; }).join(','); };
				call('procMoonsterPayrollSavedExport', { from: ymDash(V.from), to: ymDash(V.to), types: on(V.o.t) || '-', statuses: on(V.o.s) || '-', obs: on(V.o.b) || '-' }, function (d) {
					vDownload(d.url); vRender();
				}, function (d) { vRender(); alertBox(d.message || '파일을 만들지 못했어요'); });
				return;
			}
		});
		root.addEventListener('change', function (e) {
			var a = e.target.getAttribute && e.target.getAttribute('data-vact');
			if (a !== 'from' && a !== 'to') return;
			var v = ymOf(e.target.value);
			if (!/^\d{6}$/.test(v)) return;
			V[a] = v;
			if (V.to < V.from) { var t = V.from; V.from = V.to; V.to = t; }
			if (+ymShift(V.from, 23) < +V.to) V.to = ymShift(V.from, 23);
			vLoad('o', V.from, V.to);
		});
		root.addEventListener('input', function (e) {
			if (e.target.getAttribute && e.target.getAttribute('data-vact') === 'q') { V.q = e.target.value; vRender(); }
		});
		root.addEventListener('toggle', function (e) { if (e.target.classList && e.target.classList.contains('mpx-svmore')) V.moreOpen = e.target.open; }, true);
		escHooks.push(function () { if (vClose()) return true; if (V && V.delOpen) { V.delOpen = false; vRender(); return true; } return false; });
	}

	function start() {
		app = document.getElementById('mpx-app');
		if (!app) return;
		try { D = JSON.parse(document.getElementById('mpx-data').textContent || '{}'); } catch (e) { app.innerHTML = '<p class="mpx-flash is-danger">화면 자료를 읽지 못했습니다.</p>'; return; }
		SCREEN = app.getAttribute('data-screen');
		MID = app.getAttribute('data-mid');
		PAY = app.getAttribute('data-pay');
		ADMIN = app.getAttribute('data-admin') === 'Y';
		BASE = app.getAttribute('data-base');
		GOOGLE = app.getAttribute('data-google') || url({ view: 'google' });
		C = D.colors || {};
		var ver = document.getElementById('mpx-ver');
		if (ver) {
			var sv = ver.getAttribute('data-v') || '';
			if (sv && sv !== APP_VER) {
				ver.className += ' is-warn';
				ver.textContent = sv + ' · 화면 ' + APP_VER;
				var vw = document.createElement('p');
				vw.className = 'mpx-flash is-danger';
				vw.textContent = '버전이 서로 달라요: 모듈 ' + sv + ' · 화면 파일(app.js) ' + APP_VER + ' · app.js 를 다시 올리고 files/cache 를 비운 뒤 Ctrl+F5 를 눌러 주세요';
				app.parentNode.insertBefore(vw, app);
			} else {
				ver.textContent = APP_VER;
			}
		}
		var R = { setup: [renderSetup, null], saved: [renderSaved, bindSaved], list: [renderList, bindList], upload: [renderUpload, bindUpload], detail: [renderDetail, bindDetail], dict: [function () { renderDict(); }, null], google: [renderGoogle, null], config: [renderConfig, null], account: [renderAccount, null] };
		var r = R[SCREEN] || R.list;
		if (SCREEN === 'dict') { bindDict(); }
		r[0]();
		if (r[1]) r[1]();
		bindCommon();
		bindEsc();
		bindSync();
		if (location.hash) { var el = document.getElementById(location.hash.slice(1)); if (el) el.scrollIntoView(); }
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
