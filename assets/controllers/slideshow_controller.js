/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { t } from '../lib/i18n.js';

/*
 * Lecteur du diaporama, pensé pour être projeté (HDMI, recopie AirPlay ou Cast).
 *
 * Image : chaque diapositive est un calque. La suivante est préparée cachée (photo décodée, vidéo chargée), puis
 * apparaît en fondu enchaîné pendant que la précédente s'efface, sans jamais s'arrêter : la vidéo sortante continue
 * de jouer, la photo sortante garde son mouvement Ken Burns. Un voile noir fait le fondu d'entrée et de sortie.
 *
 * Son : musique de fond, musique propre à une publication et son des vidéos suivent des rampes de volume
 * synchronisées avec les fondus de l'image (voir Mixer : sur iPhone, où le volume d'un lecteur ne se règle pas, les
 * musiques passent par Web Audio). Musique de la publication, sinon musique de fond ; pendant une vidéo qui a du son,
 * la musique continue atténuée (DUCK_LEVEL) et reprend son volume ensuite.
 *
 * iOS limite le nombre de lecteurs vidéo et n'autorise le son que sur un lecteur « débloqué » par un toucher :
 * deux lecteurs vidéo et deux lecteurs audio sont créés au toucher « Lancer », puis réutilisés.
 */
const IDLE_DELAY = 3000;
const LOAD_TIMEOUT = 8000;
/* Vidéo : attente maximale avant de l'afficher sur son affiche (iOS ne charge une vidéo qu'une fois lancée). */
const VIDEO_READY_TIMEOUT = 2500;
/*
 * Pendant une vidéo, la suivante ne se charge que lorsque celle-ci est entièrement reçue, ou au plus tard
 * VIDEO_PRELOAD_LEAD secondes avant sa fin : sinon les deux téléchargements se partagent le débit et la vidéo
 * affichée saccade (surtout servie de loin, sur une connexion modeste).
 */
const VIDEO_PRELOAD_LEAD = 8;
/* iOS : vidéo préparée qui ne charge rien (préchargement ignoré) relancée muette un instant, vérifié à ce rythme. */
const WARM_UP_CHECK = 500;
const WARM_UP_TRIES = 8;
/* Vidéo qui n'avance plus : relancée après STALL_RETRY, abandonnée (diapositive suivante) après STALL_SKIP. */
const STALL_RETRY = 2500;
const STALL_SKIP = 10000;
const SWIPE = 50;
/* Volume de la musique pendant une vidéo qui a du son (1 = volume normal) : elle continue, en retrait. */
const DUCK_LEVEL = 0.25;
const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

function random(min, max) {
    return min + Math.random() * (max - min);
}

/* Départ et arrivée du mouvement Ken Burns : léger zoom, avant ou arrière, et glissement dans une direction au hasard. */
function kenBurns() {
    const zoomIn = Math.random() < 0.6;
    const small = random(1.0, 1.04);
    const large = random(1.12, 1.2);
    const angle = random(0, Math.PI * 2);
    const shift = random(2, 4);
    const dx = Math.cos(angle) * shift;
    const dy = Math.sin(angle) * shift;
    const from = `scale(${(zoomIn ? small : large).toFixed(3)}) translate(${(-dx / 2).toFixed(2)}%, ${(-dy / 2).toFixed(2)}%)`;
    const to = `scale(${(zoomIn ? large : small).toFixed(3)}) translate(${(dx / 2).toFixed(2)}%, ${(dy / 2).toFixed(2)}%)`;
    return { from, to };
}

/* iPhone, iPad : le volume d'un lecteur ne se règle pas (la valeur donnée est ignorée). */
const volumeLocked = (() => {
    const probe = document.createElement('audio');
    probe.volume = 0.5;
    return probe.volume !== 0.5;
})();

/*
 * Mélangeur : rampes de volume de chaque lecteur.
 *
 * Le volume du lecteur est réglé directement partout où il se règle. Sur iPhone, où il ne se règle pas, seules les
 * musiques passent par un gain Web Audio : une vidéo branchée sur Web Audio y saccade, et fait saccader tout le son
 * du contexte (musique comprise) chaque fois qu'elle change de source. Le son d'une vidéo y est donc coupé ou rétabli
 * d'un coup, au milieu du fondu.
 */
class Mixer {
    constructor() {
        const AudioContext = window.AudioContext || window.webkitAudioContext;
        try { this.ctx = volumeLocked && AudioContext ? new AudioContext() : null; } catch { this.ctx = null; }
        this.channels = new Map();
    }

    resume() { this.ctx?.resume?.().catch(() => {}); }

    channel(element) {
        let channel = this.channels.get(element);
        if (channel) return channel;
        channel = { gain: null, timer: null, switchTimer: null, target: 0 };
        if (this.ctx && element.tagName === 'AUDIO') {
            try {
                const source = this.ctx.createMediaElementSource(element);
                channel.gain = this.ctx.createGain();
                channel.gain.gain.value = 0;
                source.connect(channel.gain).connect(this.ctx.destination);
            } catch {
                channel.gain = null;
            }
        }
        if (!channel.gain) {
            element.volume = 0;
            element.muted = true;
        }
        this.channels.set(element, channel);
        return channel;
    }

