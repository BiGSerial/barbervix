<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Acerto da comissão e recibo assinado pelo profissional (entrega 1.14). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commission_payouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('professional_id')->constrained()->restrictOnDelete();
            $table->integer('number');
            $table->date('period_from');
            $table->date('period_to');
            $table->bigInteger('commission_cents');
            $table->bigInteger('bonus_cents')->default(0);
            $table->bigInteger('advance_cents')->default(0);
            $table->bigInteger('net_cents');
            $table->string('method', 10);
            $table->date('paid_on');
            $table->string('note', 200)->nullable();
            $table->string('status', 20)->default('pending_signature');
            $table->jsonb('document');
            $table->char('document_hash', 64);
            $table->foreignUuid('issued_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('issued_at');
            $table->timestampTz('signed_at')->nullable();
            $table->foreignUuid('signed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('signer_name', 120)->nullable();
            $table->string('signer_ip', 45)->nullable();
            $table->string('signer_user_agent', 255)->nullable();
            $table->text('signature_image')->nullable(); // PNG em base64
            $table->char('signature_image_hash', 64)->nullable();
            $table->char('evidence_hash', 64)->nullable();
            $table->timestampTz('disputed_at')->nullable();
            $table->string('dispute_reason', 300)->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancel_reason', 200)->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'number']);
            $table->index(['professional_id', 'issued_at']);
            $table->index(['unit_id', 'issued_at']);
        });
        DB::statement("ALTER TABLE commission_payouts ADD CONSTRAINT commission_payouts_check CHECK (
            net_cents > 0 AND bonus_cents >= 0 AND advance_cents >= 0 AND period_from <= period_to
            AND method IN ('cash', 'pix', 'transfer', 'other')
            AND status IN ('pending_signature', 'signed', 'disputed', 'cancelled')
            AND (status <> 'signed' OR (signed_at IS NOT NULL AND evidence_hash IS NOT NULL AND signature_image IS NOT NULL)))");

        Schema::create('commission_payout_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('payout_id')->constrained('commission_payouts')->cascadeOnDelete();
            $table->string('kind', 10);
            $table->string('description', 120);
            $table->bigInteger('amount_cents');
            $table->timestampTz('created_at');
        });
        DB::statement("ALTER TABLE commission_payout_lines ADD CONSTRAINT commission_payout_lines_check CHECK (kind IN ('advance', 'bonus') AND amount_cents BETWEEN 1 AND 10000000)");

        Schema::table('commission_entries', function (Blueprint $table) {
            $table->foreignUuid('payout_id')->nullable()->constrained('commission_payouts')->restrictOnDelete();
            $table->index(['professional_id', 'payout_id']);
        });
        // Assinado é definitivo: o banco recusa mudar documento, valores ou assinatura depois (R6, R8).
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION commission_payouts_signed_guard() RETURNS trigger AS $$
            BEGIN
                IF OLD.status = 'signed' THEN
                    RAISE EXCEPTION 'commission payout % is signed and cannot change', OLD.id;
                END IF;
                IF NEW.document_hash <> OLD.document_hash OR NEW.net_cents <> OLD.net_cents THEN
                    RAISE EXCEPTION 'commission payout % document cannot change', OLD.id;
                END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;
            CREATE TRIGGER commission_payouts_signed_guard BEFORE UPDATE ON commission_payouts
                FOR EACH ROW EXECUTE FUNCTION commission_payouts_signed_guard();
            CREATE OR REPLACE FUNCTION commission_payouts_no_delete() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'commission payouts are never deleted';
            END $$ LANGUAGE plpgsql;
            CREATE TRIGGER commission_payouts_no_delete BEFORE DELETE ON commission_payouts
                FOR EACH ROW EXECUTE FUNCTION commission_payouts_no_delete();
        SQL);
    }

    public function down(): void
    {
        Schema::table('commission_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payout_id');
        });
        DB::unprepared('DROP TRIGGER IF EXISTS commission_payouts_no_delete ON commission_payouts; DROP FUNCTION IF EXISTS commission_payouts_no_delete();');
        DB::unprepared('DROP TRIGGER IF EXISTS commission_payouts_signed_guard ON commission_payouts; DROP FUNCTION IF EXISTS commission_payouts_signed_guard();');
        Schema::dropIfExists('commission_payout_lines');
        Schema::dropIfExists('commission_payouts');
    }
};
