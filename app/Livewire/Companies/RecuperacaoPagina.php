<?php

declare(strict_types=1);

namespace App\Livewire\Companies;

use App\Models\CompanySnapshot;
use App\Models\MonitoredCompany;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Aba "Recuperação de bens" da empresa da carteira: o monitoramento de devedora
 * no topo (alertas de bem/crédito/sucessora novos) e os mesmos blocos do perfil
 * público — com a data da dívida da devedora como marco dos indícios.
 */
#[Layout('layouts.app')]
class RecuperacaoPagina extends Component
{
    public MonitoredCompany $company;

    public function mount(MonitoredCompany $company): void
    {
        $this->authorize('view', $company);
        $this->company = $company;
    }

    /** O card de monitoramento mudou a devedora: redesenha o selo e o marco dos indícios. */
    #[On('recuperacao-atualizada')]
    public function recarregar(): void
    {
        $this->company->refresh();
    }

    public function render(): View
    {
        return view('livewire.companies.recuperacao-pagina', [
            // Só o cabeçalho (sem o raw_json da coleta).
            'latest' => CompanySnapshot::query()
                ->where('monitored_company_id', $this->company->id)
                ->orderByDesc('captured_at')
                ->orderByDesc('id')
                ->first(['id', 'razao_social', 'situacao_cadastral']),
        ]);
    }
}