    /* Amène le lecteur au volume voulu en `seconds` ; à zéro, il est mis en pause à la fin de la rampe si demandé. */
    ramp(element, target, seconds, { pauseAtZero = false } = {}) {
        const channel = this.channel(element);
        channel.target = target;
        clearTimeout(channel.timer);
        clearTimeout(channel.switchTimer);
        if (channel.gain) {
            const gain = channel.gain.gain;
            const now = this.ctx.currentTime;
            gain.cancelScheduledValues(now);
            gain.setValueAtTime(gain.value, now);
            gain.linearRampToValueAtTime(target, now + Math.max(0.01, seconds));
        } else if (volumeLocked) {
            // Le volume ne bouge pas : son coupé ou rétabli d'un coup, au milieu de la rampe (une vidéo laisse
            // la place à l'autre au milieu du fondu, sans que les deux s'entendent ensemble).
            channel.switchTimer = setTimeout(() => {
                if (channel.target === target) element.muted = target === 0;
            }, (seconds * 1000) / 2);
        } else {
            const start = element.volume;
            const began = performance.now();
            if (target > 0) element.muted = false;
            const step = () => {
                if (channel.target !== target) return;
                const t = Math.min(1, (performance.now() - began) / (seconds * 1000 || 1));
                element.volume = Math.max(0, Math.min(1, start + (target - start) * t));
                if (t < 1) requestAnimationFrame(step);
                else if (target === 0) element.muted = true;
            };
            step();
        }
        if (target === 0 && pauseAtZero) {
            channel.timer = setTimeout(() => { if (channel.target === 0) element.pause(); }, seconds * 1000 + 60);
        }
    }

    /*
     * Volume d'une musique atténuée sous le son d'une vidéo. Sur iPhone, une musique qui n'a pas pu passer par Web
     * Audio ne s'y règle pas : elle se coupe le temps de la vidéo, comme avant.
     */
    duckLevel(element) {
        return this.channel(element).gain || !volumeLocked ? DUCK_LEVEL : 0;
    }

    /* Coupe tout de suite (changement de source d'un lecteur réutilisé). */
    silence(element) {
        const channel = this.channel(element);
        channel.target = 0;
        clearTimeout(channel.timer);
        clearTimeout(channel.switchTimer);
        if (channel.gain) {
            const now = this.ctx.currentTime;
            channel.gain.gain.cancelScheduledValues(now);
            channel.gain.gain.setValueAtTime(0, now);
        } else {
            element.volume = 0;
            element.muted = true;
        }
    }
}

export default class extends Controller {
    static targets = ['stage', 'caption', 'text', 'alt', 'meta', 'black', 'controls', 'progress', 'pause', 'mute', 'fullscreen', 'count', 'credit', 'start', 'go', 'end', 'fullscreenHelp', 'iosHint', 'fill', 'strip', 'stripButton', 'thumb', 'tips', 'tipsButton'];
    static values = { data: Object };

    connect() {
        this.slides = this.dataValue.slides || [];
        this.crossfade = this.dataValue.crossfade ?? 1.2;
        this.edgeFade = this.dataValue.edgeFade ?? 2;
        this.index = -1;
        this.token = 0;
        this.paused = false;
        this.muted = false;
        this.playing = false;
        this.prepared = new Map();
        this.current = null;
        this.element.style.setProperty('--ss-crossfade', `${this.crossfade}s`);
        this.element.style.setProperty('--ss-edge', `${this.edgeFade}s`);
        // Cadrage : photo entière sur fond flou, ou écran rempli (recadré).
        this.setFill(!!this.dataValue.fill);
        // Plein écran du navigateur, ou app installée (déjà sans barres) : sinon (iPhone), le bouton explique comment faire.
        this.canFullscreen = !!(document.fullscreenEnabled || document.webkitFullscreenEnabled);
        this.standalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
        this.fullscreenTarget.hidden = this.standalone && !this.canFullscreen;
        this.iosHintTarget.hidden = this.canFullscreen || this.standalone;
        this.goTarget.disabled = this.slides.length === 0;
        this.goTarget.focus();
        // iPhone : la zone visible bouge (rotation, barres de Safari) sans toujours déclencher `resize` sur la fenêtre.
        window.visualViewport?.addEventListener('resize', this.relayout);
    }

    disconnect() {
        window.visualViewport?.removeEventListener('resize', this.relayout);
        clearTimeout(this.relayoutTimer);
        this.stopAll();
        this.releaseWakeLock();
        this.mixer?.ctx?.close?.().catch(() => {});
    }

    /* ---------- Lancement, fin ---------- */

    /* Toucher « Lancer » : plein écran, écran allumé, lecteurs débloqués, puis fondu depuis le noir. */
    start() {
        if (this.slides.length === 0) return;
        this.requestFullscreen();
        this.requestWakeLock();
        this.unlock();
        this.startTarget.hidden = true;
        this.begin(0);
    }

    /* Écran de lancement : conseils pour projeter sur un téléviseur, dépliés sous les boutons. */
    toggleTips() {
        if (!this.hasTipsTarget) return;
        this.tipsTarget.hidden = !this.tipsTarget.hidden;
        if (this.hasTipsButtonTarget) this.tipsButtonTarget.setAttribute('aria-expanded', String(!this.tipsTarget.hidden));
    }

