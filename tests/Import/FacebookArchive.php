<?php

declare(strict_types=1);

namespace App\Tests\Import;

use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Archive Facebook de test, sur le modèle d'un export JSON (« Télécharger vos informations ») : chemins,
 * structure des publications (attachments[].data[].media), encodage cassé des textes, EXIF avec l'adresse IP d'envoi.
 */
final class FacebookArchive
{
    /** Repost automatique de la publication Instagram InstagramArchive::SUMMER, deux minutes plus tard. */
    public const int CROSSPOST = InstagramArchive::SUMMER + 120;
    /** 20 mai 2020 : carrousel de deux photos, publié seulement sur Facebook. */
    public const int BEACH = 1589976000;
    /** Le même jour que InstagramArchive::SUMMER, une autre publication (autre légende). */
    public const int SAME_DAY = InstagramArchive::SUMMER + 3600;
    /** 17 juillet 2020 : story. */
    public const int STORY = 1594987200;
    /** Statut texte seul, puis lien partagé : jamais importés. */
    public const int STATUS = 1580000000;
    public const int LINK = 1580003600;

    /**
     * @param \Closure(): UploadedFile $photo fabrique une photo JPEG
     */
    public static function build(\Closure $photo): string
    {
        $path = sys_get_temp_dir().'/'.uniqid('facebook-', true).'.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);

        $media = static function (string $uri, int $timestamp, array $exif = []) use ($zip, $photo): array {
            $zip->addFromString($uri, (string) file_get_contents($photo()->getPathname()));

            return ['uri' => $uri, 'creation_timestamp' => $timestamp, 'media_metadata' => ['photo_metadata' => ['exif_data' => [$exif + ['upload_ip' => '203.0.113.7']]]], 'title' => '', 'description' => ''];
        };
        $post = static fn (int $timestamp, string $text, array $media): array => [
            'timestamp' => $timestamp,
            'attachments' => [['data' => array_map(static fn (mixed $m): array => ['media' => $m], $media)]],
            'data' => '' !== $text ? [['post' => $text], ['update_timestamp' => $timestamp]] : [['update_timestamp' => $timestamp]],
            'title' => 'Camille a ajouté une photo.',
        ];
        $dir = 'your_facebook_activity/posts/media/Timelinephotos_1000';
        // Comme dans l'export : chaque octet UTF-8 devient un caractère.
        $broken = mb_convert_encoding('Été à Biarritz #surf 🌊', 'UTF-8', 'ISO-8859-1');

        $posts = [
            $post(self::CROSSPOST, $broken, [$media($dir.'/10150000000000001.jpg', self::CROSSPOST), $media($dir.'/10150000000000002.jpg', self::CROSSPOST)]),
            $post(self::BEACH, 'Plage du Port-Vieux', [
                $media($dir.'/10150000000000003.jpg', self::BEACH, ['camera_make' => 'Apple', 'camera_model' => 'iPhone 12', 'iso_speed' => 50]),
                $media($dir.'/10150000000000004.jpg', self::BEACH),
            ]),
            $post(self::SAME_DAY, 'Le soir, au phare', [$media($dir.'/10150000000000005.jpg', self::SAME_DAY)]),
            ['timestamp' => self::STATUS, 'data' => [['post' => 'Juste un statut']], 'title' => 'Camille a mis à jour son statut.'],
            ['timestamp' => self::LINK, 'attachments' => [['data' => [['external_context' => ['url' => 'https://example.org/']]]]], 'data' => [['post' => 'Un lien']]],
        ];
        $zip->addFromString('your_facebook_activity/posts/your_posts__check_ins__photos_and_videos_1.json', self::json($posts));
        $zip->addFromString('your_facebook_activity/stories/archived_stories.json', self::json(['archived_stories_v2' => [
            ['timestamp' => self::STORY, 'attachments' => [['data' => [['media' => ['description' => 'Coucher de soleil'] + $media('your_facebook_activity/stories/media/10150000000000006.jpg', self::STORY)]]]]],
        ]]));
        // Ce qui ne doit jamais être lu.
        $zip->addFromString('your_facebook_activity/messages/inbox/ami_1/message_1.json', self::json(['messages' => [['content' => 'privé']]]));
        $zip->addFromString('your_facebook_activity/posts/album/0.json', self::json(['name' => 'Album', 'photos' => [['uri' => $dir.'/10150000000000001.jpg', 'creation_timestamp' => self::BEACH]]]));
        $zip->close();

        return $path;
    }

    private static function json(mixed $data): string
    {
        // Comme Facebook : tout caractère non ASCII est échappé.
        return (string) json_encode($data, \JSON_UNESCAPED_SLASHES);
    }
}
