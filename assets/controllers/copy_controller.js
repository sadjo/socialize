import { Controller } from '@hotwired/stimulus';
import { toast } from '../lib/toast.js';
import { t } from '../lib/i18n.js';

/* Copie un texte (lien, adresse du fédivers) dans le presse-papiers. */
export default class extends Controller {
    static values = { text: String, toast: String };

    async copy() {
        const label = this.element.getAttribute('aria-label');
        try {
            await navigator.clipboard.writeText(this.textValue);
            this.element.setAttribute('aria-label', t('Copié'));
            this.element.classList.add('copied');
            toast(this.toastValue || t('Copié !'));
        } catch {
            window.prompt(t('Copiez ce texte :'), this.textValue);
        }
        setTimeout(() => {
            this.element.classList.remove('copied');
            if (label) this.element.setAttribute('aria-label', label);
        }, 1500);
    }
}
