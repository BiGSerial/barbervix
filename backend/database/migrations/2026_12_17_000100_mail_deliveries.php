<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1.40 (M1–M4): linha do tempo de cada e-mail transacional (pedido → aceito pelo provedor → entregue
 * ou devolvido). Banco central. Sem destinatário, assunto ou corpo: só tipo, barbearia e horários.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary(); // vai no cabeçalho x-smtplw e volta no aviso da KingHost
            $table->uuid('organization_id')->nullable()->index(); // null = e-mail da plataforma
            $table->string('kind', 60);
            $table->string('mailer', 30);
            $table->string('status', 12)->index(); // requested, sent, delivered, bounced, failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('requested_at')->index();
            $table->timestampTz('sent_at')->nullable();
            $table->unsignedInteger('send_ms')->nullable(); // tempo da chamada ao provedor
            $table->string('provider_message_id', 80)->nullable()->index();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('bounced_at')->nullable();
            $table->string('bounce_code', 20)->nullable();
            $table->string('bounce_description', 200)->nullable();
            $table->timestampTz('failed_at')->nullable();
            $table->string('failure', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_deliveries');
    }
};
