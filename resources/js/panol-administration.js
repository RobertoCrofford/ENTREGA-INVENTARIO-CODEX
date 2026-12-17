import { Modal } from 'bootstrap';

const modals = [...document.querySelectorAll('.panol-admin-modal')];

modals.forEach((element) => {
    document.body.append(element);
    const modal = Modal.getOrCreateInstance(element);
    const main = element.querySelector('[data-admin-access-main]');
    const panels = [...element.querySelectorAll('[data-admin-revoke-panel]')];
    const accessTitle = element.querySelector('[data-admin-access-title]');
    const originalTitle = accessTitle?.textContent;
    let revokeTrigger = null;

    const resetRevocation = () => {
        if (main) main.hidden = false;
        if (accessTitle) accessTitle.textContent = originalTitle;
        panels.forEach((panel) => { panel.hidden = true; });
    };

    element.querySelectorAll('[data-admin-revoke]').forEach((button) => {
        button.addEventListener('click', () => {
            const panel = panels.find((candidate) => candidate.dataset.adminRevokePanel === button.dataset.adminRevoke);
            if (!panel) return;
            revokeTrigger = button;
            if (main) main.hidden = true;
            if (accessTitle) accessTitle.textContent = 'Revocar acceso';
            panel.hidden = false;
            panel.querySelector('[data-admin-revoke-heading]')?.focus();
        });
    });

    element.querySelectorAll('[data-admin-revoke-cancel]').forEach((button) => {
        button.addEventListener('click', () => {
            resetRevocation();
            revokeTrigger?.focus();
        });
    });

    element.addEventListener('hidden.bs.modal', () => {
        resetRevocation();
        if (element.hasAttribute('data-admin-open')) {
            document.querySelector(`[data-bs-target="#${element.id}"]`)?.focus();
            element.removeAttribute('data-admin-open');
        }
    });

    if (element.hasAttribute('data-admin-open')) modal.show();
});

document.querySelectorAll('[data-admin-auto-submit]').forEach((select) => {
    select.addEventListener('change', () => select.form?.requestSubmit());
});
