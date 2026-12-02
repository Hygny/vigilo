<?php

declare(strict_types=1);

namespace App\Livewire\Empresas;

use App\Livewire\Concerns\InteractsWithCurrentOrganization;
use App\Services\Pessoas\BensSociosPf as BensSociosPfService;
use App\Services\Sensiveis\AuditoriaSensivel;
use App\Support\Cnpj;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Card "Bens dos sócios (pessoa física)" da aba de recuperação (Vigilo
 * interno): só para quem pode ver dado sensível — conferido ao montar e em
 * todo request — e cada abertura registrada em `consultas_sensiveis`
 * (contexto `bens_socios_pf`, alvo `cnpj:<cnpj>`). Lazy: o registro acontece
 * quando o card carrega de fato, não no placeholder.
 */
class BensSociosPf extends Component
{
    use InteractsWithCurrentOrganization;

    #[Locked]
    public string $cnpj = '';

    public function mount(string $cnpj, AuditoriaSensivel $auditoria): void
    {
        $this->currentOrganizationId();

        $valido = Cnpj::tryFrom($cnpj);
        abort_if($valido === null, 404);

        $this->cnpj = $valido->value;
        abort_unless($auditoria->liberar($this->currentUser(), 'bens_socios_pf', null, 'cnpj:'.$this->cnpj), 403);
    }

    /** Perdeu a permissão no meio da sessão: nada mais é lido nem mostrado. */
    public function hydrate(AuditoriaSensivel $auditoria): void
    {
        abort_unless($auditoria->pode($this->currentUser()), 403);
    }

    public function placeholder(): View
    {
        return view('livewire.empresas.bens-socios-pf-placeholder');
    }

    public function render(BensSociosPfService $bens): View
    {
        return view('livewire.empresas.bens-socios-pf', ['r' => $bens->daEmpresa($this->cnpj)]);
    }
}
