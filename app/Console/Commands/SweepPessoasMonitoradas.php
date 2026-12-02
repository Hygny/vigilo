<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\MaintenanceRun;
use App\Models\Organization;
use App\Models\PessoaMonitorada;
use App\Models\User;
use App\Notifications\PessoasMonitoradasNovidades;
use App\Services\Pessoas\PessoaMonitor;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Varredura diária das PESSOAS FÍSICAS devedoras monitoradas (Vigilo interno):
 * o bem NOVO vira alerta na tela "Pessoas monitoradas" e um e-mail sem dado
 * pessoal para quem pode ver dado sensível na organização (nunca webhook).
 *
 * Retomável: sem `--all`, pula quem já foi checada hoje. Disjuntor: N falhas
 * seguidas (base CNPJ fora) abortam a rodada. Erros vão ao log sem a exceção
 * (o SQL traria CPF/nome).
 */
final class SweepPessoasMonitoradas extends Command
{
    protected $signature = 'vigilo:varrer-pessoas
        {--all : Checa de novo também quem já foi checada hoje}';

    protected $description = 'Alerta quando uma pessoa física devedora monitorada ganha bem novo.';

    /** Agenda (fonte única: routes/console.php e a tela) — logo depois da das empresas devedoras. */
    public const CRON = '20 8,13 * * *';

    public const HORARIOS = 'todo dia às 08:20 e 13:20';

    public function handle(PessoaMonitor $monitor): int
    {
        $inicio = now();
        $maxFalhas = max(1, (int) config('risco.sweep.max_consecutive_failures'));
        $stats = ['checadas' => 0, 'alertas' => 0, 'indisponiveis' => 0, 'erros' => 0];
        $novasPorOrganizacao = [];
        $falhasSeguidas = 0;
        $abortou = false;

        $this->query()->chunkById(100, function (EloquentCollection $pessoas) use ($monitor, $maxFalhas, &$stats, &$novasPorOrganizacao, &$falhasSeguidas, &$abortou): bool {
            /** @var EloquentCollection<int, PessoaMonitorada> $pessoas */
            foreach ($pessoas as $pessoa) {
                try {
                    $consulta = $monitor->consultar($pessoa);
                    $novidades = $monitor->aplicar($pessoa, $consulta);

                    if ($novidades !== []) {
                        $stats['alertas'] += count($novidades);
                        $novasPorOrganizacao[$pessoa->organization_id] = ($novasPorOrganizacao[$pessoa->organization_id] ?? 0) + count($novidades);
                    }

                    if ($consulta['falhou']) {
                        $stats['indisponiveis']++;
                        $falhasSeguidas++;
                    } else {
                        $stats['checadas']++;
                        $falhasSeguidas = 0;
                    }
                } catch (Throwable $e) {
                    Log::warning('Varredura de pessoas monitoradas: erro — detalhes omitidos (dado pessoal)', ['erro' => $e::class, 'pessoa_monitorada_id' => $pessoa->id]);
                    $stats['erros']++;
                    $falhasSeguidas++;
                }

                if ($falhasSeguidas >= $maxFalhas) {
                    $abortou = true;

                    return false;
                }
            }

            return true;
        });

        $this->avisar($novasPorOrganizacao);

        $resumo = sprintf(
            '%d pessoa(s) checada(s), %d bem(ns) novo(s), %d com fonte indisponível (repete na próxima passada), %d com erro',
            $stats['checadas'], $stats['alertas'], $stats['indisponiveis'], $stats['erros'],
        );

        if ($abortou) {
            $this->error("{$maxFalhas} falha(s) seguida(s) — varredura abortada; a próxima retoma de onde parou. {$resumo}.");
            MaintenanceRun::registrar(MaintenanceRun::KIND_PESSOAS, false, "Abortada após {$maxFalhas} falhas seguidas. {$resumo}.", $inicio);

            return self::FAILURE;
        }

        $this->info("Pessoas monitoradas: {$resumo}.");
        MaintenanceRun::registrar(MaintenanceRun::KIND_PESSOAS, true, ucfirst($resumo).'.', $inicio);

        return self::SUCCESS;
    }

    /** @return Builder<PessoaMonitorada> */
    private function query(): Builder
    {
        $query = PessoaMonitorada::query();

        if (! $this->option('all')) {
            $inicioDoDia = Carbon::now((string) config('risco.sweep.timezone'))
                ->startOfDay()
                ->setTimezone((string) config('app.timezone'));

            $query->where(fn (Builder $q) => $q->whereNull('synced_at')->orWhere('synced_at', '<', $inicioDoDia));
        }

        return $query;
    }

    /**
     * Um e-mail por organização, só para quem pode ver dado sensível nela
     * (organização bloqueada: ninguém — o podeVerDadosSensiveis já barra).
     *
     * @param  array<int, int>  $novasPorOrganizacao
     */
    private function avisar(array $novasPorOrganizacao): void
    {
        foreach ($novasPorOrganizacao as $organizationId => $total) {
            $organizacao = Organization::query()->with('users.organization')->find($organizationId);
            $destinatarios = $organizacao?->users->filter(fn (User $u): bool => $u->podeVerDadosSensiveis()) ?? collect();

            try {
                if ($destinatarios->isNotEmpty()) {
                    Notification::send($destinatarios, new PessoasMonitoradasNovidades($total));
                }
            } catch (Throwable $e) {
                // Fila fora: os alertas já estão na tela; segue para as outras organizações.
                Log::warning('Varredura de pessoas monitoradas: aviso não enfileirado', ['erro' => $e::class, 'organization_id' => $organizationId]);
            }
        }
    }
}
