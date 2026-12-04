import { Controller } from '@hotwired/stimulus';
import { INSTALL_EVENT, canPrompt, detect, isInstalled, prompt, registerServiceWorker } from '../lib/install.js';

/*
 * Page « Installer l'app » : bouton d'installation directe quand le navigateur sait la lancer (invite gardée par
 * lib/install.js), sinon la procédure de l'appareil et du navigateur détectés, ouverte d'office ; les autres restent
 * au choix (boutons). Navigateur sans procédure (Firefox, Samsung Internet, ordinateur…) : un conseil, et la
 * procédure la plus proche.
 */
const NAMES = { safari: 'Safari', chrome: 'Chrome', brave: 'Brave', other: 'un autre navigateur' };
const PLATFORMS = { ios: 'iPhone ou iPad', android: 'Android', other: 'ordinateur' };

export default class extends Controller {
    static targets = ['installed', 'direct', 'done', 'dismissed', 'advice', 'choice', 'guide', 'detected'];

    connect() {
        registerServiceWorker();
        const { platform, browser } = detect();
        this.platform = platform;

        let key = `${platform}-${browser}`;
        let advice = null;
        if (!this.guideTargets.some((guide) => guide.dataset.key === key)) {
            // Pas de procédure pour ce navigateur : celle du navigateur conseillé.
            advice = platform === 'other' ? 'other' : `${platform}-other`;
            key = platform === 'ios' ? 'ios-safari' : 'android-chrome';
        }
        this.adviceTargets.forEach((note) => { note.hidden = note.dataset.for !== advice; });
        if (platform !== 'other') {
            this.detectedTarget.textContent = `Détecté : ${PLATFORMS[platform]}, ${NAMES[browser]}.`;
            this.detectedTarget.hidden = false;
        }
        this.select(key);

        this.onChange = () => this.render();
        window.addEventListener(INSTALL_EVENT, this.onChange);
        this.render();
    }

    disconnect() {
        window.removeEventListener(INSTALL_EVENT, this.onChange);
    }

    render() {
        const installed = isInstalled();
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

    choose({ params: { key } }) {
        this.select(key);
    }

    select(key) {
        this.guideTargets.forEach((guide) => { guide.hidden = guide.dataset.key !== key; });
        this.choiceTargets.forEach((button) => {
            const on = button.dataset.installKeyParam === key;
            button.classList.toggle('on', on);
            button.setAttribute('aria-pressed', String(on));
        });
    }
}
