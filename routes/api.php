<?php

use App\Http\Controllers\Api\AdminCharacterController;
use App\Http\Controllers\Api\Anim\CarrouselCompetitionController;
use App\Http\Controllers\Api\Anim\DecodeActivityController;
use App\Http\Controllers\Api\Anim\DecodeAnonymousController;
use App\Http\Controllers\Api\Anim\RewardsAnonymousController;
use App\Http\Controllers\Api\Anim\RewardsGridController;
use App\Http\Controllers\Api\AnnouncementController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CharacterController;
use App\Http\Controllers\Api\CustomsController;
use App\Http\Controllers\Api\CustomsListController;
use App\Http\Controllers\Api\CustomsReportController;
use App\Http\Controllers\Api\FinanceController;
use App\Http\Controllers\Api\InventoryReserveController;
use App\Http\Controllers\Api\InventorySettingsController;
use App\Http\Controllers\Api\ItemIconController;
use App\Http\Controllers\Api\LivestockController;
use App\Http\Controllers\Api\MaintenanceBypassController;
use App\Http\Controllers\Api\MandateController;
use App\Http\Controllers\Api\MapController;
use App\Http\Controllers\Api\MinePriceController;
use App\Http\Controllers\Api\MineReportController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\ProvinceHistoryController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    Route::get('map', [MapController::class, 'index']);

    // Icônes des items — lecture publique.
    // ⚠️ Routes ajoutées : route:cache en prod.
    Route::get('item-icons', [ItemIconController::class, 'lookup']);

    // Annonce du site en cours (bandeau de l'accueil, 18/11/2026) — publique. ⚠️ Route ajoutée : route:cache en prod.
    Route::get('announcements/current', [AnnouncementController::class, 'current']);

    // Laissez-passer de maintenance par cookie (lot B CodeQL, 06/12/2026) : le site échange le secret tapé par l'administrateur contre le cookie
    // natif ; joignable pendant la maintenance ; 422 unique en cas de refus. ⚠️ Route ajoutée : route:cache en prod ; ligne dans probe-routes.txt.
    Route::post('maintenance/bypass', [MaintenanceBypassController::class, 'store'])
        ->middleware('throttle:maintenance-bypass');

    Route::prefix('auth')->group(function () {
        Route::post('register', [AuthController::class, 'register'])
            ->middleware('throttle:register');
        Route::post('login', [AuthController::class, 'login'])
            ->middleware('throttle:login');
        Route::post('refresh', [AuthController::class, 'refresh'])
            ->middleware('throttle:refresh');

        Route::post('resend-verification', [AuthController::class, 'resendVerification'])
            ->middleware('throttle:6,1');

        // « Mot de passe oublié » (24/11/2026) — ⚠️ routes ajoutées : route:cache en prod.
        Route::post('forgot-password', [PasswordResetController::class, 'forgot'])
            ->middleware('throttle:password-reset');
        Route::post('reset-password', [PasswordResetController::class, 'reset'])
            ->middleware('throttle:password-reset-confirm');

        Route::get('verify-email/{id}/{hash}', [AuthController::class, 'verifyEmail'])
            ->middleware('signed')
            ->name('verification.verify.api');

        // Confirmation du changement d'email : lien signé cliqué depuis l'email, sans jeton Passport.
        // ⚠️ Routes ajoutées : route:cache en prod.
        Route::get('account/email/verify/{id}/{hash}', [AuthController::class, 'confirmEmailChange'])
            ->where(['id' => '[0-9]+', 'hash' => '[a-f0-9]{40}'])
            ->middleware(['signed', 'throttle:6,1'])
            ->name('account.email.verify');

        Route::middleware('auth:api')->group(function () {
            Route::post('logout', [AuthController::class, 'logout']);
            Route::get('me', [AuthController::class, 'me']);
            // Suppression self-service (art. 17 RGPD) : toujours le compte du porteur du jeton,
            // jamais un id passé en paramètre.
            Route::delete('account', [AuthController::class, 'destroyAccount']);
            // Export art. 20 RGPD (portabilité) : toujours le compte du porteur du jeton.
            Route::get('account/export', [AuthController::class, 'exportAccount'])
                ->middleware('throttle:6,1');
            // Export art. 15 RGPD (accès, lisible par un humain) : format PDF via DOMPDF.
            Route::get('account/export/pdf', [AuthController::class, 'exportAccountPdf'])
                ->middleware('throttle:6,1');
            // Changement d'email : stocke le pending_email et envoie un lien de confirmation.
            Route::patch('account/email', [AuthController::class, 'updateEmail'])
                ->middleware('throttle:6,1');
            // Changement de mot de passe : révoque tous les tokens sauf le courant.
            Route::patch('account/password', [AuthController::class, 'updatePassword'])
                ->middleware('throttle:6,1');
        });
    });

    // Référentiel des postes titrés d'un conseil comtal : public, aucune donnée de compte.
    Route::get('council-offices', [MandateController::class, 'offices']);

    // Animation — lecture publique (types ouverts, page d'une activité par son SLUG, les deux modes).
    // 🔴 Aucun mot réservé (D14) : aucune route fixe ne voisine `{slug}` au même niveau. Tout ce qui n'est pas un slug vit
    // sous un préfixe à part (`decode-manage/{slug}/…`, `decode-slug`, `decode-email-confirm/…`).
    // ⚠️ Routes ajoutées : route:cache en prod.
    Route::get('anim/activity-types', [DecodeActivityController::class, 'types']);
    Route::get('anim/decode-activities/{slug}', [DecodeActivityController::class, 'show'])
        ->where('slug', '[a-z-]{1,60}');

    // Animation — mode SANS COMPTE (aucun jeton : le slug public + le mot de passe, dans le corps, prouvent l'auteur).
    Route::get('anim/decode-slug', [DecodeAnonymousController::class, 'slug'])->middleware('throttle:anim-slug');
    Route::post('anim/decode-manage', [DecodeAnonymousController::class, 'create'])->middleware('throttle:anim-create');
    Route::prefix('anim/decode-manage/{slug}')->where(['slug' => '[a-z-]{1,60}', 'secret' => '[0-9]+'])->group(function () {
        Route::middleware('throttle:anim-access')->group(function () {
            Route::post('open', [DecodeAnonymousController::class, 'open']);
            Route::post('secrets', [DecodeAnonymousController::class, 'generateSecret']);
            Route::post('secrets/{secret}/proposals', [DecodeAnonymousController::class, 'propose']);
            Route::post('close', [DecodeAnonymousController::class, 'close']);
            Route::post('export/rules', [DecodeAnonymousController::class, 'exportRules']);
            Route::post('export/results', [DecodeAnonymousController::class, 'exportResults']);
            Route::post('reset-complete', [DecodeAnonymousController::class, 'resetComplete']);
        });
        Route::post('reset-request', [DecodeAnonymousController::class, 'resetRequest'])->middleware('throttle:anim-reset');
    });
    // Lien signé de confirmation de l'adresse (D29), rappelé en JSON par la page /app/anim/decode/confirmer-email du site.
    Route::get('anim/decode-email-confirm/{slug}/{hash}', [DecodeAnonymousController::class, 'confirmEmail'])
        ->where(['slug' => '[a-z-]{1,60}', 'hash' => '[a-f0-9]{40}'])
        ->middleware('signed')
        ->name('anim.decode.email-confirm');

    // Grille des lots — mode SANS COMPTE. Lecture publique : accessible via show() depuis drawed.
    // ⚠️ Routes ajoutées : route:cache en prod.
    Route::get('anim/rewards-slug', [RewardsAnonymousController::class, 'slug'])->middleware('throttle:anim-slug');
    Route::post('anim/rewards-manage', [RewardsAnonymousController::class, 'create'])->middleware('throttle:anim-create');
    Route::prefix('anim/rewards-manage/{slug}')->where(['slug' => '[a-z-]{1,60}'])->group(function () {
        Route::middleware('throttle:anim-access')->group(function () {
            Route::post('open', [RewardsAnonymousController::class, 'open']);
            Route::post('lots', [RewardsAnonymousController::class, 'addLot']);
            Route::delete('lots/{lot}', [RewardsAnonymousController::class, 'removeLot'])->where('lot', '[0-9]+');
            Route::post('draw', [RewardsAnonymousController::class, 'draw']);
            Route::patch('lots/{lot}/assign', [RewardsAnonymousController::class, 'assign'])->where('lot', '[0-9]+');
            Route::patch('lots/{lot}/taken', [RewardsAnonymousController::class, 'markTaken'])->where('lot', '[0-9]+');
            Route::post('close', [RewardsAnonymousController::class, 'close']);
        });
        Route::post('reset-complete', [RewardsAnonymousController::class, 'resetComplete']);
    });
    Route::post('anim/rewards-manage/{slug}/reset-request', [RewardsAnonymousController::class, 'resetRequest'])
        ->where('slug', '[a-z-]{1,60}')
        ->middleware('throttle:anim-reset');
    Route::get('anim/rewards-email-confirm/{slug}/{hash}', [RewardsAnonymousController::class, 'confirmEmail'])
        ->where(['slug' => '[a-z-]{1,60}', 'hash' => '[a-f0-9]{40}'])
        ->middleware('signed')
        ->name('anim.rewards.email-confirm');
    // Lecture publique par slug (depuis drawed).
    Route::get('anim/rewards-grids/{slug}', [RewardsGridController::class, 'show'])
        ->where('slug', '[a-z-]{1,60}');

    // Le Carrousel — page partagée d'une compétition, par son adresse, sans compte. Aucun mode sans compte pour organiser.
    // ⚠️ Routes ajoutées : route:cache en prod.
    Route::get('anim/carrousel-competitions/{slug}', [CarrouselCompetitionController::class, 'show'])
        ->where('slug', '[a-z-]{1,60}');

    Route::middleware('auth:api')->group(function () {
        Route::get('characters', [CharacterController::class, 'index']);
        Route::post('characters', [CharacterController::class, 'store']);
        Route::patch('characters/{character}', [CharacterController::class, 'update']);

        // Mandats : toujours les personnages du porteur
        // du jeton, 404 pour ceux d'un autre compte.
        Route::get('mandates', [MandateController::class, 'index']);
        // « Ma province » : historique des postes de la province de résidence du personnage.
        Route::get('characters/{character}/province', [ProvinceHistoryController::class, 'show'])
            ->where('character', '[0-9]+');
        // Registre des mines : ce que le personnage peut faire maintenant, et dans quelle province.
        Route::get('characters/{character}/mine-registry', [MineReportController::class, 'access'])
            ->where('character', '[0-9]+');
        // Inventaires (11/11/2026) : réglages et texte collé aux trois
        // niveaux — personnage, ville (maire), province (commissaire au commerce ; le dirigeant lit). ⚠️ Routes ajoutées : route:cache en prod.
        Route::get('characters/{character}/inventory-scopes', [InventorySettingsController::class, 'scopes'])
            ->where('character', '[0-9]+');
        Route::get('characters/{character}/inventory-settings/{level}', [InventorySettingsController::class, 'show'])
            ->where(['character' => '[0-9]+', 'level' => 'personal|city|province']);
        Route::get('characters/{character}/inventory/province', [InventorySettingsController::class, 'provinceHistory'])
            ->where('character', '[0-9]+');
        // Registre des stocks de la VILLE (fil registre-stocks, 20/11/2026) : le maire en fonction lit et inscrit. ⚠️ Route ajoutée : route:cache en prod.
        Route::get('characters/{character}/inventory/city/registry', [InventorySettingsController::class, 'cityHistory'])
            ->where('character', '[0-9]+');
        Route::get('characters/{character}/inventory/{level}', [InventorySettingsController::class, 'textShow'])
            ->where(['character' => '[0-9]+', 'level' => 'personal|city']);
        // Réserves du Bilan des stocks (16/12/2026), aux trois niveaux. Aucune route de suppression : une réserve se désactive. ⚠️ Routes ajoutées : route:cache en prod.
        Route::get('characters/{character}/inventory-reserves/{level}', [InventoryReserveController::class, 'index'])
            ->where(['character' => '[0-9]+', 'level' => 'personal|city|province']);
        Route::middleware('throttle:30,1')->group(function () {
            Route::post('characters/{character}/inventory-reserves/{level}', [InventoryReserveController::class, 'store'])
                ->where(['character' => '[0-9]+', 'level' => 'personal|city|province']);
            Route::put('characters/{character}/inventory-reserves/{level}/{reserve}', [InventoryReserveController::class, 'update'])
                ->where(['character' => '[0-9]+', 'level' => 'personal|city|province', 'reserve' => '[0-9]+']);
            Route::put('characters/{character}/inventory-settings/{level}', [InventorySettingsController::class, 'update'])
                ->where(['character' => '[0-9]+', 'level' => 'personal|city|province']);
            Route::post('characters/{character}/inventory-settings/personal/copy', [InventorySettingsController::class, 'copy'])
                ->where('character', '[0-9]+');
            Route::put('characters/{character}/inventory/{level}', [InventorySettingsController::class, 'textPut'])
                ->where(['character' => '[0-9]+', 'level' => 'personal|city']);
            Route::post('characters/{character}/inventory/province', [InventorySettingsController::class, 'provinceRecord'])
                ->where('character', '[0-9]+');
            Route::post('characters/{character}/inventory/city/registry', [InventorySettingsController::class, 'cityRecord'])
                ->where('character', '[0-9]+');
        });
        // Registre des mines : lecture (PR 4) — commissaire aux mines, bailli, dirigeant.
        Route::get('characters/{character}/mine-registry/reports', [MineReportController::class, 'reports'])
            ->where('character', '[0-9]+');
        // Registre des mines — bilans de mandat passés (fil bilans-passes-mines) : le registre vu par UN mandat, en cours ou passé, lecture
        // seule, relevés fenêtrés pour un mandat passé. ⚠️ Route ajoutée : route:cache en prod.
        Route::get('characters/{character}/mine-registry/mandates/{mandate}', [MineReportController::class, 'mandate'])
            ->where(['character' => '[0-9]+', 'mandate' => '[0-9]+']);
        // Registre des mines, lot 2 — prix par période.
        // Pas de DELETE : un prix faux se corrige. ⚠️ Routes ajoutées : route:cache en prod.
        Route::get('provinces/{province}/mine-prices', [MinePriceController::class, 'index'])
            ->where('province', '[0-9]+');
        Route::get('provinces/{province}/mine-prices/current', [MinePriceController::class, 'current'])
            ->where('province', '[0-9]+');
        Route::middleware('throttle:10,1')->group(function () {
            Route::post('provinces/{province}/mine-prices', [MinePriceController::class, 'store'])
                ->where('province', '[0-9]+');
            Route::put('provinces/{province}/mine-prices/{price}', [MinePriceController::class, 'update'])
                ->where(['province' => '[0-9]+', 'price' => '[0-9]+']);
        });
        // Livre des naissances : tout passe par un personnage, la province vient de son poste. Pas de DELETE : un retrait date la
        // naissance, un prix faux se corrige. ⚠️ Routes ajoutées : route:cache en prod.
        Route::get('characters/{character}/livestock', [LivestockController::class, 'show'])
            ->where('character', '[0-9]+');
        Route::get('characters/{character}/livestock/mandates/{mandate}', [LivestockController::class, 'mandate'])
            ->where(['character' => '[0-9]+', 'mandate' => '[0-9]+']);
        Route::middleware('throttle:30,1')->group(function () {
            Route::post('characters/{character}/livestock/births', [LivestockController::class, 'storeBirth'])
                ->where('character', '[0-9]+');
            Route::post('characters/{character}/livestock/births/{birth}/withdraw', [LivestockController::class, 'withdrawBirth'])
                ->where(['character' => '[0-9]+', 'birth' => '[0-9]+']);
            Route::put('characters/{character}/livestock/species', [LivestockController::class, 'updateSpecies'])
                ->where('character', '[0-9]+');
            Route::post('characters/{character}/livestock/prices', [LivestockController::class, 'storePrice'])
                ->where('character', '[0-9]+');
            Route::put('characters/{character}/livestock/prices/{price}', [LivestockController::class, 'updatePrice'])
                ->where(['character' => '[0-9]+', 'price' => '[0-9]+']);
        });
        // Registre financier : tout passe par un personnage, la province vient de son poste de bailli. Pas de DELETE : un bilan
        // se remplace. ⚠️ Routes ajoutées : route:cache en prod.
        Route::get('characters/{character}/finance', [FinanceController::class, 'show'])
            ->where('character', '[0-9]+');
        Route::get('characters/{character}/finance/days/{date}', [FinanceController::class, 'day'])
            ->where(['character' => '[0-9]+', 'date' => '[0-9]{4}-[0-9]{2}-[0-9]{2}']);
        // Lecture du Registre financier (lot 2) : bailli et dirigeant ; un mandat passé, lecture seule et fenêtré. ⚠️ Routes ajoutées : route:cache en prod.
        Route::get('characters/{character}/finance/registry', [FinanceController::class, 'registry'])
            ->where('character', '[0-9]+');
        Route::get('characters/{character}/finance/registry/days/{date}', [FinanceController::class, 'registryDay'])
            ->where(['character' => '[0-9]+', 'date' => '[0-9]{4}-[0-9]{2}-[0-9]{2}']);
        Route::get('characters/{character}/finance/mandates/{mandate}', [FinanceController::class, 'mandate'])
            ->where(['character' => '[0-9]+', 'mandate' => '[0-9]+']);
        Route::middleware('throttle:30,1')->group(function () {
            Route::post('characters/{character}/finance/reports', [FinanceController::class, 'store'])
                ->where('character', '[0-9]+');
        });
        // Animation — Décode le code.
        // Autorisation par PROPRIÉTÉ (DecodeWorkflow), jamais par poste. ⚠️ Routes ajoutées : route:cache en prod.
        Route::get('characters/{character}/decode-activities', [DecodeActivityController::class, 'index'])
            ->where('character', '[0-9]+');
        Route::middleware('throttle:6,1')->group(function () {
            Route::post('characters/{character}/decode-activities', [DecodeActivityController::class, 'store'])
                ->where('character', '[0-9]+');
        });
        Route::prefix('decode-activities/{activity}')->where(['activity' => '[0-9]+', 'secret' => '[0-9]+'])->group(function () {
            Route::post('secrets', [DecodeActivityController::class, 'generateSecret']);
            Route::post('secrets/{secret}/proposals', [DecodeActivityController::class, 'propose']);
            Route::post('reopen', [DecodeActivityController::class, 'reopen']);
            Route::post('close', [DecodeActivityController::class, 'close']);
            Route::delete('', [DecodeActivityController::class, 'destroy']);
            Route::get('export/rules', [DecodeActivityController::class, 'exportRules']);
            Route::get('export/results', [DecodeActivityController::class, 'exportResults']);
        });

        // Animation — Grille des lots, mode PRIVÉ. Autorisation par PROPRIÉTÉ (RewardsGridWorkflow). ⚠️ Routes ajoutées : route:cache en prod.
        Route::get('characters/{character}/rewards-grids', [RewardsGridController::class, 'index'])
            ->where('character', '[0-9]+');
        Route::middleware('throttle:6,1')->group(function () {
            Route::post('characters/{character}/rewards-grids', [RewardsGridController::class, 'store'])
                ->where('character', '[0-9]+');
        });
        Route::prefix('rewards-grids/{grid}')->where(['grid' => '[0-9]+', 'lot' => '[0-9]+'])->group(function () {
            Route::post('lots', [RewardsGridController::class, 'addLot']);
            Route::delete('lots/{lot}', [RewardsGridController::class, 'removeLot']);
            Route::post('draw', [RewardsGridController::class, 'draw']);
            Route::patch('lots/{lot}/assign', [RewardsGridController::class, 'assign']);
            Route::patch('lots/{lot}/taken', [RewardsGridController::class, 'markTaken']);
            Route::post('reopen', [RewardsGridController::class, 'reopen']);
            Route::post('close', [RewardsGridController::class, 'close']);
            Route::delete('', [RewardsGridController::class, 'destroy']);
        });

        // Animation — le Carrousel : les compétitions du Tenant. Autorisation par PROPRIÉTÉ (CarrouselCompetitions).
        // ⚠️ Routes ajoutées : route:cache en prod.
        Route::get('anim/carrousel-slug', [CarrouselCompetitionController::class, 'slug'])->middleware('throttle:anim-slug');
        Route::get('anim/carrousel-event-types', [CarrouselCompetitionController::class, 'eventTypes']);
        Route::get('characters/{character}/carrousel-competitions', [CarrouselCompetitionController::class, 'index'])
            ->where('character', '[0-9]+');
        Route::middleware('throttle:6,1')->group(function () {
            Route::post('characters/{character}/carrousel-competitions', [CarrouselCompetitionController::class, 'store'])
                ->where('character', '[0-9]+');
        });
        Route::prefix('carrousel-competitions/{competition}')->where(['competition' => '[0-9]+'])->group(function () {
            Route::patch('', [CarrouselCompetitionController::class, 'update']);
            Route::post('close', [CarrouselCompetitionController::class, 'close']);
            Route::post('reopen', [CarrouselCompetitionController::class, 'reopen']);
            Route::delete('', [CarrouselCompetitionController::class, 'destroy']);
        });
        Route::middleware('throttle:6,1')->group(function () {
            Route::post('characters/{character}/mandates', [MandateController::class, 'store']);
            // Registre des mines — écriture (PR 1b) : toutes les règles dans App\Services\MineRegistry.
            Route::post('characters/{character}/mine-reports', [MineReportController::class, 'store']);
            Route::post('mandates/{level}/{id}/renew', [MandateController::class, 'renew'])
                ->where(['level' => 'mayor|council', 'id' => '[0-9]+']);
            Route::post('mandates/council/{id}/office', [MandateController::class, 'declareOffice'])
                ->where('id', '[0-9]+');
        });
        // Sécurité — douaniers (module « Salle des gardes »). Demande opt-in, validée par le trio.
        // ⚠️ Routes ajoutées : route:cache en prod ; une route protégée répond 401 sans jeton, jamais 404.
        Route::get('characters/{character}/customs', [CustomsController::class, 'show'])->where('character', '[0-9]+');
        // Registre de douane (PR 3-1) : bilans de défense et listes rouge/verte. Droits : App\Services\CustomsAccess. Noms `customs-reports` et
        // `customs-lists` : `customs` est pris par les douaniers (Greg, 22/11/2026). ⚠️ Routes ajoutées : route:cache en prod.
        Route::get('characters/{character}/customs-access', [CustomsReportController::class, 'access'])->where('character', '[0-9]+');
        Route::get('characters/{character}/customs-reports', [CustomsReportController::class, 'index'])->where('character', '[0-9]+');
        Route::get('characters/{character}/customs-lists', [CustomsListController::class, 'index'])->where('character', '[0-9]+');
        // Vue d'ensemble de la province (PR 5) : lecture seule, agrégée côté serveur. ⚠️ Route ajoutée : route:cache en prod.
        Route::get('characters/{character}/customs-province', [CustomsReportController::class, 'province'])->where('character', '[0-9]+')->middleware('throttle:30,1');
        // Relevé unique (PR 3-2) : couleurs des pseudos collés et dernier guet de la ville, SANS enregistrement. ⚠️ Route ajoutée : route:cache en prod.
        Route::post('characters/{character}/customs-preview', [CustomsReportController::class, 'preview'])->where('character', '[0-9]+')->middleware('throttle:30,1');
        Route::middleware('throttle:6,1')->group(function () {
            Route::post('characters/{character}/customs', [CustomsController::class, 'store'])->where('character', '[0-9]+');
            Route::delete('characters/{character}/customs', [CustomsController::class, 'destroy'])->where('character', '[0-9]+');
            Route::put('characters/{character}/customs/settings', [CustomsController::class, 'settings'])->where('character', '[0-9]+');
            Route::post('characters/{character}/customs-reports', [CustomsReportController::class, 'store'])->where('character', '[0-9]+');
            Route::post('characters/{character}/customs-lists', [CustomsListController::class, 'store'])->where('character', '[0-9]+');
            Route::put('characters/{character}/customs-lists/{entry}', [CustomsListController::class, 'update'])->where(['character' => '[0-9]+', 'entry' => '[0-9]+']);
            Route::delete('characters/{character}/customs-lists/{entry}', [CustomsListController::class, 'destroy'])->where(['character' => '[0-9]+', 'entry' => '[0-9]+']);
            Route::post('customs-officers/{id}/approve', [CustomsController::class, 'approve'])->where('id', '[0-9]+');
            Route::post('customs-officers/{id}/reject', [CustomsController::class, 'reject'])->where('id', '[0-9]+');
            Route::post('customs-officers/{id}/revoke', [CustomsController::class, 'revoke'])->where('id', '[0-9]+');
        });
        Route::delete('mandates/{level}/{id}', [MandateController::class, 'destroy'])
            ->where(['level' => 'mayor|council', 'id' => '[0-9]+']);

        // Correction du pseudo par l'admin (demande joueur en cas d'erreur à l'inscription).
        // ⚠️ Routes ajoutées : route:cache en prod.
        Route::middleware('role:admin')->group(function () {
            Route::patch('admin/characters/{character}/pseudo', [AdminCharacterController::class, 'updatePseudo'])
                ->where('character', '[0-9]+');

            // Icônes des items — CRUD admin.
            Route::get('admin/item-icons', [ItemIconController::class, 'index']);
            Route::post('admin/item-icons', [ItemIconController::class, 'store']);
            Route::put('admin/item-icons/{icon}', [ItemIconController::class, 'update'])
                ->where('icon', '[0-9]+');
            Route::delete('admin/item-icons/{icon}', [ItemIconController::class, 'destroy'])
                ->where('icon', '[0-9]+');
        });
    });

});
