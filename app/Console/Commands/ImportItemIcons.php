<?php

namespace App\Console\Commands;

use App\Services\ItemIconImport;
use Illuminate\Console\Command;

/**
 * Importe le référentiel d'icônes extrait du jeu dans `item_icons`.
 *
 * Simulation par défaut ; `--force` pour écrire. Relançable sans risque : au second passage tout est « identique ».
 * Les données déjà en base gagnent toujours (voir `ItemIconImport`). Lancée à la main après un déploiement, jamais
 * par un seeder ni par le planificateur.
 */
class ImportItemIcons extends Command
{
    protected $signature = 'item-icons:import {--force : écrire (sans cette option, simulation)}';

    protected $description = 'Importe le référentiel d\'icônes du jeu (database/data) sans jamais remplacer une donnée en base.';

    public function handle(ItemIconImport $import): int
    {
        $path = database_path(ItemIconImport::FILE);
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (! is_array($data) || ! is_array($data['items'] ?? null)) {
            $this->error(__('item_icons.import.unreadable', ['path' => $path]));

            return self::FAILURE;
        }

        $write = (bool) $this->option('force');
        $report = $import->run($data['items'], $write);

        $this->table([__('item_icons.import.col_case'), __('item_icons.import.col_count')], [
            [__('item_icons.import.read'), count($data['items'])],
            [__('item_icons.import.created'), count($report['created'])],
            [__('item_icons.import.identical'), $report['identical']],
            [__('item_icons.import.enriched'), count($report['enriched'])],
            [__('item_icons.import.conflicts'), count($report['conflicts'])],
            [__('item_icons.import.rejected'), count($report['rejected'])],
        ]);

        foreach (['enriched', 'conflicts', 'rejected'] as $list) {
            if ($report[$list] !== []) {
                $this->line(__('item_icons.import.'.$list).' :');
                foreach ($report[$list] as $line) {
                    $this->line('  - '.$line);
                }
            }
        }

        if ($write) {
            $this->info(__('item_icons.import.done'));
        } else {
            $this->warn(__('item_icons.import.dry_run'));
        }

        return self::SUCCESS;
    }
}
