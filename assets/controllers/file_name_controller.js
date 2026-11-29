import { Controller } from '@hotwired/stimulus';

/*
 * Shows the name of the file chosen in a file input in another element (the custom "Elegir fichero" boxes of the import screens),
 * or a text for "none" when the choice is cleared. On the <input type="file">:
 *   data-controller="file-name" data-action="change->file-name#show"
 *   data-file-name-output-value="<id of the element>" data-file-name-empty-value="Ningún fichero seleccionado"
 * Replaces the inline onchange the Content Security Policy does not allow.
 */
export default class extends Controller {
    static values = { output: String, empty: String };

    show() {
        const output = document.getElementById(this.outputValue);
        if (output) {
            output.textContent = this.element.files?.[0]?.name ?? this.emptyValue;
        }
    }
}
