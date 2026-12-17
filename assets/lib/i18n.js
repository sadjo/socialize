/*
 * Traduction côté navigateur : t('Texte en français', { '%n%': 3 }).
 * Les clés sont les textes français (comme dans les gabarits Twig) ; les traductions viennent des catalogues
 * translations/messages.<langue>.yaml, exportés par ux-translator (assets/translator.js), et la langue est celle de
 * la page (<html lang>). Un texte absent du catalogue (le français, langue source) est rendu tel quel, avec ses
 * valeurs remplacées (ux-translator les laisserait telles quelles).
 */
import { trans } from '../translator.js';

const replace = (text, parameters) => Object.entries(parameters).reduce((out, [key, value]) => out.split(key).join(String(value)), text);

export function t(message, parameters = {}) {
    const translated = trans(message, parameters);
    return translated === message ? replace(message, parameters) : translated;
}

/* Langue de la page (« fr », « en ») : formats de nombres et de dates. */
export const locale = () => document.documentElement.lang || 'fr';
