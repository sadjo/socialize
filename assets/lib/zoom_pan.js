import { CLICK_GUARD, MAX_SCALE, clamp, distance, midpoint } from './pinch.js';

/*
 * Zoom de la visionneuse : pincement (deux doigts), double tap ou double-clic (agrandit à l'endroit touché, ou revient
 * à la taille normale), pincement sur le pavé tactile ou Ctrl + molette ; une fois agrandi, le média se déplace au
 * doigt, à la souris ou au pavé tactile, sans laisser de vide entre ses bords et ceux de l'écran.
 *
 * Écoute la scène (événements « pointer ») : le geste peut commencer à côté du média. Le clic qui suit un geste
 * n'atteint pas la visionneuse (il la fermerait) ; sur le fond, quand le média est agrandi, il le remet à sa taille.
 */
const DOUBLE_TAP = 300;
const TAP_SLOP = 10;
const DOUBLE_SCALE = 2.5;

export class ZoomPan {
    constructor(stage) {
        this.stage = stage;
        this.pointers = new Map();
        this.element = null;
        this.scale = 1;
        this.x = 0;
        this.y = 0;
        this.lastTap = null;
        this.guard = 0;
        stage.addEventListener('pointerdown', this.onDown);
        stage.addEventListener('pointermove', this.onMove);
        stage.addEventListener('pointerup', this.onUp);
        stage.addEventListener('pointercancel', this.onUp);
        stage.addEventListener('dblclick', this.onDoubleClick);
        stage.addEventListener('wheel', this.onWheel, { passive: false });
        stage.addEventListener('gesturestart', this.onGestureStart);
        stage.addEventListener('gesturechange', this.onGestureChange);
        stage.addEventListener('click', this.onClick, true);
    }

    get zoomed() {
        return this.scale > 1;
    }

    // Nouveau média affiché : taille normale.
    attach(element) {
        this.element = element;
        this.pointers.clear();
        this.gesture = null;
        this.set(1, 0, 0);
    }

    // Position du média sans transformation (le zoom part de son coin haut gauche).
    base() {
        const rect = this.element.getBoundingClientRect();
        return { left: rect.left - this.x, top: rect.top - this.y, width: rect.width / this.scale, height: rect.height / this.scale };
    }

    /*
     * Agrandi, le média couvre l'écran sur toute sa largeur (ou sa hauteur) quand il le dépasse ; sinon il reste
     * centré sur sa place d'origine.
     */
    set(scale, x, y, { animate = false } = {}) {
        if (!this.element) return;
        scale = clamp(scale, 1, MAX_SCALE);
        if (scale === 1) {
            x = 0;
            y = 0;
        } else {
            const box = this.base();
            const fit = (offset, start, size, screen) => {
                const scaled = size * scale;
                if (scaled <= screen) return (size - scaled) / 2;
                return clamp(offset, screen - start - scaled, -start);
            };
            x = fit(x, box.left, box.width, window.innerWidth);
            y = fit(y, box.top, box.height, window.innerHeight);
        }
        this.scale = scale;
        this.x = x;
        this.y = y;
        const element = this.element;
        element.classList.toggle('lb-anim', animate);
        if (animate) setTimeout(() => element.classList.remove('lb-anim'), 250);
        element.style.transformOrigin = '0 0';
        element.style.transform = scale === 1 ? '' : `translate(${x}px, ${y}px) scale(${scale})`;
        this.stage.classList.toggle('zoomed', scale > 1);
    }

    // Agrandit (ou réduit) en gardant le point de l'écran donné sous le doigt ou le curseur.
    zoomAt(point, scale, options) {
        const box = this.base();
        const localX = (point.x - box.left - this.x) / this.scale;
        const localY = (point.y - box.top - this.y) / this.scale;
        const next = clamp(scale, 1, MAX_SCALE);
        this.set(next, point.x - box.left - next * localX, point.y - box.top - next * localY, options);
    }

    toggle(point) {
        if (this.zoomed) this.set(1, 0, 0, { animate: true });
        else this.zoomAt(point, DOUBLE_SCALE, { animate: true });
    }

    // Départ d'un geste (ou changement du nombre de doigts) : état de référence.
    snapshot() {
        const points = [...this.pointers.values()];
        if (points.length >= 2) {
            const [a, b] = points;
            const mid = midpoint(a, b);
            const box = this.base();
            this.gesture = {
                type: 'pinch',
                gap: Math.max(1, distance(a, b)),
                scale: this.scale,
                local: { x: (mid.x - box.left - this.x) / this.scale, y: (mid.y - box.top - this.y) / this.scale },
                moved: this.gesture?.moved ?? false,
            };
        } else if (points.length === 1 && this.zoomed) {
            const [a] = points;
            this.gesture = { type: 'pan', from: { x: a.clientX, y: a.clientY }, x: this.x, y: this.y, moved: this.gesture?.moved ?? false };
        } else if (points.length === 1) {
            const [a] = points;
            this.gesture = { type: 'tap', from: { x: a.clientX, y: a.clientY }, moved: this.gesture?.moved ?? false };
        } else {
            this.gesture = null;
        }
    }

