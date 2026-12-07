/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Écran Diaporamas : diaporamas cochés dans la liste, partagés d'un coup depuis la carte « Partager la sélection ».
 * Le nombre de diaporamas cochés s'affiche, et le bouton reste inactif tant qu'aucun ne l'est.
 */
export default class extends Controller {
    static targets = ['box', 'count', 'submit'];

    connect() {
        this.update();
    }

    update() {
        const checked = this.boxTargets.filter((box) => box.checked).length;
        if (this.hasCountTarget) {
            this.countTarget.textContent = checked === 0
                ? 'Aucun diaporama coché : cochez ceux à partager dans la liste.'
                : `${checked} diaporama${checked > 1 ? 's' : ''} coché${checked > 1 ? 's' : ''}`;
        }
        if (this.hasSubmitTarget) this.submitTarget.disabled = checked === 0;
    }
}
