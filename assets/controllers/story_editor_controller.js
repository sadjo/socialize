/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { ALIGNS, BACKGROUNDS, COLORS, EMOJIS, FONTS, MAX_LAYERS, MAX_LENGTH, MAX_SIZE, MAX_STICKERS, MIN_SIZE, clamp, layerElement, newSticker, newText, rasterize, stickerElement } from '../lib/story_layers.js';
import { t } from '../lib/i18n.js';

// Taille d'un sticker (part de la largeur du cadre) : bornes de StorySticker.
const STICKER_MIN = 0.03;
const STICKER_MAX = 0.9;
// Balayage horizontal du cadre (pixels) qui change de filtre.
const SWIPE = 50;
// Déplacement (en pixels) au-delà duquel un appui sur un calque devient un glissement.
const DRAG_THRESHOLD = 6;
// Pas des flèches du clavier sur un calque (part du cadre).
const KEY_STEP = 0.01;
const ALIGN_ICONS = { left: 'M2 3h12M2 6.5h8M2 10h12M2 13.5h8', center: 'M2 3h12M4 6.5h8M2 10h12M4 13.5h8', right: 'M2 3h12M6 6.5h8M2 10h12M6 13.5h8' };

// Calque à garder : un sticker, ou un texte non vide.
const visible = (layer) => layer.type === 'sticker' || layer.content.trim() !== '';

/*
 * Éditeur des stories en plein écran, façon Instagram, sur le formulaire « Nouvelle story » (avec compose).
 * - Les médias choisis arrivent par l'événement compose:changed ; le formulaire les montre en vignettes : une
 *   vignette ouvre l'éditeur sur sa story. Chaque story a ses textes, ses stickers et son filtre ; la musique vaut
 *   pour toutes.
 * - Plein écran (dialog) : la story, et par-dessus la barre d'outils (Aa, stickers, musique, filtres, Terminé).
 * - Texte écrit directement sur la story (contenteditable), au centre, au-dessus du clavier ; en mode texte, le fond et
 *   l'alignement en haut, les couleurs et les polices au-dessus du clavier, la taille sur un curseur vertical.
 * - Gestes : appui sur la story pour écrire, glisser pour placer, pincer pour agrandir et tourner, corbeille pour
 *   retirer, balayage horizontal pour changer de filtre. Clavier : Tab, Entrée, flèches, Suppr.
 * - Stickers et musique dans des panneaux qui montent par-dessus la story.
 * - Le bouton « Retour » du téléphone ferme l'éditeur plutôt que de quitter la page (entrée d'historique #editeur).
 * - Champs cachés : calques en JSON (StoryLayersType), filtres (StoryFiltersType) ; à l'envoi, les calques de chaque
 *   story sont aussi dessinés en PNG 1080×1920 (« overlay-<position>.png ») pour le rendu à partager.
 */
export default class extends Controller {
    static targets = ['field', 'overlays', 'filters', 'launch', 'thumbs', 'editor', 'screen', 'stage', 'media', 'layers', 'trash', 'toast', 'tools', 'add', 'filterToggle', 'textbar', 'bgToggle', 'alignToggle', 'size', 'textrows', 'colors', 'fonts', 'layerbar', 'rotation', 'filterStrip', 'nav', 'picker', 'music', 'pickerTab', 'pickerPanel', 'emojis', 'emojiInput', 'mentionInput', 'hashtagInput', 'locationInput', 'query', 'source', 'results', 'searchStatus'];
    static values = { filterList: { type: Array, default: [] }, searchUrl: String };

