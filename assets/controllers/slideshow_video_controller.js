/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Télécommande du diaporama en vidéo (prototype). La vidéo, fabriquée par le serveur, est diffusée en HLS pendant sa
 * fabrication : son état (avancement, chapitres) est lu dans manifest.json toutes les quelques secondes. Envoyée en
 * AirPlay (vidéo) ou en plein écran sur un adaptateur HDMI, elle occupe tout le téléviseur ; les boutons sautent
 * d'une diapositive à l'autre, dans la partie déjà fabriquée.
 */
const POLL = 2000;
/* Secondes fabriquées avant de proposer la lecture (deux segments HLS et un peu d'avance). */
const PLAYABLE_AFTER = 10;
/* Marge gardée avant la fin de la partie fabriquée, pour ne pas sauter dans un segment pas encore écrit. */
const SAFETY = 4;

export default class extends Controller {
    static targets = ['video', 'status', 'made', 'played', 'count', 'toggle', 'control', 'airplay', 'wireless'];
    static values = { playlist: String, manifest: String };

    connect() {
        this.manifest = null;
        this.hlsSupported = this.videoTarget.canPlayType('application/vnd.apple.mpegurl') !== '';
        this.airplayTarget.hidden = !window.WebKitPlaybackTargetAvailabilityEvent;
        this.poll();
    }

    disconnect() {
        clearTimeout(this.pollTimer);
    }

    async poll() {
        try {
            const response = await fetch(`${this.manifestValue}?t=${Date.now()}`, { cache: 'no-store' });
            if (response.ok) this.manifest = await response.json();
            else if (response.status === 404) return this.say('Cette vidéo n’existe plus : relancez-la depuis les réglages.');
        } catch {
            // Réseau coupé un instant : nouvel essai au prochain tour.
        }
        this.update();
        if (this.manifest?.status !== 'ready' && this.manifest?.status !== 'failed') {
            this.pollTimer = setTimeout(() => this.poll(), POLL);
        }
    }

    update() {
        const m = this.manifest;
        if (!m) return;
        if (m.status === 'failed') return this.say(`${m.error || 'La vidéo n’a pas pu être fabriquée.'}${m.detail ? ` (${m.detail})` : ''}`);
        const playable = m.status === 'ready' || m.rendered >= Math.min(PLAYABLE_AFTER, m.duration);
        if (playable && !this.videoTarget.src) {
            if (!this.hlsSupported) {
                this.say('Ce navigateur ne lit pas ce format de vidéo : ouvrez cette page sur iPhone, iPad ou Mac (Safari).');
            } else {
                // Liste encore ouverte : Safari la prend pour un direct et part de la fin déjà fabriquée ; retour au début.
                this.videoTarget.addEventListener('loadedmetadata', () => {
                    if (this.videoTarget.currentTime > 1) this.videoTarget.currentTime = 0;
                }, { once: true });
                this.videoTarget.src = this.playlistValue;
                this.controlTargets.forEach((button) => { button.disabled = false; });
            }
        }
        if (this.hlsSupported || !playable) {
            this.say(m.status === 'ready'
                ? `Vidéo prête · ${this.clock(m.duration)}`
                : playable
                    ? `Fabrication en cours (${m.progress} %) · vous pouvez lancer la lecture`
                    : `Fabrication de la vidéo… ${m.progress} %`);
        }
        this.render();
    }

    /* Barre (partie fabriquée, partie lue), compteur de diapositives, bouton lecture/pause, lecture sur le téléviseur. */
    render() {
        const m = this.manifest;
        const video = this.videoTarget;
        if (m?.duration) {
            this.madeTarget.style.width = `${Math.min(100, (m.rendered / m.duration) * 100)}%`;
            this.playedTarget.style.width = `${Math.min(100, (video.currentTime / m.duration) * 100)}%`;
            this.countTarget.textContent = `${this.index() + 1} / ${m.chapters.length}`;
        }
        const playing = !video.paused && !video.ended;
        this.toggleTarget.querySelector('use').setAttribute('href', playing ? '#i-pause' : '#i-play');
        this.toggleTarget.setAttribute('aria-label', playing ? 'Mettre en pause' : 'Lire');
        this.wirelessTarget.hidden = !video.webkitCurrentPlaybackTargetIsWireless;
    }

    availability(event) {
        this.airplayTarget.hidden = event.availability !== 'available';
    }

    toggle() {
        const video = this.videoTarget;
        if (video.paused || video.ended) video.play().catch(() => {});
        else video.pause();
    }

    /* Diapositive affichée : dernier chapitre commencé. */
    index() {
        const chapters = this.manifest?.chapters || [];
        const t = this.videoTarget.currentTime + 0.05;
        let index = 0;
        chapters.forEach((start, i) => { if (start <= t) index = i; });
        return index;
    }

    next() {
        const chapters = this.manifest?.chapters || [];
        const target = chapters[this.index() + 1];
        if (target === undefined) return;
        if (target > this.reachable()) return this.flash('La suite n’est pas encore fabriquée.');
        this.seek(target);
    }

    prev() {
        const chapters = this.manifest?.chapters || [];
        const index = this.index();
        // Plus de 2 s dans la diapositive : retour à son début ; sinon, la précédente.
        const target = this.videoTarget.currentTime - chapters[index] > 2 ? chapters[index] : chapters[Math.max(0, index - 1)];
        this.seek(target ?? 0);
    }

    /* Dernier instant où sauter sans attendre : fin de la partie fabriquée, moins une marge. */
    reachable() {
        const m = this.manifest;
        if (!m) return 0;
        return m.status === 'ready' ? m.duration : Math.max(0, m.rendered - SAFETY);
    }

    seek(seconds) {
        // Juste après le début du fondu : la nouvelle diapositive apparaît aussitôt.
        this.videoTarget.currentTime = Math.max(0, seconds + 0.6);
        this.render();
    }

    airplay() {
        this.videoTarget.webkitShowPlaybackTargetPicker?.();
    }

    /* Adaptateur HDMI : en plein écran, iOS affiche la vidéo seule sur le téléviseur. */
    fullscreen() {
        const video = this.videoTarget;
        if (video.webkitEnterFullscreen) video.webkitEnterFullscreen();
        else video.requestFullscreen?.().catch(() => {});
    }

    say(text) {
        this.statusTarget.textContent = text;
    }

    flash(text) {
        const previous = this.statusTarget.textContent;
        this.say(text);
        clearTimeout(this.flashTimer);
        this.flashTimer = setTimeout(() => { if (this.statusTarget.textContent === text) this.say(previous); }, 2500);
    }

    clock(seconds) {
        const s = Math.round(seconds);
        return `${Math.floor(s / 60)} min ${String(s % 60).padStart(2, '0')} s`;
    }
}
