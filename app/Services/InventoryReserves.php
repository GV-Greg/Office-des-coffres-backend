<?php

namespace App\Services;

use App\Exceptions\InventoryAccessDenied;
use App\Exceptions\InventoryReserveConflict;
use App\Exceptions\InventoryReserveNotFound;
use App\Exceptions\MandateRefusal;
use App\Models\Character;
use App\Models\CharacterInventoryReserve;
use App\Models\City;
use App\Models\CityInventoryReserve;
use App\Models\Province;
use App\Models\ProvinceInventoryReserve;
use App\Support\InventoryReserveDocument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * SEUL écrivain des réserves du Bilan des stocks (16/12/2026), aux trois niveaux. Niveau, propriétaire et droits : ceux des réglages
 * d'inventaire (InventorySettings::owner), résolus depuis le poste tenu MAINTENANT ; le dirigeant lit, seul le commissaire au commerce écrit.
 *
 *  - Une réserve se crée, se modifie, se désactive, se réactive ; elle ne se supprime JAMAIS.
 *  - Écriture à version, par réserve : un client qui a lu la version N n'écrit que sur N (409 sinon, avec la liste à jour).
 *  - 🔴 Le serveur ne connaît PAS le stock : « pas plus que l'inventaire affiché » se contrôle à l'écran. Deux appareils qui créent chacun une
 *    réserve peuvent donc dépasser ensemble ; chaque réponse porte la liste entière, et l'écran le montre.
 *  - L'auteur n'est enregistré nulle part (politique §3).
 *
 * @phpstan-import-type Reserve from InventoryReserveDocument
 */
class InventoryReserves
{
    public function __construct(private readonly InventorySettings $settings) {}

    /**
     * Toutes les réserves du niveau, actives et désactivées, dans l'ordre de création.
     *
     * @return array{reserves: list<array{id: int, name: string, items: list<array{name: string, quantity: int}>, active: bool, version: int}>, can_write: bool}
     *
     * @throws InventoryAccessDenied
     */
    public function show(Character $character, string $level): array
    {
        $owner = $this->owner($character, $level, false);

        return $this->present($owner, $this->canWrite($character, $level));
    }

    /**
     * @return array{reserves: list<array<string, mixed>>, can_write: bool}
     *
     * @throws InventoryAccessDenied
     * @throws MandateRefusal
     */
    public function create(Character $character, string $level, mixed $name, mixed $items): array
    {
        $owner = $this->owner($character, $level, true);
        $reserve = InventoryReserveDocument::validate($name, $items);

        return DB::transaction(function () use ($owner, $reserve) {
            $this->lockOwner($owner);
            $this->assertRoom($owner, InventoryReserveDocument::MAX_TOTAL);
            $this->assertRoom($owner, InventoryReserveDocument::MAX_ACTIVE, activeOnly: true);
            $owner['model']::create([$owner['column'] => $owner['id'], 'payload' => $reserve, 'active' => true, 'version' => 1]);

            return $this->present($owner, true);
        });
    }

    /**
     * Modifie une réserve : nom, objets et état, en une écriture.
     *
     * @return array{reserves: list<array<string, mixed>>, can_write: bool}
     *
     * @throws InventoryAccessDenied
     * @throws InventoryReserveNotFound
     * @throws InventoryReserveConflict
     * @throws MandateRefusal
     */
    public function update(Character $character, string $level, int $id, mixed $name, mixed $items, bool $active, int $expectedVersion): array
    {
        $owner = $this->owner($character, $level, true);
        $reserve = InventoryReserveDocument::validate($name, $items);

        return DB::transaction(function () use ($owner, $id, $reserve, $active, $expectedVersion) {
            $this->lockOwner($owner);
            $row = $owner['model']::query()->where($owner['column'], $owner['id'])->lockForUpdate()->find($id)
                ?? throw new InventoryReserveNotFound;
            $version = (int) $row->getAttribute('version');
            if ($version !== $expectedVersion) {
                throw new InventoryReserveConflict($this->present($owner, true));
            }
            if ($active && ! $row->getAttribute('active')) {
                $this->assertRoom($owner, InventoryReserveDocument::MAX_ACTIVE, activeOnly: true);
            }
            $row->update(['payload' => $reserve, 'active' => $active, 'version' => $version + 1]);

            return $this->present($owner, true);
        });
    }

