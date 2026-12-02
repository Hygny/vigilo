<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pessoas físicas devedoras monitoradas (Vigilo interno, 2026-12-02): a
 * varredura diária avisa quando surge um bem NOVO em nome delas (participação
 * societária, ações, direito minerário, usina, aeronave). Só para quem pode ver
 * dado sensível.
 *
 * - `pessoas_monitoradas.cpf` guarda o CPF completo CIFRADO (cast `encrypted`):
 *   é preciso para casar a CVM; as fontes mascaradas casam por `cpf_meio` +
 *   `nome_norm`, que também são a chave única por organização.
 * - `pessoa_monitorada_itens`: o conhecido (base de comparação), como o
 *   `recuperacao_itens` das empresas.
 * - `pessoa_monitorada_alertas`: o que surgiu de novo (sem CPF; a descrição é
 *   o bem, não a pessoa).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pessoas_monitoradas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->text('cpf'); // cifrado
            $table->char('cpf_meio', 6);
            $table->string('nome', 200);
            $table->string('nome_norm', 200);
            $table->foreignId('criado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('desde');
            $table->timestamp('synced_at')->nullable();
            $table->string('tipos', 255)->nullable(); // tipos com linha de base
            $table->timestamps();

            $table->unique(['organization_id', 'cpf_meio', 'nome_norm'], 'pessoas_monitoradas_chave_unique');
        });

        Schema::create('pessoa_monitorada_itens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pessoa_monitorada_id')->constrained('pessoas_monitoradas')->cascadeOnDelete();
            $table->string('tipo', 30);
            $table->string('chave', 120);
            $table->timestamp('visto_em');
            $table->unsignedTinyInteger('ausencias')->default(0);

            $table->unique(['pessoa_monitorada_id', 'tipo', 'chave'], 'pm_itens_chave_unique');
        });

        Schema::create('pessoa_monitorada_alertas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pessoa_monitorada_id')->constrained('pessoas_monitoradas')->cascadeOnDelete();
            $table->string('tipo', 30);
            $table->string('chave', 120);
            $table->string('descricao', 300);
            $table->boolean('grave')->default(false);
            $table->timestamp('detectado_em');
            $table->timestamp('visto_em')->nullable();

            // Nome curto: o automático passa dos 64 caracteres do MySQL.
            $table->index(['pessoa_monitorada_id', 'detectado_em'], 'pm_alertas_pessoa_data_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pessoa_monitorada_alertas');
        Schema::dropIfExists('pessoa_monitorada_itens');
        Schema::dropIfExists('pessoas_monitoradas');
    }
};
