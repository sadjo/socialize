// Point d'entrée JavaScript de Socialize, chargé par AssetMapper via importmap().
import './stimulus_bootstrap.js';
import './styles/app.css';
// Invite d'installation du navigateur, gardée pour la page « Installer l'app » (voir lib/install.js).
import './lib/install.js';

// Thème de la page (data-page-theme de <body>) : Turbo garde <html> d'une page à l'autre et n'y reporte que la langue ;
// le profil public d'un compte peut avoir un autre thème que le reste du site (choix de son titulaire).
document.addEventListener('turbo:render', () => {
    const theme = document.body.dataset.pageTheme;
    if (theme) document.documentElement.dataset.theme = theme;
});

// Zoom fixe sur iPhone : Safari ignore « user-scalable=no » pour le pincement, on l'empêche donc ici.
for (const type of ['gesturestart', 'gesturechange', 'gestureend']) {
    document.addEventListener(type, (event) => event.preventDefault(), { passive: false });
}

/*
 * iPhone et iPad : une vidéo affichée par une navigation Turbo ne se lance pas toute seule (Safari ne l'autorise
 * qu'après un rechargement complet). Les visites (liens, redirection après un formulaire) y chargent donc la page
 * entièrement ; J'aime, commentaires, cadres et flux Turbo restent inchangés.
 */
const ios = /iP(hone|ad|od)/.test(navigator.userAgent) || ('MacIntel' === navigator.platform && navigator.maxTouchPoints > 1);
if (ios) {
    // Formulaire marqué data-turbo-action="replace" (publication, story) : la page qui suit l'envoi remplace le
    // formulaire dans l'historique, comme le ferait Turbo, pour que « Retour » ne ramène pas au formulaire envoyé.
    let replaceNext = false;
    document.addEventListener('turbo:submit-start', (event) => {
        const { formSubmission } = event.detail;
        const action = formSubmission.submitter?.dataset.turboAction ?? formSubmission.formElement.dataset.turboAction;
        replaceNext = 'replace' === action;
    });
    // Fin de l'envoi, avant la visite qui suit une réussite : seul un échec (formulaire réaffiché) oublie le choix.
    document.addEventListener('turbo:submit-end', (event) => {
        if (!event.detail.success) {
            replaceNext = false;
        }
    });
    document.addEventListener('turbo:before-visit', (event) => {
        event.preventDefault();
        if (replaceNext) {
            replaceNext = false;
            window.location.replace(event.detail.url);
        } else {
            window.location.assign(event.detail.url);
        }
    });
}
