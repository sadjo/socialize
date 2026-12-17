/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { ALIGNS, BACKGROUNDS, COLORS, FONTS, MAX_LAYERS, MAX_LENGTH, MAX_SIZE, MIN_SIZE, clamp, layerElement, newText, rasterize } from '../lib/story_layers.js';

// Déplacement (en pixels) au-delà duquel un appui sur un texte devient un glissement.
const DRAG_THRESHOLD = 6;
// Pas des flèches du clavier sur un texte sélectionné (part du cadre).
const KEY_STEP = 0.01;

/*
 * Éditeur des textes d'une story, façon Instagram, sur le formulaire « Nouvelle story » (avec compose).
 * - Les médias choisis arrivent par l'événement compose:changed ; chaque story a ses propres textes.
 * - Un cadre 9:16 montre la story choisie et ses textes : « Aa » (ou un appui sur la story) ajoute un texte, un appui
 *   sur un texte le modifie, on le fait glisser pour le déplacer, on le pince à deux doigts pour l'agrandir ou le
 *   faire pivoter (ou curseurs Taille et Rotation), on le dépose sur la corbeille pour le retirer.
 * - Panneau du texte sélectionné : contenu, police, fond, alignement, couleur.
 * - Les textes partent en JSON dans un champ caché : une liste par story, dans l'ordre des médias (StoryLayersType).
 * - À l'envoi, les textes de chaque story sont aussi dessinés en PNG 1080×1920 (« overlay-<position>.png »), que le
 *   serveur incruste dans la story à partager (avec la musique).
 */
export default class extends Controller {
    static targets = ['field', 'overlays', 'editor', 'thumbs', 'stage', 'media', 'layers', 'trash', 'panel', 'input', 'fonts', 'backgrounds', 'aligns', 'colors', 'size', 'rotation', 'add', 'count'];

    connect() {
        this.items = [];
        this.texts = new Map(); // uid du média → liste de calques
        this.current = null; // uid du média affiché
        this.selected = -1; // calque sélectionné
        this.pointers = new Map();
        this.gesture = null;
        this.buildTools();
        this.renderEditor();
    }

    disconnect() {
        this.pointers.clear();
    }

    get layers() {
        if (this.current === null) return [];
        if (!this.texts.has(this.current)) this.texts.set(this.current, []);
        return this.texts.get(this.current);
    }

    get layer() {
        return this.layers[this.selected] ?? null;
    }

    /* compose:changed : médias choisis, dans l'ordre ; les textes des médias retirés sont oubliés. */
    media({ detail: { items } }) {
        this.items = items;
        const uids = new Set(items.map((item) => item.uid));
        [...this.texts.keys()].forEach((uid) => { if (!uids.has(uid)) this.texts.delete(uid); });
        if (!uids.has(this.current)) {
            this.current = items[0]?.uid ?? null;
            this.selected = -1;
            this.shownMedia = null;
        }
        this.save();
        this.renderEditor();
    }

    choose({ currentTarget }) {
        this.close();
        this.current = Number(currentTarget.dataset.uid);
        this.renderEditor();
    }

    /* Bouton « Aa » : nouveau texte au milieu de la story. */
    add() {
        this.create(newText());
    }

    create(layer) {
        if (this.current === null) return;
        this.prune();
        if (this.layers.length >= MAX_LAYERS) {
            this.countTarget.textContent = `${MAX_LAYERS} textes au plus par story.`;
            return;
        }
        // Mêmes police, fond et couleur que le texte précédent, pour enchaîner plusieurs textes du même style.
        const last = this.layers.at(-1);
        this.layers.push(last ? { ...layer, font: last.font, background: last.background, color: last.color, align: last.align } : layer);
        this.select(this.layers.length - 1, true);
    }

    select(index, focus = false) {
        this.selected = index;
        this.renderLayers();
        this.renderPanel();
        if (focus) this.inputTarget.focus({ preventScroll: true });
    }

    /* « Terminé » : ferme le panneau ; un texte resté vide disparaît. */
    close() {
        this.selected = -1;
        this.prune();
        this.renderThumbs();
        this.renderLayers();
        this.renderPanel();
    }

    remove() {
        if (!this.layer) return;
        this.layers.splice(this.selected, 1);
        this.close();
    }

    prune() {
        if (this.current === null) return;
        const kept = this.layers.filter((layer, index) => layer.content.trim() !== '' || index === this.selected);
        this.texts.set(this.current, kept);
        if (this.selected >= kept.length) this.selected = -1;
        this.save();
    }

