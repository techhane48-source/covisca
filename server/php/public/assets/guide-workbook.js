'use strict';

(() => {
    const form = document.querySelector('[data-guide-workbook]');
    if (!form) return;

    const results = form.querySelector('[data-workbook-results]');
    const moneyFormat = new Intl.NumberFormat('tr-TR', {style: 'currency', currency: 'TRY'});
    const ratioFormat = new Intl.NumberFormat('tr-TR', {maximumFractionDigits: 2});
    const money = (kuruş) => moneyFormat.format(Math.round(kuruş) / 100);
    const ratio = (number) => number === null ? 'Hesaplanamaz' : ratioFormat.format(number) + ' kat';

    function inputValues() {
        const values = {};
        for (const input of form.querySelectorAll('input')) {
            const raw = input.value.trim();
            const integral = input.name === 'orders';
            const format = integral ? /^\d{1,7}$/ : /^-?\d{1,9}(?:[.,]\d{1,2})?$/;
            if (!format.test(raw)) {
                input.setCustomValidity(integral ? 'Tam sayı gir.' : 'Binlik ayırıcı kullanmadan en fazla iki ondalık basamak gir.');
                continue;
            }
            const number = Number(raw.replace(',', '.'));
            if (input.name === 'rate' && (number < 0 || number > 100)) {
                input.setCustomValidity('İade oranı 0 ile 100 arasında olmalı.');
                continue;
            }
            if (integral && (number < 1 || number > 80000)) {
                input.setCustomValidity('Sipariş sayısı 1 ile 80.000 arasında olmalı.');
                continue;
            }
            if (number < 0 && input.name !== 'contribution') {
                input.setCustomValidity('Sıfır veya pozitif tutar gir.');
                continue;
            }
            values[input.name] = integral ? number : Math.round(number * 100);
        }
        return form.reportValidity() ? values : null;
    }

    const calculators = {
        returns({outbound, inbound, fees, other, inventory, rate}) {
            const loss = outbound + inbound + fees + other + inventory;
            return [money(loss), money(loss * rate / 10000), money(loss * rate / 100)];
        },
        ads({sales, orders, contribution, spend}) {
            const beforeAds = orders * contribution;
            const roas = spend > 0 ? sales / spend : null;
            const breakEven = beforeAds > 0 && sales > 0 ? sales / beforeAds : null;
            return [money(beforeAds - spend), ratio(roas), ratio(breakEven), money(spend / orders)];
        },
        settlement({sales, credits, refunds, fees, paid}) {
            const deductions = refunds + fees;
            const expected = sales + credits - deductions;
            return [money(expected), money(deductions), money(paid - expected)];
        },
    };

    function calculate() {
        const values = inputValues();
        if (values === null) return;
        const amounts = calculators[form.dataset.guideWorkbook](values);
        form.querySelectorAll('[data-workbook-value]').forEach((element, index) => {
            element.textContent = amounts[index];
        });
        results.hidden = false;
    }

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        calculate();
    });
    form.addEventListener('input', (event) => {
        event.target.setCustomValidity('');
        results.hidden = true;
    });
    form.querySelector('[data-workbook-reset]').addEventListener('click', () => {
        form.reset();
        for (const input of form.querySelectorAll('input')) input.setCustomValidity('');
        calculate();
    });
    form.hidden = false;
    calculate();
})();
