<?php

/*
|--------------------------------------------------------------------------
| Export « mes données » : textes du PDF (résumé) et explications de fin du JSON (copie complète)
|--------------------------------------------------------------------------
| Le PDF (App\Services\AccountExportPdf) donne le compte en entier et, pour chaque personnage, un
| résumé en compteurs ; la copie complète est le JSON. `fields` : un libellé par chemin de clé du JSON
| (`[]` = un élément de liste) pour ce que le PDF imprime ; une clé du JSON que le PDF ne couvre ni par
| un libellé ni par une déclaration fait échouer AccountExportPdfParityTest. Le fichier anglais porte
| exactement les mêmes clés.
*/

return [
    'subtitle' => 'Résumé de vos données personnelles',
    'generated' => 'Généré le : :date',
    'empty' => 'Aucune donnée enregistrée.',
    'yes' => 'oui',
    'no' => 'non',
    'disclaimer' => 'Office des Coffres — outil communautaire non officiel, non affilié à Celsius Online / Renaissance Kingdoms — https://officedescoffres.creacube.be',
    'not_included_title' => 'Non inclus dans cet export',

    'sections' => [
        'account' => 'Compte',
        'characters' => 'Personnages',
    ],

    // La phrase du PDF (validée par Greg le 11/12/2026) : ce que ce document est, et où se trouve la copie complète.
    'summary_note' => 'Ce document est un résumé : pour chaque personnage, il compte vos postes déclarés, vos demandes de douanier et votre activité de douane, et indique si un inventaire est enregistré, sans en donner le détail. Votre copie complète (fichier JSON) se télécharge depuis votre Profil.',

    // Les compteurs de chaque personnage, par section du JSON.
    'counters' => [
        'mandates' => 'Postes déclarés et demandes de poste',
        'customs' => 'Demandes de douanier',
        'customs_activity' => 'Activité de douane (entrées et bilans)',
        'carrousel_competitions' => 'Compétitions du Carrousel',
        'inventory' => 'Inventaire',
    ],
    'inventory_saved' => 'enregistré le :date',
    'inventory_saved_undated' => 'enregistré',
    'inventory_none' => 'non enregistré',
    // Une compétition du Carrousel, en une ligne (seule section détaillée du PDF) : nom, adresse, lieu, dates. Jamais le décor.
    'competition_open' => ':name (adresse : :slug) — :place — ouverte le :created',
    'competition_closed' => ':name (adresse : :slug) — :place — ouverte le :created, close le :closed',

    'fields' => [
        'account.email' => 'Email',
        'account.email_verified_at' => 'Vérifié le',
        'account.created_at' => 'Inscrit le',
        'account.updated_at' => 'Modifié le',
        'account.roles' => 'Rôles',
        'account.last_seen_at' => 'Dernier passage',
        'account.deletion_notice_sent_at' => 'Préavis de suppression envoyé le',

        'characters[].residence.city' => 'Ville de résidence',
        'characters[].residence.province' => 'Province',
        'characters[].residence.kingdom' => 'Royaume',
    ],

    'kingdoms' => [
        'Kingdom of France' => 'Royaume de France',
        'Holy Roman German Empire' => 'Saint Empire Romain Germanique',
        'Kingdom of England' => 'Royaume d\'Angleterre',
        'Kingdom of Scotland' => 'Royaume d\'Écosse',
        'Corona de Aragón' => 'Couronne d\'Aragon',
        'Corona de Castilla y León' => 'Couronne de Castille et Léon',
        'Regno delle Due Sicilie' => 'Royaume des Deux-Siciles',
        'Reino de Portugal' => 'Royaume du Portugal',
        'Ireland' => 'Irlande',
        'Serenissima Repubblica di Venezia' => 'Sérénissime République de Venise',
        'Kalmar Union' => 'Union de Kalmar (Danemark, Finlande, Suède)',
    ],

    // Les trois explications de fin : source UNIQUE du PDF et du JSON (le JSON les porte en « français / anglais »).
    'not_included' => [
        'browser_storage' => 'Vos préférences (thème, langue, consentement) et vos saisies dans les modules accessibles sans compte (Bilan des mines, Guet) sont conservées dans votre navigateur uniquement — elles ne sont pas transmises à nos serveurs et n\'apparaissent donc pas ici.',
        'shared_data' => 'Les réglages, les réserves et l\'inventaire de la ville ou de la province que vous gérez (maire, commissaire au commerce), ainsi que les naissances et les prix de la nourriture du Livre des naissances et les bilans du Registre financier, sont rattachés au poste et transmis à votre successeur : ils n\'apparaissent pas ici.',
        'credentials' => 'Votre mot de passe (stocké sous forme hachée, non réversible) et vos jetons de connexion sont exclus de cet export pour votre sécurité.',
    ],
];
