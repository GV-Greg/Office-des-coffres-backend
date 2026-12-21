<?php

namespace App\Services;

use App\Models\AnimCarrouselCompetition;
use App\Models\Character;
use App\Models\CharacterInventoryReserve;
use App\Models\CharacterInventorySettings;
use App\Models\CouncilMandate;
use App\Models\CouncilOfficePeriod;
use App\Models\CustomsReport;
use App\Models\CustomsWatchlistEntry;
use App\Models\CustomsOfficer;
use App\Models\MayorMandate;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Construit le payload JSON de l'export art. 20 RGPD.
 *
 * Chaque section est une méthode privée : pour qu'un module ajoute la sienne,
 * il suffit d'ajouter une méthode ici — le contrôleur n'a pas à bouger.
 *
 */
class AccountExport
{
    public function build(User $user): array
    {
        $user->load([
            'roles',
            'characters.city.province.kingdom',
            'characters.mayorMandates.city.province.kingdom',
            'characters.councilMandates.province.kingdom',
            'characters.councilMandates.officePeriods.office',
            'characters.councilMandates.pendingOffice',
        ]);

        return [
            'format'       => 'office-des-coffres/account-export',
            'version'      => 1,
            'generated_at' => Carbon::now()->toIso8601ZuluString(),
            'service'      => [
                'name'       => 'Office des Coffres',
                'url'        => 'https://officedescoffres.creacube.be',
                'unofficial' => true,
            ],
            'account'      => $this->accountSection($user),
            'characters'   => $this->charactersSection($user),
            'mandates'     => $this->mandatesSection($user),
            'inventory'    => $this->inventorySection($user),
            'inventory_reserves' => $this->inventoryReservesSection($user),
            'customs_activity' => $this->customsActivitySection($user),
            'customs'      => $this->customsSection($user),
            'carrousel_competitions' => $this->carrouselCompetitionsSection($user),
            'not_included' => $this->notIncludedSection(),
        ];
    }

    /** Un instant en UTC (ISO 8601, suffixe Z), ou null. */
    private function instant(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toIso8601ZuluString();
    }

    /** Un jour (AAAA-MM-JJ), ou null. */
    private function day(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toDateString();
    }

    private function accountSection(User $user): array
    {
        return [
            'email'             => $user->email,
            'email_verified_at' => $user->email_verified_at?->toIso8601ZuluString(),
            'created_at'        => $user->created_at->toIso8601ZuluString(),
            'updated_at'        => $user->updated_at->toIso8601ZuluString(),
            'roles'             => $user->getRoleNames()->values()->all(),
            // Dernier passage connecté, et date du préavis de suppression ou du rappel de confirmation.
            'last_seen_at'            => $this->instant($user->last_seen_at),
            'deletion_notice_sent_at' => $this->instant($user->deletion_notice_sent_at),
        ];
    }

    private function charactersSection(User $user): array
    {
        return $user->characters->map(fn (Character $c) => [
            'pseudo'                   => $c->pseudo,
            'residence'                => [
                'city'     => $c->city?->city_name,
                'province' => $c->city?->province?->province_name,
                'kingdom'  => $c->city?->province?->kingdom?->kingdom_name,
            ],
            'is_validated'             => $c->is_validated,
            'pending_residence_change' => $c->pending_residence_change,
            'created_at'               => $c->created_at->toIso8601ZuluString(),
            'updated_at'               => $c->updated_at->toIso8601ZuluString(),
        ])->all();
    }

