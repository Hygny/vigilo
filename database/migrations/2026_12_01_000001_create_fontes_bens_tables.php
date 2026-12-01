<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cópias locais de fontes abertas de BENS para recuperação de crédito, todas
 * carregadas pelo `vigilo:fontes-bens` (troca total, num átomo, com pisos):
 *
 * - ANM (Cadastro Mineiro): direitos minerários por titular — título de lavra,
 *   autorização de pesquisa e requerimentos (bem penhorável, Código de Mineração);
 * - ANEEL: participação (%) de cada agente nas usinas de geração, com dados da usina;
 * - CVM (Formulário de Referência): ações que a empresa tem em companhias abertas
 *   e as participações que uma companhia aberta declara;
 * - BNDES: financiamentos diretos e indiretos não automáticos (projeto, valores, garantias).
 *
 * Só pessoa JURÍDICA (CNPJ de 14 dígitos) é guardada: ANM e CVM publicam CPF
 * de pessoa física, que nunca entra. Busca sempre pela raiz do CNPJ.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fontes_bens_cargas', function (Blueprint $table): void {
            $table->string('fonte', 20)->primary(); // anm | aneel | cvm | bndes
            $table->string('versao', 64)->nullable(); // hash do Last-Modified/ETag dos arquivos
            $table->unsignedInteger('linhas');
            $table->timestamp('carregado_em');
        });

        Schema::create('bens_minerarios', function (Blueprint $table): void {
            $table->id();
            $table->char('cnpj', 14);
            $table->char('cnpj_basico', 8)->index();
            $table->string('processo', 20);
            $table->string('fase', 60);
            $table->string('tipo_requerimento', 100)->nullable();
            $table->string('titular', 200)->nullable();
            $table->string('municipios', 500)->nullable();
            $table->string('substancias', 300)->nullable();
            $table->string('usos', 200)->nullable();
            $table->unique(['processo', 'cnpj']);
        });

        Schema::create('bens_usinas', function (Blueprint $table): void {
            $table->id();
            $table->char('cnpj', 14);
            $table->char('cnpj_basico', 8)->index();
            $table->string('ceg', 40);
            $table->string('nome', 200)->nullable();
            $table->decimal('participacao', 7, 4)->nullable(); // %
            $table->string('regime', 80)->nullable();
            $table->string('tipo', 10)->nullable(); // UHE, PCH, CGH, EOL, UFV, UTE, UTN
            $table->string('fase', 40)->nullable();
            $table->char('uf', 2)->nullable();
            $table->string('municipios', 300)->nullable();
            $table->decimal('potencia_kw', 14, 2)->nullable();
            $table->date('fim_vigencia')->nullable();
            $table->unique(['cnpj', 'ceg']);
        });

        Schema::create('bens_acoes_cvm', function (Blueprint $table): void {
            $table->id();
            $table->char('cnpj', 14); // acionista
            $table->char('cnpj_basico', 8)->index();
            $table->char('cnpj_companhia', 14);
            $table->string('companhia', 200);
            $table->decimal('percentual', 9, 6)->nullable(); // do total de ações em circulação
            $table->unsignedBigInteger('quantidade')->nullable();
            $table->boolean('controlador')->default(false);
            $table->date('data_referencia')->nullable();
            $table->unique(['cnpj', 'cnpj_companhia']);
        });

        Schema::create('bens_participacoes_cvm', function (Blueprint $table): void {
            $table->id();
            $table->char('cnpj_companhia', 14); // quem declara (a companhia aberta)
            $table->char('cnpj_basico', 8)->index();
            $table->char('cnpj_investida', 14);
            $table->string('investida', 200);
            $table->decimal('participacao', 11, 8)->nullable(); // %
            $table->date('data_referencia')->nullable();
            $table->unique(['cnpj_companhia', 'cnpj_investida']);
        });

        Schema::create('bndes_financiamentos', function (Blueprint $table): void {
            $table->id();
            $table->char('cnpj', 14);
            $table->char('cnpj_basico', 8)->index();
            $table->string('contrato', 30);
            $table->date('data_contratacao')->nullable();
            $table->decimal('valor_contratado', 18, 2)->nullable();
            $table->decimal('valor_desembolsado', 18, 2)->nullable();
            $table->string('produto', 120)->nullable();
            $table->string('instrumento', 160)->nullable();
            $table->string('forma', 20)->nullable(); // DIRETA | INDIRETA
            $table->string('agente', 160)->nullable(); // banco repassador (indireta)
            $table->string('garantia', 200)->nullable();
            $table->string('situacao', 20)->nullable(); // ATIVO | LIQUIDADO
            $table->string('projeto', 300)->nullable();
            $table->char('uf', 2)->nullable();
            $table->string('municipio', 120)->nullable();
            // Sem chave única: um contrato tem uma linha por subcrédito (somados na leitura).
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bndes_financiamentos');
        Schema::dropIfExists('bens_participacoes_cvm');
        Schema::dropIfExists('bens_acoes_cvm');
        Schema::dropIfExists('bens_usinas');
        Schema::dropIfExists('bens_minerarios');
        Schema::dropIfExists('fontes_bens_cargas');
    }
};
