<?php

namespace IFRS\India;

use Carbon\CarbonImmutable;
use IFRS\Models\GstDocument;
use InvalidArgumentException;

final class GstEInvoice
{
    /**
     * Build a domestic B2B INV-01 payload for submission by an IRP client.
     *
     * Seller and buyer addresses are taken from the posted invoice. Each location
     * supplies 'city' and 'pin'. Portal authentication and eligibility are external.
     */
    public static function payload(GstDocument $document, array $sellerLocation, array $buyerLocation): array
    {
        $document->entity->assertAccessible();
        $details = $document->details;
        if ($document->direction !== 'outward' || $details['supply'] !== 'domestic'
            || $details['recipient_gstin'] === null || $document->kind === 'bill_of_supply') {
            throw new InvalidArgumentException('This INV-01 generator supports domestic B2B documents.');
        }
        $seller = self::party(
            $document->supplier_gstin, $details['supplier_name'], $details['supplier_address'], $sellerLocation
        );
        $buyer = self::party(
            $details['recipient_gstin'], $details['recipient_name'], $details['recipient_address'], $buyerLocation
        ) + ['Pos' => $details['place_of_supply']];
        $items = [];
        foreach ($details['lines'] as $index => $line) {
            $tax = $line['components'];
            $items[] = [
                'SlNo' => (string) ($index + 1),
                'PrdDesc' => $line['description'],
                'IsServc' => str_starts_with($line['hsn_sac'], '99') ? 'Y' : 'N',
                'HsnCd' => $line['hsn_sac'],
                'Qty' => $line['quantity'],
                'Unit' => $line['unit'],
                'UnitPrice' => round($line['taxable_value'] / $line['quantity'], 3),
                'TotAmt' => $line['taxable_value'],
                'AssAmt' => $line['taxable_value'],
                'GstRt' => array_sum(array_column(array_diff_key($tax, ['cess' => true]), 'rate')),
                'IgstAmt' => $tax['igst']['amount'] ?? 0,
                'CgstAmt' => $tax['cgst']['amount'] ?? 0,
                'SgstAmt' => $tax['sgst']['amount'] ?? $tax['utgst']['amount'] ?? 0,
                'CesRt' => $tax['cess']['rate'] ?? 0,
                'CesAmt' => $tax['cess']['amount'] ?? 0,
                'TotItemVal' => $line['invoice_value'],
            ];
        }
        $totals = [];
        foreach ([
            'AssVal' => 'AssAmt', 'CgstVal' => 'CgstAmt', 'SgstVal' => 'SgstAmt',
            'IgstVal' => 'IgstAmt', 'CesVal' => 'CesAmt', 'TotInvVal' => 'TotItemVal',
        ] as $header => $column) {
            $totals[$header] = round(array_sum(array_column($items, $column)), 2);
        }
        $payload = [
            'Version' => '1.1',
            'TranDtls' => [
                'TaxSch' => 'GST',
                'SupTyp' => 'B2B',
                'RegRev' => $details['reverse_charge'] ? 'Y' : 'N',
            ],
            'DocDtls' => [
                'Typ' => match ($document->kind) {
                    'invoice' => 'INV',
                    'credit_note' => 'CRN',
                    'debit_note' => 'DBN',
                },
                'No' => $document->number,
                'Dt' => CarbonImmutable::parse($document->document_date)->format('d/m/Y'),
            ],
            'SellerDtls' => $seller,
            'BuyerDtls' => $buyer,
            'ItemList' => $items,
            'ValDtls' => $totals,
        ];
        if ($details['original_document'] !== null) {
            $original = $details['original_document'];
            $payload['RefDtls']['PrecDocDtls'][] = [
                'InvNo' => $original['number'],
                'InvDt' => CarbonImmutable::parse($original['document_date'])->format('d/m/Y'),
            ];
        }

        return $payload;
    }

    /**
     * Store the signed response supplied by the application's IRP client.
     */
    public static function recordResponse(GstDocument $document, array $response): GstDocument
    {
        $document->entity->assertAccessible();
        $irn = $response['Irn'] ?? '';
        if ($document->direction !== 'outward' || $document->kind === 'bill_of_supply'
            || !is_string($irn) || !preg_match('/\A[a-f0-9]{64}\z/i', $irn)
            || empty($response['AckNo']) || empty($response['AckDt'])
            || !is_string($response['SignedInvoice'] ?? null) || $response['SignedInvoice'] === ''
            || !is_string($response['SignedQRCode'] ?? null) || $response['SignedQRCode'] === '') {
            throw new InvalidArgumentException('Provide an IRP response with IRN, acknowledgement, signed invoice and signed QR code.');
        }
        $irn = strtolower($irn);
        return $document->getConnection()->transaction(function () use ($document, $irn, $response) {
            $stored = GstDocument::query()->where('entity_id', $document->entity_id)->lockForUpdate()->findOrFail($document->id);
            if ($stored->irp_irn !== null && $stored->irp_irn !== $irn) {
                throw new InvalidArgumentException('The document already has a different IRN.');
            }
            if ($stored->irp_irn === null) {
                $stored->forceFill(['irp_irn' => $irn, 'irp_response' => $response])->save();
            }

            return $stored;
        });
    }

    private static function party(string $gstin, string $name, string $address, array $location): array
    {
        if (!is_string($location['city'] ?? null) || trim($location['city']) === ''
            || !preg_match('/\A[1-9][0-9]{5}\z/', (string) ($location['pin'] ?? ''))) {
            throw new InvalidArgumentException('Provide the city and Indian six-digit PIN for each party.');
        }

        return [
            'Gstin' => $gstin,
            'LglNm' => $name,
            'Addr1' => $address,
            'Loc' => $location['city'],
            'Pin' => (int) $location['pin'],
            'Stcd' => substr($gstin, 0, 2),
        ];
    }
}
