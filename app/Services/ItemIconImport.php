<?php

namespace App\Services;

use App\Models\ItemIcon;
use Illuminate\Support\Facades\DB;

/**
 * Import du référentiel d'icônes extrait du jeu (`database/data/item_icons_reference.json`).
 *
 * 🔴 Les données déjà en base gagnent toujours : jamais une référence ni un nom rempli n'est remplacé. L'import ne
 * sait que créer une ligne, ou remplir un nom VIDE et LIBRE d'une ligne (pluriel français, nom anglais, pluriel
 * anglais) ; tout le reste est compté et listé.
 *
 * Chaque entrée du fichier porte `name` (le nom du jeu, souvent au pluriel), `name_singular` et `icon_url`. Le
 * singulier va dans `item_name`, le nom du jeu dans `item_name_plural` s'il en diffère. Une entrée peut porter en
 * plus `name_en` (singulier anglais) et `name_en_plural`, validés par Greg avant d'entrer au fichier.
 *
 * | Cas                                                              | Compteur   | Écrit            |
 * | adresse non admise, entrée sans nom                              | rejected   | rien             |
 * | aucun des deux noms n'est connu                                  | created    | la ligne         |
 * | une ligne, même référence, rien à ajouter                        | identical  | rien             |
 * | une ligne, même référence, pluriel vide et libre                 | enriched   | le pluriel       |
 * | une ligne, référence différente                                  | conflicts  | rien en français |
 * | une ligne, nom sans place libre ou trop proche d'une autre       | conflicts  | rien en français |
 * | deux lignes différentes ; aucune ligne et nom trop proche        | conflicts  | rien du tout     |
 *
 * Ces cinq compteurs se jugent sur les noms FRANÇAIS et la référence, une entrée n'en nourrit qu'un : leur somme
 * vaut le nombre d'entrées lues. Les noms anglais viennent ensuite, sur la ligne trouvée ou créée, sans changer ce
 * compte (sauf « identique » qui devient « enrichi » si un nom anglais est écrit). Une ligne en conflit les reçoit
 * aussi, tant qu'il n'y a qu'UNE ligne trouvée (le conflit reste compté, les noms écrits sont dits à sa suite) :
 *
 * | Nom anglais du fichier                                           | Effet                                   |
 * | déjà connu de la ligne (même nom, ou égal à un nom français)     | rien                                    |
 * | place vide, nom libre                                            | écrit, compté dans `added`              |
 * | place déjà remplie par un autre nom                              | rien, listé dans `english_skipped`      |
 * | nom porté par une autre ligne, trop proche, ou trop long         | rien, listé dans `english_skipped`      |
 *
 * Le calcul se fait en mémoire, sur une copie du référentiel : la simulation et l'écriture suivent le même chemin et
 * rendent le même rapport. La simulation n'ouvre aucune transaction et n'appelle aucune écriture.
 */
class ItemIconImport
{
    /** Le fichier importé, sous `database/`. */
    public const FILE = 'data/item_icons_reference.json';

    /** Les places qu'un nom anglais du fichier peut remplir, dans l'ordre : le singulier avant son pluriel. */
    private const ENGLISH_COLUMNS = ['name_en', 'name_en_plural'];

    /** @var array<int, array{id: int|null, item_name: string, item_name_plural: string|null, name_en: string|null, name_en_plural: string|null, icon_ref: string}> */
    private array $lines = [];

    /** @var array<string, int> nom normalisé (`ItemIcon::normalizeName`) → rang dans `$lines` */
    private array $byName = [];

    /** @var array<string, int> nom sans accent → rang : ce que la collation de MariaDB confondrait */
    private array $byFold = [];