    connect() {
        this.items = [];
        this.texts = new Map(); // uid du média → liste de calques
        this.filterOf = new Map(); // uid du média → filtre
        this.current = null; // uid du média affiché
        this.selected = -1; // calque sélectionné
        this.editing = false; // texte sélectionné en cours d'écriture
        this.showFilters = false;
        this.library = 'openmoji'; // bibliothèque de stickers choisie
        this.pointers = new Map();
        this.gesture = null;
        this.onViewport = () => this.syncViewport();
        // « Retour » pendant l'éditeur : il le ferme. Turbo, lui, restaurerait la page depuis son cache et perdrait le
        // formulaire en cours : son écouteur d'historique est mis de côté tant que l'éditeur est ouvert.
        this.onPopState = () => {
            if (this.closingByBack) this.closingByBack = false;
            else if (this.opened) this.close({ fromHistory: true });
            setTimeout(() => this.resumeTurbo(), 0);
        };
        window.addEventListener('popstate', this.onPopState);
        // Boutons du mode texte : ils ne prennent pas le focus (le clavier reste ouvert).
        [this.textbarTarget, this.textrowsTarget].forEach((bar) => bar.addEventListener('mousedown', (event) => event.preventDefault()));
        this.editorTarget.addEventListener('close', () => { if (this.opened) this.close(); });
        this.buildTools();
        this.buildEmojis();
        this.renderAll();
    }

    disconnect() {
        window.removeEventListener('popstate', this.onPopState);
        this.resumeTurbo();
        this.unlock();
        this.pointers.clear();
    }

    get isOpen() {
        return this.editorTarget.open;
    }

    get layers() {
        if (this.current === null) return [];
        if (!this.texts.has(this.current)) this.texts.set(this.current, []);
        return this.texts.get(this.current);
    }

    get layer() {
        return this.layers[this.selected] ?? null;
    }

    /* compose:changed : médias choisis, dans l'ordre ; les calques des médias retirés sont oubliés. */
    media({ detail: { items } }) {
        this.items = items;
        const uids = new Set(items.map((item) => item.uid));
        [...this.texts.keys()].forEach((uid) => { if (!uids.has(uid)) this.texts.delete(uid); });
        [...this.filterOf.keys()].forEach((uid) => { if (!uids.has(uid)) this.filterOf.delete(uid); });
        if (!uids.has(this.current)) {
            this.current = items[0]?.uid ?? null;
            this.selected = -1;
            this.editing = false;
            this.shownMedia = null;
        }
        if (items.length === 0 && this.isOpen) this.close();
        this.save();
        this.renderAll();
    }

    /* Ouverture en plein écran, sur la story de la vignette touchée (ou la story en cours). */
    open(event) {
        const uid = Number(event?.currentTarget?.dataset.uid);
        if (uid) this.current = uid;
        if (this.current === null || this.isOpen) return;
        this.scrollY = window.scrollY;
        this.editorTarget.showModal();
        this.opened = true;
        document.documentElement.classList.add('st-locked');
        window.visualViewport?.addEventListener('resize', this.onViewport);
        window.visualViewport?.addEventListener('scroll', this.onViewport);
        this.syncViewport();
        // Entrée d'historique : « Retour » ferme l'éditeur.
        this.pauseTurbo();
        if (!history.state?.storyEditor) history.pushState({ storyEditor: true }, '', `${location.pathname}${location.search}#editeur`);
        this.shownMedia = null;
        this.renderAll();
    }

    close({ fromHistory = false } = {}) {
        if (!this.opened) return;
        this.opened = false;
        this.finish();
        this.closeSheets();
        this.selected = -1;
        if (this.isOpen) this.editorTarget.close();
        this.unlock();
        window.visualViewport?.removeEventListener('resize', this.onViewport);
        window.visualViewport?.removeEventListener('scroll', this.onViewport);
        if (!fromHistory && history.state?.storyEditor) {
            this.closingByBack = true;
            history.back();
        } else if (!fromHistory) {
            this.resumeTurbo();
        }
        // On revient où l'on était dans le formulaire.
        const y = this.scrollY ?? window.scrollY;
        setTimeout(() => window.scrollTo(0, y), 0);
        this.save();
        this.renderAll();
    }

    /* Échap : termine le texte, ferme un panneau, puis l'éditeur. */
    cancel(event) {
        event.preventDefault();
        if (this.editing) this.finish();
        else if (!this.pickerTarget.hidden || !this.musicTarget.hidden) this.closeSheets();
        else this.close();
    }

    pauseTurbo() {
        const listener = window.Turbo?.session?.history?.onPopState;
        if (!listener || this.turboPopState) return;
        window.removeEventListener('popstate', listener);
        this.turboPopState = listener;
    }

    resumeTurbo() {
        if (!this.turboPopState) return;
        window.addEventListener('popstate', this.turboPopState);
        this.turboPopState = null;
    }

