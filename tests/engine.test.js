'use strict';
/*
 * covisca — hesap motoru altın testi (JavaScript).
 * shared/golden-vectors.json'u okur; PHP motoruyla AYNI dosyaya karşı test edilir.
 * Ek inline kontroller de içerir (kargoyu alıcı öder, biçimlendirme, tutarlılık).
 *
 * Çalıştır: node tests/engine.test.js
 */

const fs = require('fs');
const path = require('path');
const assert = require('assert');

const sandbox = {};
const src = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'calc-engine.js'), 'utf8');
eval(src.replace('})(typeof window !== \'undefined\' ? window : this);', '})(sandbox);'));
const C = sandbox.Calc;

const golden = JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'shared', 'golden-vectors.json'), 'utf8'));

const money = (x) => C.formatTL(C.round2(x));
const pct = (x) => C.formatTL(C.round2(x));

let failed = 0;
let passed = 0;
function check(label, actual, expected) {
  if (actual === expected) { passed++; }
  else { failed++; console.error('  ✗ ' + label + ': beklenen "' + expected + '", alınan "' + actual + '"'); }
}

/* --- compute (altın vektörler) --- */
for (const c of golden.compute) {
  const r = C.compute(c.input);
  for (const [field, expected] of Object.entries(c.expect)) {
    check(c.id + '.' + field, money(r[field]), expected);
  }
}

/* --- breakEven --- */
for (const c of golden.breakEven) {
  const r = C.breakEven(c.input);
  check(c.id + '.price', money(r.price), c.expect.price);
  check(c.id + '.discountPct', pct(r.discountPct), c.expect.discountPct);
}

/* --- solvePrice --- */
for (const c of golden.solvePrice) {
  const r = C.solvePrice(c.input, c.opts);
  check(c.id + '.price', money(r.price), c.expect.price);
}

/* --- discount --- */
for (const c of golden.discount) {
  const r = C.discount(c.input, c.discount);
  for (const [field, expected] of Object.entries(c.expect)) {
    check(c.id + '.' + field, money(r[field]), expected);
  }
}

/* --- kategori oranları --- */
for (const c of golden.categories) {
  check('cat.' + c.id + '.trendyol', String(C.rateForCategory(c.id, 'trendyol')), String(c.trendyol));
  check('cat.' + c.id + '.hepsiburada', String(C.rateForCategory(c.id, 'hepsiburada')), String(c.hepsiburada));
}

/* --- ek inline kontroller --- */
{
  const tIn = golden.compute[0].input; // trendyol-normal
  const seller = C.compute(tIn);
  const buyer = C.compute(Object.assign({}, tIn, { shippingPayer: 'buyer' }));
  check('alıcı öder: kargo 0', money(buyer.cargo), '0,00');
  assert.ok(buyer.profit > seller.profit, 'alıcı öderken kâr artmalı');
  passed++;

  const s0 = C.solvePrice(Object.assign({}, tIn, { price: 0 }), { profit: 0 });
  const be = C.breakEven(tIn);
  check('solvePrice(0)==breakEven', money(s0.price), money(be.price));

  const r25 = C.solvePrice(golden.solvePrice[4].input, { ratioPct: 25 });
  check('ratioPct 25 basis', r25.targetBasis, 'ratio');
  check('ratioPct 25 hedef', money(r25.targetProfit), '250,00');

  check('format 1234.5', C.formatTL(C.round2(1234.5)), '1.234,50');
  check('format -47.849', money(-47.849), '-47,85');
  check('parseNum Türkçe', String(C.parseNum('1.234,56')), '1234.56');
  check('parseNum boş', String(C.parseNum('')), '0');
  check('round2 2.225', String(C.round2(2.225)), '2.23');
  assert.ok(C.categoryById('olmayan') === null, 'bilinmeyen kategori null');
  passed++;
}

if (failed > 0) {
  console.error(failed + ' kontrol BAŞARISIZ.');
  process.exit(1);
}
console.log('✔ JS motoru altın testi geçti: ' + passed + ' kontrol.');
