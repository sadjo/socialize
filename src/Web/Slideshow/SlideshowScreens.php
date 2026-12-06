<?php

declare(strict_types=1);

namespace App\Web\Slideshow;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Diaporama affiché sur un téléviseur et piloté depuis le téléphone (prototype).
 *
 * Le navigateur du téléviseur ouvre une page d'attente qui affiche un code à 6 chiffres (écran). Sur le téléphone, la
 * personne prépare son diaporama (télécommande), puis saisit ce code : l'écran reçoit le diaporama et le joue en
 * plein écran. Les commandes du téléphone (suivante, pause…) passent par le serveur, que l'écran interroge ; l'écran
 * y dépose son état (diapositive affichée, pause), que le téléphone lit.
 *
 * L'écran n'a pas de compte : son jeton aléatoire (128 bits) lui sert d'accès, une fois relié par le code.
 * Tout est gardé dans un cache, quelques heures (aucune table).
 */
final readonly class SlideshowScreens
{
    /** Durée d'un code affiché par un écran en attente, en secondes. */
    public const int CODE_LIFETIME = 900;
    /** Durée d'une télécommande (et de l'écran relié), en secondes. */
    public const int LIFETIME = 21600;
    /** Commandes gardées pour un écran qui interroge le serveur en retard. */
    private const int KEPT_COMMANDS = 20;
    public const array ACTIONS = ['start', 'toggle', 'next', 'prev', 'stop', 'mute'];

    public function __construct(
        private CacheItemPoolInterface $slideshowTvCache,
        private LockFactory $locks,
    ) {
    }

    /**
     * Nouvel écran en attente : jeton (accès de l'écran) et code à saisir sur le téléphone.
     *
     * @return array{token: string, code: string}
     */
    public function openScreen(): array
    {
        $token = bin2hex(random_bytes(16));
        do {
            $code = \sprintf('%06d', random_int(0, 999_999));
        } while ($this->slideshowTvCache->hasItem('code.'.$code));
        $this->put('code.'.$code, $token, self::CODE_LIFETIME);
        $this->put('screen.'.$token, ['code' => $code, 'remote' => null], self::CODE_LIFETIME);

        return ['token' => $token, 'code' => $code];
    }

    /**
     * Télécommande d'un diaporama préparé sur le téléphone (données du lecteur), en attente d'un écran.
     *
     * @param array<string, mixed> $data
     */
    public function openRemote(string $owner, array $data): string
    {
        $id = bin2hex(random_bytes(16));
        $this->put('remote.'.$id, ['owner' => $owner, 'data' => $data, 'screen' => null], self::LIFETIME);

        return $id;
    }

    /**
     * Relie l'écran qui affiche ce code à la télécommande : faux si le code est inconnu ou expiré.
     */
    public function pair(string $remote, string $code): bool
    {
        $session = $this->remote($remote);
        $token = $this->get('code.'.$code);
        if (null === $session || !\is_string($token) || null === $this->screen($token)) {
            return false;
        }
        $this->slideshowTvCache->deleteItem('code.'.$code);
        $this->put('screen.'.$token, ['code' => null, 'remote' => $remote], self::LIFETIME);
        $session['screen'] = $token;
        $this->put('remote.'.$remote, $session, self::LIFETIME);
        // Nouvel écran : il démarre sur l'écran de lancement, sans commandes en retard.
        $this->slideshowTvCache->deleteItems(['commands.'.$remote, 'state.'.$remote]);

        return true;
    }

    /**
     * @return array{owner: string, data: array<string, mixed>, screen: ?string}|null
     */
    public function remote(string $id): ?array
    {
        $value = $this->get('remote.'.$id);
        /** @var array{owner: string, data: array<string, mixed>, screen: ?string}|null $session */
        $session = \is_array($value) ? $value : null;

        return $session;
    }

    /**
     * @return array{code: ?string, remote: ?string}|null
     */
    public function screen(string $token): ?array
    {
        $value = $this->get('screen.'.$token);
        /** @var array{code: ?string, remote: ?string}|null $screen */
        $screen = \is_array($value) ? $value : null;

        return $screen;
    }

    /**
     * Diaporama de l'écran : null s'il n'est relié à aucune télécommande (ou si elle a été reliée à un autre écran).
     *
     * @return array<string, mixed>|null
     */
    public function screenData(string $token): ?array
    {
        $remote = $this->screen($token)['remote'] ?? null;
        $session = null === $remote ? null : $this->remote($remote);

        return null !== $session && $token === $session['screen'] ? $session['data'] : null;
    }

    public function command(string $remote, string $action): void
    {
        $lock = $this->locks->createLock('slideshow-tv-'.$remote, 5);
        $lock->acquire(true);
        try {
            $commands = $this->commandsOf($remote);
            $seq = ([] === $commands ? 0 : array_last($commands)['seq']) + 1;
            $commands[] = ['seq' => $seq, 'action' => $action];
            $this->put('commands.'.$remote, \array_slice($commands, -self::KEPT_COMMANDS), self::LIFETIME);
        } finally {
            $lock->release();
        }
    }

    /**
     * Commandes pour l'écran, postérieures à la dernière qu'il a reçue.
     *
     * @return list<array{seq: int, action: string}>
     */
    public function commands(string $token, int $after): array
    {
        $remote = $this->screen($token)['remote'] ?? null;

        return null === $remote ? [] : array_values(array_filter($this->commandsOf($remote), static fn (array $c): bool => $c['seq'] > $after));
    }

    /**
     * @param array<string, scalar> $state
     */
    public function report(string $token, array $state): void
    {
        $remote = $this->screen($token)['remote'] ?? null;
        if (null !== $remote) {
            $this->put('state.'.$remote, $state + ['at' => time()], self::LIFETIME);
        }
    }

    /**
     * @return array<string, scalar>|null
     */
    public function state(string $remote): ?array
    {
        $value = $this->get('state.'.$remote);
        /** @var array<string, scalar>|null $state */
        $state = \is_array($value) ? $value : null;

        return $state;
    }

    /**
     * @return list<array{seq: int, action: string}>
     */
    private function commandsOf(string $remote): array
    {
        $value = $this->get('commands.'.$remote);
        /** @var list<array{seq: int, action: string}> $commands */
        $commands = \is_array($value) ? $value : [];

        return $commands;
    }

    private function get(string $key): mixed
    {
        $item = $this->slideshowTvCache->getItem($key);

        return $item->isHit() ? $item->get() : null;
    }

    private function put(string $key, mixed $value, int $lifetime): void
    {
        $this->slideshowTvCache->save($this->slideshowTvCache->getItem($key)->set($value)->expiresAfter($lifetime));
    }
}