    unlock() {
        document.documentElement.classList.remove('st-locked');
    }

    /* Clavier du téléphone : l'éditeur occupe la partie visible de l'écran, au-dessus du clavier. */
    syncViewport() {
        const viewport = window.visualViewport;
        if (!viewport) return;
        this.screenTarget.style.setProperty('--vvh', `${viewport.height}px`);
        this.screenTarget.style.setProperty('--vvt', `${viewport.offsetTop}px`);
    }

    choose({ currentTarget }) {
        this.finish();
        this.selected = -1;
        this.current = Number(currentTarget.dataset.uid);
        this.renderAll();
    }

    /* « Aa » : nouveau texte, écrit tout de suite. */
    add() {
        this.closeSheets();
        this.finish();
        this.create(newText());
    }

    create(layer) {
        if (this.current === null) return;
        this.prune();
        if (this.layers.filter((l) => l.type === 'text').length >= MAX_LAYERS) {
            this.toast(t('%n% textes au plus par story', { '%n%': MAX_LAYERS }));
            return;
        }
        // Mêmes police, fond et couleur que le texte précédent, pour enchaîner plusieurs textes du même style.
        const last = this.layers.filter((l) => l.type === 'text').at(-1);
        this.layers.push(last ? { ...layer, font: last.font, background: last.background, color: last.color, align: last.align } : layer);
        this.selected = this.layers.length - 1;
        this.startEditing();
    }

    /* Mode texte : le texte sélectionné s'écrit sur la story. */
    startEditing() {
        if (this.layer?.type !== 'text') return;
        this.editing = true;
        this.renderLayers();
        this.renderChrome();
        this.focusText();
    }

    focusText() {
        const span = this.layersTarget.children[this.selected]?.firstElementChild;
        if (!span) return;
        span.focus({ preventScroll: true });
        // Curseur à la fin du texte.
        const range = document.createRange();
        range.selectNodeContents(span);
        range.collapse(false);
        const selection = window.getSelection();
        selection?.removeAllRanges();
        selection?.addRange(range);
    }

    /* « Terminé » du mode texte (ou appui hors du texte) : un texte resté vide disparaît. */
    finish() {
        if (!this.editing) return;
        this.editing = false;
        this.selected = -1;
        this.prune();
        this.renderLayers();
        this.renderThumbs();
        this.renderChrome();
    }

    remove() {
        if (!this.layer) return;
        this.layers.splice(this.selected, 1);
        this.editing = false;
        this.selected = -1;
        this.save();
        this.renderLayers();
        this.renderThumbs();
        this.renderChrome();
    }

    prune() {
        if (this.current === null) return;
        const kept = this.layers.filter((layer, index) => visible(layer) || (this.editing && index === this.selected));
        this.texts.set(this.current, kept);
        if (this.selected >= kept.length) this.selected = -1;
        this.save();
    }

    /* Couleur, police (boutons) ; taille, rotation (curseurs). */
    edit(event) {
        const layer = this.layer;
        if (!layer) return;
        const element = event.currentTarget;
        const name = element.dataset.name;
        const value = element.dataset.value ?? element.value;
        if (name === 'size') layer.size = this.clampSize(layer, Number(value));
        else if (name === 'rotation') layer.rotation = clamp(Number(value), -180, 180);
        else layer[name] = value;
        this.updateLayer();
        if (name !== 'size' && name !== 'rotation') this.renderChrome();
        this.save();
        if (this.editing && element.tagName === 'BUTTON') this.focusText();
    }

    /* Boutons à bascule du mode texte : fond suivant, alignement suivant. */
    cycle({ currentTarget }) {
        const layer = this.layer;
        if (!layer) return;
        const name = currentTarget.dataset.name;
        const values = (name === 'background' ? BACKGROUNDS : ALIGNS).map((option) => option.value);
        layer[name] = values[(values.indexOf(layer[name]) + 1) % values.length];
        this.updateLayer();
        this.renderChrome();
        this.save();
        if (this.editing) this.focusText();
    }

