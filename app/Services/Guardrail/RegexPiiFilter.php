<?php
 
namespace App\Services\Guardrail;
 
class RegexPiiFilter

{

    private const STUDENT_FIELD = '(?:MSSV|MSHS|mã\h*(?:số\h*)?(?:học\h*sinh|sinh\h*viên)|student\h*(?:id|number))';

    private const FINANCIAL_FIELD = '(?:mã\h*(?:CQT|(?:của\h*)?cơ\h*quan\h*thuế|số\h*thuế)|MST|(?:số|mã)\h*hóa\h*đơn|tax\h*(?:code|id)|invoice\h*(?:no\.?|number|id))';

    private const LABELED_STUDENT_VALUE = '(?:(?:HS|SV)[-_]?[0-9]{6,8}|[0-9]{7})';

    private const LABELED_FINANCIAL_VALUE = '[A-Z0-9]+(?:[.\/-][A-Z0-9]+)*';

    private const SEVEN_DIGIT_NUMBER = '/(?<![\p{L}\p{M}\p{N}])[0-9]{7}(?![\p{L}\p{M}\p{N}])/u';

    private const FIELD_TRANSLATION = '(?:\h*\([^()]{1,32}\))?';

    /**

     * Patterns for Vietnamese PII detection.

     * Each pattern has: regex, replacement label, and description for logging.

     */

    private const PATTERNS = [

        'phone_vn' => [

            'pattern' => '/(?<!\d)(?:\+84|84|0)(?:3[2-9]|5[689]|7[06-9]|8[1-9]|9[0-9])[0-9]{7}(?!\d)/',

            'replacement' => '[SĐT]',

            'description' => 'Vietnamese phone number',

        ],

        'email' => [

            'pattern' => '/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Z|a-z]{2,}\b/',

            'replacement' => '[EMAIL]',

            'description' => 'Email address',

        ],

        'student_id' => [

            'pattern' => '/\b(?:HS|SV)[-_]?\d{6,8}\b/i',

            'replacement' => '[MÃ_HS]',

            'description' => 'Student ID (HS/SV + 6-8 digits)',

        ],

        'cccd_12' => [

            'pattern' => '/\b(?:CCCD|căn\s*cước(?:\s*công\s*dân)?|citizen\s*id|national\s*id)(?:\s+[A-Za-zÀ-ỹ]{1,10}){0,2}\s*(?:số\s*)?[:#]?\s*\K\d{12}\b/iu',

            'replacement' => '[CCCD]',

            'description' => '12-digit CCCD (Citizen ID)',

        ],

        'cmnd_9' => [

            'pattern' => '/\b(?:CMND|chứng\s*minh\s*nhân\s*dân)(?:\s+[A-Za-zÀ-ỹ]{1,10}){0,2}\s*(?:số\s*)?[:#]?\s*\K\d{9}\b/iu',

            'replacement' => '[CMND]',

            'description' => '9-digit CMND (old ID card)',

        ],

        'address_specific' => [

            // Do not treat ordinary phrases such as "tổ chức" or "khu vực" as an address.
            // A number alone is often normal school/work content ("câu số 12", "khối 12").
            // Detect an address only when it has an address label, a house-number + street part,
            // or an administrative-area qualifier.
            'pattern' => '/\b(?:(?:địa\s*chỉ\s*[:\-]?\s*)(?:số\s+)?\d{1,5}[A-Za-z]?(?:\s*(?:\/|-)\s*\d{1,5}[A-Za-z]?)?(?:\s*,?\s*(?:ngõ|ngách|hẻm|đường|phố)\s+[A-Za-zÀ-ỹ0-9][A-Za-zÀ-ỹ0-9\s.-]{2,})?|(?:số|ngõ|ngách|hẻm|lô)\s+\d{1,5}[A-Za-z]?(?:\s*(?:\/|-)\s*\d{1,5}[A-Za-z]?)?\s*,?\s+(?:ngõ|ngách|hẻm|đường|phố)\s+[A-Za-zÀ-ỹ0-9][A-Za-zÀ-ỹ0-9\s.-]{2,}|(?:tổ|khối|khu|lô|khu\s+phố)\s+\d{1,3}\s*,?\s*(?:ấp|phường|xã|quận|huyện|tỉnh|thành\s+phố)\s+(?:[A-Za-zÀ-ỹ0-9.-]+(?:\s+[A-Za-zÀ-ỹ0-9.-]+){0,3})|(?:khu\s+dân\s+cư|khu\s+tái\s+định\s+cư)\s+(?:[A-Za-zÀ-ỹ0-9.-]+(?:\s+[A-Za-zÀ-ỹ0-9.-]+){0,3})\s*,?\s*(?:ấp|phường|xã|quận|huyện|tỉnh|thành\s+phố)\s+(?:[A-Za-zÀ-ỹ0-9.-]+(?:\s+[A-Za-zÀ-ỹ0-9.-]+){0,3}))/iu',

            'replacement' => '[ĐỊA_CHỈ]',

            'description' => 'Specific Vietnamese address pattern',

        ],

        'bank_account' => [

            'pattern' => '/\b(?:STK|số\s*tài\s*khoản|tài\s*khoản(?:\s*ngân\s*hàng)?|bank\s*account|account\s*(?:no\.?|number))\s*(?:số\s*)?[:#]?\s*\K\d{9,19}\b/iu',

            'replacement' => '[SỐ_TK]',

            'description' => 'Bank account number (12-19 digits)',

        ],

        'passport' => [

            'pattern' => '/\b(?:hộ\s*chiếu|passport)\s*(?:số\s*)?[:#]?\s*\K[A-Z]{1,2}\d{7,8}\b/iu',

            'replacement' => '[HỘ_CHIẾU]',

            'description' => 'Vietnamese passport format',

        ],

        'license_plate' => [

            'pattern' => '/\b(?:biển(?:\s*số)?|xe|license\s*plate)\s*(?:số\s*)?[:#]?\s*\K\d{2}[A-Z]?\-\d{4,5}\b/iu',

            'replacement' => '[BIỂN_SỐ]',

            'description' => 'Vietnamese license plate',

        ],

    ];
 