    /**
     * @param  array<int, mixed>  $items  les entrées du fichier
     * @param  bool  $write  faux = simulation : rien n'est écrit
     * @return array{created: list<string>, identical: int, enriched: list<string>, conflicts: list<string>, rejected: list<string>, added: array{item_name_plural: int, name_en: int, name_en_plural: int}, english_skipped: list<string>}
     */
    public function run(array $items, bool $write): array
    {
        $this->load();

        $work = fn () => $this->process($items, $write);

        return $write ? DB::transaction($work) : $work();
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array{created: list<string>, identical: int, enriched: list<string>, conflicts: list<string>, rejected: list<string>, added: array{item_name_plural: int, name_en: int, name_en_plural: int}, english_skipped: list<string>}
     */
    private function process(array $items, bool $write): array
    {
        $report = [
            'created' => [], 'identical' => 0, 'enriched' => [], 'conflicts' => [], 'rejected' => [],
            'added' => ['item_name_plural' => 0, 'name_en' => 0, 'name_en_plural' => 0],
            'english_skipped' => [],
        ];

        foreach ($items as $item) {
            $item = is_array($item) ? $item : [];
            $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
            $singular = is_string($item['name_singular'] ?? null) ? trim($item['name_singular']) : '';
            $url = is_string($item['icon_url'] ?? null) ? $item['icon_url'] : '';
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
                $rank = $this->create($singular, $plural, $ref, $write);
                $report['created'][] = $singular;
                $english = $this->addEnglish($item, $rank, $write);
                $report = $this->countEnglish($report, $english);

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
                $report = $this->conflictOnLine($report, trans('item_icons.import.conflict_ref', [
                    'name' => $name, 'line' => $line['item_name'], 'stored' => $line['icon_ref'], 'file' => $ref,
                ]), $item, $rank, $write);

                continue;
            }

            // Le nom français que la ligne ne connaît pas encore, s'il y en a un.
            $missing = ! $singularKnown ? $singular : ($plural !== null && ! $pluralKnown ? $plural : null);
            $added = [];

            if ($missing !== null) {
                // Seule place française que l'import sait remplir : un pluriel vide. Trouvée par son pluriel, une
                // ligne dont le singulier est autre garde le sien.
                if (! $singularKnown || $line['item_name_plural'] !== null) {
                    $report = $this->conflictOnLine($report, trans('item_icons.import.conflict_no_room', [
                        'name' => $missing, 'line' => $line['item_name'],
                    ]), $item, $rank, $write);

                    continue;
                }
                $close = $this->tooClose($missing, $rank);
                if ($close !== null) {
                    $report = $this->conflictOnLine($report, trans('item_icons.import.conflict_close', [
                        'name' => $missing, 'line' => $close,
                    ]), $item, $rank, $write);

                    continue;
                }

                $this->fill($rank, 'item_name_plural', $missing, $write);
                $report['added']['item_name_plural']++;
                $added[] = $missing;
            }

            $english = $this->addEnglish($item, $rank, $write);
            $report = $this->countEnglish($report, $english);
            $added = [...$added, ...array_values($english['added'])];

            if ($added === []) {
                $report['identical']++;
            } else {
                $report['enriched'][] = $line['item_name'].' → '.implode(', ', $added);
            }
        }

        return $report;
    }

    /**
     * Un conflit sur les noms français ou la référence d'UNE ligne trouvée : le conflit est compté et listé, et la
     * ligne reçoit quand même ses noms anglais vides et libres (décision de Greg, 13/12/2026). Les noms écrits
     * sont dits à la suite du conflit. Ne sert pas quand les deux noms français mènent à deux lignes différentes,
     * ni quand aucune ligne n'est trouvée : on ne saurait pas laquelle compléter.
     *
     * @param  array{created: list<string>, identical: int, enriched: list<string>, conflicts: list<string>, rejected: list<string>, added: array{item_name_plural: int, name_en: int, name_en_plural: int}, english_skipped: list<string>}  $report
     * @param  array<array-key, mixed>  $item
     * @return array{created: list<string>, identical: int, enriched: list<string>, conflicts: list<string>, rejected: list<string>, added: array{item_name_plural: int, name_en: int, name_en_plural: int}, english_skipped: list<string>}
     */
    private function conflictOnLine(array $report, mixed $message, array $item, int $rank, bool $write): array
    {
        $message = is_string($message) ? $message : $this->lines[$rank]['item_name'];
        $english = $this->addEnglish($item, $rank, $write);
        $report = $this->countEnglish($report, $english);

        if ($english['added'] !== []) {
            $suffix = trans('item_icons.import.conflict_english_added', ['names' => implode(', ', $english['added'])]);
            $message .= is_string($suffix) ? ' '.$suffix : '';
        }
        $report['conflicts'][] = $message;

        return $report;
    }

