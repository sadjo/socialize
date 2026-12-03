import { Controller } from '@hotwired/stimulus';
import { CLICK_GUARD, MAX_SCALE, clamp, distance, midpoint } from '../lib/pinch.js';

/*
 * Zoom par pincement sur les médias d'une publication, dans le fil et sur la page de la publication, comme sur
 * Instagram : la photo (ou la vidéo, qui continue de jouer) grossit sous les doigts, par-dessus la page assombrie, et
 * reprend sa place dès que les doigts se lèvent. Pour un zoom qui reste, la visionneuse (lightbox_controller).
 *
 * Le cadre du média et la carte de la publication coupent ce qui dépasse : le média est déplacé, le temps du geste,
 * dans un calque posé sur la page (une copie pour une photo, le lecteur lui-même pour une vidéo, pour ne pas en
 * interrompre la lecture), puis remis à sa place. Une photo est remplacée par sa grande copie dès qu'elle est prête.
 */
export default class extends Controller {
    connect() {
        this.frame = this.element.querySelector('.frame');
        if (!this.frame) return;
        this.frame.addEventListener('touchstart', this.onStart, { passive: false });
        this.frame.addEventListener('touchmove', this.onMove, { passive: false });
        this.frame.addEventListener('touchend', this.onEnd);
        this.frame.addEventListener('touchcancel', this.onEnd);
        this.frame.addEventListener('gesturestart', this.onGesture);
        // Phase de capture : le clic éventuel d'après le geste n'atteint ni la visionneuse ni le « J'aime ».
        this.element.addEventListener('click', this.onClick, true);
    }

    disconnect() {
        if (!this.frame) return;
        this.frame.removeEventListener('touchstart', this.onStart);
        this.frame.removeEventListener('touchmove', this.onMove);
        this.frame.removeEventListener('touchend', this.onEnd);
        this.frame.removeEventListener('touchcancel', this.onEnd);
        this.frame.removeEventListener('gesturestart', this.onGesture);
        this.element.removeEventListener('click', this.onClick, true);
        this.restore();
    }

    // Média affiché par le carrousel.
    get slide() {
        const index = this.application.getControllerForElementAndIdentifier(this.element, 'carousel')?.indexValue ?? 0;
        return this.frame.querySelector('.track')?.children[index] ?? null;
    }

    // Élément à agrandir : le lecteur vidéo s'il a une image, sinon l'affiche ; la photo.
    source(slide) {
        const video = slide.querySelector('.player.ready video');
        if (video) return video;
        const img = slide.querySelector('img');
        return img?.currentSrc || img?.getAttribute('src') ? img : null;
    }

    onGesture = (event) => event.preventDefault();

    onStart = (event) => {
        if (event.touches.length !== 2) return;
        event.preventDefault();
        if (this.zoom || this.element.querySelector('.cw-veil')) return;
        const slide = this.slide;
        const source = slide && this.source(slide);
        if (!source) return;
        this.begin(slide, source, event.touches);
    };

    onMove = (event) => {
        if (event.touches.length < 2) return;
        // Deux doigts sur le média : ni défilement ni zoom de la page.
        event.preventDefault();
        if (!this.zoom || this.zoom.releasing) return;
        const [a, b] = event.touches;
        const { origin, start, gap, box, layer } = this.zoom;
        const scale = clamp(distance(a, b) / gap, 1, MAX_SCALE);
        const mid = midpoint(a, b);
        box.style.transformOrigin = `${origin.x}px ${origin.y}px`;
        box.style.transform = `translate(${mid.x - start.x}px, ${mid.y - start.y}px) scale(${scale})`;
        layer.style.backgroundColor = `oklch(0 0 0 / ${Math.min(0.6, (scale - 1) * 0.6).toFixed(3)})`;
        this.zoom.moved = true;
    };

    onEnd = (event) => {
        if (!this.zoom || this.zoom.releasing || event.touches.length >= 2) return;
        this.release();
    };

    onClick = (event) => {
        if (this.zoom || (this.guard && event.timeStamp - this.guard < CLICK_GUARD)) {
            event.preventDefault();
            event.stopPropagation();
        }
    };

    begin(slide, source, touches) {
        const rect = this.frame.getBoundingClientRect();
        const [a, b] = touches;
        const start = midpoint(a, b);

        const layer = document.createElement('div');
        layer.className = 'pinch-layer';
        const box = document.createElement('div');
        box.className = 'pinch-box';
        Object.assign(box.style, { left: `${rect.left}px`, top: `${rect.top}px`, width: `${rect.width}px`, height: `${rect.height}px` });
        layer.append(box);

        let clone = null;
        let place = null;
        if (source instanceof HTMLVideoElement) {
            place = { parent: source.parentNode, next: source.nextSibling, playing: !source.paused };
            box.append(source);
        } else {
            clone = new Image();
            clone.alt = '';
            clone.draggable = false;
            clone.src = source.currentSrc || source.getAttribute('src');
            box.append(clone);
        }
        document.body.append(layer);
        slide.classList.add('pinching');

        this.zoom = { slide, source, clone, place, layer, box, start, gap: Math.max(1, distance(a, b)), origin: { x: start.x - rect.left, y: start.y - rect.top }, moved: false, releasing: false };
        if (place?.playing && source.paused) source.play().catch(() => {});

        // Photo : grande copie (celle de la visionneuse) dès qu'elle est prête, plus nette une fois agrandie.
        const large = slide.dataset.lightboxSrc;
        if (clone && large && large !== clone.src) {
            const sharp = new Image();
            sharp.src = large;
            sharp.decode().then(() => { if (this.zoom?.clone === clone) clone.src = large; }).catch(() => {});
        }
    }

    // Doigts levés : le média reprend sa place, en douceur.
    release() {
        const zoom = this.zoom;
        zoom.releasing = true;
        this.guard = performance.now();
        zoom.box.classList.add('back');
        zoom.layer.classList.add('back');
        zoom.box.style.transform = '';
        zoom.layer.style.backgroundColor = '';
        const done = () => { if (this.zoom === zoom) this.restore(); };
        zoom.box.addEventListener('transitionend', done, { once: true });
        setTimeout(done, 300);
    }

    restore() {
        const zoom = this.zoom;
        if (!zoom) return;
        this.zoom = null;
        this.guard = performance.now();
        const { source, place } = zoom;
        if (place) {
            if (place.parent.isConnected) {
                place.parent.insertBefore(source, place.next?.parentNode === place.parent ? place.next : null);
                if (place.playing && source.paused) source.play().catch(() => {});
            } else {
                source.pause();
            }
        }
        zoom.slide.classList.remove('pinching');
        zoom.layer.remove();
    }
}
