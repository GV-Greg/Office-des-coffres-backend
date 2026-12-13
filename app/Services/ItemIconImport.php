<?php

namespace App\Services;

use App\Models\ItemIcon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Import du référentiel d'icônes extrait du jeu (`database/data/item_icons_reference.json`).
 *
 * 🔴 Les données déjà en base gagnent toujours : jamais une référence ni un nom rempli n'est remplacé. L'import ne
 * sait que créer une ligne, ou ajouter un pluriel à une ligne qui n'en a pas ; tout le reste est compté et listé.
 *
 * Chaque entrée du fichier porte `name` (le nom du jeu, souvent au pluriel), `name_singular` et `icon_url`. Le
 * singulier va dans `item_name`, le nom du jeu dans `item_name_plural` s'il en diffère.
 *
 * | Cas                                                              | Compteur   | Écrit            |
 * | adresse non admise, entrée sans nom                              | rejected   | rien             |
 * | aucun des deux noms n'est connu                                  | created    | la ligne         |
 * | une ligne, même référence, rien à ajouter                        | identical  | rien             |
 * | une ligne, même référence, pluriel vide et libre                 | enriched   | le pluriel       |
 * | une ligne, référence différente                                  | conflicts  | rien             |
 * | deux lignes différentes, nom sans place libre, nom trop proche   | conflicts  | rien             |
 *
 * Le calcul se fait en mémoire, sur une copie du référentiel : la simulation et l'écriture suivent le même chemin et
 * rendent le même rapport. La simulation n'ouvre aucune transaction et n'appelle aucune écriture.
 */
class ItemIconImport
{
    /** Le fichier importé, sous `database/`. */
    public const FILE = 'data/item_icons_reference.json';

    /** @var array<int, array{id: int|null, item_name: string, item_name_plural: string|null, icon_ref: string}> */
    private array $lines = [];

    /** @var array<string, int> nom normalisé (`ItemIcon::normalizeName`) → rang dans `$lines` */
    private array $byName = [];

    /** @var array<string, int> nom sans accent → rang : ce que la collation de MariaDB confondrait */
    private array $byFold = [];

