/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { t } from '../lib/i18n.js';

/*
 * Écran Diaporamas : diaporamas cochés dans la liste, partagés d'un coup depuis la carte « Partager la sélection ».
 * La carte n'apparaît qu'avec au moins un diaporama coché (sauf après un envoi refusé, pour en montrer l'erreur), avec le
 * nombre de diaporamas cochés.
 */
export default class extends Controller {
    static targets = ['box', 'count', 'submit', 'panel'];

    connect() {
        // Envoi refusé : la carte reste visible pour montrer l'erreur, même si rien n'est coché.
        this.update({ keepErrors: true });
    }

    update({ keepErrors = false } = {}) {
        const checked = this.boxTargets.filter((box) => box.checked).length;
        if (this.hasCountTarget) {
            this.countTarget.textContent = checked === 0
                ? t('Aucun diaporama coché : cochez ceux à partager dans la liste.')
                : (checked > 1 ? t('%n% diaporamas cochés', { '%n%': checked }) : t('%n% diaporama coché', { '%n%': checked }));
        }
        if (this.hasSubmitTarget) this.submitTarget.disabled = checked === 0;
        if (!this.hasPanelTarget) return;
        const errors = keepErrors && this.panelTarget.querySelector('.field-errors, .form-errors');
        this.panelTarget.hidden = checked === 0 && !errors;
    }
}