    /* Panneau : chaque réglage modifie le texte sélectionné. */
    edit(event) {
        const layer = this.layer;
        if (!layer) return;
        // Boutons : data-value ; zone de texte et curseurs : leur valeur.
        const element = event.currentTarget;
        const name = element.dataset.name;
        const value = element.dataset.value ?? element.value;
        if (name === 'content') layer.content = value.slice(0, MAX_LENGTH);
        else if (name === 'size') layer.size = clamp(Number(value), MIN_SIZE, MAX_SIZE);
        else if (name === 'rotation') layer.rotation = clamp(Number(value), -180, 180);
        else layer[name] = value;
        this.updateLayer();
        if (name !== 'content') this.renderPanel();
        this.save();
    }

    /* Gestes sur le cadre : appui, glissement, pincement à deux doigts. */
    down(event) {
        if (this.current === null) return;
        this.stageTarget.setPointerCapture(event.pointerId);
        this.pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });

        if (this.pointers.size === 2 && this.layer) {
            const [a, b] = [...this.pointers.values()];
            this.gesture = { type: 'pinch', distance: Math.hypot(a.x - b.x, a.y - b.y), angle: Math.atan2(b.y - a.y, b.x - a.x), size: this.layer.size, rotation: this.layer.rotation };
            this.trashTarget.hidden = true;
            return;
        }
        if (this.pointers.size > 1) return;

        const node = event.target.closest('.st-layer');
        const index = node ? [...this.layersTarget.children].indexOf(node) : -1;
        this.gesture = { type: index >= 0 ? 'layer' : 'stage', index, startX: event.clientX, startY: event.clientY, moved: false, x: this.layers[index]?.x, y: this.layers[index]?.y };
        if (index >= 0 && index !== this.selected) {
            this.selected = index;
            this.renderLayers();
            this.renderPanel();
        }
    }

    move(event) {
        if (!this.pointers.has(event.pointerId) || !this.gesture) return;
        this.pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
        const gesture = this.gesture;

        if (gesture.type === 'pinch') {
            const [a, b] = [...this.pointers.values()];
            const scale = Math.hypot(a.x - b.x, a.y - b.y) / (gesture.distance || 1);
            const turn = ((Math.atan2(b.y - a.y, b.x - a.x) - gesture.angle) * 180) / Math.PI;
            this.layer.size = clamp(gesture.size * scale, MIN_SIZE, MAX_SIZE);
            this.layer.rotation = Math.round(((((gesture.rotation + turn) % 360) + 540) % 360) - 180);
            this.updateLayer();
            return;
        }
        if (gesture.type !== 'layer') return;

        const dx = event.clientX - gesture.startX;
        const dy = event.clientY - gesture.startY;
        if (!gesture.moved && Math.hypot(dx, dy) < DRAG_THRESHOLD) return;
        gesture.moved = true;
        const rect = this.stageTarget.getBoundingClientRect();
        const layer = this.layers[gesture.index];
        layer.x = clamp(gesture.x + dx / rect.width, 0, 1);
        layer.y = clamp(gesture.y + dy / rect.height, 0, 1);
        this.trashTarget.hidden = false;
        this.trashTarget.classList.toggle('over', this.overTrash(event));
        this.updateLayer();
    }

    up(event) {
        if (!this.pointers.has(event.pointerId)) return;
        this.pointers.delete(event.pointerId);
        const gesture = this.gesture;
        if (this.pointers.size > 0) {
            // Fin d'un pincement : le doigt restant ne déplace plus rien.
            this.gesture = null;
            return;
        }
        this.gesture = null;
        this.trashTarget.hidden = true;
        this.trashTarget.classList.remove('over');
        if (!gesture) return;

        if (gesture.type === 'layer') {
            if (gesture.moved && event.type === 'pointerup' && this.overTrash(event)) {
                this.selected = gesture.index;
                this.remove();
                return;
            }
            // Simple appui sur un texte : on le modifie.
            if (!gesture.moved) this.select(gesture.index, true);
        } else if (gesture.type === 'stage' && event.type === 'pointerup') {
            // Appui sur la story : ferme le texte en cours, sinon en ajoute un à cet endroit.
            if (this.selected >= 0) {
                this.close();
            } else {
                const rect = this.stageTarget.getBoundingClientRect();
                this.create(newText({ y: clamp((event.clientY - rect.top) / rect.height, 0.08, 0.92) }));
            }
        }
        this.save();
        this.renderPanel();
    }

    /* Molette sur un texte (ordinateur) : taille. */
    wheel(event) {
        const node = event.target.closest('.st-layer');
        if (!node) return;
        event.preventDefault();
        const index = [...this.layersTarget.children].indexOf(node);
        const layer = this.layers[index];
        if (!layer) return;
        layer.size = clamp(layer.size * (event.deltaY < 0 ? 1.06 : 1 / 1.06), MIN_SIZE, MAX_SIZE);
        if (index !== this.selected) this.select(index);
        this.updateLayer();
        this.renderPanel();
        this.save();
    }

    /* Clavier : Entrée modifie le texte ciblé, les flèches le déplacent, Suppr le retire. */
    key(event) {
        const node = event.target.closest('.st-layer');
        if (!node) return;
        const index = [...this.layersTarget.children].indexOf(node);
        const layer = this.layers[index];
        if (!layer) return;
        const moves = { ArrowLeft: [-KEY_STEP, 0], ArrowRight: [KEY_STEP, 0], ArrowUp: [0, -KEY_STEP], ArrowDown: [0, KEY_STEP] };
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            this.select(index, true);
        } else if (moves[event.key]) {
            event.preventDefault();
            layer.x = clamp(layer.x + moves[event.key][0], 0, 1);
            layer.y = clamp(layer.y + moves[event.key][1], 0, 1);
            this.selected = index;
            this.updateLayer();
            this.save();
        } else if (event.key === 'Delete' || event.key === 'Backspace') {
            event.preventDefault();
            this.selected = index;
            this.remove();
        }
    }

    overTrash(event) {
        const rect = this.trashTarget.getBoundingClientRect();
        const margin = 24;
        return event.clientX > rect.left - margin && event.clientX < rect.right + margin && event.clientY > rect.top - margin && event.clientY < rect.bottom + margin;
    }

    /*
     * Envoi du formulaire : les textes sont d'abord rastérisés (asynchrone), puis le formulaire repart. En cas
     * d'échec, la story part sans rendu (le serveur garde les textes, affichés par la visionneuse).
     */
    async submit(event) {
        if (this.rasterized || !this.hasOverlaysTarget) return;
        const stories = this.items.map((item) => (this.texts.get(item.uid) || []).filter((layer) => layer.content.trim() !== ''));
        if (!stories.some((layers) => layers.length > 0)) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        this.rasterized = true;
        try {
            const transfer = new DataTransfer();
            for (const [position, layers] of stories.entries()) {
                if (layers.length === 0) continue;
                const blob = await rasterize(layers);
                transfer.items.add(new File([blob], `overlay-${position}.png`, { type: 'image/png' }));
            }
            this.overlaysTarget.files = transfer.files;
        } catch {
            this.overlaysTarget.value = '';
        }
        this.element.requestSubmit();
    }

    /* Champ caché : une liste de textes (non vides) par story, dans l'ordre des médias. */
    save() {
        const value = this.items.map((item) => (this.texts.get(item.uid) || []).filter((layer) => layer.content.trim() !== '').map((layer) => ({ ...layer, content: layer.content.trim() })));
        this.fieldTarget.value = value.some((layers) => layers.length > 0) ? JSON.stringify(value) : '';
    }

    renderEditor() {
        this.editorTarget.hidden = this.items.length === 0;
        if (this.current === null) {
            this.layersTarget.replaceChildren();
            this.mediaTarget.replaceChildren();
            this.shownMedia = null;
            this.renderPanel();
            return;
        }
        this.renderThumbs();
        this.renderMedia();
        this.renderLayers();
        this.renderPanel();
    }

    /* Vignettes des stories (à partir de deux) : choix de la story à décorer, avec son nombre de textes. */
    renderThumbs() {
        this.thumbsTarget.hidden = this.items.length < 2;
        this.thumbsTarget.replaceChildren(...this.items.map((item, index) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = `st-thumb${item.uid === this.current ? ' on' : ''}`;
            button.dataset.uid = item.uid;
            button.dataset.action = 'story-editor#choose';
            const count = (this.texts.get(item.uid) || []).filter((layer) => layer.content.trim() !== '').length;
            button.setAttribute('aria-label', `Story ${index + 1}${count ? ` (${count} texte${count > 1 ? 's' : ''})` : ''}`);
            button.setAttribute('aria-pressed', String(item.uid === this.current));
            const media = document.createElement(item.video ? 'video' : 'img');
            if (item.src) media.src = item.src;
            if (item.video) { media.muted = true; media.preload = 'metadata'; } else { media.alt = ''; }
            const badge = document.createElement('span');
            badge.className = 'num';
            badge.textContent = count ? `${index + 1} · Aa ${count}` : String(index + 1);
            button.append(media, badge);
            return button;
        }));
    }

    renderMedia() {
        const item = this.items.find((i) => i.uid === this.current);
        if (!item || this.shownMedia === `${item.uid}:${item.src}`) return;
        this.shownMedia = `${item.uid}:${item.src}`;
        const media = document.createElement(item.video ? 'video' : 'img');
        if (item.src) media.src = item.src;
        if (item.video) {
            Object.assign(media, { muted: true, loop: true, autoplay: true, playsInline: true });
        } else {
            media.alt = '';
        }
        media.draggable = false;
        this.mediaTarget.replaceChildren(media);
    }

    renderLayers() {
        const layers = this.layers;
        this.layersTarget.replaceChildren(...layers.map((layer, index) => this.layerNode(layer, index)));
        this.addTarget.disabled = this.current === null || layers.length >= MAX_LAYERS;
    }

    layerNode(layer, index, node = null) {
        const element = layerElement(layer, node);
        element.classList.toggle('on', index === this.selected);
        element.classList.toggle('empty', layer.content === '');
        element.tabIndex = 0;
        element.setAttribute('role', 'button');
        element.setAttribute('aria-label', layer.content ? `Texte « ${layer.content} » : Entrée pour le modifier, flèches pour le déplacer` : 'Nouveau texte');
        if (layer.content === '') element.firstElementChild.textContent = 'Votre texte';
        return element;
    }

    updateLayer() {
        const node = this.layersTarget.children[this.selected];
        if (node && this.layer) this.layerNode(this.layer, this.selected, node);
    }

    renderPanel() {
        const layer = this.layer;
        this.panelTarget.hidden = !layer;
        const count = this.layers.filter((l) => l.content.trim() !== '').length;
        this.countTarget.textContent = this.current === null ? '' : `${count} texte${count > 1 ? 's' : ''} sur cette story`;
        if (!layer) return;
        if (this.inputTarget.value !== layer.content) this.inputTarget.value = layer.content;
        this.sizeTarget.value = layer.size;
        this.rotationTarget.value = layer.rotation;
        const mark = (container, value) => container.querySelectorAll('button').forEach((button) => {
            const on = button.dataset.value === value;
            button.classList.toggle('on', on);
            button.setAttribute('aria-pressed', String(on));
        });
        mark(this.fontsTarget, layer.font);
        mark(this.backgroundsTarget, layer.background);
        mark(this.alignsTarget, layer.align);
        mark(this.colorsTarget, layer.color);
    }

    /* Boutons de police, de fond, d'alignement et de couleur. */
    buildTools() {
        const button = (name, value, label, build) => {
            const element = document.createElement('button');
            element.type = 'button';
            element.dataset.name = name;
            element.dataset.value = value;
            element.dataset.action = 'story-editor#edit';
            element.title = label;
            element.setAttribute('aria-label', label);
            element.setAttribute('aria-pressed', 'false');
            build(element);
            return element;
        };
        this.fontsTarget.replaceChildren(...FONTS.map((font) => button('font', font.value, `Police ${font.label}`, (element) => {
            element.className = 'st-chip';
            element.textContent = font.label;
            element.style.fontFamily = font.family;
        })));
        this.backgroundsTarget.replaceChildren(...BACKGROUNDS.map((background) => button('background', background.value, background.label, (element) => {
            element.className = `st-chip st-bg-${background.value}`;
            element.innerHTML = '<span aria-hidden="true">A</span>';
        })));
        this.alignsTarget.replaceChildren(...ALIGNS.map((align) => button('align', align.value, align.label, (element) => {
            element.className = 'st-chip st-align';
            element.innerHTML = `<svg class="i xs" aria-hidden="true" viewBox="0 0 16 16"><path d="${{ left: 'M2 3h12M2 6.5h8M2 10h12M2 13.5h8', center: 'M2 3h12M4 6.5h8M2 10h12M4 13.5h8', right: 'M2 3h12M6 6.5h8M2 10h12M6 13.5h8' }[align.value]}" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" fill="none"/></svg>`;
        })));
        this.colorsTarget.replaceChildren(...COLORS.map((color) => button('color', color, `Couleur ${color}`, (element) => {
            element.className = 'st-color';
            element.style.setProperty('--c', color);
        })));
    }
}
