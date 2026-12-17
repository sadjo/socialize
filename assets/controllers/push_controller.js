/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { t } from '../lib/i18n.js';

/*
 * Notifications sur cet appareil (Web Push) : demande l'accord de la personne, abonne l'appareil (service worker
 * /sw.js) et l'enregistre sur le serveur ; ou le désabonne. Sur iPhone et iPad, les notifications ne sont possibles
 * que dans l'application ajoutée à l'écran d'accueil. Brave, sur ordinateur, n'abonne l'appareil qu'une fois activés
 * les services Google de messagerie push (désactivés par défaut) : son échec reçoit une explication.
 */
export default class extends Controller {
    static targets = ['status', 'enable', 'disable'];
    static values = { key: String, subscribeUrl: String, unsubscribeUrl: String, token: String };

    async connect() {
        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
            const ios = /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
            this.show(ios && !this.standalone()
                ? t('Sur iPhone et iPad : touchez Partager › « Sur l’écran d’accueil », ouvrez Socialize depuis son icône, puis revenez sur cette page.')
                : t('Ce navigateur ne permet pas les notifications.'), null);
            return;
        }
        try {
            this.registration = await navigator.serviceWorker.register('/sw.js', { scope: '/' });
            let subscription = await this.registration.pushManager.getSubscription();
            // Abonnement fait avec d'anciennes clés de l'instance (remplacées côté serveur, qui a oublié l'appareil) :
            // il ne recevrait plus rien ; retiré, la personne réactive les notifications.
            if (subscription && !this.sameKey(subscription.options?.applicationServerKey)) {
                await subscription.unsubscribe();
                subscription = null;
            }
            this.render(subscription);
        } catch {
            this.show(t('Les notifications ne sont pas disponibles pour le moment.'), null);
        }
    }

    async enable() {
        this.busy(true);
        try {
            const permission = await Notification.requestPermission();
            if (permission !== 'granted') {
                this.render(null);
                return;
            }
            const registration = this.registration ?? await navigator.serviceWorker.ready;
            const subscription = await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: this.decodeKey(this.keyValue) });
            await this.send(this.subscribeUrlValue, subscription.toJSON());
            this.render(subscription);
        } catch {
            this.show(await this.brave()
                ? t('L’activation a échoué : dans Brave, ouvrez brave://settings/privacy, activez « Utiliser les services Google pour la messagerie push », redémarrez Brave puis réessayez.')
                : t('L’activation a échoué. Réessayez.'), false);
        } finally {
            this.busy(false);
        }
    }

    async disable() {
        this.busy(true);
        try {
            const subscription = await this.registration?.pushManager.getSubscription();
            if (subscription) {
                await this.send(this.unsubscribeUrlValue, { endpoint: subscription.endpoint });
                await subscription.unsubscribe();
            }
            this.render(null);
        } finally {
            this.busy(false);
        }
    }

    /* La clé de l'abonnement est celle de l'instance (clé inconnue du navigateur : supposée la même). */
    sameKey(buffer) {
        if (!buffer) return true;
        const current = this.decodeKey(this.keyValue);
        const given = new Uint8Array(buffer);
        return given.length === current.length && given.every((byte, i) => byte === current[i]);
    }

    render(subscription) {
        if (subscription) {
            this.show(t('Activées sur cet appareil.'), true);
        } else if (Notification.permission === 'denied') {
            this.show(t('Notifications refusées sur cet appareil : autorisez-les pour Socialize dans les réglages du téléphone ou du navigateur.'), null);
        } else {
            this.show(t('Désactivées sur cet appareil.'), false);
        }
    }

    // enabled : true (désactiver possible), false (activer possible), null (aucun bouton).
    show(message, enabled) {
        this.statusTarget.textContent = message;
        this.enableTarget.hidden = enabled !== false;
        this.disableTarget.hidden = enabled !== true;
    }

    busy(on) {
        this.enableTarget.disabled = on;
        this.disableTarget.disabled = on;
    }

    async brave() {
        try {
            return await navigator.brave?.isBrave?.() === true;
        } catch {
            return false;
        }
    }

    standalone() {
        return window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
    }

    async send(url, body) {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.tokenValue },
            body: JSON.stringify(body),
        });
        if (!response.ok) throw new Error('Envoi refusé');
    }

    decodeKey(base64url) {
        const padded = (base64url + '='.repeat((4 - base64url.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/');
        return Uint8Array.from(atob(padded), (c) => c.charCodeAt(0));
    }
}