    private function mandatesSection(User $user): array
    {
        $mandates = [];

        foreach ($user->characters as $character) {
            foreach ($character->mayorMandates as $mandate) {
                $mandates[] = [
                    'character'        => $character->pseudo,
                    'level'            => 'mayor',
                    'place'            => [
                        'city'     => $mandate->city?->city_name,
                        'province' => $mandate->city?->province?->province_name,
                        'kingdom'  => $mandate->city?->province?->kingdom?->kingdom_name,
                    ],
                    'title'            => null,
                    'started_at'       => $mandate->started_at?->toDateString(),
                    'valid_until'      => $mandate->valid_until?->toIso8601ZuluString(),
                    'in_office_from'   => $mandate->in_office_from?->toIso8601ZuluString(),
                    'holds_until'      => $mandate->holds_until?->toIso8601ZuluString(),
                    'status'           => $mandate->effectiveStatus(),
                    'announcement_url' => $mandate->announcement_url,
                    'decision_message' => $mandate->decision_message,
                    'declared_started_at' => $this->day($mandate->declared_started_at),
                    'decision_reason'     => $mandate->decision_reason,
                ];
            }

            foreach ($character->councilMandates as $mandate) {
                // Poste détenu maintenant, attente du successeur comprise.
                $currentPeriod = $mandate->currentPeriod();

                $mandates[] = [
                    'character'        => $character->pseudo,
                    'level'            => 'council',
                    'place'            => [
                        'province' => $mandate->province?->province_name,
                        'kingdom'  => $mandate->province?->kingdom?->kingdom_name,
                    ],
                    'title'            => $currentPeriod?->office?->key,
                    'started_at'       => $mandate->started_at?->toDateString(),
                    'valid_until'      => $mandate->valid_until?->toIso8601ZuluString(),
                    'in_office_from'   => $mandate->in_office_from?->toIso8601ZuluString(),
                    'holds_until'      => $mandate->holds_until?->toIso8601ZuluString(),
                    'status'           => $mandate->effectiveStatus(),
                    'announcement_url' => $mandate->announcement_url,
                    'decision_message' => $mandate->decision_message,
                    'declared_started_at' => $this->day($mandate->declared_started_at),
                    'decision_reason'     => $mandate->decision_reason,
                    // Toutes les périodes de poste du mandat, passées comprises ; `title` reste le poste actuel.
                    'office_periods'      => $mandate->officePeriods
                        ->sortBy('started_at')
                        ->map(fn (CouncilOfficePeriod $period) => [
                            'title'      => $period->office?->key,
                            'started_at' => $this->instant($period->started_at),
                            'ended_at'   => $this->instant($period->ended_at),
                        ])
                        ->values()
                        ->all(),
                    // Demande en attente : `title` nul = demande de ne plus avoir de poste.
                    'office_request'      => $mandate->hasOfficeRequest() ? [
                        'title'        => $mandate->pendingOffice?->getAttribute('key'),
                        'requested_at' => $this->instant($mandate->office_requested_at),
                    ] : null,
                ];
            }
        }

        return $mandates;
    }

    /**
     * Réglages d'inventaire de chacun de ses personnages (catégories, assignations, options d'export, visibilité) et le
     * dernier inventaire collé, déchiffré — des données que le joueur a fournies (art. 20). Les réglages de ville et de
     * province, et l'historique des inventaires de la province, n'y sont PAS : donnée communautaire (catégorie C).
     *
     * @return list<array<string, mixed>>
     */
    private function inventorySection(User $user): array
    {
        $pseudos = $user->characters->pluck('pseudo', 'id');

        return CharacterInventorySettings::query()
            ->whereIn('character_id', $pseudos->keys())
            ->orderBy('character_id')
            ->get()
            ->map(fn (CharacterInventorySettings $row) => [
                'character'               => $pseudos[$row->character_id],
                'settings'                => $row->data ?: null,
                'last_inventory'          => $row->inventory,
                'last_inventory_saved_at' => $row->inventory_saved_at?->toIso8601ZuluString(),
            ])
            ->values()
            ->all();
    }

    /**
     * Les réserves de chacun de ses personnages, actives et désactivées, déchiffrées. Celles d'une ville ou d'une province n'y sont PAS :
     * donnée du poste (catégorie C).
     *
     * @return list<array<string, mixed>>
     */
    private function inventoryReservesSection(User $user): array
    {
        $pseudos = $user->characters->pluck('pseudo', 'id');

        $reserves = [];
        foreach (CharacterInventoryReserve::query()->whereIn('character_id', $pseudos->keys())->orderBy('character_id')->orderBy('id')->get() as $row) {
            $payload = $row->getAttribute('payload');
            $reserves[] = [
                'character'  => $pseudos[$row->getAttribute('character_id')],
                'name'       => $payload['name'],
                'items'      => $payload['items'],
                'active'     => $row->getAttribute('active'),
                'created_at' => $this->instant($row->getAttribute('created_at')),
                'updated_at' => $this->instant($row->getAttribute('updated_at')),
            ];
        }

        return $reserves;
    }

