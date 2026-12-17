/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { ALIGNS, BACKGROUNDS, COLORS, EMOJIS, FONTS, MAX_LAYERS, MAX_LENGTH, MAX_SIZE, MAX_STICKERS, MIN_SIZE, clamp, layerElement, newSticker, newText, rasterize, stickerElement } from '../lib/story_layers.js';

// Taille d'un sticker (part de la largeur du cadre) : bornes de StorySticker.
const STICKER_MIN = 0.03;
const STICKER_MAX = 0.9;
// Balayage horizontal du cadre (pixels) qui change de filtre.
const SWIPE = 50;

// Calque à garder : un sticker, ou un texte non vide.
const visible = (layer) => layer.type === 'sticker' || layer.content.trim() !== '';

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
 * - Stickers : emojis, mention, hashtag, heure, lieu, images et GIF des bibliothèques libres (OpenMoji, Openverse),
 *   cherchés et relayés par le serveur ; placés comme les textes.
 * - Filtres : bandeau d'aperçus sous la story, ou balayage horizontal du cadre ; un champ caché les envoie.
 * - Les textes partent en JSON dans un champ caché : une liste par story, dans l'ordre des médias (StoryLayersType).
 * - À l'envoi, les textes de chaque story sont aussi dessinés en PNG 1080×1920 (« overlay-<position>.png »), que le
 *   serveur incruste dans la story à partager (avec la musique).
 */
export default class extends Controller {
    static targets = ['field', 'overlays', 'filters', 'editor', 'thumbs', 'stage', 'media', 'layers', 'trash', 'panel', 'input', 'fonts', 'backgrounds', 'aligns', 'colors', 'size', 'rotation', 'add', 'count', 'filterStrip', 'picker', 'pickerTab', 'pickerPanel', 'emojis', 'emojiInput', 'mentionInput', 'hashtagInput', 'locationInput', 'query', 'source', 'results', 'searchStatus'];
    static values = { filterList: { type: Array, default: [] }, searchUrl: String };

    connect() {
        this.items = [];
        this.texts = new Map(); // uid du média → liste de calques
        this.filterOf = new Map(); // uid du média → filtre
        this.library = 'openmoji'; // bibliothèque de stickers choisie
        this.current = null; // uid du média affiché
        this.selected = -1; // calque sélectionné
        this.pointers = new Map();
        this.gesture = null;
        this.buildTools();
        this.buildEmojis();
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
        [...this.filterOf.keys()].forEach((uid) => { if (!uids.has(uid)) this.filterOf.delete(uid); });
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
        if (this.layers.filter((l) => l.type === 'text').length >= MAX_LAYERS) {
            this.countTarget.textContent = `${MAX_LAYERS} textes au plus par story.`;
            return;
        }
        // Mêmes police, fond et couleur que le texte précédent, pour enchaîner plusieurs textes du même style.
        const last = this.layers.filter((l) => l.type === 'text').at(-1);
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
        const kept = this.layers.filter((layer, index) => visible(layer) || index === this.selected);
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
        else if (name === 'size') layer.size = this.clampSize(layer, Number(value));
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
            this.layer.size = this.clampSize(this.layer, gesture.size * scale);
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
        } else if (gesture.type === 'stage' && event.type === 'pointerup' && Math.abs(event.clientX - gesture.startX) > SWIPE && Math.abs(event.clientX - gesture.startX) > 1.5 * Math.abs(event.clientY - gesture.startY)) {
            // Balayage horizontal : filtre suivant ou précédent, comme sur Instagram.
            this.shiftFilter(event.clientX < gesture.startX ? 1 : -1);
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
        layer.size = this.clampSize(layer, layer.size * (event.deltaY < 0 ? 1.06 : 1 / 1.06));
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
        const stories = this.items.map((item) => (this.texts.get(item.uid) || []).filter(visible));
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
        // Le navigateur n'envoie que la référence des images (source, ref) : le serveur les copie lui-même.
        const value = this.items.map((item) => (this.texts.get(item.uid) || []).filter(visible).map(({ src, animated, ...layer }) => ({ ...layer, content: layer.content.trim() })));
        this.fieldTarget.value = value.some((layers) => layers.length > 0) ? JSON.stringify(value) : '';
        if (this.hasFiltersTarget) {
            const filters = this.items.map((item) => this.filterOf.get(item.uid) || 'original');
            this.filtersTarget.value = filters.some((f) => f !== 'original') ? filters.join(',') : '';
        }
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
        this.renderFilters();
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
            const count = (this.texts.get(item.uid) || []).filter(visible).length;
            button.setAttribute('aria-label', `Story ${index + 1}${count ? ` (${count} élément${count > 1 ? 's' : ''})` : ''}`);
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
        this.applyFilter();
    }

