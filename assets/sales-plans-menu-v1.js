/* GP_SALES_PLANS_MENU_V1_20261025 */
(function () {
  'use strict';
  if (window.__gpSalesPlansMenuV1) return;
  window.__gpSalesPlansMenuV1 = true;

  var STYLE_ID = 'gp-sales-plans-menu-v1-css';

  function $(id) { return document.getElementById(id); }

  function esc(s) {
    if (typeof window.esc === 'function') return window.esc(s);
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (m) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m];
    });
  }

  function fold(s) {
    return String(s || '').replace(/ي/g, 'ی').replace(/ك/g, 'ک').replace(/[\u200c\s]+/g, ' ').trim().toLowerCase();
  }

  function liveCustomers() {
    var list = [];
    try { if (typeof CUST !== 'undefined' && Array.isArray(CUST)) list = CUST; } catch (e) {}
    if (!list.length && Array.isArray(window.CUST)) list = window.CUST;
    return list.filter(function (c) { return c && !c.deleted; });
  }

  function ensureStyle() {
    if ($(STYLE_ID)) return;
    var css = document.createElement('style');
    css.id = STYLE_ID;
    css.textContent =
      '#gpKartablTools{display:none!important}' +
      '#customers .gp-plan-pick{display:none!important}' +
      '#customers table thead th:empty:first-child{display:none!important}' +
      '#customers table tbody td:has(.gp-plan-pick){display:none!important}' +
      '#gpPlanPickList{max-height:280px;overflow:auto;border:1px solid #e5ebf2;border-radius:12px;padding:8px;background:#fff;margin-top:8px}' +
      '#gpPlanPickList label{display:flex;align-items:center;gap:8px;padding:7px 8px;border-radius:8px}' +
      '#gpPlanPickList label:hover{background:#f4f7fb}' +
      '#gpPlanPageMsg{margin-top:8px}';
    document.head.appendChild(css);
  }

  function grantTab() {
    if (window.TAB_ACCESS) {
      window.TAB_ACCESS.salesPlans = window.TAB_ACCESS.salesPlans || window.TAB_ACCESS.customers || ['sales', 'admin'];
    }
    if (typeof window.canViewTab === 'function' && !window.canViewTab.__gpPlans1) {
      var base = window.canViewTab;
      window.canViewTab = function (tab) {
        if (tab === 'salesPlans') return base('customers') || base('salesPlans');
        return base(tab);
      };
      window.canViewTab.__gpPlans1 = true;
    }
  }

  function customersSub() {
    return document.querySelector('#gpCustomers .nav-submenu') ||
      document.querySelector('#gpCustomers-items') ||
      ($('gpNavReps') && $('gpNavReps').parentNode);
  }

  function installNav() {
    var sub = customersSub();
    if (!sub) return;
    var btn = $('gpNavPlans');
    if (!btn) {
      var sample = $('gpNavReps') || $('gpNavKartabl') || sub.querySelector('[data-tab]');
      btn = document.createElement(sample && sample.tagName === 'A' ? 'a' : 'button');
      btn.id = 'gpNavPlans';
      btn.type = sample && sample.tagName === 'A' ? undefined : 'button';
      if (sample && sample.className) btn.className = sample.className;
      btn.innerHTML = sample && sample.querySelector('.gp-menu-text')
        ? '<span class="gp-menu-text">اعمال طرح جدید</span>'
        : 'اعمال طرح جدید';
    }
    btn.setAttribute('data-tab', 'salesPlans');
    btn.textContent = btn.querySelector('.gp-menu-text') ? btn.textContent : 'اعمال طرح جدید';
    if (btn.querySelector('.gp-menu-text')) btn.querySelector('.gp-menu-text').textContent = 'اعمال طرح جدید';
    btn.hidden = false;
    btn.classList.remove('hidden');
    btn.style.display = '';
    if (btn.parentNode !== sub) sub.appendChild(btn);
    else if (sub.lastElementChild !== btn) sub.appendChild(btn);
  }

  function ensurePage() {
    var sec = $('salesPlans');
    if (!sec) {
      sec = document.createElement('section');
      sec.id = 'salesPlans';
      sec.className = 'tab hidden';
      var after = $('salesReps') || $('customers') || document.querySelector('.wrap');
      if (after && after.parentNode) after.parentNode.insertBefore(sec, after.nextSibling);
      else document.body.appendChild(sec);
    }
    if (sec.dataset.gpReady === '1') return sec;
    sec.dataset.gpReady = '1';
    sec.innerHTML =
      '<div class="card">' +
        '<h3>اعمال طرح جدید</h3>' +
        '<div class="small">طرح را برای همه مشتریان یا فقط مشتری‌های دلخواه بسازید و اعمال کنید.</div>' +
        '<div class="mutedbox" style="margin-top:12px">' +
          '<label><input type="radio" name="gpPlanAud" value="all" style="width:auto" checked> همه مشتریان</label>' +
          '<label style="margin-right:16px"><input type="radio" name="gpPlanAud" value="selected" style="width:auto"> مشتری‌های دلخواه</label>' +
        '</div>' +
        '<div id="gpPlanPickWrap" class="hidden" style="margin-top:10px">' +
          '<input id="gpPlanCustSearch" placeholder="جستجوی مشتری برای انتخاب">' +
          '<div id="gpPlanPickList"></div>' +
        '</div>' +
        '<div class="grid" style="margin-top:12px">' +
          '<label>انتخاب طرح' + '<select id="gpPlanExisting"><option value="">طرح تازه بساز</option></select>' + '</label>' +
          '<label>عنوان طرح' + '<input id="gpPlanTitle" placeholder="عنوان طرح یا تخفیف">' + '</label>' +
          '<label>برچسب' + '<input id="gpPlanBadge" placeholder="برچسب، مثال: فروش ویژه">' + '</label>' +
          window.gpOfferPlanEditor.markup('gpPlan') +
        '</div>' +
        '<textarea id="gpPlanDesc" style="width:100%;margin-top:8px" placeholder="توضیح طرح"></textarea>' +
        '<div class="toolbar" style="margin-top:10px">' +
          '<button type="button" id="gpPlanSubmit" onclick="gpSavePlanPage()">اعمال طرح</button>' +
          '<button class="btnlight" type="button" onclick="gpClearPlanPage()">فرم تازه</button>' +
        '</div>' +
        '<div id="gpPlanPageMsg" role="status" aria-live="polite" class="small"></div>' +
      '</div>' +
      '<div class="card">' +
        '<h3>طرح‌های ثبت‌شده</h3><button id="gpPlanRefresh" type="button" class="btnlight">به‌روزرسانی فهرست</button><div id="gpPlanLoadError" role="alert"></div>' +
        '<div class="tablewrap"><table><thead><tr><th>عنوان</th><th>مخاطب</th><th>تخفیف</th><th>وضعیت</th><th>عملیات</th></tr></thead>' +
        '<tbody id="gpPlanTable"></tbody></table></div>' +
      '</div>';
    $('gpPlanRefresh').addEventListener('click', refreshPlans);
    void window.gpOfferPlanEditor.mount('gpPlan');
    if ($('gpPlanCustSearch')) $('gpPlanCustSearch').addEventListener('input', paintPickList);
    [].forEach.call(sec.querySelectorAll('input[name="gpPlanAud"]'), function (r) {
      r.addEventListener('change', syncAudience);
    });
    if ($('gpPlanExisting')) $('gpPlanExisting').addEventListener('change', fillFromExisting);
    return sec;
  }

  function syncAudience() {
    var on = document.querySelector('#salesPlans input[name="gpPlanAud"]:checked');
    var wrap = $('gpPlanPickWrap');
    if (wrap) wrap.classList.toggle('hidden', !on || on.value !== 'selected');
    if (on && on.value === 'selected') paintPickList();
  }

  function paintPickList() {
    var box = $('gpPlanPickList');
    if (!box) return;
    var q = fold($('gpPlanCustSearch') && $('gpPlanCustSearch').value);
    var rows = liveCustomers().filter(function (c) {
      if (!q) return true;
      return fold([c.code, c.name, c.company, c.mobile].join(' ')).indexOf(q) >= 0;
    }).slice(0, 80);
    var keep = {};
    [].forEach.call(document.querySelectorAll('#gpPlanPickList input:checked'), function (el) {
      keep[el.value] = true;
    });
    if (!rows.length) {
      box.innerHTML = '<div class="small" style="padding:12px;text-align:center">مشتری‌ای پیدا نشد</div>';
      return;
    }
    box.innerHTML = rows.map(function (c) {
      return '<label><input type="checkbox" value="' + c.id + '" style="width:auto"' +
        (keep[c.id] ? ' checked' : '') + '> <span><b>' + esc(c.name || '-') + '</b> — ' +
        esc([c.code, c.company, c.mobile].filter(Boolean).join(' | ') || 'بدون کد') + '</span></label>';
    }).join('');
  }

  var plans = [];
  var saving = false;
  var revision = 0;

  async function refreshPlans() {
    var requestId = ++revision;
    var errorBox = $('gpPlanLoadError');
    var refresh = $('gpPlanRefresh');
    if (refresh) refresh.disabled = true;
    if (errorBox) errorBox.textContent = '';
    try {
      var rows = await req('/api/offers', {cache:'no-store'});
      if (requestId !== revision) return;
      if (!Array.isArray(rows)) throw new Error('Invalid offers');
      plans = rows;
      window.PORTAL_OFFERS = rows;
      if (typeof PORTAL_OFFERS !== 'undefined') PORTAL_OFFERS = rows;
      fillOfferSelect($('gpPlanExisting') && $('gpPlanExisting').value);
      paintTable();
    } catch (error) {
      if (requestId === revision && errorBox) {
        errorBox.textContent = 'فهرست طرح‌ها به‌روز نشد. «به‌روزرسانی فهرست» را بزنید.';
      }
    } finally {
      if (requestId === revision && refresh) refresh.disabled = false;
    }
  }

  function fillOfferSelect(keep) {
    var sel = $('gpPlanExisting');
    if (!sel) return;
    var rows = plans;
    sel.innerHTML = '<option value="">طرح تازه بساز</option>' + rows.map(function (o) {
      return '<option value="' + o.id + '"' + (String(o.id) === String(keep) ? ' selected' : '') + '>' +
        esc(o.title || 'طرح') + '</option>';
    }).join('');
  }

  function fillFromExisting() {
    var id = $('gpPlanExisting') && +$('gpPlanExisting').value;
    var o = (plans).filter(function (x) { return +x.id === id; })[0];
    if (!o) { window.gpOfferPlanEditor.fill('gpPlan', {}); return; }
    if ($('gpPlanTitle')) $('gpPlanTitle').value = o.title || '';
    if ($('gpPlanBadge')) $('gpPlanBadge').value = o.badge || '';
    if ($('gpPlanDesc')) $('gpPlanDesc').value = o.description || '';
    if ($('gpPlanDiscount')) $('gpPlanDiscount').value = o.discount_value || '';
    window.gpOfferPlanEditor.fill('gpPlan', o);
    var aud = (o.audience || 'all') === 'selected' ? 'selected' : 'all';
    [].forEach.call(document.querySelectorAll('#salesPlans input[name="gpPlanAud"]'), function (r) {
      r.checked = r.value === aud;
    });
    syncAudience();
    if (aud === 'selected') {
      var ids = (o.customer_ids || []).map(Number);
      paintPickList();
      [].forEach.call(document.querySelectorAll('#gpPlanPickList input'), function (el) {
        el.checked = ids.indexOf(+el.value) >= 0;
      });
    }
  }

  function audienceText(o) {
    if ((o.audience || 'all') === 'all') return 'همه مشتریان';
    var n = (o.customer_ids || []).length;
    return n ? n.toLocaleString('fa-IR') + ' مشتری منتخب' : 'مشتری منتخب';
  }

  function paintTable() {
    var body = $('gpPlanTable');
    if (!body) return;
    var rows = plans;
    if (!rows.length) {
      body.innerHTML = '<tr><td colspan="5"><div class="small" style="text-align:center;padding:24px">طرحی ثبت نشده است.</div></td></tr>';
      return;
    }
    body.innerHTML = rows.map(function (o) {
      var threshold = Number(o.quantity_above || 0);
      var info = threshold ? 'بیش از ' + threshold.toLocaleString('fa-IR') + ' دستگاه' : 'بدون شرط تعداد';
      var report = typeof has === 'function' && (has('admin') || has('finance') || has('sales'))
        ? '<button type="button" class="btnlight" onclick="gpPlanReport(' + Number(o.id) + ')">گزارش استفاده</button>' : '';
      return '<tr><td><b>' + esc(o.title || '-') + '</b><div class="small">' + esc(o.description || '') +
        '</div></td><td>' + esc(audienceText(o)) + '</td><td>' + esc(o.discount_value || o.badge || '-') + '<div class="small">' + info + '</div>' + report +
        '</td><td>' + (o.active ? 'فعال' : 'غیرفعال') + '</td><td>' +
        '<button class="btnlight" type="button" onclick="gpEditPlanPage(' + o.id + ')">ویرایش</button> <button class="btnlight gp-offer-delete" type="button" onclick="window.gpOfferPlanEditor.remove(' + o.id + ')">حذف</button></td></tr>';
    }).join('');
  }

  window.gpPlanReport = async function (id) {
    var plan = plans.find(function (row) { return Number(row.id) === id; });
    if (!plan) return;
    var dialog = document.createElement('dialog');
    dialog.dir = 'rtl';
    dialog.style.cssText = 'width:min(94vw,680px);max-height:80vh;overflow:auto;border:0;border-radius:18px;padding:20px;color:inherit';
    var close = document.createElement('button');
    close.type = 'button';
    close.className = 'btnlight';
    close.textContent = 'بستن';
    close.onclick = function () { dialog.close(); };
    dialog.onclose = function () { dialog.remove(); };
    var title = document.createElement('h3');
    title.textContent = 'گزارش استفاده از «' + plan.title + '»';
    var content = document.createElement('div');
    content.textContent = 'در حال دریافت گزارش…';
    dialog.append(close, title, content);
    document.body.appendChild(dialog);
    dialog.showModal();
    try {
      var result = await req('/api/offers?usage_offer_id=' + id, {cache:'no-store'});
      if (!Array.isArray(result.usages)) throw new Error();
      var digits = function (value) { return String(value).replace(/[0-9]/g, function (c) { return '۰۱۲۳۴۵۶۷۸۹'[+c]; }); };
      content.innerHTML = result.usages.length ? '<p>' + digits(result.usages.length) + ' بار استفاده</p><div class="tablewrap"><table><thead><tr><th>مشتری</th><th>کاربر ثبت‌کننده</th><th>تاریخ و ساعت استفاده</th><th>سفارش</th></tr></thead><tbody>' +
        result.usages.map(function (row) {
          var date = row.at && typeof jalaliDateTime === 'function' ? jalaliDateTime(row.at) : row.at;
          return '<tr><td>' + esc(row.customer || 'مشتری') + ' · ' + digits(Number(row.customer_id)) + '</td><td><bdi>' + esc(row.username || '—') + '</bdi></td><td><bdi>' + esc(digits(date || '—')) + '</bdi></td><td><bdi>' + esc(digits(row.number || '—')) + '</bdi></td></tr>';
        }).join('') + '</tbody></table></div>' : 'هنوز کسی از این طرح استفاده نکرده است.';
    } catch (error) {
      content.textContent = 'گزارش دریافت نشد. دسترسی و اتصال را بررسی کنید.';
    }
  };

  window.gpEditPlanPage = function (id) {
    if ($('gpPlanExisting')) $('gpPlanExisting').value = String(id);
    fillFromExisting();
    var form = $('salesPlans') && $('salesPlans').querySelector('.card');
    if (form) try { form.scrollIntoView({ behavior: 'smooth', block: 'start' }); } catch (e) {}
  };

  window.gpClearPlanPage = function () {
    ['gpPlanTitle', 'gpPlanBadge', 'gpPlanDiscount', 'gpPlanDesc', 'gpPlanCustSearch'].forEach(function (id) {
      if ($(id)) $(id).value = '';
    });
    if ($('gpPlanExisting')) $('gpPlanExisting').value = '';
    window.gpOfferPlanEditor.fill('gpPlan', {});
    [].forEach.call(document.querySelectorAll('#salesPlans input[name="gpPlanAud"]'), function (r) {
      r.checked = r.value === 'all';
    });
    syncAudience();
    if ($('gpPlanPageMsg')) $('gpPlanPageMsg').textContent = '';
  };

  window.gpSavePlanPage = async function () {
    if (saving) return;
    saving = true;
    var submit = $('gpPlanSubmit');
    if (submit) submit.disabled = true;
    var msg = $('gpPlanPageMsg');
    if (msg) { msg.className = 'small'; msg.textContent = 'در حال ثبت طرح…'; }
    var saved = false;
    try {
      var aud = (document.querySelector('#salesPlans input[name="gpPlanAud"]:checked') || {}).value || 'all';
      var ids = [].map.call(document.querySelectorAll('#gpPlanPickList input:checked'), function (el) { return +el.value; }).filter(Boolean);
      if (aud === 'selected' && !ids.length) throw new Error('حداقل یک مشتری را انتخاب کنید');
      var existing = $('gpPlanExisting') && +$('gpPlanExisting').value;
      var offers = plans;
      var src = existing ? offers.filter(function (o) { return +o.id === existing; })[0] : null;
      var title = ($('gpPlanTitle') && $('gpPlanTitle').value.trim()) || (src && src.title) || '';
      if (!title) throw new Error('عنوان طرح را بنویسید');
      await req('/api/offers/save', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          id: existing || 0,
          title: title,
          badge: ($('gpPlanBadge') && $('gpPlanBadge').value) || (src && src.badge) || 'طرح ویژه',
          description: ($('gpPlanDesc') && $('gpPlanDesc').value) || (src && src.description) || '',


          active: true,
          audience: aud === 'selected' ? 'selected' : 'all',
          customer_ids: aud === 'selected' ? ids : [],
          ...window.gpOfferPlanEditor.read('gpPlan', src || {})
        })
      });
      saved = true;
      window.gpClearPlanPage();
      if (msg) { msg.className = 'ok'; msg.textContent = 'طرح «' + title + '» با موفقیت ذخیره شد.'; }
      await refreshPlans();
    } catch (e) {
      var message = saved ? 'طرح ذخیره شد. فهرست را به‌روزرسانی کنید.' :
        (e.message && !/<[a-z!]/i.test(e.message) ? e.message : 'ذخیره طرح تأیید نشد. ابتدا فهرست را به‌روزرسانی کنید.');
      if (msg) { msg.className = 'msg'; msg.textContent = message; }
      else alert(message);
      if (saved) await refreshPlans();
    } finally {
      saving = false;
      if (submit) submit.disabled = false;
    }
  };

  async function renderPage() {
    ensurePage();
    syncAudience();
    await refreshPlans();
  }

  function openPlans(ev) {
    if (ev) {
      ev.preventDefault();
      ev.stopPropagation();
      if (ev.stopImmediatePropagation) ev.stopImmediatePropagation();
    }
    ensurePage();
    if (typeof show === 'function') show('salesPlans');
    renderPage();
    if (typeof setSidebar === 'function') setSidebar(false);
  }

  function wrapShow() {
    if (typeof window.show === 'function' && !window.show.__gpPlans1) {
      var base = window.show;
      window.show = function (t) {
        if (t === 'salesPlans') ensurePage();
        var out = base.apply(this, arguments);
        try {
          var btn = $('gpNavPlans');
          if (btn) btn.classList.toggle('active', t === 'salesPlans');
          var cg = $('gpCustomers');
          if (cg && t === 'salesPlans') cg.classList.add('has-active', 'open');
          if (t === 'salesPlans') renderPage();
        } catch (e) {}
        return out;
      };
      window.show.__gpPlans1 = true;
    }
    if (!document.__gpPlansClick) {
      document.__gpPlansClick = true;
      document.addEventListener('click', function (ev) {
        var t = ev.target && ev.target.closest && ev.target.closest('#gpNavPlans');
        if (!t) return;
        openPlans(ev);
      }, true);
    }
  }

  function apply() {
    try { ensureStyle(); } catch (e) {}
    try { grantTab(); } catch (e) {}
    try { installNav(); } catch (e) {}
    try { ensurePage(); } catch (e) {}
    try { wrapShow(); } catch (e) {}
    var tools = $('gpKartablTools');
    if (tools) tools.style.display = 'none';
  }

  apply();
  [220, 800, 1800, 3200].forEach(function (ms) { setTimeout(apply, ms); });
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { setTimeout(apply, 60); });
  }
})();
