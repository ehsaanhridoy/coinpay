<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = config('coin-pay.table_name', 'coin_pay_invoices');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->id();
            $table->nullableMorphs('payable');
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('reference_id', 64)->unique();
            $table->string('network', 32)->index();
            $table->string('currency', 20);
            $table->string('wallet_address', 160);
            $table->string('contract_address', 160)->nullable();
            $table->decimal('base_amount', 18, 6);
            $table->decimal('expected_amount', 18, 6);
            $table->decimal('received_amount', 18, 6)->nullable();
            $table->decimal('credited_amount', 18, 6)->nullable();
            $table->decimal('exchange_rate', 18, 6)->nullable();
            $table->string('tx_hash', 160)->nullable()->index();
            $table->string('from_address', 160)->nullable();
            $table->string('status', 24)->default('pending')->index();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable()->index();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['network', 'status', 'expires_at']);
            $table->index(['network', 'expected_amount']);
        });
    }

    public function down(): void
    {
        $tableName = config('coin-pay.table_name', 'coin_pay_invoices');
        Schema::dropIfExists($tableName);
    }
};
