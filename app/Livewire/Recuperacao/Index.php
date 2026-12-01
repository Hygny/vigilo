<?php

declare(strict_types=1);

namespace App\Livewire\Recuperacao;

use App\Enums\ChangeType;
use App\Livewire\Concerns\InteractsWithCurrentOrganization;
use App\Models\ChangeEvent;
use App\Models\MonitoredCompany;
use App\Models\Portfolio;
use App\Models\RecuperacaoItem;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Menu "Recuperação": as devedoras que a organização monitora — desde quando,
 * a data da dívida, a última checagem, o que já se conhece de cada uma (bens,
 * créditos, possíveis sucessoras) e os alertas de recuperação dos últimos 30
 * dias. Cada linha leva à aba "Recuperação de bens" da empresa.
 */
#[Layout('layouts.app')]
class Index extends Component
{
    use InteractsWithCurrentOrganization, WithPagination;

    /** Janela dos alertas de recuperação contados por devedora. */
    public const DIAS_ALERTAS = 30;

    /** Devedoras por página. */
    private const POR_PAGINA = 25;

    public function mount(): void
    {
        $this->currentOrganizationId(); // só usuário de organização (403 senão)
    }

    public function render(): View
    {
        $this->currentOrganizationId();

        $devedoras = MonitoredCompany::query()
            ->whereIn('portfolio_id', Portfolio::query()->pluck('id')) // Portfolio tem o escopo da organização
            ->whereNotNull('recuperacao_desde')
            ->with('latestSnapshot:company_snapshots.id,company_snapshots.monitored_company_id,company_snapshots.captured_at,company_snapshots.razao_social')
            ->orderByDesc('recuperacao_desde')
            ->orderByDesc('id')
            ->paginate(self::POR_PAGINA, ['id', 'portfolio_id', 'cnpj', 'label', 'recuperacao_desde', 'recuperacao_marco', 'recuperacao_synced_at']);

        $ids = $devedoras->getCollection()->pluck('id')->all();

        $itens = RecuperacaoItem::query()
            ->whereIn('monitored_company_id', $ids)
            ->selectRaw('monitored_company_id, tipo, count(*) as total')
            ->groupBy('monitored_company_id', 'tipo')
            ->get()
            ->groupBy('monitored_company_id');

        $alertas = ChangeEvent::query()
            ->whereIn('monitored_company_id', $ids)
            ->whereIn('type', [ChangeType::BemNovo->value, ChangeType::SucessoraNova->value])
            ->where('detected_at', '>=', now()->subDays(self::DIAS_ALERTAS))
            ->selectRaw('monitored_company_id, count(*) as total')
            ->groupBy('monitored_company_id')
            ->pluck('total', 'monitored_company_id');

        return view('livewire.recuperacao.index', [
            'devedoras' => $devedoras,
            'itens' => $itens,
            'alertas' => $alertas,
        ]);
    }
}
