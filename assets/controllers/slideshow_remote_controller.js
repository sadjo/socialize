/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Télécommande du diaporama joué par un téléviseur : envoie les commandes au serveur, où le téléviseur les lit, et
 * affiche l'état qu'il y dépose (diapositive, pause). Un toucher met aussitôt l'affichage à jour, sans attendre
 * le téléviseur.
 */
const POLL = 1500;
/* Sans nouvelles du téléviseur depuis ce délai (secondes) : il a sans doute fermé la page. */
const STALE = 15;

export default class extends Controller {
    static targets = ['status', 'progress', 'count', 'toggle', 'mute'];
    static values = { command: String, state: String, csrf: String, total: Number };

    connect() {
        this.state = null;
        this.poll();
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    async send({ params: { action } }) {
        this.optimistic(action);
        const body = new FormData();
        body.append('action', action);
        body.append('_token', this.csrfValue);
        try {
            const response = await fetch(this.commandValue, { method: 'POST', body });
            if (!response.ok) this.say('Commande refusée : rechargez la page.');
        } catch {
            this.say('Pas de réseau : commande non envoyée.');
        }
    }

    async poll() {
        try {
            const response = await fetch(`${this.stateValue}?t=${Date.now()}`, { cache: 'no-store' });
            if (response.status === 404) return this.say('Cette télécommande a expiré : relancez le diaporama depuis ses réglages.');
            const { state, now } = await response.json();
            this.state = state ? { ...state, fresh: now - state.at < STALE } : null;
            this.render();
        } catch {
            // Réseau coupé un instant : nouvel essai au prochain tour.
        }
        this.timer = setTimeout(() => this.poll(), POLL);
    }

    /* Le toucher se voit tout de suite ; le téléviseur confirme au tour suivant. */
    optimistic(action) {
        const s = this.state;
        if (!s || !s.started || s.ended) return;
        if (action === 'next') s.index = Math.min(s.total - 1, s.index + 1);
        else if (action === 'prev') s.index = Math.max(0, s.index - 1);
        else if (action === 'toggle') s.paused = !s.paused;
        else if (action === 'mute') s.muted = !s.muted;
        this.render();
    }

    render() {
        const s = this.state;
        const total = s?.total || this.totalValue;
        const playing = s && s.started && !s.ended && !s.paused;
        if (!s || !s.fresh) this.say('En attente du téléviseur… (page ouverte sur le téléviseur ?)');
        else if (!s.started) this.say('Prêt sur le téléviseur : touchez Lecture, ou appuyez sur OK de la télécommande du téléviseur.');
        else if (s.ended) this.say('Diaporama terminé : touchez Lecture pour le revoir.');
        else this.say(s.paused ? 'En pause' : 'Lecture sur le téléviseur');
        const index = s && s.started && !s.ended ? Math.max(0, s.index) : -1;
        this.countTarget.textContent = `${index >= 0 ? index + 1 : '–'} / ${total}`;
        this.progressTarget.style.width = `${index >= 0 ? ((index + 1) / total) * 100 : 0}%`;
        this.toggleTarget.querySelector('use').setAttribute('href', playing ? '#i-pause' : '#i-play');
        this.toggleTarget.setAttribute('aria-label', playing ? 'Mettre en pause' : 'Lire');
        this.muteTarget.querySelector('use').setAttribute('href', s?.muted ? '#i-mute' : '#i-volume');
        this.muteTarget.lastChild.textContent = s?.muted ? 'Remettre le son' : 'Couper le son';
    }

    say(text) {
        if (this.statusTarget.textContent !== text) this.statusTarget.textContent = text;
    }
}
