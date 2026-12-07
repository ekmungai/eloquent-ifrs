<?php

use IFRS\Support\AccountingAuditTrail;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $prefix = config('ifrs.table_prefix');
        Schema::create($prefix . 'accounting_audit_entries', function (Blueprint $table) use ($prefix) {
            $table->id();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('record_table', 64);
            $table->unsignedBigInteger('record_id');
            $table->string('operation', 6);
            $table->dateTime('changed_at', 6);
            $table->json('before_values')->nullable();
            $table->json('after_values')->nullable();
            $table->index(['entity_id', 'id'], $prefix . 'audit_entity_id_index');
        });
        (new AccountingAuditTrail(DB::connection(), $prefix))->install();
    }

    public function down(): void
    {
        $prefix = config('ifrs.table_prefix');
        (new AccountingAuditTrail(DB::connection(), $prefix))->uninstall();
        Schema::dropIfExists($prefix . 'accounting_audit_entries');
    }
};
