import { Controller } from '@hotwired/stimulus';

/*
 * Appui long sur un lien (avatar du profil dans la barre du bas) : ouvre une fenêtre popover (data-long-press-popover-value,
 * id de la fenêtre) au lieu de suivre le lien ; un toucher bref suit le lien comme d'habitude.
 *
 * Au bout du délai, une vibration signale l'appui long ; la fenêtre s'ouvre au relâchement, après coup : ouverte
 * pendant l'appui, elle se refermerait aussitôt (le relâchement, hors de la fenêtre, la « ferme d'un clic dehors »).
 * Le menu contextuel du navigateur (aperçu du lien, « Ouvrir dans un onglet ») est retenu sur l'élément.
 */
const DELAY = 500;
const TOLERANCE = 10;

export default class extends Controller {
    static values = { popover: String };

    connect() {
        this.timer = null;
        this.held = false;
        this.suppressClick = false;
    }

    disconnect() {
        this.clear();
    }

    start(event) {
        if (event.pointerType === 'mouse' && event.button !== 0) {
            return;
        }
        this.clear();
        this.held = false;
        this.suppressClick = false;
        this.x = event.clientX;
        this.y = event.clientY;
        this.timer = window.setTimeout(() => this.hold(), DELAY);
    }

    move(event) {
        if (this.timer && Math.hypot(event.clientX - this.x, event.clientY - this.y) > TOLERANCE) {
            this.clear();
        }
    }

    /* Relâchement, annulation ou sortie : ouvre la fenêtre si l'appui était long, sinon abandonne. */
    end() {
        this.clear();
        if (!this.held) {
            return;
        }
        this.held = false;
        this.suppressClick = true;
        window.setTimeout(() => this.open(), 0);
    }

    hold() {
        this.timer = null;
        this.held = true;
        navigator.vibrate?.(15);
    }

    open() {
        const popover = document.getElementById(this.popoverValue);
        if (popover && typeof popover.showPopover === 'function' && !popover.matches(':popover-open')) {
            popover.showPopover();
        }
    }

    /* Après un appui long, le clic qui suit le relâchement ne suit pas le lien. */
    click(event) {
        if (this.suppressClick) {
            event.preventDefault();
            this.suppressClick = false;
        }
    }

    contextmenu(event) {
        event.preventDefault();
    }

    clear() {
        if (this.timer) {
            window.clearTimeout(this.timer);
            this.timer = null;
        }
    }
}