    renderLayers() {
        const layers = this.layers;
        this.layersTarget.replaceChildren(...layers.map((layer, index) => this.layerNode(layer, index)));
        this.addTarget.disabled = this.current === null || layers.filter((l) => l.type === 'text').length >= MAX_LAYERS;
    }

    layerNode(layer, index, node = null) {
        if (layer.type === 'sticker') {
            const sticker = stickerElement(layer, node);
            sticker.classList.toggle('on', index === this.selected);
            sticker.tabIndex = 0;
            sticker.setAttribute('role', 'button');
            sticker.setAttribute('aria-label', `Sticker ${layer.kind === 'image' ? 'image' : `« ${layer.content} »`} : flèches pour le déplacer, Suppr pour le retirer`);
            return sticker;
        }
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
        const texts = this.layers.filter((l) => l.type === 'text' && l.content.trim() !== '').length;
        const stickers = this.layers.filter((l) => l.type === 'sticker').length;
        this.countTarget.textContent = this.current === null ? '' : `${texts} texte${texts > 1 ? 's' : ''}, ${stickers} sticker${stickers > 1 ? 's' : ''}`;
        if (!layer) return;
        const sticker = layer.type === 'sticker';
        this.panelTarget.classList.toggle('is-sticker', sticker);
        this.sizeTarget.min = sticker ? STICKER_MIN : MIN_SIZE;
        this.sizeTarget.max = sticker ? STICKER_MAX : MAX_SIZE;
        this.sizeTarget.value = layer.size;
        this.rotationTarget.value = layer.rotation;
        if (sticker) return;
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

    clampSize(layer, size) {
        return layer.type === 'sticker' ? clamp(size, STICKER_MIN, STICKER_MAX) : clamp(size, MIN_SIZE, MAX_SIZE);
    }

    /* Filtres : aperçus de la story choisie, chacun avec son filtre. */
    renderFilters() {
        if (!this.hasFilterStripTarget) return;
        const item = this.items.find((i) => i.uid === this.current);
        const chosen = this.filterOf.get(this.current) || 'original';
        this.filterStripTarget.hidden = !item;
        if (!item) return;
        this.filterStripTarget.replaceChildren(...this.filterListValue.map((filter) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = `st-filter${filter.value === chosen ? ' on' : ''}`;
            button.dataset.value = filter.value;
            button.dataset.action = 'story-editor#chooseFilter';
            button.setAttribute('aria-pressed', String(filter.value === chosen));
            const preview = document.createElement(item.video ? 'video' : 'img');
            if (item.src) preview.src = item.src;
            if (item.video) { preview.muted = true; preview.preload = 'metadata'; } else { preview.alt = ''; }
            preview.style.filter = filter.css;
            const label = document.createElement('span');
            label.textContent = filter.label;
            button.append(preview, label);
            return button;
        }));
    }

    chooseFilter({ currentTarget }) {
        if (this.current === null) return;
        this.filterOf.set(this.current, currentTarget.dataset.value);
        this.applyFilter();
        this.renderFilters();
        this.save();
    }

    shiftFilter(step) {
        const values = this.filterListValue.map((f) => f.value);
        if (this.current === null || values.length === 0) return;
        const index = values.indexOf(this.filterOf.get(this.current) || 'original');
        this.filterOf.set(this.current, values[(index + step + values.length) % values.length]);
        this.applyFilter();
        this.renderFilters();
        this.save();
        const filter = this.filterListValue.find((f) => f.value === this.filterOf.get(this.current));
        this.countTarget.textContent = `Filtre : ${filter?.label || ''}`;
    }

    applyFilter() {
        const filter = this.filterListValue.find((f) => f.value === (this.filterOf.get(this.current) || 'original'));
        const media = this.mediaTarget.firstElementChild;
        if (media) media.style.filter = filter && filter.css !== 'none' ? filter.css : '';
    }

    /* Stickers : panneau de choix (emojis, infos, images). */
    openPicker() {
        if (this.current === null) return;
        this.close();
        this.pickerTarget.hidden = false;
        this.pickerTarget.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }

