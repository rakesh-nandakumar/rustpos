<?php

namespace App\Support\Cheque;

/**
 * Every licensed bank in Sri Lanka, and where each one's cheque leaf wants its
 * date, payee, words and figures.
 *
 * The banks are the Central Bank's published list (as at 31.12.2025): 24
 * licensed commercial banks, which are the ones that clear cheques through
 * CITS, and 6 licensed specialised banks, listed so an account at one can be
 * kept, though they do not normally issue cheque books.
 *
 * Every leaf follows the CITS standard (7 x 3.5 inches, eight date boxes, three
 * lines for the words, one amount box), but each bank places those a few
 * millimetres differently - Union Bank's words sit a whole line lower. The
 * LAYOUTS below were measured off a specimen of each bank's leaf. A bank with
 * no specimen uses STANDARD, the middle of the ones measured.
 *
 * Banks do reprint their leaves, and printers feed differently, so these are a
 * starting point: an account keeps its own nudges on top of them
 * (App\Models\Cheques\ChequeAccount::layout()).
 *
 * All figures are millimetres from the leaf's top left corner:
 *  - date:   centre of the first box, the step to the next, centre height
 *  - payee:  where the line starts and ends, and the height of the rule
 *  - words:  start of line one, start of lines two and three, where they all
 *            end, and the height of the first and third rules
 *  - amount: left, top, right and bottom of the box
 *  - century: the leaf already has the "20" of the year printed in its boxes
 */
final class SriLankanBanks
{
    public const WIDTH = 177.8;

    public const HEIGHT = 88.9;

    /** An account at something this list does not know; its name is typed in. */
    public const OTHER = 'other';

    private const COMMERCIAL = 'Licensed commercial banks';

    private const SPECIALISED = 'Licensed specialised banks';

    /** key => [name, short name, clearing code, group] */
    private const BANKS = [
        'amana' => ['Amana Bank PLC', 'Amana Bank', '7463', self::COMMERCIAL],
        'boc' => ['Bank of Ceylon', 'BOC', '7010', self::COMMERCIAL],
        'bank_of_china' => ['Bank of China Ltd', 'Bank of China', '7700', self::COMMERCIAL],
        'cargills' => ['Cargills Bank PLC', 'Cargills Bank', '7481', self::COMMERCIAL],
        'citibank' => ['Citibank, N.A.', 'Citibank', '7047', self::COMMERCIAL],
        'commercial' => ['Commercial Bank of Ceylon PLC', 'Commercial Bank', '7056', self::COMMERCIAL],
        'deutsche' => ['Deutsche Bank AG', 'Deutsche Bank', '7205', self::COMMERCIAL],
        'dfcc' => ['DFCC Bank PLC', 'DFCC Bank', '7454', self::COMMERCIAL],
        'habib' => ['Habib Bank Ltd', 'Habib Bank', '7074', self::COMMERCIAL],
        'hnb' => ['Hatton National Bank PLC', 'HNB', '7083', self::COMMERCIAL],
        'indian_bank' => ['Indian Bank', 'Indian Bank', '7108', self::COMMERCIAL],
        'indian_overseas' => ['Indian Overseas Bank', 'Indian Overseas Bank', '7117', self::COMMERCIAL],
        'mcb' => ['MCB Bank Ltd', 'MCB Bank', '7269', self::COMMERCIAL],
        'ndb' => ['National Development Bank PLC', 'NDB Bank', '7214', self::COMMERCIAL],
        'ntb' => ['Nations Trust Bank PLC', 'Nations Trust Bank', '7162', self::COMMERCIAL],
        'pan_asia' => ['Pan Asia Banking Corporation PLC', 'Pan Asia Bank', '7311', self::COMMERCIAL],
        'peoples' => ["People's Bank", "People's Bank", '7135', self::COMMERCIAL],
        'public' => ['Public Bank Berhad', 'Public Bank', '7296', self::COMMERCIAL],
        'sampath' => ['Sampath Bank PLC', 'Sampath Bank', '7278', self::COMMERCIAL],
        'seylan' => ['Seylan Bank PLC', 'Seylan Bank', '7287', self::COMMERCIAL],
        'standard_chartered' => ['Standard Chartered Bank', 'Standard Chartered', '7038', self::COMMERCIAL],
        'sbi' => ['State Bank of India', 'State Bank of India', '7144', self::COMMERCIAL],
        'hsbc' => ['The Hongkong & Shanghai Banking Corporation Ltd', 'HSBC', '7092', self::COMMERCIAL],
        'union' => ['Union Bank of Colombo PLC', 'Union Bank', '7302', self::COMMERCIAL],

        'hdfc' => ['Housing Development Finance Corporation Bank of Sri Lanka', 'HDFC Bank', '7737', self::SPECIALISED],
        'nsb' => ['National Savings Bank', 'NSB', '7719', self::SPECIALISED],
        'rdb' => ['Pradeshiya Sanwardhana Bank', 'RDB', '7755', self::SPECIALISED],
        'sanasa' => ['SANASA Development Bank PLC', 'SDB Bank', '7728', self::SPECIALISED],
        'slsb' => ['Sri Lanka Savings Bank Ltd', 'Sri Lanka Savings Bank', null, self::SPECIALISED],
        'smib' => ['State Mortgage and Investment Bank', 'SMIB', '7764', self::SPECIALISED],
    ];

