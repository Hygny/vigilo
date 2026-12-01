<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `recuperacao_tipos` guarda os tipos do monitor de devedora já sincronizados,
 * separados por vírgula. Com as fontes novas (minerário, usina, ações, BNDES,
 * INPI, órgão pagador) a lista chega a ~93 caracteres — perto dos 100: folga.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monitored_companies', function (Blueprint $table): void {
            $table->string('recuperacao_tipos', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('monitored_companies', function (Blueprint $table): void {
            $table->string('recuperacao_tipos', 100)->nullable()->change();
        });
    }
};
