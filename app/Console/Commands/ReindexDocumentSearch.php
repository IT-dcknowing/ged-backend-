<?php

namespace App\Console\Commands;

use App\Models\Document;
use App\Services\Documents\Crypto\DocumentCipher;
use App\Services\Documents\Processing\TextExtractor;
use App\Services\Documents\Processing\TextIndex;
use Illuminate\Console\Command;
use Throwable;

/**
 * Reconstruit l'index de recherche (empreintes des mots et des débuts de mots, série 2, point 20)
 * à partir du texte déjà extrait et chiffré : aucun fichier relu, aucun outil externe. À lancer une
 * fois après la mise à jour, puis si l'index doit être refait. Les métadonnées (nom, dossier,
 * client, type…) sont lues directement en base : elles n'ont pas d'index à refaire.
 */
class ReindexDocumentSearch extends Command
{
    protected $signature = 'ged:search-reindex
        {--company= : Seulement les documents de cette compagnie (identifiant)}';

    protected $description = 'Reconstruit l\'index de recherche dans le contenu des documents';

    public function handle(TextIndex $index, DocumentCipher $cipher): int
    {
        $query = Document::query()->whereNotNull('current_version_id')->with('currentVersion')->orderBy('id')
            ->when($this->option('company'), fn ($q, $company) => $q->where('company_id', (int) $company));

        $this->components->info('Documents à examiner : '.(clone $query)->count().'.');
        $indexed = 0;
        $failed = 0;

        $query->chunkById(200, function ($documents) use ($index, $cipher, &$indexed, &$failed) {
            foreach ($documents as $document) {
                $version = $document->currentVersion;

                try {
                    if ($version?->text_status === TextExtractor::INDEXED && $version->extracted_text !== null) {
                        $index->replace($document, $cipher->decryptString($version->extracted_text, (int) $document->company_id, 'version:'.$version->id));
                        $indexed++;
                    } else {
                        $index->clear($document);
                    }
                } catch (Throwable $e) {
                    // Jamais le texte ni la clé dans le message : seulement la nature de l'erreur.
                    $failed++;
                    $this->components->error("Document {$document->id} : ".$e::class);
                }
            }
        });

        $this->components->info("Documents indexés : {$indexed}, échecs : {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
