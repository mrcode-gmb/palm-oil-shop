<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('creditors', function (Blueprint $table) {
            $table->string('client_request_key', 64)->nullable()->after('balance');
            $table->index(['business_id', 'client_request_key'], 'creditors_business_client_key_idx');
        });

        Schema::table('creditor_transactions', function (Blueprint $table) {
            $table->string('client_request_key', 64)->nullable()->after('running_balance');
            $table->index(['creditor_id', 'client_request_key'], 'creditor_tx_creditor_client_key_idx');
        });
    }

    public function down(): void
    {
        Schema::table('creditors', function (Blueprint $table) {
            $table->dropIndex('creditors_business_client_key_idx');
            $table->dropColumn('client_request_key');
        });

        Schema::table('creditor_transactions', function (Blueprint $table) {
            $table->dropIndex('creditor_tx_creditor_client_key_idx');
            $table->dropColumn('client_request_key');
        });
    }
};
