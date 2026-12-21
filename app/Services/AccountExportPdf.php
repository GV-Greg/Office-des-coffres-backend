<?php

namespace App\Services;

use Illuminate\Support\Carbon;

/**
 * Le PDF de l'export « mes données » : un RÉSUMÉ, tiré de la même structure que le JSON (`AccountExport::build()`).
 *
 * Décision de Greg du 11/12/2026 : le PDF donne le compte en entier et, pour chaque personnage, sa résidence et des
 * compteurs (postes, demandes de douanier, activité de douane, inventaire enregistré ou non), sans le détail. Une exception
 * (21/12/2026) : les compétitions du Carrousel, une ligne chacune (DETAILED_WHEN_PRESENT). La copie
 * complète est le JSON, que le profil propose en second bouton. Un inventaire peut peser 200 000 caractères : le
 * reproduire en entier faisait générer le PDF en 11 minutes, le résumé le fait en quelques centièmes de seconde.
 *
 * Aucun champ n'est écrit dans la vue. Chaque section du JSON est soit imprimée (compte, personnages), soit COMPTÉE
 * (COUNTED, INVENTORY), soit déclarée hors PDF avec sa raison (EXCLUDED) : une section ajoutée au JSON qui n'est
 * rien de tout cela fait échouer `AccountExportPdfParityTest` (voir `uncovered()`).
 */
class AccountExportPdf
{
    public const LOCALES = ['fr', 'en'];

    /**
     * Clés du JSON déclarées hors PDF, et pourquoi : l'enveloppe technique, et toute section qu'on choisirait de ne pas
     * compter (sa raison s'écrit ici). Une section du JSON qui n'est ni ici, ni COUNTED, ni imprimée fait échouer le test.
     */
    public const EXCLUDED = [
        'format' => 'enveloppe technique du JSON',
        'version' => 'enveloppe technique du JSON',
        'service' => 'enveloppe technique du JSON (le logo et l\'avertissement en tiennent lieu)',
        'generated_at' => 'imprimée en en-tête',
        'not_included' => 'imprimées en fin de document, depuis les mêmes fichiers de langue',
        'inventory_reserves' => 'détail de l\'inventaire, comme les réglages : dans la copie complète',
    ];

    /** Sections du JSON rattachées à un personnage, imprimées en COMPTEUR : section => clé de l'élément qui nomme le personnage. */
    public const COUNTED = [
        'mandates' => 'character',
        'customs' => 'character',
        'customs_activity' => 'character',
    ];

    /**
     * Sections rattachées à un personnage et imprimées EN DÉTAIL, une ligne par élément, seulement pour un personnage qui en a :
     * section => clé de l'élément qui nomme le personnage. Seule exception au résumé (décision de Greg du 21/12/2026) : les
     * compétitions du Carrousel, avec leur nom, leur adresse, leur lieu, leurs dates et leur état. Le décor, texte libre de
     * 2 000 caractères, reste dans la copie complète. Sans compétition, pas de ligne : elle annoncerait dans chaque PDF une
     * activité que le site ne montre pas encore.
     */
    public const DETAILED_WHEN_PRESENT = [
        'carrousel_competitions' => 'character',
    ];

    /** Section du JSON résumée par « enregistré le … » ou « non enregistré », par personnage (clé `character`, texte `last_inventory`). */
    public const INVENTORY = 'inventory';

    /** Champs de `characters[]` que le PDF n'imprime pas : le détail est dans la copie complète. */
    public const HIDDEN_CHARACTER_FIELDS = [
        'characters[].is_validated' => 'détail dans la copie complète',
        'characters[].pending_residence_change' => 'détail dans la copie complète',
        'characters[].created_at' => 'détail dans la copie complète',
        'characters[].updated_at' => 'détail dans la copie complète',
    ];

    /** Le champ de `characters[]` qui sert de titre à chaque personnage. */
    private const CHARACTER_TITLE = 'characters[].pseudo';

