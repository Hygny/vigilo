<?php

declare(strict_types=1);

namespace App\Livewire\Empresas;

use App\Livewire\Concerns\InteractsWithCurrentOrganization;
use App\Services\Bens\AtivosRegistrados as AtivosRegistradosService;
use App\Support\Cnpj;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Card "Direitos e ativos registrados" da aba de recuperação: direitos
 * minerários (ANM), usinas (ANEEL), ações em companhias abertas (CVM) e
 * financiamentos do BNDES. Lazy; só dado público.
 */
class AtivosRegistrados extends Component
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
        return view('livewire.empresas.ativos-registrados-placeholder');
    }

    public function render(AtivosRegistradosService $ativos): View
    {
        return view('livewire.empresas.ativos-registrados', ['ativos' => $ativos->daEmpresa($this->cnpj)]);
    }
}
