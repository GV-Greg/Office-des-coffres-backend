<?php

namespace App\Support;

use App\Exceptions\MandateRefusal;

/**
 * Forme d'un bilan financier d'un jour, tel que le navigateur l'a lu dans le collage (Bilan financier) : seul garde de forme
 * avant l'inscription au Registre financier. Le serveur ne reçoit jamais le texte collé ni les « Derniers événements » (noms de
 * personnages tiers) : il ne re-lit rien, il valide.
 *
 * Montants en CENTIMES entiers (signés) : aucune somme ni comparaison ne passe par un nombre à virgule.
 *
 * Seule règle de fond (Greg, 17/12/2026, échange module-finances `31`) : la somme des comptes d'une section tombe sur son total,
 * à un centime près ; sinon le collage est coupé et l'inscription est refusée. « Produits − charges = variation » n'est qu'une
 * alerte à l'écran, jamais un refus.
 *
 * @phpstan-type Account array{number: string, label: string, cents: int}
 * @phpstan-type Section array{accounts: list<Account>, total: int}
 * @phpstan-type Report array{lang: string, sections: array{products: Section, expenses: Section, fluctuations: Section}, treasury: int|null, livestock: array<string, int>|null, parser: int}
 */
final class FinanceReportDocument
{
    public const SECTIONS = ['products', 'expenses', 'fluctuations'];

    public const LANGS = ['fr', 'en'];

    public const MAX_ACCOUNTS = 30;

    public const MAX_LABEL = 60;

    public const MAX_NUMBER_DIGITS = 15;

    /** Garde-fou de taille : un milliard d'écus, en centimes. */
    public const MAX_CENTS = 100_000_000_000;

    public const MAX_HEADS = 1_000_000;

    /** Écart toléré entre la somme d'une section et son total (arrondis du jeu). */
    public const TOLERANCE_CENTS = 1;

    /**
     * Octets de clair au pire (UTF-8 à 4 octets par caractère), pour EncryptedColumnCapacityTest : doit rester sous ≈ 36 000
     * pour tenir dans le TEXT de `finance_reports.payload`.
     */
    public static function maxPlainBytes(): int
    {
        $account = self::MAX_LABEL * 4 + self::MAX_NUMBER_DIGITS + 80;
        $section = self::MAX_ACCOUNTS * $account + 60;

        return count(self::SECTIONS) * $section + count(Livestock::SPECIES) * 30 + 200;
    }

    /**
     * @return Report
     *
     * @throws MandateRefusal
     */
    public static function validate(mixed $report, string $field = 'report'): array
    {
        if (! is_array($report)) {
            self::malformed($field);
        }
        if (! in_array($report['lang'] ?? null, self::LANGS, true)) {
            self::malformed($field);
        }
        $parser = $report['parser'] ?? null;
        if (! is_int($parser) || $parser < 1) {
            self::malformed($field);
        }

        $sections = $report['sections'] ?? null;
        if (! is_array($sections) || array_diff(array_keys($sections), self::SECTIONS) !== []) {
            self::malformed($field);
        }
        $out = [];
        foreach (self::SECTIONS as $name) {
            $out[$name] = self::section($sections[$name] ?? null, $field);
        }

        $treasury = $report['treasury'] ?? null;
        if ($treasury !== null && ! self::isCents($treasury)) {
            self::malformed($field);
        }

        return [
            'lang' => $report['lang'],
            'sections' => $out,
            'treasury' => $treasury,
            'livestock' => self::livestock($report['livestock'] ?? null, $field),
            'parser' => $parser,
        ];
    }

    /**
     * Deux bilans disent-ils la même chose ? Tout compte, sauf la version du lecteur : un collage relu par un lecteur plus récent
     * qui donne les mêmes comptes est le même bilan.
     *
     * @param  Report  $a
     * @param  Report  $b
     */
    public static function same(array $a, array $b): bool
    {
        unset($a['parser'], $b['parser']);

        return self::canonical($a) === self::canonical($b);
    }

    /**
     * @return Section
     *
     * @throws MandateRefusal
     */
    private static function section(mixed $section, string $field): array
    {
        if (! is_array($section) || ! is_array($section['accounts'] ?? null) || ! array_is_list($section['accounts'])) {
            self::malformed($field);
        }
        if (count($section['accounts']) > self::MAX_ACCOUNTS) {
            self::malformed($field);
        }
        $total = $section['total'] ?? null;
        if (! self::isCents($total)) {
            self::malformed($field);
        }

        $accounts = [];
        $sum = 0;
        foreach ($section['accounts'] as $account) {
            $number = is_array($account) ? ($account['number'] ?? null) : null;
            $label = is_array($account) ? ($account['label'] ?? null) : null;
            $cents = is_array($account) ? ($account['cents'] ?? null) : null;
            if (! is_string($number) || preg_match('/^\d{1,'.self::MAX_NUMBER_DIGITS.'}$/', $number) !== 1) {
                self::malformed($field);
            }
            if (! is_string($label) || trim($label) === '' || mb_strlen(trim($label)) > self::MAX_LABEL) {
                self::malformed($field);
            }
            if (! self::isCents($cents)) {
                self::malformed($field);
            }
            $accounts[] = ['number' => $number, 'label' => trim($label), 'cents' => $cents];
            $sum += $cents;
        }

        if (abs($sum - $total) > self::TOLERANCE_CENTS) {
            throw MandateRefusal::make($field, 'finance.api.finance_section_mismatch');
        }

        return ['accounts' => $accounts, 'total' => $total];
    }

    /**
     * @return array<string, int>|null
     *
     * @throws MandateRefusal
     */
    private static function livestock(mixed $livestock, string $field): ?array
    {
        if ($livestock === null) {
            return null;
        }
        if (! is_array($livestock) || $livestock === [] || array_is_list($livestock)) {
            self::malformed($field);
        }

        $out = [];
        // Ordre du référentiel : deux cheptels égaux dans un autre ordre sont le même cheptel.
        foreach (array_keys(Livestock::SPECIES) as $species) {
            if (array_key_exists($species, $livestock)) {
                $heads = $livestock[$species];
                if (! is_int($heads) || $heads < 0 || $heads > self::MAX_HEADS) {
                    self::malformed($field);
                }
                $out[$species] = $heads;
            }
        }
        if (count($out) !== count($livestock)) {
            self::malformed($field);
        }

        return $out;
    }

    private static function isCents(mixed $value): bool
    {
        return is_int($value) && abs($value) <= self::MAX_CENTS;
    }

    /** @param  array<string, mixed>  $report */
    private static function canonical(array $report): string
    {
        return (string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function malformed(string $field): never
    {
        throw MandateRefusal::make($field, 'finance.api.finance_malformed');
    }
}