    replay() {
        this.endTarget.hidden = true;
        this.requestFullscreen();
        this.requestWakeLock();
        this.unlock();
        this.begin(0);
    }

    begin(index) {
        this.playing = true;
        this.failures = 0;
        this.paused = false;
        this.element.classList.add('playing');
        this.updateButtons();
        this.wake();
        this.show(index, { first: true });
    }

    /* Fondu vers le noir, son compris, puis écran de fin (ou retour aux réglages). */
    finish({ leave = false } = {}) {
        if (!this.playing) {
            if (leave) this.leave();
            return;
        }
        this.closeStrip({ resume: false });
        this.playing = false;
        ++this.token;
        cancelAnimationFrame(this.raf);
        this.element.classList.remove('playing');
        this.blackTarget.style.transitionDuration = `${this.edgeFade}s`;
        this.blackTarget.classList.add('on');
        this.fadeAllAudio(this.edgeFade);
        clearTimeout(this.finishTimer);
        this.finishTimer = setTimeout(() => {
            // Quoi qu'il arrive en arrêtant les lecteurs, l'écran de fin (ou le profil) suit : jamais d'écran noir seul.
            try {
                this.stopAll();
            } catch (error) {
                console.error(error);
            }
            if (leave) return this.leave();
            this.showEnd();
        }, this.edgeFade * 1000);
    }

    showEnd() {
        this.captionTarget.hidden = true;
        this.startTarget.hidden = true;
        this.endTarget.hidden = false;
        this.exitFullscreen();
    }

    /*
     * Retour à l'écran de réglage, rempli comme au lancement, à la place du lecteur dans l'historique : « Précédent »
     * ne ramène pas un lecteur arrêté.
     */
    leave() {
        this.endTarget.hidden = false;
        window.location.replace(this.dataValue.closeUrl);
    }

    /* Page rendue par le cache du navigateur (retour arrière) : le lecteur repart de l'écran de lancement. */
    pageShown(event) {
        if (!event.persisted) return;
        clearTimeout(this.finishTimer);
        try { this.stopAll(); } catch { /* lecteurs déjà libérés */ }
        this.playing = false;
        this.element.classList.remove('playing', 'paused', 'idle');
        this.blackTarget.classList.add('on');
        this.captionTarget.hidden = true;
        this.endTarget.hidden = true;
        this.fullscreenHelpTarget.hidden = true;
        this.closeStrip({ resume: false });
        this.startTarget.hidden = false;
    }

    quit() { this.finish({ leave: true }); }

    /* ---------- Diapositives ---------- */

    show(index, { first = false } = {}) {
        const token = ++this.token;
        cancelAnimationFrame(this.raf);
        this.index = index;
        const slide = this.slides[index];
        const entry = this.prepare(index);
        this.renderCount();

        entry.ready.then((ok) => {
            if (token !== this.token) return;
            if (!ok) {
                // Média illisible (vidéo distante en erreur, délai dépassé) : on passe au suivant ; si plus rien ne
                // se lit (même en boucle), le diaporama s'arrête.
                this.discard(index);
                if (++this.failures >= this.slides.length) return this.finish();
                return this.advance(1);
            }
            this.reveal(entry, slide, first);
        });
    }

    /* Le calque prêt apparaît en fondu (ou depuis le noir au début) ; le précédent s'efface, puis est retiré. */
    reveal(entry, slide, first) {
        const previous = this.current;
        this.failures = 0;
        this.prepared.delete(this.index);
        this.current = entry;
        // Au début, seul le voile noir s'efface : la première diapositive est déjà en place dessous.
        entry.layer.style.transitionDuration = first ? '0s' : `${this.crossfade}s`;

        if (first) {
            this.stage().forEach((layer) => { if (layer !== entry.layer) layer.remove(); });
            this.blackTarget.style.transitionDuration = `${this.edgeFade}s`;
            requestAnimationFrame(() => this.blackTarget.classList.remove('on'));
        }
        entry.layer.getBoundingClientRect();
        entry.layer.classList.add('on');
        entry.layer.classList.toggle('kb', slide.type === 'image' && !reducedMotion.matches);
        this.stall = null;
        if (entry.video) {
            // Déjà au début (cas courant) : pas de saut, qui viderait le décodeur et figerait l'image pendant le fondu.
            if (entry.video.currentTime > 0.05) entry.video.currentTime = 0;
            this.playVideo(entry);
        }
        if (previous && previous !== entry) {
            // Fondu enchaîné aussi en quittant la première diapositive (apparue sans transition, sous le voile noir).
            previous.layer.style.transitionDuration = `${this.crossfade}s`;
            previous.layer.classList.remove('on');
            const fade = this.crossfade * 1000;
            setTimeout(() => this.retire(previous), fade + 50);
        }

        this.renderCaption(slide);
        this.mixFor(slide, first ? this.edgeFade : this.crossfade);
        this.elapsed = 0;
        this.started = performance.now();
        // La suivante se prépare une fois le fondu fini (la vidéo sortante garde son lecteur jusque-là), sans
        // concurrencer le chargement de la vidéo affichée (voir schedulePreload).
        this.preloadAt = this.started + (first ? this.edgeFade : this.crossfade) * 1000 + 100;
        this.preloadStage = 0;
        this.tick();
    }

