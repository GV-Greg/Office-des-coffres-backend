<?php

/*
|--------------------------------------------------------------------------
| « My data » export: PDF texts (summary) and closing explanations of the JSON (complete copy)
|--------------------------------------------------------------------------
| Same keys as lang/fr/export.php (see the explanation there).
*/

return [
    'subtitle' => 'Personal data summary',
    'generated' => 'Generated on: :date',
    'empty' => 'No data recorded.',
    'yes' => 'yes',
    'no' => 'no',
    'disclaimer' => 'Office des Coffres — unofficial community tool, not affiliated with Celsius Online / Renaissance Kingdoms — https://officedescoffres.creacube.be',
    'not_included_title' => 'Not included in this export',

    'sections' => [
        'account' => 'Account',
        'characters' => 'Characters',
    ],

    'summary_note' => 'This document is a summary: for each character it counts your declared offices, customs officer requests and customs activity, and shows whether an inventory is saved, without the detail. Your complete copy (JSON file) can be downloaded from your Profile.',

    'counters' => [
        'mandates' => 'Declared offices and office requests',
        'customs' => 'Customs officer requests',
        'customs_activity' => 'Customs activity (entries and reports)',
        'carrousel_competitions' => 'Carousel competitions',
        'inventory' => 'Inventory',
    ],
    'inventory_saved' => 'saved on :date',
    'inventory_saved_undated' => 'saved',
    'inventory_none' => 'not saved',
    'competition_open' => ':name (address: :slug) — :place — opened on :created',
    'competition_closed' => ':name (address: :slug) — :place — opened on :created, closed on :closed',

    'fields' => [
        'account.email' => 'Email',
        'account.email_verified_at' => 'Verified on',
        'account.created_at' => 'Registered on',
        'account.updated_at' => 'Modified on',
        'account.roles' => 'Roles',
        'account.last_seen_at' => 'Last visit',
        'account.deletion_notice_sent_at' => 'Deletion notice sent on',

        'characters[].residence.city' => 'City of residence',
        'characters[].residence.province' => 'Province',
        'characters[].residence.kingdom' => 'Kingdom',
    ],

    'kingdoms' => [
        'Kingdom of France' => 'Kingdom of France',
        'Holy Roman German Empire' => 'Holy Roman German Empire',
        'Kingdom of England' => 'Kingdom of England',
        'Kingdom of Scotland' => 'Kingdom of Scotland',
        'Corona de Aragón' => 'Corona de Aragón',
        'Corona de Castilla y León' => 'Corona de Castilla y León',
        'Regno delle Due Sicilie' => 'Regno delle Due Sicilie',
        'Reino de Portugal' => 'Reino de Portugal',
        'Ireland' => 'Ireland',
        'Serenissima Repubblica di Venezia' => 'Serenissima Repubblica di Venezia',
        'Kalmar Union' => 'Kalmar Union',
    ],

    'not_included' => [
        'browser_storage' => 'Your preferences (theme, language, consent) and your entries in the modules available without an account (Mine Balance, Watch) are stored in your browser only — they are not sent to our servers and therefore do not appear here.',
        'shared_data' => 'The settings, reserves and inventory of the city or province you manage (mayor, Trade Minister), and the births and food prices of the Birth Register and the reports of the Financial Register, are linked to the office and handed on to your successor: they do not appear here.',
        'credentials' => 'Your password (stored as a hash, non-reversible) and your login tokens are excluded from this export for your security.',
    ],
];
