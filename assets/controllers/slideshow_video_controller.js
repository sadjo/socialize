/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { t } from '../lib/i18n.js';

/*
 * Télécommande du diaporama en vidéo (prototype). La vidéo, fabriquée par le serveur, est diffusée en HLS pendant sa
 * fabrication : son état (avancement, chapitres, miniatures) est lu dans manifest.json toutes les quelques secondes.
 *
 * Un écran par mode, sur la même vidéo (on passe de l'un à l'autre en reprenant à la diapositive en cours) :
 * - HDMI : le téléphone lit la vidéo ; suivante, précédente et le carrousel y sautent directement.
 * - AirPlay : le récepteur lit la vidéo lui-même, ne suit pas les sauts et ne dit pas toujours où il en est. Lecture
 *   et pause seulement ; une miniature du carrousel lui envoie une nouvelle liste de lecture qui commence à cette
 *   diapositive. La diapositive en cours est alors estimée d'après le temps de lecture.
 */
const POLL = 2000;
/* Secondes fabriquées avant de proposer la lecture (quelques segments HLS et un peu d'avance). */
const PLAYABLE_AFTER = 10;
/* Marge gardée avant la fin de la partie fabriquée, pour ne pas sauter dans un segment pas encore écrit. */
const SAFETY = 4;
/* Après un geste dans le carrousel, il ne suit plus la lecture pendant ce délai (ms). */
const CAROUSEL_HOLD = 5000;

export default class extends Controller {
    static targets = ['video', 'status', 'made', 'played', 'count', 'toggle', 'control', 'airplay', 'wireless', 'stillWireless', 'carousel', 'thumb'];
    static values = { mode: String, start: Number, resume: Boolean, playlist: String, manifest: String, from: String };

    connect() {
        this.manifest = null;
        this.base = 0;
        this.current = -1;
        this.clock = { position: 0, at: performance.now(), running: false };
        this.lastTime = { value: 0, at: 0 };
        this.heldUntil = 0;
        this.hlsSupported = this.videoTarget.canPlayType('application/vnd.apple.mpegurl') !== '';
        if (this.hasAirplayTarget) this.airplayTarget.hidden = !window.WebKitPlaybackTargetAvailabilityEvent;
        this.mediaSession();
        this.poll();
        this.ticker = setInterval(() => this.render(), 1000);
    }

    disconnect() {
        clearTimeout(this.pollTimer);
        clearTimeout(this.startTimer);
        clearInterval(this.ticker);
        this.stopPlayback();
    }

    /*
     * Arrête la lecture et libère la vidéo : en AirPlay, le téléviseur s'arrête aussi (sinon le récepteur continuerait
     * à la lire après le départ de la page, par exemple en passant en HDMI).
     */
    stopPlayback() {
        const video = this.videoTarget;
        if (!video.getAttribute('src')) return;
        video.pause();
        video.removeAttribute('src');
        video.load();
    }

    /* ---------- Mode : HDMI (le téléphone lit) ou AirPlay (le récepteur lit), un écran chacun ---------- */

    airplayMode() {
        return this.modeValue === 'airplay';
    }

    /*
     * Passage à l'autre mode : même vidéo, reprise à la diapositive en cours. Si la vidéo part encore vers un récepteur
     * AirPlay, il faut d'abord le quitter : une page ne peut pas couper AirPlay elle-même (le récepteur continue sinon
     * de lire, et iOS garde la sortie AirPlay pour la vidéo suivante). Le sélecteur s'ouvre ; le passage se fait dès
     * que « iPhone » y est choisi.
     */
    switchMode(event) {
        if (!this.manifest || !this.videoTarget.src) return;
        event.preventDefault();
        const url = new URL(event.currentTarget.href, window.location.href);
        url.searchParams.set('a', String(this.index()));
        this.pendingSwitch = url.toString();
        if (this.videoTarget.webkitCurrentPlaybackTargetIsWireless && this.videoTarget.webkitShowPlaybackTargetPicker) {
            this.say(t('Pour arrêter AirPlay, choisissez « iPhone » dans la liste.'));
            this.videoTarget.webkitShowPlaybackTargetPicker();
            return;
        }
        this.leave();
    }