    /** [date x, step, y] [payee from, to, rule] [words from, from2, to, rule 1, rule 3] [box l, t, r, b] century */
    private const STANDARD = [[122.7, 6.36, 10.2], [12.5, 170.4, 26.0], [17.4, 7.5, 108.3, 36.2, 51.4], [118.4, 33.5, 170.5, 46.3], false];

    private const LAYOUTS = [
        'amana' => [[123.3, 6.34, 11.3], [12.1, 170.7, 26.7], [16.1, 7.4, 107.4, 37.3, 52.6], [118.7, 34.4, 170.9, 47.3], false],
        'boc' => [[122.4, 6.29, 9.9], [11.5, 170.0, 26.1], [17.4, 7.1, 109.1, 36.4, 51.4], [118.0, 33.1, 170.0, 46.0], true],
        'cargills' => [[123.0, 6.37, 10.3], [10.3, 170.6, 26.0], [14.3, 5.3, 108.7, 36.0, 51.4], [118.4, 33.6, 170.7, 46.3], true],
        'citibank' => [[122.7, 6.34, 10.8], [12.6, 170.4, 26.3], [16.9, 7.1, 108.3, 36.5, 51.8], [118.4, 34.0, 170.6, 46.7], true],
        'commercial' => [[122.4, 6.37, 10.1], [10.3, 170.4, 25.6], [14.6, 4.7, 109.4, 35.9, 51.1], [118.0, 33.1, 170.4, 45.9], true],
        'dfcc' => [[123.9, 6.39, 11.0], [13.6, 172.0, 26.7], [17.1, 7.9, 109.1, 37.0, 52.0], [119.4, 34.1, 172.1, 46.7], true],
        'hnb' => [[122.7, 6.34, 9.9], [11.1, 170.4, 25.6], [16.0, 6.6, 108.1, 35.8, 51.1], [118.1, 33.2, 170.6, 46.0], false],
        'hsbc' => [[123.9, 6.36, 10.1], [13.9, 171.9, 25.7], [23.6, 8.9, 109.6, 35.9, 51.1], [119.7, 33.1, 172.0, 45.7], true],
        'ndb' => [[122.4, 6.39, 9.4], [11.4, 170.1, 25.0], [17.1, 7.9, 108.1, 35.3, 50.3], [118.1, 32.4, 170.0, 45.1], true],
        'ntb' => [[122.6, 6.30, 11.0], [10.7, 170.0, 26.9], [13.9, 4.7, 107.0, 37.3, 52.1], [117.7, 34.4, 170.0, 47.1], true],
        'pan_asia' => [[123.4, 6.37, 9.1], [14.6, 171.7, 24.6], [14.6, 14.6, 110.3, 35.0, 50.4], [119.3, 32.1, 171.3, 45.0], true],
        'peoples' => [[122.3, 6.37, 10.1], [11.1, 170.3, 25.9], [17.4, 7.1, 108.9, 36.3, 51.6], [117.9, 33.6, 169.9, 46.1], false],
        'public' => [[121.9, 6.40, 7.6], [11.1, 169.9, 26.4], [17.1, 6.6, 107.3, 36.7, 51.9], [117.7, 34.6, 170.0, 47.0], false],
        'sampath' => [[123.3, 6.26, 10.9], [12.9, 170.7, 26.5], [16.9, 8.1, 108.9, 36.8, 51.6], [118.9, 34.1, 170.9, 46.8], true],
        'seylan' => [[122.6, 6.36, 9.0], [11.1, 170.7, 24.7], [16.1, 6.4, 108.0, 34.9, 50.3], [118.6, 32.3, 171.1, 45.1], true],
        'standard_chartered' => [[122.4, 6.35, 9.9], [11.7, 170.3, 25.6], [18.1, 6.7, 107.9, 35.9, 51.0], [117.9, 32.9, 170.6, 45.7], false],
        'union' => [[123.7, 6.20, 14.3], [15.3, 170.7, 31.1], [20.0, 11.1, 111.0, 42.6, 59.6], [119.7, 39.4, 170.6, 53.4], false],
    ];

