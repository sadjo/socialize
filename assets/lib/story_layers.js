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

/*
 * Rastérisation (lot « rendu à plat ») : les textes dessinés dans un canevas transparent de la taille du rendu final
 * (1080×1920), envoyés avec le formulaire et incrustés par le serveur dans l'image ou la vidéo partagée. Le dessin
 * reprend les règles du CSS (.st-layer) : mêmes polices, retour à la ligne à 88 % de la largeur, fond par ligne
 * arrondi, ombre, contour, lueur du néon.
 */
export const RENDER_WIDTH = 1080;
export const RENDER_HEIGHT = 1920;

const METRICS = {
    classic: { weight: 700, line: 1.25 },
    serif: { weight: 700, line: 1.25 },
    typewriter: { weight: 700, line: 1.25 },
    handwriting: { weight: 700, line: 1.15 },
    strong: { weight: 400, line: 1.1, spacing: 0.02 },
    neon: { weight: 400, line: 1.4 },
};
const PAD_X = 0.3;
const PAD_Y = 0.06;
const RADIUS = 0.24;

function fontOf(layer, px) {
    const family = FONTS.find((f) => f.value === layer.font) || FONTS[0];
    return `${METRICS[layer.font]?.weight ?? 700} ${px}px ${family.family}, sans-serif`;
}

/* Lignes du texte, coupées comme le navigateur (mots entiers, mot trop long coupé n'importe où). */
function wrap(ctx, text, max) {
    const lines = [];
    for (const paragraph of text.split('\n')) {
        let line = '';
        for (const word of paragraph.split(/(\s+)/)) {
            const candidate = line + word;
            if (line === '' || ctx.measureText(candidate.trimEnd()).width <= max) {
                line = candidate;
                continue;
            }
            lines.push(line.trimEnd());
            line = word.trimStart();
            // Mot plus large que la ligne : coupé lettre par lettre.
            while (ctx.measureText(line).width > max && line.length > 1) {
                let cut = line.length - 1;
                while (cut > 1 && ctx.measureText(line.slice(0, cut)).width > max) cut--;
                lines.push(line.slice(0, cut));
                line = line.slice(cut);
            }
        }
        lines.push(line.trimEnd());
    }
    return lines;
}

function roundRect(ctx, x, y, w, h, r) {
    ctx.beginPath();
    if (ctx.roundRect) ctx.roundRect(x, y, w, h, r);
    else ctx.rect(x, y, w, h);
    ctx.fill();
}

export function drawLayer(ctx, layer, width = RENDER_WIDTH, height = RENDER_HEIGHT) {
    const metrics = METRICS[layer.font] || METRICS.classic;
    const px = layer.size * width;
    ctx.save();
    ctx.font = fontOf(layer, px);
    if ('letterSpacing' in ctx) ctx.letterSpacing = `${(metrics.spacing || 0) * px}px`;
    ctx.textBaseline = 'middle';
    ctx.textAlign = 'left';
    const pad = PAD_X * px;
    const lines = wrap(ctx, layer.content, 0.88 * width - 2 * pad);
    const widths = lines.map((line) => ctx.measureText(line).width);
    const lineHeight = metrics.line * px;
    const blockWidth = Math.max(...widths) + 2 * pad;
    const blockHeight = lines.length * lineHeight;

    ctx.translate(layer.x * width, layer.y * height);
    ctx.rotate((layer.rotation * Math.PI) / 180);
    ctx.translate(-blockWidth / 2, -blockHeight / 2);

    const boxHeight = Math.min(metrics.line, 1.2) * px + 2 * PAD_Y * px;
    lines.forEach((line, i) => {
        if (line === '') return;
        const w = widths[i] + 2 * pad;
        const left = layer.align === 'left' ? 0 : layer.align === 'right' ? blockWidth - w : (blockWidth - w) / 2;
        const middle = i * lineHeight + lineHeight / 2;
        if (layer.background === 'solid' || layer.background === 'translucent') {
            ctx.fillStyle = layer.background === 'solid' ? layer.color : 'rgba(0, 0, 0, 0.55)';
            roundRect(ctx, left, middle - boxHeight / 2, w, boxHeight, RADIUS * px);
        }
        const x = left + pad;
        if (layer.background === 'outline') {
            ctx.lineJoin = 'round';
            ctx.lineWidth = 0.09 * px;
            ctx.strokeStyle = layer.color;
            ctx.strokeText(line, x, middle);
            ctx.fillStyle = '#ffffff';
            ctx.fillText(line, x, middle);
        } else if (layer.background === 'solid') {
            ctx.fillStyle = textColorOn(layer.color);
            ctx.fillText(line, x, middle);
        } else if (layer.background === 'none' && layer.font === 'neon') {
            // Lueur : le texte redessiné avec des halos de sa couleur, puis éclairci au centre.
            ctx.fillStyle = layer.color;
            for (const blur of [0.4, 0.12]) {
                ctx.shadowColor = layer.color;
                ctx.shadowBlur = blur * px;
                ctx.fillText(line, x, middle);
            }
            ctx.shadowColor = 'transparent';
            ctx.fillStyle = mix(layer.color, 0.3);
            ctx.fillText(line, x, middle);
        } else {
            if (layer.background === 'none') {
                ctx.shadowColor = 'rgba(0, 0, 0, 0.5)';
                ctx.shadowBlur = 0.22 * px;
                ctx.shadowOffsetY = 0.03 * px;
            }
            ctx.fillStyle = layer.color;
            ctx.fillText(line, x, middle);
            ctx.shadowColor = 'transparent';
        }
    });
    ctx.restore();
}

/* Couleur #rrggbb mêlée de blanc (part de la couleur : share). */
function mix(hex, share) {
    const n = parseInt(hex.slice(1), 16);
    const channel = (c) => Math.round(c * share + 255 * (1 - share));
    return `rgb(${channel((n >> 16) & 255)}, ${channel((n >> 8) & 255)}, ${channel(n & 255)})`;
}

/* Textes d'une story en PNG transparent 1080×1920 (polices chargées d'abord). */
export async function rasterize(layers) {
    const texts = layers.filter((layer) => layer.type === 'text' && layer.content.trim() !== '');
    await Promise.all([...new Set(texts.map((layer) => layer.font))].map((font) => document.fonts.load(fontOf({ font }, 40), 'Aa').catch(() => {})));
    const canvas = document.createElement('canvas');
    canvas.width = RENDER_WIDTH;
    canvas.height = RENDER_HEIGHT;
    const ctx = canvas.getContext('2d');
    texts.forEach((layer) => drawLayer(ctx, { ...layer, content: layer.content.trim() }));
    return new Promise((resolve, reject) => canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('PNG'))), 'image/png'));
}
