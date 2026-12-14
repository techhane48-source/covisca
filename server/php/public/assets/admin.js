for (const table of document.querySelectorAll('.adm-console .content table')) {
    const wrapper = document.createElement('div');
    wrapper.className = 'adm-table-scroll';
    table.before(wrapper);
    wrapper.append(table);

    const resize = new ResizeObserver(() => {
        if (wrapper.scrollWidth > wrapper.clientWidth) {
            wrapper.tabIndex = 0;
            wrapper.setAttribute('role', 'region');
            wrapper.setAttribute('aria-label', table.closest('.card')?.querySelector('h2')?.textContent || 'Tablo');
        } else {
            wrapper.removeAttribute('tabindex');
            wrapper.removeAttribute('role');
            wrapper.removeAttribute('aria-label');
        }
    });
    resize.observe(wrapper);
    resize.observe(table);
}