    /**
     * Statut de douanier de chacun de ses personnages (module Sécurité, brief §10) : demande, accès, dates, fin éventuelle. Le décideur
     * n'y est PAS nommé (un autre joueur) ; seul le niveau de la décision l'est.
     *
     * @return list<array<string, mixed>>
     */
    private function customsSection(User $user): array
    {
        $pseudos = $user->characters->pluck('pseudo', 'id');

        return CustomsOfficer::query()
            ->whereIn('character_id', $pseudos->keys())
            ->with('province.kingdom', 'city')
            ->orderBy('id')
            ->get()
            ->map(fn (CustomsOfficer $row) => [
                'character'       => $pseudos[$row->character_id],
                'province'        => $row->province?->province_name,
                'city'            => $row->city?->city_name,
                'status'          => $row->status,
                'requested_at'    => $row->created_at?->toIso8601ZuluString(),
                'decision_level'  => $row->decision_level,
                'decided_at'      => $row->decided_at?->toIso8601ZuluString(),
                'in_office_from'  => $row->in_office_from?->toIso8601ZuluString(),
                'last_report_at'  => $row->last_report_at?->toIso8601ZuluString(),
                'revoked_at'      => $row->revoked_at?->toIso8601ZuluString(),
                'revocation_reason' => $row->revocation_reason,
                'inactivity_notice_sent_at' => $this->instant($row->inactivity_notice_sent_at),
            ])
            ->values()
            ->all();
    }

    /**
     * Trace d'activité du Registre de douane, SANS CONTENU (décision de Greg, 22/11/2026 : « beaucoup trop de données » pour les bilans, pas de
     * contenu de liste non plus) : « une entrée a été ajoutée à une liste » (jour, couleur) et « un bilan a été saisi » (jour, ville, sections
     * présentes). Jamais un pseudo, une raison ni un texte de bilan. Tirée des lignes ENCORE PRÉSENTES : une entrée retirée ne laisse aucune trace.
     *
     * @return list<array<string, mixed>>
     */
    private function customsActivitySection(User $user): array
    {
        $ids = $user->characters->pluck('id');
        $pseudos = $user->characters->pluck('pseudo', 'id');

        $entries = CustomsWatchlistEntry::query()->whereIn('added_by_character_id', $ids)->get()->map(fn (CustomsWatchlistEntry $entry) => [
            'type'      => 'list_entry_added',
            'character' => $pseudos[$entry->added_by_character_id],
            'at'        => $entry->created_at->toIso8601ZuluString(),
            'colour'    => $entry->colour,
        ]);

        $reports = CustomsReport::query()->whereIn('character_id', $ids)->where('active', true)->with('city')->get()->map(fn (CustomsReport $report) => [
            'type'      => 'report_entered',
            'character' => $pseudos[$report->character_id],
            'at'        => $report->created_at->toIso8601ZuluString(),
            'day'       => $report->reported_on->toDateString(),
            'city'      => $report->city?->city_name,
            'sections'  => array_keys($report->payload['sections'] ?? []),
        ]);

        return $entries->concat($reports)->sortBy('at')->values()->all();
    }

    /**
     * Les compétitions du Carrousel que ses personnages organisent : nom, adresse, lieu (en noms), décor, dates, état. Ce que le joueur a
     * lui-même saisi (art. 20) ; l'adresse lui permet de retrouver la page partagée de chacune.
     *
     * @return list<array<string, mixed>>
     */
    private function carrouselCompetitionsSection(User $user): array
    {
        $pseudos = $user->characters->pluck('pseudo', 'id');

        return AnimCarrouselCompetition::query()
            ->whereIn('character_id', $pseudos->keys())
            ->with('kingdom', 'province', 'city')
            ->orderBy('id')
            ->get()
            ->map(fn (AnimCarrouselCompetition $row) => [
                'character'  => $pseudos[$row->character_id],
                'name'       => $row->name,
                'slug'       => $row->slug,
                'place'      => [
                    'city'     => $row->city?->city_name,
                    'province' => $row->province?->province_name,
                    'kingdom'  => $row->kingdom?->kingdom_name,
                ],
                'setting'    => $row->setting,
                'status'     => $row->status,
                'created_at' => $this->instant($row->created_at),
                'closed_at'  => $this->instant($row->closed_at),
            ])
            ->values()
            ->all();
    }

    /**
     * Les trois explications de fin, en « français / anglais ». Leurs textes vivent dans lang/{fr,en}/export.php : le PDF les imprime
     * depuis les mêmes fichiers (une seule source, AccountExportPdf).
     */
    private function notIncludedSection(): array
    {
        $fr = trans('export.not_included', [], 'fr');
        $en = trans('export.not_included', [], 'en');
        $section = [];

        foreach ($fr as $key => $text) {
            $section[$key] = $text.' / '.$en[$key];
        }

        return $section;
    }
}
