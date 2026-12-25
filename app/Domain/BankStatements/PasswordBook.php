<?php

declare(strict_types=1);

namespace App\Domain\BankStatements;

use App\Models\BankAccountSecret;
use App\Models\BankPasswordPattern;
use App\Models\Company;
use App\Models\Ledger;
use Generator;
use SensitiveParameter;

/**
 * Opens statement PDFs without asking (module 25, Akash 25 Dec: "save bank wise password pattern at one place which
 * doesn't show on ui"). The patterns of all banks are in bank_password_patterns; the parts a pattern needs (name,
 * birth date, customer id...) come from the company, the bank ledger and what earlier statements of the company told.
 *
 * Pattern parts: {name:4:lower|upper|title}, {dob:DDMM|DDMMYY|DDMMYYYY|YYYY}, {acct}, {cust}, {mobile}, {pan}, {pan:lower};
 * a negative number takes the last digits, e.g. {mobile:-5}. Everything else is a separator such as "@".
 *
 * @phpstan-type Facts array<string, list<string>>
 */
final class PasswordBook
{
    /** Opening a file must stay quick, however many facts there are. */
    private const MOST_TRIES = 250;

    /** Words in a ledger's name or bank name => first four letters of the bank's IFSC. */
    private const BANKS = [
        'hdfc' => 'HDFC', 'state bank' => 'SBIN', 'sbi' => 'SBIN', 'icici' => 'ICIC', 'axis' => 'UTIB', 'kotak' => 'KKBK', 'baroda' => 'BARB', 'bob' => 'BARB',
        'punjab national' => 'PUNB', 'pnb' => 'PUNB', 'union bank' => 'UBIN', 'canara' => 'CNRB', 'bank of india' => 'BKID', 'boi' => 'BKID', 'indian bank' => 'IDIB',
        'overseas' => 'IOBA', 'idbi' => 'IBKL', 'central bank' => 'CBIN', 'maharashtra' => 'MAHB', 'uco' => 'UCBA', 'yes bank' => 'YESB', 'indusind' => 'INDB',
        'idfc' => 'IDFB', 'federal' => 'FDRL', 'south indian' => 'SIBL', 'karur' => 'KVBL', 'karnataka' => 'KARB', 'rbl' => 'RATN', 'bandhan' => 'BDBL',
        'au small' => 'AUBL', 'equitas' => 'ESFB', 'airtel' => 'AIRP', 'dcb' => 'DCBL', 'city union' => 'CIUB', 'punjab & sind' => 'PSIB', 'saraswat' => 'SRCB',
    ];

    public static function bankOf(Ledger $ledger, string $statement = ''): ?string
    {
        if (preg_match('/^([A-Z]{4})0/i', (string) $ledger->ifsc, $m) === 1) {
            return strtoupper($m[1]);
        }
        $name = ' '.strtolower($ledger->bank_name.' '.$ledger->name).' ';
        foreach (self::BANKS as $word => $code) {
            if (preg_match('/\b'.preg_quote($word, '/').'\b/', $name) === 1) {
                return $code;
            }
        }

        return preg_match('/IFSC?[^\n]{0,20}?\b([A-Z]{4})0[A-Z0-9]{6}\b/', $statement, $m) === 1 ? $m[1] : null;
    }

    /** Passwords worth trying, the likeliest first. @return Generator<int, string> */
    public function candidates(Company $company, Ledger $ledger): Generator
    {
        $facts = $this->facts($company, $ledger);
        $bank = self::bankOf($ledger);
        $seen = [];
        foreach ($facts['password'] as $password) {
            $seen[$password] = true;
            yield $password;
        }
        $patterns = BankPasswordPattern::query()->orderByRaw('bank = ? desc', [(string) $bank])->orderByDesc('uses')->orderBy('id')->pluck('pattern')->unique();
        foreach ($patterns as $pattern) {
            foreach (self::expand($pattern, $facts) as $password) {
                if (! isset($seen[$password])) {
                    if (count($seen) >= self::MOST_TRIES) {
                        return;
                    }
                    $seen[$password] = true;
                    yield $password;
                }
            }
        }
    }