    onDown = (event) => {
        if (!this.element || (event.pointerType === 'mouse' && event.button !== 0)) return;
        this.pointers.set(event.pointerId, { clientX: event.clientX, clientY: event.clientY });
        // Souris : le déplacement continue même si le curseur sort de la scène.
        if (event.pointerType === 'mouse' && this.zoomed) {
            this.stage.setPointerCapture?.(event.pointerId);
            event.preventDefault();
        }
        this.snapshot();
    };

    onMove = (event) => {
        if (!this.pointers.has(event.pointerId)) return;
        this.pointers.set(event.pointerId, { clientX: event.clientX, clientY: event.clientY });
        const gesture = this.gesture;
        if (!gesture) return;
        if (gesture.type === 'pinch') {
            const [a, b] = [...this.pointers.values()];
            const mid = midpoint(a, b);
            const box = this.base();
            const scale = clamp(gesture.scale * distance(a, b) / gesture.gap, 1, MAX_SCALE);
            this.set(scale, mid.x - box.left - scale * gesture.local.x, mid.y - box.top - scale * gesture.local.y);
            gesture.moved = true;
        } else {
            const dx = event.clientX - gesture.from.x;
            const dy = event.clientY - gesture.from.y;
            if (!gesture.moved && Math.hypot(dx, dy) < TAP_SLOP) return;
            gesture.moved = true;
            if (gesture.type === 'pan') this.set(this.scale, gesture.x + dx, gesture.y + dy);
        }
    };

    onUp = (event) => {
        if (!this.pointers.has(event.pointerId)) return;
        this.pointers.delete(event.pointerId);
        const gesture = this.gesture;
        if (gesture?.moved && gesture.type !== 'tap') this.guard = event.timeStamp;
        if (this.pointers.size > 0) {
            this.snapshot();
            return;
        }
        this.gesture = null;
        // Double tap au doigt (la souris a le double-clic) : agrandit à l'endroit touché, ou revient à la taille normale.
        if (event.pointerType === 'mouse' || event.type === 'pointercancel' || gesture?.type === 'pinch' || gesture?.moved) {
            this.lastTap = null;
            return;
        }
        const tap = { x: event.clientX, y: event.clientY, time: event.timeStamp };
        const last = this.lastTap;
        if (last && tap.time - last.time < DOUBLE_TAP && Math.hypot(tap.x - last.x, tap.y - last.y) < TAP_SLOP * 3) {
            this.lastTap = null;
            this.guard = event.timeStamp;
            this.toggle(tap);
            return;
        }
        this.lastTap = tap;
    };

    onDoubleClick = (event) => {
        if (!this.element || event.target.closest('button')) return;
        event.preventDefault();
        // Le double tap au doigt est déjà traité (onUp).
        if (event.pointerType && event.pointerType !== 'mouse') return;
        if (this.element.contains(event.target) || this.zoomed) this.toggle({ x: event.clientX, y: event.clientY });
    };

    // Pincement sur le pavé tactile (Ctrl + molette pour le navigateur) : zoom ; défilement à deux doigts : déplacement.
    onWheel = (event) => {
        if (!this.element) return;
        if (event.ctrlKey) {
            event.preventDefault();
            this.zoomAt({ x: event.clientX, y: event.clientY }, this.scale * Math.exp(-event.deltaY / 100));
        } else if (this.zoomed) {
            event.preventDefault();
            this.set(this.scale, this.x - event.deltaX, this.y - event.deltaY);
        }
    };

    // Safari sur Mac (pavé tactile) : gestes « gesture* » ; sur iPhone, les doigts sont déjà suivis (pointer).
    onGestureStart = (event) => {
        event.preventDefault();
        this.gestureScale = this.scale;
    };

    onGestureChange = (event) => {
        event.preventDefault();
        if (this.pointers.size > 0 || !this.element) return;
        this.zoomAt({ x: event.clientX, y: event.clientY }, this.gestureScale * event.scale);
    };

    onClick = (event) => {
        if (event.target.closest('button')) return;
        if (event.timeStamp - this.guard < CLICK_GUARD) {
            event.stopPropagation();
            return;
        }
        // Média agrandi : un clic sur le fond le remet à sa taille au lieu de fermer la visionneuse.
        if (this.zoomed && !this.element?.contains(event.target)) {
            event.stopPropagation();
            this.set(1, 0, 0, { animate: true });
        }
    };
}
