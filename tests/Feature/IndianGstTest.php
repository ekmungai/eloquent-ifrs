<?php

namespace IFRS\Tests\Feature;

use IFRS\India\GstInvoice;
use IFRS\India\GstEInvoice;
use IFRS\India\GstReturn;
use IFRS\India\ScheduleIII;
use IFRS\Models\Account;
use IFRS\Models\GstDocument;
use IFRS\Models\GstRate;
use IFRS\Models\LineItem;
use IFRS\Models\ReportingPeriod;
use IFRS\Models\Transaction;
use IFRS\Tests\TestCase;
use IFRS\Transactions\ClientInvoice;
use IFRS\Transactions\SupplierBill;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class IndianGstTest extends TestCase
{
    private const REGISTRATION = '27ABCDE1234F1Z5';
    private const SUPPLIER = '29ABCDE1234F1Z5';

    public function setUp(): void
    {
        parent::setUp();
        $entity = Auth::user()->entity;
        $entity->currency->update(['currency_code' => 'INR']);
        $entity->update(['year_start' => 4, 'locale' => 'en_IN']);
    }

    private function account(string $type): Account
    {
        return factory(Account::class)->create(['account_type' => $type, 'category_id' => null]);
    }

    private function invoice(array $overrides = []): array
    {
        return $overrides + [
            'registration' => self::REGISTRATION,
            'supplier_name' => 'Registered Supplier',
            'supplier_address' => 'Supplier address',
            'recipient_name' => 'Customer',
            'recipient_address' => 'Customer address',
            'place_of_supply' => '27',
            'document_date' => date('Y') . '-04-01',
            'number' => 'INV-1',
        ];
    }

    public function testInclusiveGstPostsSeparateComponentsOnAprilFirst(): void
    {
        $party = $this->account(Account::RECEIVABLE);
        $revenue = $this->account(Account::OPERATING_REVENUE);
        $cgst = $this->account(Account::CONTROL);
        $sgst = $this->account(Account::CONTROL);
        $rate = GstRate::create([
            'hsn_sac' => '8471',
            'classification' => 'taxable',
            'rate' => 18,
            'valid_from' => date('Y') . '-04-01',
        ]);
        $transaction = new ClientInvoice(['account_id' => $party->id, 'narration' => 'GST sale']);
        $document = GstInvoice::post($transaction, $this->invoice(['recipient_gstin' => self::SUPPLIER]), [[
            'item' => new LineItem(['account_id' => $revenue->id, 'amount' => 1180, 'vat_inclusive' => true]),
            'hsn_sac' => '8471',
            'description' => 'Computer',
            'unit' => 'NOS',
            'tax_accounts' => ['cgst' => $cgst->id, 'sgst' => $sgst->id],
        ], [
            'item' => new LineItem(['account_id' => $revenue->id, 'amount' => 118, 'vat_inclusive' => true]),
            'hsn_sac' => '8471',
            'description' => 'Computer component',
            'unit' => 'NOS',
            'tax_accounts' => ['cgst' => $cgst->id, 'sgst' => $sgst->id],
        ]]);

        $this->assertEquals(1298, $transaction->amount);
        $this->assertCount(2, $transaction->getLineItems());
        $this->assertEquals(1000, $document->details['lines'][0]['taxable_value']);
        $this->assertEquals($rate->id, $document->details['lines'][0]['rate_id']);
        $this->assertEquals(90, $document->details['lines'][0]['components']['cgst']['amount']);
        $this->assertEquals(-99, $sgst->closingBalance($document->document_date)[$this->reportingCurrencyId]);
        $this->assertSame($document->id, $transaction->fresh()->gstDocument->id);
        $payload = GstEInvoice::payload($document, ['city' => 'Mumbai', 'pin' => '400001'], [
            'city' => 'Bengaluru', 'pin' => '560001',
        ]);
        $this->assertEquals(1298, $payload['ValDtls']['TotInvVal']);
        $this->assertEquals(90, $payload['ItemList'][0]['CgstAmt']);
        $registered = GstEInvoice::recordResponse($document, [
            'Irn' => str_repeat('a', 64),
            'AckNo' => '123456789',
            'AckDt' => $document->document_date,
            'SignedInvoice' => 'example-signed-document',
            'SignedQRCode' => 'example-signed-code',
        ]);
        $this->assertSame('example-signed-code', $registered->irp_response['SignedQRCode']);

        $reports = GstReturn::prepare($document->entity, self::REGISTRATION, $document->tax_date, $document->tax_date);
        $this->assertEquals(99, $reports['gstr3b']['supplies']['3.1(a)']['cgst']);
        $this->assertEquals(1100, $reports['gstr1']['hsn_summary']['B2B|8471|NOS|18']['taxable_value']);
    }

    public function testReverseChargePostsIgstWithoutIncreasingVendorPayable(): void
    {
        $vendor = $this->account(Account::PAYABLE);
        $expense = $this->account(Account::OPERATING_EXPENSE);
        $input = $this->account(Account::CONTROL);
        $liability = $this->account(Account::CONTROL);
        $bill = new SupplierBill(['account_id' => $vendor->id, 'narration' => 'GST purchase']);
        $document = GstInvoice::post($bill, $this->invoice([
            'supplier_gstin' => self::SUPPLIER,
            'reverse_charge' => true,
        ]), [[
            'item' => new LineItem(['account_id' => $expense->id, 'amount' => 1000]),
            'hsn_sac' => '998313',
            'description' => 'Consulting',
            'unit' => 'OTH',
            'rate' => 18,
            'itc' => 'pending',
            'tax_accounts' => ['igst' => $input->id],
            'reverse_charge_accounts' => ['igst' => $liability->id],
        ]]);

        $this->assertEquals(1000, $bill->amount);
        $this->assertEquals(180, $input->closingBalance($document->document_date)[$this->reportingCurrencyId]);
        $this->assertEquals(-180, $liability->closingBalance($document->document_date)[$this->reportingCurrencyId]);
        $report = GstReturn::prepare($document->entity, self::REGISTRATION, $document->tax_date, $document->tax_date, [[
            'supplier_gstin' => self::SUPPLIER,
            'number' => 'INV-1',
            'document_date' => $document->document_date,
            'kind' => 'invoice',
            'taxes' => ['igst' => 180],
            'itc_available' => true,
        ]]);
        $this->assertEquals(180, $report['gstr3b']['supplies']['3.1(d)']['igst']);
        $this->assertEquals(0, $report['gstr3b']['matched_other_itc']['igst']);
        $this->assertSame('matched_available', $report['gstr2b_reconciliation'][0]['status']);
    }

    public function testDuplicateInvoiceRollsBackItsLedgerEntries(): void
    {
        $party = $this->account(Account::RECEIVABLE);
        $revenue = $this->account(Account::OPERATING_REVENUE);
        foreach ([1, 2] as $attempt) {
            try {
                GstInvoice::post(new ClientInvoice(['account_id' => $party->id, 'narration' => 'Sale']), $this->invoice(), [[
                    'item' => new LineItem(['account_id' => $revenue->id, 'amount' => 1000]),
                    'hsn_sac' => '8471',
                    'description' => 'Computer',
                    'unit' => 'NOS',
                    'classification' => 'exempt',
                ]]);
            } catch (QueryException $exception) {
                $this->assertSame(2, $attempt);
            }
        }
        $this->assertSame(1, GstDocument::count());
        $this->assertSame(1, Transaction::count());
    }

    public function testAuditTrailCapturesDirectEditsAndRejectsDeletion(): void
    {
        $account = $this->account(Account::CONTROL);
        $audit = DB::table(config('ifrs.table_prefix') . 'accounting_audit_entries');
        DB::table($account->getTable())->where('id', $account->id)->update(['name' => 'Updated audit name']);
        $audit = $audit->where('entity_id', $account->entity_id)->where('record_table', 'accounts')
            ->where('record_id', $account->id)->where('operation', 'UPDATE');
        $entry = $audit->orderByDesc('id')->first();
        $this->assertSame($account->name, json_decode($entry->before_values, true)['name']);
        $this->assertSame('Updated audit name', json_decode($entry->after_values, true)['name']);
        $this->assertNotEmpty($entry->changed_at);

        $this->expectException(QueryException::class);
        $audit->delete();
    }

    public function testScheduleIIIShowsCurrentAndPreviousFinancialYears(): void
    {
        $entity = Auth::user()->entity;
        $entity->update(['india_reporting_framework' => 'IND_AS']);
        $year = (int) date('Y');
        factory(ReportingPeriod::class)->create(['calendar_year' => $year - 1, 'entity_id' => $entity->id]);
        $party = $this->account(Account::RECEIVABLE);
        $revenue = $this->account(Account::OPERATING_REVENUE);
        foreach ([$year - 1 => 500, $year => 1000] as $calendarYear => $amount) {
            $transaction = new ClientInvoice([
                'account_id' => $party->id,
                'transaction_date' => "$calendarYear-04-01",
                'narration' => 'First-day invoice',
            ]);
            $transaction->addLineItem(new LineItem(['account_id' => $revenue->id, 'amount' => $amount]));
            $transaction->post();
        }
        $report = ScheduleIII::prepare($entity, $year, 'II', [
            $party->id => ['section' => 'current_assets', 'line' => 'Trade receivables', 'note' => 1],
            $revenue->id => ['section' => 'revenue_from_operations', 'line' => 'Sale of goods'],
        ], [1 => ['policy' => 'Trade receivables are subject to impairment review.']]);

        $this->assertEquals(1000, $report['totals']['current']['profit_for_period']);
        $this->assertEquals(500, $report['totals']['previous']['profit_for_period']);
        $this->assertEquals(500, $report['balance_sheet']['current_assets']['Trade receivables']['previous']);
        $this->assertSame([], $report['unmapped_accounts']);
    }
}