    tick = () => {
        const slide = this.slides[this.index];
        const video = this.current?.video;
        if (!this.paused) {
            this.elapsed = video ? video.currentTime : this.elapsed + (performance.now() - this.started) / 1000;
        }
        this.started = performance.now();
        const total = video && Number.isFinite(video.duration) && video.duration > 0 ? video.duration : slide.duration;
        // Une vidéo s'efface avant sa fin, pour que le fondu se fasse sur des images qui bougent encore.
        const end = video ? Math.max(0.5, total - (total > this.crossfade * 2 ? this.crossfade : 0)) : total;
        const progress = Math.min(1, this.elapsed / end);
        this.progressTarget.style.width = `${((this.index + progress) / this.slides.length) * 100}%`;
        if (!this.paused && (progress >= 1 || (video && video.ended))) return this.advance(1);
        if (video && this.watchVideo(video, performance.now())) return this.advance(1);
        this.schedulePreload(video, end - this.elapsed);
        this.raf = requestAnimationFrame(this.tick);
    };

    advance(step) {
        const next = this.index + step;
        if (next >= this.slides.length) {
            if (this.dataValue.loop) return this.show(0);
            return this.finish();
        }
        if (next < 0) return this.show(0);
        this.show(next);
    }

    next() {
        if (!this.playing) return;
        this.wake();
        this.advance(1);
    }

    prev() {
        if (!this.playing) return;
        this.wake();
        this.advance(-1);
    }

    /* ---------- Choix d'une diapositive ---------- */

    toggleStrip() {
        this.stripTarget.hidden ? this.openStrip() : this.closeStrip();
    }

    /* Bande des miniatures : le diaporama s'arrête le temps de choisir, les commandes restent affichées. */
    openStrip() {
        if (!this.playing) return;
        this.stripPaused = !this.paused;
        if (this.stripPaused) this.pause();
        this.stripTarget.hidden = false;
        this.stripButtonTarget.setAttribute('aria-expanded', 'true');
        this.markThumb({ scroll: true });
        this.wake();
    }

    /* Bande refermée sans choix : le diaporama reprend s'il tournait à l'ouverture. */
    closeStrip({ resume = true } = {}) {
        if (this.stripTarget.hidden) return;
        this.stripTarget.hidden = true;
        this.stripButtonTarget.setAttribute('aria-expanded', 'false');
        if (resume && this.stripPaused) this.resume();
        this.stripPaused = false;
        this.wake();
    }

    /* Miniature touchée : le diaporama reprend à elle, en fondu enchaîné, même s'il était en pause. */
    pick({ params: { index } }) {
        if (!this.playing || !this.slides[index]) return;
        this.closeStrip({ resume: false });
        if (this.paused) {
            this.paused = false;
            this.element.classList.remove('paused');
            this.updateButtons();
        }
        this.failures = 0;
        if (index !== this.index) this.show(index);
        else this.resume();
    }

    /* Miniature de la diapositive affichée mise en valeur (et amenée au centre de la bande). */
    markThumb({ scroll = false } = {}) {
        this.thumbTargets.forEach((thumb, i) => {
            thumb.classList.toggle('on', i === this.index);
            if (i === this.index) thumb.setAttribute('aria-current', 'true');
            else thumb.removeAttribute('aria-current');
        });
        if (scroll) this.thumbTargets[this.index]?.scrollIntoView({ block: 'nearest', inline: 'center' });
    }

    /* ---------- Préparation et préchargement ---------- */

    /*
     * Appelé à chaque image : après le fondu, les photos à venir se préparent tout de suite ; une vidéo à venir
     * attend, si la diapositive affichée est une vidéo, qu'elle soit entièrement reçue ou proche de sa fin.
     */
    schedulePreload(video, remaining) {
        if (this.preloadStage === 2 || performance.now() < this.preloadAt) return;
        const videos = !video || remaining <= VIDEO_PRELOAD_LEAD || this.fullyBuffered(video);
        if (!videos && this.preloadStage === 1) return;
        this.preloadAhead({ videos });
        this.preloadStage = videos ? 2 : 1;
    }

    fullyBuffered(video) {
        const { buffered, duration, currentTime } = video;
        if (!Number.isFinite(duration) || duration <= 0) return false;
        for (let i = 0; i < buffered.length; i++) {
            if (buffered.start(i) <= currentTime + 0.1 && buffered.end(i) >= duration - 0.3) return true;
        }
        return false;
    }