    /** @var array<int, string> domain đã lowercase, không dấu @ */

    private readonly array $emailDomainWhitelist;
 
    /** @param array<int, string>|null $emailDomainWhitelist */
    public function __construct(?array $emailDomainWhitelist = null)

    {

        if ($emailDomainWhitelist !== null) {

            $this->emailDomainWhitelist = array_map('strtolower', $emailDomainWhitelist);
 
            return;

        }
 
        $raw = (string) config('pii.email_domain_whitelist', 'lsts.edu.vn');
 
        $this->emailDomainWhitelist = array_values(array_filter(array_map(

            fn (string $d) => strtolower(trim($d)),

            explode(',', $raw),

        )));

    }
 
    /**

     * Filter PII from text using regex patterns.

     *

     * @param  string  $text  Input text to filter

     * @param  array  $options  Options: 'replace' (bool), 'detect_only' (bool)

     * @return array ['filtered' => string, 'detected' => array, 'has_pii' => bool]

     */

    public function filter(string $text, array $options = []): array

    {

        $replace = $options['replace'] ?? true;

        $detectOnly = $options['detect_only'] ?? false;
 
        $filtered = $text;

        $detected = [];

        $seenOrigins = [];

        $studentIdentifierRisks = $this->studentIdentifierRisks($text);
        $redactByOffset = $replace && ! $detectOnly && $studentIdentifierRisks !== [];
        $redactions = [];
 
        foreach (self::PATTERNS as $key => $config) {

            $matches = [];

            $matchCount = preg_match_all($config['pattern'], $text, $matches, PREG_OFFSET_CAPTURE);
 
            if (! $matchCount) {

                continue;

            }
 
            foreach ($matches[0] as [$match, $offset]) {

                if ($redactByOffset && ($key !== 'email' || ! $this->isWhitelistedEmail($match))) {
                    $redactions[] = [$offset, strlen($match), $config['replacement']];
                }

                if (isset($seenOrigins[$match])) {

                    continue;

                }
 
                // Email nội bộ trường đặt theo chức vụ (vd hr@lsts.edu.vn) → không tính là PII.

                if ($key === 'email' && $this->isWhitelistedEmail($match)) {

                    continue;

                }
 
                $seenOrigins[$match] = true;

                $detected[] = [

                    'type' => $key,

                    'description' => $config['description'],

                    'original' => $match,

                    'replacement' => $config['replacement'],

                ];

            }
 
            if (! $replace || $detectOnly || $redactByOffset) {

                continue;

            }
 
            if ($key === 'email') {

                $filtered = preg_replace_callback(

                    $config['pattern'],

                    fn (array $m) => $this->isWhitelistedEmail($m[0]) ? $m[0] : $config['replacement'],

                    $filtered,

                );
 
                continue;

            }
 
            $filtered = preg_replace($config['pattern'], $config['replacement'], $filtered);

        }

        foreach ($studentIdentifierRisks as $type => $matches) {
            if ($redactByOffset) {
                foreach ($matches as $offset => $identifier) {
                    $redactions[] = [$offset, strlen($identifier), '[MÃ_HS]'];
                }
            }
            $detected[] = [
                'type' => $type,
                'description' => $type === 'student_id_batch'
                    ? 'Batch of ten or more seven-digit student identifiers'
                    : 'Seven-digit student identifier in student-record context',
                'original' => implode(', ', array_slice(array_unique($matches), 0, 10)),
                'replacement' => '[MÃ_HS]',
            ];
        }

        if ($redactByOffset) {
            $filtered = $this->redactSpans($text, $redactions);
        }

        return [

            'filtered' => $filtered,

            'detected' => $detected,

            'has_pii' => ! empty($detected),

        ];

    }
 
