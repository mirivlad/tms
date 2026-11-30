(() => {
    const list = document.querySelector('[data-dashboard-layout-list]');
    if (!list) return;
    let dragged = null;
    const update = () => {
        const rows = [...list.querySelectorAll('[data-widget-setting]')];
        rows.forEach((row, i) => {
            row.querySelector('[data-widget-up]').disabled = i === 0;
            row.querySelector('[data-widget-down]').disabled = i === rows.length - 1;
        });
    };
    list.addEventListener('click', event => {
        const button = event.target.closest('button');
        const row = button?.closest('[data-widget-setting]');
        if (!row) return;
        if (button.hasAttribute('data-widget-up') && row.previousElementSibling) {
            list.insertBefore(row, row.previousElementSibling);
        } else if (button.hasAttribute('data-widget-down') && row.nextElementSibling) {
            list.insertBefore(row.nextElementSibling, row);
        } else return;
        update();
        if (!button.disabled) button.focus();
        else row.querySelector(button.hasAttribute('data-widget-up') ? '[data-widget-down]' : '[data-widget-up]').focus();
    });
    list.addEventListener('dragstart', event => {
        const handle = event.target.closest('[data-widget-drag]');
        if (!handle || !event.dataTransfer) return;
        dragged = handle.closest('[data-widget-setting]');
        dragged.classList.add('is-dragging');
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', dragged.dataset.widgetSetting);
    });
    list.addEventListener('dragover', event => {
        if (!dragged) return;
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
    });
    list.addEventListener('drop', event => {
        if (!dragged) return;
        event.preventDefault();
        const target = event.target.closest('[data-widget-setting]');
        if (target && target !== dragged) {
            const rect = target.getBoundingClientRect();
            list.insertBefore(dragged, event.clientY < rect.top + rect.height / 2 ? target : target.nextElementSibling);
        }
        update();
    });
    list.addEventListener('dragend', () => {
        dragged?.classList.remove('is-dragging');
        dragged = null;
        update();
    });
    update();
})();
