/*
 * Outils communs au zoom par pincement (fil et visionneuse des publications).
 *
 * La page interdit le zoom du navigateur (viewport user-scalable=no) ; Safari sur iPhone l'ignore et zoome toute la
 * page : les gestes à deux doigts sur un média sont donc interceptés (touchmove et gesturestart annulés).
 */

// Agrandissement maximal d'un média.
export const MAX_SCALE = 5;

// Après un pincement ou un déplacement, le clic que le navigateur envoie parfois n'ouvre rien (délai en ms).
export const CLICK_GUARD = 400;

export const distance = (a, b) => Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY);

export const midpoint = (a, b) => ({ x: (a.clientX + b.clientX) / 2, y: (a.clientY + b.clientY) / 2 });

export const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
