import { Controller } from '@hotwired/stimulus';
import { confirmDialog } from '../utils/confirm_dialog.js';

/*
 * Asks before submitting a destructive form (delete): listens via delegation for clicks on ".js-confirm-trigger" inside a
 * ".js-confirm-form" with "data-confirm", and submits the form only if the person accepts the dialog (utils/confirm_dialog.js,
 * which reads its button texts from this controller's values in the layout).
 *
 * Loaded eagerly, and the layout's guard (layouts/app.html.twig) holds back any such click made before it connects: connect()
 * lifts the guard and asks about that click, so a delete button pressed while the page loads never submits unasked.
 */
export default class extends Controller {
    static values = {
        cancel: String,
        confirm: String,
        close: String,
    };

    connect() {
        this.onTriggerClick = (event) => this.handleTrigger(event);
        this.element.addEventListener('click', this.onTriggerClick);
        document.documentElement.dataset.confirmReady = '1';

        const pending = window.__pendingConfirmTrigger;
        window.__pendingConfirmTrigger = null;
        const form = pending?.isConnected && this.element.contains(pending) ? pending.closest('.js-confirm-form') : null;
        if (form) {
            this.open(form, pending);
        }
    }

    disconnect() {
        this.element.removeEventListener('click', this.onTriggerClick);
        delete document.documentElement.dataset.confirmReady;
    }

    handleTrigger(event) {
        const trigger = event.target.closest('.js-confirm-trigger');
        if (!trigger || !this.element.contains(trigger)) {
            return;
        }
        const form = trigger.closest('.js-confirm-form');
        if (!form) {
            return;
        }
        // Forms with a Live action are handled by the component's own script
        // (StayDetailComponent), which stops the click's propagation before it
        // reaches here. Here we only handle regular POST forms (including
        // Live listings such as centres or teachers, which have no script of
        // their own and used to be submitted without confirmation).
        if (form.dataset.liveAction) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        this.open(form, trigger);
    }

    // A form with several submit buttons (e.g. "Aprobar"/"Rechazar" seleccionadas) can give each
    // trigger its own data-confirm/data-confirm-label, and the clicked button is kept as the
    // submitter so its name=value still reaches the server.
    async open(form, trigger = null) {
        if (this.asking) {
            return;
        }
        this.asking = true;
        const submitter = trigger && trigger.type === 'submit' && trigger.form === form ? trigger : null;
        try {
            const accepted = await confirmDialog(trigger?.dataset.confirm || form.dataset.confirm || '', {
                acceptLabel: trigger?.dataset.confirmLabel || form.dataset.confirmLabel || '',
            });
            if (!accepted || !form.isConnected) {
                return;
            }
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit(submitter || undefined);
            } else {
                form.submit();
            }
        } finally {
            this.asking = false;
        }
    }
}
