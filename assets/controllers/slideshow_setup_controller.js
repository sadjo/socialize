/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { t } from '../lib/i18n.js';

/*
 * Écran de réglage du diaporama : la grille ne montre que les publications de la période et du type choisis,
 * « Tout cocher » et « Tout décocher » agissent sur celles-là, et le résumé donne le nombre de médias retenus
 * avec la durée estimée. À l'envoi, les publications cochées partent dans le champ caché.
 *
 * La grille ne contient que les publications de la période chargée (les plus récentes, au plus 500) : quand la période
 * change, elle est rechargée (turbo-frame « slideshow-posts »), et les publications décochées le restent.
 */
export default class extends Controller {
    static targets = ['post', 'box', 'from', 'to', 'media', 'visibility', 'duration', 'allMedia', 'selection', 'summary', 'submit', 'grid', 'cover'];
    static values = { postsUrl: String };

    connect() {
        this.unchecked = new Set(this.boxTargets.filter((box) => !box.checked).map((box) => box.value));
        this.markCover({ show: true });
        this.filter();
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    /*
     * Couverture : le média affiché de la publication (média courant du carrousel). Toucher de nouveau le bouton sur la
     * couverture revient au choix automatique (première publication retenue). La publication est cochée au passage.
     */
    chooseCover(event) {
        if (!this.hasCoverTarget) return;
        const post = event.currentTarget.closest('[data-slideshow-setup-target="post"]');
        const slides = [...post.querySelectorAll('.slide[data-media]')];
        const shown = slides[Number(post.dataset.carouselIndexValue || 0)] || slides[0];
        if (!shown) return;
        this.coverTarget.value = this.coverTarget.value === shown.dataset.media ? '' : shown.dataset.media;
        const box = post.querySelector('input[type=checkbox]');
        if (this.coverTarget.value && !box.checked) {
            box.checked = true;
            this.unchecked.delete(box.value);
            this.estimate();
        }
        this.markCover({ show: false });
    }

    /* Vignette de la couverture mise en évidence ; à l'ouverture, son carrousel montre le média choisi. */
    markCover({ show }) {
        const cover = this.hasCoverTarget ? this.coverTarget.value : '';
        this.postTargets.forEach((post) => {
            const slides = [...post.querySelectorAll('.slide[data-media]')];
            const index = cover ? slides.findIndex((slide) => slide.dataset.media === cover) : -1;
            post.classList.toggle('is-cover', index >= 0);
            post.querySelector('.slideshow-cover-btn')?.setAttribute('aria-pressed', String(index >= 0));
            if (show && index > 0 && post.dataset.controller?.includes('carousel')) post.dataset.carouselIndexValue = String(index);
        });
    }

    /* Retour sur la page (bouton Précédent, page gardée en mémoire) : un nouvel envoi redevient possible. */
    ready() {
        this.sending = false;
    }

    /* Case d'une publication : retenue pour les rechargements de la grille. */
    toggle({ target }) {
        if (target.checked) this.unchecked.delete(target.value); else this.unchecked.add(target.value);
        this.estimate();
    }

    /* Période différente de celle de la grille : grille rechargée, après une courte pause (saisie de la date). */
    reload(from, to) {
        if (!this.hasGridTarget || !this.postsUrlValue) return;
        if ((this.gridTarget.dataset.from || '') === from && (this.gridTarget.dataset.to || '') === to) return;
        clearTimeout(this.timer);
        this.timer = setTimeout(() => {
            const frame = this.gridTarget.closest('turbo-frame');
            if (!frame) return;
            const url = new URL(this.postsUrlValue, window.location.href);
            if (from) url.searchParams.set('du', from);
            if (to) url.searchParams.set('au', to);
            frame.src = url.toString();
        }, 400);
    }

    /* Grille rechargée : les publications décochées le restent, puis filtres et résumé. */
    loaded() {
        this.boxTargets.forEach((box) => { box.checked = !this.unchecked.has(box.value); });
        this.markCover({ show: true });
        this.filter();
    }

    get mediaChoice() {
        return this.mediaTargets.find((input) => input.checked)?.value || 'all';
    }

    /* Montre les publications de la période et des visibilités choisies, qui ont au moins un média du type choisi. */
    filter() {
        const from = this.hasFromTarget ? this.fromTarget.value : '';
        const to = this.hasToTarget ? this.toTarget.value : '';
        const media = this.mediaChoice;
        const visibilities = new Set(this.visibilityTargets.filter((input) => input.checked).map((input) => input.value));
        this.reload(from, to);
        this.postTargets.forEach((post) => {
            const { date } = post.dataset;
            const photos = Number(post.dataset.photos);
            const videos = Number(post.dataset.videos);
            const inPeriod = (!from || date >= from) && (!to || date <= to);
            const hasType = media === 'photos' ? photos > 0 : media === 'videos' ? videos > 0 : photos + videos > 0;
            const visible = this.visibilityTargets.length === 0 || this.hasAudience(post, visibilities);
            post.hidden = !(inPeriod && hasType && visible);
        });
        this.estimate();
    }

    /*
     * Visibilité cochée ; réservée à des groupes : l'un de ses groupes coché (« Groupe : Amis »…). Sans plus aucun
     * groupe, la publication n'est visible que par soi et suit « Privé » (comme le fait le serveur).
     */
    hasAudience(post, visibilities) {
        if (post.dataset.visibility !== 'groups') return visibilities.has(post.dataset.visibility);
        const groups = (post.dataset.groups || '').split(' ').filter(Boolean);
        if (groups.length === 0) return visibilities.has('private');
        return visibilities.has('groups') || groups.some((group) => visibilities.has(`group:${group}`));
    }

    checkAll() { this.setAll(true); }

    uncheckAll() { this.setAll(false); }

    setAll(checked) {
        this.postTargets.forEach((post) => {
            if (post.hidden) return;
            const box = post.querySelector('input[type=checkbox]');
            box.checked = checked;
            if (checked) this.unchecked.delete(box.value); else this.unchecked.add(box.value);
        });
        this.estimate();
    }

    chosen() {
        return this.postTargets.filter((post) => !post.hidden && post.querySelector('input[type=checkbox]').checked);
    }

    /* Nombre de photos et de vidéos retenues, et durée approximative (fondus compris dans la durée d'affichage). */
    estimate() {
        const media = this.mediaChoice;
        const all = !this.hasAllMediaTarget || this.allMediaTarget.checked;
        const perPhoto = Number(this.hasDurationTarget ? this.durationTarget.value : 6) || 6;
        let photos = 0;
        let videos = 0;
        let seconds = 0;
        this.chosen().forEach((post) => {
            let p = Number(post.dataset.photos);
            let v = Number(post.dataset.videos);
            let videoSeconds = Number(post.dataset.duration);
            if (!all) {
                // Premier média seulement, parmi ceux du type choisi (comme le fait le serveur).
                if (media === 'photos') {
                    p = Math.min(p, 1);
                } else if (media === 'videos') {
                    videoSeconds = v > 0 ? videoSeconds / v : 0;
                    v = Math.min(v, 1);
                } else {
                    const firstVideo = post.dataset.firstVideo === '1';
                    p = firstVideo ? 0 : 1;
                    v = firstVideo ? 1 : 0;
                    videoSeconds = Number(post.dataset.firstDuration);
                }
            }
            if (media !== 'videos') { photos += p; seconds += p * perPhoto; }
            if (media !== 'photos') { videos += v; seconds += videoSeconds; }
        });
        const count = photos + videos;
        if (this.hasSummaryTarget) {
            const parts = [];
            if (photos) parts.push(photos > 1 ? t('%n% photos', { '%n%': photos }) : t('%n% photo', { '%n%': photos }));
            if (videos) parts.push(videos > 1 ? t('%n% vidéos', { '%n%': videos }) : t('%n% vidéo', { '%n%': videos }));
            const minutes = Math.max(1, Math.round(seconds / 60));
            this.summaryTarget.textContent = count === 0
                ? t('Aucun média retenu : cochez au moins une publication.')
                : t('%media% · environ %minutes% min', { '%media%': parts.length > 1 ? t('%photos% et %videos%', { '%photos%': parts[0], '%videos%': parts[1] }) : parts[0], '%minutes%': minutes });
        }
        this.submitTargets.forEach((button) => { button.disabled = count === 0; });
    }

    /*
     * Toutes les publications cochées partent, même celles cachées par les filtres : le serveur applique lui-même la
     * période, les visibilités et le type, et retient la sélection pour la rendre au retour du lecteur.
     */
    submit(event) {
        // Un seul envoi à la fois : un double toucher sur « Enregistrer » créait deux diaporamas identiques.
        if (this.sending) {
            event.preventDefault();
            return;
        }
        this.sending = true;
        this.selectionTarget.value = this.boxTargets.filter((box) => box.checked).map((box) => box.value).join(',');
    }
}
