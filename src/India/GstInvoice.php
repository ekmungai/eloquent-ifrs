<?php

namespace IFRS\India;

use Carbon\CarbonImmutable;
use IFRS\Models\Account;
use IFRS\Models\Entity;
use IFRS\Models\GstDocument;
use IFRS\Models\GstRate;
use IFRS\Models\LineItem;
use IFRS\Models\Transaction;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

final class GstInvoice
{
    public const COMPONENTS = ['cgst', 'sgst', 'utgst', 'igst', 'cess'];

    /**
     * Post an INR invoice or credit note, with its tax snapshot, in one commit.
     *
     * @param array $lines Each entry contains a new LineItem under 'item'.
     */
    public static function post(Transaction $transaction, array $invoice, array $lines): GstDocument
    {
        [$direction, $defaultKind] = match ($transaction->transaction_type) {
            Transaction::IN, Transaction::CS => ['outward', 'invoice'],
            Transaction::BL, Transaction::CP => ['inward', 'invoice'],
            Transaction::CN => ['outward', 'credit_note'],
            Transaction::DN => ['inward', 'credit_note'],
            default => throw new InvalidArgumentException('Use an invoice, sale, purchase, bill or credit adjustment.'),
        };
        if ($transaction->exists || $transaction->compound || $transaction->getLineItems() || !$lines) {
            throw new InvalidArgumentException('Provide a new non-compound transaction and at least one GST line.');
        }
        $kind = $invoice['kind'] ?? $defaultKind;
        if ($kind !== $defaultKind && !($defaultKind === 'invoice' && $kind === 'debit_note')) {
            throw new InvalidArgumentException('Use a credit adjustment to reduce an invoice or a new debit note to increase it.');
        }

        $entity = $transaction->entity_id === null
            ? Auth::user()?->entity
            : Entity::findOrFail($transaction->entity_id);
        if ($entity === null) {
            throw new InvalidArgumentException('A reporting entity is required.');
        }
        $entity->assertAccessible();
        $registration = self::gstin($invoice['registration'] ?? null);
        $outward = $direction === 'outward';
        $supplier = $outward ? $registration : self::gstin($invoice['supplier_gstin'] ?? null);
        $recipient = $outward && empty($invoice['recipient_gstin'])
            ? null
            : ($outward ? self::gstin($invoice['recipient_gstin']) : $registration);
        $number = $invoice['number'] ?? '';
        if (!is_string($number) || !preg_match('/\A[A-Za-z0-9\/-]{1,16}\z/', $number)) {
            throw new InvalidArgumentException('Use a GST document number of 1 to 16 letters, digits, slashes or hyphens.');
        }
        $number = strtoupper($number);
        $documentDate = self::date($invoice['document_date'] ?? null);
        $taxDate = self::date($invoice['tax_date'] ?? $documentDate->toDateString());
        $year = $documentDate->year - (int) ($documentDate->month < 4);
        $place = $invoice['place_of_supply'] ?? '';
        if (!is_string($place) || !preg_match('/\A(?:0[1-9]|[1-3][0-9]|96|97)\z/', $place)) {
            throw new InvalidArgumentException('Supply the two-digit GST place-of-supply code.');
        }
        $supply = $invoice['supply'] ?? 'domestic';
        if (!in_array($supply, ['domestic', 'export', 'sez'], true)
            || ($supply === 'export' && (!$outward || $place !== '96'))
            || ($supply !== 'export' && $place === '96')) {
            throw new InvalidArgumentException('Supply type and place of supply are inconsistent.');
        }
        $reverseCharge = (bool) ($invoice['reverse_charge'] ?? false);
        if ($reverseCharge && $supply !== 'domestic') {
            throw new InvalidArgumentException('Use the domestic reverse-charge workflow for this document.');
        }
        $interstate = $supply !== 'domestic' || substr($supplier, 0, 2) !== $place;
        $stateTax = in_array($place, ['04', '25', '26', '31', '35', '38'], true) ? 'utgst' : 'sgst';

        $supplierName = self::requiredText($invoice, 'supplier_name');
        $supplierAddress = self::requiredText($invoice, 'supplier_address');
        $recipientName = self::requiredText($invoice, 'recipient_name');
        $recipientAddress = self::requiredText($invoice, 'recipient_address');
        $deliveryAddress = $invoice['delivery_address'] ?? $recipientAddress;
        $original = self::original($entity, $invoice, $registration, $supplier, $recipient, $kind);
        if ($original !== null && ($original->document_date > $documentDate->toDateString()
            || $original->details['place_of_supply'] !== $place
            || $original->details['reverse_charge'] !== $reverseCharge)) {
            throw new InvalidArgumentException('The adjustment date, place of supply and reverse charge must agree with the original invoice.');
        }

        $transaction->entity_id = $entity->id;
        $transaction->exchange_rate_id ??= $entity->default_rate->id;
        $transaction->currency_id ??= $transaction->exchangeRate?->currency_id;
        if ($transaction->currency?->currency_code !== 'INR'
            || $transaction->exchangeRate?->currency_id != $transaction->currency_id
            || $transaction->exchangeRate?->entity_id != $entity->id
            || $transaction->account?->entity_id != $entity->id) {
            throw new InvalidArgumentException('Provide an INR transaction with accounts and exchange rate belonging to the entity.');
        }
        $transaction->transaction_date = self::date($invoice['posting_date'] ?? $documentDate->toDateString())->toDateString();

        $snapshots = [];
        $items = [];
        foreach ($lines as $line) {
            $item = $line['item'] ?? null;
            if (!$item instanceof LineItem || $item->exists || $item->getVats()
                || $item->account?->entity_id != $entity->id || $item->gst_details !== null
                || in_array($item, $items, true)) {
                throw new InvalidArgumentException('Each GST line requires a different new item and a ledger account belonging to the entity.');
            }
            $snapshots[] = self::line($item, $line, [
                'tax_date' => $taxDate,
                'interstate' => $interstate,
                'state_tax' => $stateTax,
                'outward' => $outward,
                'reverse_charge' => $reverseCharge,
                'supply' => $supply,
                'party_account_id' => (int) $transaction->account_id,
            ], $entity);
            $items[] = $item;
        }
        if ($outward && $kind === 'invoice' && !$reverseCharge
            && !array_intersect(['taxable', 'zero_rated'], array_column($snapshots, 'classification'))) {
            $kind = 'bill_of_supply';
        }
        $details = [
            'supplier_name' => $supplierName,
            'supplier_address' => $supplierAddress,
            'recipient_gstin' => $recipient,
            'recipient_name' => $recipientName,
            'recipient_address' => $recipientAddress,
            'delivery_address' => $deliveryAddress,
            'place_of_supply' => $place,
            'supply' => $supply,
            'interstate' => $interstate,
            'reverse_charge' => $reverseCharge,
            'original_document' => $original?->only(['id', 'number', 'document_date']),
            'lines' => $snapshots,
        ];

        return $transaction->getConnection()->transaction(function () use (
            $transaction, $entity, $items, $snapshots, $registration, $supplier, $year,
            $number, $documentDate, $taxDate, $direction, $kind, $details
        ) {
            // Serialize GST posting for an entity, including its ordinary ledger sequence.
            Entity::query()->whereKey($entity->id)->lockForUpdate()->firstOrFail();
            foreach ($items as $index => $item) {
                $item->entity_id = $entity->id;
                $item->gst_details = $snapshots[$index];
                $transaction->addLineItem($item);
            }
            $transaction->gst_posted = true;
            $transaction->post();

            $document = new GstDocument();
            $document->forceFill([
                'entity_id' => $entity->id,
                'transaction_id' => $transaction->id,
                'registration' => $registration,
                'supplier_gstin' => $supplier,
                'financial_year' => $year,
                'number' => $number,
                'document_date' => $documentDate->toDateString(),
                'tax_date' => $taxDate->toDateString(),
                'direction' => $direction,
                'kind' => $kind,
                'details' => $details,
            ])->save();
            $transaction->setRelation('gstDocument', $document);

            return $document;
        });
    }