    /* Calque d'une diapositive, ajouté caché à la scène ; `ready` est résolu (true) quand il peut s'afficher sans attente. */
    prepare(index) {
        const existing = this.prepared.get(index);
        if (existing) return existing;
        const slide = this.slides[index];
        const layer = document.createElement('div');
        layer.className = 'ss-layer';
        const entry = { index, layer, video: null, ready: null };

        if (slide.type === 'video') {
            const video = this.takeVideo();
            entry.video = video;
            // Muette jusqu'à ce que le mélangeur lui donne son son (jamais branchée sur Web Audio).
            this.mixer.channel(video);
            video.muted = true;
            const backdrop = slide.poster ? this.backdrop(slide.poster) : null;
            if (backdrop) layer.append(backdrop);
            video.className = 'ss-media';
            video.poster = slide.poster || '';
            video.src = slide.src;
            video.preload = 'auto';
            layer.append(video);
            const playable = new Promise((resolve) => {
                const done = (ok) => {
                    clearTimeout(timer);
                    ['canplay', 'canplaythrough'].forEach((type) => video.removeEventListener(type, onReady));
                    video.removeEventListener('error', onError);
                    resolve(ok);
                };
                const onReady = () => done(true);
                const onError = () => done(false);
                // Pas prête à temps : elle s'affiche sur son affiche et se charge en jouant (seule une erreur la fait sauter).
                const timer = setTimeout(() => done(!video.error), VIDEO_READY_TIMEOUT);
                // Assez de données pour démarrer sans s'arrêter aussitôt (la première image seule ne suffit pas).
                if (video.readyState >= 3) return done(true);
                video.addEventListener('canplay', onReady);
                video.addEventListener('canplaythrough', onReady);
                video.addEventListener('error', onError);
            });
            entry.ready = Promise.all([playable, backdrop ? this.decoded(backdrop, VIDEO_READY_TIMEOUT) : null]).then(([ok]) => ok);
            video.load();
            this.warmUp(entry);
        } else {
            const img = new Image();
            img.className = 'ss-media';
            img.alt = '';
            img.decoding = 'async';
            img.src = slide.src;
            const motion = kenBurns();
            img.style.setProperty('--kb-from', motion.from);
            img.style.setProperty('--kb-to', motion.to);
            img.style.setProperty('--kb-duration', `${slide.duration + this.crossfade * 2}s`);
            const backdrop = this.backdrop(slide.src);
            layer.append(backdrop, img);
            entry.ready = Promise.all([this.decoded(img, LOAD_TIMEOUT), this.decoded(backdrop, LOAD_TIMEOUT)]).then(([ok]) => ok);
        }
        this.stageTarget.append(layer);
        this.prepared.set(index, entry);
        return entry;
    }

    /* Fond flou fait de la même image : une photo en portrait sur un téléviseur en paysage n'a pas de bandes noires. */
    backdrop(src) {
        const img = new Image();
        img.className = 'ss-backdrop';
        img.alt = '';
        img.decoding = 'async';
        img.src = src;
        return img;
    }

    /*
     * Image décodée d'avance (photo et fond flou) : sinon elle l'est au moment où elle apparaît, en plein fondu.
     * Résolu à true si elle est lisible, au plus tard après `timeout`.
     */
    decoded(img, timeout) {
        const usable = () => img.complete && img.naturalWidth > 0;
        return Promise.race([
            img.decode().then(() => true, usable),
            new Promise((resolve) => { setTimeout(() => resolve(usable()), timeout); }),
        ]);
    }

    /*
     * Prépare les suivantes : la prochaine diapositive (vidéo comprise, si `videos`), et une photo de plus. Au plus
     * une vidéo d'avance : iOS limite le nombre de lecteurs.
     */
    preloadAhead({ videos = true } = {}) {
        if (!this.playing) return;
        const count = this.slides.length;
        const following = [1, 2].map((step) => this.index + step).filter((i) => i < count || this.dataValue.loop).map((i) => i % count);
        following.forEach((i, position) => {
            if (i === this.index || this.prepared.has(i)) return;
            if (this.slides[i].type === 'video' && (position > 0 || !videos)) return;
            this.prepare(i);
        });
        // Les calques préparés qui ne sont plus à venir (retour en arrière) sont abandonnés.
        [...this.prepared.keys()].forEach((i) => { if (!following.includes(i)) this.discard(i); });
    }

    discard(index) {
        const entry = this.prepared.get(index);
        if (!entry) return;
        this.prepared.delete(index);
        this.retire(entry);
    }

    retire(entry) {
        if (entry === this.current) return;
        if (entry.video) this.releaseVideo(entry.video);
        entry.layer.remove();
    }

    stage() { return [...this.stageTarget.children]; }

    /* ---------- Lecteurs ---------- */

    makeMedia(tag) {
        const element = document.createElement(tag);
        element.playsInline = true;
        element.setAttribute('playsinline', '');
        // Recopie d'écran : la vidéo reste dans la page (légendes comprises), au lieu de partir seule vers le téléviseur.
        element.disableRemotePlayback = true;
        element.setAttribute('x-webkit-airplay', 'deny');
        element.preload = 'auto';
        return element;
    }

    /* Au toucher : contexte audio démarré et lecteurs débloqués (iOS n'autorise le son que sur ceux-là). */
    unlock() {
        if (!this.mixer) {
            this.mixer = new Mixer();
            this.videos = [this.makeMedia('video'), this.makeMedia('video')];
            this.background = this.dataValue.music ? this.makeMedia('audio') : null;
            this.postAudio = this.slides.some((slide) => slide.music) ? this.makeMedia('audio') : null;
            if (this.background) {
                this.background.loop = true;
                this.background.src = this.dataValue.music.src;
                const start = this.dataValue.music.start || 0;
                this.background.addEventListener('loadedmetadata', () => { this.background.currentTime = start; }, { once: true });
            }
            if (this.postAudio) this.postAudio.loop = true;
        }
        this.mixer.resume();
        [...this.videos, this.background, this.postAudio].filter(Boolean).forEach((element) => {
            this.mixer.channel(element);
            if (element.paused && element.src) {
                element.play().then(() => { if (this.mixer.channel(element).target === 0) element.pause(); }).catch(() => {});
            } else if (!element.src) {
                element.load();
            }
        });
    }

