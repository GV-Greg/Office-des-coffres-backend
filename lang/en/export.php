<?php

/*
|--------------------------------------------------------------------------
| « My data » export: PDF texts (art. 15) and closing explanations of the JSON (art. 20)
|--------------------------------------------------------------------------
| Same keys as lang/fr/export.php (see the explanation there).
*/

return [
    'subtitle' => 'Personal data export',
    'generated' => 'Generated on: :date',
    'empty' => 'No data recorded.',
    'yes' => 'yes',
    'no' => 'no',
    'disclaimer' => 'Office des Coffres — unofficial community tool, not affiliated with Celsius Online / Renaissance Kingdoms — https://officedescoffres.creacube.be',
    'not_included_title' => 'Not included in this export',

    'sections' => [
        'account' => 'Account',
        'characters' => 'Characters',
        'mandates' => 'Declared positions',
        'inventory' => 'Stock management',
        'customs_activity' => 'Customs Register activity',
        'customs' => 'Customs officer',
    ],

    'mandate_title' => [
        'mayor' => 'Mayor of :city',
        'council' => 'County council — :province',
    ],

    'inventory_settings' => ':categories custom categor(ies), :items item(s) sorted',
    'inventory_text' => 'not reproduced in this document (:chars characters)',

    'fields' => [
        'account.email' => 'Email',
        'account.email_verified_at' => 'Verified on',
        'account.created_at' => 'Registered on',
        'account.updated_at' => 'Modified on',
        'account.roles' => 'Roles',
        'account.last_seen_at' => 'Last seen',
        'account.deletion_notice_sent_at' => 'Deletion notice sent on',

        'characters[].pseudo' => 'Pseudo',
        'characters[].residence.city' => 'City of residence',
        'characters[].residence.province' => 'Province',
        'characters[].residence.kingdom' => 'Kingdom',
        'characters[].is_validated' => 'Validated',
        'characters[].pending_residence_change' => 'Residence change pending',
        'characters[].created_at' => 'Created on',
        'characters[].updated_at' => 'Modified on',

        'mandates[].level' => 'Level',
        'mandates[].place.city' => 'City',
        'mandates[].place.province' => 'Province',
        'mandates[].place.kingdom' => 'Kingdom',
        'mandates[].title' => 'Current office',
        'mandates[].started_at' => 'Start',
        'mandates[].valid_until' => 'Valid until',
        'mandates[].in_office_from' => 'In office since',
        'mandates[].holds_until' => 'Effective end',
        'mandates[].status' => 'Status',
        'mandates[].announcement_url' => 'Announcement',
        'mandates[].decision_message' => 'Decision message',
        'mandates[].declared_started_at' => 'Declared start',
        'mandates[].decision_reason' => 'Decision reason',
        'mandates[].office_periods' => 'Office periods',
        'mandates[].office_periods[].title' => 'Office',
        'mandates[].office_periods[].started_at' => 'from',
        'mandates[].office_periods[].ended_at' => 'to',
        'mandates[].office_request.title' => 'Requested office',
        'mandates[].office_request.requested_at' => 'Requested on',
        'mandates[].office_request' => 'Office request',

        'inventory[].character' => 'Character',
        'inventory[].settings' => 'Settings',
        'inventory[].last_inventory' => 'Text of the last inventory',
        'inventory[].last_inventory_saved_at' => 'Last inventory saved on',

        'customs_activity[].type' => 'Type',
        'customs_activity[].character' => 'Character',
        'customs_activity[].at' => 'On',
        'customs_activity[].colour' => 'List colour',
        'customs_activity[].day' => 'Report day',
        'customs_activity[].city' => 'City',
        'customs_activity[].sections' => 'Sections present',

        'customs[].character' => 'Character',
        'customs[].province' => 'Province',
        'customs[].city' => 'City',
        'customs[].status' => 'Status',
        'customs[].requested_at' => 'Requested on',
        'customs[].decision_level' => 'Decision level',
        'customs[].decided_at' => 'Decided on',
        'customs[].in_office_from' => 'In office since',
        'customs[].last_report_at' => 'Last report on',
        'customs[].revoked_at' => 'Removed on',
        'customs[].revocation_reason' => 'Reason for removal',
        'customs[].inactivity_notice_sent_at' => 'Inactivity notice sent on',
    ],

    'statuses' => [
        'pending' => 'Pending',
        'elected' => 'Elected',
        'active' => 'Active',
        'extended' => 'Extended',
        'expired' => 'Expired',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'revoked' => 'Revoked',
    ],

    'revocation_reasons' => [
        'self' => 'At their own request',
        'primary' => 'Decision of the office holder',
        'fallback' => 'Decision of the deputy',
        'admin' => 'Decision of the administration',
        'inactivity' => 'Inactivity',
    ],

    'activity_types' => [
        'list_entry_added' => 'Entry added to a list',
        'report_entered' => 'Report entered',
    ],

    'colours' => [
        'red' => 'Red list',
        'green' => 'Green list',
    ],

    // Kingdom names are stored in English: same names, so that both files carry the same keys.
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
        'browser_storage' => 'Your preferences (theme, language, consent) and your entries in the public modules (Mine Balance, Watch) are stored in your browser only — they are not sent to our servers and therefore do not appear here.',
        'shared_data' => 'The settings and inventory of the city or province you manage (mayor, Trade Minister), and the births and food prices of the Birth Register, belong to the community, not to you: they do not appear here.',
        'credentials' => 'Your password (stored as a hash, non-reversible) and your login tokens are excluded from this export for your security.',
    ],
];