    leave() {
        const url = this.pendingSwitch;
        this.pendingSwitch = null;
        this.stopPlayback();
        window.location.assign(url);
    }

    /* Sortie AirPlay choisie ou quittée : passage de mode en attente, avertissement de l'écran HDMI. */
    wirelessChanged() {
        if (this.pendingSwitch && !this.videoTarget.webkitCurrentPlaybackTargetIsWireless) return this.leave();
        this.render();
    }

    /*
     * Centre de contrôle et écran verrouillé : en plein écran sur l'adaptateur HDMI, la page n'est plus visible ; les
     * boutons piste suivante/précédente du système passent d'une diapositive à l'autre.
     */
    mediaSession() {
        const session = navigator.mediaSession;
        if (!session?.setActionHandler) return;
        const handlers = {
            play: () => this.videoTarget.play().catch(() => {}),
            pause: () => this.videoTarget.pause(),
            // Suivante et précédente : en HDMI seulement (en AirPlay, lecture et pause seulement).
            ...(this.airplayMode() ? {} : { nexttrack: () => this.next(), previoustrack: () => this.prev() }),
        };
        Object.entries(handlers).forEach(([action, handler]) => {
            try { session.setActionHandler(action, handler); } catch { /* action inconnue de ce navigateur */ }
        });
        if (window.MediaMetadata) session.metadata = new MediaMetadata({ title: document.title.split(' · ')[0] });
    }

    /* ---------- Fabrication ---------- */