    takeVideo() {
        const busy = new Set([this.current?.video, ...[...this.prepared.values()].map((entry) => entry.video)].filter(Boolean));
        const free = this.videos.find((video) => !busy.has(video));
        if (free) return free;
        // Les deux lecteurs sont pris : celui d'une diapositive préparée mais pas affichée est récupéré.
        const [index] = [...this.prepared.entries()].find(([, entry]) => entry.video) || [];
        if (index !== undefined) this.discard(index);
        return this.videos.find((video) => video !== this.current?.video) || this.videos[0];
    }

    releaseVideo(video) {
        if (video === this.current?.video) return;
        this.mixer.silence(video);
        video.pause();
        video.removeAttribute('src');
        video.removeAttribute('poster');
        video.load();
        video.remove();
    }

    /*
     * iOS ignore le préchargement : une vidéo n'y charge ses images qu'une fois lancée. Si elle n'a pas d'image et
     * que le navigateur ne charge rien, elle est lancée muette un instant, puis remise au début en pause, pour
     * démarrer sans attente quand vient son tour. Ailleurs, le préchargement suffit : la lire en cachette ferait
     * travailler un second décodeur pendant la vidéo affichée.
     */
    warmUp(entry, tries = WARM_UP_TRIES) {
        const video = entry.video;
        setTimeout(() => {
            if (video.readyState >= 2 || entry === this.current || video.src === '' || this.prepared.get(entry.index) !== entry) return;
            if (video.networkState === HTMLMediaElement.NETWORK_LOADING && tries > 1) return this.warmUp(entry, tries - 1);
            const muted = video.muted;
            video.muted = true;
            video.play().then(() => {
                // Devenue la diapositive affichée entre-temps : elle continue, avec son son.
                video.muted = muted;
                if (entry === this.current) return;
                video.pause();
                video.currentTime = 0;
            }).catch(() => { video.muted = muted; });
        }, WARM_UP_CHECK);
    }

    /*
     * Vidéo affichée qui n'avance plus (mise en pause par le système, chargement bloqué) : relancée, muette au besoin,
     * puis abandonnée au profit de la diapositive suivante si elle reste bloquée.
     */
    watchVideo(video, now) {
        if (this.paused || video.ended) {
            this.stall = null;
            return false;
        }
        if (!this.stall || this.stall.time !== video.currentTime) {
            this.stall = { time: video.currentTime, since: now, retried: false };
            return false;
        }
        const stuck = now - this.stall.since;
        if (stuck > STALL_SKIP) {
            this.stall = null;
            return true;
        }
        if (stuck > STALL_RETRY && !this.stall.retried) {
            this.stall.retried = true;
            this.playVideo(this.current);
        }
        return false;
    }

    playVideo(entry) {
        const video = entry.video;
        if (this.paused) return;
        video.play().catch(() => {
            // Lecture avec son refusée : la vidéo est lue muette plutôt que pas du tout.
            video.muted = true;
            video.play().catch(() => {});
        });
    }

    /* ---------- Son ---------- */

    /*
     * Volume de chaque source pour la diapositive : la musique (celle de la publication, sinon celle du diaporama)
     * joue à plein volume, et continue atténuée pendant une vidéo qui a du son ; elle revient à son volume en fondu
     * à la diapositive suivante sans son.
     */
    mixFor(slide, seconds) {
        if (!this.mixer) return;
        const video = this.current?.video;
        const videoSound = slide.type === 'video' && slide.sound;
        const postMusic = slide.music || null;
        const on = this.muted ? 0 : 1;
        const musicLevel = (element) => (videoSound ? this.mixer.duckLevel(element) : 1) * on;

        this.videos.forEach((element) => {
            if (element === video) this.mixer.ramp(element, videoSound ? on : 0, seconds);
            else this.mixer.ramp(element, 0, seconds);
        });

        if (this.postAudio) {
            if (postMusic) {
                if (this.postSource !== postMusic.src) {
                    this.mixer.silence(this.postAudio);
                    this.postSource = postMusic.src;
                    this.postAudio.src = postMusic.src;
                    const start = postMusic.start || 0;
                    this.postAudio.addEventListener('loadedmetadata', () => { this.postAudio.currentTime = start; }, { once: true });
                }
                const level = musicLevel(this.postAudio);
                if (level > 0 && !this.paused) this.postAudio.play().catch(() => {});
                this.mixer.ramp(this.postAudio, level, seconds, { pauseAtZero: true });
            } else {
                this.mixer.ramp(this.postAudio, 0, seconds, { pauseAtZero: true });
                // Une autre publication pourra reprendre sa musique depuis le début de son extrait.
                if (this.postSource && !slide.music) this.postSource = null;
            }
        }

        if (this.background) {
            const level = postMusic ? 0 : musicLevel(this.background);
            if (level > 0 && !this.paused) this.background.play().catch(() => {});
            this.mixer.ramp(this.background, level, seconds, { pauseAtZero: true });
        }

        const backgroundHeard = this.background && !postMusic && (!videoSound || this.mixer.duckLevel(this.background) > 0);
        const credit = postMusic?.credit || (backgroundHeard ? this.dataValue.music.credit : '');
        this.creditTarget.textContent = credit ? `♪ ${credit}` : '';
    }

