<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Association noms d'un item ↔ référence de son icône chez Celsius.
 * L'URL CDN est construite à la volée par iconUrl() — aucune image stockée côté ODC.
 *
 * @property int $id
 * @property string $item_name
 * @property string|null $item_name_plural
 * @property string|null $name_en
 * @property string|null $name_en_plural
 * @property string $icon_ref
 */
class ItemIcon extends Model
{
    /** Adresse d'une icône sur le CDN Celsius Online ; « %s » = la référence (`icon_ref`). */
    public const CDN_URL_PATTERN = 'https://lesroyaumes.cdn.oxv.fr/images/items/item%s.png';

    /**
     * Forme d'une référence, sans ancre ni délimiteur (la page d'administration la rejoue en JavaScript) : un numéro
     * sans zéro en tête, avec variante éventuelle (`1089`, `1089_2`), OU un code qui commence par une lettre
     * (`PainDEpice`). Commencer par une lettre empêche qu'un code se confonde avec un numéro. Rien d'autre que des
     * lettres sans accent, des chiffres et le tiret bas : la référence finit dans une adresse écrite en BBCode.
     */
    public const ICON_REF_REGEX = '(?:[1-9][0-9]*(?:_[1-9][0-9]*)?|[A-Za-z][A-Za-z0-9_]*)';

    public const ICON_REF_MAX = 40;

    /** Les colonnes de noms, DANS L'ORDRE où une recherche les consulte : la première qui trouve gagne. */
    public const NAME_COLUMNS = ['item_name', 'item_name_plural', 'name_en', 'name_en_plural'];

    protected $guarded = ['id'];

