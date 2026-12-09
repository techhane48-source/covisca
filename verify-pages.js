'use strict';
const http = require('http');

function fetch(path) {
  return new Promise((resolve, reject) => {
    http.get('http://localhost:8000' + path, (r) => {
      let d = '';
      r.on('data', (c) => (d += c));
      r.on('end', () => resolve({ status: r.statusCode, body: d }));
    }).on('error', reject);
  });
}

(async () => {
  const pages = ['/', '/trendyol-komisyon-ve-kar-hesaplama.html', '/hepsiburada-komisyon-ve-kar-hesaplama.html', '/assets/js/calc-engine.js', '/assets/js/calc-ui.js', '/assets/css/style.css'];
  for (const p of pages) {
    const r = await fetch(p);
    console.log(p, '->', r.status);
  }

  const t = await fetch('/trendyol-komisyon-ve-kar-hesaplama.html');
  console.log('Kategori var:', /name="category"/.test(t.body));
  console.log('Mikro ihracat var:', /Mikro ihracat/.test(t.body));
  console.log('Aynı gün kargo var:', /Aynı gün kargo/.test(t.body));
  console.log('Komisyon hesapla butonu:', /Komisyon hesapla/.test(t.body));
  console.log('Eski serviceFee inputu kaldı mı:', !/name="serviceFee"/.test(t.body));
  console.log('Eski withholdingRate inputu kaldı mı:', !/name="withholdingRate"/.test(t.body));
})();
