<?php

namespace App\Services;

use App\Models\AnimCarrouselCompetition;

/**
 * Lecture d'une compétition du Carrousel : la page partagée ET l'écran du Tenant, une seule forme.
 *
 * Tout ce que porte la compétition est public dès sa création (nom, lieu, décor, état, dates). Le nom du Tenant se lit EN DIRECT sur
 * son personnage, jamais recopié : `organizer` est nul quand le lien a été vidé (compte ou personnage supprimé), et l'écran dit alors
 * une mention neutre.
 */
class CarrouselCompetitionReader
{
    /** @return array<string, mixed> */
    public function read(AnimCarrouselCompetition $competition): array
    {
        $competition->loadMissing(['character', 'kingdom', 'province', 'city']);

        return [
            'id' => $competition->id,
            'slug' => $competition->slug,
            'name' => $competition->name,
            'type' => 'carrousel',
            'status' => $competition->status,
            'organizer' => $competition->character?->pseudo,
            'place' => [
                'kingdom' => $competition->kingdom ? ['id' => $competition->kingdom->id, 'name' => $competition->kingdom->kingdom_name] : null,
                'province' => $competition->province ? ['id' => $competition->province->id, 'name' => $competition->province->province_name] : null,
                'city' => $competition->city ? ['id' => $competition->city->id, 'name' => $competition->city->city_name] : null,
            ],
            'setting' => $competition->setting,
            'created_at' => $competition->created_at?->toIso8601String(),
            'closed_at' => $competition->closed_at?->toIso8601String(),
        ];
    }
}
