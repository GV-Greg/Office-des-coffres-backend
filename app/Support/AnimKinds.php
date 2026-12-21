<?php

namespace App\Support;

use App\Models\AnimCarrouselCompetition;
use App\Models\AnimDecodeActivity;
use App\Models\AnimRewardsGrid;
use App\Services\CarrouselCompetitions;
use App\Services\DecodePasswordReset;
use App\Services\DecodeWorkflow;
use App\Services\RewardsGridPasswordReset;
use App\Services\RewardsGridWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Les activités du module Animation qui ont un cycle de vie commun : la clôture après 30 jours sans action (`anim:close-inactive`) et la purge
 * de ce qui n'a plus de compte (`anim:purge-closed`). Ajouter un genre d'activité = une ligne ici, pas une commande de plus.
 *
 * Chaque modèle porte ses durées en constantes (`INACTIVITY_DAYS`, `RETENTION_YEARS`) — jamais un `config/*.php`, absent du cache en prod
 * (incident du 04/10/2026) — et chaque service `lastActionAt()` et `closeNow()`. Ces durées sont des PROMESSES aux joueurs : les changer,
 * c'est d'abord changer le texte de la politique.
 *
 * `anonymous` dit si le genre a un mode SANS COMPTE (Décode le code, Grille des lots). Le Carrousel n'en a pas : il n'a ni liens, ni
 * réinitialisation de mot de passe, ni e-mail, et l'administrateur du site n'y a aucun geste.
 */
final class AnimKinds
{
    /**
     * `links` = le générateur de liens du genre (site des joueurs), `reset` = son service de réinitialisation du mot de passe (tous deux
     * nuls pour un genre sans mode sans compte), `report` = envoie-t-il un compte rendu complet à la clôture (Décode le code seulement :
     * la grille ne garde que ses lots).
     *
     * @return list<array{key: string, label: string, model: class-string<AnimDecodeActivity|AnimRewardsGrid|AnimCarrouselCompetition>, workflow: class-string, links: class-string|null, reset: class-string|null, report: bool, anonymous: bool}>
     */
    public static function all(): array
    {
        return [
            ['key' => 'decode', 'label' => 'Décode le code', 'model' => AnimDecodeActivity::class, 'workflow' => DecodeWorkflow::class, 'links' => DecodeLinks::class, 'reset' => DecodePasswordReset::class, 'report' => true, 'anonymous' => true],
            ['key' => 'rewards', 'label' => 'Grille des lots', 'model' => AnimRewardsGrid::class, 'workflow' => RewardsGridWorkflow::class, 'links' => RewardsGridLinks::class, 'reset' => RewardsGridPasswordReset::class, 'report' => false, 'anonymous' => true],
            ['key' => 'carrousel', 'label' => 'Carrousel', 'model' => AnimCarrouselCompetition::class, 'workflow' => CarrouselCompetitions::class, 'links' => null, 'reset' => null, 'report' => false, 'anonymous' => false],
        ];
    }

    /**
     * Les seuls genres qui ont un mode sans compte : ceux où l'administrateur du site a un recours (clore, retirer, lien de réinitialisation).
     *
     * @return list<array{key: string, label: string, model: class-string<AnimDecodeActivity|AnimRewardsGrid>, workflow: class-string, links: class-string, reset: class-string, report: bool, anonymous: bool}>
     */
    public static function anonymous(): array
    {
        /** @var list<array{key: string, label: string, model: class-string<AnimDecodeActivity|AnimRewardsGrid>, workflow: class-string, links: class-string, reset: class-string, report: bool, anonymous: bool}> $kinds */
        $kinds = array_values(array_filter(self::all(), fn (array $kind) => $kind['anonymous']));

        return $kinds;
    }

    /** @return array{key: string, label: string, model: class-string<AnimDecodeActivity|AnimRewardsGrid|AnimCarrouselCompetition>, workflow: class-string, links: class-string|null, reset: class-string|null, report: bool, anonymous: bool}|null */
    public static function find(string $key): ?array
    {
        foreach (self::all() as $kind) {
            if ($kind['key'] === $key) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * Ce que la purge peut prendre dans ce genre : des activités CLOSES depuis plus de `RETENTION_YEARS`, et que plus aucun compte ne
     * peut retirer.
     *  - Genre avec un mode sans compte : ses activités sans compte, jamais celles créées avec un compte.
     *  - Genre avec compte seulement (le Carrousel) : celles dont le personnage n'existe plus (le lien a été vidé à la suppression du
     *    compte). Tant que le Tenant a son compte, sa compétition n'est jamais purgée.
     *
     * @param  array{model: class-string<AnimDecodeActivity|AnimRewardsGrid|AnimCarrouselCompetition>, anonymous: bool}  $kind
     * @return Builder<AnimDecodeActivity>|Builder<AnimRewardsGrid>|Builder<AnimCarrouselCompetition>
     */
    public static function purgeable(array $kind): Builder
    {
        $model = $kind['model'];

        $query = $model::query()
            ->where('status', $model::CLOSED)
            ->where('closed_at', '<', Carbon::now()->subYears($model::RETENTION_YEARS));

        return $kind['anonymous'] ? $query->where('is_anonymous', true) : $query->whereNull('character_id');
    }

    /** Le type d'une activité d'après son modèle. */
    public static function of(AnimDecodeActivity|AnimRewardsGrid $activity): array
    {
        foreach (self::all() as $kind) {
            if ($activity instanceof $kind['model']) {
                return $kind;
            }
        }

        throw new \LogicException('Type d\'activité inconnu : '.$activity::class);
    }
}
