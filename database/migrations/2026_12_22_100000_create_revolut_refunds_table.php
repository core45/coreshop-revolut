<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Refunds of Revolut Pay payments, each saved before it is sent.
 *
 * order_id has no foreign key: the record of money sent back stays when the order is deleted
 * for good, and Revolut may still be working on it.
 *
 * Guarded by Schema::hasTable so a re-run is safe.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('revolut_refunds')) {
            return;
        }

        Schema::create('revolut_refunds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            // The Revolut order the money goes back from.
            $table->string('payment_id', 100)->index();
            // The Revolut order of the refund itself, null until Revolut named it.
            $table->string('refund_id', 100)->nullable()->index();
            // Also sent as merchant_order_data.reference, to find the refund at Revolut.
            $table->string('idempotency_key', 50)->unique();
            // Minor units of 'currency'.
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3);
            // Whether staff asked for everything that was left.
            $table->boolean('is_full')->default(false);
            // The Revolut environment the payment was made in.
            $table->boolean('sandbox');
            // Core45\Revolut\Enums\RefundState; a string, never a database enum.
            $table->string('state', 50)->index();
            // Why the refund failed.
            $table->string('reason')->nullable();
            // Whether the result had to be found out after the answer to the request was lost.
            $table->boolean('was_unknown')->default(false);
            $table->timestamp('sent_at')->nullable();
            // When 'state' stopped being 'requested'.
            $table->timestamp('resolved_at')->nullable();
            // When the log was told that a person has to look for this refund.
            $table->timestamp('reported_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revolut_refunds');
    }
};