    private static function line(LineItem $item, array $line, array $context, Entity $entity): array
    {
        $taxDate = $context['tax_date'];
        $outward = $context['outward'];
        $reverseCharge = $context['reverse_charge'];
        $supply = $context['supply'];
        $code = $line['hsn_sac'] ?? '';
        if (!is_string($code) || !preg_match('/\A(?:[0-9]{4}|[0-9]{6}|[0-9]{8})\z/', $code)) {
            throw new InvalidArgumentException('Provide a four-, six- or eight-digit HSN/SAC.');
        }
        $rateId = null;
        if (!isset($line['rate']) && !isset($line['classification'])) {
            $date = $taxDate->toDateString();
            $rates = GstRate::query()->where('entity_id', $entity->id)->where('hsn_sac', $code)
                ->where('valid_from', '<=', $date)
                ->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $date))
                ->limit(2)->get();
            if ($rates->count() !== 1) {
                throw new InvalidArgumentException("Configure exactly one effective GST rate for HSN/SAC $code on $date.");
            }
            $rateId = $rates->first()->id;
            $line += $rates->first()->only(['rate', 'cess_rate', 'classification', 'valid_from', 'valid_to']);
        }
        $classification = $line['classification'] ?? 'taxable';
        $rate = self::rate($line['rate'] ?? 0);
        $cess = self::rate($line['cess_rate'] ?? 0);
        if (!in_array($classification, ['taxable', 'zero_rated', 'exempt', 'nil_rated', 'non_gst'], true)
            || ($supply === 'domestic' && $classification === 'zero_rated')
            || ($supply === 'export' && $classification !== 'zero_rated')
            || (in_array($classification, ['exempt', 'nil_rated', 'non_gst'], true) && ($rate > 0 || $cess > 0))
            || ($classification === 'taxable' && $rate === 0.0)) {
            throw new InvalidArgumentException('GST classification and rates are inconsistent.');
        }
        if ((isset($line['valid_from']) && $taxDate->lt(self::date($line['valid_from'])))
            || (isset($line['valid_to']) && $taxDate->gt(self::date($line['valid_to'])))) {
            throw new InvalidArgumentException('The supplied GST rate is outside its effective dates.');
        }
        $rates = $context['interstate']
            ? ['igst' => $rate]
            : ['cgst' => $rate / 2, $context['state_tax'] => $rate / 2];
        $rates = array_filter($rates + ['cess' => $cess]);
        $quantity = (float) $item->quantity;
        $value = (float) $item->amount * $quantity;
        if (!is_finite($value) || $quantity <= 0 || $item->amount < 0
            || ($item->vat_inclusive && $reverseCharge)) {
            throw new InvalidArgumentException('The line requires a non-negative amount and a positive quantity. Reverse charge requires an exclusive price.');
        }
        $credit = $line['itc'] ?? null;
        if (!$outward && $rates && !in_array($credit, ['pending', 'eligible', 'ineligible'], true)) {
            throw new InvalidArgumentException('Specify pending, eligible or ineligible input tax credit for each taxable purchase line.');
        }

        $description = self::requiredText($line, 'description');
        $unit = self::requiredText($line, 'unit');
        $base = $item->vat_inclusive ? $value / (1 + array_sum($rates) / 100) : round($value, 2);
        $components = [];
        foreach ($rates as $component => $componentRate) {
            $amount = round($base * $componentRate / 100, 2);
            $postsTax = $amount > 0 && !($outward && $reverseCharge);
            $payableAccount = null;
            $taxAccount = null;
            if ($postsTax) {
                $taxAccount = $credit === 'ineligible' && !$outward
                    ? (int) $item->account_id
                    : self::controlAccount($entity, $line['tax_accounts'][$component] ?? null);
                if ($reverseCharge) {
                    $payableAccount = self::controlAccount($entity, $line['reverse_charge_accounts'][$component] ?? null);
                    if ($payableAccount === $taxAccount) {
                        throw new InvalidArgumentException('Reverse-charge liability and input tax need different accounts.');
                    }
                }
                if ($payableAccount === null && $taxAccount === $context['party_account_id']) {
                    throw new InvalidArgumentException('GST and party accounts must be different.');
                }
            }
            $components[$component] = [
                'rate' => $componentRate,
                'amount' => $outward && $reverseCharge ? 0.0 : $amount,
                'tax_account_id' => $taxAccount,
                'payable_account_id' => $payableAccount,
            ];
        }
        $tax = array_sum(array_column($components, 'amount'));
        $taxableValue = $item->vat_inclusive ? round($value - $tax, 2) : $base;

        return [
            'hsn_sac' => $code,
            'rate_id' => $rateId,
            'classification' => $classification,
            'description' => $description,
            'unit' => $unit,
            'quantity' => $quantity,
            'taxable_value' => $taxableValue,
            'invoice_value' => round($taxableValue + ($reverseCharge ? 0 : $tax), 2),
            'components' => $components,
            'itc' => $outward || !$rates ? null : $credit,
        ];
    }

    private static function original(
        Entity $entity,
        array $invoice,
        string $registration,
        string $supplier,
        ?string $recipient,
        string $kind
    ): ?GstDocument {
        if ($kind === 'invoice') {
            return null;
        }
        $original = GstDocument::query()->where('entity_id', $entity->id)
            ->where('registration', $registration)->where('supplier_gstin', $supplier)
            ->where('kind', 'invoice')->find($invoice['original_document_id'] ?? 0);
        if ($original === null || $original->details['recipient_gstin'] !== $recipient) {
            throw new InvalidArgumentException('An adjustment needs the original invoice for the same supplier and recipient.');
        }

        return $original;
    }

    private static function controlAccount(Entity $entity, mixed $id): int
    {
        $account = Account::query()->where('entity_id', $entity->id)->where('account_type', Account::CONTROL)
            ->find(is_scalar($id) ? $id : 0);
        if ($account === null) {
            throw new InvalidArgumentException('Provide an entity-owned control account for each GST component.');
        }

        return (int) $account->id;
    }

    private static function gstin(mixed $gstin): string
    {
        if (!is_string($gstin)
            || !preg_match('/\A(?:0[1-9]|[12][0-9]|3[0-8]|97)[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]\z/', $gstin)) {
            throw new InvalidArgumentException('Provide a GSTIN in its 15-character registration format.');
        }

        return $gstin;
    }

    private static function date(mixed $date): CarbonImmutable
    {
        if (!is_string($date) || !preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException('Provide a date in YYYY-MM-DD format.');
        }

        return CarbonImmutable::parse($date);
    }

    private static function rate(mixed $rate): float
    {
        if (!is_numeric($rate) || !is_finite((float) $rate) || $rate < 0 || $rate > 100) {
            throw new InvalidArgumentException('Provide a valid GST percentage rate.');
        }

        return (float) $rate;
    }

    private static function requiredText(array $data, string $key): string
    {
        if (!isset($data[$key]) || !is_string($data[$key]) || trim($data[$key]) === '') {
            throw new InvalidArgumentException("Provide $key.");
        }

        return trim($data[$key]);
    }
}