    fadeAllAudio(seconds) {
        if (!this.mixer) return;
        [...this.videos, this.background, this.postAudio].filter(Boolean).forEach((element) => this.mixer.ramp(element, 0, seconds, { pauseAtZero: true }));
    }

    toggleMute() {
        this.muted = !this.muted;
        this.wake();
        if (this.playing && this.index >= 0) this.mixFor(this.slides[this.index], 0.6);
        this.updateButtons();
    }

    /* ---------- Pause ---------- */

    togglePause() {
        if (!this.playing) return;
        this.wake();
        this.paused ? this.resume() : this.pause();
    }

    pause() {
        this.paused = true;
        this.element.classList.add('paused');
        this.current?.video?.pause();
        this.background?.pause();
        this.postAudio?.pause();
        this.updateButtons();
    }

    resume() {
        if (document.hidden) return;
        this.paused = false;
        this.element.classList.remove('paused');
        this.started = performance.now();
        if (this.current?.video) this.playVideo(this.current);
        if (this.index >= 0) this.mixFor(this.slides[this.index], 0.4);
        this.updateButtons();
    }

    visibility() {
        if (document.hidden) {
            if (this.playing && !this.paused) {
                this.pausedByVisibility = true;
                this.pause();
            }
        } else {
            if (this.playing) this.requestWakeLock();
            if (this.pausedByVisibility) {
                this.pausedByVisibility = false;
                this.resume();
            }
        }
    }

    /* ---------- Légendes et compteur ---------- */

    renderCaption(slide) {
        const text = slide.caption || '';
        const alt = slide.alt && slide.alt !== slide.caption ? slide.alt : '';
        const meta = [this.formatDate(slide.date), slide.location].filter(Boolean).join(' · ');
        const key = `${text}\u0000${alt}\u0000${meta}`;
        if (key === this.captionKey) return;
        this.captionKey = key;
        const caption = this.captionTarget;
        const update = () => {
            this.textTarget.textContent = text;
            this.textTarget.hidden = !text;
            this.altTarget.textContent = alt;
            this.altTarget.hidden = !alt;
            this.metaTarget.textContent = meta;
            this.metaTarget.hidden = !meta;
            caption.hidden = !(text || alt || meta);
            requestAnimationFrame(() => caption.classList.remove('out'));
        };
        if (caption.hidden) {
            caption.classList.add('out');
            update();
        } else {
            caption.classList.add('out');
            clearTimeout(this.captionTimer);
            this.captionTimer = setTimeout(update, (this.crossfade * 1000) / 2);
        }
    }

    formatDate(iso) {
        if (!iso) return '';
        try {
            return new Date(iso).toLocaleDateString(document.documentElement.lang || undefined, { day: 'numeric', month: 'long', year: 'numeric' });
        } catch {
            return '';
        }
    }

    renderCount() {
        this.countTarget.textContent = `${this.index + 1} / ${this.slides.length}`;
        if (!this.stripTarget.hidden) this.markThumb({ scroll: true });
    }

    updateButtons() {
        this.pauseTarget.querySelector('use').setAttribute('href', this.paused ? '#i-play' : '#i-pause');
        this.pauseTarget.setAttribute('aria-label', this.paused ? t('Reprendre') : t('Mettre en pause'));
        this.muteTarget.querySelector('use').setAttribute('href', this.muted ? '#i-mute' : '#i-volume');
        this.muteTarget.setAttribute('aria-label', this.muted ? t('Activer le son') : t('Couper le son'));
    }

    /* ---------- Commandes : affichage, clavier, gestes ---------- */

    /* Commandes et curseur visibles au mouvement ou au toucher, masqués après quelques secondes. */
    wake() {
        this.element.classList.remove('idle');
        clearTimeout(this.idleTimer);
        // Bande des miniatures ouverte : les commandes restent affichées le temps de choisir.
        if (this.playing && this.stripTarget.hidden) this.idleTimer = setTimeout(() => this.element.classList.add('idle'), IDLE_DELAY);
    }

    /*
     * Après une rotation de l'iPhone, Safari peut garder la page décalée : les commandes s'affichent au bon endroit
     * mais leurs zones de toucher sont ailleurs (bug WebKit des éléments fixes). La page est ramenée en haut et le
     * lecteur remis en page, une fois la rotation finie (Safari envoie plusieurs `resize` pendant l'animation).
     */
    relayout = () => {
        clearTimeout(this.relayoutTimer);
        this.relayoutTimer = setTimeout(() => {
            window.scrollTo(0, 0);
            const style = this.element.style;
            style.top = '1px';
            this.element.getBoundingClientRect();
            requestAnimationFrame(() => { style.top = ''; });
            this.wake();
        }, 250);
    };

    /* Toucher interrompu (rotation, geste du système) : pas de balayage en cours. */
    pointerCancel() {
        this.swipeStart = null;
    }

    pointerDown(event) {
        this.swipeStart = event.target.closest('button, a, details, .ss-sheet, .ss-strip') ? null : { x: event.clientX, y: event.clientY };
    }

