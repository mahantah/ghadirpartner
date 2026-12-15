/* GP_LEDGER_EOD_FREEZE_V1_20261025 */
(function () {
  'use strict';
  if (window.__gpLedgerEodFreezeV1) return;
  window.__gpLedgerEodFreezeV1 = true;

  function pad(n) { return String(n).padStart(2, '0'); }

  function todayJalali() {
    var y, m, d;
    try {
      var parts = new Intl.DateTimeFormat('en-US', { timeZone: 'Asia/Tehran', year: 'numeric', month: 'numeric', day: 'numeric' }).formatToParts(new Date());
      var map = {};
      parts.forEach(function (p) { map[p.type] = p.value; });
      y = +map.year; m = +map.month; d = +map.day;
    } catch (e) {
      var now = new Date();
      y = now.getFullYear(); m = now.getMonth() + 1; d = now.getDate();
    }
    var j = (typeof g2j === 'function') ? g2j(y, m, d) : [y, m, d];
    return j[0] + '/' + pad(j[1]) + '/' + pad(j[2]);
  }

  function movementJalali(mv) {
    if (!mv) return '';
    if (mv.jdate) return String(mv.jdate);
    try {
      if (typeof jalaliDate === 'function') return String(jalaliDate(mv.created_at || '') || '');
    } catch (e) {}
    return '';
  }

  function currentQty(state, wid, product) {
    var cur = (state && state.current && (state.current[wid] || state.current[String(wid)])) || {};
    return Number(cur[product] || 0);
  }

  function movementDelta(mv, wid) {
    var q = 0;
    if (Number(mv.to_warehouse_id) === Number(wid)) q += Number(mv.qty) || 0;
    if (Number(mv.from_warehouse_id) === Number(wid)) q -= Number(mv.qty) || 0;
    return q;
  }

  /**
   * Reconstruct the closing balance from the same family keys as the live grid.
   * A browser's last observation is not an authoritative closing balance.
   */
  function stockOnJalaliDay(state, wid, product, jday, today) {
    if (typeof window.gpWarehouseLedgerRows === 'function' &&
        typeof window.gpWarehouseStockOnJalaliDayKeys === 'function') {
      var row = window.gpWarehouseLedgerRows(state, Number(wid)).find(function (entry) {
        return entry.product === product || entry.keys.indexOf(product) !== -1;
      });
      if (row) {
        return window.gpWarehouseStockOnJalaliDayKeys(state, Number(wid), row.keys, jday, today);
      }
    }
    var q = currentQty(state, wid, product);
    (state.movements || []).forEach(function (mv) {
      if (String(mv.product || '') !== String(product || '')) return;
      var md = movementJalali(mv);
      if (md && md > jday && md <= today) q -= movementDelta(mv, wid);
    });
    return q;
  }

  window.gpLedgerStockOnJalaliDay = stockOnJalaliDay;
  window.gpLedgerTodayJalali = todayJalali;

  function rewriteGrid() {
    var state = window.WAREHOUSE_LEDGER_DATA || window.WAREHOUSE_STATE;
    window.WAREHOUSE_STATE = state || window.WAREHOUSE_STATE;
    var wrap = document.getElementById('warehouseLedgerWrap');
    if (!state || !wrap) return;
    // Never overwrite grouped rows with single-SKU counts before the family helper loads.
    if (typeof window.gpWarehouseLedgerRows !== 'function' ||
        typeof window.gpWarehouseStockOnJalaliDayKeys !== 'function') return;
    var table = wrap.querySelector('table');
    if (!table) return;
    var monthEl = document.getElementById('warehouseLedgerMonth');
    var raw = String(monthEl && monthEl.value || '');
    var match = raw.match(/^(\d{4})\/(\d{1,2})$/);
    if (!match) return;
    var jy = +match[1], jm = +match[2];
    var days = (typeof whMonthDays === 'function') ? whMonthDays(jy, jm) : 31;
    var today = todayJalali();
    var wid = Number(window.WAREHOUSE_LEDGER_ID || window.WAREHOUSE_SELECTED || 1);
    var rows = new Map(window.gpWarehouseLedgerRows(state, wid).map(function (row) {
      return [row.product, row.keys];
    }));
    table.querySelectorAll('tbody tr').forEach(function (tr) {
      var nameCell = tr.querySelector('.model-cell, .model-col') || tr.cells[0];
      var product = String(nameCell && nameCell.textContent || '').trim();
      var keys = rows.get(product);
      if (!keys) return;
      var cells = tr.querySelectorAll('td');
      for (var day = 1; day <= days; day++) {
        var td = cells[day];
        if (!td) continue;
        var jdate = jy + '/' + pad(jm) + '/' + pad(day);
        if (jdate > today) {
          td.textContent = '';
          td.classList.add('future-cell');
          continue;
        }
        if (td.classList.contains('before-activation')) continue;
        var val = window.gpWarehouseStockOnJalaliDayKeys(state, wid, keys, jdate, today);
        td.textContent = Number(val).toLocaleString('fa-IR');
        td.classList.toggle('today-cell', jdate === today);
        td.classList.toggle('zero', val === 0);
      }
    });
  }

  function wrapRender() {
    var cur = window.renderWarehouseLedger;
    if (typeof cur !== 'function' || cur.__gpEodFreeze) return;
    var wrapped = function () {
      var result = cur.apply(this, arguments);
      try { rewriteGrid(); } catch (e) {}
      return result;
    };
    wrapped.__gpEodFreeze = true;
    wrapped.__gpDailyGrouped = cur.__gpDailyGrouped;
    window.renderWarehouseLedger = wrapped;
  }

  wrapRender();
  setTimeout(wrapRender, 400);
  setTimeout(function () { wrapRender(); try { rewriteGrid(); } catch (e) {} }, 1200);
})();
