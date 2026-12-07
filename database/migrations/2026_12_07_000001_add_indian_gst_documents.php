<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $prefix = config('ifrs.table_prefix');
        Schema::table($prefix . 'line_items', function (Blueprint $table) {
            $table->json('gst_details')->nullable();
        });
        Schema::table($prefix . 'transactions', function (Blueprint $table) {
            $table->boolean('gst_posted')->default(false);
        });
        Schema::table($prefix . 'entities', function (Blueprint $table) {
            $table->string('india_reporting_framework', 6)->nullable();
        });
        Schema::create($prefix . 'gst_rates', function (Blueprint $table) use ($prefix) {
            $table->id();
            $table->foreignId('entity_id')->constrained($prefix . 'entities');
            $table->string('hsn_sac', 8);
            $table->string('classification', 12);
            $table->decimal('rate', 7, 4);
            $table->decimal('cess_rate', 7, 4)->default(0);
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->unique(['entity_id', 'hsn_sac', 'valid_from'], $prefix . 'gst_rate_effective_unique');
        });
        Schema::create($prefix . 'gst_documents', function (Blueprint $table) use ($prefix) {
            $table->id();
            $table->foreignId('entity_id')->constrained($prefix . 'entities');
            $table->foreignId('transaction_id')->unique()->constrained($prefix . 'transactions');
            $table->string('registration', 15);
            $table->string('supplier_gstin', 15);
            $table->unsignedSmallInteger('financial_year');
            $table->string('number', 16);
            $table->date('document_date');
            $table->date('tax_date');
            $table->string('direction', 8);
            $table->string('kind', 16);
            $table->json('details');
            $table->string('irp_irn', 64)->nullable()->unique($prefix . 'gst_irn_unique');
            $table->json('irp_response')->nullable();
            $table->unique(
                ['entity_id', 'registration', 'supplier_gstin', 'financial_year', 'kind', 'number'],
                $prefix . 'gst_document_number_unique'
            );
            $table->index(['entity_id', 'registration', 'tax_date'], $prefix . 'gst_tax_period_index');
        });
    }

    public function down(): void
    {
        $prefix = config('ifrs.table_prefix');
        Schema::dropIfExists($prefix . 'gst_documents');
        Schema::dropIfExists($prefix . 'gst_rates');
        Schema::table($prefix . 'entities', function (Blueprint $table) {
            $table->dropColumn('india_reporting_framework');
        });
        Schema::table($prefix . 'transactions', function (Blueprint $table) {
            $table->dropColumn('gst_posted');
        });
        Schema::table($prefix . 'line_items', function (Blueprint $table) {
            $table->dropColumn('gst_details');
        });
    }
};