    /**

     * Quick check if text contains any PII (for early exit).

     */

    public function hasPii(string $text): bool

    {

        foreach (self::PATTERNS as $key => $config) {

            if (! preg_match_all($config['pattern'], $text, $matches)) {

                continue;

            }
 
            if ($key !== 'email') {

                return true;

            }
 
            foreach ($matches[0] as $match) {

                if (! $this->isWhitelistedEmail($match)) {

                    return true;

                }

            }

        }

        if ($this->studentIdentifierRisks($text) !== []) {
            return true;
        }
 
        return false;

    }
 
    /**

     * Get all pattern configs (for testing/inspection).

     */

    public static function getPatterns(): array

    {

        return self::PATTERNS;

    }
 
    private function isWhitelistedEmail(string $email): bool

    {

        $at = strrchr($email, '@');
 
        if ($at === false) {

            return false;

        }
 
        $domain = strtolower(substr($at, 1));
 
        return in_array($domain, $this->emailDomainWhitelist, true);

    }

    /** @return array<string, array<int, string>> */
    private function studentIdentifierRisks(string $text): array
    {
        if (preg_match('/[0-9]{6}/', $text) !== 1) {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n|(\f)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE) ?: [];
        $tableMatches = $this->tableIdentifiers($lines);
        $context = $this->labeledIdentifiers($lines, self::STUDENT_FIELD, self::LABELED_STUDENT_VALUE) + $tableMatches['student'];
        $financial = $this->labeledIdentifiers($lines, self::FINANCIAL_FIELD, self::LABELED_FINANCIAL_VALUE) + $tableMatches['financial'];
        $financialNumberOffsets = [];
        foreach ($financial as $offset => $value) {
            preg_match_all(self::SEVEN_DIGIT_NUMBER, $value, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[0] as [, $position]) {
                $financialNumberOffsets[$offset + $position] = true;
            }
        }

        $batch = [];
        if (preg_match_all(self::SEVEN_DIGIT_NUMBER, $text, $found, PREG_OFFSET_CAPTURE)) {
            foreach ($found[0] as [$identifier, $offset]) {
                if (! isset($financialNumberOffsets[$offset]) || isset($context[$offset])) {
                    $batch[$offset] = $identifier;
                }
            }
        }

        $risks = [];
        if (count(array_unique($batch)) >= 10) {
            $risks['student_id_batch'] = $batch;
        }

        if ($context !== []) {
            $risks['student_record_context'] = $context;
        }

        return $risks;
    }

    /** @param list<array{int, int, string}> $redactions */
    private function redactSpans(string $text, array $redactions): string
    {
        // Use byte offsets against the original text, even when two rules overlap.
        usort($redactions, fn (array $a, array $b): int => ($a[0] <=> $b[0]) ?: ($b[1] <=> $a[1]));
        $filtered = '';
        $end = 0;
        foreach ($redactions as [$offset, $length, $replacement]) {
            if ($offset >= $end) {
                $filtered .= substr($text, $end, $offset - $end).$replacement;
            }
            $end = max($end, $offset + $length);
        }

        return $filtered.substr($text, $end);
    }

