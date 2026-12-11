<?php

namespace App\Services;

use Illuminate\Support\Carbon;

/**
 * Le PDF de l'export « mes données » (art. 15), tiré de la MÊME structure que le JSON (art. 20).
 *
 * Aucune liste de champs n'est écrite dans la vue : ce service parcourt `AccountExport::build()` et
 * en tire un document par langue (le PDF est bilingue : une page en français, puis une en anglais).
 * Chaque clé du JSON a un libellé par chemin dans `lang/{fr,en}/export.php` ; une clé sans libellé
 * s'imprime quand même, sous son nom brut (rien n'est perdu), et fait échouer
 * `AccountExportPdfParityTest`.
 *
 * Ne s'imprime pas : un champ vide (rien à dire), l'enveloppe technique du JSON (EXCLUDED), le texte
 * d'inventaire collé (résumé à sa place : décision de Greg du 11/12/2026, le texte peut peser 256 Ko).
 */
class AccountExportPdf
{
    public const LOCALES = ['fr', 'en'];

    /** Clés du JSON qui ne s'impriment pas telles quelles, et pourquoi. */
    public const EXCLUDED = [
        'format' => 'enveloppe technique du JSON',
        'version' => 'enveloppe technique du JSON',
        'service' => 'enveloppe technique du JSON (le logo et l\'avertissement en tiennent lieu)',
        'generated_at' => 'imprimée en en-tête',
        'not_included' => 'imprimées en fin de document, depuis les mêmes fichiers de langue',
    ];

    /** Chemins imprimés en résumé : le contenu est trop lourd ou trop technique pour une page. */
    public const SUMMARIZED = [
        'inventory[].settings' => 'nombres de catégories et d\'objets classés',
        'inventory[].last_inventory' => 'texte collé, jusqu\'à 256 Ko : sa taille seulement',
    ];

    /** Sections connues : forme et clé qui sert de titre à chaque élément (imprimée dans le titre, pas en ligne). */
    private const SECTIONS = [
        'account' => ['title' => null],
        'characters' => ['title' => 'pseudo'],
        'mandates' => ['title' => 'level'],
        'inventory' => ['title' => 'character'],
        'customs_activity' => ['title' => 'type'],
        'customs' => ['title' => 'character'],
    ];

    /** Une valeur nulle qui veut dire quelque chose : chemin => clé de traduction du texte imprimé. */
    private const NULL_MEANINGS = [
        'mandates[].office_request.title' => 'mandates.no_office',
    ];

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
        $sections = [];

        foreach ($data as $name => $value) {
            if (array_key_exists($name, self::EXCLUDED)) {
                continue;
            }
            $sections[] = $this->section($name, $value, $titles[$name] ?? $name, $labels, $locale);
        }