    /* Saisie dans le texte de la story. */
    typed(event) {
        const layer = this.layer;
        if (!layer || layer.type !== 'text') return;
        const span = event.currentTarget;
        let text = span.innerText.replace(/\n$/, '');
        if (text.length > MAX_LENGTH) {
            text = text.slice(0, MAX_LENGTH);
            span.textContent = text;
            this.focusText();
        }
        layer.content = text;
        span.parentElement.classList.toggle('empty', text === '');
        this.save();
    }

    /* Gestes sur le cadre : appui, glissement, pincement à deux doigts. */
    down(event) {
        if (this.current === null) return;
        const node = event.target.closest('.st-layer');
        const index = node ? [...this.layersTarget.children].indexOf(node) : -1;
        // Texte en cours d'écriture : l'appui y place le curseur ; ailleurs, il termine le texte.
        if (this.editing) {
            if (index === this.selected) return;
            event.preventDefault();
            this.finish();
            return;
        }
        if (!this.pickerTarget.hidden || !this.musicTarget.hidden) {
            this.closeSheets();
            return;
        }
        this.stageTarget.setPointerCapture(event.pointerId);
        this.pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });

        if (this.pointers.size === 2 && this.layer) {
            const [a, b] = [...this.pointers.values()];
            this.gesture = { type: 'pinch', distance: Math.hypot(a.x - b.x, a.y - b.y), angle: Math.atan2(b.y - a.y, b.x - a.x), size: this.layer.size, rotation: this.layer.rotation };
            this.trashTarget.hidden = true;
            return;
        }
        if (this.pointers.size > 1) return;

        this.gesture = { type: index >= 0 ? 'layer' : 'stage', index, startX: event.clientX, startY: event.clientY, moved: false, x: this.layers[index]?.x, y: this.layers[index]?.y };
        if (index >= 0 && index !== this.selected) {
            this.selected = index;
            this.renderLayers();
            this.renderChrome();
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
        this.stageTarget.classList.add('dragging');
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
        this.stageTarget.classList.remove('dragging');
        if (!gesture) return;
        const released = event.type === 'pointerup';

        if (gesture.type === 'layer') {
            if (gesture.moved && released && this.overTrash(event)) {
                this.selected = gesture.index;
                this.remove();
                return;
            }
            // Simple appui : un texte s'écrit, un sticker est choisi (taille, rotation, corbeille).
            if (!gesture.moved && this.layers[gesture.index]?.type === 'text') {
                this.selected = gesture.index;
                this.startEditing();
                return;
            }
            this.renderChrome();
        } else if (gesture.type === 'stage' && released && Math.abs(event.clientX - gesture.startX) > SWIPE && Math.abs(event.clientX - gesture.startX) > 1.5 * Math.abs(event.clientY - gesture.startY)) {
            // Balayage horizontal : filtre suivant ou précédent, comme sur Instagram.
            this.shiftFilter(event.clientX < gesture.startX ? 1 : -1);
        } else if (gesture.type === 'stage' && released) {
            // Appui sur la story : désélectionne le calque choisi, sinon écrit un texte à cet endroit.
            if (this.selected >= 0) {
                this.selected = -1;
                this.renderLayers();
                this.renderChrome();
            } else {
                const rect = this.stageTarget.getBoundingClientRect();
                this.create(newText({ y: clamp((event.clientY - rect.top) / rect.height, 0.08, 0.92) }));
            }
        }
        this.save();
    }

    /* Molette sur un calque (ordinateur) : taille. */
    wheel(event) {
        const node = event.target.closest('.st-layer');
        if (!node) return;
        event.preventDefault();
        const index = [...this.layersTarget.children].indexOf(node);
        const layer = this.layers[index];
        if (!layer) return;
        layer.size = this.clampSize(layer, layer.size * (event.deltaY < 0 ? 1.06 : 1 / 1.06));
        if (index !== this.selected && !this.editing) {
            this.selected = index;
            this.renderLayers();
        }
        this.updateLayer();
        this.renderChrome();
        this.save();
    }

    /* Clavier : Entrée écrit le texte ciblé, les flèches déplacent le calque, Suppr le retire. */
    key(event) {
        if (this.editing) return;
        const node = event.target.closest('.st-layer');
        if (!node) return;
        const index = [...this.layersTarget.children].indexOf(node);
        const layer = this.layers[index];
        if (!layer) return;
        const moves = { ArrowLeft: [-KEY_STEP, 0], ArrowRight: [KEY_STEP, 0], ArrowUp: [0, -KEY_STEP], ArrowDown: [0, KEY_STEP] };
        if ((event.key === 'Enter' || event.key === ' ') && layer.type === 'text') {
            event.preventDefault();
            this.selected = index;
            this.startEditing();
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

    clampSize(layer, size) {
        return layer.type === 'sticker' ? clamp(size, STICKER_MIN, STICKER_MAX) : clamp(size, MIN_SIZE, MAX_SIZE);
    }

    toast(message) {
        this.toastTarget.textContent = message;
        this.toastTarget.classList.add('on');
        clearTimeout(this.toastTimer);
        this.toastTimer = setTimeout(() => this.toastTarget.classList.remove('on'), 1400);
    }

    /*
     * Envoi du formulaire : les calques sont d'abord rastérisés (asynchrone), puis le formulaire repart. En cas
     * d'échec, la story part sans rendu (le serveur garde les calques, affichés par la visionneuse).
     */
    async submit(event) {
        if (this.rasterized || !this.hasOverlaysTarget) return;
        if (this.isOpen) this.close();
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

    /* Champs cachés : calques (non vides) et filtre de chaque story, dans l'ordre des médias. */
    save() {
        // Le navigateur n'envoie que la référence des images (source, ref) : le serveur les copie lui-même.
        const value = this.items.map((item) => (this.texts.get(item.uid) || []).filter(visible).map(({ src, animated, ...layer }) => ({ ...layer, content: layer.content.trim() })));
        this.fieldTarget.value = value.some((layers) => layers.length > 0) ? JSON.stringify(value) : '';
        const filters = this.items.map((item) => this.filterOf.get(item.uid) || 'original');
        this.filtersTarget.value = filters.some((f) => f !== 'original') ? filters.join(',') : '';
    }

    renderAll() {
        this.launchTarget.hidden = this.items.length === 0;
        this.renderThumbs();
        if (!this.isOpen) return;
        this.renderMedia();
        this.renderFilters();
        this.renderLayers();
        this.renderChrome();
    }

    /* Vignettes des stories : dans le formulaire (ouvrent l'éditeur) et dans l'éditeur (changent de story). */
    renderThumbs() {
        const build = (action) => this.items.map((item, index) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = `st-thumb${item.uid === this.current ? ' on' : ''}`;
            button.dataset.uid = item.uid;
            button.dataset.action = `story-editor#${action}`;
            const count = (this.texts.get(item.uid) || []).filter(visible).length;
            const filtered = (this.filterOf.get(item.uid) || 'original') !== 'original';
            const name = action === 'open' ? t('Décorer la story %n%', { '%n%': index + 1 }) : t('Story %n%', { '%n%': index + 1 });
            const elements = count > 1 ? t('%count% éléments', { '%count%': count }) : t('%count% élément', { '%count%': count });
            button.setAttribute('aria-label', count ? `${name} (${elements})` : name);
            button.setAttribute('aria-pressed', String(item.uid === this.current));
            const media = document.createElement(item.video ? 'video' : 'img');
            if (item.src) media.src = item.src;
            if (item.video) { media.muted = true; media.preload = 'metadata'; } else { media.alt = ''; }
            const filter = this.filterListValue.find((f) => f.value === this.filterOf.get(item.uid));
            if (filter && filter.css !== 'none') media.style.filter = filter.css;
            const badge = document.createElement('span');
            badge.className = 'num';
            badge.textContent = `${index + 1}${count ? ` · ${count}` : ''}${filtered ? ' ✨' : ''}`;
            button.append(media, badge);
            return button;
        });
        this.thumbsTarget.replaceChildren(...build('open'));
        this.navTarget.replaceChildren(...build('choose'));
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
        this.layersTarget.replaceChildren(...this.layers.map((layer, index) => this.layerNode(layer, index)));
        this.stageTarget.classList.toggle('is-editing', this.editing);
    }

    layerNode(layer, index, node = null) {
        if (layer.type === 'sticker') {
            const sticker = stickerElement(layer, node);
            sticker.classList.toggle('on', index === this.selected);
            sticker.tabIndex = 0;
            sticker.setAttribute('role', 'button');
            sticker.setAttribute('aria-label', layer.kind === 'image'
                ? t('Sticker image : flèches pour le déplacer, Suppr pour le retirer')
                : t('Sticker « %content% » : flèches pour le déplacer, Suppr pour le retirer', { '%content%': layer.content }));
            return sticker;
        }
        const editing = this.editing && index === this.selected;
        // En écriture, le texte vient de la saisie : on ne le réécrit pas (le curseur resterait au début).
        const element = layerElement(layer, node, { text: !editing || node === null });
        element.classList.toggle('on', index === this.selected);
        element.classList.toggle('editing', editing);
        element.classList.toggle('empty', layer.content === '');
        element.tabIndex = editing ? -1 : 0;
        element.setAttribute('role', editing ? 'presentation' : 'button');
        if (editing) element.removeAttribute('aria-label');
        else element.setAttribute('aria-label', t('Texte « %content% » : Entrée pour le modifier, flèches pour le déplacer', { '%content%': layer.content }));
        const span = element.firstElementChild;
        if (editing && !span.isContentEditable) {
            try {
                span.contentEditable = 'plaintext-only';
            } catch {
                span.contentEditable = 'true';
            }
            span.setAttribute('role', 'textbox');
            span.setAttribute('aria-label', t('Texte de la story'));
            span.spellcheck = false;
            span.dataset.action = 'input->story-editor#typed';
        } else if (!editing && span.isContentEditable) {
            span.removeAttribute('contenteditable');
            span.removeAttribute('role');
            span.removeAttribute('aria-label');
            delete span.dataset.action;
        }
        return element;
    }

    updateLayer() {
        const node = this.layersTarget.children[this.selected];
        if (node && this.layer) this.layerNode(this.layer, this.selected, node);
    }

    /* Barres d'outils selon l'état : outils, mode texte, calque choisi, filtres, vignettes. */
    renderChrome() {
        const layer = this.layer;
        const sheet = !this.pickerTarget.hidden || !this.musicTarget.hidden;
        this.toolsTarget.hidden = this.editing;
        this.textbarTarget.hidden = !this.editing;
        this.textrowsTarget.hidden = !this.editing;
        this.layerbarTarget.hidden = this.editing || !layer || sheet;
        this.sizeTarget.hidden = !layer || sheet;
        // Un calque choisi range le bandeau des filtres.
        if (layer && !this.editing) this.showFilters = false;
        this.filterStripTarget.hidden = !this.showFilters || this.editing || sheet;
        this.filterToggleTarget.setAttribute('aria-pressed', String(this.showFilters));
        this.filterToggleTarget.classList.toggle('on', this.showFilters);
        this.navTarget.hidden = this.items.length < 2 || this.editing || sheet;
        this.addTarget.disabled = this.layers.filter((l) => l.type === 'text').length >= MAX_LAYERS;
        if (!layer) return;
        const sticker = layer.type === 'sticker';
        this.sizeTarget.min = sticker ? STICKER_MIN : MIN_SIZE;
        this.sizeTarget.max = sticker ? STICKER_MAX : MAX_SIZE;
        this.sizeTarget.value = layer.size;
        this.rotationTarget.value = layer.rotation;
        if (sticker) return;
        this.bgToggleTarget.dataset.bg = layer.background;
        this.bgToggleTarget.style.setProperty('--c', layer.color);
        this.bgToggleTarget.title = t(BACKGROUNDS.find((b) => b.value === layer.background)?.label || '');
        this.alignToggleTarget.title = t(ALIGNS.find((a) => a.value === layer.align)?.label || '');
        this.alignToggleTarget.innerHTML = `<svg class="i sm" aria-hidden="true" viewBox="0 0 16 16"><path d="${ALIGN_ICONS[layer.align]}" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" fill="none"/></svg>`;
        const mark = (container, value) => container.querySelectorAll('button').forEach((button) => {
            const on = button.dataset.value === value;
            button.classList.toggle('on', on);
            button.setAttribute('aria-pressed', String(on));
        });
        mark(this.fontsTarget, layer.font);
        mark(this.colorsTarget, layer.color);
    }

    /* Panneaux (stickers, musique) par-dessus la story. */
    openSheet({ currentTarget }) {
        this.finish();
        this.selected = -1;
        const sheet = currentTarget.dataset.sheet;
        this.pickerTarget.hidden = sheet !== 'picker';
        this.musicTarget.hidden = sheet !== 'music';
        this.renderLayers();
        this.renderChrome();
    }

    closeSheets() {
        this.pickerTarget.hidden = true;
        this.musicTarget.hidden = true;
        if (this.isOpen) this.renderChrome();
    }

    toggleFilters() {
        this.finish();
        this.closeSheets();
        this.selected = -1;
        this.showFilters = !this.showFilters;
        this.renderFilters();
        this.renderLayers();
        this.renderChrome();
    }

    /* Filtres : aperçus de la story choisie, chacun avec son filtre. */
    renderFilters() {
        const item = this.items.find((i) => i.uid === this.current);
        const chosen = this.filterOf.get(this.current) || 'original';
        if (!item || !this.showFilters) return;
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
            label.textContent = t(filter.label);
            button.append(preview, label);
            return button;
        }));
    }

    chooseFilter({ currentTarget }) {
        if (this.current === null) return;
        this.filterOf.set(this.current, currentTarget.dataset.value);
        this.applyFilter();
        this.renderFilters();
        this.renderThumbs();
        this.save();
    }

    shiftFilter(step) {
        const values = this.filterListValue.map((f) => f.value);
        if (this.current === null || values.length === 0) return;
        const index = values.indexOf(this.filterOf.get(this.current) || 'original');
        this.filterOf.set(this.current, values[(index + step + values.length) % values.length]);
        this.applyFilter();
        this.renderFilters();
        this.renderThumbs();
        this.save();
        this.toast(this.filterListValue.find((f) => f.value === this.filterOf.get(this.current))?.label ? t(this.filterListValue.find((f) => f.value === this.filterOf.get(this.current)).label) : '');
    }

    applyFilter() {
        const filter = this.filterListValue.find((f) => f.value === (this.filterOf.get(this.current) || 'original'));
        const media = this.mediaTarget.firstElementChild;
        if (media) media.style.filter = filter && filter.css !== 'none' ? filter.css : '';
    }

    /* Stickers : onglets emojis, infos, images. */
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
        this.emojisTarget.replaceChildren(...EMOJIS.map((emoji) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'st-emoji';
            button.textContent = emoji;
            button.dataset.emoji = emoji;
            button.dataset.action = 'story-editor#addEmoji';
            button.setAttribute('aria-label', t('Sticker %name%', { '%name%': emoji }));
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
        this.searchStatusTarget.textContent = t('Recherche…');
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const data = await response.json();
            if (token !== this.searchToken) return;
            const results = data.results || [];
            this.searchStatusTarget.textContent = data.error || (results.length === 0 ? (this.queryTarget.value.trim() ? t('Aucun résultat : essayez un mot en anglais.') : t('Cherchez un mot (en anglais : heart, sun, cat…).')) : '');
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
                button.setAttribute('aria-label', result.animated ? t('Sticker %name% (animé)', { '%name%': result.title }) : t('Sticker %name%', { '%name%': result.title }));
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
            if (token === this.searchToken) this.searchStatusTarget.textContent = t('La bibliothèque est injoignable pour le moment.');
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
            this.toast(t('%n% stickers au plus par story', { '%n%': MAX_STICKERS }));
            return;
        }
        this.layers.push(sticker);
        this.selected = this.layers.length - 1;
        this.closeSheets();
        this.save();
        this.renderLayers();
        this.renderThumbs();
        this.renderChrome();
    }

    /* Rangées du mode texte : couleurs et polices. */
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
        this.fontsTarget.replaceChildren(...FONTS.map((font) => button('font', font.value, t('Police %name%', { '%name%': t(font.label) }), (element) => {
            element.className = 'st-chip';
            element.textContent = t(font.label);
            element.style.fontFamily = font.family;
        })));
        this.colorsTarget.replaceChildren(...COLORS.map((color) => button('color', color, t('Couleur %color%', { '%color%': color }), (element) => {
            element.className = 'st-color';
            element.style.setProperty('--c', color);
        })));
    }
}
