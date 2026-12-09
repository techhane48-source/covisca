/*!
 * covisca — hesap motoru.
 * Model: melontik'in sade "Komisyon hesapla" ekranı + resmî Trendyol/Hepsiburada
 * kuralları. Kullanıcıya yalnızca birkaç alan sorulur; hizmet bedeli, stopaj ve
 * ödeme hizmet bedeli arka planda sabit varsayılanlarla işlenir.
 *
 *   Net kâr = Satış − Alış − Komisyon − Hizmet bedeli − Kargo − Net KDV − Stopaj
 *           − (varsa) Ödeme hizmet bedeli − (mikro ihracatta) Uluslararası hizmet bedeli
 *
 *   Komisyon = oran × KDV DAHİL satış fiyatı
 *   Stopaj   = %1 × KDV HARİÇ satış fiyatı
 *   Net KDV  = Satış KDV − (Alış + Komisyon + Kargo + Hizmet + Ödeme B.) KDV'si
 *              → negatife düşerse SIFIR kabul edilir.
 *
 *   Aynı gün kargo   → platform hizmet bedeli 13,19 → 5,99 TL (Bugün Kargoda).
 *   Mikro ihracat    → satış KDV %0, platform hizmet bedeli 0, ürün başına
 *                      KDV dahil %6 uluslararası hizmet bedeli eklenir.
 */
