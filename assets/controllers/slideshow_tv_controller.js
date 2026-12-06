/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Lecteur du diaporama sur un téléviseur : reçoit les commandes du téléphone (interrogation du serveur toutes les
 * secondes) et les passe au lecteur (contrôleur slideshow, sur le même élément) ; lui renvoie l'état du lecteur.
 */
const POLL = 1000;
const REPORT = 3000;

export default class extends Controller {
    static values = { commands: String, state: String, home: String };

    connect() {
        this.seq = 0;
        this.reportedAt = 0;
        this.poll();
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    get player() {
        return this.application.getControllerForElementAndIdentifier(this.element, 'slideshow');
    }

    async poll() {
        try {
            const response = await fetch(`${this.commandsValue}?apres=${this.seq}&t=${Date.now()}`, { cache: 'no-store' });
            // Téléphone relié à un autre téléviseur, ou télécommande expirée : retour à l'écran d'attente.
            if (response.status === 404) return window.location.replace(this.homeValue);
            const { commands } = await response.json();
            commands.forEach((command) => {
                this.seq = Math.max(this.seq, command.seq);
                this.run(command.action);
            });
            if (commands.length > 0 || Date.now() - this.reportedAt > REPORT) this.report();
        } catch {
            // Réseau coupé un instant : nouvel essai au prochain tour.
        }
        this.timer = setTimeout(() => this.poll(), POLL);
    }

    run(action) {
        const player = this.player;
        if (!player) return;
        const waiting = !player.startTarget.hidden;
        const ended = !player.endTarget.hidden;
        if (action === 'start' || (action === 'toggle' && (waiting || ended))) {
            if (waiting) player.start();
            else if (ended) player.replay();
            else if (player.paused) player.togglePause();
        } else if (action === 'toggle') player.togglePause();
        else if (action === 'next') player.next();
        else if (action === 'prev') player.prev();
        else if (action === 'stop') player.finish();
        else if (action === 'mute') player.toggleMute();
    }

    /* État pour la télécommande ; envoyé un peu après une commande, le temps que le lecteur l'applique. */
    report() {
        this.reportedAt = Date.now();
        setTimeout(() => {
            const player = this.player;
            if (!player) return;
            fetch(this.stateValue, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    index: player.index,
                    total: player.slides.length,
                    started: player.startTarget.hidden,
                    playing: player.playing,
                    paused: player.paused,
                    ended: !player.endTarget.hidden,
                    muted: player.muted,
                    seq: this.seq,
                }),
            }).catch(() => {});
        }, 300);
    }
}
