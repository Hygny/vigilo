<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\MaintenanceRun;
use App\Services\Fontes\ImportadorAneel;
use App\Services\Fontes\ImportadorAnm;
use App\Services\Fontes\ImportadorBndes;
use App\Services\Fontes\ImportadorCvm;
use App\Services\Fontes\ImportadorFonte;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Atualiza as cópias locais das fontes abertas de bens (ANM, ANEEL, CVM,
 * BNDES). Cada fonte roda à parte: a falha de uma não impede as outras e fica
 * registrada na rotina dela (card "Rotinas" do /admin). Versão já carregada =
 * só os HEADs.
 */
final class ImportFontesBens extends Command
{
    /** Ordem de execução (a CVM, menor, por último: a ANM é a que mais demora). */
    public const FONTES = [
        'anm' => ImportadorAnm::class,
        'aneel' => ImportadorAneel::class,
        'bndes' => ImportadorBndes::class,
        'cvm' => ImportadorCvm::class,
    ];

    protected $signature = 'vigilo:fontes-bens
        {fonte?* : anm, aneel, bndes, cvm (sem nada = todas)}
        {--forcar : recarrega mesmo que a versão publicada já esteja carregada}';

    protected $description = 'Atualiza as cópias locais de direitos minerários (ANM), usinas (ANEEL), ações (CVM) e financiamentos (BNDES).';

    public function handle(): int
    {
        /** @var list<string> $pedidas */
        $pedidas = array_map('strtolower', (array) $this->argument('fonte'));
        $desconhecidas = array_diff($pedidas, array_keys(self::FONTES));

        if ($desconhecidas !== []) {
            $this->error('Fonte desconhecida: '.implode(', ', $desconhecidas).'. Use: '.implode(', ', array_keys(self::FONTES)).'.');

            return self::INVALID;
        }

        $ok = true;

        foreach (self::FONTES as $nome => $classe) {
            if ($pedidas !== [] && ! in_array($nome, $pedidas, true)) {
                continue;
            }

            /** @var ImportadorFonte $importador */
            $importador = app($classe);
            $ok = $this->rodar($importador) && $ok;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function rodar(ImportadorFonte $importador): bool
    {
        $inicio = now();

        try {
            $resumo = $importador->carregar((bool) $this->option('forcar'));
        } catch (Throwable $e) {
            $mensagem = $importador->rotulo().': '.$e->getMessage();
            $this->error($mensagem);
            Log::warning('vigilo:fontes-bens falhou', ['fonte' => $importador->nome(), 'erro' => $e->getMessage()]);
            MaintenanceRun::registrar($importador->kind(), false, $mensagem, $inicio);

            return false;
        }

        $this->info($resumo);
        MaintenanceRun::registrar($importador->kind(), true, $resumo, $inicio);

        return true;
    }
}