    async poll() {
        try {
            const response = await fetch(`${this.manifestValue}?t=${Date.now()}`, { cache: 'no-store' });
            if (response.ok) this.manifest = await response.json();
            else if (response.status === 404) return this.say(t('Cette vidéo n’existe plus : relancez-la depuis les réglages.'));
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
        if (m.status === 'failed') return this.say(`${t(m.error || 'La vidéo n’a pas pu être fabriquée.')}${m.detail ? ` (${m.detail})` : ''}`);
        const playable = m.status === 'ready' || m.rendered >= Math.min(PLAYABLE_AFTER, m.duration);
        if (playable && !this.videoTarget.src) {
            if (!this.hlsSupported) {
                this.say(t('Ce navigateur ne lit pas ce format de vidéo : ouvrez cette page sur iPhone, iPad ou Mac (Safari).'));
            } else {
                this.begin();
                this.controlTargets.forEach((button) => { button.disabled = false; });
            }
        }
        if (this.hlsSupported || !playable) {
            this.say(m.status === 'ready'
                ? t('Vidéo prête · %duration%', { '%duration%': this.clockText(m.duration) })
                : playable
                    ? t('Fabrication en cours (%progress% %) · vous pouvez lancer la lecture', { '%progress%': m.progress })
                    : t('Fabrication de la vidéo… %progress% %', { '%progress%': m.progress }));
        }
        this.render();
    }

    /*
     * Première source : la vidéo entière, ou (en venant de l'autre mode) la reprise à une diapositive, si elle est
     * déjà fabriquée.
     */
    async begin() {
        const index = this.startValue;
        const target = this.manifest.chapters?.[index];
        // En HDMI après un passage depuis AirPlay, la lecture reprend d'elle-même.
        if (!this.airplayMode() && this.resumeValue) this.autoplay();
        if (index > 0 && target !== undefined && target <= this.reachable()) {
            if (!this.airplayMode()) return this.source(this.playlistValue, 0, target + 0.6);
            const from = await this.fromPlaylist(index);
            if (from) return this.source(from.url, from.offset);
        }
        this.source(this.playlistValue, 0);
    }

    /*
     * Nouvelle source (vidéo entière, ou liste qui commence à une diapositive, `base` secondes après le début), lue à
     * partir de `at` secondes de cette source.
     */
    source(url, base, at = 0) {
        const video = this.videoTarget;
        this.base = base;
        this.lastTime = { value: 0, at: 0 };
        this.clock = { position: base + at, at: performance.now(), running: false };
        // Liste encore ouverte : Safari la prend pour un direct et part de la fin déjà fabriquée ; retour au début voulu
        // (à nouveau quand la lecture est possible, si le premier saut a été ignoré).
        const seek = () => { if (Math.abs(video.currentTime - at) > 1) video.currentTime = at; };
        video.addEventListener('loadedmetadata', seek, { once: true });
        video.addEventListener('canplay', seek, { once: true });
        video.src = url;
    }

    /*
     * HDMI : lecture lancée dès que possible. Safari peut la refuser (page ouverte sans geste, par exemple en venant de
     * l'écran AirPlay) : la commande de lecture de la vidéo suffit alors.
     */
    autoplay() {
        const video = this.videoTarget;
        video.addEventListener('canplay', () => {
            video.play().catch(() => this.say(t('Touchez ▶ sur la vidéo pour lancer la lecture.')));
        }, { once: true });
    }

    /* Liste qui commence à une diapositive (pour AirPlay) : adresse et début, dans la vidéo entière ; null si pas prête. */
    async fromPlaylist(index) {
        const url = this.fromValue.replace(/\/0\.m3u8$/, `/${index}.m3u8`);
        const response = await fetch(url, { cache: 'no-store' });
        if (!response.ok) return null;
        return { url, offset: index === 0 ? 0 : parseFloat(response.headers.get('X-Playlist-Offset') || '0') };
    }

    /* ---------- Position de lecture ---------- */

    /* Lecture lancée ou arrêtée (événements de la vidéo) : l'horloge d'estimation suit. */
    playback(event) {
        // Après un saut en AirPlay, l'horloge attend que le téléviseur reprenne vraiment (voir jump).
        if (this.startTimer) {
            if (event?.type !== 'playing') return this.render();
            this.startClock();
        }
        const position = this.position();
        this.clock = { position, at: performance.now(), running: !this.videoTarget.paused && !this.videoTarget.ended };
        this.render();
    }

    startClock() {
        clearTimeout(this.startTimer);
        this.startTimer = null;
        this.clock = { position: this.clock.position, at: performance.now(), running: !this.videoTarget.paused };
        this.render();
    }

    /*
     * Instant de la vidéo entière en cours de lecture. HDMI : le temps de la vidéo. AirPlay : estimé depuis le dernier
     * lancement (horloge remise à l'heure à chaque saut, arrêtée par la pause) ; le temps renvoyé par le récepteur n'est
     * pas fiable (AirCast continue de compter l'ancienne vidéo après un changement de liste).
     */
    position() {
        const video = this.videoTarget;
        const now = performance.now();
        if (!this.airplayMode()) {
            if (video.currentTime !== this.lastTime.value) this.lastTime = { value: video.currentTime, at: now };
            if (this.lastTime.value > 0.2 && now - this.lastTime.at < 3000) return this.base + video.currentTime;
        }
        return this.clock.position + (this.clock.running ? (now - this.clock.at) / 1000 : 0);
    }

    /* Diapositive affichée : dernier chapitre commencé. */
    index(position = this.position()) {
        const chapters = this.manifest?.chapters || [];
        let index = 0;
        chapters.forEach((start, i) => { if (start <= position + 0.05) index = i; });
        return index;
    }

    /* ---------- Affichage ---------- */

    render() {
        const m = this.manifest;
        const video = this.videoTarget;
        const position = this.position();
        if (m?.duration) {
            this.madeTarget.style.width = `${Math.min(100, (m.rendered / m.duration) * 100)}%`;
            this.playedTarget.style.width = `${Math.min(100, (position / m.duration) * 100)}%`;
            this.countTarget.textContent = `${this.index(position) + 1} / ${m.chapters.length}`;
            this.renderCarousel(this.index(position));
        }
        const playing = !video.paused && !video.ended;
        if (this.hasToggleTarget) {
            this.toggleTarget.querySelector('use').setAttribute('href', playing ? '#i-pause' : '#i-play');
            this.toggleTarget.setAttribute('aria-label', playing ? t('Mettre en pause') : t('Lire'));
        }
        const wireless = !!video.webkitCurrentPlaybackTargetIsWireless;
        if (this.hasWirelessTarget) this.wirelessTarget.hidden = !wireless;
        if (this.hasStillWirelessTarget) this.stillWirelessTarget.hidden = !wireless;
    }

    /* Miniature en cours mise en avant et amenée au centre (sauf juste après un geste dans le carrousel). */
    renderCarousel(index) {
        const reachable = this.reachable();
        const chapters = this.manifest.chapters;
        this.thumbTargets.forEach((thumb, i) => {
            thumb.classList.toggle('on', i === index);
            thumb.classList.toggle('later', chapters[i] > reachable);
            if (i === index) thumb.setAttribute('aria-current', 'true');
            else thumb.removeAttribute('aria-current');
        });
        if (index !== this.current && performance.now() > this.heldUntil) {
            this.thumbTargets[index]?.scrollIntoView({ behavior: this.current < 0 ? 'auto' : 'smooth', block: 'nearest', inline: 'center' });
        }
        this.current = index;
    }

    holdCarousel() {
        this.heldUntil = performance.now() + CAROUSEL_HOLD;
    }

    availability(event) {
        if (this.hasAirplayTarget) this.airplayTarget.hidden = event.availability !== 'available';
    }

    /* ---------- Commandes ---------- */

    toggle() {
        const video = this.videoTarget;
        if (video.paused || video.ended) video.play().catch(() => {});
        else video.pause();
    }

    next() {
        this.jump(this.index() + 1);
    }

    prev() {
        const chapters = this.manifest?.chapters || [];
        const index = this.index();
        // Plus de 2 s dans la diapositive : retour à son début ; sinon, la précédente.
        this.jump(this.position() - chapters[index] > 2 ? index : Math.max(0, index - 1));
    }

    pick({ params: { index } }) {
        this.heldUntil = 0;
        this.jump(index);
    }

    /* Saut à une diapositive : dans la vidéo (HDMI), ou nouvelle liste qui commence à elle (AirPlay). */
    async jump(index) {
        const chapters = this.manifest?.chapters || [];
        const target = chapters[index];
        if (target === undefined || !this.videoTarget.src) return;
        if (target > this.reachable()) return this.flash(t('Cette partie n’est pas encore fabriquée.'));
        // Juste après le début du fondu : la nouvelle diapositive apparaît aussitôt.
        const at = target + 0.6;

        if (!this.airplayMode() && at >= this.base) {
            this.videoTarget.currentTime = at - this.base;
            this.clock = { position: at, at: performance.now(), running: !this.videoTarget.paused };
            return this.render();
        }
        try {
            const from = await this.fromPlaylist(index);
            if (!from) return this.flash(t('Cette partie n’est pas encore fabriquée.'));
            this.source(from.url, from.offset);
            this.videoTarget.play().catch(() => {});
            // Le téléviseur recharge la liste : l'horloge part quand il reprend (« playing »), au plus tard dans 3 s.
            clearTimeout(this.startTimer);
            this.clock = { position: this.base, at: performance.now(), running: false };
            this.startTimer = setTimeout(() => this.startClock(), 3000);
            this.flash(t('Lecture à partir de la diapositive %n%…', { '%n%': index + 1 }));
            this.render();
        } catch {
            this.flash(t('Pas de réseau : réessayez.'));
        }
    }

    /* Dernier instant où sauter sans attendre : fin de la partie fabriquée, moins une marge. */
    reachable() {
        const m = this.manifest;
        if (!m) return 0;
        return m.status === 'ready' ? m.duration : Math.max(0, m.rendered - SAFETY);
    }

    airplay() {
        if (this.videoTarget.webkitShowPlaybackTargetPicker) this.videoTarget.webkitShowPlaybackTargetPicker();
        else this.flash(t('AirPlay n’est disponible que dans Safari, sur iPhone, iPad ou Mac.'));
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

    clockText(seconds) {
        const s = Math.round(seconds);
        return t('%min% min %s% s', { '%min%': Math.floor(s / 60), '%s%': String(s % 60).padStart(2, '0') });
    }
}
