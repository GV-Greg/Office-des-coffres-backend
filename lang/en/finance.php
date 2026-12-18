<?php

// Financial Register: refusals a player may receive (French and English, same keys).
return [
    'api' => [
        'finance_not_recorder' => 'Only the Sheriff in office records a report in the Financial Register.',
        'finance_not_reader' => "Only the province's Sheriff and leader consult the Financial Register, and their predecessors for the period of their term.",
        'finance_outside_term' => 'A report is recorded for a day of your term, up to today.',
        'finance_malformed' => 'This report does not have the expected form: copy the whole page again and retry.',
        'finance_section_mismatch' => 'A report with a section that does not add up to its total cannot be recorded.',
        'finance_needs_confirmation' => 'The report for :date is already recorded in the register. Yours will replace it; the old one is kept, but no longer shown.',
    ],
];
