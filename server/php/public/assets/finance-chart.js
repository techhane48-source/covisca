(() => {
  const namespace = 'http://www.w3.org/2000/svg';
  const money = new Intl.NumberFormat('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const scale = new Intl.NumberFormat('tr-TR', { notation: 'compact', maximumFractionDigits: 1 });
  const formatMoney = value => value === null ? '—' : money.format(value) + ' ₺';
  const clamp = (value, floor, ceiling) => Math.max(floor, Math.min(ceiling, value));

  function shape(parent, tag, attributes, text) {
    const node = document.createElementNS(namespace, tag);
    Object.entries(attributes).forEach(([key, value]) => node.setAttribute(key, value));
    if (text !== undefined) node.textContent = text;
    parent.appendChild(node);
    return node;
  }

  function chartTicks(values) {
    const min = Math.min(0, ...values);
    const max = Math.max(0, ...values);
    const raw = (max - min || 1) / 4;
    const power = 10 ** Math.floor(Math.log10(raw));
    const step = [1, 2, 2.5, 5, 10].find(factor => factor * power >= raw) * power;
    if (min === max) return [0, 1];
    const first = Math.floor(min / step);
    const last = Math.ceil(max / step);
    return Array.from({ length: last - first + 1 }, (_, i) => (first + i) * step);
  }

  function drawSeries(target, points, coordinates, key, className) {
    const plotted = points.map((point, index) => point[key] === null
      ? null
      : [coordinates.x(point, index), coordinates.y(point[key])]).filter(Boolean);
    if (plotted.length < 2) return;
    const d = plotted.map(([x, y], i) => i === 0 ? 'M ' + x + ' ' + y : 'H ' + x + ' V ' + y).join(' ');
    shape(target, 'path', { d, class: className });
  }

  function mount(root) {
    const points = JSON.parse(root.querySelector('[data-chart-points]').textContent);
    const comparison = root.dataset.comparison === '1';
    const plot = root.querySelector('[data-chart-plot]');
    const svg = plot.querySelector('svg');
    const readoutDate = root.querySelector('[data-chart-date]');
    const readoutPrimary = root.querySelector('[data-chart-primary]');
    const readoutSecondary = root.querySelector('[data-chart-secondary]');
    const readoutDelta = root.querySelector('[data-chart-delta]');
    if (points.length === 0) {
      plot.hidden = true;
      root.querySelector('.finance-readout').hidden = true;
      const controls = root.querySelector('.finance-chart-controls');
      if (controls) controls.hidden = true;
      const empty = document.createElement('p');
      empty.className = 'finance-chart-empty';
      empty.textContent = 'Bu dönem için grafik verisi yok.';
      plot.after(empty);
      return;
    }

    const modeButtons = [...root.querySelectorAll('[data-dseries]')];
    const zoomButtons = [...root.querySelectorAll('[data-dzoom]')];
    const zoomText = root.querySelector('#dZoomVal');
    let index = comparison ? points.findLastIndex(point => point.profit !== null) : points.length - 1;
    let windowStart = 0;
    let zoom = 1;
    let series = 'profit';
    let coordinates;
    let activeLayer;

    function countVisible() {
      return comparison ? points.length : Math.min(points.length, Math.max(3, Math.ceil(points.length / zoom)));
    }

    function draw() {
      const width = svg.clientWidth;
      const height = svg.clientHeight;
      if (width < 80 || height < 80) return;
      const left = width < 400 ? 50 : 64;
      const right = width - (comparison ? 22 : 14);
      const top = 12;
      const bottom = height - 29;
      const scopedPoints = points.slice(windowStart, windowStart + countVisible());
      const visibleValues = scopedPoints.flatMap(point => comparison ? [point.profit, point.cum] : [point[series]]);
      const ticks = chartTicks(visibleValues.filter(value => value !== null));
      const min = ticks[0];
      const max = ticks[ticks.length - 1];
      const x = (point, i) => left + (right - left) * (comparison ? point.at / 24 : (i + .5) / scopedPoints.length);
      const y = value => top + (max - value) / (max - min) * (bottom - top);
      coordinates = { left, right, top, bottom, x, y };
      svg.setAttribute('viewBox', '0 0 ' + width + ' ' + height);
      svg.replaceChildren();

      if (min < 0) {
        shape(svg, 'rect', { x: left, y: y(0), width: right - left, height: bottom - y(0), class: 'finance-loss-region' });
      }
      ticks.forEach(value => {
        const position = y(value);
        shape(svg, 'line', {
          x1: left, x2: right, y1: position, y2: position,
          class: value === 0 ? 'finance-baseline' : 'finance-gridline',
        });
        shape(svg, 'text', { x: left - 7, y: position + 4, 'text-anchor': 'end', class: 'finance-axis' }, scale.format(value) + ' ₺');
      });

      if (comparison) {
        const latest = points.findLast(point => point.profit !== null);
        const boundary = x(latest, 0);
        shape(svg, 'rect', { x: boundary, y: top, width: right - boundary, height: bottom - top, class: 'finance-future' });
        shape(svg, 'line', { x1: boundary, x2: boundary, y1: top, y2: bottom, class: 'finance-now' });
        const hourStep = width < 400 ? 8 : 4;
        for (let hour = 0; hour <= 24; hour += hourStep) {
          shape(svg, 'text', { x: x({ at: hour }, 0), y: height - 7, 'text-anchor': 'middle', class: 'finance-axis' },
            String(hour).padStart(2, '0') + ':00');
        }
        drawSeries(svg, scopedPoints, coordinates, 'cum', 'finance-line is-prior');
        drawSeries(svg, scopedPoints, coordinates, 'profit', 'finance-line');
      } else {
        const tickCount = Math.min(scopedPoints.length, width < 400 ? 4 : 7);
        for (let i = 0; i < tickCount; i++) {
          const position = tickCount === 1 ? 0 : Math.round(i * (scopedPoints.length - 1) / (tickCount - 1));
          const point = scopedPoints[position];
          shape(svg, 'text', { x: x(point, position), y: height - 7, 'text-anchor': 'middle', class: 'finance-axis' }, point.label);
        }

        if (series === 'profit') {
          const barWidth = Math.min(39, (right - left) / scopedPoints.length * .68);
          scopedPoints.forEach((point, i) => {
            const amount = point.profit;
            const baseline = y(0);
            shape(svg, 'rect', {
              x: x(point, i) - barWidth / 2,
              y: Math.min(y(amount), baseline - (amount === 0 ? 1 : 0)),
              width: barWidth,
              height: Math.max(1, Math.abs(baseline - y(amount))),
              rx: Math.min(3, barWidth / 3),
              class: 'finance-bar' + (amount < 0 ? ' is-loss' : amount === 0 ? ' is-zero' : ''),
              'data-point-index': windowStart + i,
            });
          });
        } else {
          drawSeries(svg, scopedPoints, coordinates, 'cum', 'finance-line');
        }
      }
      activeLayer = shape(svg, 'g', { class: 'finance-active' });
      updateReadout();
    }

    function updateReadout() {
      if (!coordinates) return;
      const point = points[index];
      const { top, bottom, x, y } = coordinates;
      const position = x(point, index - windowStart);
      activeLayer.replaceChildren();
      svg.querySelector('.finance-bar.is-active')?.classList.remove('is-active');
      svg.querySelector('[data-point-index="' + index + '"]')?.classList.add('is-active');
      shape(activeLayer, 'line', { x1: position, x2: position, y1: top, y2: bottom, class: 'finance-cursor' });
      if (comparison || series === 'cum') {
        const current = comparison ? point.profit : point.cum;
        if (comparison) shape(activeLayer, 'circle', { cx: position, cy: y(point.cum), r: 4, class: 'finance-dot is-prior' });
        if (current !== null) shape(activeLayer, 'circle', { cx: position, cy: y(current), r: 4.5, class: 'finance-dot' });
      }
      readoutDate.textContent = point.label;
      readoutPrimary.textContent = formatMoney(point.profit);
      readoutSecondary.textContent = formatMoney(point.cum);
      readoutPrimary.classList.toggle('is-loss', point.profit !== null && point.profit < 0);
      let valueText = [point.label, formatMoney(point.profit), formatMoney(point.cum)].join(' · ');
      if (comparison) {
        const delta = point.profit === null ? null : Math.round((point.profit - point.cum) * 100) / 100;
        readoutDelta.textContent = (delta > 0 ? '+' : '') + formatMoney(delta);
        readoutDelta.classList.toggle('is-loss', delta < 0);
        valueText = point.label + ' · Bugün ' + formatMoney(point.profit) + ' · Dün ' + formatMoney(point.cum);
      }
      plot.setAttribute('aria-valuenow', String(index + 1));
      plot.setAttribute('aria-valuetext', valueText);
    }

    function choose(next) {
      if (next === index) return;
      index = next;
      const end = windowStart + countVisible() - 1;
      if (index < windowStart || index > end) {
        windowStart = clamp(index < windowStart ? index : index - countVisible() + 1, 0, points.length - countVisible());
        draw();
      } else {
        updateReadout();
      }
    }

    function pointerSelect(event) {
      if (!coordinates) return;
      const offset = event.clientX - svg.getBoundingClientRect().left;
      const { left, right } = coordinates;
      if (offset < left || offset > right) return;
      const fraction = (offset - left) / (right - left);
      if (comparison) {
        const hour = fraction * 24;
        choose(points.reduce((closest, point, i) => Math.abs(point.at - hour) < Math.abs(points[closest].at - hour) ? i : closest, 0));
      } else {
        choose(windowStart + clamp(Math.floor(fraction * countVisible()), 0, countVisible() - 1));
      }
    }

    plot.addEventListener('pointermove', event => { if (event.pointerType === 'mouse') pointerSelect(event); });
    plot.addEventListener('pointerdown', pointerSelect);
    plot.addEventListener('keydown', event => {
      const next = { ArrowLeft: index - 1, ArrowDown: index - 1, ArrowRight: index + 1, ArrowUp: index + 1, Home: 0, End: points.length - 1 }[event.key];
      if (next === undefined) return;
      event.preventDefault();
      choose(clamp(next, 0, points.length - 1));
    });
    modeButtons.forEach(button => button.addEventListener('click', () => {
      series = button.dataset.dseries;
      modeButtons.forEach(item => item.setAttribute('aria-pressed', String(item === button)));
      root.querySelector('[data-chart-legend]').textContent = series === 'cum' ? root.dataset.cumulativeLegend : root.dataset.legend;
      root.querySelector('[data-chart-loss]').hidden = series === 'cum';
      draw();
    }));
    function updateZoomControls() {
      if (!zoomText) return;
      zoomText.textContent = '%' + Math.round(zoom * 100);
      zoomButtons.forEach(button => { button.disabled = Number(button.dataset.dzoom) < 0 ? zoom === 1 : zoom === 4 || countVisible() <= 3; });
    }
    zoomButtons.forEach(button => button.addEventListener('click', () => {
      zoom = clamp(zoom + Number(button.dataset.dzoom) * .25, 1, 4);
      windowStart = clamp(index - Math.floor(countVisible() / 2), 0, points.length - countVisible());
      updateZoomControls();
      draw();
    }));

    updateZoomControls();
    draw();
    new ResizeObserver(draw).observe(plot);
  }

  for (const composition of document.querySelectorAll('[data-profit-composition]')) {
    const buttons = [...composition.querySelectorAll('[data-profit-choice]')];
    const segments = [...composition.querySelectorAll('[data-profit-hit]')];
    if (buttons.length === 0) continue;
    const fields = {
      label: composition.querySelector('[data-profit-label]'),
      amount: composition.querySelector('[data-profit-amount]'),
      ratio: composition.querySelector('[data-profit-ratio]'),
      description: composition.querySelector('[data-profit-description]'),
    };

    function select(choice) {
      buttons.forEach(button => button.setAttribute('aria-pressed', String(button === choice)));
      segments.forEach(segment => segment.classList.toggle('is-selected', segment.dataset.profitHit === choice.dataset.profitChoice));
      for (const [key, field] of Object.entries(fields)) field.textContent = choice.dataset[key];
    }

    buttons.forEach(button => button.addEventListener('click', () => select(button)));
    segments.forEach(segment => segment.addEventListener('click', () => {
      const button = buttons.find(choice => choice.dataset.profitChoice === segment.dataset.profitHit);
      if (button) select(button);
    }));
  }

  document.querySelectorAll('[data-finance-chart]').forEach(mount);
})();
