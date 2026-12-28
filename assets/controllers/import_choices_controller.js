import { Controller } from '@hotwired/stimulus';

/*
 * Choix publication par publication d'un import : seules les listes modifiées sont envoyées. Une archive peut
 * compter des milliers de publications, et PHP ne garde que les 1 000 premiers champs d'un formulaire
 * (max_input_vars) : au-delà, le jeton de sécurité serait perdu et l'import ne partirait pas. Une liste non
 * modifiée garde, côté serveur, le choix déjà enregistré.
 */
export default class extends Controller {
    prune() {
        this.element.querySelectorAll('select[name^="choix["], select[name^="groupe["]').forEach((select) => {
            const initial = Array.from(select.options).find((option) => option.defaultSelected) ?? select.options[0];
            if (initial && select.value === initial.value) {
                select.disabled = true;
            }
        });
    }
}
