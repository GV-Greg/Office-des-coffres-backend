<?php

namespace App\Support;

use App\Exceptions\MandateRefusal;

/**
 * Forme d'une réserve du Bilan des stocks : un nom et des quantités par objet. Seul garde de forme, pour une réserve enregistrée comme pour
 * celles qu'un titulaire note en inscrivant un inventaire à une date passée.
 *
 * Le serveur ne compare RIEN au stock : il ne lit aucun inventaire. « Pas plus que le stock » se contrôle à l'écran (décision de Greg,
 * 16/12/2026). Un objet est reconnu par son nom, tel que le jeu l'écrit.
 *
 * @phpstan-type Reserve array{name: string, items: list<array{name: string, quantity: int}>}
 */
final class InventoryReserveDocument
{
    public const MAX_NAME = 60;

    public const MAX_ITEMS = 300;

    public const MAX_ITEM_NAME = 190;

    /** Garde-fou de taille, très au-dessus de ce que le jeu affiche. */
    public const MAX_QUANTITY = 1_000_000_000;

    /** Réserves actives par niveau, et réserves notées dans une inscription. */
    public const MAX_ACTIVE = 20;

    /** Réserves par niveau, désactivées comprises. */
    public const MAX_TOTAL = 200;

    /**
     * @return Reserve
     *
     * @throws MandateRefusal
     */
    public static function validate(mixed $name, mixed $items, string $field = 'reserve'): array
    {
        if (! is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > self::MAX_NAME) {
            self::malformed($field);
        }
        if (! is_array($items) || ! array_is_list($items) || $items === []) {
            self::malformed($field);
        }
        if (count($items) > self::MAX_ITEMS) {
            throw MandateRefusal::make($field, 'inventory.api.document_too_many', ['path' => 'items', 'max' => self::MAX_ITEMS]);
        }

        $out = [];
        foreach ($items as $item) {
            $itemName = is_array($item) ? ($item['name'] ?? null) : null;
            $quantity = is_array($item) ? ($item['quantity'] ?? null) : null;
            if (! is_string($itemName) || trim($itemName) === '' || mb_strlen(trim($itemName)) > self::MAX_ITEM_NAME) {
                self::malformed($field);
            }
            if (! is_int($quantity) || $quantity < 1 || $quantity > self::MAX_QUANTITY) {
                self::malformed($field);
            }
            $itemName = trim($itemName);
            // Le même objet deux fois : laquelle des deux quantités compte ? Refusé, jamais deviné.
            if (isset($out['='.$itemName])) {
                self::malformed($field);
            }
            $out['='.$itemName] = ['name' => $itemName, 'quantity' => $quantity];
        }

        return ['name' => trim($name), 'items' => array_values($out)];
    }

    /**
     * Les réserves notées avec une inscription à une date passée.
     *
     * @return list<Reserve>
     *
     * @throws MandateRefusal
     */
    public static function validateList(mixed $reserves, string $field = 'reserves'): array
    {
        if (! is_array($reserves) || ! array_is_list($reserves)) {
            self::malformed($field);
        }
        if (count($reserves) > self::MAX_ACTIVE) {
            throw MandateRefusal::make($field, 'inventory.api.reserve_too_many', ['max' => self::MAX_ACTIVE]);
        }

        return array_map(
            fn (mixed $reserve) => self::validate(is_array($reserve) ? ($reserve['name'] ?? null) : null, is_array($reserve) ? ($reserve['items'] ?? null) : null, $field),
            $reserves,
        );
    }

    /**
     * Deux listes de réserves disent-elles la même chose ? L'ordre des réserves et celui des objets ne comptent pas ; `null` (l'inscription
     * n'en dit rien) vaut une liste vide.
     *
     * @param  list<Reserve>|null  $a
     * @param  list<Reserve>|null  $b
     */
    public static function same(?array $a, ?array $b): bool
    {
        return self::canonical($a ?? []) === self::canonical($b ?? []);
    }

    /**
     * @param  list<Reserve>  $reserves
     * @return list<string>
     */
    private static function canonical(array $reserves): array
    {
        $lines = array_map(function (array $reserve) {
            $items = array_map(fn (array $item) => [$item['name'], $item['quantity']], $reserve['items']);
            sort($items);

            return (string) json_encode([$reserve['name'], $items], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }, $reserves);
        sort($lines);

        return $lines;
    }

    private static function malformed(string $field): never
    {
        throw MandateRefusal::make($field, 'inventory.api.reserve_malformed');
    }
}
