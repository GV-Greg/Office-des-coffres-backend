<?php

// Registre financier : refus que le joueur peut recevoir (français et anglais, mêmes clés).
return [
    'api' => [
        'finance_not_recorder' => 'Seul le bailli en poste inscrit un bilan au Registre financier.',
        'finance_not_reader' => 'Seuls le bailli et le dirigeant de la province consultent le Registre financier, et leurs prédécesseurs pour la période de leur mandat.',
        'finance_outside_term' => "Un bilan s'inscrit pour un jour de votre mandat, jusqu'à aujourd'hui.",
        'finance_malformed' => "Ce bilan n'a pas la forme attendue : recopiez toute la page et recommencez.",
        'finance_section_mismatch' => 'Un bilan dont une section ne tombe pas sur son total ne peut pas être inscrit.',
        'finance_needs_confirmation' => "Le bilan du :date est déjà inscrit au registre. Le vôtre le remplacera ; l'ancien reste conservé, mais n'est plus montré.",
    ],
];
