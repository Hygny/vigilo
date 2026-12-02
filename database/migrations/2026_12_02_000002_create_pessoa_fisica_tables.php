<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dados de PESSOA FÍSICA das fontes abertas, para a recuperação de crédito do
 * Vigilo interno (decisão de 2026-12-02). Só são exibidos a quem pode ver dado
 * sensível (gate `ver-dados-sensiveis`), com cada exibição auditada.
 *
 * - CPF completo onde a fonte o publica: sanções da CGU (CEIS/CNEP) e
 *   acionistas da CVM.
 * - Só os 6 dígitos do meio + o nome onde a fonte mascara: titulares de
 *   processos minerários (ANM) e agentes de usinas (ANEEL).
 *
 * `cpf_meio` + `nome_norm` (NomeSocio::norm) é a chave que liga a pessoa entre
 * as fontes; recarregadas junto com a cópia de cada fonte (troca total).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pf_sancoes_cgu', function (Blueprint $table): void {
            $table->id();
            $table->string('fonte', 8);
            $table->string('codigo', 40)->nullable();
            $table->char('cpf', 11)->index();
            $table->char('cpf_meio', 6);
            $table->string('nome', 200)->nullable();
            $table->string('nome_norm', 200)->nullable();
            $table->text('categoria')->nullable();
            $table->text('orgao')->nullable();
            $table->string('uf_orgao', 2)->nullable();
            $table->string('esfera', 40)->nullable();
            $table->date('data_inicio')->nullable();
            $table->date('data_fim')->nullable();
            $table->decimal('valor_multa', 16, 2)->nullable();
            $table->string('processo', 120)->nullable();
            $table->index(['cpf_meio', 'nome_norm']);
            $table->index('fonte');
        });

        Schema::create('pf_acoes_cvm', function (Blueprint $table): void {
            $table->id();
            $table->char('cpf', 11)->index();
            $table->char('cpf_meio', 6);
            $table->string('nome', 200)->nullable();
            $table->string('nome_norm', 200)->nullable();
            $table->char('cnpj_companhia', 14);
            $table->string('companhia', 200);
            $table->decimal('percentual', 9, 6)->nullable();
            $table->unsignedBigInteger('quantidade')->nullable();
            $table->boolean('controlador')->default(false);
            $table->date('data_referencia')->nullable();
            // false = a pessoa é sócia da HOLDING (`cnpj_companhia`) que é acionista da companhia aberta `via_companhia`.
            $table->boolean('direta')->default(true);
            $table->string('via_companhia', 200)->nullable();
            $table->unique(['cpf', 'cnpj_companhia']);
            $table->index(['cpf_meio', 'nome_norm']);
        });

        Schema::create('pf_minerarios', function (Blueprint $table): void {
            $table->id();
            $table->char('cpf_meio', 6);
            $table->string('nome', 200)->nullable();
            $table->string('nome_norm', 200)->nullable();
            $table->string('processo', 20);
            $table->string('fase', 60);
            $table->string('substancias', 300)->nullable();
            $table->string('municipios', 500)->nullable();
            $table->string('usos', 200)->nullable();
            $table->index(['cpf_meio', 'nome_norm']);
        });

        Schema::create('pf_usinas', function (Blueprint $table): void {
            $table->id();
            $table->char('cpf_meio', 6);
            $table->string('nome', 200)->nullable();
            $table->string('nome_norm', 200)->nullable();
            $table->string('ceg', 40);
            $table->string('usina', 200)->nullable();
            $table->decimal('participacao', 7, 4)->nullable();
            $table->string('tipo', 10)->nullable();
            $table->string('fase', 40)->nullable();
            $table->char('uf', 2)->nullable();
            $table->decimal('potencia_kw', 14, 2)->nullable();
            $table->index(['cpf_meio', 'nome_norm']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pf_usinas');
        Schema::dropIfExists('pf_minerarios');
        Schema::dropIfExists('pf_acoes_cvm');
        Schema::dropIfExists('pf_sancoes_cgu');
    }
};
