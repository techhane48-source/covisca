'use strict';

(() => {
    const byId = (id) => document.getElementById(id);
    const form = byId('profit-form');
    const compare = byId('compare-bands');
    const offerFields = byId('profit-offer');
    const money = new Intl.NumberFormat('tr-TR', {style: 'currency', currency: 'TRY'});
    const percent = new Intl.NumberFormat('tr-TR', {style: 'percent', maximumFractionDigits: 2});
    const integer = new Intl.NumberFormat('tr-TR');
    const formatMoney = (cents) => money.format(cents / 100);

    function readCents(id, {min = 0, max = 99999999999, optional = false} = {}) {
        const input = byId(id);
        const value = input.value.trim();
        if (optional && value === '') return 0;
        if (!/^\d{1,9}(?:[.,]\d{1,2})?$/.test(value)) {
            input.setCustomValidity('Binlik ayırıcı kullanmadan, en fazla iki ondalık basamakla bir değer gir.');
            return null;
        }
        const [whole, fraction = ''] = value.split(/[.,]/);
        const cents = Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
        if (cents < min || cents > max) {
            input.setCustomValidity(max === 10000 ? 'Komisyon oranı 0 ile 100 arasında olmalı.' : 'Satış fiyatı sıfırdan büyük olmalı.');
            return null;
        }
        return cents;
    }

    function calculateBand(prefix, cost) {
        const price = readCents(prefix + '-price', {min: 1});
        const rate = readCents(prefix + '-rate', {max: 10000});
        const shipping = readCents(prefix + '-shipping', {optional: true});
        const other = readCents(prefix + '-other', {optional: true});
        if ([price, rate, shipping, other].includes(null)) return null;

        const commission = Math.round(price * rate / 10000);
        const profit = price - cost - commission - shipping - other;
        return {profit, margin: profit / price, commission};
    }

    function showBand(prefix, band) {
        byId(prefix + '-profit').textContent = formatMoney(band.profit);
        byId(prefix + '-margin').textContent = 'Marj ' + percent.format(band.margin)
            + ' · Komisyon ' + formatMoney(band.commission);
    }

    function comparisonText(current, offer) {
        const difference = offer.profit - current.profit;
        const change = difference === 0
            ? 'İki fiyat da sipariş başına aynı sonucu veriyor.'
            : 'Teklif sipariş başına ' + formatMoney(Math.abs(difference))
                + (difference > 0 ? ' daha iyi sonuç veriyor.' : ' daha az kazandırıyor.');
        if (offer.profit <= 0) {
            return change + (offer.profit < 0 ? ' Teklif sipariş başına zarar oluşturuyor.' : ' Teklif başabaş kalıyor.');
        }
        if (current.profit <= 0) return change;
        const required = Math.ceil(current.profit * 100 / offer.profit);
        return change + ' Mevcut 100 siparişin kârına ulaşmak için teklif edilen fiyattan '
            + integer.format(required) + ' sipariş gerekir.';
    }

    function calculate(event) {
        event.preventDefault();
        const cost = readCents('profit-cost');
        const current = calculateBand('current', cost);
        const offer = compare.checked ? calculateBand('offer', cost) : null;
        if (!form.reportValidity()) return;

        showBand('current', current);
        if (offer) showBand('offer', offer);
        const comparison = byId('profit-comparison');
        comparison.hidden = !offer;
        comparison.textContent = offer ? comparisonText(current, offer) : '';
        byId('offer-profit-row').hidden = !offer;
        byId('profit-empty').hidden = true;
        byId('profit-results').hidden = false;
        byId('profit-try').hidden = false;
    }

    function setCompareMode() {
        offerFields.hidden = !compare.checked;
        offerFields.disabled = !compare.checked;
        byId('profit-comparison').hidden = true;
        byId('offer-profit-row').hidden = true;
    }

    function loadExample() {
        const example = {
            'profit-cost': '250', 'current-price': '600', 'current-rate': '15',
            'current-shipping': '65', 'current-other': '15', 'offer-price': '550',
            'offer-rate': '12', 'offer-shipping': '65', 'offer-other': '15',
        };
        for (const [id, value] of Object.entries(example)) {
            byId(id).value = value;
            byId(id).setCustomValidity('');
        }
        compare.checked = true;
        setCompareMode();
        form.requestSubmit();
    }

    form.addEventListener('submit', calculate);
    form.addEventListener('input', (event) => {
        event.target.setCustomValidity('');
        byId('profit-empty').hidden = false;
        byId('profit-results').hidden = true;
        byId('profit-try').hidden = true;
    });
    compare.addEventListener('change', setCompareMode);
    byId('load-profit-example').addEventListener('click', loadExample);
    form.hidden = false;
    if (new URLSearchParams(window.location.search).get('ornek') === 'perde') loadExample();
})();
