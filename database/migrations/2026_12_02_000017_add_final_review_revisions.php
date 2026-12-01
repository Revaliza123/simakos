<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revisi hasil sidang UAS (masukan Pak Hery & Pak Arnold):
 * - penyesuaian denda oleh admin (dengan alasan),
 * - identitas pengirim & sidik jari bukti transfer agar bukti bayar tidak tertukar/dipakai ulang,
 * - riwayat pindah kamar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->boolean('late_fee_adjusted')->default(false)->after('late_fee');
            $table->string('late_fee_note', 255)->nullable()->after('late_fee_adjusted');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->string('sender_name', 100)->nullable()->after('proof_image');
            $table->string('sender_bank', 50)->nullable()->after('sender_name');
            $table->string('proof_hash', 64)->nullable()->index()->after('sender_bank');
        });

        Schema::create('room_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_room_id')->constrained('rooms');
            $table->foreignId('to_room_id')->constrained('rooms');
            $table->date('transfer_date');
            $table->string('reason', 255);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_transfers');

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['proof_hash']);
            $table->dropColumn(['sender_name', 'sender_bank', 'proof_hash']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['late_fee_adjusted', 'late_fee_note']);
        });
    }
};
