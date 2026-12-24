<?php

namespace App\Services;

use App\Exceptions\MandateRefusal;
use App\Models\AnimActivityType;
use App\Models\AnimCarrouselCompetition;
use App\Models\Character;
use App\Models\City;
use App\Models\Province;
use App\Models\User;
use App\Support\AnimSlug;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * Le Carrousel — gestes du Tenant sur ses compétitions. SEUL écrivain de `anim_carrousel_competitions` ; le contrôleur ne valide que
 * la forme.
 *
 * 🔴 Autorisation PAR PROPRIÉTÉ : une compétition appartient au personnage qui l'a créée. Un refus de propriété est un 403 ; les autres
 * refus sont des 422 au contrat d'AnimApiErrors.
 *
 * Règles :
 *  - Toujours avec un compte et un personnage. Plusieurs compétitions ouvertes à la fois : la règle « une seule ouverte » de Décode le
 *    code et de la Grille des lots ne s'applique pas ici.
 *  - L'interrupteur `carrousel` éteint refuse la CRÉATION seulement : une compétition déjà créée reste lisible et gérable.
 *  - L'adresse ne change plus après la création. Une compétition close ne se modifie pas avant d'être rouverte.
 *  - Le Tenant peut toujours supprimer sa compétition, ouverte ou close.
 *  - Le lieu : un royaume, et au choix une province puis une ville ; les niveaux du dessus sont gardés avec celui qui est choisi.
 *  - Catégorie C : à la suppression du personnage ou du compte, `AccountDeletion` clôt les compétitions ouvertes (`closeForCharacters`),
 *    puis la base vide le lien. Une compétition sans personnage n'a plus de propriétaire : seule la purge la retire.
 */
class CarrouselCompetitions
{
    /**
     * Les types d'épreuve ouverts, dans l'ordre d'affichage. Carrousel éteint : aucun, même si un type est actif.
     *
     * @return list<string>
     */
    public function eventTypes(): array
    {
        $carrousel = AnimActivityType::where('key', 'carrousel')->where('is_active', true)->first();

        return $carrousel ? array_values($carrousel->children()->where('is_active', true)->pluck('key')->all()) : [];
    }

    /**
     * Le personnage du compte qui possède cette compétition.
     *
     * @throws MandateRefusal 403
     */
    public function ownerOf(User $user, AnimCarrouselCompetition $competition): Character
    {
        $owner = $competition->character_id
            ? $user->characters()->whereKey($competition->character_id)->first()
            : null;

        return $owner ?? throw MandateRefusal::make('competition', 'anim.api.competition_not_owner')->status(403);
    }

    /**
     * @param  array{slug: string, name: string, kingdom_id?: ?int, province_id?: ?int, city_id?: ?int, setting?: ?string}  $data
     *
     * @throws MandateRefusal
     */
    public function create(Character $host, array $data): AnimCarrouselCompetition
    {
        $type = AnimActivityType::where('key', 'carrousel')->first();
        if (! $type || ! $type->is_active) {
            throw MandateRefusal::make('type', 'anim.api.type_inactive');
        }

        $slug = $data['slug'];
        if (! AnimSlug::isValid($slug)) {
            throw MandateRefusal::make('slug', 'anim.api.slug_invalid', ['min' => AnimSlug::MIN, 'max' => AnimSlug::MAX]);
        }
        if (AnimSlug::taken($slug, AnimCarrouselCompetition::class)) {
            throw MandateRefusal::make('slug', 'anim.api.slug_taken');
        }

        try {
            return AnimCarrouselCompetition::create([
                'slug' => $slug,
                'name' => $data['name'],
                'character_id' => $host->id,
                'setting' => self::setting($data['setting'] ?? null),
                'status' => AnimCarrouselCompetition::OPEN,
            ] + $this->place($data));
        } catch (UniqueConstraintViolationException) {
            // Adresse prise entre la vérification et l'écriture.
            throw MandateRefusal::make('slug', 'anim.api.slug_taken');
        }
    }

    /**
     * Modifie le nom, le lieu ou le décor d'une compétition OUVERTE. Seules les clés présentes changent ; le lieu se donne en entier.
     *
     * @param  array{name?: string, kingdom_id?: ?int, province_id?: ?int, city_id?: ?int, setting?: ?string}  $data
     *
     * @throws MandateRefusal
     */
    public function update(Character $host, AnimCarrouselCompetition $competition, array $data): AnimCarrouselCompetition
    {
        $this->authorize($host, $competition);
        if ($competition->isClosed()) {
            throw MandateRefusal::make('competition', 'anim.api.competition_closed');
        }

        $changes = [];
        if (array_key_exists('name', $data)) {
            $changes['name'] = $data['name'];
        }
        if (array_key_exists('setting', $data)) {
            $changes['setting'] = self::setting($data['setting']);
        }
        if (array_key_exists('kingdom_id', $data) || array_key_exists('province_id', $data) || array_key_exists('city_id', $data)) {
            $changes += $this->place($data);
        }

        $competition->fill($changes)->save();

        return $competition->refresh();
    }