(function (global) {
  'use strict';

  /* ------------------------------------------------------------------ */
  /* Yardımcılar                                                        */
  /* ------------------------------------------------------------------ */

  function round2(x) {
    if (!Number.isFinite(x)) return 0;
    const sign = x < 0 ? -1 : 1;
    const shifted = Math.abs(x) * 100;
    return (sign * Math.round(shifted + 1e-9)) / 100;
  }

  function parseNum(raw) {
    if (raw === null || raw === undefined) return 0;
    let v = String(raw).trim()
      .replace(/[₺\u20BA%]/g, '')
      .replace(/\u00A0|\u202F|\s/g, '');
    if (v === '' || v === '-' || v === ',') return 0;
    if (v.indexOf(',') !== -1) {
      v = v.split('.').join('').replace(',', '.');
    }
    const n = parseFloat(v);
    return Number.isFinite(n) ? n : 0;
  }

  function formatNumber(x) {
    const rounded = round2(x);
    const neg = rounded < 0;
    const fixed = Math.abs(rounded).toFixed(2);
    const parts = fixed.split('.');
    const int = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    return (neg ? '-' : '') + int + ',' + parts[1];
  }

  function formatTL(x) { return formatNumber(x); }
  function formatPct(x) { return formatNumber(x); }

  /* ------------------------------------------------------------------ */
  /* Kategori → komisyon oranı (temsilî; elle düzeltilebilir)            */
  /* ------------------------------------------------------------------ */

  const CATEGORIES = [
    { id: 'aksesuar',  name: 'Cep Telefonu Aksesuarı (Kılıf)', tyr: 22, hb: 15 },
    { id: 'kadin',     name: 'Kadın Giyim',                     tyr: 20, hb: 18 },
    { id: 'erkek',     name: 'Erkek Giyim',                     tyr: 18, hb: 15 },
    { id: 'ayakkabi',  name: 'Ayakkabı',                        tyr: 20, hb: 18 },
    { id: 'kozmetik',  name: 'Kozmetik & Kişisel Bakım',        tyr: 15, hb: 15 },
    { id: 'elektronik',name: 'Elektronik',                      tyr: 12, hb: 12 },
    { id: 'ev',        name: 'Ev & Mutfak',                     tyr: 18, hb: 15 },
    { id: 'tekstil',   name: 'Ev Tekstili',                     tyr: 18, hb: 15 },
    { id: 'taki',      name: 'Takı & Aksesuar',                 tyr: 20, hb: 15 },
    { id: 'bebek',     name: 'Anne & Bebek',                    tyr: 18, hb: 15 },
    { id: 'spor',      name: 'Spor & Outdoor',                  tyr: 18, hb: 15 },
    { id: 'gida',      name: 'Kahve & Gıda',                    tyr: 15, hb: 12 },
    { id: 'kitap',     name: 'Kitap & Kırtasiye',               tyr: 15, hb: 12 },
    { id: 'canta',     name: 'Çanta & Cüzdan',                  tyr: 18, hb: 15 },
    { id: 'oto',       name: 'Otomotiv Aksesuar',               tyr: 15, hb: 12 }
  ];

  function categoryById(id) {
    for (let i = 0; i < CATEGORIES.length; i++) if (CATEGORIES[i].id === id) return CATEGORIES[i];
    return null;
  }

  function rateForCategory(id, marketplace) {
    const c = categoryById(id);
    if (!c) return null;
    return marketplace === 'hepsiburada' ? c.hb : c.tyr;
  }

  /* ------------------------------------------------------------------ */
  /* Çekirdek                                                            */
  /* ------------------------------------------------------------------ */

  /**
   * Tek ürün/sipariş için tam net kâr hesabı.
   * @param {object} inp
   *   marketplace: 'trendyol' | 'hepsiburada'
   *   price, cost, commissionRate, shipping, shippingPayer
   *   vatRate (%)  — tek KDV oranı (satış ve alış için)
   *   microExport: bool
   *   sameDay: bool
   */
  function compute(inp) {
    const marketplace = inp.marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    const price = inp.price;
    const cost = inp.cost;
    const rate = inp.commissionRate;
    const vatRate = inp.vatRate;
    const microExport = !!inp.microExport && marketplace === 'trendyol';
    const sameDay = !!inp.sameDay;

    /* Mikro ihracat: satış KDV'si %0 (ihracat istisnası). Alış KDV'si yine girilen oran. */
    const saleVatRate = microExport ? 0 : vatRate;
    const costVatRate = vatRate;

    const cargo = inp.shippingPayer === 'buyer' ? 0 : inp.shipping;

    /* Platform hizmet bedeli (kullanıcıya sorulmaz, sabit): */
    let serviceFee;
    if (microExport) serviceFee = 0;                 // mikro ihracatta platform bedeli yok
    else if (sameDay && marketplace === 'trendyol') serviceFee = 5.99;  // Bugün Kargoda
    else if (marketplace === 'trendyol') serviceFee = 13.19;
    else serviceFee = 0;                             // Hepsiburada: standart 0 (hızlı kargoda kesilmez)

    /* Uluslararası hizmet bedeli (mikro ihracatta ürün başına KDV dahil %6): */
    const internationalFee = microExport ? price * 6 / 100 : 0;

    /* Ödeme hizmet bedeli (yalnız HB, %0.8): */
    const paymentFeeRate = marketplace === 'hepsiburada' ? 0.8 : 0;

    const commission = price * rate / 100;

    const saleVat = saleVatRate > 0 ? price * saleVatRate / (100 + saleVatRate) : 0;
    const costVat = costVatRate > 0 ? cost * costVatRate / (100 + costVatRate) : 0;
    const commissionVat = commission * 20 / 120;
    const cargoVat = cargo * 20 / 120;
    const serviceVat = serviceFee * 20 / 120;

    let paymentFee = 0;
    if (paymentFeeRate > 0) {
      const base = paymentFeeRate / 100 * (price / (1 + saleVatRate / 100));
      paymentFee = base * 1.20;
    }
    const paymentFeeVat = paymentFee * 20 / 120;
    const internationalFeeVat = internationalFee * 20 / 120;

    const rawNetKdv = saleVat - costVat - commissionVat - cargoVat - serviceVat - paymentFeeVat - internationalFeeVat;
    const netKdv = rawNetKdv < 0 ? 0 : rawNetKdv;

    const stopaj = 1 / 100 * (price / (1 + saleVatRate / 100));

    const profit = price - cost - commission - serviceFee - paymentFee - internationalFee - cargo - netKdv - stopaj;
    const margin = price > 0 ? profit / price * 100 : 0;
    const ratio = cost > 0 ? profit / cost * 100 : 0;

    return {
      marketplace: marketplace,
      price: price,
      cost: cost,
      commission: commission,
      serviceFee: serviceFee,
      paymentFee: paymentFee,
      internationalFee: internationalFee,
      cargo: cargo,
      netKdv: netKdv,
      stopaj: stopaj,
      profit: profit,
      margin: margin,
      ratio: ratio,
      microExport: microExport,
      sameDay: sameDay
    };
  }

  /**
   * "kâr ≥ target" olan en küçük kuruş fiyat (kuruş cinsinden); bulunamazsa null.
   * profit, fiyatın monoton azalmayan fonksiyonudur (komisyon+stopaj+KDV toplamı < %100)
   * bu yüzden tek binary search yeterlidir. Net KDV tabanı (0) kırılma noktasını da doğru ele alır.
   */
  function solveCents(inp, target) {
    const MAX_CENTS = 100000000; // 1.000.000 TL tavan
    const profitAt = function (cents) {
      return compute(Object.assign({}, inp, { price: cents / 100 })).profit;
    };
    const need = target - 1e-9;
    if (profitAt(MAX_CENTS) < need) return null;
    if (profitAt(1) >= need) return 1;

    let lo = 1;
    let hi = MAX_CENTS;
    let first = null;
    while (lo <= hi) {
      const mid = lo + Math.floor((hi - lo) / 2);
      if (profitAt(mid) >= need) { first = mid; hi = mid - 1; }
      else lo = mid + 1;
    }
    return first;
  }

  /**
   * Hedef kâra (₺) ya da hedef kâr oranına (maliyet üzerinden %) göre satış fiyatını bul.
   * Melontik "Ürün Fiyatlandırma" modeli: hedef kâr, tüm kesintiler sonrası cepte kalacak net kârdır.
   * @param {object} inp   compute() ile aynı girdiler
   * @param {object} opts  { profit?: number, ratioPct?: number }  (profit önceliklidir)
   */
  function solvePrice(inp, opts) {
    opts = opts || {};
    let target = 0;
    let basis = 'profit';
    if (Number.isFinite(opts.profit) && opts.profit > 0) {
      target = opts.profit;
    } else if (Number.isFinite(opts.ratioPct) && opts.ratioPct > 0) {
      target = (inp.cost || 0) * opts.ratioPct / 100;
      basis = 'ratio';
    }

    const cents = solveCents(inp, target);
    if (cents === null) {
      return { found: false, cents: null, price: null, result: null, targetProfit: target, targetBasis: basis };
    }
    const price = cents / 100;
    return {
      found: true,
      cents: cents,
      price: price,
      result: compute(Object.assign({}, inp, { price: price })),
      targetProfit: target,
      targetBasis: basis
    };
  }

  /**
   * Başabaş fiyat: kârın ≥ 0 olduğu en küçük kuruş fiyat.
   */
  function breakEven(inp) {
    const cents = solveCents(inp, 0);
    if (cents === null) {
      return { found: false, cents: null, price: null, discountPct: null };
    }
    const price = cents / 100;
    const discountPct = inp.price > 0 ? (1 - price / inp.price) * 100 : 0;
    return { found: true, cents: cents, price: price, discountPct: discountPct };
  }

  /** Belirli bir indirim oranındaki sonuç. */
  function discount(inp, discountPct) {
    const base = compute(inp);
    const price = inp.price * (1 - discountPct / 100);
    const r = compute(Object.assign({}, inp, { price: price }));
    return {
      price: price,
      profit: r.profit,
      margin: r.margin,
      profitChange: r.profit - base.profit
    };
  }

  /* ------------------------------------------------------------------ */

  global.Calc = {
    CATEGORIES: CATEGORIES,
    categoryById: categoryById,
    rateForCategory: rateForCategory,
    round2: round2,
    parseNum: parseNum,
    formatTL: formatTL,
    formatPct: formatPct,
    compute: compute,
    solvePrice: solvePrice,
    breakEven: breakEven,
    discount: discount
  };

})(typeof window !== 'undefined' ? window : this);
