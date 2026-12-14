<?php
declare(strict_types=1);

/*
 * covisca — ortak "Nasıl hesapladık?" modalı (Design System v1).
 * Sayfaya bir kez how_modal_html() + how_modal_js() basılır; her kâr değerinin
 * yanına how_button($d) butonu konur. Komisyon verilmezse kalan (bakiye) olarak
 * hesaplanır ki modal her zaman görüntülenen kârla tutarlı olsun.
 */

/**
 * @param array{price?:float,cost?:float,cargo?:float,kom?:float,reklam?:float,
 *   stopaj?:float,kdv?:float,ceza?:float,hizmet?:float,kar?:float,
 *   title?:string,size?:string,barcode?:string,foto?:string,lab?:string,order?:bool} $d
 */
function how_button(array $d): string {
    $f = static fn(string $k, float $def = 0.0): float => isset($d[$k]) && $d[$k] !== '' && $d[$k] !== null ? (float)$d[$k] : $def;
    $price = $f('price'); $cost = $f('cost'); $cargo = $f('cargo');
    $reklam = $f('reklam'); $stopaj = $f('stopaj'); $kdv = $f('kdv'); $ceza = $f('ceza'); $hizmet = $f('hizmet');
    $kar = $f('kar', $price - $cost - $cargo - $reklam - $stopaj - $kdv - $ceza - $hizmet);
    $kom = isset($d['kom']) && $d['kom'] !== '' && $d['kom'] !== null
        ? (float)$d['kom']
        : $price - $cost - $cargo - $reklam - $stopaj - $kdv - $ceza - $hizmet - $kar;
    if ($kom < 0) $kom = 0.0;
    $oran = $price > 0 ? $kom / $price * 100 : 0.0;
    $esc = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    return '<button type="button" class="how-btn profit-how"'
        . ' data-price="' . $price . '" data-cost="' . $cost . '" data-cargo="' . $cargo . '"'
        . ' data-kom="' . round($kom, 2) . '" data-oran="' . round($oran, 2) . '"'
        . ' data-reklam="' . $reklam . '" data-stopaj="' . $stopaj . '" data-kdv="' . $kdv . '"'
        . ' data-ceza="' . $ceza . '" data-hizmet="' . $hizmet . '" data-kar="' . $kar . '"'
        . ' data-title="' . $esc($d['title'] ?? '') . '" data-size="' . $esc($d['size'] ?? '') . '"'
        . ' data-barcode="' . $esc($d['barcode'] ?? '') . '" data-foto="' . $esc($d['foto'] ?? '') . '"'
        . ' data-lab="' . $esc($d['lab'] ?? '') . '" data-order="' . (!empty($d['order']) ? '1' : '0') . '"'
        . ' title="Nasıl hesapladık?" aria-label="Nasıl hesapladık?"><i>ℹ</i></button>';
}

function how_modal_html(): string {
    return <<<'HTML'
<div class="how-modal" id="tModal" hidden>
  <div class="how-card">
    <div class="how-head"><span>🧮</span><div><div id="tTitle">Nasıl hesapladık?</div><div class="how-sub2" id="tSub2"></div></div><button class="how-close" id="tClose" type="button" aria-label="Kapat">✕</button></div>
    <div class="how-banner" id="tBanner"><div><div class="blab" id="tBannerLab">Net kâr</div><div class="bsub">Tüm giderler çıkarıldıktan sonra</div></div><strong id="tKarTop">—</strong></div>
    <div class="how-grid">
      <div class="how-left" id="tLeft"></div>
      <div class="how-right">
        <div class="how-sec">ℹ Gider Kalemleri</div>
        <div class="how-line"><span>Satış tutarı</span><span class="num" id="tSale">—</span></div>
        <div class="how-line"><span>Ürün maliyeti</span><span class="num neg" id="tCost">—</span></div>
        <div class="how-src" id="tCostSrc"></div>
        <div class="how-line"><span>Kargo</span><span class="num neg" id="tCargo">—</span></div>
        <div class="how-src" id="tCargoSrc"></div>
        <div class="how-line"><span>Komisyon tutarı</span><span class="num neg" id="tKom">—</span></div>
        <div class="how-line" id="tReklamRow" hidden><span>Reklam</span><span class="num neg" id="tReklam">—</span></div>
        <div class="how-line" id="tStopajRow" hidden><span>Stopaj</span><span class="num neg" id="tStopaj">—</span></div>
        <div class="how-line" id="tKdvRow" hidden><span>Net KDV</span><span class="num neg" id="tKdv">—</span></div>
        <div class="how-line" id="tCezaRow" hidden><span>Ceza</span><span class="num neg" id="tCeza">—</span></div>
        <div class="how-line" id="tHizmetRow" hidden><span>Hizmet bedeli</span><span class="num neg" id="tHizmet">—</span></div>
      </div>
    </div>
    <div class="how-foot">Net kâr = Satış − (ürün maliyeti + kargo + komisyon + reklam + stopaj + Net KDV + ceza + hizmet). Panelde tüm kalemler sipariş/fiyat anındaki değerlerle, ürün ayarlarındaki maliyet ve desi tablosuyla hesaplanır.</div>
  </div>
</div>
HTML;
}