    closePicker() {
        this.pickerTarget.hidden = true;
    }

    pickerTab({ currentTarget }) {
        const tab = currentTarget.dataset.tab;
        this.pickerTabTargets.forEach((button) => {
            const on = button.dataset.tab === tab;
            button.classList.toggle('on', on);
            button.setAttribute('aria-selected', String(on));
        });
        this.pickerPanelTargets.forEach((panel) => { panel.hidden = panel.dataset.tab !== tab; });
        if (tab === 'image' && this.resultsTarget.childElementCount === 0) this.search();
    }

    buildEmojis() {
        if (!this.hasEmojisTarget) return;
        this.emojisTarget.replaceChildren(...EMOJIS.map((emoji) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'st-emoji';
            button.textContent = emoji;
            button.dataset.emoji = emoji;
            button.dataset.action = 'story-editor#addEmoji';
            button.setAttribute('aria-label', `Sticker ${emoji}`);
            return button;
        }));
    }

    addEmoji({ currentTarget }) {
        const emoji = currentTarget.dataset.emoji || this.emojiInputTarget.value.trim();
        if (!emoji) return;
        this.emojiInputTarget.value = '';
        this.addSticker(newSticker('emoji', { content: emoji }));
    }

    addInfo({ currentTarget }) {
        const kind = currentTarget.dataset.kind;
        let content = '';
        if (kind === 'clock') {
            const now = new Date();
            content = `${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`;
        } else {
            const input = this[`${kind}InputTarget`];
            content = input.value.trim().replace(/^[@#]/, '');
            if (!content) {
                input.focus();
                return;
            }
            if (kind === 'mention') content = `@${content}`;
            if (kind === 'hashtag') content = `#${content.replace(/\s+/g, '')}`;
            input.value = '';
        }
        this.addSticker(newSticker(kind, { content }));
    }

    source({ currentTarget }) {
        this.library = currentTarget.dataset.source;
        this.sourceTargets.forEach((button) => {
            const on = button.dataset.source === this.library;
            button.classList.toggle('on', on);
            button.setAttribute('aria-pressed', String(on));
        });
        this.search();
    }

    /* Recherche dans la bibliothèque choisie (relayée par le serveur). */
    async search() {
        const token = (this.searchToken = (this.searchToken || 0) + 1);
        const url = new URL(this.searchUrlValue, window.location.href);
        url.searchParams.set('source', this.library);
        url.searchParams.set('q', this.queryTarget.value.trim());
        this.searchStatusTarget.textContent = 'Recherche…';
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const data = await response.json();
            if (token !== this.searchToken) return;
            const results = data.results || [];
            this.searchStatusTarget.textContent = data.error || (results.length === 0 ? (this.queryTarget.value.trim() ? 'Aucun résultat : essayez un mot en anglais.' : 'Cherchez un mot (en anglais : heart, sun, cat…).') : '');
            this.resultsTarget.replaceChildren(...results.map((result) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'st-result';
                button.dataset.action = 'story-editor#addImage';
                button.dataset.source = result.source;
                button.dataset.ref = result.ref;
                button.dataset.file = result.file;
                button.dataset.animated = result.animated ? '1' : '';
                button.title = result.title;
                button.setAttribute('aria-label', `Sticker ${result.title}${result.animated ? ' (animé)' : ''}`);
                const img = document.createElement('img');
                img.loading = 'lazy';
                img.alt = '';
                img.src = result.src;
                button.appendChild(img);
                if (result.animated) {
                    const badge = document.createElement('span');
                    badge.textContent = 'GIF';
                    button.appendChild(badge);
                }
                return button;
            }));
        } catch {
            if (token === this.searchToken) this.searchStatusTarget.textContent = 'La bibliothèque est injoignable pour le moment.';
        }
    }

    addImage({ currentTarget }) {
        const { source, ref, file, animated } = currentTarget.dataset;
        this.addSticker(newSticker('image', { source, ref, src: file, animated: animated === '1' }));
    }

    addSticker(sticker) {
        if (this.current === null) return;
        this.prune();
        if (this.layers.filter((l) => l.type === 'sticker').length >= MAX_STICKERS) {
            this.countTarget.textContent = `${MAX_STICKERS} stickers au plus par story.`;
            return;
        }
        this.layers.push(sticker);
        this.closePicker();
        this.select(this.layers.length - 1);
        this.save();
        this.renderThumbs();
        this.stageTarget.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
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
