<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const APPLICATIONS = [
        'lease_applications', 'mining_applications', 'environment_projects', 'ppt_applications',
        'ec_certificates', 'ec_compliances', 'dgps_surveys', 'drone_surveys',
    ];

    public function up(): void
    {
        foreach (self::APPLICATIONS as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->date('payment_transaction_date')->nullable());
        }
        Schema::create('advance_invoice_sequences', function (Blueprint $t) {
            $t->unsignedInteger('year')->primary();
            $t->unsignedBigInteger('last_number');
        });
        Schema::create('advance_invoices', function (Blueprint $t) {
            $t->id();
            $t->string('module', 24);
            $t->unsignedBigInteger('application_id');
            $t->index(['module', 'application_id']);
            $t->uuid('submission_token')->unique();
            $t->string('invoice_no')->unique();
            $t->date('invoice_date');
            $t->decimal('grand_total', 16, 2);
            $t->json('details');
            $t->longText('seal')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advance_invoices');
        Schema::dropIfExists('advance_invoice_sequences');
        foreach (self::APPLICATIONS as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('payment_transaction_date'));
        }
    }
};
