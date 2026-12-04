import { Controller } from '@hotwired/stimulus';
import { INSTALL_EVENT, canPrompt, detect, isInstalled, prompt, registerServiceWorker } from '../lib/install.js';

/*
 * Page « Installer l'app » : bouton d'installation directe quand le navigateur sait la lancer (invite gardée par
 * lib/install.js), sinon la procédure illustrée, choisie en deux temps : le téléphone (iPhone ou iPad, Android), puis
 * le navigateur (Safari, Chrome, Brave ; Safari seulement sur iPhone et iPad). L'appareil et le navigateur détectés
 * sont choisis d'office. Navigateur sans procédure (Firefox, Samsung Internet…) : un conseil, et le navigateur
 * conseillé ; ordinateur : un conseil, et rien de choisi tant que l'on n'a pas indiqué son téléphone.
 * Mode compact (écran de connexion) : tout le bloc disparaît dans l'application déjà installée.
 */
const NAMES = { safari: 'Safari', chrome: 'Chrome', brave: 'Brave', other: 'un autre navigateur' };
const PLATFORMS = { ios: 'iPhone ou iPad', android: 'Android' };
// Navigateur proposé quand celui choisi n'existe pas sur le téléphone (Safari sur Android) ou n'a pas de procédure.
const DEFAULT_BROWSER = { ios: 'safari', android: 'chrome' };

export default class extends Controller {
    static values = { compact: Boolean };
    static targets = ['installed', 'direct', 'done', 'dismissed', 'advice', 'platform', 'browser', 'browserStep', 'guideTitle', 'guide', 'detected'];

    connect() {
        registerServiceWorker();
        const detected = detect();
        let platform = detected.platform in PLATFORMS ? detected.platform : null;
        let browser = detected.browser;
        let advice = null;
        if (!platform) {
            advice = 'other';
            browser = null;
        } else if (!this.offers(platform, browser)) {
            advice = `${platform}-other`;
            browser = DEFAULT_BROWSER[platform];
        }
        this.adviceTargets.forEach((note) => { note.hidden = note.dataset.for !== advice; });
        if (platform) {
            this.detectedTarget.textContent = `Détecté : ${PLATFORMS[platform]}, ${NAMES[detected.browser]}.`;
            this.detectedTarget.hidden = false;
        }
        this.show(platform, browser);

        this.onChange = () => this.render();
        window.addEventListener(INSTALL_EVENT, this.onChange);
        this.render();
    }

    disconnect() {
        window.removeEventListener(INSTALL_EVENT, this.onChange);
    }

    render() {
        const installed = isInstalled();
        if (this.compactValue) this.element.hidden = installed;
        this.installedTarget.hidden = !installed || !this.doneTarget.hidden;
        this.directTarget.hidden = installed || !canPrompt();
    }

    async install() {
        this.dismissedTarget.hidden = true;
        const outcome = await prompt();
        if (outcome === 'accepted') this.doneTarget.hidden = false;
        else this.dismissedTarget.hidden = false;
        this.render();
    }

    choosePlatform({ params: { platform } }) {
        // Le navigateur déjà choisi est gardé s'il existe sur ce téléphone.
        this.show(platform, this.offers(platform, this.browser) ? this.browser : DEFAULT_BROWSER[platform]);
    }

    chooseBrowser({ params: { browser } }) {
        if (this.platform) this.show(this.platform, browser);
    }

    // Une procédure existe pour ce téléphone et ce navigateur.
    offers(platform, browser) {
        return this.guideTargets.some((guide) => guide.dataset.key === `${platform}-${browser}`);
    }

    show(platform, browser) {
        this.platform = platform;
        this.browser = browser;
        const press = (button, on) => {
            button.classList.toggle('on', on);
            button.setAttribute('aria-pressed', String(on));
        };
        this.platformTargets.forEach((button) => press(button, button.dataset.installPlatformParam === platform));
        this.browserTargets.forEach((button) => {
            button.hidden = platform !== null && !button.dataset.platforms.split(' ').includes(platform);
            press(button, button.dataset.installBrowserParam === browser);
        });
        // Étape 2 et procédure : une fois le téléphone choisi.
        this.browserStepTarget.hidden = platform === null;
        this.guideTitleTarget.hidden = platform === null;
        const key = `${platform}-${browser}`;
        this.guideTargets.forEach((guide) => { guide.hidden = guide.dataset.key !== key; });
    }
}
