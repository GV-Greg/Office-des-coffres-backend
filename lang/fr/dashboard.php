<?php

return [
    'title' => 'Tableau de bord',

    // Bandeau de stats
    'stat_users'              => 'Comptes',
    'stat_users_unverified'   => ':count non vérifié|:count non vérifiés',
    'stat_characters'         => 'Personnages',
    'stat_characters_pending' => ':count à valider',
    'stat_mandates'           => 'Mandats',
    'stat_mandates_pending'   => ':count en attente',
    'stat_economy'            => 'Économie',
    'stat_economy_reports'    => ':count relevé|:count relevés',
    'stat_economy_provinces'  => ':count province|:count provinces',
    'stat_economy_latest'     => 'dern. :date',
    'stat_animation'          => 'Animation',
    'stat_animation_secrets'  => ':count coffre|:count coffres',
    'stat_animation_grids'    => ':count grille|:count grilles',
    'stat_security'           => 'Sécurité',
    'stat_security_empty'     => '—',

    // Alertes
    'alert_expiring_title'   => 'Mandats expirant dans 7 jours',
    'alert_expiring_line'    => ':pseudo (:type — :lieu), le :expires',
    'alert_inactive_title'   => 'Activités proches de la fermeture automatique',
    'alert_inactive_line'    => '« :name » (org. :organizer) — :days j restant',

    // Fil d'activité récente
    'recent_title'       => 'Activité récente',
    'recent_period'      => ':days derniers jours',
    'recent_filter'      => 'Filtrer le journal par domaine',
    'recent_day'         => ':date, :count événement|:date, :count événements',
    'recent_today_empty' => 'Aucun événement aujourd\'hui.',
    'recent_truncated'   => 'Journal incomplet : plus de :limit lignes pour « :source » en :days jours ; les plus anciennes ne sont pas affichées.',

    // Filtre du journal
    'domain_all'       => 'Tout',
    'domain_accounts'  => 'Comptes',
    'domain_mandates'  => 'Mandats',
    'domain_economy'   => 'Économie',
    'domain_animation' => 'Animation',

    // Badge des lignes d'animation
    'badge_with_account'    => 'Avec compte',
    'badge_without_account' => 'Sans compte',

    // Sources du journal (nommées par le bandeau « Journal incomplet »)
    'source_users'              => 'Nouveaux comptes',
    'source_characters'         => 'Personnages créés',
    'source_mandate_requests'   => 'Demandes de mandat',
    'source_mandate_approvals'  => 'Mandats approuvés',
    'source_mandate_expiries'   => 'Mandats expirés',
    'source_mine_reports'       => 'Relevés de mines',
    'source_mine_prices'        => 'Prix des mines',
    'source_mine_price_changes' => 'Prix des mines corrigés',
    'source_stock_snapshots'    => 'Stocks inscrits',
    'source_births'             => 'Naissances déclarées',
    'source_withdrawn_births'   => 'Naissances retirées',
    'source_feed_prices'        => 'Prix du bétail enregistrés',
    'source_feed_price_changes' => 'Prix du bétail modifiés',
    'source_decode_created'     => 'Activités créées',
    'source_decode_launched'    => 'Activités lancées',
    'source_decode_closed'      => 'Activités clôturées',
    'source_secrets_found'      => 'Coffres percés',
    'source_grids_created'      => 'Grilles créées',
    'source_grids_drawn'        => 'Grilles tirées',
    'source_grids_closed'       => 'Grilles clôturées',
    'source_prizes_awarded'     => 'Lots attribués',

    // Événements du fil
    'event_user_created'       => 'Nouveau compte : :email',
    'event_character_created'  => 'Personnage créé : :pseudo',
    'event_mandate_pending'    => 'Demande de mandat : :pseudo (:type — :lieu)',
    'event_mandate_approved'   => 'Mandat approuvé : :pseudo (:type — :lieu)',
    'event_mandate_expired'    => 'Mandat expiré : :pseudo (:type — :lieu)',
    'event_mine_report'        => 'Relevé mines : :province par :pseudo',
    'event_mine_price'         => 'Prix mines mis à jour : :province par :pseudo',
    'event_mine_price_changed' => 'Prix des mines corrigés : :province par :pseudo',
    'event_stock_recorded'     => 'Stocks inscrits : :lieu par :pseudo',
    'event_stock_replaced'     => 'Stocks remplacés : :lieu par :pseudo',
    'event_birth_recorded'     => 'Naissance déclarée : :province par :pseudo',
    'event_birth_withdrawn'    => 'Naissance retirée : :province par :pseudo',
    'event_feed_price_recorded' => 'Prix du bétail enregistrés : :province par :pseudo',
    'event_feed_price_changed'  => 'Prix du bétail modifiés : :province par :pseudo',
    'event_activity_created'   => 'Activité créée : « :name » par :organizer',
    'event_activity_launched'  => 'Activité lancée : « :name »',
    'event_activity_closed'    => 'Activité clôturée : « :name »',
    'event_secret_found'       => 'Coffre percé : « :name » par :character',
    'event_grid_created'       => 'Grille créée : « :name » par :organizer',
    'event_grid_drawn'         => 'Grille tirée : « :name »',
    'event_grid_closed'        => 'Grille clôturée : « :name »',
    'event_grid_closed_undrawn' => 'Grille clôturée sans tirage : « :name »',
    'event_prize_awarded'      => 'Lot attribué : :prize → :winner (« :grid »)',

    // Divers
    'deleted_character' => 'personnage supprimé',
    'mandate_mayor'     => 'maire',
    'mandate_council'   => 'conseiller',

    // Sidebar
    'characters_nav' => 'Personnages',
];
