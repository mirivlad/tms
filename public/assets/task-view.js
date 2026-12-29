(() => {
    const button = document.querySelector('[data-copy-task-link]');
    const input = document.querySelector('[data-task-permalink]');
    const status = document.querySelector('[data-copy-task-link-status]');
    if (!(button instanceof HTMLButtonElement) || !(input instanceof HTMLInputElement)) return;

    const message = (text) => {
        if (status instanceof HTMLElement) status.textContent = text;
    };

    button.addEventListener('click', async () => {
        const value = input.value;
        const copiedLabel = button.dataset.copiedLabel || 'Link copied';
        const failedLabel = button.dataset.copyFailedLabel || 'Select the link and copy it manually.';
        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(value);
            } else {
                input.focus();
                input.select();
                if (!document.execCommand('copy')) throw new Error('copy failed');
            }
            message(copiedLabel);
        } catch {
            input.focus();
            input.select();
            message(failedLabel);
        }
    });
})();
