<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\PessoaMonitorada;
use App\Services\Pessoas\PessoaMonitor;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Linha de base de uma pessoa física recém-monitorada: grava os bens de hoje
 * sem alertar, para a varredura diária só avisar do que surgir DEPOIS. Tipo
 * cuja fonte não respondeu agora fica para a 1ª rodada em que responder.
 */
class SincronizarPessoaJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 900;

    public function __construct(public int $pessoaMonitoradaId) {}

    public function uniqueId(): string
    {
        return (string) $this->pessoaMonitoradaId;
    }

    public function handle(PessoaMonitor $monitor): void
    {
        $pessoa = PessoaMonitorada::query()->find($this->pessoaMonitoradaId);

        if ($pessoa === null) {
            return;
        }

        $monitor->aplicar($pessoa, $monitor->consultar($pessoa), soLinhaDeBase: true);
    }
}