    /**
     * @param  array<int, mixed>  $items  les entrées du fichier
     * @param  bool  $write  faux = simulation : rien n'est écrit
     * @return array{created: list<string>, identical: int, enriched: list<string>, conflicts: list<string>, rejected: list<string>}
     */
    public function run(array $items, bool $write): array
    {
        $this->load();

        $work = fn () => $this->process($items, $write);

        return $write ? DB::transaction($work) : $work();
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array{created: list<string>, identical: int, enriched: list<string>, conflicts: list<string>, rejected: list<string>}
     */
    private function process(array $items, bool $write): array
    {
        $report = ['created' => [], 'identical' => 0, 'enriched' => [], 'conflicts' => [], 'rejected' => []];

        foreach ($items as $item) {
            $name = is_array($item) && is_string($item['name'] ?? null) ? trim($item['name']) : '';
            $singular = is_array($item) && is_string($item['name_singular'] ?? null) ? trim($item['name_singular']) : '';
            $url = is_array($item) && is_string($item['icon_url'] ?? null) ? $item['icon_url'] : '';
            $singular = $singular !== '' ? $singular : $name;

            if ($name === '' || mb_strlen($name) > 150 || mb_strlen($singular) > 150) {
                $report['rejected'][] = __('item_icons.import.rejected_name', ['name' => $name !== '' ? $name : '?']);

                continue;
            }
            // Seule une adresse complète du CDN est admise ici : une référence seule dans le fichier serait une erreur d'extraction.
            $ref = str_starts_with($url, 'https://') ? ItemIcon::parseIconRef($url) : null;
            if ($ref === null) {
                $report['rejected'][] = __('item_icons.import.rejected_url', ['name' => $name, 'url' => $url]);

                continue;
            }

            $plural = ItemIcon::normalizeName($name) === ItemIcon::normalizeName($singular) ? null : $name;
            $bySingular = $this->byName[ItemIcon::normalizeName($singular)] ?? null;
            $byPlural = $plural !== null ? ($this->byName[ItemIcon::normalizeName($plural)] ?? null) : null;

            $singularKnown = $bySingular !== null;
            $pluralKnown = $byPlural !== null;

            if (! $singularKnown && ! $pluralKnown) {
                $close = $this->tooClose($singular) ?? ($plural !== null ? $this->tooClose($plural) : null);
                if ($close !== null) {
                    $report['conflicts'][] = __('item_icons.import.conflict_close', ['name' => $name, 'line' => $close]);

                    continue;
                }
                $this->create($singular, $plural, $ref, $write);
                $report['created'][] = $singular;

                continue;
            }

            if ($bySingular !== null && $byPlural !== null && $bySingular !== $byPlural) {
                $report['conflicts'][] = __('item_icons.import.conflict_two_lines', [
                    'name' => $name,
                    'first' => $this->lines[$bySingular]['item_name'],
                    'second' => $this->lines[$byPlural]['item_name'],
                ]);

                continue;
            }

            $rank = $bySingular ?? $byPlural;
            $line = $this->lines[$rank];

            // À l'identique, en PHP : la collation de la base confondrait « PainDEpice » et « paindepice ».
            if ($line['icon_ref'] !== $ref) {
                $report['conflicts'][] = __('item_icons.import.conflict_ref', [
                    'name' => $name, 'line' => $line['item_name'], 'stored' => $line['icon_ref'], 'file' => $ref,
                ]);

                continue;
            }

            // Le nom que la ligne ne connaît pas encore, s'il y en a un.
            $missing = ! $singularKnown ? $singular : ($plural !== null && ! $pluralKnown ? $plural : null);
            if ($missing === null) {
                $report['identical']++;

                continue;
            }

            // Seule place que l'import sait remplir : un pluriel vide. Trouvée par son pluriel, une ligne dont le
            // singulier est autre garde le sien.
            if (! $singularKnown || $line['item_name_plural'] !== null) {
                $report['conflicts'][] = __('item_icons.import.conflict_no_room', ['name' => $missing, 'line' => $line['item_name']]);

                continue;
            }
            $close = $this->tooClose($missing, $rank);
            if ($close !== null) {
                $report['conflicts'][] = __('item_icons.import.conflict_close', ['name' => $missing, 'line' => $close]);

                continue;
            }

            $this->addPlural($rank, $missing, $write);
            $report['enriched'][] = $line['item_name'].' → '.$missing;
        }

        return $report;
    }

    /** Copie du référentiel en mémoire, avec ses deux index de noms (les quatre colonnes de noms). */
    private function load(): void
    {
        $this->lines = $this->byName = $this->byFold = [];

        foreach (ItemIcon::query()->orderBy('id')->get() as $icon) {
            $rank = count($this->lines);
            $this->lines[] = [
                'id' => $icon->id,
                'item_name' => $icon->item_name,
                'item_name_plural' => $icon->item_name_plural,
                'icon_ref' => $icon->icon_ref,
            ];
            foreach (ItemIcon::NAME_COLUMNS as $column) {
                $name = $icon->getAttribute($column);
                if (is_string($name) && $name !== '') {
                    $this->remember($name, $rank);
                }
            }
        }
    }

    private function remember(string $name, int $rank): void
    {
        $this->byName[ItemIcon::normalizeName($name)] ??= $rank;
        $this->byFold[self::fold($name)] ??= $rank;
    }

    /**
     * Le nom d'une AUTRE ligne que la base confondrait avec celui-ci (MariaDB ignore les accents : son index unique
     * refuserait l'écriture). `null` si la place est libre.
     */
    private function tooClose(string $name, ?int $except = null): ?string
    {
        $rank = $this->byFold[self::fold($name)] ?? null;

        return $rank === null || $rank === $except ? null : $this->lines[$rank]['item_name'];
    }

    private static function fold(string $name): string
    {
        return Str::ascii(ItemIcon::normalizeName($name));
    }

    private function create(string $singular, ?string $plural, string $ref, bool $write): void
    {
        $values = ['item_name' => $singular, 'item_name_plural' => $plural, 'icon_ref' => $ref];
        $rank = count($this->lines);
        $this->lines[] = ['id' => $write ? ItemIcon::create($values)->id : null, ...$values];

        $this->remember($singular, $rank);
        if ($plural !== null) {
            $this->remember($plural, $rank);
        }
    }

    private function addPlural(int $rank, string $plural, bool $write): void
    {
        if ($write) {
            // Une ligne créée par CE passage a son identifiant : `create()` l'a rangé.
            ItemIcon::whereKey($this->lines[$rank]['id'])->whereNull('item_name_plural')->update(['item_name_plural' => $plural]);
        }
        $this->lines[$rank]['item_name_plural'] = $plural;
        $this->remember($plural, $rank);
    }
}
