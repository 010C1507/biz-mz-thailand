/* MZ เปรียบเทียบรถ 1.0.0 — หน้าเปรียบเทียบรถ (ไม่โหลดอะไรจากภายนอก) */
(function () {
	'use strict';
	var root = document.getElementById('mzcc');
	var dataEl = document.getElementById('mzcc-data');
	if (!root || !dataEl) { return; }
	var D;
	try { D = JSON.parse(dataEl.textContent); } catch (e) { root.textContent = 'โหลดข้อมูลไม่ได้'; return; }

	var MODELS = D.models || [];
	var BY_ID = {};
	MODELS.forEach(function (m) { BY_ID[m.id] = m; });
	var BODIES = D.bodies || {};
	var POWERS = D.powers || {};
	var MAX = 4;
	var COLORS = ['#2563eb', '#059669', '#d97706', '#dc2626'];
	var PAGE = 24;
	var priceTop = Math.max.apply(null, MODELS.map(function (m) { return m.priceMin || 0; }).concat([1000000]));
	var BUDGET_MAX = Math.ceil(priceTop / 500000) * 500000;

	var state = {
		ids: [],
		view: 'compare',
		svg: 'side',
		ceiling: 1950,
		bay: 2400,
		metric: 'length',
		shown: PAGE,
		f: { q: '', body: 'all', brand: 'all', power: 'all', maxH: 2600, budget: BUDGET_MAX, sort: 'priceAsc' }
	};

	/* ---------- helpers ---------- */
	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function num(v) { return (v == null || v === '') ? '-' : Number(v).toLocaleString('th-TH'); }
	function mb(v) { return (v / 1000000).toFixed(v >= 10000000 ? 1 : 2).replace(/\.?0+$/, ''); }
	function priceShort(m) {
		if (!m.priceMin) { return m.info ? 'ไม่ระบุราคา' : (SPEC[m.id] === 'loading' ? 'กำลังดึงราคา' : 'ราคา: เลือกเพื่อดู'); }
		if (!m.priceMax || m.priceMax === m.priceMin) { return mb(m.priceMin) + ' ลบ.'; }
		return mb(m.priceMin) + '–' + mb(m.priceMax) + ' ลบ.';
	}
	function priceFull(m) {
		if (!m.priceMin) { return m.info ? 'ไม่ระบุราคา' : '-'; }
		if (!m.priceMax || m.priceMax === m.priceMin) { return num(m.priceMin) + ' บาท'; }
		return num(m.priceMin) + ' – ' + num(m.priceMax) + ' บาท';
	}
	function el(html) { var t = document.createElement('template'); t.innerHTML = html.trim(); return t.content.firstChild; }
	function sel() { return state.ids.map(function (id) { return BY_ID[id]; }).filter(Boolean); }
	function col(m) { var i = state.ids.indexOf(m.id); return COLORS[i < 0 ? 0 : i]; }
	function withSpec(list) { return list.filter(function (m) { return m.spec; }); }

	/* ---------- สเปกรายรุ่น: ดึงจากเว็บผู้ผลิตเมื่อมีคนเลือกครั้งแรก แล้วเก็บไว้ ---------- */
	var SPEC = {}; // id => 'loading' | 'failed' | 'limited' | 'slow'
	var polls = {};
	function ajax(op, id) {
		var u = D.ajax + '?action=mzcc_spec&op=' + op + '&id=' + encodeURIComponent(id) + '&_=' + Date.now();
		return fetch(u, { credentials: 'same-origin', method: op === 'req' ? 'POST' : 'GET' }).then(function (r) { return r.json(); });
	}
	function gotSpec(id, res) {
		if (res && res.status === 'ready' && res.model) {
			var m = BY_ID[id];
			Object.keys(res.model).forEach(function (k) { m[k] = res.model[k]; });
			delete SPEC[id];
			return true;
		}
		if (res && (res.status === 'failed' || res.status === 'none')) { SPEC[id] = res.kind === 'error' ? 'error' : 'failed'; return true; }
		if (res && res.status === 'limited') { SPEC[id] = 'limited'; return true; }
		return false;
	}
	function needSpec(id) {
		var m = BY_ID[id];
		if (m && m.spec && m.spec_checked && D.ajax && window.fetch && !SPEC[id]) {
			// มีข้อมูลแล้ว: แสดงทันที ถ้าเก่ากว่ากำหนด แจ้งให้เซิร์ฟเวอร์ดึงใหม่ (ไม่ต้องรอ).
			var age = (Date.now() - Date.parse(m.spec_checked)) / 864e5;
			if (age >= (D.refresh || 30)) { SPEC[id] = 'fresh'; ajax('req', id).catch(function () {}); }
			return;
		}
		if (!m || m.spec || SPEC[id] === 'loading') { return; }
		if (m.failed) { SPEC[id] = m.failed === 'error' ? 'error' : 'failed'; return; }
		if (!D.ajax || !window.fetch) { SPEC[id] = 'failed'; return; }
		SPEC[id] = 'loading';
		ajax('req', id).then(function (res) {
			if (gotSpec(id, res)) { changedSpec(); return; }
			poll(id, 0);
		}).catch(function () { SPEC[id] = 'failed'; changedSpec(); });
	}
	function poll(id, n) {
		clearTimeout(polls[id]);
		if (state.ids.indexOf(id) < 0) { delete SPEC[id]; return; }
		if (n >= 45) { SPEC[id] = 'slow'; changedSpec(); return; }
		polls[id] = setTimeout(function () {
			ajax('get', id).then(function (res) {
				if (gotSpec(id, res)) { changedSpec(); return; }
				poll(id, n + 1);
			}).catch(function () { poll(id, n + 1); });
		}, n < 3 ? 6000 : 4000);
	}
	function changedSpec() { renderCompare(); renderCatalog(); }
	function specMsg(m) {
		var st = SPEC[m.id];
		if (st === 'error' || (!st && m.failed === 'error')) { return 'ระบบดึงข้อมูลขัดข้องชั่วคราว ลองใหม่อีกครั้งในอีกสักครู่'; }
		if (st === 'failed' || m.failed) { return 'ยังหาขนาดตัวถังรุ่นนี้จากเว็บผู้ผลิตไม่พบ'; }
		if (st === 'limited') { return 'มีคนขอข้อมูลจำนวนมาก ลองใหม่ภายหลัง'; }
		if (st === 'slow') { return 'ยังดึงไม่เสร็จ ลองรีเฟรชอีกครั้งในอีกสักครู่'; }
		return 'กำลังดึงราคาและสเปกจากเว็บผู้ผลิต…';
	}
	function bodyLabel(b) { return BODIES[b] || b; }
	var toastTimer;
	function toast(msg) {
		var t = root.querySelector('.mzcc-toast');
		t.textContent = msg; t.classList.add('is-on');
		clearTimeout(toastTimer); toastTimer = setTimeout(function () { t.classList.remove('is-on'); }, 2200);
	}

	/* ---------- URL (#cars=a,b) ---------- */
	function readHash() {
		var m = /cars=([^&]+)/.exec(location.hash);
		if (!m) { return null; }
		return decodeURIComponent(m[1]).split(',').filter(function (id) { return BY_ID[id]; }).slice(0, MAX);
	}
	function writeHash() {
		var h = state.ids.length ? '#cars=' + state.ids.join(',') : ' ';
		if (history.replaceState) { history.replaceState(null, '', h === ' ' ? location.pathname + location.search : h); }
	}

	/* ---------- skeleton ---------- */
	var brands = {};
	MODELS.forEach(function (m) { brands[m.brand] = (brands[m.brand] || 0) + 1; });
	var brandNames = Object.keys(brands).sort();
	var bodyCount = {};
	MODELS.forEach(function (m) { bodyCount[m.body] = (bodyCount[m.body] || 0) + 1; });

	function opt(v, label) { return '<option value="' + esc(v) + '">' + esc(label) + '</option>'; }

	root.innerHTML =
		'<div class="mzcc-head">' +
			'<div><h2 class="mzcc-title">เปรียบเทียบรถใหม่ในไทย</h2>' +
			'<p class="mzcc-sub">' + num(MODELS.length) + ' รุ่นที่ยังวางขาย · เทียบขนาดตัวถัง ที่จอดรถ และราคา' + (D.updated ? ' · อัปเดต ' + esc(D.updated) : '') + '</p></div>' +
			'<div class="mzcc-tabs" role="tablist">' +
				'<button type="button" data-view="compare" class="mzcc-tab">เปรียบเทียบ <span class="mzcc-badge" data-count>0</span></button>' +
				'<button type="button" data-view="catalog" class="mzcc-tab">ดูทั้งหมด ' + num(MODELS.length) + ' รุ่น</button>' +
			'</div>' +
		'</div>' +

		'<section class="mzcc-view" data-panel="compare">' +
			'<div class="mzcc-card">' +
				'<div class="mzcc-row mzcc-between">' +
					'<div><h3>เลือกรุ่นที่ต้องการเปรียบเทียบ (สูงสุด 4 รุ่น)</h3><p class="mzcc-muted">เลือกยี่ห้อแล้วเลือกรุ่น หรือไปที่ "ดูทั้งหมด" เพื่อกรองตามงบ ขนาด และประเภทรถ</p></div>' +
					'<div class="mzcc-row mzcc-pick">' +
						'<select data-pick-brand aria-label="เลือกยี่ห้อ"><option value="">ยี่ห้อ…</option>' + brandNames.map(function (b) { return opt(b, b + ' (' + brands[b] + ')'); }).join('') + '</select>' +
						'<select data-pick-model aria-label="เลือกรุ่น" disabled><option value="">+ เพิ่มรุ่น…</option></select>' +
						'<button type="button" class="mzcc-btn mzcc-btn--ghost" data-clear>ล้างทั้งหมด</button>' +
					'</div>' +
				'</div>' +
				'<div class="mzcc-chips" data-chips></div>' +
				'<div class="mzcc-suggest" data-suggest></div>' +
			'</div>' +
			'<div class="mzcc-empty mzcc-card" data-empty>' +
				'<h3>ยังไม่ได้เลือกรุ่นรถ</h3><p class="mzcc-muted">เลือกจากด้านบน หรือเริ่มจากประเภทรถ</p>' +
				'<div class="mzcc-row mzcc-center">' + Object.keys(BODIES).filter(function (b) { return bodyCount[b]; }).map(function (b) {
					return '<button type="button" class="mzcc-btn mzcc-btn--soft" data-go-body="' + esc(b) + '">' + esc(BODIES[b]) + ' (' + bodyCount[b] + ')</button>';
				}).join('') + '</div>' +
			'</div>' +
			'<div data-content>' +
				'<div data-specnote></div>' +
				'<div class="mzcc-grid2">' +
					'<div class="mzcc-card">' +
						'<div class="mzcc-row mzcc-between"><div><h3>จำลองขนาดตัวถังตามสัดส่วนจริง</h3><p class="mzcc-muted">เทียบเพดานอาคารจอดรถและช่องจอดมาตรฐาน</p></div>' +
						'<div class="mzcc-seg"><button type="button" data-svg="side">ด้านข้าง</button><button type="button" data-svg="top">ด้านบน</button></div></div>' +
						'<label class="mzcc-slider" data-ctl="side"><span>เพดานอาคารจอดรถ / คานต่ำสุด: <strong data-ceil-l></strong></span><input type="range" min="1600" max="2300" step="10" data-ceil></label>' +
						'<label class="mzcc-slider" data-ctl="top" hidden><span>ความกว้างช่องจอดของคุณ: <strong data-bay-l></strong></span><input type="range" min="2100" max="2800" step="50" data-bay></label>' +
						'<div class="mzcc-svg" data-svgbox></div>' +
						'<div class="mzcc-verdicts" data-verdicts></div>' +
					'</div>' +
					'<div class="mzcc-card">' +
						'<h3>กราฟเทียบตัวเลข</h3>' +
						'<div class="mzcc-seg mzcc-seg--wrap" data-metrics>' +
							[['length', 'ความยาว'], ['width', 'ความกว้าง'], ['height', 'ความสูง'], ['wheelbase', 'ฐานล้อ'], ['groundClearance', 'ใต้ท้องรถ'], ['turningRadius', 'วงเลี้ยว'], ['priceMin', 'ราคาเริ่มต้น']].map(function (x) {
								return '<button type="button" data-metric="' + x[0] + '">' + x[1] + '</button>';
							}).join('') +
						'</div>' +
						'<div class="mzcc-bars" data-bars></div>' +
						'<p class="mzcc-insight" data-insight></p>' +
					'</div>' +
				'</div>' +
				'<div class="mzcc-card">' +
					'<div class="mzcc-row mzcc-between"><h3>ตารางเปรียบเทียบ</h3><span class="mzcc-muted mzcc-small">ไฮไลต์เขียว = ค่าเด่นในหัวข้อนั้น</span></div>' +
					'<div class="mzcc-tablewrap"><table class="mzcc-table" data-table></table></div>' +
					'<button type="button" class="mzcc-btn mzcc-btn--ghost mzcc-share" data-share>คัดลอกลิงก์ผลเปรียบเทียบนี้</button>' +
				'</div>' +
			'</div>' +
		'</section>' +

		'<section class="mzcc-view" data-panel="catalog" hidden>' +
			'<div class="mzcc-card">' +
				'<div class="mzcc-filters">' +
					'<input type="search" data-f="q" placeholder="ค้นหารุ่นหรือยี่ห้อ เช่น Yaris, BYD, Ranger…" aria-label="ค้นหา">' +
					'<select data-f="body" aria-label="ประเภทรถ">' + opt('all', 'ทุกประเภท (' + MODELS.length + ')') + Object.keys(BODIES).filter(function (b) { return bodyCount[b]; }).map(function (b) { return opt(b, BODIES[b] + ' (' + bodyCount[b] + ')'); }).join('') + '</select>' +
					'<select data-f="brand" aria-label="ยี่ห้อ">' + opt('all', 'ทุกยี่ห้อ') + brandNames.map(function (b) { return opt(b, b); }).join('') + '</select>' +
					'<select data-f="power" aria-label="ขุมพลัง">' + opt('all', 'ทุกขุมพลัง') + Object.keys(POWERS).map(function (p) { return opt(p, POWERS[p]); }).join('') + '</select>' +
					'<select data-f="sort" aria-label="เรียงลำดับ">' +
						opt('priceAsc', 'ราคา ต่ำ → สูง') + opt('priceDesc', 'ราคา สูง → ต่ำ') + opt('lengthAsc', 'ความยาว สั้น → ยาว') +
						opt('widthAsc', 'ความกว้าง แคบ → กว้าง') + opt('heightAsc', 'ความสูง เตี้ย → สูง') + opt('turnAsc', 'วงเลี้ยว แคบ → กว้าง') + opt('name', 'ชื่อ ก-ฮ / A-Z') +
					'</select>' +
				'</div>' +
				'<div class="mzcc-grid2 mzcc-grid2--tight">' +
					'<label class="mzcc-slider"><span>ความสูงรถไม่เกิน: <strong data-maxh-l></strong></span><input type="range" min="1300" max="2600" step="10" data-f="maxH"></label>' +
					'<label class="mzcc-slider"><span>งบไม่เกิน: <strong data-budget-l></strong></span><input type="range" min="300000" max="' + BUDGET_MAX + '" step="100000" data-f="budget"></label>' +
				'</div>' +
				'<div class="mzcc-row mzcc-between mzcc-small"><span data-result></span><button type="button" class="mzcc-link" data-reset>ล้างตัวกรอง</button></div>' +
			'</div>' +
			'<div class="mzcc-cards" data-cards></div>' +
			'<div class="mzcc-center"><button type="button" class="mzcc-btn mzcc-btn--soft" data-more hidden>แสดงเพิ่ม</button></div>' +
			'<div class="mzcc-bar" data-bar hidden><span>เลือกแล้ว <strong data-bar-n></strong>/4 <span class="mzcc-muted" data-bar-names></span></span><button type="button" class="mzcc-btn mzcc-btn--primary" data-view="compare">ไปหน้าเปรียบเทียบ →</button></div>' +
		'</section>' +
		'<p class="mzcc-note">ข้อมูลรวบรวมจากเว็บไซต์ทางการและสื่อรถยนต์ อาจคลาดเคลื่อนหรือเปลี่ยนแปลงได้ โปรดตรวจสอบราคาและสเปกกับผู้จำหน่ายก่อนตัดสินใจ ราคาเป็นราคาแนะนำ ไม่รวมส่วนลด</p>' +
		'<div class="mzcc-toast" role="status" aria-live="polite"></div>';
	root.removeAttribute('data-loading');

	function q(s) { return root.querySelector(s); }
	function qa(s) { return Array.prototype.slice.call(root.querySelectorAll(s)); }

	/* ---------- selection ---------- */
	function add(id) {
		if (state.ids.indexOf(id) > -1) { return; }
		if (state.ids.length >= MAX) { toast('เลือกได้สูงสุด 4 รุ่น เอาออกก่อน 1 รุ่น'); return; }
		state.ids.push(id); needSpec(id); changed();
	}
	function remove(id) { state.ids = state.ids.filter(function (x) { return x !== id; }); changed(); }
	function toggle(id) { if (state.ids.indexOf(id) > -1) { remove(id); } else { add(id); } }
	function changed() { writeHash(); renderCompare(); renderCatalog(); }

	/* ---------- compare view ---------- */
	function renderPicker() {
		var b = q('[data-pick-brand]').value;
		var ms = q('[data-pick-model]');
		if (!b) { ms.disabled = true; ms.innerHTML = '<option value="">+ เพิ่มรุ่น…</option>'; return; }
		ms.disabled = false;
		ms.innerHTML = '<option value="">+ เพิ่มรุ่น ' + esc(b) + '…</option>' + MODELS.filter(function (m) { return m.brand === b; }).map(function (m) {
			var on = state.ids.indexOf(m.id) > -1;
			return '<option value="' + esc(m.id) + '"' + (on ? ' disabled' : '') + '>' + esc(m.name) + ' · ' + esc(on ? 'เลือกแล้ว' : priceShort(m)) + '</option>';
		}).join('');
	}

	function suggestions() {
		var s = sel();
		if (!s.length || s.length >= MAX) { return []; }
		var last = s[s.length - 1];
		var p = last.priceMin || 0;
		return MODELS.filter(function (m) {
			return m.body === last.body && m.brand !== last.brand && state.ids.indexOf(m.id) < 0;
		}).sort(function (a, b) {
			return Math.abs((a.priceMin || 0) - p) - Math.abs((b.priceMin || 0) - p);
		}).slice(0, 4);
	}

	function renderCompare() {
		var s = sel();
		q('[data-count]').textContent = s.length;
		q('[data-chips]').innerHTML = s.map(function (m, i) {
			var wait = !m.spec ? '<small class="mzcc-wait' + (SPEC[m.id] === 'loading' ? ' is-spin' : '') + '">' + esc(specMsg(m)) + '</small>' : '';
			return '<span class="mzcc-chip" style="--c:' + COLORS[i] + '"><i></i><span><strong>' + esc(m.short || m.name) + '</strong><small>' + esc(m.brand) + ' · ' + esc(priceShort(m)) + '</small>' + wait + '</span>' +
				'<button type="button" data-remove="' + esc(m.id) + '" aria-label="เอาออก">×</button></span>';
		}).join('') + (s.length < MAX ? '<span class="mzcc-chip mzcc-chip--slot">ว่าง ' + (MAX - s.length) + ' ช่อง</span>' : '');
		var sg = suggestions();
		q('[data-suggest]').innerHTML = sg.length ? '<span class="mzcc-muted mzcc-small">คู่แข่งราคาใกล้กัน:</span> ' + sg.map(function (m) {
			return '<button type="button" class="mzcc-pill" data-add="' + esc(m.id) + '">+ ' + esc(m.short || m.name) + (m.priceMin ? ' <small>' + esc(priceShort(m)) + '</small>' : '') + '</button>';
		}).join('') : '';
		renderPicker();
		q('[data-empty]').hidden = s.length > 0;
		q('[data-content]').hidden = s.length === 0;
		if (!s.length) { return; }
		var ws = withSpec(s);
		var waiting = s.filter(function (m) { return !m.spec; });
		q('[data-specnote]').innerHTML = waiting.length ? waiting.map(function (m) {
			return '<div class="mzcc-specnote' + (SPEC[m.id] === 'loading' ? ' is-spin' : '') + '"><strong>' + esc(m.short || m.name) + ':</strong> ' + esc(specMsg(m)) +
				(SPEC[m.id] === 'loading' ? ' <span class="mzcc-muted">(ครั้งแรกใช้เวลาประมาณ 1 นาที ครั้งต่อไปขึ้นทันที)</span>' : '') + '</div>';
		}).join('') : '';
		renderSvg(ws); renderBars(ws); renderTable(s);
	}

	/* side profile: สัดส่วนรูปทรงตามประเภทรถ (x = ส่วนของความยาว, y = ส่วนของความสูงตัวถังเหนือใต้ท้อง) */
	var SHAPES = {
		sedan: [[0, .55], [.02, .4], [.24, .33], [.37, .02], [.66, 0], [.82, .3], [.99, .36], [1, .55]],
		hatchback: [[0, .55], [.02, .38], [.22, .3], [.36, .02], [.84, 0], [.97, .18], [1, .55]],
		suv: [[0, .55], [.02, .34], [.2, .27], [.32, .02], [.92, 0], [.99, .12], [1, .55]],
		ppv: [[0, .55], [.02, .32], [.21, .26], [.31, .02], [.93, 0], [.995, .1], [1, .55]],
		mpv: [[0, .55], [.02, .36], [.13, .3], [.27, .02], [.96, 0], [1, .1], [1, .55]],
		van: [[0, .55], [.01, .38], [.1, .32], [.2, .02], [.98, 0], [1, .08], [1, .55]],
		wagon: [[0, .55], [.02, .4], [.24, .33], [.37, .03], [.9, 0], [.99, .16], [1, .55]],
		sports: [[0, .55], [.02, .45], [.3, .36], [.45, .02], [.62, 0], [.88, .28], [1, .38], [1, .55]],
		pickup: [[0, .55], [.02, .32], [.2, .26], [.3, .02], [.55, 0], [.57, .38], [1, .38], [1, .55]]
	};

	function renderSvg(models) {
		var box = q('[data-svgbox]'), ver = q('[data-verdicts]');
		if (!models.length) { box.innerHTML = '<p class="mzcc-muted mzcc-pad">ภาพจำลองจะแสดงเมื่อได้สเปกตัวถังแล้ว</p>'; ver.innerHTML = ''; return; }
		qa('[data-svg]').forEach(function (b) { b.classList.toggle('is-on', b.getAttribute('data-svg') === state.svg); });
		q('[data-ctl="side"]').hidden = state.svg !== 'side';
		q('[data-ctl="top"]').hidden = state.svg !== 'top';
		q('[data-ceil-l]').textContent = num(state.ceiling) + ' มม.';
		q('[data-bay-l]').textContent = num(state.bay) + ' มม.';
		var W = 640, H = 270, out = '';
		var maxLen = Math.max(5600, Math.max.apply(null, models.map(function (m) { return m.length; })) + 200);
		if (state.svg === 'side') {
			var maxH = Math.max(2300, state.ceiling + 150, Math.max.apply(null, models.map(function (m) { return m.height; })) + 150);
			var pl = 54, pr = 20, pt = 22, pb = 30, pw = W - pl - pr, ph = H - pt - pb;
			var sx = function (mm) { return pl + mm / maxLen * pw; };
			var sy = function (mm) { return pt + ph - mm / maxH * ph; };
			for (var g = 0; g <= maxH; g += 500) {
				out += '<line x1="' + pl + '" x2="' + (W - pr) + '" y1="' + sy(g) + '" y2="' + sy(g) + '" class="mzcc-grid"/><text x="' + (pl - 6) + '" y="' + (sy(g) + 4) + '" class="mzcc-axis" text-anchor="end">' + (g / 1000).toFixed(1) + ' ม.</text>';
			}
			for (var gx = 1000; gx < maxLen; gx += 1000) {
				out += '<text x="' + sx(gx) + '" y="' + (H - 8) + '" class="mzcc-axis" text-anchor="middle">' + gx / 1000 + ' ม.</text>';
			}
			models.map(function (m) { return { m: m, c: col(m) }; }).sort(function (a, b) { return b.m.length - a.m.length; }).forEach(function (o) {
				var m = o.m, gc = m.groundClearance || 160, top = sy(m.height), bot = sy(gc), x0 = sx(0), w = sx(m.length) - x0, h = bot - top;
				var shape = SHAPES[m.body] || SHAPES.suv;
				var pts = shape.map(function (p) { return (x0 + p[0] * w).toFixed(1) + ',' + (top + p[1] / .55 * (h * .55)).toFixed(1); });
				var lower = [(x0 + w).toFixed(1) + ',' + bot.toFixed(1), x0.toFixed(1) + ',' + bot.toFixed(1)];
				var r = Math.min(340 / maxH * ph, h * .45);
				var wb = m.wheelbase || m.length * .6;
				var fo = (m.length - wb) * .45;
				out += '<g><polygon points="' + pts.concat(lower).join(' ') + '" fill="' + o.c + '" fill-opacity=".1" stroke="' + o.c + '" stroke-width="2" stroke-linejoin="round"/>' +
					'<circle cx="' + sx(fo) + '" cy="' + (sy(0) - r) + '" r="' + r + '" class="mzcc-wheel" stroke="' + o.c + '"/>' +
					'<circle cx="' + sx(fo + wb) + '" cy="' + (sy(0) - r) + '" r="' + r + '" class="mzcc-wheel" stroke="' + o.c + '"/></g>';
			});
			out += '<line x1="' + pl + '" x2="' + (W - pr) + '" y1="' + sy(0) + '" y2="' + sy(0) + '" class="mzcc-ground"/>';
			var cy = sy(state.ceiling);
			out += '<line x1="' + pl + '" x2="' + (W - pr) + '" y1="' + cy + '" y2="' + cy + '" class="mzcc-ceil"/><rect x="' + (W - pr - 140) + '" y="' + (cy - 20) + '" width="140" height="17" rx="4" class="mzcc-ceil-tag"/><text x="' + (W - pr - 70) + '" y="' + (cy - 8) + '" text-anchor="middle" class="mzcc-ceil-txt">เพดาน ' + num(state.ceiling) + ' มม.</text>';
			ver.innerHTML = models.map(function (m, i) {
				var d = state.ceiling - m.height, cls = d < 0 ? 'bad' : d < 60 ? 'warn' : 'ok';
				var txt = d < 0 ? 'เกินเพดาน (' + num(d) + ' มม.)' : d < 60 ? 'เฉียดมาก (+' + d + ' มม.)' : 'ผ่านสบาย (+' + num(d) + ' มม.)';
				return '<div class="mzcc-verdict is-' + cls + '"><span><i style="background:' + col(m) + '"></i>' + esc(m.short || m.name) + ' (' + num(m.height) + ' มม.)</span><strong>' + txt + '</strong></div>';
			}).join('');
		} else {
			var bayL = 5000, maxW = 3000, p = 34;
			var sc = Math.min((W - 2 * p) / maxLen, (H - 2 * p) / maxW), cx = W / 2, cy2 = H / 2 + 6;
			var bw = bayL * sc, bh = state.bay * sc;
			out += '<rect x="' + (cx - bw / 2) + '" y="' + (cy2 - bh / 2) + '" width="' + bw + '" height="' + bh + '" rx="5" class="mzcc-bay"/>' +
				'<text x="' + cx + '" y="' + (cy2 - bh / 2 - 7) + '" text-anchor="middle" class="mzcc-axis">ช่องจอด 5.00 × ' + (state.bay / 1000).toFixed(2) + ' ม.</text>';
			models.map(function (m) { return { m: m, c: col(m) }; }).sort(function (a, b) { return b.m.length * b.m.width - a.m.length * a.m.width; }).forEach(function (o) {
				var l = o.m.length * sc, w = o.m.width * sc;
				out += '<rect x="' + (cx - l / 2) + '" y="' + (cy2 - w / 2) + '" width="' + l + '" height="' + w + '" rx="' + Math.min(14, w / 4) + '" fill="' + o.c + '" fill-opacity=".12" stroke="' + o.c + '" stroke-width="2"/>';
			});
			ver.innerHTML = models.map(function (m, i) {
				var side = Math.round((state.bay - m.width) / 2 / 10), over = Math.round((m.length - bayL) / 10);
				var cls = side < 20 ? 'bad' : side < 28 ? 'warn' : 'ok';
				return '<div class="mzcc-verdict is-' + cls + '"><span><i style="background:' + col(m) + '"></i>' + esc(m.short || m.name) + '</span><strong>เหลือข้างละ ' + side + ' ซม. · ' + (over > 0 ? 'ยื่น +' + over + ' ซม.' : 'พอดีช่อง') + '</strong></div>';
			}).join('');
		}
		box.innerHTML = '<svg viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="ภาพเปรียบเทียบขนาดรถ">' + out + '</svg>';
	}

	var METRIC = {
		length: ['ความยาว', 'มม.', 'min'], width: ['ความกว้าง', 'มม.', 'min'], height: ['ความสูง', 'มม.', 'min'],
		wheelbase: ['ฐานล้อ', 'มม.', 'max'], groundClearance: ['ระยะต่ำสุดจากพื้น', 'มม.', 'max'],
		turningRadius: ['รัศมีวงเลี้ยว', 'ม.', 'min'], priceMin: ['ราคาเริ่มต้น', 'บาท', 'min']
	};
	function fmtMetric(k, v) {
		if (v == null) { return 'ไม่ระบุ'; }
		if (k === 'priceMin') { return mb(v) + ' ลบ.'; }
		if (k === 'turningRadius') { return v + ' ม.'; }
		return num(v) + ' มม.';
	}
	function renderBars(models) {
		var k = state.metric, meta = METRIC[k];
		if (k !== 'priceMin') { models = withSpec(models); } else { models = sel(); }
		qa('[data-metric]').forEach(function (b) { b.classList.toggle('is-on', b.getAttribute('data-metric') === k); });
		var vals = models.map(function (m) { return m[k]; });
		var have = vals.filter(function (v) { return v != null; });
		var max = Math.max.apply(null, have.concat([1]));
		var min = Math.min.apply(null, have.concat([max]));
		var floor = k === 'priceMin' ? 0 : min * .85;
		q('[data-bars]').innerHTML = models.map(function (m, i) {
			var v = m[k], pct = v == null ? 0 : Math.max(4, (v - floor) / (max - floor || 1) * 100);
			return '<div class="mzcc-barrow"><span class="mzcc-barname">' + esc(m.short || m.name) + '</span><span class="mzcc-bartrack"><span style="width:' + pct.toFixed(1) + '%;background:' + col(m) + '"></span></span><strong>' + esc(fmtMetric(k, v)) + '</strong></div>';
		}).join('');
		var ins = '';
		if (have.length >= 2) {
			var best = meta[2] === 'min' ? min : max;
			var bm = models.filter(function (m) { return m[k] === best; })[0];
			var diff = max - min;
			ins = (meta[2] === 'min' ? 'น้อยที่สุด: ' : 'มากที่สุด: ') + (bm.short || bm.name) + ' (' + fmtMetric(k, best) + ') ต่างจากอีกฝั่ง ' + (k === 'priceMin' ? num(diff) + ' บาท' : k === 'turningRadius' ? diff.toFixed(2) + ' ม.' : num(diff) + ' มม.');
		}
		q('[data-insight]').textContent = ins;
	}

	function renderTable(models) {
		function best(k, mode) {
			var v = models.map(function (m) { return m[k]; }).filter(function (x) { return x != null; });
			if (v.length < 2) { return null; }
			return mode === 'min' ? Math.min.apply(null, v) : Math.max.apply(null, v);
		}
		function hl(k, mode, fmt) {
			var b = best(k, mode);
			return function (m) {
				if (m[k] == null) { return '<span class="mzcc-muted">ไม่ระบุ</span>'; }
				return '<span class="' + (b !== null && m[k] === b ? 'mzcc-best' : '') + '">' + esc(fmt(m[k])) + '</span>';
			};
		}
		var mm = function (v) { return num(v) + ' มม.'; };
		var INFO_ROWS = { 'ราคา': 1, 'ขุมพลัง': 1, 'จุดเด่น': 1 };
		var SPEC_ROWS = { 'ที่นั่ง': 1, 'ประตู': 1, 'ความยาว': 1, 'ความกว้าง': 1, 'ความสูง': 1, 'ฐานล้อ': 1, 'ระยะต่ำสุดจากพื้น': 1, 'รัศมีวงเลี้ยว': 1 };
		var rows = [
			['ราคา', function (m) { var b = best('priceMin', 'min'); return '<span class="' + (b !== null && m.priceMin === b ? 'mzcc-best' : '') + '"><strong>' + esc(priceFull(m)) + '</strong></span>'; }],
			['ประเภท', function (m) { return esc(bodyLabel(m.body)) + (m.segmentLabel ? '<br><small class="mzcc-muted">' + esc(m.segmentLabel) + '</small>' : ''); }],
			['ขุมพลัง', function (m) { return (m.powerType ? '<span class="mzcc-pt mzcc-pt--' + esc(m.powerType) + '">' + esc(m.powerType) + '</span> ' : '') + esc(m.powerDetail || (m.powerType ? '' : '-')); }],
			['ที่นั่ง', function (m) { return esc(m.seats || '-'); }],
			['ประตู', function (m) { return esc(m.doors || '-'); }],
			['ความยาว', hl('length', 'min', mm)],
			['ความกว้าง', hl('width', 'min', mm)],
			['ความสูง', hl('height', 'min', mm)],
			['เพดาน ' + num(state.ceiling) + ' มม.', function (m) {
				var d = state.ceiling - m.height;
				return d < 0 ? '<span class="mzcc-tag is-bad">เกิน ' + num(-d) + ' มม.</span>' : d < 60 ? '<span class="mzcc-tag is-warn">เฉียด +' + d + ' มม.</span>' : '<span class="mzcc-tag is-ok">ผ่าน +' + num(d) + ' มม.</span>';
			}],
			['ฐานล้อ', hl('wheelbase', 'max', mm)],
			['ระยะต่ำสุดจากพื้น', hl('groundClearance', 'max', mm)],
			['รัศมีวงเลี้ยว', hl('turningRadius', 'min', function (v) { return v + ' ม.'; })],
			['จุดเด่น', function (m) { return '<small>' + esc(m.note || '-') + '</small>'; }],
			['ที่มาข้อมูล', function (m) {
				var s = (m.sources || []).filter(function (u) { return /^https?:\/\//i.test(u); });
				return (s.length ? s.map(function (u) {
					var h = u.replace(/^https?:\/\/(www\.)?/i, '').split('/')[0];
					return '<a href="' + esc(u) + '" target="_blank" rel="nofollow noopener noreferrer">' + esc(h) + '</a>';
				}).join(', ') : '-') + (m.checked ? '<br><small class="mzcc-muted">รายชื่อรุ่นตรวจ ' + esc(m.checked) + (m.spec_checked ? ' · รายละเอียดตรวจ ' + esc(m.spec_checked) : '') + '</small>' : '');
			}]
		];
		q('[data-table]').innerHTML = '<thead><tr><th>หัวข้อ</th>' + models.map(function (m, i) {
			return '<th><span class="mzcc-dot" style="background:' + col(m) + '"></span>' + esc(m.name) + '</th>';
		}).join('') + '</tr></thead><tbody>' + rows.map(function (r) {
			var isSpec = SPEC_ROWS[r[0]] || r[0].indexOf('เพดาน') === 0;
			var isInfo = INFO_ROWS[r[0]];
			return '<tr><th scope="row">' + esc(r[0]) + '</th>' + models.map(function (m) {
				if ((isSpec && !m.spec && !(r[0] === 'ที่นั่ง' && m.seats) && !(r[0] === 'ประตู' && m.doors)) || (isInfo && !m.info)) {
					return '<td><span class="mzcc-muted mzcc-small' + (SPEC[m.id] === 'loading' ? ' mzcc-dots' : '') + '">' + (SPEC[m.id] === 'loading' ? 'กำลังดึงข้อมูล' : 'ไม่มีข้อมูล') + '</span></td>';
				}
				return '<td>' + r[1](m) + '</td>';
			}).join('') + '</tr>';
		}).join('') + '</tbody>';
	}

	/* ---------- catalog view ---------- */
	function filtered() {
		var f = state.f, qq = f.q.trim().toLowerCase();
		var list = MODELS.filter(function (m) {
			if (qq && (m.name + ' ' + m.brand + ' ' + (m.powerDetail || '') + ' ' + (m.segmentLabel || '')).toLowerCase().indexOf(qq) < 0) { return false; }
			if (f.body !== 'all' && m.body !== f.body) { return false; }
			if (f.brand !== 'all' && m.brand !== f.brand) { return false; }
			if (f.power !== 'all' && m.powerType !== f.power) { return false; }
			if (f.maxH < 2600 && (!m.spec || m.height > f.maxH)) { return false; }
			if (f.budget < BUDGET_MAX && (!m.priceMin || m.priceMin > f.budget)) { return false; }
			return true;
		});
		var by = {
			priceAsc: function (a, b) { return (a.priceMin || 1e12) - (b.priceMin || 1e12); },
			priceDesc: function (a, b) { return (b.priceMin || 0) - (a.priceMin || 0); },
			lengthAsc: function (a, b) { return (a.length || 1e9) - (b.length || 1e9); },
			widthAsc: function (a, b) { return (a.width || 1e9) - (b.width || 1e9); },
			heightAsc: function (a, b) { return (a.height || 1e9) - (b.height || 1e9); },
			turnAsc: function (a, b) { return (a.turningRadius || 99) - (b.turningRadius || 99); },
			name: function (a, b) { return (a.brand + a.name).localeCompare(b.brand + b.name); }
		};
		return list.sort(by[f.sort] || by.priceAsc);
	}

	function renderCatalog() {
		var f = state.f;
		q('[data-maxh-l]').textContent = f.maxH >= 2600 ? 'ไม่จำกัด' : num(f.maxH) + ' มม.';
		q('[data-budget-l]').textContent = f.budget >= BUDGET_MAX ? 'ไม่จำกัด' : mb(f.budget) + ' ล้านบาท';
		var list = filtered();
		q('[data-result]').textContent = 'พบ ' + num(list.length) + ' จาก ' + num(MODELS.length) + ' รุ่น';
		var show = list.slice(0, state.shown);
		q('[data-cards]').innerHTML = show.length ? show.map(function (m) {
			var on = state.ids.indexOf(m.id) > -1;
			return '<article class="mzcc-item' + (on ? ' is-on' : '') + '">' +
				'<div class="mzcc-row mzcc-between mzcc-top"><span class="mzcc-pt mzcc-pt--' + esc(m.powerType || 'na') + '">' + (m.powerType ? esc(m.powerType) + ' · ' : '') + esc(bodyLabel(m.body)) + '</span><strong class="mzcc-price">' + esc(priceShort(m)) + '</strong></div>' +
				'<h4>' + esc(m.name) + '</h4>' +
				(m.spec ?
					'<div class="mzcc-dims"><div><small>ยาว</small><b>' + num(m.length) + '</b></div><div><small>กว้าง</small><b>' + num(m.width) + '</b></div><div><small>สูง</small><b>' + num(m.height) + '</b></div></div>' +
					'<p class="mzcc-meta">ฐานล้อ <b>' + num(m.wheelbase) + '</b> มม. · วงเลี้ยว <b>' + (m.turningRadius != null ? m.turningRadius + ' ม.' : 'ไม่ระบุ') + '</b>' + (m.seats ? ' · ' + esc(m.seats) : '') + '</p>'
					: '<div class="mzcc-dims mzcc-dims--none">' + (SPEC[m.id] === 'loading' ? 'กำลังดึงรายละเอียดจากเว็บผู้ผลิต…' : m.info ? 'ไม่พบขนาดตัวถัง' : 'กดเพิ่มเข้าเปรียบเทียบ เพื่อดึงราคาและสเปกจากเว็บผู้ผลิต') + '</div>' +
					(m.powerDetail ? '<p class="mzcc-meta">' + esc(m.powerDetail) + '</p>' : '')) +
				(m.note ? '<p class="mzcc-meta mzcc-muted">' + esc(m.note) + '</p>' : '') +
				'<button type="button" class="mzcc-btn ' + (on ? 'mzcc-btn--primary' : 'mzcc-btn--soft') + ' mzcc-full" data-toggle="' + esc(m.id) + '">' + (on ? '✓ เลือกแล้ว (กดเพื่อเอาออก)' : '+ เพิ่มเข้าตารางเปรียบเทียบ') + '</button>' +
			'</article>';
		}).join('') : '<div class="mzcc-card mzcc-center mzcc-muted">ไม่พบรุ่นที่ตรงเงื่อนไข ลองขยายงบหรือความสูง</div>';
		q('[data-more]').hidden = list.length <= state.shown;
		q('[data-more]').textContent = 'แสดงเพิ่ม (เหลือ ' + num(list.length - state.shown) + ' รุ่น)';
		var s = sel();
		q('[data-bar]').hidden = !s.length || state.view !== 'catalog';
		q('[data-bar-n]').textContent = s.length;
		q('[data-bar-names]').textContent = s.length ? '· ' + s.map(function (m) { return m.short || m.name; }).join(', ') : '';
	}

	function setView(v) {
		state.view = v;
		qa('[data-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-panel') !== v; });
		qa('.mzcc-tab').forEach(function (b) { b.classList.toggle('is-on', b.getAttribute('data-view') === v); });
		renderCatalog();
		var top = root.getBoundingClientRect().top + window.pageYOffset - 80;
		if (window.pageYOffset > top) { window.scrollTo({ top: top, behavior: 'smooth' }); }
	}

	function syncFilterInputs() {
		qa('[data-f]').forEach(function (i) { i.value = state.f[i.getAttribute('data-f')]; });
	}

	/* ---------- events ---------- */
	root.addEventListener('click', function (e) {
		var t = e.target.closest('button');
		if (!t || !root.contains(t)) { return; }
		var a;
		if ((a = t.getAttribute('data-view')) && !t.hasAttribute('data-metric')) { setView(a); }
		else if ((a = t.getAttribute('data-remove'))) { remove(a); }
		else if ((a = t.getAttribute('data-add'))) { add(a); }
		else if ((a = t.getAttribute('data-toggle'))) { toggle(a); }
		else if ((a = t.getAttribute('data-svg'))) { state.svg = a; renderSvg(sel()); }
		else if ((a = t.getAttribute('data-metric'))) { state.metric = a; renderBars(sel()); }
		else if ((a = t.getAttribute('data-go-body'))) { state.f.body = a; state.shown = PAGE; syncFilterInputs(); setView('catalog'); }
		else if (t.hasAttribute('data-clear')) { state.ids = []; changed(); }
		else if (t.hasAttribute('data-more')) { state.shown += PAGE; renderCatalog(); }
		else if (t.hasAttribute('data-reset')) {
			state.f = { q: '', body: 'all', brand: 'all', power: 'all', maxH: 2600, budget: BUDGET_MAX, sort: 'priceAsc' };
			state.shown = PAGE; syncFilterInputs(); renderCatalog();
		} else if (t.hasAttribute('data-share')) {
			var url = location.href;
			if (navigator.clipboard) { navigator.clipboard.writeText(url).then(function () { toast('คัดลอกลิงก์แล้ว'); }, function () { toast(url); }); } else { toast(url); }
		}
	});
	q('[data-pick-brand]').addEventListener('change', renderPicker);
	q('[data-pick-model]').addEventListener('change', function () {
		if (this.value) { add(this.value); }
		this.value = '';
	});
	q('[data-ceil]').addEventListener('input', function () { state.ceiling = +this.value; renderSvg(sel()); renderTable(sel()); });
	q('[data-bay]').addEventListener('input', function () { state.bay = +this.value; renderSvg(sel()); });
	qa('[data-f]').forEach(function (i) {
		i.addEventListener(i.tagName === 'SELECT' ? 'change' : 'input', function () {
			var k = i.getAttribute('data-f');
			state.f[k] = (k === 'maxH' || k === 'budget') ? +i.value : i.value;
			state.shown = PAGE;
			renderCatalog();
		});
	});
	window.addEventListener('hashchange', function () { var h = readHash(); if (h) { state.ids = h; h.forEach(needSpec); renderCompare(); renderCatalog(); } });

	/* ---------- start ---------- */
	var fromHash = readHash();
	state.ids = fromHash || (D.defaults || []).filter(function (id) { return BY_ID[id]; }).slice(0, MAX);
	q('[data-ceil]').value = state.ceiling;
	q('[data-bay]').value = state.bay;
	syncFilterInputs();
	state.ids.forEach(needSpec);
	setView('compare');
	renderCompare();
})();