    /**
     * Remembers what opened a statement: the password for this account, and the pattern for the bank if it can be told.
     * Also keeps the names and numbers printed on the statement, which open the next one.
     */
    public function learn(Company $company, Ledger $ledger, #[SensitiveParameter] ?string $password, string $statement): void
    {
        $secret = BankAccountSecret::query()->firstOrNew(['ledger_id' => $ledger->id]);
        $facts = $secret->exists ? $secret->facts : [];
        foreach (self::readFacts($statement) as $kind => $values) {
            $facts[$kind] = self::merge($values, $facts[$kind] ?? []);
        }
        if ($password !== null && $password !== '') {
            $facts['password'] = self::merge([$password], $facts['password'] ?? []);
            $known = $this->facts($company, $ledger);
            foreach ($facts as $kind => $values) {
                $known[$kind] = self::merge($values, $known[$kind] ?? []);
            }
            $told = self::explain($password, $known, $statement);
            $bank = self::bankOf($ledger, $statement);
            if ($told !== null) {
                foreach ($told['facts'] as $kind => $value) {
                    $facts[$kind] = self::merge([$value], $facts[$kind] ?? []);
                }
                if ($bank !== null) {
                    $row = BankPasswordPattern::query()->firstOrNew(['bank' => $bank, 'pattern' => $told['pattern']], ['source' => 'learnt', 'uses' => 0]);
                    $row->uses = (int) $row->uses + 1;
                    $row->last_used_at = now();
                    $row->save();
                }
            }
        }
        if ($facts !== []) {
            $secret->facts = $facts;
            $secret->save();
        }
    }

    /** @return Facts */
    private function facts(Company $company, Ledger $ledger): array
    {
        $out = ['password' => [], 'name' => [], 'dob' => [], 'acct' => [], 'cust' => [], 'mobile' => [], 'pan' => []];
        // This account first, then the company's other accounts: the birth date or customer id is often the same.
        $secrets = BankAccountSecret::query()->orderByRaw('ledger_id = ? desc', [$ledger->id])->get();
        foreach ($secrets as $secret) {
            foreach ($secret->facts as $kind => $values) {
                $out[$kind] = self::merge($out[$kind] ?? [], $values);
            }
        }
        $owner = $company->account?->users()->orderByDesc('is_owner')->orderBy('id')->first();
        $more = [
            'name' => [$company->name, $owner?->name, $company->account?->name],
            'acct' => [preg_replace('/\D/', '', (string) $ledger->bank_account_no)],
            'mobile' => [$ledger->mobile, $company->mobile, $owner?->mobile, $company->account?->mobile],
            'pan' => [strtoupper((string) ($company->pan ?? substr((string) $company->gstin, 2, 10)))],
        ];
        foreach ($more as $kind => $values) {
            $out[$kind] = self::merge($out[$kind], array_map(fn (?string $v): string => $kind === 'mobile' ? substr((string) preg_replace('/\D/', '', (string) $v), -10) : trim((string) $v), $values));
        }

        return $out;
    }

    /** @param list<string> $a @param list<string> $b @return list<string> newest first, at most five */
    private static function merge(array $a, array $b): array
    {
        return array_slice(array_values(array_unique(array_filter([...$a, ...$b], fn (string $v): bool => $v !== ''))), 0, 5);
    }

    /** All passwords a pattern gives. @param Facts $facts @return list<string> */
    public static function expand(string $pattern, array $facts): array
    {
        $out = [''];
        foreach (preg_split('/(\{[^}]+\})/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $values = $part[0] === '{' ? self::values(trim($part, '{}'), $facts) : [$part];
            $next = [];
            foreach ($out as $start) {
                foreach ($values as $value) {
                    $next[] = $start.$value;
                }
            }
            $out = array_slice($next, 0, 60);
        }

        return $out;
    }

    /** @param Facts $facts @return list<string> */
    private static function values(string $part, array $facts): array
    {
        [$kind, $a, $b] = array_pad(explode(':', $part), 3, null);
        $out = [];
        foreach ($facts[$kind] ?? [] as $value) {
            if ($kind === 'name') {
                // "R. K. Patel": some banks count letters only, others the characters as printed.
                foreach ([preg_replace('/[^a-z]/i', '', $value), $value] as $name) {
                    $cut = substr((string) $name, 0, (int) $a);
                    if (strlen($cut) === (int) $a) {
                        $out[] = match ($b) {
                            'lower' => strtolower($cut), 'title' => ucfirst(strtolower($cut)), default => strtoupper($cut)
                        };
                    }
                }
            } elseif ($kind === 'dob') {
                $out[] = match ($a) { // kept as DDMM, DDMMYY or DDMMYYYY: whatever the password told
                    'DDMM' => substr($value, 0, 4),
                    'DDMMYY' => strlen($value) === 8 ? substr($value, 0, 4).substr($value, 6) : (strlen($value) === 6 ? $value : ''),
                    'DDMMYYYY' => match (strlen($value)) {
                        8 => $value, 6 => substr($value, 0, 4).((int) substr($value, 4) > (int) date('y') ? '19' : '20').substr($value, 4), default => ''
                    },
                    'YYYY' => strlen($value) === 8 ? substr($value, 4) : '',
                    default => '',
                };
            } elseif ($a === 'lower') {
                $out[] = strtolower($value);
            } elseif ($a !== null) {
                $out[] = strlen($value) >= abs((int) $a) ? substr($value, (int) $a) : '';
            } else {
                $out[] = $value;
                if ($kind === 'acct' || $kind === 'cust') {
                    $out[] = ltrim($value, '0');
                }
            }
        }

        return array_values(array_unique(array_filter($out, fn (string $v): bool => $v !== '')));
    }

    /**
     * What each part of a password stands for, or null when a part cannot be told.
     *
     * @param  Facts  $facts
     * @return array{pattern: string, facts: array<string, string>}|null
     */
    public static function explain(#[SensitiveParameter] string $password, array $facts, string $statement = ''): ?array
    {
        if ($password === '') {
            return ['pattern' => '', 'facts' => []];
        }
        $options = [];
        foreach (['acct', 'cust', 'mobile', 'pan', 'pan:lower'] as $part) {
            foreach (self::values($part, $facts) as $value) {
                if (strlen($value) >= 5) {
                    $options[] = ['{'.$part.'}', $value, []];
                }
            }
        }
        foreach (['mobile', 'acct', 'cust'] as $kind) {
            foreach ([-6, -5, -4] as $n) {
                foreach (self::values($kind.':'.$n, $facts) as $value) {
                    $options[] = ['{'.$kind.':'.$n.'}', $value, []];
                }
            }
        }
        // Letters: the start of a known name, or of any line on the statement (the holder is printed there).
        if (preg_match('/^[a-z]{3,8}/i', $password, $m) === 1) {
            $case = $m[0] === strtolower($m[0]) ? 'lower' : ($m[0] === strtoupper($m[0]) ? 'upper' : 'title');
            $names = $facts['name'] ?? [];
            foreach (explode("\n", $statement) as $line) {
                $names[] = trim((string) preg_replace('/^.*?\bname\s*[:.-]\s*/i', '', $line));
            }
            for ($n = strlen($m[0]); $n >= 3; $n--) {
                foreach ($names as $name) {
                    if (in_array(substr($password, 0, $n), self::values("name:{$n}:{$case}", ['name' => [$name]]), true)) {
                        $options[] = ["{name:{$n}:{$case}}", substr($password, 0, $n), ['name' => mb_substr($name, 0, 100)]];
                        break;
                    }
                }
            }
        }
        foreach (['DDMMYYYY' => 8, 'DDMMYY' => 6, 'DDMM' => 4] as $format => $n) {
            $digits = substr($password, 0, $n);
            if (preg_match('/^\d{'.$n.'}(?!\d)/', $password) === 1 && checkdate((int) substr($digits, 2, 2), (int) substr($digits, 0, 2), $n === 8 ? max(1, (int) substr($digits, 4)) : 2000)
                && ($n !== 8 || in_array(substr($digits, 4, 2), ['19', '20'], true))) {
                $options[] = ['{dob:'.$format.'}', $digits, ['dob' => $digits]];
            }
        }
        if (preg_match('/^[^a-z0-9{}]+/i', $password, $m) === 1) {
            $options[] = [$m[0], $m[0], []];
        }
        foreach ($options as [$part, $value, $new]) {
            if (! str_starts_with($password, $value)) {
                continue;
            }
            $rest = self::explain(substr($password, strlen($value)), $facts, $statement);
            if ($rest !== null && strlen($part.$rest['pattern']) <= 100) {
                return ['pattern' => $part.$rest['pattern'], 'facts' => $new + $rest['facts']];
            }
        }

        return null;
    }

    /** Account number, customer id, mobile and holder printed on the first page. @return Facts */
    private static function readFacts(string $text): array
    {
        $find = function (string $regex) use ($text): array {
            preg_match_all($regex, $text, $m);

            return array_values(array_unique($m[1]));
        };

        return array_filter([
            'acct' => array_slice($find('/\b(?:a\/c|acc(?:oun)?t)\b[^\d\n]{0,25}(\d{9,18})\b/i'), 0, 2),
            'cust' => array_slice($find('/\b(?:cust|customer|crn|cif|reln)\b[^\d\n]{0,20}(\d{5,12})\b/i'), 0, 2),
            'mobile' => array_slice($find('/\b(?:mobile|phone|mob)\b[^\d\n]{0,15}(?:91)?([6-9]\d{9})\b/i'), 0, 2),
            'name' => array_slice(array_map('trim', $find('/\b(?:account|customer|holder)(?:\'s)? name\s*[:.-]\s*([a-z][a-z .&]{3,60})/i')), 0, 2),
        ]);
    }

    /** The account number printed on the statement is another one than on the bank ledger. */
    public static function isOtherAccount(Ledger $ledger, string $statement): bool
    {
        $own = ltrim((string) preg_replace('/\D/', '', (string) $ledger->bank_account_no), '0');
        $printed = self::readFacts($statement)['acct'] ?? [];
        if (strlen($own) < 6 || $printed === []) {
            return false;
        }
        foreach ($printed as $number) {
            if (ltrim($number, '0') === $own) {
                return false;
            }
        }

        return ! str_contains((string) preg_replace('/\D/', '', $statement), $own);
    }
}
