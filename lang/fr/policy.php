<?php

// Politique de confidentialité — notification des modifications substantielles (/legal/privacy §10).
// `email` part chez le joueur : ses clés existent aussi dans lang/en/policy.php (PolicyNotifyTest).
// `command` est la sortie de `policy:notify`, en français seulement.
return [
    'email' => [
        'subject' => 'Modification de la politique de confidentialité',
        'greeting' => 'Bonjour,',
        'intro' => "La politique de confidentialité de l'Office des coffres a été modifiée le :date. Ce qui change :",
        'why' => "Vous recevez cet email parce qu'un compte de l'Office est enregistré à cette adresse. C'est une information légale, pas une lettre d'information : chaque modification substantielle de la politique est notifiée à tous les comptes.",
        'action' => 'Lire la politique',
        'salutation' => "Ludiquement,\nGregory pour l'Office des coffres",
    ],

    'command' => [
        'unknown' => 'Entrée « :id » absente de resources/policy/changelog.php.',
        'malformed' => "Entrée « :id » mal formée (champs : :fields) : rien n'est envoyé.",
        'not_substantial' => 'Entrée « :id » marquée non substantielle : rien à notifier.',
        'already_sent' => 'Entrée « :id » déjà envoyée le :date : elle ne part jamais deux fois.',
        'no_recipient' => "Aucun compte à l'email vérifié : rien n'est envoyé.",
        'ids_and_day' => 'Des identifiants et --day ensemble : choisissez l\'un ou l\'autre.',
        'bad_day' => 'Jour « :day » illisible (attendu : AAAA-MM-JJ).',
        'nothing_for_day' => 'Aucune entrée du journal datée du :day.',
        'skipped_not_substantial' => 'Entrée :id ignorée : non substantielle.',
        'skipped_already_sent' => 'Entrée :id ignorée : déjà envoyée le :date.',
        'nothing_to_send' => "Aucune entrée à envoyer : rien n'est envoyé.",
        'several_days' => 'Entrées de jours différents (:days) : un email ne regroupe qu\'un seul jour.',
        'already_today' => 'Un email de politique est déjà parti aujourd\'hui : un seul par jour. Relancez avec --again pour passer outre.',
        'summary' => 'Entrée :id (:date) : :summary',
        'recipients' => 'Destinataires (comptes à l\'email vérifié) : :count',
        'confirm' => "Envoyer maintenant ? L'envoi est irréversible.",
        'cancelled' => "Annulé : rien n'est envoyé.",
        'inconsistent_group' => 'Refusé : les entrées (:ids) n\'ont pas été servies aux mêmes comptes (l\'une d\'elles a été envoyée seule, ou un envoi a été interrompu). Les regrouper enverrait un email en double ou en oublierait. Terminez d\'abord chaque entrée à part, en la nommant : policy:notify <identifiant>.',
        'resume' => 'Reprise : :served compte(s) déjà servi(s), :reserved réservé(s) sans confirmation (envoi interrompu : non renvoyé(s), à vérifier), :pending à servir.',
        'partial' => 'Envoi partiel : :sent envoyé(s) à ce passage, :failures échec(s) — détail dans laravel.log. L\'entrée n\'est PAS marquée envoyée : relancez la même commande, seuls les comptes non servis recevront l\'email.',
        'done' => ':count email(s) envoyé(s).',
        'all_served' => 'Tous les comptes sont déjà servis : l\'entrée est marquée envoyée, rien n\'est renvoyé.',
    ],
];
