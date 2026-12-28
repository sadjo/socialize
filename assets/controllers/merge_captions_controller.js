import { Controller } from '@hotwired/stimulus';

/*
 * Légende d'un regroupement : cocher ou décocher une légende la met ou la retire du texte, dans l'ordre des
 * publications, séparées par une ligne vide. Le texte reste ensuite modifiable à la main.
 */
export default class extends Controller {
    static targets = ['caption', 'choice'];

    compose() {
        const kept = [];
        this.choiceTargets.forEach((choice) => {
            const text = choice.dataset.caption.trim();
            if (choice.checked && text !== '' && !kept.includes(text)) {
                kept.push(text);
            }
        });
        this.captionTarget.value = kept.join('\n\n');
    }
}
