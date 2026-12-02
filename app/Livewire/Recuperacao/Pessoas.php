<?php

declare(strict_types=1);

namespace App\Livewire\Recuperacao;

use App\Console\Commands\SweepPessoasMonitoradas;
use App\Livewire\Concerns\InteractsWithCurrentOrganization;
use App\Models\PessoaMonitorada;
use App\Models\PessoaMonitoradaAlerta;
use App\Models\PessoaMonitoradaItem;
use App\Services\Pessoas\PessoaMonitor;
use App\Services\Sensiveis\AuditoriaSensivel;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * "Pessoas físicas monitoradas" (Vigilo interno): as pessoas que a organização
 * monitora, o que já se conhece de cada uma e os bens novos que a varredura
 * achou. Só para quem pode ver dado sensível — conferido ao abrir e em todo
 * request — e cada abertura registrada (`pessoas_monitoradas`). A tela mostra
 * o CPF mascarado; o completo só na consulta por CPF.
 */
#[Layout('layouts.app')]
class Pessoas extends Component
{
    use InteractsWithCurrentOrganization, WithPagination;

    /** Janela dos alertas exibidos. */
    public const DIAS_ALERTAS = 90;

    private const POR_PAGINA = 25;

    /** Alertas listados (não vistos primeiro). */
    public const ALERTAS_LISTADOS = 200;

    public function mount(AuditoriaSensivel $auditoria): void
    {
        $organizacao = $this->currentOrganizationId();
        abort_unless($auditoria->liberar($this->currentUser(), 'pessoas_monitoradas', null, 'org:'.$organizacao), 403);
    }

    public function hydrate(AuditoriaSensivel $auditoria): void
    {
        abort_unless($auditoria->pode($this->currentUser()), 403);
    }

    public function marcarVistos(): void
    {
        PessoaMonitoradaAlerta::query()
            ->whereNull('visto_em')
            ->whereIn('pessoa_monitorada_id', $this->daOrganizacao()->select('id'))
            ->update(['visto_em' => now()]);
    }

    public function parar(int $id, PessoaMonitor $monitor): void
    {
        $pessoa = $this->daOrganizacao()->whereKey($id)->first();
        abort_if($pessoa === null, 404); // de outra organização (ou já parada)
        $monitor->parar($pessoa);
        session()->flash('status', 'Monitoramento desligado — o conhecido e os alertas dessa pessoa foram apagados.');
    }

    public function render(): View
    {
        $pessoas = $this->daOrganizacao()
            ->orderByDesc('desde')
            ->orderByDesc('id')
            ->paginate(self::POR_PAGINA, ['id', 'organization_id', 'cpf_meio', 'nome', 'nome_norm', 'desde', 'synced_at', 'tipos']);

        $ids = $pessoas->getCollection()->pluck('id')->all();

        $itens = PessoaMonitoradaItem::query()
            ->whereIn('pessoa_monitorada_id', $ids)
            ->selectRaw('pessoa_monitorada_id, tipo, count(*) as total')
            ->groupBy('pessoa_monitorada_id', 'tipo')
            ->get()
            ->groupBy('pessoa_monitorada_id');

        $alertas = PessoaMonitoradaAlerta::query()
            ->with('pessoa:id,nome,cpf_meio')
            ->whereIn('pessoa_monitorada_id', $this->daOrganizacao()->select('id'))
            ->where('detectado_em', '>=', now()->subDays(self::DIAS_ALERTAS))
            ->orderByRaw('case when visto_em is null then 0 else 1 end')
            ->orderByDesc('detectado_em')
            ->limit(self::ALERTAS_LISTADOS)
            ->get();

        return view('livewire.recuperacao.pessoas', [
            'pessoas' => $pessoas,
            'itens' => $itens,
            'alertas' => $alertas,
            'horarios' => SweepPessoasMonitoradas::HORARIOS,
        ]);
    }

    /** @return Builder<PessoaMonitorada> */
    private function daOrganizacao(): Builder
    {
        return PessoaMonitorada::query()->where('organization_id', $this->currentOrganizationId());
    }
}