    public static function exists(?string $key): bool
    {
        return $key === self::OTHER || isset(self::BANKS[$key ?? '']);
    }

    public static function name(string $key): string
    {
        return self::BANKS[$key][0] ?? 'Other bank';
    }

    public static function shortName(string $key): string
    {
        return self::BANKS[$key][1] ?? 'Other bank';
    }

    public static function code(string $key): ?string
    {
        return self::BANKS[$key][2] ?? null;
    }

    /** Whether this bank's own leaf was measured, rather than the standard used. */
    public static function isMeasured(string $key): bool
    {
        return isset(self::LAYOUTS[$key]);
    }

    /** @return array<int, string> */
    public static function keys(): array
    {
        return [...array_keys(self::BANKS), self::OTHER];
    }

    /**
     * Options grouped the way the Central Bank lists them.
     *
     * @return array<string, array<string, string>>
     */
    public static function groupedOptions(): array
    {
        $options = [];
        foreach (self::BANKS as $key => [$name, , $code, $group]) {
            $options[$group][$key] = $code === null ? $name : "{$name} ({$code})";
        }
        $options['Not listed'][self::OTHER] = 'Other bank (type its name)';

        return $options;
    }

    /** @return array{date: array{x: float, step: float, y: float}, payee: array{x: float, right: float, rule: float}, words: array{x: float, x2: float, right: float, rule: float, step: float}, amount: array{left: float, top: float, right: float, bottom: float}, century: bool} */
    public static function layout(string $key): array
    {
        [$date, $payee, $words, $amount, $century] = self::LAYOUTS[$key] ?? self::STANDARD;

        return [
            'date' => ['x' => $date[0], 'step' => $date[1], 'y' => $date[2]],
            'payee' => ['x' => $payee[0], 'right' => $payee[1], 'rule' => $payee[2]],
            'words' => ['x' => $words[0], 'x2' => $words[1], 'right' => $words[2], 'rule' => $words[3], 'step' => round(($words[4] - $words[3]) / 2, 3)],
            'amount' => ['left' => $amount[0], 'top' => $amount[1], 'right' => $amount[2], 'bottom' => $amount[3]],
            'century' => $century,
        ];
    }

    /**
     * The whole list in the shape the Write Cheque page reads.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function forBrowser(): array
    {
        $banks = [];
        foreach (self::keys() as $key) {
            $banks[$key] = [
                'name' => self::name($key),
                'short' => self::shortName($key),
                'code' => self::code($key),
                'measured' => self::isMeasured($key),
                'layout' => self::layout($key),
            ];
        }

        return $banks;
    }
}
