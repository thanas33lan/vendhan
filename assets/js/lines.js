/*
 * Product line table shared by the stock forms (purchase return, goods taken by supplier, free goods, wastage, offers).
 *   lineTable({
 *     table:  '#lines'        <table> with an empty <tbody>
 *     search: '#search'       product search box (attachItemSearch from app.js)
 *     rate:   r => number     starting rate for a picked product; omit = no rate column (free goods / wastage)
 *     gst:    true            show a GST % column; the rate (kept before GST) is then shown and typed with GST (gstPrice in app.js)
 *     total:  '#total'        element for the total (qty × rate, + GST when gst is on)
 *     save:   '#save'         button enabled once a line exists
 *     empty:  '#empty'        hint hidden once a line exists
 *     init:   [{id, name, part_number, stock_qty, unit, qty, rate, gst_rate}]   lines already on the form
 *     serials: 'return'       products with "Has serial numbers" get a serial box (assets/js/serials.js); posts serials[]
 *   })
 * Posts item_id[], qty[] and (with a rate) rate[], (with gst) gst[], (with serials) serials[].
 */
function lineTable(o) {
  const $ = s => typeof s === 'string' ? document.querySelector(s) : s;
  const tbody = $(o.table).querySelector('tbody'), search = $(o.search);
  const fmt = n => Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const num = v => parseFloat(v) || 0;
  function calc() {
    let t = 0;
    tbody.querySelectorAll('tr').forEach(tr => {
      if (!o.rate) return;
      let a = num(tr.querySelector('.qty').value) * num(tr.querySelector('.rate').value);
      if (tr._gp) tr._gp();
      if (o.gst) a *= 1 + num(tr.querySelector('.gst').value) / 100;
      tr.querySelector('.amt').textContent = fmt(a); t += a;
    });
    if (o.total) $(o.total).textContent = fmt(t);
    const n = tbody.children.length;
    if (o.save) $(o.save).disabled = !n;
    if (o.empty) $(o.empty).classList.toggle('d-none', n > 0);
  }
  function add(r, init) {
    const have = init ? null : tbody.querySelector('tr[data-item="' + r.id + '"]');
    if (have) { const q = have.querySelector('.qty'); q.value = num(q.value) + 1; q.dispatchEvent(new Event('input')); q.focus(); q.select(); return; }
    const tr = document.createElement('tr');
    tr.dataset.item = r.id;
    const stock = parseFloat(r.stock_qty);
    tr.innerHTML = `<td><input type="hidden" name="item_id[]" value="${r.id}"><div class="fw-semibold">${escHtml(r.name)}</div>
        <div class="small text-muted">${escHtml(r.part_number || '')}${r.brand ? ' · ' + escHtml(r.brand) : ''}</div>
        ${o.serials ? '<input type="hidden" class="sn" name="serials[]"><div class="sn-host"></div>' : ''}</td>
      <td class="num text-muted">${isNaN(stock) ? '' : escHtml(String(stock))} <small>${escHtml(r.unit || '')}</small></td>
      <td><input class="form-control form-control-sm num qty" name="qty[]" value="${init ? +init.qty : 1}" inputmode="decimal" required></td>
      ${o.rate ? `<td><input class="form-control form-control-sm num rate" name="rate[]" value="${init ? +init.rate : o.rate(r)}" inputmode="decimal"></td>` : ''}
      ${o.gst ? `<td><input class="form-control form-control-sm num gst" name="gst[]" value="${init && init.gst_rate !== undefined ? +init.gst_rate : num(r.gst_rate)}" inputmode="decimal"></td>` : ''}
      ${o.rate ? '<td class="num amt">0.00</td>' : ''}
      <td><button type="button" class="btn btn-sm btn-icon btn-outline-danger" title="Remove"><i class="bi bi-x-lg"></i></button></td>`;
    tr.querySelector('button').onclick = () => { tr.remove(); calc(); search && search.focus(); };
    tr.querySelectorAll('input.num').forEach(i => i.addEventListener('input', calc));
    if (o.rate && o.gst) tr._gp = gstPrice(tr.querySelector('.rate'), tr.querySelector('.gst'), { both: true });
    tbody.appendChild(tr);
    if (o.serials && (+r.has_serial === 1 || window.SN_ALL) && window.SerialBox) {   // battery …: which units (serial numbers)
      const sn = tr.querySelector('.sn'), q = tr.querySelector('.qty');
      const box = SerialBox(tr.querySelector('.sn-host'), { mode: o.serials, itemId: r.id, must: +r.has_serial === 1, name: () => r.name, value: '', qty: () => q.value, onChange: t => { sn.value = t; } });
      q.addEventListener('input', () => box.refresh());
    }
    calc();
    if (init) return;
    const q = tr.querySelector('.qty'); q.focus(); q.select();
  }
  (o.init || []).forEach(l => add(l, l));
  if (search) {
    attachItemSearch(search, r => { search.value = ''; add(r); }, { quickAdd: false });
    // Enter in a qty / rate box goes back to the product search instead of saving half-filled
    search.form && search.form.addEventListener('keydown', ev => {
      if (ev.key === 'Enter' && ev.target.matches('tbody input')) { ev.preventDefault(); search.focus(); }
    });
  }
  calc();
  return { add, calc };
}
