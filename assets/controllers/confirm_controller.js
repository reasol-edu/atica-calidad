import { Controller } from '@hotwired/stimulus';
import { confirmDialog } from '../utils/confirm_dialog.js';

/*
 * Asks before submitting a destructive form (delete): listens via delegation for clicks on ".js-confirm-trigger" inside a
 * ".js-confirm-form" with "data-confirm", and submits the form only if the person accepts the dialog (utils/confirm_dialog.js,
 * which reads its button texts from this controller's values in the layout).
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        cancel: String,
        confirm: String,
        close: String,
    };

    connect() {
        this.onTriggerClick = (event) => this.handleTrigger(event);
        this.element.addEventListener('click', this.onTriggerClick);
    }

    disconnect() {
        this.element.removeEventListener('click', this.onTriggerClick);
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
