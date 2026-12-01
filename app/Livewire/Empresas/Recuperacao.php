<?php

declare(strict_types=1);

namespace App\Livewire\Empresas;

use App\Livewire\Concerns\CountsProfileViews;
use App\Livewire\Concerns\InteractsWithCurrentOrganization;
use App\Models\MonitoredCompany;
use App\Services\Vigilancia\EmpresaLookup;
use App\Support\Cnpj;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Aba "Recuperação de bens" do perfil público (qualquer CNPJ da base): dívida
 * ativa, bens e recebíveis, indícios de esvaziamento e onde mais procurar. Os
 * blocos são lazy (cada um com sua fonte). Abrir conta no mesmo teto do perfil
 * (anti-raspagem). Se a organização monitora a empresa, aponta para a aba da
 * carteira (onde dá para monitorar como devedora).
 */
#[Layout('layouts.app')]
class Recuperacao extends Component
{
    use CountsProfileViews, InteractsWithCurrentOrganization;

    #[Locked]
    public string $cnpj = '';

    #[Locked]
    public bool $limitado = false;

    public function mount(string $cnpj): void
    {
        $this->currentOrganizationId(); // só usuário de organização (403 senão)

        $valido = Cnpj::tryFrom($cnpj);
        abort_if($valido === null, 404);

        $this->cnpj = $valido->value;
        $this->limitado = $this->profileViewLimitExceeded();
    }

    public function render(EmpresaLookup $empresas): View
    {
        $empresa = null;
        $indisponivel = false;

        if (! $this->limitado) {
            try {
                $empresa = $empresas->porCnpj($this->cnpj);
            } catch (QueryException $e) {
                report($e);
                $indisponivel = true;
            }
        }

        $orgId = $this->currentOrganizationId();

        return view('livewire.empresas.recuperacao', [
            'empresa' => $empresa,
            'indisponivel' => $indisponivel,
            'formatado' => Cnpj::fromString($this->cnpj)->formatted(),
            'monitorada' => MonitoredCompany::query()
                ->where('cnpj', $this->cnpj)
                ->whereHas('portfolio', fn ($q) => $q->where('organization_id', $orgId))
                ->first(),
        ]);
    }
}
