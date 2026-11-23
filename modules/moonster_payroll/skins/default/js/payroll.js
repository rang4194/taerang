/* moonster_payroll: 고른 파일 이름 보이기 · 끌어다 놓기 표시 · 보내는 중 버튼 막기 · 지우기 확인 */
(function () {
	'use strict';
	function ready(fn) { document.readyState !== 'loading' ? fn() : document.addEventListener('DOMContentLoaded', fn); }
	ready(function () {
		var root = document.getElementById('moonster-payroll');
		if (!root) return;

		root.querySelectorAll('[data-mp-files]').forEach(function (input) {
			var drop = input.closest('.mp-drop');
			var label = drop ? drop.querySelector('[data-mp-files-label]') : null;
			var first = label ? label.textContent : '';
			input.addEventListener('change', function () {
				if (!label) return;
				var n = input.files ? input.files.length : 0;
				if (!n) { label.textContent = first; return; }
				var names = Array.prototype.slice.call(input.files, 0, 3).map(function (f) { return f.name; }).join(', ');
				label.textContent = n + '개 · ' + names + (n > 3 ? ' 외' : '');
			});
			if (drop) {
				['dragenter', 'dragover'].forEach(function (t) { drop.addEventListener(t, function () { drop.classList.add('is-drag'); }); });
				['dragleave', 'drop'].forEach(function (t) { drop.addEventListener(t, function () { drop.classList.remove('is-drag'); }); });
			}
		});

		root.querySelectorAll('form[data-mp-busy]').forEach(function (form) {
			form.addEventListener('submit', function (e) {
				var btn = e.submitter;
				if (btn && btn.name) {
					var h = document.createElement('input');
					h.type = 'hidden'; h.name = btn.name; h.value = btn.value;
					form.appendChild(h);
				}
				setTimeout(function () {
					form.querySelectorAll('button[type=submit]').forEach(function (b) { b.disabled = true; });
					if (btn) btn.textContent = '처리 중…';
				}, 0);
			});
		});

		// 줄에서 파일 고르면 바로 올리기, 신고월 바꾸면 바로 보기
		root.querySelectorAll('[data-mp-autosubmit]').forEach(function (input) {
			// 신고월: 키보드로 고치면 칸마다 change 가 나서 요청이 연달아 나가고(시트 읽기가 겹쳐) 끝없이 도는 것처럼 보였음
			// → 다 고친 뒤(0.8초 멈춤·Enter·칸 벗어남) 한 번만, 값이 올바르고 바뀌었을 때만 이동
			if (input.type === 'month') {
				var first = input.value, timer = null, sent = false;
				var go = function () {
					clearTimeout(timer);
					if (sent || !/^20\d{2}-(0[1-9]|1[0-2])$/.test(input.value) || input.value === first) return;
					sent = true;
					input.form.classList.add('is-busy');
					if (input.form.requestSubmit) input.form.requestSubmit(); else input.form.submit();
				};
				input.addEventListener('change', function () { clearTimeout(timer); timer = setTimeout(go, 800); });
				input.addEventListener('blur', go);
				input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); go(); } });
				return;
			}
			input.addEventListener('change', function () {
				if (input.type === 'file' && !(input.files && input.files.length)) return;
				var form = input.form;
				var label = input.closest('label');
				if (label && input.type === 'file') label.firstChild.textContent = '올리는 중…';
				if (form.requestSubmit) form.requestSubmit(); else form.submit();
			});
		});

		// 찾기 + 거르기
		var items = Array.prototype.slice.call(root.querySelectorAll('.mp-t'));
		var search = root.querySelector('[data-mp-search]');
		var noresult = root.querySelector('[data-mp-noresult]');
		var filter = 'all';
		function apply() {
			var q = search ? search.value.trim().toLowerCase().replace(/-/g, '') : '';
			var shown = 0;
			items.forEach(function (li) {
				var okF = filter === 'all' || filter.split(' ').indexOf(li.getAttribute('data-status')) >= 0;
				var hay = (li.getAttribute('data-search') || '').toLowerCase().replace(/-/g, '');
				var okQ = !q || hay.indexOf(q) >= 0;
				li.hidden = !(okF && okQ);
				shown += li.hidden ? 0 : 1;
			});
			if (noresult) noresult.hidden = shown > 0 || !items.length;
		}
		if (search) search.addEventListener('input', apply);
		root.querySelectorAll('[data-mp-reset]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				if (search) { search.value = ''; try { sessionStorage.removeItem('mp-search'); } catch (e) {} }
				var all = root.querySelector('[data-mp-filter="all"]');
				if (all) all.click(); else apply();
				if (search) search.focus();
			});
		});
		// 오래된 시트 보관본으로 떴으면 뒤에서 새로 읽고, 바뀌었을 때만 '새로 보기' 안내
		var sr = root.querySelector('[data-mp-sheet-refresh]');
		if (sr && typeof window.exec_json === 'function') {
			var at = sr.querySelector('[data-mp-sheet-at]');
			window.exec_json('moonster_payroll.procMoonsterPayrollSheetRefresh', { mid: sr.getAttribute('data-mid'), ym: sr.getAttribute('data-ym'), hash: sr.getAttribute('data-hash') }, function (d) {
				if (d && d.changed) {
					var bar = document.createElement('p');
					bar.className = 'mp-flash is-warn mp-sheet-changed';
					bar.setAttribute('role', 'status');
					bar.innerHTML = '시트 내용이 바뀌었습니다 · <a href="#">새로 보기</a>';
					bar.querySelector('a').addEventListener('click', function (e) { e.preventDefault(); location.reload(); });
					var anchor = root.querySelector('.mp-stats') || sr;
					anchor.parentNode.insertBefore(bar, anchor);
					if (at) at.textContent = '시트 ' + d.fetched + ' 읽음 · 바뀜';
				} else if (at) {
					at.textContent = '시트 ' + (d && d.fetched ? d.fetched : '') + ' 읽음';
				}
			}, function () {
				if (at) at.textContent = at.textContent.replace(' · 새로 읽는 중…', ' · 새로 읽기 실패');
				return false;
			});
		}

		// 찾기 줄: 위에 붙었을 때만 아래 그림자
		var tools = root.querySelector('.mp-tools');
		if (tools) {
			var stuck = function () { tools.classList.toggle('is-stuck', tools.getBoundingClientRect().top <= 0 && window.scrollY > 0); };
			window.addEventListener('scroll', stuck, { passive: true }); stuck();
		}
		root.querySelectorAll('[data-mp-filter]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				root.querySelectorAll('[data-mp-filter]').forEach(function (b) { b.classList.remove('is-on'); });
				btn.classList.add('is-on');
				filter = btn.getAttribute('data-mp-filter');
				apply();
			});
		});

		// 찾기 글자 기억 (상세에서 돌아와도 그대로)
		if (search) {
			try {
				var saved = sessionStorage.getItem('mp-search') || '';
				if (saved && !search.value) { search.value = saved; apply(); }
				search.addEventListener('input', function () { sessionStorage.setItem('mp-search', search.value); });
			} catch (e) {}
		}

		// 상세: 확인할 사람만 / 모두 펼치기
		root.querySelectorAll('[data-mp-onlyflag]').forEach(function (cb) {
			cb.addEventListener('change', function () {
				root.querySelectorAll('.mp-ptable').forEach(function (t) { t.classList.toggle('is-flagonly', cb.checked); });
			});
		});
		root.querySelectorAll('[data-mp-openall]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var list = root.querySelectorAll('details.mp-pr');
				var open = !Array.prototype.some.call(list, function (d) { return d.open; });
				list.forEach(function (d) { d.open = open; });
				btn.textContent = open ? '항목 모두 접기' : '항목 모두 펼치기';
			});
		});
		root.querySelectorAll('[data-mp-zeros]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var dl = btn.closest('dl');
				var show = btn.getAttribute('aria-expanded') !== 'true';
				dl.querySelectorAll('.is-zero').forEach(function (z) { z.hidden = !show; });
				btn.setAttribute('aria-expanded', show ? 'true' : 'false');
				btn.textContent = show ? '0원 항목 숨기기' : btn.textContent.replace('숨기기', '보기');
				if (!show) btn.textContent = '0원 항목 ' + dl.querySelectorAll('.is-zero').length + '개 보기';
			});
		});
		// 상세: 사원코드 칸을 눌러도 줄이 접히거나 펼쳐지지 않게
		root.querySelectorAll('[data-mp-stop]').forEach(function (el) {
			el.addEventListener('click', function (e) { if (e.target.tagName !== 'INPUT') e.preventDefault(); else e.stopPropagation(); });
			el.addEventListener('keydown', function (e) { e.stopPropagation(); });
			el.addEventListener('keyup', function (e) { if (e.key === ' ' || e.key === 'Enter') e.preventDefault(); e.stopPropagation(); });
		});

		// 목록 카드: 빈 곳을 눌러도 상세로 (버튼·링크·메뉴·입력은 그대로)
		root.querySelectorAll('.mp-t[data-mp-href]').forEach(function (li) {
			li.addEventListener('click', function (e) {
				if (e.target.closest('a, button, input, label, summary, details, form')) return;
				if (window.getSelection && String(window.getSelection())) return;
				location.href = li.getAttribute('data-mp-href');
			});
		});
		// ⋯ 메뉴: 바깥을 누르거나 Esc 면 닫기, 하나만 열기
		var menus = root.querySelectorAll('.mp-menu');
		menus.forEach(function (m) {
			m.addEventListener('toggle', function () { if (m.open) menus.forEach(function (o) { if (o !== m) o.open = false; }); });
		});
		document.addEventListener('click', function (e) { menus.forEach(function (m) { if (m.open && !m.contains(e.target)) m.open = false; }); });
		document.addEventListener('keydown', function (e) { if (e.key === 'Escape') menus.forEach(function (m) { if (m.open) { m.open = false; m.querySelector('summary').focus(); } }); });

		root.querySelectorAll('form[data-mp-confirm]').forEach(function (form) {
			form.addEventListener('submit', function (e) {
				if (!window.confirm(form.getAttribute('data-mp-confirm'))) e.preventDefault();
			});
		});

		// 버튼을 눌러 화면이 다시 열려도 보던 위치 그대로 (보낼 때 위치 저장 → 1분 안에 다시 열리면 되돌림)
		document.addEventListener('submit', function (e) {
			if (e.defaultPrevented || !root.contains(e.target)) return;
			try { sessionStorage.setItem('mp-scroll', JSON.stringify({ y: window.scrollY, t: Date.now() })); } catch (err) {}
		});
		try {
			var saved = JSON.parse(sessionStorage.getItem('mp-scroll') || 'null');
			sessionStorage.removeItem('mp-scroll');
			if (saved && Date.now() - saved.t < 60000 && !location.hash) {
				if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
				window.scrollTo(0, saved.y);
				window.addEventListener('load', function () { window.scrollTo(0, saved.y); });
			}
		} catch (err) {}
	});
})();
