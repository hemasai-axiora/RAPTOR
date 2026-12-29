<?php
/**
 * ProjectCostService — pure money rules for project costing, markup and operational expenses.
 * No database access, so every rule is covered by the offline suite bin/test_project_costing.php.
 *
 *   Employee cost       = recorded hours x hourly rate
 *   Total project cost  = employee cost + expenses assigned to the project
 *   Selling price       = total project cost x (1 + markup %)
 *   Estimated profit    = selling price on the estimated cost - estimated cost
 *   Actual profit       = revenue - total project cost, where revenue is the agreed price or, without one, the quoted price
 *   OPEX                = expenses NOT assigned to a project, so nothing is counted twice
 */

declare(strict_types=1);

class ProjectCostService {

    public const CATEGORIES = [
        'overhead'       => 'Overhead',
        'rent'           => 'Rent',
        'liabilities'    => 'Liabilities',
        'infrastructure' => 'Infrastructure',
        'miscellaneous'  => 'Miscellaneous',
    ];
    public const CATEGORY_HINTS = [
        'overhead'       => 'Management and administrative costs',
        'rent'           => 'Office and workspace',
        'liabilities'    => 'Loans and financial obligations',
        'infrastructure' => 'AWS, servers, software and cloud',
        'miscellaneous'  => 'Everything else',
    ];
    /** Frequency => months between two occurrences. */
    public const FREQUENCIES = ['monthly' => 1, 'quarterly' => 3, 'yearly' => 12];

    public const DEFAULT_MONTHLY_HOURS = 176.0;
    public const MAX_AMOUNT = 999999999999.99;
    /** A schedule can never post more rows than this in one run. */
    public const MAX_OCCURRENCES = 240;

    // ---------------- Hourly rate ----------------

    /**
     * Hourly cost rate of one employee on one day.
     * A rate set by hand wins from its start date; before that, or without one, it is monthly salary / monthly hours.
     *
     * @param array<string, float|string> $rates     effective_from (Y-m-d) => hourly rate
     * @param array<string, float|string> $revisions effective date => salary BEFORE that revision
     * @return float|null null = no rate is known, so the hours cannot be costed
     */
    public static function rateOn(string $date, array $rates, ?float $currentSalary, array $revisions, float $monthlyHours): ?float {
        ksort($rates);
        $rate = null;
        foreach ($rates as $from => $value) {
            if ($from <= $date) { $rate = (float) $value; }
        }
        if ($rate !== null) {
            return $rate;
        }
        $salary = self::salaryOn($date, $currentSalary, $revisions);
        return $salary !== null && $salary > 0 && $monthlyHours > 0 ? round($salary / $monthlyHours, 2) : null;
    }

    /** Salary in force on a day, so a later raise does not change the cost of earlier work. */
    public static function salaryOn(string $date, ?float $currentSalary, array $revisions): ?float {
        ksort($revisions);
        foreach ($revisions as $effective => $before) {
            if ($effective > $date && (float) $before > 0) {
                return (float) $before;
            }
        }
        return $currentSalary;
    }

    public static function labourCost(int $minutes, ?float $rate): float {
        return $rate === null ? 0.0 : round($minutes / 60 * $rate, 2);
    }

    // ---------------- Project figures ----------------