    /** @throws MandateRefusal */
    public function close(Character $host, AnimCarrouselCompetition $competition): AnimCarrouselCompetition
    {
        $this->authorize($host, $competition);
        if ($competition->isClosed()) {
            throw MandateRefusal::make('competition', 'anim.api.competition_closed');
        }

        return $this->closeNow($competition);
    }

    /** Clôture sans acteur : les 30 jours sans action (`anim:close-inactive`) ou la suppression du compte du Tenant. */
    public function closeNow(AnimCarrouselCompetition $competition): AnimCarrouselCompetition
    {
        if (! $competition->isClosed()) {
            $competition->forceFill(['status' => AnimCarrouselCompetition::CLOSED, 'closed_at' => Carbon::now()])->save();
        }

        return $competition->refresh();
    }

    /**
     * Rouvre une compétition close. La date de clôture est effacée (limite connue du journal d'administration : la ligne « clôturée »
     * d'avant disparaît avec elle). La réouverture relance l'horloge des 30 jours.
     *
     * @throws MandateRefusal
     */
    public function reopen(Character $host, AnimCarrouselCompetition $competition): AnimCarrouselCompetition
    {
        $this->authorize($host, $competition);
        if (! $competition->isClosed()) {
            throw MandateRefusal::make('competition', 'anim.api.competition_not_closed');
        }

        $competition->forceFill(['status' => AnimCarrouselCompetition::OPEN, 'closed_at' => null])->save();

        return $competition->refresh();
    }

    /**
     * Le Tenant supprime sa compétition, ouverte ou close : rien ne l'en empêche jamais (le texte de la politique le promet).
     *
     * @throws MandateRefusal
     */
    public function delete(Character $host, AnimCarrouselCompetition $competition): void
    {
        $this->authorize($host, $competition);

        $competition->delete();
    }

    /**
     * Clôt les compétitions encore ouvertes de ces personnages, juste avant leur suppression (`AccountDeletion`, dans sa transaction).
     * La base vide ensuite `character_id` (nullOnDelete) : sans ce passage, la compétition resterait ouverte et sans propriétaire.
     *
     * @param  iterable<int>  $characterIds
     */
    public function closeForCharacters(iterable $characterIds): void
    {
        $ids = collect($characterIds)->all();
        if ($ids === []) {
            return;
        }

        AnimCarrouselCompetition::query()
            ->whereIn('character_id', $ids)
            ->where('status', '!=', AnimCarrouselCompetition::CLOSED)
            ->each(fn (AnimCarrouselCompetition $competition) => $this->closeNow($competition));
    }

    /**
     * Dernière action connue : la plus récente de la création et de la dernière écriture (modification, réouverture). Les lots suivants
     * y ajouteront les dates des épreuves.
     */
    public function lastActionAt(AnimCarrouselCompetition $competition): Carbon
    {
        $dates = array_filter([$competition->updated_at, $competition->created_at]);

        return $dates === [] ? Carbon::now() : max($dates);
    }

    /** @throws MandateRefusal 403 */
    public function authorize(Character $host, AnimCarrouselCompetition $competition): void
    {
        if ($competition->character_id === null || $competition->character_id !== $host->id) {
            throw MandateRefusal::make('competition', 'anim.api.competition_not_owner')->status(403);
        }
    }

    /**
     * Le lieu, complété depuis le niveau le plus fin qui est donné : une ville donne sa province et son royaume, une province son
     * royaume. Un niveau du dessus donné en plus doit être le bon. Le royaume est le minimum.
     *
     * @param  array<string, mixed>  $data
     * @return array{kingdom_id: int, province_id: ?int, city_id: ?int}
     *
     * @throws MandateRefusal
     */
    private function place(array $data): array
    {
        $kingdomId = filled($data['kingdom_id'] ?? null) ? (int) $data['kingdom_id'] : null;
        $provinceId = filled($data['province_id'] ?? null) ? (int) $data['province_id'] : null;
        $cityId = filled($data['city_id'] ?? null) ? (int) $data['city_id'] : null;

        if ($cityId !== null) {
            $city = City::query()->find($cityId);
            if ($city === null || ($provinceId !== null && $provinceId !== (int) $city->province_id)) {
                throw MandateRefusal::make('place', 'anim.api.competition_place_mismatch');
            }
            $provinceId = (int) $city->province_id;
        }

        if ($provinceId !== null) {
            $province = Province::query()->find($provinceId);
            if ($province === null || ($kingdomId !== null && $kingdomId !== (int) $province->kingdom_id)) {
                throw MandateRefusal::make('place', 'anim.api.competition_place_mismatch');
            }
            $kingdomId = (int) $province->kingdom_id;
        }

        if ($kingdomId === null) {
            throw MandateRefusal::make('place', 'anim.api.competition_place_required');
        }

        return ['kingdom_id' => $kingdomId, 'province_id' => $provinceId, 'city_id' => $cityId];
    }

    /** Le décor : texte brut, fins de ligne unifiées, vide = aucun. */
    private static function setting(?string $setting): ?string
    {
        $setting = trim(str_replace(["\r\n", "\r"], "\n", (string) $setting));

        return $setting === '' ? null : $setting;
    }
}