    /**
     * @param  list<array{string, int}>  $lines
     * @return array<int, string> Values indexed by their byte offset in the original text.
     */
    private function labeledIdentifiers(array $lines, string $labels, string $value): array
    {
        $label = '(?<![\p{L}\p{M}\p{N}])'.$labels.'(?![\p{L}\p{M}\p{N}])';
        $gap = '(?:\h*[:#=\-]\h*|\h+)';
        $matches = [];

        foreach ($lines as $index => [$line, $offset]) {
            preg_match_all('/'.$label.self::FIELD_TRANSLATION.$gap.'('.$value.')(?![\p{L}\p{M}\p{N}])/iu', $line, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[1] ?? [] as [$identifier, $position]) {
                $matches[$offset + $position] = $identifier;
            }
            if (preg_match('/^\h*'.$label.self::FIELD_TRANSLATION.'\h*[:#=\-]?\h*$/iuD', $line) !== 1) {
                continue;
            }
            [$nextLine, $nextOffset] = $lines[$index + 1] ?? ['', 0];
            if (preg_match('/^\h*$/uD', $nextLine) === 1) {
                [$nextLine, $nextOffset] = $lines[$index + 2] ?? ['', 0];
            }
            if (preg_match('/^\h*('.$value.')\h*$/iuD', $nextLine, $found, PREG_OFFSET_CAPTURE) === 1) {
                [$identifier, $position] = $found[1];
                $matches[$nextOffset + $position] = $identifier;
            }
        }

        return $matches;
    }

    /**
     * @param  list<array{string, int}>  $lines
     * @return array{student: array<int, string>, financial: array<int, string>}
     */
    private function tableIdentifiers(array $lines): array
    {
        $matches = ['student' => [], 'financial' => []];
        $table = null;

        foreach ($lines as [$line, $offset]) {
            $format = $table['format'] ?? match (true) {
                str_contains($line, "\t") => 'tabs',
                str_contains($line, '|') => 'pipes',
                preg_match('/\S {2,}\S/u', $line) === 1 => 'layout',
                str_contains($line, ',') => 'csv',
                default => null,
            };
            if ($format === null) {
                continue;
            }

            $cells = $this->tableCells($line, $format);
            $columns = $this->identifierColumns($cells);
            if ($columns !== [] && count($cells) > 1) {
                $table = ['format' => $format, 'width' => count($cells), 'columns' => $columns];

                continue;
            }

            if ($table === null || count($cells) !== $table['width'] || trim($line) === '') {
                $table = null;

                continue;
            }

            foreach ($table['columns'] as $column => $kind) {
                [$cell, $cellOffset] = $cells[$column];
                $value = $kind === 'student' ? self::LABELED_STUDENT_VALUE : self::LABELED_FINANCIAL_VALUE;
                if (preg_match('/^\h*"?\h*('.$value.')\h*"?\h*$/iuD', $cell, $found, PREG_OFFSET_CAPTURE) === 1) {
                    [$identifier, $position] = $found[1];
                    $matches[$kind][$offset + $cellOffset + $position] = $identifier;
                }
            }
        }

        return $matches;
    }

    /** @return list<array{string, int}> */
    private function tableCells(string $line, string $format): array
    {
        if ($format === 'csv') {
            // Keep byte positions and honor commas inside quoted cells.
            preg_match_all('/(?:^|,)(\h*"(?:[^"]|"")*"\h*|[^,]*)(?=,|$)/uD', $line, $found, PREG_OFFSET_CAPTURE);

            return $found[1];
        }

        $separator = match ($format) {
            'tabs' => '/\t/',
            'pipes' => '/\|/',
            default => '/(?<=\S) {2,}(?=\S)/u',
        };

        return preg_split($separator, $line, -1, PREG_SPLIT_OFFSET_CAPTURE) ?: [];
    }

    /**
     * @param  list<array{string, int}>  $cells
     * @return array<int, 'student'|'financial'>
     */
    private function identifierColumns(array $cells): array
    {
        $columns = [];
        $genericIdColumns = [];
        $hasNameColumn = false;
        $hasSchoolColumn = false;
        foreach ($cells as $index => [$cell]) {
            $header = trim($cell, " \t\"*");
            if (preg_match('/^'.self::STUDENT_FIELD.self::FIELD_TRANSLATION.'$/iuD', $header) === 1) {
                $columns[$index] = 'student';
            } elseif (preg_match('/^'.self::FINANCIAL_FIELD.self::FIELD_TRANSLATION.'$/iuD', $header) === 1) {
                $columns[$index] = 'financial';
            } elseif (preg_match('/^(?:mã|mã số|id)$/iuD', $header) === 1) {
                $genericIdColumns[$index] = 'student';
            }
            $hasNameColumn = $hasNameColumn || preg_match('/^(?:họ(?: và)? tên|full name)$/iuD', $header) === 1;
            $hasSchoolColumn = $hasSchoolColumn || preg_match('/^(?:lớp|điểm|class|grade|score)$/iuD', $header) === 1;
        }

        return $hasNameColumn && $hasSchoolColumn ? $columns + $genericIdColumns : $columns;
    }

}