    /**
     * Forme sous laquelle deux noms d'items se rapprochent : espaces superflus retirés, casse ignorée.
     * Faite en PHP et non par la collation de la base : MariaDB (prod) ignore la casse ET les accents,
     * SQLite (tests) ne les ignore pas, et le même nom doit se rapprocher partout de la même façon.
     * Les accents comptent : « Mais » et « Maïs » sont deux noms (la base, elle, refusera d'enregistrer
     * les deux — collation `utf8mb4_unicode_ci`).
     */
    public static function normalizeName(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    /**
     * Forme sous laquelle la base CONFOND deux noms : `normalizeName`, accents repliés en plus. L'index unique de
     * MariaDB (`utf8mb4_unicode_ci`) refuse « Mais » après « Maïs » : la règle « nom déjà pris » et l'import comparent
     * donc sous cette forme, pour refuser avec un message ce que la base refuserait en erreur, et rendre le même
     * verdict sur SQLite (tests). La recherche à l'export, elle, reste sur `normalizeName` : les accents y comptent.
     */
    public static function foldName(string $name): string
    {
        return Str::ascii(self::normalizeName($name));
    }

    /**
     * Recherche de la page d'administration et de l'API admin : le texte est cherché dans les quatre noms ET dans la
     * référence de l'icône. `%` et `_` sont pris à la lettre (échappés par `!`, lu de la même façon par MariaDB et SQLite).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeSearch(Builder $query, string $search): Builder
    {
        $search = trim($search);
        if ($search === '') {
            return $query;
        }
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';

        return $query->where(function (Builder $where) use ($like): void {
            foreach ([...self::NAME_COLUMNS, 'icon_ref'] as $column) {
                $where->orWhereRaw($where->getGrammar()->wrap($column)." like ? escape '!'", [$like]);
            }
        });
    }

    /** Vrai si la chaîne est une référence admise (forme et longueur). */
    public static function isIconRef(string $ref): bool
    {
        return strlen($ref) <= self::ICON_REF_MAX && preg_match('/^'.self::ICON_REF_REGEX.'$/D', $ref) === 1;
    }

    /**
     * Lit une adresse complète du CDN OU une référence seule, et rend la référence ; `null` si la forme n'est pas
     * admise. Seule fonction qui lit une adresse (import, page d'administration, API admin) : la partie commune
     * (base du CDN, `item`, `.png`) est retirée, jamais stockée. Une adresse d'un autre hôte, en `http://` ou
     * suivie d'un paramètre n'est pas une référence : elle est refusée.
     */
    public static function parseIconRef(string $input): ?string
    {
        $input = trim($input);
        [$prefix, $suffix] = explode('%s', self::CDN_URL_PATTERN);

        if (str_starts_with($input, $prefix) && str_ends_with($input, $suffix)) {
            $input = substr($input, strlen($prefix), -strlen($suffix));
        }

        return self::isIconRef($input) ? $input : null;
    }

    /**
     * Règle de validation du champ `icon_ref` (adresse ou référence), partagée par la page Blade et l'API admin.
     * La valeur à enregistrer est ensuite `parseIconRef()` de la valeur validée.
     *
     * @return array<int, mixed>
     */
    public static function iconRefRules(): array
    {
        // Un entier est admis (`50`) : c'est ce qu'envoyait l'ancien champ numérique.
        return ['required', function (string $attribute, mixed $value, \Closure $fail): void {
            if (! (is_string($value) || is_int($value)) || strlen((string) $value) > 200 || self::parseIconRef((string) $value) === null) {
                $fail(__('item_icons.icon_ref_invalid'));
            }
        }];
    }

    /**
     * Règles de forme des quatre noms d'un item (français et anglais, singulier et pluriel), partagées par la page
     * Blade et l'API admin. Un nom n'appartient qu'à UNE ligne, toutes langues confondues : sans cela « Kilos de
     * minerai de fer » pourrait désigner deux icônes. Dans chaque langue le pluriel est facultatif et diffère du
     * singulier ; un nom anglais identique à un nom français de la même ligne est refusé (le nom français répond déjà).
     *
     * @param  array<string, mixed>  $input  les champs de la requête
     * @param  self|null  $icon  la ligne corrigée (`null` à la création) : un champ absent de la requête garde sa valeur
     * @return array<string, array<int, mixed>>
     */
    public static function nameRules(array $input, ?self $icon = null): array
    {
        $sent = fn (string $column): bool => array_key_exists($column, $input);
        $effective = function (string $column) use ($input, $icon, $sent): ?string {
            $value = $sent($column) ? $input[$column] : $icon?->getAttribute($column);

            return is_string($value) && $value !== '' ? $value : null;
        };

        // « Déjà pris » se juge en PHP, sous la forme que la base confond (`foldName` : casse, espaces doubles, accents),
        // et non par un `where colonne = valeur` : le verdict ne dépend plus de la collation du moteur.
        $others = null;
        $taken = function (string $attribute, mixed $value, \Closure $fail) use ($icon, &$others): void {
            if (! is_string($value) || $value === '') {
                return;
            }
            if ($others === null) {
                $others = [];
                $rows = static::query()
                    ->when($icon, fn ($q) => $q->where('id', '!=', $icon->id))
                    ->get(self::NAME_COLUMNS);
                foreach ($rows as $row) {
                    foreach (self::NAME_COLUMNS as $column) {
                        $name = $row->getAttribute($column);
                        if (is_string($name) && $name !== '') {
                            $others[self::foldName($name)] = true;
                        }
                    }
                }
            }
            if (isset($others[self::foldName($value)])) {
                $fail(__('item_icons.name_taken'));
            }
        };

        $differsFrom = fn (array $others, string $message) => function (string $attribute, mixed $value, \Closure $fail) use ($others, $message): void {
            foreach ($others as $other) {
                if (is_string($value) && $other !== null && self::normalizeName($value) === self::normalizeName($other)) {
                    $fail(__($message));

                    return;
                }
            }
        };

        // Un singulier ne se compare au pluriel ENREGISTRÉ que si la requête n'envoie pas de pluriel : sinon l'erreur
        // se lit sur le pluriel, qui se compare toujours au singulier effectif.
        $stored = fn (string $column): ?string => $sent($column) ? null : $effective($column);
        $french = [$effective('item_name'), $effective('item_name_plural')];
        // Dans l'autre sens : un nom français corrigé ne peut pas rejoindre un nom anglais ENREGISTRÉ de la ligne
        // (si la requête envoie aussi le nom anglais, l'erreur se lit sur lui).
        $storedEnglish = [$stored('name_en'), $stored('name_en_plural')];

        return [
            'item_name' => [...($icon ? ['sometimes'] : []), 'required', 'string', 'max:150', $taken,
                $differsFrom([$stored('item_name_plural')], 'item_icons.plural_same'),
                $differsFrom($storedEnglish, 'item_icons.en_same_as_fr')],
            'item_name_plural' => ['nullable', 'string', 'max:150', $taken,
                $differsFrom([$effective('item_name')], 'item_icons.plural_same'),
                $differsFrom($storedEnglish, 'item_icons.en_same_as_fr')],
            'name_en' => ['nullable', 'string', 'max:150', $taken,
                $differsFrom([$stored('name_en_plural')], 'item_icons.plural_same'),
                $differsFrom($french, 'item_icons.en_same_as_fr')],
            'name_en_plural' => ['nullable', 'string', 'max:150', $taken,
                $differsFrom([$effective('name_en')], 'item_icons.plural_same'),
                $differsFrom($french, 'item_icons.en_same_as_fr')],
        ];
    }

    /** URL publique de l'icône sur le CDN Celsius. */
    public function iconUrl(): string
    {
        return sprintf(self::CDN_URL_PATTERN, $this->icon_ref);
    }

    /** Vrai si la référence n'est faite que de chiffres : la seule forme que `icons` (entiers) sait porter. */
    public function hasNumericRef(): bool
    {
        return ctype_digit($this->icon_ref);
    }
}
