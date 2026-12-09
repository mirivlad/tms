(() => {
    const form = document.querySelector('[data-bulk-form]');
    if (!form) return;

    const rows = [...document.querySelectorAll('[data-bulk-task]')];
    const toggleAll = document.querySelector('[data-bulk-select-all]');
    const count = form.querySelector('[data-bulk-count]');
    const submit = form.querySelector('[data-bulk-submit]');
    const actionRadios = [...form.querySelectorAll('input[name="action"]')];
    const actionFields = [...form.querySelectorAll('[data-bulk-field]')];
    const deadlineRadios = [...form.querySelectorAll('input[name="deadline_type"]')];
    const customDeadline = form.querySelector('[data-bulk-custom-deadline]');

    const selected = () => rows.filter((row) => row.checked);
    const statusSelect = form.querySelector('[data-bulk-status]');
    const statusCount = form.querySelector('[data-bulk-status-count]');
    const statusGroups = statusSelect ? [...statusSelect.querySelectorAll('optgroup')].map(group => group.cloneNode(true)) : [];
    const currentAction = () => actionRadios.find(radio => radio.checked)?.value || '';
    const refreshStatusCount = () => {
        const scope = statusSelect?.selectedOptions[0]?.parentElement?.dataset.projectId;
        if (statusCount) statusCount.textContent = scope === undefined ? '' :
            (statusCount.dataset.label || '{count}').replace('{count}', String(selected().filter(row => row.dataset.projectId === scope).length));
        if (submit) submit.disabled = selected().length === 0 || (currentAction() === 'update_status' && !statusSelect?.value);
    };
    const refreshStatuses = () => {
        if (!statusSelect) return;
        const previous = statusSelect.value;
        const scopes = new Map();
        selected().forEach(row => scopes.set(row.dataset.projectId, (scopes.get(row.dataset.projectId) || 0) + 1));
        statusSelect.querySelectorAll('optgroup').forEach(group => group.remove());
        statusGroups.filter(group => scopes.has(group.dataset.projectId) && group.children.length > 0)
            .forEach(group => {
                const copy = group.cloneNode(true);
                copy.label = group.label + ' (' + scopes.get(group.dataset.projectId) + ')';
                statusSelect.append(copy);
            });
        statusSelect.value = [...statusSelect.options].some(option => option.value === previous) ? previous : '';
        refreshStatusCount();
    };
    statusSelect?.addEventListener('change', refreshStatusCount);
    const refreshSelection = () => {
        const n = selected().length;
        if (count) count.textContent = String(n);
        form.hidden = n === 0;
        refreshStatuses();
        if (toggleAll) {
            toggleAll.checked = rows.length > 0 && n === rows.length;
            toggleAll.indeterminate = n > 0 && n < rows.length;
        }
    };

    const refreshAction = () => {
        const action = actionRadios.find((radio) => radio.checked)?.value || '';
        actionFields.forEach((field) => { field.hidden = field.dataset.bulkField !== action; });
        if (statusSelect) {
            statusSelect.disabled = action !== 'update_status';
            statusSelect.required = action === 'update_status';
        }
        refreshStatusCount();
    };

    const refreshDeadline = () => {
        if (!customDeadline) return;
        customDeadline.disabled = !deadlineRadios.some((radio) => radio.checked && radio.value === 'custom');
    };

    toggleAll?.addEventListener('change', () => {
        rows.forEach((row) => { row.checked = toggleAll.checked; });
        refreshSelection();
    });
    rows.forEach((row) => row.addEventListener('change', refreshSelection));
    actionRadios.forEach((radio) => radio.addEventListener('change', refreshAction));
    deadlineRadios.forEach((radio) => radio.addEventListener('change', refreshDeadline));

    form.addEventListener('submit', (event) => {
        if (selected().length === 0) {
            event.preventDefault();
            return;
        }
        const action = actionRadios.find((radio) => radio.checked)?.value || '';
        if (action === 'delete' && !window.confirm(form.dataset.deleteConfirm || 'Delete selected tasks?')) {
            event.preventDefault();
        }
    });

    refreshSelection();
    refreshAction();
    refreshDeadline();
})();
