<?php

// Inventaires — messages de l'API (Greg, 11/11/2026). Envoyés en FR et EN par
// MandateApiErrors : le frontend affiche `messages[sa langue]`, il n'a aucune table code → texte.
return [
    'api' => [
        'city_not_authorized' => "Seul le maire en fonction gère les réglages d'inventaire de sa ville, et l'Office ne connaît pas de mandat de maire en cours pour ce personnage.",
        'province_not_authorized' => "Seul le commissaire au commerce en fonction gère les réglages et l'inventaire de sa province, et l'Office ne connaît pas ce poste pour ce personnage.",
        'province_not_reader' => "Seuls le commissaire au commerce et le dirigeant de la province consultent son inventaire, et l'Office ne connaît pas ce poste pour ce personnage.",
        'level_unknown' => "Ce niveau d'inventaire n'existe pas.",
        'version_conflict' => 'Ces réglages ont été modifiés ailleurs depuis votre dernière lecture : rechargez-les avant de les modifier.',
        'document_unknown_key' => 'Ces réglages contiennent une clé inconnue : « :key ».',
        'document_malformed' => 'Ces réglages sont mal formés à l\'endroit « :path ».',
        'document_too_many' => 'Trop d\'éléments à l\'endroit « :path » (au plus :max).',
        'document_too_large' => 'Ces réglages sont trop volumineux.',
        'inventory_empty' => "Le texte de l'inventaire est vide.",
        'inventory_too_large' => "Ce texte d'inventaire est trop volumineux.",
        'copy_source_not_found' => "Le personnage à copier n'existe pas sur votre compte.",
        'copy_same_character' => 'Choisissez un autre personnage que celui-ci : on ne copie pas un personnage sur lui-même.',
        'copy_source_empty' => 'Le personnage :source n\'a aucun réglage d\'inventaire à copier.',
        'registry_needs_confirmation' => 'Un inventaire existe déjà au registre pour le :date (:place). Il sera remplacé, pas effacé : l\'ancien reste conservé.',
        'registry_date_out_of_range' => 'Cette date est hors de la plage permise : du :min au :max.',
        'registry_before_mandate_locked' => 'Une inscription existe déjà à cette date, antérieure à votre prise de fonction. Elle ne peut pas être remplacée.',
        'copy_needs_confirmation' => ':target a déjà des réglages d\'inventaire : ils seront remplacés par ceux de :source. Confirmez pour continuer.',
        // Réserves du Bilan des stocks (16/12/2026) : textes validés par Greg au mot près.
        'reserve_province_not_authorized' => "Seul le commissaire au commerce en fonction gère les réserves de sa province, et l'Office ne connaît pas ce poste pour ce personnage.",
        'reserve_city_not_authorized' => "Seul le maire en fonction gère les réserves de sa ville, et l'Office ne connaît pas de mandat de maire en cours pour ce personnage.",
        'reserve_not_found' => "Cette réserve n'existe pas à ce niveau d'inventaire.",
        'reserve_version_conflict' => 'Cette réserve a été modifiée ailleurs depuis votre dernière lecture : rechargez la page avant de la modifier.',
        'reserve_too_many' => 'Trop de réserves à ce niveau (au plus :max).',
        'reserve_malformed' => "Donnez un nom à la réserve et au moins un article, avec une quantité entière d'au moins 1.",
        'registry_reserves_need_confirmation' => "Cet inventaire est déjà inscrit pour le :date (:place), avec d'autres réserves. L'inscription sera remplacée, pas effacée : l'ancienne reste conservée.",
    ],
];