    /**
     * Les noms anglais d'une entrée, sur la ligne trouvée ou créée : un nom n'est écrit que si sa place est VIDE et
     * que le nom est LIBRE. Rend les noms écrits (par colonne) et la raison de chaque nom écarté.
     *
     * @param  array<array-key, mixed>  $item
     * @return array{added: array<'name_en'|'name_en_plural', string>, skipped: list<string>}
     */
    private function addEnglish(array $item, int $rank, bool $write): array
    {
        $added = [];
        $skipped = [];

        foreach (self::ENGLISH_COLUMNS as $column) {
            $name = is_string($item[$column] ?? null) ? trim($item[$column]) : '';
            if ($name === '') {
                continue;
            }
            $line = $this->lines[$rank]['item_name'];
            $known = $this->byName[ItemIcon::normalizeName($name)] ?? null;

            // Déjà connu de la ligne : le même nom anglais, ou un nom français identique (il répond déjà).
            if ($known === $rank) {
                continue;
            }

            $stored = $this->lines[$rank][$column];
            $close = $this->tooClose($name, $rank);
            $skip = match (true) {
                mb_strlen($name) > 150 => trans('item_icons.import.english_too_long', ['name' => $name, 'line' => $line]),
                $stored !== null => trans('item_icons.import.english_no_room', ['name' => $name, 'line' => $line, 'stored' => $stored]),
                $known !== null => trans('item_icons.import.english_taken', ['name' => $name, 'line' => $line, 'other' => $this->lines[$known]['item_name']]),
                $close !== null => trans('item_icons.import.english_close', ['name' => $name, 'line' => $line, 'other' => $close]),
                default => null,
            };
            if ($skip !== null) {
                $skipped[] = is_string($skip) ? $skip : $name;

                continue;
            }

            $this->fill($rank, $column, $name, $write);
            $added[$column] = $name;
        }

        return ['added' => $added, 'skipped' => $skipped];
    }

    /**
     * Reporte au rapport ce que `addEnglish` a écrit et écarté.
     *
     * @param  array{created: list<string>, identical: int, enriched: list<string>, conflicts: list<string>, rejected: list<string>, added: array{item_name_plural: int, name_en: int, name_en_plural: int}, english_skipped: list<string>}  $report
     * @param  array{added: array<'name_en'|'name_en_plural', string>, skipped: list<string>}  $english
     * @return array{created: list<string>, identical: int, enriched: list<string>, conflicts: list<string>, rejected: list<string>, added: array{item_name_plural: int, name_en: int, name_en_plural: int}, english_skipped: list<string>}
     */
    private function countEnglish(array $report, array $english): array
    {
        foreach (array_keys($english['added']) as $column) {
            $report['added'][$column]++;
        }
        $report['english_skipped'] = [...$report['english_skipped'], ...$english['skipped']];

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
                'name_en' => $icon->name_en,
                'name_en_plural' => $icon->name_en_plural,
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
        return ItemIcon::foldName($name);
    }

    /** Crée la ligne (en mémoire, et en base si `$write`) et rend son rang. */
    private function create(string $singular, ?string $plural, string $ref, bool $write): int
    {
        $values = ['item_name' => $singular, 'item_name_plural' => $plural, 'icon_ref' => $ref];
        $rank = count($this->lines);
        $this->lines[] = [
            'id' => $write ? ItemIcon::create($values)->id : null,
            ...$values,
            'name_en' => null,
            'name_en_plural' => null,
        ];

        $this->remember($singular, $rank);
        if ($plural !== null) {
            $this->remember($plural, $rank);
        }

        return $rank;
    }

    /**
     * Remplit une place VIDE d'une ligne : pluriel français, nom anglais ou pluriel anglais.
     *
     * @param  'item_name_plural'|'name_en'|'name_en_plural'  $column
     */
    private function fill(int $rank, string $column, string $name, bool $write): void
    {
        if ($write) {
            // Une ligne créée par CE passage a son identifiant : `create()` l'a rangé. `whereNull` : même si la
            // copie en mémoire se trompait, un nom rempli en base n'est jamais remplacé.
            ItemIcon::whereKey($this->lines[$rank]['id'])->whereNull($column)->update([$column => $name]);
        }
        $this->lines[$rank][$column] = $name;
        $this->remember($name, $rank);
    }
}
