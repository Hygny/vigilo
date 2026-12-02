<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vigilo como ferramenta INTERNA (decisão de 2026-12-02):
 *
 * - `organizations.interna`: as organizações da própria empresa. Os admins
 *   delas (e o super-admin) podem ver dados sensíveis de pessoa física — CPF
 *   completo, quando a fonte aberta o publica — para recuperação de crédito.
 *   Definido só pelo super-admin (fora do $fillable).
 * - `consultas_sensiveis`: registro de CADA exibição de dado sensível (quem,
 *   de qual organização, quando, em que tela, qual CPF/alvo, IP) — a
 *   rastreabilidade que a LGPD pede para esse tratamento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->boolean('interna')->default(false)->after('suspended_at');
        });

        Schema::create('consultas_sensiveis', function (Blueprint $table): void {
            $table->id();
            // Referências soltas (sem FK) + e-mail/nome copiados: o registro sobrevive
            // à exclusão do usuário/org e continua dizendo QUEM consultou.
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('user_email')->nullable();
            $table->string('user_nome')->nullable();
            $table->unsignedBigInteger('organization_id')->nullable();
            // Super-admin personificando o usuário: a consulta é dele, não só do personificado.
            $table->unsignedBigInteger('impersonator_id')->nullable();
            $table->string('impersonator_email')->nullable();
            $table->string('contexto', 40); // tela/rotina que exibiu o dado
            $table->char('cpf', 11)->nullable()->index();
            $table->string('alvo', 120)->nullable(); // o que foi consultado quando não é um CPF (ex.: sócios de um CNPJ)
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consultas_sensiveis');

        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropColumn('interna');
        });
    }
};
