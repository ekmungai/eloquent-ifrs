<?php

namespace IFRS\India;

use IFRS\Models\Account;
use IFRS\Models\Entity;
use IFRS\Models\ReportingPeriod;
use IFRS\Reports\BalanceSheet;
use IFRS\Reports\CashFlowStatement;
use IFRS\Reports\IncomeStatement;
use InvalidArgumentException;

final class ScheduleIII
{
    private const BALANCE_SHEET = [
        'non_current_assets' => 1,
        'current_assets' => 1,
        'equity' => -1,
        'non_current_liabilities' => -1,
        'current_liabilities' => -1,
    ];

    private const PROFIT_AND_LOSS = [
        'revenue_from_operations' => -1,
        'other_income' => -1,
        'expenses' => 1,
        'tax_expense' => 1,
        'other_comprehensive_income' => -1,
    ];

    /**
     * Compile comparative working papers using the company's mapping and disclosures.
     *
     * Map each account ID to a section and a Schedule III line label. The company
     * supplies its applicable division, note disclosures and any equity movements.
     */
    public static function prepare(
        Entity $entity,
        int $year,
        string $division,
        array $mapping,
        array $notes = [],
        array $equityMovements = [],
        bool $firstFinancialStatements = false
    ): array {
        $entity->assertAccessible();
        if ($entity->year_start != 4 || !in_array($division, ['I', 'II', 'III'], true)) {
            throw new InvalidArgumentException('Select an April-start entity and Schedule III Division I, II or III.');
        }
        if ($entity->india_reporting_framework !== null
            && ($entity->india_reporting_framework === 'AS') !== ($division === 'I')) {
            throw new InvalidArgumentException('Use Division I for AS or Division II/III, as applicable, for Ind AS.');
        }
        $years = $firstFinancialStatements ? ['current' => $year] : ['current' => $year, 'previous' => $year - 1];
        $periods = [];
        foreach ($years as $column => $startYear) {
            $start = ReportingPeriod::yearStart($startYear, $entity);
            $end = ReportingPeriod::periodEnd($start, $entity);
            ReportingPeriod::getPeriod($start, $entity);
            $periods[$column] = [$start, $end];
        }
        $accounts = Account::query()->where('entity_id', $entity->id)->get()->keyBy('id');
        if (array_diff(array_keys($mapping), $accounts->keys()->all())) {
            throw new InvalidArgumentException('Every mapped account must belong to the reporting entity.');
        }
        $sections = array_fill_keys(array_keys(self::BALANCE_SHEET + self::PROFIT_AND_LOSS), []);
        $missing = [];
        $equity = [];
        foreach ($accounts as $account) {
            $rule = $mapping[$account->id] ?? null;
            $flow = in_array($account->account_type, IncomeStatement::getAccountTypes(), true);
            if (!$flow && !in_array($account->account_type, BalanceSheet::getAccountTypes(), true)) {
                continue;
            }
            $permitted = $flow ? self::PROFIT_AND_LOSS : self::BALANCE_SHEET;
            if ($rule !== null && (!isset($rule['section'], $rule['line']) || !isset($permitted[$rule['section']])
                || !is_string($rule['line']) || trim($rule['line']) === ''
                || ($division === 'I' && $rule['section'] === 'other_comprehensive_income'))) {
                throw new InvalidArgumentException("Invalid Schedule III mapping for account {$account->id}.");
            }
            foreach ($periods as $column => [$start, $end]) {
                $balance = $flow
                    ? $account->currentBalance($start, $end)[$entity->currency_id]
                    : $account->closingBalance($end->toDateString())[$entity->currency_id];
                if ($rule === null) {
                    if (round($balance, 4) != 0) {
                        $missing[$account->id] = $account->name;
                    }
                    continue;
                }
                $section = $rule['section'];
                $line = $rule['line'];
                $note = $rule['note'] ?? null;
                $sections[$section][$line] ??= ['note' => $note, 'current' => 0.0, 'previous' => null];
                if ($sections[$section][$line]['note'] !== $note) {
                    throw new InvalidArgumentException("Accounts under $line must reference the same note.");
                }
                $sections[$section][$line][$column] += $permitted[$section] * $balance;
                if ($section === 'equity' && $division !== 'I') {
                    $equity[$line][$column]['opening'] = ($equity[$line][$column]['opening'] ?? 0.0)
                        - $account->openingBalance($years[$column])[$entity->currency_id];
                    $equity[$line][$column]['closing'] = $sections[$section][$line][$column];
                }
            }
        }

        $totals = [];
        $cashFlows = [];
        foreach ($periods as $column => [$start, $end]) {
            $sum = static fn (string $section): float => round(array_sum(array_column($sections[$section], $column)), 4);
            $profit = $sum('revenue_from_operations') + $sum('other_income') - $sum('expenses') - $sum('tax_expense');
            $assets = $sum('current_assets') + $sum('non_current_assets');
            $liabilities = $sum('current_liabilities') + $sum('non_current_liabilities');
            $oci = $sum('other_comprehensive_income');
            $totals[$column] = [
                'assets' => $assets,
                'liabilities' => $liabilities,
                'equity_before_current_result' => $sum('equity'),
                'profit_for_period' => round($profit, 4),
                'other_comprehensive_income' => $oci,
                'total_comprehensive_income' => round($profit + $oci, 4),
                'balance_difference_before_allocation' => round($assets - $liabilities - $sum('equity'), 4),
            ];
            $cashFlows[$column] = (new CashFlowStatement($start->toDateString(), $end->toDateString(), $entity))->getSections();
        }
        foreach ($equity as $line => &$columns) {
            foreach ($columns as $column => &$amounts) {
                $amounts['movements'] = $equityMovements[$line][$column] ?? [];
                $amounts['unexplained_change'] = round(
                    $amounts['closing'] - $amounts['opening'] - array_sum($amounts['movements']),
                    4
                );
            }
            unset($amounts);
        }
        unset($columns);

        return [
            'entity' => $entity->name,
            'division' => $division,
            'financial_years' => $years,
            'currency' => $entity->reporting_currency->currency_code,
            'balance_sheet' => array_intersect_key($sections, self::BALANCE_SHEET),
            'profit_and_loss' => array_intersect_key($sections, self::PROFIT_AND_LOSS),
            'totals' => $totals,
            'cash_flow' => $cashFlows,
            'changes_in_equity' => $equity,
            'notes' => $notes,
            'unmapped_accounts' => $missing,
        ];
    }
}