    /**
     * Les réserves ACTIVES d'un lieu, telles que le registre des stocks les copie avec une inscription du jour.
     *
     * @return list<Reserve>
     */
    public static function activeOf(City|Province $place): array
    {
        $query = $place instanceof City
            ? CityInventoryReserve::query()->where('city_id', $place->id)
            : ProvinceInventoryReserve::query()->where('province_id', $place->id);

        return $query->where('active', true)->orderBy('id')->get()
            ->map(fn (Model $row) => $row->getAttribute('payload'))
            ->values()
            ->all();
    }

    /**
     * Le propriétaire des réserves : celui des réglages du même niveau. Seul le message du refus change : il parle des réserves.
     *
     * @return array{model: class-string<Model>, owner: class-string<Model>, column: string, id: int}
     *
     * @throws InventoryAccessDenied
     */
    private function owner(Character $character, string $level, bool $write): array
    {
        try {
            $owner = $this->settings->owner($character, $level, $write);
        } catch (InventoryAccessDenied $denied) {
            throw new InventoryAccessDenied(match ($denied->key) {
                'inventory.api.city_not_authorized' => 'inventory.api.reserve_city_not_authorized',
                'inventory.api.province_not_authorized' => 'inventory.api.reserve_province_not_authorized',
                default => $denied->key,
            });
        }
        [$model, $parent] = match ($level) {
            'personal' => [CharacterInventoryReserve::class, Character::class],
            'city' => [CityInventoryReserve::class, City::class],
            default => [ProvinceInventoryReserve::class, Province::class],
        };

        return ['model' => $model, 'owner' => $parent, 'column' => $owner['column'], 'id' => $owner['id']];
    }

    private function canWrite(Character $character, string $level): bool
    {
        return ($this->settings->scopes($character)[$level]['can_write'] ?? false) === true;
    }

    /**
     * Les écritures d'un même propriétaire passent l'une après l'autre : sans ce verrou, deux créations simultanées franchiraient la borne.
     *
     * @param  array{model: class-string<Model>, owner: class-string<Model>, column: string, id: int}  $owner
     */
    private function lockOwner(array $owner): void
    {
        $owner['owner']::query()->whereKey($owner['id'])->lockForUpdate()->first(['id']);
    }

    /**
     * @param  array{model: class-string<Model>, owner: class-string<Model>, column: string, id: int}  $owner
     *
     * @throws MandateRefusal
     */
    private function assertRoom(array $owner, int $max, bool $activeOnly = false): void
    {
        $count = $owner['model']::query()->where($owner['column'], $owner['id'])
            ->when($activeOnly, fn ($query) => $query->where('active', true))
            ->count();
        if ($count >= $max) {
            throw MandateRefusal::make('reserve', 'inventory.api.reserve_too_many', ['max' => $max]);
        }
    }

    /**
     * @param  array{model: class-string<Model>, owner: class-string<Model>, column: string, id: int}  $owner
     * @return array{reserves: list<array{id: int, name: string, items: list<array{name: string, quantity: int}>, active: bool, version: int}>, can_write: bool}
     */
    private function present(array $owner, bool $canWrite): array
    {
        $reserves = $owner['model']::query()->where($owner['column'], $owner['id'])->orderBy('id')->get()
            ->map(fn (Model $row) => [
                'id' => $row->getAttribute('id'),
                'name' => $row->getAttribute('payload')['name'],
                'items' => $row->getAttribute('payload')['items'],
                'active' => $row->getAttribute('active'),
                'version' => $row->getAttribute('version'),
            ])
            ->values()
            ->all();

        return ['reserves' => $reserves, 'can_write' => $canWrite];
    }
}
