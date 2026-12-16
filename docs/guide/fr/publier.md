# Publier

Le bouton **Créer** propose *Publication*, *Texte* ou *Story* (voir [Stories](stories.md)). Il faut le droit *Publication*,
accordé par un administrateur.

## Créer une publication

- Jusqu'à **20 photos et vidéos**, depuis l'appareil ou une photothèque connectée ([Immich ou Synology
  Photos](phototheques.md)). Les sélections s'ajoutent ; l'ordre se change par glisser-déposer ou avec ◀ ▶ ; la loupe
  ouvre un aperçu en grand ; un média se retire depuis l'aperçu.
- **Texte alternatif** pour chaque média : décrivez l'image pour les personnes qui utilisent un lecteur d'écran.
- **Légende**, avec `#hashtags`, mentions et liens (voir [Mentions, hashtags et liens](mentions-et-liens.md)).
- **Lieu** facultatif.
- **Avertissement de contenu** facultatif : les médias restent floutés jusqu'à ce qu'on choisisse de les voir.

Les originaux et leurs métadonnées sont conservés ; les copies publiques ne contiennent pas votre position GPS.

## Publier un texte

En haut de *Nouvelle publication*, deux onglets : **Photos et vidéos** et **Texte**. L'onglet Texte publie un texte
seul, sans photo ni vidéo, jusqu'à 2 200 caractères, avec `#hashtags`, mentions et liens. Il met le texte en avant et
masque ce qui ne sert qu'aux médias : musique et publication sur Instagram. Le texte déjà écrit est gardé quand on
change d'onglet.

Quand le texte contient un lien, la publication montre un **aperçu** du premier : site, titre, description et image de
la page. L'image est copiée sur votre instance : les visiteurs ne chargent rien depuis le site du lien.

Une publication texte part dans le fédivers comme un message ordinaire, lisible depuis Mastodon et les autres
réseaux.

## Ajouter une musique

*Ajouter une musique* cherche des morceaux sous licence Creative Commons dans Openverse : pré-écoute, choix du début
de la boucle de 30 secondes. Le morceau se joue quand la publication est à l'écran ; ses crédits (titre, artiste,
licence) s'affichent sous l'auteur. Vos favoris sont proposés en premier.

## Visibilité

| Visibilité | Qui la voit | Envoyée dans le fédivers |
| --- | --- | --- |
| *Public* | Tout le monde, dans les fils publics | Oui |
| *Non répertorié* | Toute personne qui a le lien, absente des fils | Non |
| *Abonnés* | Vos abonnés acceptés | Oui |
| *Groupes* | Les abonnés membres des groupes choisis (voir [Groupes d'abonnés](groupes.md)) | Non |
| *Privé* | Vous seul | Non |

## Après l'envoi

Les photos sont converties en WebP et les vidéos en MP4 en tâche de fond. Une publication avec vidéo reste *en
préparation* pendant la conversion, avec sa progression sur votre profil ; elle paraît ensuite d'elle-même.

## Modifier, archiver ou supprimer

Depuis le menu **⋯** d'une publication :

- **Modifier** : légende, lieu, visibilité, avertissement, médias et diaporamas où elle figure (voir
  [Depuis une publication](diaporama.md#depuis-une-publication)) ;
- **Archiver** : la publication quitte le profil et les fils mais reste visible pour vous dans *Archives* ; elle
  revient en la désarchivant ;
- **Supprimer** : définitivement, ici et dans le fédivers.

## Partager par lien

Pour montrer une publication à quelqu'un qui n'a pas de compte, ouvrez son menu **⋯** puis **Partager par lien…**.
Choisissez la durée du lien (*1 jour*, *7 jours*, *30 jours* ou *90 jours*), puis touchez **Créer le lien** ; touchez
**Copier** et envoyez le lien comme vous voulez (message, e-mail…). Dans WhatsApp, iMessage, Telegram, Messenger et
la plupart des messageries, le lien s'affiche avec un **aperçu** : la première photo (ou l'image de la première vidéo),
« Publication de » suivi de votre nom, et le début de la légende. Cet aperçu reste dans la conversation, même après
l'expiration du lien ; la fabrication de l'aperçu ne compte pas comme une visite.

- **Ce que voit la personne** : sans se connecter, la publication en lecture seule (photos et vidéos, légende, date,
  votre nom), même si elle est réservée à vos abonnés, à un groupe ou privée. Elle peut **télécharger** chaque photo
  ou vidéo dans son fichier d'origine. Ni j'aime ni commentaires.
- **Voir dans Socialize** : ce bouton ouvre la publication dans l'application. Une personne sans compte, ou pas
  encore connectée, passe d'abord par l'écran de connexion (où elle peut aussi créer un compte, si les inscriptions
  sont ouvertes) ; dans l'application, la visibilité habituelle de la publication s'applique. Un compte connecté qui ne
  peut pas la voir n'a pas ce bouton.
- **Liens actifs** : la même page liste les liens encore valables, avec leur date d'expiration et leur nombre de
  visites (les vôtres ne comptent pas). **Révoquer** ferme un lien aussitôt.
- **Fin du lien** : après sa date d'expiration, ou si vous archivez ou supprimez la publication, le lien ne s'ouvre
  plus. Les liens expirés sont effacés chaque jour.

Les photos et vidéos affichées ont leur propre adresse, longue et impossible à deviner : une personne qui l'aurait
copiée pendant la validité du lien pourrait encore les ouvrir ensuite. Le téléchargement des originaux, lui, s'arrête
avec le lien.
