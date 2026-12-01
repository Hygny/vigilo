<?php

declare(strict_types=1);

namespace App\Livewire\Empresas;

use App\Livewire\Concerns\InteractsWithCurrentOrganization;
use App\Services\Risco\PgfnLookup;
use App\Support\Cnpj;
use App\Support\Tentar;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Topo da aba "Recuperação de bens": a dívida ativa da União da empresa (total,
 * inscrições, ajuizadas) e a data da 1ª inscrição — o ponto de partida da
 * recuperação. Lazy (base CNPJ remota). Falha = "indisponível", nunca "sem dívida".
 */
class DividaAtivaResumo extends Component
{
    use InteractsWithCurrentOrganization;

    #[Locked]
    public string $cnpj = '';

    public function mount(string $cnpj): void
    {
        $this->currentOrganizationId();

        $valido = Cnpj::tryFrom($cnpj);
        abort_if($valido === null, 404);

        $this->cnpj = $valido->value;
    }

    public function placeholder(): View
    {
        return view('livewire.empresas.divida-ativa-resumo-placeholder');
    }

    public function render(PgfnLookup $pgfn): View
    {
        $consulta = Tentar::ouNull(fn (): array => [
            'resumo' => $pgfn->para($this->cnpj),
            'primeira' => $pgfn->primeiraInscricao($this->cnpj),
        ]);

        return view('livewire.empresas.divida-ativa-resumo', [
            'consultada' => $consulta !== null,
            'resumo' => $consulta['resumo'] ?? null,
            'primeira' => $consulta['primeira'] ?? null,
        ]);
    }
}