    /**
     * @param  array<string, mixed>  $data  la sortie de AccountExport::build()
     * @return array<string, array<string, mixed>> un document par langue, clé = langue
     */
    public function documents(array $data): array
    {
        $documents = [];
        foreach (self::LOCALES as $locale) {
            $documents[$locale] = $this->document($data, $locale);
        }

        return $documents;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function document(array $data, string $locale): array
    {
        $labels = trans('export.fields', [], $locale);
        $titles = trans('export.sections', [], $locale);

        return [
            'locale' => $locale,
            'subtitle' => trans('export.subtitle', [], $locale),
            'generated' => trans('export.generated', ['date' => $this->date(Carbon::parse($data['generated_at'])->setTimezone('Europe/Paris'), $locale)], $locale),
            'sections' => [
                [
                    'title' => $titles['account'],
                    'note' => null,
                    'empty' => trans('export.empty', [], $locale),
                    'items' => [['title' => null, 'rows' => $this->accountRows((array) ($data['account'] ?? []), $labels, $locale)]],
                ],
                [
                    'title' => $titles['characters'],
                    'note' => trans('export.summary_note', [], $locale),
                    'empty' => trans('export.empty', [], $locale),
                    'items' => $this->characterItems($data, $labels, $locale),
                ],
            ],
            'notIncludedTitle' => trans('export.not_included_title', [], $locale),
            'notIncluded' => array_values(trans('export.not_included', [], $locale)),
            'disclaimer' => trans('export.disclaimer', [], $locale),
        ];
    }

    /**
     * Ce que le PDF ne couvre pas : vide quand chaque donnée du JSON est imprimée, comptée ou déclarée hors PDF. C'est ce que
     * vérifie AccountExportPdfParityTest, sur un compte d'essai complet.
     *
     * - une section du JSON inconnue (ni imprimée, ni comptée, ni déclarée) : son nom ;
     * - un champ de `account` ou de `characters[]` sans libellé français ET anglais, et non déclaré hors PDF : son chemin ;
     * - un élément d'une section comptée qui ne nomme pas un personnage du compte : `section[].clé`.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public function uncovered(array $data): array
    {
        $fr = trans('export.fields', [], 'fr');
        $en = trans('export.fields', [], 'en');
        $pseudos = array_map(fn ($character) => $character['pseudo'] ?? null, (array) ($data['characters'] ?? []));
        $missing = [];

        foreach ($data as $name => $value) {
            if (array_key_exists($name, self::EXCLUDED)) {
                continue;
            }

            if ($name === 'account' || $name === 'characters') {
                $elements = $name === 'account' ? [$value] : (array) $value;
                foreach ($elements as $element) {
                    foreach ($this->leafPaths((array) $element, $name === 'account' ? 'account' : 'characters[]') as $path) {
                        if ($path === self::CHARACTER_TITLE || isset(self::HIDDEN_CHARACTER_FIELDS[$path]) || isset($fr[$path], $en[$path])) {
                            continue;
                        }
                        $missing[] = $path;
                    }
                }

                continue;
            }

            $by = $name === self::INVENTORY ? 'character' : (self::COUNTED[$name] ?? self::DETAILED_WHEN_PRESENT[$name] ?? null);
            if ($by === null) {
                $missing[] = (string) $name;

                continue;
            }
            foreach ((array) $value as $element) {
                if (! in_array($element[$by] ?? null, $pseudos, true)) {
                    $missing[] = $name.'[].'.$by;
                }
            }
        }

        return array_values(array_unique($missing));
    }

    /**
     * @param  array<string, mixed>  $node
     * @return list<string>
     */
    private function leafPaths(array $node, string $prefix): array
    {
        $paths = [];
        foreach ($node as $key => $child) {
            $path = $prefix.'.'.$key;
            $isNode = is_array($child) && $child !== [] && ! array_is_list($child);
            array_push($paths, ...($isNode ? $this->leafPaths($child, $path) : [$path]));
        }

        return $paths;
    }

    /**
     * Toutes les lignes de la section `account`, telles que le JSON les donne.
     *
     * @param  array<string, mixed>  $account
     * @param  array<string, string>  $labels
     * @return list<array{label: string, lines: list<string>}>
     */
    private function accountRows(array $account, array $labels, string $locale): array
    {
        $rows = [];
        foreach ($account as $key => $value) {
            if ($value === null || $value === [] || $value === '') {
                continue;     // un champ vide n'a rien à dire ; le JSON garde la clé
            }
            $line = is_array($value)
                ? implode(', ', array_map(fn ($item) => $this->format((string) $key, $item, $locale), $value))
                : $this->format((string) $key, $value, $locale);
            $rows[] = ['label' => $labels['account.'.$key] ?? (string) $key, 'lines' => [$line]];
        }

        return $rows;
    }

    /**
     * Un élément par personnage : sa résidence, puis ses compteurs.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $labels
     * @return list<array{title: ?string, rows: list<array{label: string, lines: list<string>}>}>
     */
    private function characterItems(array $data, array $labels, string $locale): array
    {
        $items = [];
        foreach ((array) ($data['characters'] ?? []) as $character) {
            $pseudo = $character['pseudo'] ?? null;
            $rows = [];

            foreach ((array) ($character['residence'] ?? []) as $key => $value) {
                if ($value !== null && $value !== '') {
                    $rows[] = ['label' => $labels['characters[].residence.'.$key] ?? (string) $key, 'lines' => [$this->format((string) $key, $value, $locale)]];
                }
            }

            foreach (self::COUNTED as $section => $by) {
                $count = count(array_filter((array) ($data[$section] ?? []), fn ($element) => ($element[$by] ?? null) === $pseudo));
                $rows[] = ['label' => trans('export.counters.'.$section, [], $locale), 'lines' => [(string) $count]];
            }
            foreach (self::DETAILED_WHEN_PRESENT as $section => $by) {
                $own = array_values(array_filter((array) ($data[$section] ?? []), fn ($element) => ($element[$by] ?? null) === $pseudo));
                if ($own !== []) {
                    $rows[] = ['label' => trans('export.counters.'.$section, [], $locale), 'lines' => array_map(fn ($element) => $this->competitionLine((array) $element, $locale), $own)];
                }
            }
            $rows[] = ['label' => trans('export.counters.'.self::INVENTORY, [], $locale), 'lines' => [$this->inventoryLine($data, $pseudo, $locale)]];

            $items[] = ['title' => $pseudo === null ? null : (string) $pseudo, 'rows' => $rows];
        }

        return $items;
    }

    /**
     * Une compétition du Carrousel en une ligne : nom, adresse, lieu, date d'ouverture et, close, date de clôture. Jamais le décor.
     *
     * @param  array<string, mixed>  $competition  un élément de la section `carrousel_competitions` du JSON
     */
    private function competitionLine(array $competition, string $locale): string
    {
        $place = [];
        foreach (['city', 'province', 'kingdom'] as $level) {
            $value = $competition['place'][$level] ?? null;
            if ($value !== null && $value !== '') {
                $place[] = $this->format($level, $value, $locale);
            }
        }
        $closed = $competition['closed_at'] ?? null;

        return trans($closed === null ? 'export.competition_open' : 'export.competition_closed', [
            'name' => (string) ($competition['name'] ?? ''),
            'slug' => (string) ($competition['slug'] ?? ''),
            'place' => implode(', ', $place),
            'created' => $this->format('created_at', $competition['created_at'] ?? '', $locale),
            'closed' => $this->format('closed_at', $closed ?? '', $locale),
        ], $locale);
    }

    /**
     * « enregistré le 04/05/2026 » ou « non enregistré » : le texte du dernier inventaire n'est jamais reproduit.
     *
     * @param  array<string, mixed>  $data
     */
    private function inventoryLine(array $data, mixed $pseudo, string $locale): string
    {
        foreach ((array) ($data[self::INVENTORY] ?? []) as $row) {
            $saved = $row['last_inventory'] ?? null;
            if (($row['character'] ?? null) === $pseudo && is_string($saved) && $saved !== '') {
                $at = $row['last_inventory_saved_at'] ?? null;

                return $at === null
                    ? trans('export.inventory_saved_undated', [], $locale)
                    : trans('export.inventory_saved', ['date' => $this->date(Carbon::parse($at)->setTimezone('Europe/Paris'), $locale)], $locale);
            }
        }

        return trans('export.inventory_none', [], $locale);
    }

    private function format(string $key, mixed $value, string $locale): string
    {
        if (is_bool($value)) {
            return trans($value ? 'export.yes' : 'export.no', [], $locale);
        }
        $value = (string) $value;

        if ($key === 'kingdom') {
            return trans('export.kingdoms', [], $locale)[$value] ?? $value;
        }
        // Seules les clés qui SONT des dates le deviennent : un pseudo ou un texte qui y ressemble reste tel quel.
        if ((str_ends_with($key, '_at') || str_ends_with($key, '_until') || str_ends_with($key, '_from'))
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value)) {
            return $this->date(Carbon::parse($value)->setTimezone('Europe/Paris'), $locale);
        }

        return $value;
    }

    private function date(Carbon $date, string $locale): string
    {
        return $locale === 'fr' ? $date->format('d/m/Y') : $date->copy()->locale('en')->isoFormat('D MMMM YYYY');
    }
}