    /**
     * Every financial figure of one project. null means "cannot be calculated", never zero.
     * @param array{budget: ?float, estimated_cost: ?float, markup: ?float, agreed_price: ?float} $p
     */
    public static function figures(array $p, float $labour, float $expenses): array {
        $budget = $p['budget'];
        $markup = $p['markup'];
        $actualCost = round($labour + $expenses, 2);
        $estimatedCost = $p['estimated_cost'] ?? $budget;

        $quotedPrice = $estimatedCost !== null && $markup !== null ? self::sellingPrice($estimatedCost, $markup) : null;
        $estimatedPrice = $quotedPrice ?? ($estimatedCost !== null ? $p['agreed_price'] : null);
        $revenue = $p['agreed_price'] ?? $quotedPrice;

        $estimatedProfit = $estimatedPrice !== null ? round($estimatedPrice - $estimatedCost, 2) : null;
        $actualProfit = $revenue !== null ? round($revenue - $actualCost, 2) : null;
        return [
            'budget'            => $budget,
            'labour'            => round($labour, 2),
            'expenses'          => round($expenses, 2),
            'actual_cost'       => $actualCost,
            'estimated_cost'    => $estimatedCost,
            'cost_variance'     => $estimatedCost !== null ? round($actualCost - $estimatedCost, 2) : null,
            'remaining'         => $budget !== null ? round($budget - $actualCost, 2) : null,
            'utilization'       => self::ratio($actualCost, $budget),
            'over_budget'       => $budget !== null && $actualCost > $budget,
            'markup'            => $markup,
            'estimated_price'   => $estimatedPrice,
            'price_at_actual'   => $markup !== null ? self::sellingPrice($actualCost, $markup) : null,
            'agreed_price'      => $p['agreed_price'],
            'revenue'           => $revenue,
            'estimated_profit'  => $estimatedProfit,
            'estimated_margin'  => self::ratio($estimatedProfit, $estimatedPrice),
            'actual_profit'     => $actualProfit,
            'actual_margin'     => self::ratio($actualProfit, $revenue),
            'profit_variance'   => $actualProfit !== null && $estimatedProfit !== null ? round($actualProfit - $estimatedProfit, 2) : null,
        ];
    }

    public static function sellingPrice(float $cost, float $markupPercent): float {
        return round($cost * (1 + $markupPercent / 100), 2);
    }

    /** Percentage with one decimal; null when there is nothing to divide by. Can be over 100 or negative. */
    public static function ratio(?float $part, ?float $whole): ?float {
        return $part === null || $whole === null || $whole <= 0 ? null : round($part / $whole * 100, 1);
    }

    /**
     * Totals over several projects. Utilization compares only projects that have a budget, and
     * profits only add up projects where the profit is known.
     * @param array<int, array> $figures results of figures()
     */
    public static function totals(array $figures): array {
        $t = ['budget' => 0.0, 'labour' => 0.0, 'expenses' => 0.0, 'actual_cost' => 0.0, 'estimated_profit' => 0.0, 'actual_profit' => 0.0,
              'without_budget' => 0, 'without_estimate' => 0, 'without_revenue' => 0];
        $budgetedCost = 0.0;
        foreach ($figures as $f) {
            foreach (['labour', 'expenses', 'actual_cost'] as $k) { $t[$k] += $f[$k]; }
            if ($f['budget'] !== null && $f['budget'] > 0) {
                $t['budget'] += $f['budget'];
                $budgetedCost += $f['actual_cost'];
            } else {
                $t['without_budget']++;
            }
            $f['estimated_profit'] !== null ? $t['estimated_profit'] += $f['estimated_profit'] : $t['without_estimate']++;
            $f['actual_profit'] !== null ? $t['actual_profit'] += $f['actual_profit'] : $t['without_revenue']++;
        }
        foreach ($t as $k => $v) { $t[$k] = is_float($v) ? round($v, 2) : $v; }
        $t['utilization'] = self::ratio($budgetedCost, $t['budget']);
        return $t;
    }

    // ---------------- Recurring expenses ----------------

    /**
     * Scheduled dates from $from to $to (both included). Every date is counted from the start date,
     * so a schedule that starts on the 31st falls on the last day of shorter months and then returns to the 31st.
     * @return string[]
     */
    public static function occurrences(string $start, string $frequency, ?string $end, string $from, string $to): array {
        $step = self::FREQUENCIES[$frequency] ?? 0;
        if ($step === 0) { return []; }
        $last = $end !== null && $end !== '' && $end < $to ? $end : $to;
        [$y, $m, $d] = array_map('intval', explode('-', $start));
        $dates = [];
        for ($i = 0; count($dates) < self::MAX_OCCURRENCES; $i++) {
            $month = $m - 1 + $i * $step;
            $year = $y + intdiv($month, 12);
            $month = $month % 12 + 1;
            $day = min($d, (int) date('t', mktime(0, 0, 0, $month, 1, $year)));
            $date = sprintf('%04d-%02d-%02d', $year, $month, $day);
            if ($date > $last) { break; }
            if ($date >= $from) { $dates[] = $date; }
        }
        return $dates;
    }

    /** What a schedule costs per month, for the "committed every month" figure. */
    public static function monthlyEquivalent(float $amount, string $frequency): float {
        return round($amount / (self::FREQUENCIES[$frequency] ?? 1), 2);
    }