function how_modal_js(): string {
    return <<<'JS'
<script>
(function () {
  var tm = document.getElementById('tModal');
  if (!tm) return;
  function fmt(v) { return v.toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function pfNum(el, k) { var v = parseFloat(el.dataset[k]); return isNaN(v) ? 0 : v; }
  function tSet(id, val) { var e = document.getElementById(id); if (e) e.textContent = val; }
  function tRow(id, on) { var e = document.getElementById(id); if (e) e.hidden = !on; }
  function acModal(src) {
    var price = pfNum(src, 'price'), cost = pfNum(src, 'cost'), cargo = pfNum(src, 'cargo'), oran = pfNum(src, 'oran');
    var reklam = pfNum(src, 'reklam'), stopaj = pfNum(src, 'stopaj'), kdv = pfNum(src, 'kdv'), ceza = pfNum(src, 'ceza'), hizmet = pfNum(src, 'hizmet');
    var kom = src.dataset.kom !== undefined ? pfNum(src, 'kom') : price * oran / 100;
    var kar = src.dataset.kar !== undefined ? pfNum(src, 'kar') : price - cost - cargo - kom - reklam - stopaj - kdv - ceza - hizmet;
    var order = src.dataset.order === '1';
    document.getElementById('tTitle').textContent = order ? 'Sipariş Analizi' : 'Nasıl hesapladık?';
    tSet('tSub2', (src.dataset.title || '') + (src.dataset.size ? ' · ' + src.dataset.size : ''));
    var banner = document.getElementById('tBanner');
    banner.classList.toggle('neg', kar < 0);
    tSet('tBannerLab', src.dataset.lab || 'Net kâr');
    tSet('tKarTop', (kar >= 0 ? '+' : '−') + fmt(Math.abs(kar)) + ' ₺');
    tSet('tSale', fmt(price) + ' ₺');
    tSet('tCost', '−' + fmt(cost) + ' ₺');
    tSet('tCargo', '−' + fmt(cargo) + ' ₺');
    tSet('tKom', '−' + fmt(kom) + ' ₺ (%' + oran + ')');
    tRow('tReklamRow', reklam !== 0); tSet('tReklam', '−' + fmt(reklam) + ' ₺');
    tRow('tStopajRow', stopaj !== 0); tSet('tStopaj', '−' + fmt(stopaj) + ' ₺');
    tRow('tKdvRow', kdv !== 0); tSet('tKdv', '−' + fmt(kdv) + ' ₺');
    tRow('tCezaRow', ceza !== 0); tSet('tCeza', '−' + fmt(ceza) + ' ₺');
    tRow('tHizmetRow', hizmet !== 0); tSet('tHizmet', '−' + fmt(hizmet) + ' ₺');
    document.getElementById('tCostSrc').textContent = order ? 'Kaynak: Ürün ayarlarında girdiğiniz maliyet (sipariş tarihinde geçerli olan)' : '';
    document.getElementById('tCargoSrc').textContent = order ? 'Kaynak: desi tablosundan tahmin edilir; kargo faturası kesildiğinde kesin tutar yansır.' : '';
    var left = document.getElementById('tLeft');
    var foto = src.dataset.foto || '', title = src.dataset.title || '', size = src.dataset.size || '', barcode = src.dataset.barcode || '';
    left.replaceChildren();
    if (foto || title) {
      var card = document.createElement('div');
      card.className = 'hl-card';
      if (foto) {
        var image = document.createElement('img');
        image.src = foto;
        image.alt = '';
        card.appendChild(image);
      }
      var details = document.createElement('div');
      function addText(className, value) {
        var el = document.createElement('div');
        el.className = className;
        el.textContent = value;
        details.appendChild(el);
      }
      addText('hl-title', title);
      if (size) addText('hl-meta', size);
      if (barcode) addText('hl-meta', 'Barkod: ' + barcode);
      addText('hl-meta', 'Komisyon oranı: %' + oran);
      addText('hl-meta', 'Komisyon tutarı: ' + fmt(kom) + ' ₺');
      addText('hl-meta', 'Maliyet: ' + fmt(cost) + ' ₺');
      card.appendChild(details);
      left.appendChild(card);
    }
    left.style.display = foto || title ? '' : 'none';
    document.querySelector('.how-grid').style.gridTemplateColumns = foto || title ? '' : '1fr';
    tm.hidden = false;
  }
  document.querySelectorAll('.how-btn').forEach(function (b) {
    b.addEventListener('click', function (e) {
      e.stopPropagation();
      var src = b.hasAttribute('data-price') ? b : (b.closest('.bcell') || b);
      acModal(src);
    });
  });
  document.getElementById('tClose').addEventListener('click', function () { tm.hidden = true; });
  tm.addEventListener('click', function (e) { if (e.target === tm) tm.hidden = true; });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') tm.hidden = true; });
  /* bant hücresine tıklayınca seçim formu gönderilir (önizlemedeki tık-seç davranışı) */
  document.querySelectorAll('.bcell').forEach(function (c) {
    c.addEventListener('click', function (e) {
      if (e.target.closest('button, a, input, .how-btn')) return;
      var f = c.querySelector('form.mband-form, form.plus-select-form, form.flash-select-form');
      if (f) f.requestSubmit();
    });
  });
})();
</script>
JS;
}
