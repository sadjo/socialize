/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Écran d'attente du téléviseur : interroge le serveur jusqu'à ce que le téléphone saisisse le code, puis ouvre le
 * diaporama. Code expiré : la page se recharge avec un nouveau code.
 */
const POLL = 2000;

export default class extends Controller {
    static targets = ['status'];
    static values = { status: String, play: String };

    connect() {
        this.poll();
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    async poll() {
        try {
            const response = await fetch(`${this.statusValue}?t=${Date.now()}`, { cache: 'no-store' });
            const { status } = await response.json();
            if (status === 'paired') {
                this.statusTarget.textContent = 'Diaporama reçu : ouverture…';
                window.location.replace(this.playValue);
                return;
            }
            if (status === 'gone') {
                window.location.reload();
                return;
            }
        } catch {
            // Réseau coupé un instant : nouvel essai au prochain tour.
        }
        this.timer = setTimeout(() => this.poll(), POLL);
    }
}
