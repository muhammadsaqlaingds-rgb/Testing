(() => {
  const $ = id => document.getElementById(id);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const TYPE_COLORS = { Official: '#0ea5e9', General: '#4f46e5', Namaz: '#059669' };

  const time12 = t => {
    if (!t) return null;
    const [h, m] = t.slice(11, 16).split(':').map(Number);
    return `${(h % 12) || 12}:${String(m).padStart(2, '0')} ${h >= 12 ? 'PM' : 'AM'}`;
  };
  const dayShift = (s, e) => s && e && e.slice(0, 10) > s.slice(0, 10) ? '<sup>+1</sup>' : '';
  const shiftDate = (d, n) => { const x = new Date(d + 'T00:00:00'); x.setDate(x.getDate() + n); return x.toLocaleDateString('en-CA'); };
  const niceDate = d => new Date(d + 'T00:00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });

  const fmtDur = mins => {
    const m = Number(mins) || 0;
    if (m < 60) return `${m.toFixed(1).replace(/\.0$/, '')}m`;
    const h = Math.floor(m / 60);
    const rem = Math.round(m % 60);
    return `${h}h ${rem}m`;
  };

  let payload = null, items = [], breakTypes = [], current = null;
  let selectedTypeId = '', selectedStatus = 'Closed', allDays = false, timer;

  async function api(action, body = {}, method = 'POST') {
    const opt = { method, headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF } };
    let url = 'api.php?action=' + action;
    if (method === 'GET') url += '&' + new URLSearchParams(body);
    else opt.body = JSON.stringify({ action, ...body });
    const json = await (await fetch(url, opt)).json();
    if (!json.ok) throw new Error(json.error);
    return json.data;
  }

  function toast(msg, type = 'ok') {
    const t = $('toast'); t.textContent = msg; t.className = 'show ' + type;
    clearTimeout(t._h); t._h = setTimeout(() => t.className = '', 2200);
  }
  const guard = fn => async (...a) => { try { await fn(...a); } catch (e) { toast(e.message, 'err'); } };
  const busy = (btn, on) => btn && (btn.disabled = on);

  const loadBreaks = guard(async () => {
    if (!window.EMP_CODE) {
      $('list').innerHTML = '<div class="empty"><big>⚠️</big>No employee code provided.</div>';
      return;
    }
    $('list').innerHTML = '<div class="skel"></div><div class="skel"></div><div class="skel"></div>';
    payload = await api('breaks', {
      empCode: window.EMP_CODE,
      date: $('date').value,
      all: allDays ? '1' : '0'
    }, 'GET');

    items = payload.items || [];
    breakTypes = payload.breakTypes || [];

    const namePart = payload.name ? `${payload.name} (${payload.empCode})` : payload.empCode;
    $('title').textContent = namePart;
    const shiftInfo = payload.shift
      ? `${payload.shift.name || payload.shift.code} (${payload.windowLabel})`
      : payload.windowLabel;
    $('subtitle').textContent = allDays
      ? `All Days · ${shiftInfo}`
      : `${niceDate(payload.date)} · ${shiftInfo}`;

    renderStats();
    renderList();
  });

  function renderStats() {
    const byName = {};
    (payload.byType || []).forEach(t => { byName[t.name] = t; });
    $('stTotal').textContent = fmtDur(payload.totalMinutes);
    $('stTotalLbl').textContent = `Total (${items.length})`;
    $('stOfficial').textContent = fmtDur(byName.Official?.minutes || 0);
    $('stGeneral').textContent = fmtDur(byName.General?.minutes || 0);
    $('stNamaz').textContent = fmtDur(byName.Namaz?.minutes || 0);
  }

  function renderList() {
    const q = $('q').value.trim().toLowerCase();
    const shown = items.filter(r =>
      !q ||
      r.breakType.toLowerCase().includes(q) ||
      r.comment.toLowerCase().includes(q) ||
      r.status.toLowerCase().includes(q) ||
      r.shiftDate.toLowerCase().includes(q)
    );

    $('list').innerHTML = shown.length ? shown.map((r, idx) => {
      const s = time12(r.startTime), e = time12(r.endTime);
      const col = TYPE_COLORS[r.breakType] || '#4f46e5';
      return `<article class="item" data-id="${r.id}" style="animation-delay:${Math.min(idx, 12) * 25}ms">
        <div class="lead">
          <div class="avatar" style="--av:${col}">${esc(r.breakType.slice(0, 2).toUpperCase())}</div>
          <div class="who">
            <b>${esc(r.breakType)}</b>
            <small>${esc(r.comment || 'No comment')}</small>
            <span class="shift">${esc(r.shiftDate)}${r.shiftCode ? ' · ' + esc(r.shiftCode) : ''}${r.isCrossShift ? ' · Clamped to shift start' : ''}</span>
          </div>
        </div>
        <span class="badge ${esc(r.status)}">${esc(r.status)}</span>
        <div class="times">
          <div class="t ${s ? 'in' : 'none'}"><small>Start</small><b>${s || '—'}</b></div>
          <div class="t ${e ? 'out' : 'none'}"><small>End</small><b>${e || '—'}${dayShift(r.startTime, r.endTime)}</b></div>
          <div class="pc">${Number(r.totalMinutes).toFixed(1)}<small>min</small></div>
        </div>
        <span class="go">›</span>
      </article>`;
    }).join('') : '<div class="empty"><big>☕</big>No breaks found for this selection.</div>';
  }

  function renderTypeButtons() {
    $('mType').innerHTML = breakTypes.map(t =>
      `<button type="button" data-id="${t.id}" class="${t.id === selectedTypeId ? 'on' : ''}">${esc(t.name)}</button>`
    ).join('');
  }

  function setStatus(v) {
    selectedStatus = v;
    document.querySelectorAll('#mStatus button').forEach(b => b.classList.toggle('on', b.dataset.v === v));
  }

  function updateDurationPreview() {
    const s = $('mStart').value, e = $('mEnd').value;
    if (!s || !e) { $('mDuration').textContent = '0.00 min'; return; }
    const diff = (new Date(e) - new Date(s)) / 60000;
    $('mDuration').textContent = diff >= 0 ? `${diff.toFixed(2)} min` : 'Invalid range';
  }

  function openSheet(r) {
    current = r;
    selectedTypeId = r.breakTypeId;
    renderTypeButtons();
    $('mAvatar').textContent = r.breakType.slice(0, 2).toUpperCase();
    $('mAvatar').style.setProperty('--av', TYPE_COLORS[r.breakType] || '#4f46e5');
    $('mTitle').textContent = `${r.breakType} Break`;
    $('mMeta').textContent = `${r.empCode} · Shift ${r.shiftDate}${r.shiftCode ? ' (' + r.shiftCode + ')' : ''}${r.isCrossShift ? ' · Clamped from ' + r.originalStartTime.replace('T', ' ') : ''}`;
    $('mStart').value = r.startTime || '';
    $('mEnd').value = r.endTime || '';
    $('mComment').value = r.comment || '';
    setStatus(r.status || 'Closed');
    updateDurationPreview();
    $('modal').showModal();
  }

  /* ---------- events ---------- */
  $('list').onclick = e => {
    const a = e.target.closest('.item');
    if (a) openSheet(items.find(r => r.id === a.dataset.id));
  };
  $('date').onchange = () => { allDays = false; $('allDays').classList.remove('active'); loadBreaks(); };
  $('prev').onclick = () => { allDays = false; $('allDays').classList.remove('active'); $('date').value = shiftDate($('date').value, -1); loadBreaks(); };
  $('next').onclick = () => { allDays = false; $('allDays').classList.remove('active'); $('date').value = shiftDate($('date').value, 1); loadBreaks(); };
  $('today').onclick = () => { allDays = false; $('allDays').classList.remove('active'); $('date').value = new Date().toLocaleDateString('en-CA'); loadBreaks(); };
  $('allDays').onclick = () => {
    allDays = !allDays;
    $('allDays').classList.toggle('active', allDays);
    loadBreaks();
  };
  $('q').oninput = () => { clearTimeout(timer); timer = setTimeout(renderList, 150); };

  $('close').onclick = () => $('modal').close();
  $('modal').addEventListener('click', e => { if (e.target === $('modal')) $('modal').close(); });
  $('mType').onclick = e => {
    const b = e.target.closest('button[data-id]');
    if (b) { selectedTypeId = b.dataset.id; renderTypeButtons(); }
  };
  $('mStatus').onclick = e => {
    const b = e.target.closest('button[data-v]');
    if (b) setStatus(b.dataset.v);
  };
  $('mStart').oninput = updateDurationPreview;
  $('mEnd').oninput = updateDurationPreview;

  $('saveBreak').onclick = guard(async () => {
    const b = $('saveBreak'); busy(b, true);
    try {
      await api('saveBreak', {
        id: current.id,
        breakTypeId: selectedTypeId,
        startTime: $('mStart').value,
        endTime: $('mEnd').value,
        comment: $('mComment').value,
        status: selectedStatus,
      });
      toast('Break saved ✓');
      $('modal').close();
      await loadBreaks();
    } finally { busy(b, false); }
  });

  $('deleteBreak').onclick = guard(async () => {
    if (!confirm('Delete this break from the database?')) return;
    const b = $('deleteBreak'); busy(b, true);
    try {
      await api('deleteBreak', { id: current.id });
      toast('Break deleted');
      $('modal').close();
      await loadBreaks();
    } finally { busy(b, false); }
  });

  loadBreaks();
})();
