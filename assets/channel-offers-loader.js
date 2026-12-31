// The catalog is a lexical binding, not a window property.
function gpProductList(payload) {
  if (typeof payload === 'string') {
    try { payload = JSON.parse(payload); } catch (_) { payload = null; }
  }
  const rows = Array.isArray(payload) ? payload : payload?.products ?? payload?.items;
  if (!Array.isArray(rows) || rows.some(row => !row || typeof row.name !== 'string')) {
    throw new Error('فهرست محصولات دریافت نشد. دوباره تلاش کنید.');
  }
  return rows;
}

let gpOfferRequest = null;
let gpLastChannelLoad = -Infinity;

function loadPortalOffers(source) {
  if (gpOfferRequest) return gpOfferRequest;
  if (source === 'channel' && performance.now() - gpLastChannelLoad < 5000) return Promise.resolve();
  gpOfferRequest = Promise.resolve().then(async () => {
    const host = $('portalOffers');
    const select = $('offerProduct');
    if (!host || !select) return;
    const selected = select.value;
    try {
      const [products, offers] = await Promise.all([req('/api/catalog'), req('/api/offers')]);
      const catalog = gpProductList(products);
      if (!Array.isArray(offers)) throw new Error('offers');
      PORTAL_OFFERS = offers;
      gpRenderChannelOffers(catalog);
      if (selected && Array.from(select.options).some(o => o.value === selected)) select.value = selected;
    } catch (error) {
      const message = document.createElement('div');
      message.setAttribute('role', 'alert');
      message.textContent = 'دریافت محصولات و طرح‌های فروش انجام نشد. ';
      const retry = document.createElement('button');
      retry.type = 'button';
      retry.className = 'btnlight';
      retry.textContent = 'تلاش دوباره';
      retry.onclick = () => loadPortalOffers('retry');
      message.appendChild(retry);
      host.replaceChildren(message);
    }
  }).finally(() => {
    gpLastChannelLoad = performance.now();
    gpOfferRequest = null;
  });
  return gpOfferRequest;
}
