# Importer son archive Instagram

Avec le droit *Import d'archives*, accordé par un administrateur, vous rapatriez tout votre historique Instagram
(*Réglages › Instagram › Importer mon archive*) : publications, carrousels, vidéos, publications archivées et stories,
avec leurs dates d'origine. Un import en cours y est signalé, avec un bouton pour le reprendre.

## Demander l'archive à Instagram

Dans Instagram : *Espace Comptes › Vos informations et autorisations › Télécharger vos informations*. Choisissez le
format **JSON**, depuis le début, et au moins le *Contenu* (publications, stories). Instagram envoie un ou plusieurs
fichiers `.zip`.

## Envoyer l'archive

Envoyez les fichiers `.zip` (jusqu'à 20 Go en tout). L'envoi part par morceaux et **reprend** après une coupure. Les
messages privés ne sont jamais lus.

## Choisir ce qui est importé

Une fois l'archive analysée, choisissez la visibilité de l'import, puis, publication par publication, une autre
visibilité, *Archiver* ou *Ne pas importer*. Un groupe d'abonnés par défaut est facultatif.

## Après l'import

Les publications gardent leur date, les carrousels leur ordre ; les publications archivées sur Instagram rejoignent
vos archives et les stories vos archives de stories. Relancer un import ne crée aucun doublon.

Les publications publiques importées ne sont pas annoncées à vos abonnés du fédivers, pour ne pas les inonder. Dans les
légendes importées, `@nom` mène au profil Instagram de ce compte.

Une publication partagée sur Instagram et sur Facebook n'est importée qu'une fois : si vous importez aussi votre
[archive Facebook](import-facebook.md), ses reposts sont signalés comme déjà présents. Les publications d'un même jour
peuvent aussi devenir un seul carrousel ([regroupement](import-facebook.md#regrouper-les-publications-du-même-jour)).
