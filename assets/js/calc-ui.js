/*!
 * covisca — sade "Komisyon hesapla" arayüzü (salt istemci tarafı).
 */
(function () {
  'use strict';

  var C = window.Calc;
  if (!C) return;

  var root = document.body;
  var MARKETPLACE = root.getAttribute('data-marketplace') || 'trendyol';

  function $(sel, scope) { return (scope || document).querySelector(sel); }

  var money = function (x) { return C.formatTL(C.round2(x)) + ' ₺'; };
  var pct = function (x) { return '%' + C.formatPct(C.round2(x)); };

  /* --- Girdi okuma --------------------------------------------------- */
  function fieldValue(name) {
    var el = $('[name="' + name + '"]');
    return el ? C.parseNum(el.value) : 0;
  }
  function radioValue(name) {
    var el = $('[name="' + name + '"]:checked');
    return el ? el.value : '';
  }
  function boolValue(name) {
    var el = $('[name="' + name + '"]');
    return el ? !!el.checked : false;
  }

  function readInputs() {
    return {
      marketplace: MARKETPLACE,
      category: $('[name="category"]').value,
      price: fieldValue('price'),
      cost: fieldValue('cost'),
      commissionRate: fieldValue('commissionRate'),
      shipping: fieldValue('shipping'),
      shippingPayer: radioValue('shippingPayer') || 'seller',
      vatRate: fieldValue('vatRate'),
      microExport: boolValue('microExport'),
      sameDay: boolValue('sameDay')
    };
  }

  /* --- Renderme ------------------------------------------------------ */
  function renderBreakdown(result) {
    var list = $('#breakdown-list');
    var items = [];

    items.push({ label: 'Satış fiyatı', value: money(result.price), head: true });
    items.push({ label: 'Ürün maliyeti (alış)', value: money(result.cost) });
    items.push({ label: 'Komisyon', value: money(result.commission) });

    if (result.marketplace === 'trendyol') {
      items.push({ label: 'Hizmet bedeli', value: money(result.serviceFee) });
      if (result.microExport) {
        items.push({ label: 'Uluslararası hizmet bedeli', value: money(result.internationalFee) });
      }
    } else {
      items.push({ label: 'Ödeme hizmet bedeli', value: money(result.paymentFee) });
    }

    items.push({ label: 'Kargo', value: money(result.cargo) });
    items.push({ label: 'Net KDV', value: money(result.netKdv) });
    items.push({ label: 'Stopaj', value: money(result.stopaj) });

    list.innerHTML = '';
    items.forEach(function (it) {
      var li = document.createElement('li');
      if (it.head) li.className = 'head';
      var lbl = document.createElement('span');
      lbl.className = 'lbl';
      lbl.textContent = it.label;
      var dots = document.createElement('i');
      dots.className = 'dots';
      var val = document.createElement('span');
      val.className = 'val';
      val.textContent = it.value;
      li.appendChild(lbl); li.appendChild(dots); li.appendChild(val);
      list.appendChild(li);
    });
  }

  function renderMain(result) {
    $('#net-profit').textContent = money(result.profit);
    var badge = $('#profit-badge');
    if (result.profit >= 0) {
      badge.className = 'badge ok';
      badge.textContent = '✓ Kârlı';
    } else {
      badge.className = 'badge loss';
      badge.textContent = '✗ Zarar';
    }
    $('#margin-val').textContent = pct(result.margin);
    $('#ratio-val').textContent = pct(result.ratio);
    renderBreakdown(result);
  }

  function renderBreakEven(inp) {
    var el = $('#breakeven-text');
    if (!(inp.price > 0)) {
      el.textContent = 'Satış fiyatı girildiğinde burada ürünün başabaş noktası (kârın sıfırlandığı indirim oranı ve fiyat) görünür.';
      return;
    }
    var be = C.breakEven(inp);
    if (!be.found) {
      el.textContent = 'Bu ürün için girilen değerlerle başabaş fiyatı hesaplanamıyor.';
      return;
    }
    el.textContent = 'Bu üründe yaklaşık %' + C.formatPct(C.round2(be.discountPct)) + ' indirimde (' + money(be.price) + ') kâr sıfırlanır. Bu orandan fazla indirim zarar ettirir.';
  }

  function renderDiscount(inp, discountPct) {
    var base = C.compute(inp);
    var d = C.discount(inp, discountPct);
    $('#discount-out').textContent = '%' + Math.round(discountPct);

    $('#d-normal-price').textContent = money(inp.price);
    $('#d-new-price').textContent = money(d.price);
    $('#d-normal-profit').textContent = money(base.profit);
    $('#d-new-profit').textContent = money(d.profit);
    $('#d-normal-margin').textContent = pct(base.margin);
    $('#d-new-margin').textContent = pct(d.margin);
    $('#d-change').textContent = money(d.profitChange);
  }

  function updateSliderFill() {
    var slider = $('#discount-slider');
    var fill = (slider.value / slider.max) * 100;
    slider.style.background = 'linear-gradient(to right, #FF7855 ' + fill + '%, #EADDD9 ' + fill + '%)';
  }

  function recalc() {
    var inp = readInputs();
    updateSliderFill();
    renderMain(C.compute(inp));
    renderBreakEven(inp);
    renderDiscount(inp, parseFloat($('#discount-slider').value) || 0);
  }

  /* --- Kategori otomatik komisyon ------------------------------------ */
  function populateCategories() {
    var sel = $('[name="category"]');
    if (!sel) return;
    for (var i = 0; i < C.CATEGORIES.length; i++) {
      var o = document.createElement('option');
      o.value = C.CATEGORIES[i].id;
      o.textContent = C.CATEGORIES[i].name;
      sel.appendChild(o);
    }
  }

  function fillRateFromCategory() {
    var category = $('[name="category"]').value;
    var rate = C.rateForCategory(category, MARKETPLACE);
    if (rate !== null) {
      var rateInput = $('[name="commissionRate"]');
      rateInput.value = String(rate).replace('.', ',');
    }
  }

  /* --- Etkinlikler --------------------------------------------------- */
  function bindEvents() {
    var inputs = document.querySelectorAll('input, select');
    for (var i = 0; i < inputs.length; i++) {
      inputs[i].addEventListener('input', recalc);
      inputs[i].addEventListener('change', recalc);
    }

    $('[name="category"]').addEventListener('change', function () {
      fillRateFromCategory();
      recalc();
    });

    $('#discount-slider').addEventListener('input', function () {
      updateSliderFill();
      renderDiscount(readInputs(), parseFloat(this.value) || 0);
    });

    var submit = $('#btn-calc');
    if (submit) {
      submit.addEventListener('click', function (e) {
        e.preventDefault();
        var result = $('#hesap-sonucu');
        if (result && result.scrollIntoView) result.scrollIntoView({ behavior: 'smooth', block: 'start' });
      });
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    populateCategories();
    bindEvents();
    updateSliderFill();
    recalc();
  });
})();
