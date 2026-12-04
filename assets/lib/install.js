/*
 * Installation de Socialize en web app (écran d'accueil).
 *
 * Chrome, Edge et Brave (Android, ordinateur) annoncent qu'ils peuvent installer l'application par l'événement
 * « beforeinstallprompt », envoyé une fois, souvent dès la première page : il est donc capté ici, au chargement de
 * l'application (assets/app.js), et gardé jusqu'à l'ouverture de la page « Installer l'app ». Safari, et tout
 * navigateur sur iPhone ou iPad, ne l'envoient jamais : l'installation passe alors par la procédure illustrée.
 */
export const INSTALL_EVENT = 'socialize:install-change';

let deferred = null;
let installed = false;

const changed = () => window.dispatchEvent(new CustomEvent(INSTALL_EVENT));

window.addEventListener('beforeinstallprompt', (event) => {
    // Pas de bandeau automatique du navigateur : l'installation se propose sur la page « Installer l'app ».
    event.preventDefault();
    deferred = event;
    changed();
});

window.addEventListener('appinstalled', () => {
    deferred = null;
    installed = true;
    changed();
});

// Application ouverte depuis l'écran d'accueil (déjà installée).
export function isStandalone() {
    return window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
}

// Classe « standalone » sur la page : l'entrée « Installer l'app » et la carte de la connexion sont masquées (app.css).
if (isStandalone()) document.documentElement.classList.add('standalone');

export function isInstalled() {
    return installed || isStandalone();
}

// Le navigateur peut lancer l'installation lui-même.
export function canPrompt() {
    return deferred !== null;
}

/**
 * Ouvre la fenêtre d'installation du navigateur (à appeler depuis un geste de l'utilisateur).
 *
 * @returns {Promise<'accepted'|'dismissed'|'unavailable'>}
 */
export async function prompt() {
    const event = deferred;
    if (!event) return 'unavailable';
    // Une invite ne sert qu'une fois ; le navigateur en renvoie une autre s'il peut encore installer.
    deferred = null;
    changed();
    await event.prompt();
    const { outcome } = await event.userChoice;
    return outcome === 'accepted' ? 'accepted' : 'dismissed';
}

/*
 * Service worker (public/sw.js : notifications, sans cache) : Chrome et Brave en demandent un pour proposer
 * l'installation. Déjà enregistré si les notifications sont activées ; sinon, enregistré par la page « Installer l'app ».
 */
export function registerServiceWorker() {
    if (!('serviceWorker' in navigator)) return;
    navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {});
}

/**
 * Appareil et navigateur, pour choisir la procédure : plateforme « ios », « android » ou « other » ; navigateur
 * « safari », « chrome », « brave » ou « other ».
 * Sur iPhone, Brave ne se distingue pas de Safari (même signature, pas de navigator.brave) : Safari est proposé et la
 * page permet de choisir une autre procédure.
 */
export function detect(nav = window.navigator) {
    const ua = nav.userAgent || '';
    const ios = /iP(hone|ad|od)/.test(ua) || (nav.platform === 'MacIntel' && nav.maxTouchPoints > 1);
    const android = /Android/i.test(ua);
    const platform = ios ? 'ios' : (android ? 'android' : 'other');

    let browser = 'other';
    if (nav.brave) browser = 'brave';
    else if (/CriOS/.test(ua)) browser = 'chrome';
    else if (/FxiOS|EdgiOS|OPiOS|Firefox|SamsungBrowser|EdgA?\/|OPR\/|YaBrowser|UCBrowser/.test(ua)) browser = 'other';
    else if (ios && /Safari/.test(ua)) browser = 'safari';
    else if (/Chrome\//.test(ua)) browser = 'chrome';

    return { platform, browser };
}
