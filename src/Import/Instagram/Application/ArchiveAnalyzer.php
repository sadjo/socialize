<?php

declare(strict_types=1);

namespace App\Import\Instagram\Application;

use App\Import\Instagram\Application\Format\ArchiveEntry;
use App\Import\Instagram\Application\Format\ArchiveFormat;
use App\Import\Instagram\Application\Format\FacebookFormat;
use App\Import\Instagram\Application\Format\InstagramFormat;
use App\Import\Instagram\Domain\ImportItem;
use App\Import\Instagram\Domain\InstagramImport;
use App\Import\Instagram\Domain\ItemKind;
use App\Import\Instagram\Domain\ItemStatus;
use App\Import\Instagram\Infrastructure\ArchiveReader;
use App\Import\Instagram\Infrastructure\Doctrine\ImportItemRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Analyse d'une archive Instagram ou Facebook (reconnue à ses fichiers) : un élément par publication et par story,
 * rien n'est encore importé. Les messages privés et le reste de l'archive ne sont jamais lus.
 */
final readonly class ArchiveAnalyzer
{
    /**
     * Éléments enregistrés à la fois : une archive complète compte des milliers d'éléments, qu'on ne garde
     * pas tous en mémoire (le worker a une limite de mémoire).
     */
    private const int BATCH_SIZE = 200;

    public function __construct(
        private EntityManagerInterface $em,
        private ImportItemRepository $items,
        private CrosspostDuplicates $duplicates,
        private FacebookFormat $facebook,
        private InstagramFormat $instagram,
    ) {
    }

    public function analyze(InstagramImport $import, ArchiveReader $archive): void
    {
        $format = array_find([$this->facebook, $this->instagram], static fn (ArchiveFormat $f): bool => $f->supports($archive))
            ?? throw new ImportException('Aucune publication ni story trouvée : vérifiez que l’archive vient d’Instagram ou de Facebook et qu’elle a été demandée au format JSON (et non HTML).');

        $state = new AnalysisState($import, $archive, $this->duplicates->for($import->getAccount()));
        // Analyse relancée après une interruption : les éléments déjà enregistrés sont repris de zéro.
        $this->items->removeAllOf($import);

        foreach ($format->entries($archive) as $entry) {
            $this->addItem($state, $format, $entry);
        }
        $this->flushPending($state);

        $import->analyzed($format->source(), $state->counts, $this->warnings($state, $format));
        $this->em->flush();
    }

    /**
     * @return list<string>
     */
    private function warnings(AnalysisState $state, ArchiveFormat $format): array
    {
        $network = $format->source()->label();
        $missing = $state->missing;
        $repaired = $state->repaired;
        $duplicates = $state->counts['duplicates'];
        $probable = $state->counts['probable'];
        $warnings = [];
        if ($missing > 0) {
            $warnings[] = 1 === $missing
                ? \sprintf('1 média absent de l’archive (supprimé par %s) : l’élément concerné sera importé sans.', $network)
                : \sprintf('%d médias absents de l’archive (supprimés par %s) : les éléments concernés seront importés sans.', $missing, $network);
        }
        if ($repaired > 0) {
            $warnings[] = 1 === $repaired
                ? '1 légende à l’encodage cassé (« Ã© ») corrigée automatiquement.'
                : \sprintf('%d légendes à l’encodage cassé (« Ã© ») corrigées automatiquement.', $repaired);
        }
        if ($duplicates > 0) {
            $warnings[] = 1 === $duplicates
                ? '1 élément déjà importé : il ne sera pas recréé.'
                : \sprintf('%d éléments déjà importés : ils ne seront pas recréés.', $duplicates);
        }
        if ($probable > 0) {
            $warnings[] = 1 === $probable
                ? '1 publication semble déjà présente sur votre compte (repost entre Instagram et Facebook, ou envoi depuis Socialize) : elle est réglée sur « Ne pas importer », vous pouvez changer ce choix.'
                : \sprintf('%d publications semblent déjà présentes sur votre compte (repost entre Instagram et Facebook, ou envoi depuis Socialize) : elles sont réglées sur « Ne pas importer », vous pouvez changer ce choix.', $probable);
        }

        return $warnings;
    }

    /**
     * Enregistre les éléments en attente, puis les libère de la mémoire de Doctrine.
     */
    private function flushPending(AnalysisState $state): void
    {
        if ([] === $state->pending) {
            return;
        }
        $this->em->flush();
        foreach ($state->pending as $item) {
            $this->em->detach($item);
        }
        $state->pending = [];
    }

    private function addItem(AnalysisState $state, ArchiveFormat $format, ArchiveEntry $entry): void
    {
        $uris = $entry->uris;
        if ([] === $uris || $entry->timestamp <= 0) {
            return;
        }
        // L'identifiant du premier média (nom de son fichier) ne change pas d'un export à l'autre.
        $fingerprint = hash('sha256', $format->source()->value.':'.basename($uris[0]));
        if (isset($state->seen[$fingerprint])) {
            return;
        }
        $state->seen[$fingerprint] = true;

        $fixedCaption = InstagramText::fix($entry->caption);
        if ($fixedCaption !== $entry->caption) {
            ++$state->repaired;
        }
        $present = array_filter($uris, $state->archive->has(...));
        $state->missing += \count($uris) - \count($present);

        $account = $state->import->getAccount();
        $item = new ImportItem($state->import, $account, $entry->kind, $fingerprint, new \DateTimeImmutable('@'.$entry->timestamp), $fixedCaption, $uris, $entry->exif, $entry->raw);
        if ($this->items->alreadyImported($account, $fingerprint)) {
            $item->skip(ItemStatus::Duplicate, 'Déjà importé lors d’un import précédent.');
            ++$state->counts['duplicates'];
        } elseif ([] === $present) {
            $item->skip(ItemStatus::Failed, \sprintf('Aucun de ses médias n’est dans l’archive (supprimés par %s).', $format->source()->label()));
        } elseif ($entry->kind->isPost()) {
            $match = $state->matcher->find($fixedCaption, $entry->timestamp, \count($uris), $entry->crossPosted);
            if (null !== $match) {
                $item->markProbableDuplicate($match['id'], \sprintf('Semble déjà présente : votre publication du %s a la même légende.', $match['at']->format('d/m/Y')));
                ++$state->counts['probable'];
            }
        }
        $this->em->persist($item);
        $state->pending[] = $item;
        if (\count($state->pending) >= self::BATCH_SIZE) {
            $this->flushPending($state);
        }
        ++$state->counts[match ($entry->kind) {
            ItemKind::Post => 'posts',
            ItemKind::ArchivedPost => 'archived',
            ItemKind::Story => 'stories',
        }];
        $state->counts['media'] += \count($uris);
    }
}