    pointerUp(event) {
        const start = this.swipeStart;
        this.swipeStart = null;
        if (!start || !this.playing) return;
        const dx = event.clientX - start.x;
        const dy = event.clientY - start.y;
        if (Math.abs(dx) > SWIPE && Math.abs(dx) > Math.abs(dy)) {
            dx < 0 ? this.next() : this.prev();
            return;
        }
        // Toucher hors de la bande des miniatures : elle se referme, le diaporama reprend.
        if (!this.stripTarget.hidden) return this.closeStrip();
        // Simple toucher : les commandes apparaissent, ou disparaissent si elles étaient là.
        if (this.element.classList.contains('idle')) this.wake();
        else {
            clearTimeout(this.idleTimer);
            this.element.classList.add('idle');
        }
    }

    key(event) {
        if (event.target.closest?.('input, textarea, select')) return;
        if (!this.playing) {
            if (event.key === 'Enter' && !this.startTarget.hidden) this.start();
            return;
        }
        if (event.key === 'ArrowRight') this.next();
        else if (event.key === 'ArrowLeft') this.prev();
        else if (event.key === ' ') { event.preventDefault(); this.togglePause(); }
        else if (event.key === 'Escape' && !this.stripTarget.hidden) this.closeStrip();
        else if (event.key === 'Escape' && !document.fullscreenElement) this.quit();
        else if (event.key === 'g' || event.key === 'G') this.toggleStrip();
        else if (event.key === 'f' || event.key === 'F') this.toggleFullscreen();
        else if (event.key === 'm' || event.key === 'M') this.toggleMute();
        else if (event.key === 'r' || event.key === 'R') this.toggleFill();
        else return;
        this.wake();
    }

    /* ---------- Cadrage ---------- */

    /* Photo entière (sur fond flou) ou écran rempli (recadré), à tout moment pendant la lecture. */
    toggleFill() {
        this.setFill(!this.element.classList.contains('fill'));
        this.wake();
    }

    setFill(fill) {
        this.element.classList.toggle('fill', fill);
        this.fillTarget.querySelector('use').setAttribute('href', fill ? '#i-fit' : '#i-fill');
        this.fillTarget.setAttribute('aria-label', fill ? t('Afficher les photos entières') : t('Remplir l’écran'));
        this.fillTarget.title = this.fillTarget.getAttribute('aria-label');
    }

    /* ---------- Plein écran et écran allumé ---------- */

    requestFullscreen() {
        const element = this.element;
        const request = element.requestFullscreen || element.webkitRequestFullscreen;
        if (!request || document.fullscreenElement) return;
        try {
            const result = request.call(element, { navigationUI: 'hide' });
            result?.then?.(() => window.screen.orientation?.lock?.('landscape').catch(() => {}), () => {});
        } catch { /* plein écran refusé : la page occupe déjà tout l'écran */ }
    }

    exitFullscreen() {
        if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {});
        else if (document.webkitFullscreenElement) document.webkitExitFullscreen?.();
    }

    toggleFullscreen() {
        if (!this.canFullscreen) return this.openFullscreenHelp();
        if (document.fullscreenElement || document.webkitFullscreenElement) this.exitFullscreen();
        else this.requestFullscreen();
    }

    fullscreenChanged() {
        const on = !!(document.fullscreenElement || document.webkitFullscreenElement);
        this.element.classList.toggle('fullscreen', on);
        this.fullscreenTarget.querySelector('use').setAttribute('href', on ? '#i-shrink' : '#i-expand');
        this.fullscreenTarget.setAttribute('aria-label', on ? t('Quitter le plein écran') : t('Plein écran'));
    }

    /* iPhone : explication (app installée), diaporama en pause le temps de la lire. */
    openFullscreenHelp() {
        this.helpPaused = this.playing && !this.paused;
        if (this.helpPaused) this.pause();
        this.fullscreenHelpTarget.hidden = false;
    }

    closeFullscreenHelp() {
        this.fullscreenHelpTarget.hidden = true;
        if (this.helpPaused) this.resume();
        this.helpPaused = false;
        this.wake();
    }

    async requestWakeLock() {
        if (!('wakeLock' in navigator) || this.wakeLock) return;
        try {
            this.wakeLock = await navigator.wakeLock.request('screen');
            this.wakeLock.addEventListener('release', () => { this.wakeLock = null; });
        } catch {
            this.wakeLock = null;
        }
    }

    releaseWakeLock() {
        this.wakeLock?.release?.().catch(() => {});
        this.wakeLock = null;
    }

    /* ---------- Arrêt ---------- */

    stopAll() {
        cancelAnimationFrame(this.raf);
        clearTimeout(this.idleTimer);
        [...this.prepared.keys()].forEach((index) => this.discard(index));
        if (this.current) {
            const current = this.current;
            this.current = null;
            this.retire(current);
        }
        this.stageTarget.replaceChildren();
        this.background?.pause();
        this.postAudio?.pause();
        this.postSource = null;
        // Remise au début de l'extrait pour « Revoir » (refusée par certains navigateurs si le morceau n'est pas chargé).
        try {
            if (this.background && this.dataValue.music) this.background.currentTime = this.dataValue.music.start || 0;
        } catch { /* repris au prochain chargement */ }
        this.captionKey = null;
        this.index = -1;
        this.releaseWakeLock();
    }
}