    // ---------------- Input ----------------

    /** "1,25,000.50" => 125000.5, '' => null, anything else => false. */
    public static function parseAmount(string $raw) {
        $s = str_replace([',', ' ', '₹'], '', trim($raw));
        if ($s === '') { return null; }
        return preg_match('/^\d{1,12}(\.\d{1,2})?$/', $s) ? (float) $s : false;
    }

    public static function isDate(string $v): bool {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) === 1 && (int) $m[1] >= 2000 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** Expense fields from a submitted form; the caller decides the project. */
    public static function expenseInput(array $post): array {
        $s = fn(string $k, int $len) => mb_substr(trim(strip_tags((string) ($post[$k] ?? ''))), 0, $len);
        return [
            'title'        => $s('title', 151),
            'category'     => $s('category', 20),
            'vendor'       => $s('vendor', 150),
            'notes'        => $s('notes', 500),
            'amount'       => self::parseAmount((string) ($post['amount'] ?? '')),
            'expense_date' => $s('expense_date', 10),
        ];
    }

    /** @param array $f budget, estimated_cost, markup, agreed_price — results of parseAmount() */
    public static function validateFinance(array $f): ?string {
        foreach (['budget' => 'Budget', 'estimated_cost' => 'Estimated cost', 'agreed_price' => 'Agreed price', 'markup' => 'Markup'] as $k => $label) {
            if ($f[$k] === false) { return "{$label} must be a positive number with at most two decimals."; }
        }
        return $f['markup'] !== null && $f['markup'] > 1000 ? 'Markup cannot be more than 1000%.' : null;
    }

    /** @param array $e title, category, amount, expense_date */
    public static function validateExpense(array $e, string $today): ?string {
        $err = self::validateExpenseBasics($e);
        if ($err !== null) { return $err; }
        if (!self::isDate((string) ($e['expense_date'] ?? ''))) { return 'Choose a valid expense date.'; }
        return $e['expense_date'] > $today ? 'The expense date cannot be in the future. Use a recurring expense for costs that are still to come.' : null;
    }

    /** @param array $e title, category, amount, frequency, start_date, end_date */
    public static function validateRecurring(array $e, string $today): ?string {
        $err = self::validateExpenseBasics($e);
        if ($err !== null) { return $err; }
        if (!isset(self::FREQUENCIES[$e['frequency'] ?? ''])) { return 'Choose how often the expense repeats.'; }
        if (!self::isDate((string) ($e['start_date'] ?? ''))) { return 'Choose a valid start date.'; }
        if ($e['start_date'] < date('Y-m-d', strtotime($today . ' -5 years'))) { return 'The start date cannot be more than 5 years ago.'; }
        $end = (string) ($e['end_date'] ?? '');
        if ($end !== '' && (!self::isDate($end) || $end < $e['start_date'])) { return 'The end date must be a valid date on or after the start date.'; }
        return null;
    }

    private static function validateExpenseBasics(array $e): ?string {
        $title = trim((string) ($e['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 150) { return 'Say what the expense is for (150 characters max).'; }
        if (!isset(self::CATEGORIES[$e['category'] ?? ''])) { return 'Choose an expense category.'; }
        $amount = $e['amount'] ?? null;
        if (!is_float($amount) || $amount <= 0 || $amount > self::MAX_AMOUNT) { return 'Enter an amount greater than zero, with at most two decimals.'; }
        return null;
    }

    // ---------------- Display ----------------

    /** Rupees with Indian digit grouping: 1234567.5 => "₹12,34,567.50". Whole amounts drop the decimals. */
    public static function money(?float $v): string {
        if ($v === null) { return '—'; }
        [$int, $dec] = explode('.', number_format(abs($v), 2, '.', ''));
        $head = strlen($int) > 3 ? preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', substr($int, 0, -3)) . ',' : '';
        return ($v < 0 ? '-' : '') . '₹' . $head . substr($int, -3) . ($dec !== '00' ? '.' . $dec : '');
    }

    public static function percent(?float $v): string {
        return $v === null ? '—' : rtrim(rtrim(number_format($v, 1), '0'), '.') . '%';
    }

    public static function hours(int $minutes): string {
        return rtrim(rtrim(number_format($minutes / 60, 1), '0'), '.') . 'h';
    }
}
