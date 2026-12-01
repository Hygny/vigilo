<?php

declare(strict_types=1);

namespace App\Livewire\Empresas;

use App\Livewire\Concerns\InteractsWithCurrentOrganization;
use App\Services\Contratos\RecebimentosPublicos as RecebimentosPublicosService;
use App\Support\Cnpj;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Card "Recebimentos do governo federal" da aba de recuperação: quem pagou a
 * empresa nos últimos 12 meses (por órgão e mês), convênios como convenente e
 * o resumo do Portal da Transparência. Lazy (API externa, com cache).
 */
class RecebimentosPublicos extends Component
{
    use InteractsWithCurrentOrganization;

    /** Pagadores e convênios listados (o total vem à parte). */
    public const MOSTRAR = 10;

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
        return view('livewire.empresas.recebimentos-publicos-placeholder');
    }

    public function render(RecebimentosPublicosService $recebimentos): View
    {
        return view('livewire.empresas.recebimentos-publicos', ['r' => $recebimentos->para($this->cnpj), 'mostrar' => self::MOSTRAR]);
    }
}
