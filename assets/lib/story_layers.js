/*
 * Textes posés sur une story : rendu commun à l'éditeur (story_editor_controller) et à la visionneuse
 * (story_viewer_controller). Un calque est placé dans un cadre 9:16 (classe st-stage, conteneur CSS) : x et y (0 à 1)
 * situent son centre, size est la hauteur des lettres en part de la largeur du cadre, rotation est en degrés.
 * Les valeurs possibles suivent src/Core/Domain/Story (StoryFont, TextBackground, TextAlign, StoryText).
 */

// Familles déclarées dans app.css (@font-face « Story … »).
export const FONTS = [
    { value: 'classic', label: 'Classique', family: '"Story Classic"' },
    { value: 'serif', label: 'Élégante', family: '"Story Serif"' },
    { value: 'typewriter', label: 'Machine à écrire', family: '"Story Typewriter"' },
    { value: 'handwriting', label: 'Manuscrite', family: '"Story Handwriting"' },
    { value: 'strong', label: 'Affiche', family: '"Story Strong"' },
    { value: 'neon', label: 'Néon', family: '"Story Neon"' },
];

export const BACKGROUNDS = [
    { value: 'none', label: 'Sans fond' },
    { value: 'solid', label: 'Fond plein' },
    { value: 'translucent', label: 'Fond translucide' },
    { value: 'outline', label: 'Contour' },
];

export const ALIGNS = [
    { value: 'center', label: 'Centré' },
    { value: 'left', label: 'À gauche' },
    { value: 'right', label: 'À droite' },
];

export const COLORS = ['#ffffff', '#000000', '#ff3b30', '#ff9500', '#ffcc00', '#34c759', '#00c7be', '#007aff', '#5856d6', '#af52de', '#ff2d55', '#a2845e'];

export const MAX_LAYERS = 10;
export const MAX_LENGTH = 200;
export const MIN_SIZE = 0.03;
export const MAX_SIZE = 0.25;
export const DEFAULT_SIZE = 0.07;

export const clamp = (value, min, max) => Math.min(max, Math.max(min, value));

/* Noir ou blanc, le plus lisible sur la couleur donnée (#rrggbb). */
export function textColorOn(hex) {
    const n = parseInt(hex.slice(1), 16);
    const [r, g, b] = [(n >> 16) & 255, (n >> 8) & 255, n & 255].map((c) => {
        const v = c / 255;
        return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b > 0.4 ? '#000000' : '#ffffff';
}

export function newText(overrides = {}) {
    return { type: 'text', content: '', font: 'classic', color: '#ffffff', background: 'none', align: 'center', x: 0.5, y: 0.42, size: DEFAULT_SIZE, rotation: 0, ...overrides };
}

/* Élément d'un calque texte (créé, ou mis à jour s'il est fourni). Le texte passe par textContent. */
export function layerElement(layer, element = null) {
    const node = element || document.createElement('div');
    node.className = 'st-layer';
    node.dataset.font = layer.font;
    node.dataset.bg = layer.background;
    node.style.setProperty('--x', layer.x);
    node.style.setProperty('--y', layer.y);
    node.style.setProperty('--s', layer.size);
    node.style.setProperty('--r', layer.rotation);
    node.style.setProperty('--a', layer.align);
    node.style.setProperty('--c', layer.color);
    node.style.setProperty('--fg', textColorOn(layer.color));
    let span = node.firstElementChild;
    if (!span) {
        span = document.createElement('span');
        node.appendChild(span);
    }
    span.textContent = layer.content;
    return node;
}

/* Remplace les calques affichés dans le conteneur. */
export function renderLayers(container, layers) {
    container.replaceChildren(...(layers || []).filter((layer) => layer.type === 'text' && layer.content).map((layer) => layerElement(layer)));
}