        return [
            'locale' => $locale,
            'subtitle' => trans('export.subtitle', [], $locale),
            'generated' => trans('export.generated', ['date' => $this->date(Carbon::parse($data['generated_at'])->setTimezone('Europe/Paris'), $locale)], $locale),
            'sections' => $sections,
            'notIncludedTitle' => trans('export.not_included_title', [], $locale),
            'notIncluded' => array_values(trans('export.not_included', [], $locale)),
            'disclaimer' => trans('export.disclaimer', [], $locale),
        ];
    }

    /**
     * Les chemins du JSON (`[]` = un élément de liste) qui n'ont pas de libellé dans les deux langues. Vide quand le PDF dit tout ce que dit
     * le JSON : c'est ce que vérifie AccountExportPdfParityTest.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public function unlabelled(array $data): array
    {
        $fr = trans('export.fields', [], 'fr');
        $en = trans('export.fields', [], 'en');
        $missing = [];

        foreach ($data as $name => $value) {
            if (array_key_exists($name, self::EXCLUDED)) {
                continue;
            }
            // Une section que le compte d'essai laisse vide n'a aucune feuille à contrôler : sa seule présence, hors des sections connues, est signalée.
            if ($value === [] && ! isset(self::SECTIONS[$name])) {
                $missing[] = $name;

                continue;
            }
            $title = self::SECTIONS[$name]['title'] ?? null;
            foreach ($this->leafPaths($value, is_array($value) && array_is_list($value) ? $name.'[]' : $name, true) as $path) {
                if ($title !== null && $path === $name.'[].'.$title) {
                    continue;
                }
                if (! isset($fr[$path], $en[$path])) {
                    $missing[] = $path;
                }
            }
        }

        return array_values(array_unique($missing));
    }

    /** @return list<string> */
    private function leafPaths(mixed $value, string $path, bool $top = false): array
    {
        if (! is_array($value) || $value === []) {
            return $top && $value === [] ? [] : [$path];
        }
        if (array_is_list($value)) {
            if (! is_array($value[0] ?? null)) {
                return [$path];     // liste de valeurs simples (rôles, sections) : une seule ligne
            }
            $paths = [];
            foreach ($value as $element) {
                $paths = [...$paths, ...$this->leafPaths($element, $top ? $path : $path.'[]')];
            }

            return $paths;
        }
        if (isset(self::SUMMARIZED[$path])) {
            return [$path];
        }
        $paths = [];
        foreach ($value as $key => $child) {
            $paths = [...$paths, ...$this->leafPaths($child, $path.'.'.$key)];
        }

        return $paths;
    }

    /**
     * @param  array<string, string>  $labels
     * @return array<string, mixed>
     */
    private function section(string $name, mixed $value, string $title, array $labels, string $locale): array
    {
        $titleKey = self::SECTIONS[$name]['title'] ?? null;
        $items = [];

        if (is_array($value) && ! array_is_list($value)) {
            $items[] = ['title' => null, 'rows' => $this->rows($value, $name, null, $labels, $locale)];
        } else {
            foreach ((array) $value as $element) {
                $items[] = [
                    'title' => $this->itemTitle($name, $element, $titleKey, $locale),
                    'rows' => $this->rows((array) $element, $name.'[]', $titleKey, $labels, $locale),
                ];
            }
        }

        return ['title' => $title, 'items' => $items, 'empty' => trans('export.empty', [], $locale)];
    }

    private function itemTitle(string $section, mixed $element, ?string $titleKey, string $locale): ?string
    {
        if ($titleKey === null || ! is_array($element)) {
            return null;
        }
        $value = $element[$titleKey] ?? null;

        if ($section === 'mandates') {
            return trans('export.mandate_title.'.($value === 'mayor' ? 'mayor' : 'council'), [
                'city' => $element['place']['city'] ?? '—',
                'province' => $element['place']['province'] ?? '—',
            ], $locale);
        }

        if ($value === null) {
            return null;
        }

        // Le type d'une activité est un code à traduire ; un pseudo ou un nom de personnage s'imprime tel quel.
        return $titleKey === 'type' ? $this->format('type', (string) $value, $locale) : (string) $value;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, string>  $labels
     * @return list<array{label: string, lines: list<string>}>
     */
    private function rows(array $node, string $base, ?string $skip, array $labels, string $locale): array
    {
        $rows = [];

        foreach ($node as $key => $value) {
            $path = $base.'.'.$key;

            if ($key === $skip) {
                continue;
            }
            if (isset(self::SUMMARIZED[$path])) {
                $lines = $this->summary($path, $value, $locale);
            } elseif ($value === null && isset(self::NULL_MEANINGS[$path])) {
                $lines = [trans(self::NULL_MEANINGS[$path], [], $locale)];
            } elseif ($value === null || $value === [] || $value === '') {
                continue;
            } elseif (is_array($value) && ! array_is_list($value)) {
                array_push($rows, ...$this->rows($value, $path, null, $labels, $locale));

                continue;
            } elseif (is_array($value) && is_array($value[0] ?? null)) {
                $lines = array_map(fn (array $element) => $this->pairs($element, $path.'[]', $labels, $locale), $value);
            } elseif (is_array($value)) {
                $lines = [implode(', ', array_map(fn ($item) => $this->format((string) $key, (string) $item, $locale), $value))];
            } else {
                $lines = [$this->format((string) $key, $value, $locale)];
            }

            if ($lines === []) {
                continue;
            }
            $rows[] = ['label' => $labels[$path] ?? $key, 'lines' => $lines];
        }

        return $rows;
    }

    /** « Poste : Juge · du : 02/05/2026 · au : 06/05/2026 » : un élément de liste sur une ligne. */
    /**
     * @param  array<string, mixed>  $element
     * @param  array<string, string>  $labels
     */
    private function pairs(array $element, string $path, array $labels, string $locale): string
    {
        $parts = [];
        foreach ($element as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $parts[] = ($labels[$path.'.'.$key] ?? $key).($locale === 'fr' ? ' : ' : ': ').$this->format((string) $key, $value, $locale);
        }

        return implode(' · ', $parts);
    }

    /** @return list<string> */
    private function summary(string $path, mixed $value, string $locale): array
    {
        if ($path === 'inventory[].settings' && is_array($value) && $value !== []) {
            return [trans('export.inventory_settings', [
                'categories' => count($value['custom'] ?? []),
                'items' => count($value['itemCategories'] ?? []),
            ], $locale)];
        }
        if ($path === 'inventory[].last_inventory' && is_string($value) && $value !== '') {
            return [trans('export.inventory_text', ['chars' => mb_strlen($value)], $locale)];
        }

        return [];
    }

    private function format(string $key, mixed $value, string $locale): string
    {
        if (is_bool($value)) {
            return trans($value ? 'export.yes' : 'export.no', [], $locale);
        }
        $value = (string) $value;

        $translated = match ($key) {
            'status' => trans('export.statuses', [], $locale)[$value] ?? null,
            'title' => trans('mandates.offices', [], $locale)[$value] ?? null,
            'kingdom' => trans('export.kingdoms', [], $locale)[$value] ?? null,
            'type' => trans('export.activity_types', [], $locale)[$value] ?? null,
            'colour' => trans('export.colours', [], $locale)[$value] ?? null,
            'revocation_reason' => trans('export.revocation_reasons', [], $locale)[$value] ?? null,
            default => null,
        };
        if ($translated !== null) {
            return $translated;
        }
        // Seules les clés qui SONT des dates le deviennent : un pseudo ou un texte libre qui y ressemble reste tel quel.
        $isDate = str_ends_with($key, '_at') || str_ends_with($key, '_until') || str_ends_with($key, '_from') || in_array($key, ['at', 'day'], true);
        if ($isDate && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value)) {
            return $this->date(Carbon::parse($value)->setTimezone('Europe/Paris'), $locale);
        }
        if ($isDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $this->date(Carbon::createFromFormat('Y-m-d', $value), $locale);
        }

        return $value;
    }

    private function date(Carbon $date, string $locale): string
    {
        return $locale === 'fr' ? $date->format('d/m/Y') : $date->copy()->locale('en')->isoFormat('D MMMM YYYY');
    }
}
