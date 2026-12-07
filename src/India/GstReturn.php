<?php

namespace IFRS\India;

use Carbon\CarbonImmutable;
use IFRS\Models\Entity;
use IFRS\Models\GstDocument;
use InvalidArgumentException;

final class GstReturn
{
    /**
     * Prepare working papers from posted documents for one GST registration.
     *
     * Each normalized GSTR-2B row contains supplier_gstin, number, document_date,
     * kind (invoice or credit_note), positive amounts by tax component and itc_available.
     */
    public static function prepare(
        Entity $entity,
        string $registration,
        string $from,
        string $to,
        array $gstr2b = []
    ): array {
        $entity->assertAccessible();
        if (!self::validDate($from) || !self::validDate($to) || $from > $to) {
            throw new InvalidArgumentException('Provide an inclusive GST period in YYYY-MM-DD format.');
        }

        $documents = GstDocument::query()->where('entity_id', $entity->id)->where('registration', $registration)
            ->whereBetween('tax_date', [$from, $to])->orderBy('tax_date')->orderBy('id')->get();
        $statement = [];
        foreach ($gstr2b as $row) {
            if (!isset($row['supplier_gstin'], $row['number'], $row['document_date'], $row['kind'], $row['taxes'])
                || !self::validDate($row['document_date']) || !in_array($row['kind'], ['invoice', 'credit_note', 'debit_note'], true)
                || !is_array($row['taxes']) || array_diff(array_keys($row['taxes']), GstInvoice::COMPONENTS)) {
                throw new InvalidArgumentException('Each GSTR-2B row requires document identity and GST component amounts.');
            }
            foreach ($row['taxes'] as $amount) {
                if (!is_numeric($amount) || !is_finite((float) $amount) || $amount < 0) {
                    throw new InvalidArgumentException('GSTR-2B tax amounts must be non-negative numbers, including on credit notes.');
                }
            }
            $statement[self::key($row)][] = $row;
        }

        $outward = [];
        $hsn = [];
        $supplies = [];
        $inputTax = self::amounts();
        $reconciliation = [];
        foreach ($documents as $document) {
            $sign = $document->kind === 'credit_note' ? -1 : 1;
            $details = $document->details;
            if ($document->direction === 'outward') {
                $outward[] = $document->toArray();
                foreach ($details['lines'] as $line) {
                    $key = implode('|', [
                        $details['recipient_gstin'] ? 'B2B' : 'B2C',
                        $line['hsn_sac'],
                        $line['unit'],
                        array_sum(array_column(array_diff_key($line['components'], ['cess' => true]), 'rate')),
                    ]);
                    $hsn[$key] ??= self::amounts();
                    self::add($hsn[$key], $line, $sign);
                    $section = match ($line['classification']) {
                        'zero_rated' => '3.1(b)',
                        'exempt', 'nil_rated' => '3.1(c)',
                        'non_gst' => '3.1(e)',
                        default => $details['reverse_charge'] ? null : '3.1(a)',
                    };
                    if ($section !== null) {
                        $supplies[$section] ??= self::amounts();
                        self::add($supplies[$section], $line, $sign);
                    }
                }
                continue;
            }

            $book = self::amounts();
            $eligible = self::amounts();
            foreach ($details['lines'] as $line) {
                self::add($book, $line, 1);
                if ($line['itc'] === 'eligible') {
                    self::add($eligible, $line, $sign);
                }
                if ($details['reverse_charge']) {
                    $supplies['3.1(d)'] ??= self::amounts();
                    self::add($supplies['3.1(d)'], $line, $sign);
                }
            }
            $key = self::key($document->getAttributes());
            $rows = $statement[$key] ?? [];
            unset($statement[$key]);
            $status = match (count($rows)) {
                0 => 'missing_in_gstr2b',
                1 => self::matchStatus($book, $rows[0]),
                default => 'duplicate_in_gstr2b',
            };
            $reconciliation[] = [
                'document_id' => $document->id,
                'status' => $status,
                'books' => $book,
                'statement' => $rows,
            ];
            if ($status === 'matched_available' && !$details['reverse_charge']) {
                foreach (GstInvoice::COMPONENTS as $component) {
                    $inputTax[$component] = round($inputTax[$component] + $eligible[$component], 2);
                }
            }
        }
        foreach ($statement as $rows) {
            $reconciliation[] = ['document_id' => null, 'status' => 'missing_in_books', 'statement' => $rows];
        }
        unset($inputTax['taxable_value'], $inputTax['quantity']);
        ksort($supplies);

        return [
            'registration' => $registration,
            'from' => $from,
            'to' => $to,
            'gstr1' => ['documents' => $outward, 'hsn_summary' => $hsn],
            'gstr3b' => ['supplies' => $supplies, 'matched_other_itc' => $inputTax],
            'gstr2b_reconciliation' => $reconciliation,
        ];
    }

    private static function amounts(): array
    {
        return ['taxable_value' => 0.0, 'quantity' => 0.0] + array_fill_keys(GstInvoice::COMPONENTS, 0.0);
    }

    private static function add(array &$totals, array $line, int $sign): void
    {
        $totals['quantity'] = round($totals['quantity'] + $sign * $line['quantity'], 4);
        $totals['taxable_value'] = round($totals['taxable_value'] + $sign * $line['taxable_value'], 2);
        foreach ($line['components'] as $component => $value) {
            $totals[$component] = round($totals[$component] + $sign * $value['amount'], 2);
        }
    }

    private static function key(array $row): string
    {
        return implode('|', [$row['supplier_gstin'], $row['kind'], strtoupper($row['number']), $row['document_date']]);
    }

    private static function matchStatus(array $book, array $statement): string
    {
        foreach (GstInvoice::COMPONENTS as $component) {
            if (round($book[$component], 2) !== round((float) ($statement['taxes'][$component] ?? 0), 2)) {
                return 'tax_mismatch';
            }
        }

        return ($statement['itc_available'] ?? false) === true ? 'matched_available' : 'matched_unavailable';
    }

    private static function validDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)
            && CarbonImmutable::parse($value)->toDateString() === $value;
    }
}
