<?php

/*
|--------------------------------------------------------------------------
| Export « mes données » : textes du PDF (art. 15) et explications de fin du JSON (art. 20)
|--------------------------------------------------------------------------
| `fields` : UN libellé par chemin de clé du JSON (`[]` = un élément de liste). Le PDF est construit
| à partir de ces libellés (App\Services\AccountExportPdf) : une clé du JSON sans libellé ici fait
| échouer AccountExportPdfParityTest. Le fichier anglais porte exactement les mêmes clés.
*/

return [
    'subtitle' => 'Export de vos données personnelles',
    'generated' => 'Généré le : :date',
    'empty' => 'Aucune donnée enregistrée.',
    'yes' => 'oui',
    'no' => 'non',
    'disclaimer' => 'Office des Coffres — outil communautaire non officiel, non affilié à Celsius Online / Renaissance Kingdoms — https://officedescoffres.creacube.be',
    'not_included_title' => 'Non inclus dans cet export',

    'sections' => [
        'account' => 'Compte',
        'characters' => 'Personnages',
        'mandates' => 'Postes déclarés',
        'inventory' => 'Gestion des stocks',
        'customs_activity' => 'Activité du Registre de douane',
        'customs' => 'Douanier',
    ],

    'mandate_title' => [
        'mayor' => 'Maire de :city',
        'council' => 'Conseiller comtal — :province',
    ],

    'inventory_settings' => ':categories catégorie(s) personnalisée(s), :items objet(s) classé(s)',
    'inventory_text' => 'non reproduit dans ce document (:chars caractères)',

    'fields' => [
        'account.email' => 'Email',
        'account.email_verified_at' => 'Vérifié le',
        'account.created_at' => 'Inscrit le',
        'account.updated_at' => 'Modifié le',
        'account.roles' => 'Rôles',
        'account.last_seen_at' => 'Dernier passage',
        'account.deletion_notice_sent_at' => 'Préavis de suppression envoyé le',

        'characters[].pseudo' => 'Pseudo',
        'characters[].residence.city' => 'Ville de résidence',
        'characters[].residence.province' => 'Province',
        'characters[].residence.kingdom' => 'Royaume',
        'characters[].is_validated' => 'Validé',
        'characters[].pending_residence_change' => 'Changement de résidence en attente',
        'characters[].created_at' => 'Créé le',
        'characters[].updated_at' => 'Modifié le',

        'mandates[].level' => 'Niveau',
        'mandates[].place.city' => 'Ville',
        'mandates[].place.province' => 'Province',
        'mandates[].place.kingdom' => 'Royaume',
        'mandates[].title' => 'Poste actuel',
        'mandates[].started_at' => 'Début',
        'mandates[].valid_until' => 'Valable jusqu\'au',
        'mandates[].in_office_from' => 'En fonction depuis le',
        'mandates[].holds_until' => 'Fin effective',
        'mandates[].status' => 'Statut',
        'mandates[].announcement_url' => 'Annonce',
        'mandates[].decision_message' => 'Message de la décision',
        'mandates[].declared_started_at' => 'Début déclaré',
        'mandates[].decision_reason' => 'Motif de la décision',
        'mandates[].office_periods' => 'Périodes de poste',
        'mandates[].office_periods[].title' => 'Poste',
        'mandates[].office_periods[].started_at' => 'du',
        'mandates[].office_periods[].ended_at' => 'au',
        'mandates[].office_request.title' => 'Poste demandé',
        'mandates[].office_request.requested_at' => 'Demandé le',
        'mandates[].office_request' => 'Demande de poste',

        'inventory[].character' => 'Personnage',
        'inventory[].settings' => 'Réglages',
        'inventory[].last_inventory' => 'Texte du dernier inventaire',
        'inventory[].last_inventory_saved_at' => 'Dernier inventaire enregistré le',

        'customs_activity[].type' => 'Type',
        'customs_activity[].character' => 'Personnage',
        'customs_activity[].at' => 'Le',
        'customs_activity[].colour' => 'Couleur de la liste',
        'customs_activity[].day' => 'Jour du bilan',
        'customs_activity[].city' => 'Ville',
        'customs_activity[].sections' => 'Sections présentes',

        'customs[].character' => 'Personnage',
        'customs[].province' => 'Province',
        'customs[].city' => 'Ville',
        'customs[].status' => 'Statut',
        'customs[].requested_at' => 'Demandé le',
        'customs[].decision_level' => 'Niveau de la décision',
        'customs[].decided_at' => 'Décidé le',
        'customs[].in_office_from' => 'En fonction depuis le',
        'customs[].last_report_at' => 'Dernier bilan le',
        'customs[].revoked_at' => 'Retiré le',
        'customs[].revocation_reason' => 'Raison du retrait',
        'customs[].inactivity_notice_sent_at' => 'Avis d\'inactivité envoyé le',
    ],

    'statuses' => [
        'pending' => 'En attente',
        'elected' => 'Élu',
        'active' => 'En fonction',
        'extended' => 'En prolongation',
        'expired' => 'Expiré',
        'approved' => 'Validé',
        'rejected' => 'Refusé',
        'revoked' => 'Révoqué',
    ],

    'revocation_reasons' => [
        'self' => 'À sa demande',
        'primary' => 'Décision du titulaire du poste',
        'fallback' => 'Décision du remplaçant',
        'admin' => 'Décision de l\'administration',
        'inactivity' => 'Inactivité',
    ],

    'activity_types' => [
        'list_entry_added' => 'Entrée ajoutée à une liste',
        'report_entered' => 'Bilan saisi',
    ],

    'colours' => [
        'red' => 'Liste rouge',
        'green' => 'Liste verte',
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
        'browser_storage' => 'Vos préférences (thème, langue, consentement) et vos saisies dans les modules publics (Bilan des mines, Guet) sont conservées dans votre navigateur uniquement — elles ne sont pas transmises à nos serveurs et n\'apparaissent donc pas ici.',
        'shared_data' => 'Les réglages et l\'inventaire de la ville ou de la province que vous gérez (maire, commissaire au commerce), ainsi que les naissances et les prix de la nourriture du Livre des naissances, appartiennent à la collectivité, pas à vous : ils n\'apparaissent pas ici.',
        'credentials' => 'Votre mot de passe (stocké sous forme hachée, non réversible) et vos jetons de connexion sont exclus de cet export pour votre sécurité.',
    ],
];
