import { Controller } from '@hotwired/stimulus';

/*
 * Small form behaviours that used to be inline onchange handlers (the Content Security Policy does not allow them). On the field:
 *   data-controller="form-auto" data-action="change->form-auto#submit"   — sends its form as soon as it changes (filters);
 *   data-controller="form-auto" data-action="change->form-auto#enable" data-form-auto-target-value="<id>"
 *                                                                        — a checkbox that enables (checked) or disables the element.
 */
export default class extends Controller {
    static values = { target: String };

    submit() {
        // requestSubmit(): runs the form's own validation and submit listeners, unlike submit().
        this.element.form?.requestSubmit();
    }

    enable() {
        const target = document.getElementById(this.targetValue);
        if (target) {
            target.disabled = !this.element.checked;
        }
    }
}
