<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->index(['organization_id', 'created_at'], 'invoices_organization_id_created_at_index');
            $table->index(['organization_id', 'paid_at'], 'invoices_organization_id_paid_at_index');
        });

        Schema::table('vendors', function (Blueprint $table) {
            $table->index(['company_id', 'renewal_date'], 'vendors_company_id_renewal_date_index');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex('invoices_organization_id_created_at_index');
            $table->dropIndex('invoices_organization_id_paid_at_index');
        });

        Schema::table('vendors', function (Blueprint $table) {
            $table->dropIndex('vendors_company_id_renewal_date_index');
        });
    }
};
