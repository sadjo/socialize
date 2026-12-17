<?php

declare(strict_types=1);

namespace App\Media\Application\Story;

/**
 * Bibliothèques libres de stickers (images, GIF animés), consultées par le serveur : le navigateur ne contacte
 * jamais ces services ; l'image choisie est copiée sur l'instance à la publication.
 */
interface StickerLibrary
{
    /**
     * Recherche dans une bibliothèque : « openmoji », « openverse » (illustrations) ou « gif » (GIF animés
     * d'Openverse) ; les résultats d'Openverse ont pour source « openverse ».
     *
     * @return list<array{source: string, ref: string, title: string, animated: bool}>
     *
     * @throws StickerUnavailable
     */
    public function search(string $source, string $query): array;

    /**
     * Petit aperçu (PNG) pour le sélecteur.
     *
     * @throws StickerUnavailable
     */
    public function preview(string $source, string $ref): StickerFile;

    /**
     * Fichier prêt à servir et à copier (PNG, ou GIF s'il est animé), avec son crédit.
     *
     * @throws StickerUnavailable
     */
    public function file(string $source, string $ref): StickerFile;
}
