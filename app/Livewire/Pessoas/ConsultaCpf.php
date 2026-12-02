<?php

declare(strict_types=1);

namespace App\Livewire\Pessoas;

use App\Models\User;
use App\Services\Pessoas\ConsultaCpf as ConsultaCpfService;
use App\Services\Sensiveis\AuditoriaSensivel;
use App\Support\Cpf;
use App\Support\NomeSocio;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Consulta por CPF (Vigilo interno): só para quem pode ver dado sensível
 * (super-admin ou admin de organização interna) — conferido em todo request —
 * e cada consulta registrada em `consultas_sensiveis`. O CPF nunca vai na URL.
 */
#[Layout('layouts.app')]
class ConsultaCpf extends Component
{
    /** Consultas por minuto por usuário. */
    public const POR_MINUTO = 30;

    public string $cpf = '';

    public string $nome = '';

    #[Locked]
    public ?string $consultado = null;

    #[Locked]
    public ?string $nomeEscolhido = null;

    public function mount(AuditoriaSensivel $auditoria): void
    {
        abort_unless($auditoria->pode($this->usuario()), 403);
    }

    /** Perdeu a permissão no meio da sessão: nada mais é lido nem mostrado. */
    public function hydrate(AuditoriaSensivel $auditoria): void
    {
        abort_unless($auditoria->pode($this->usuario()), 403);
    }

    public function consultar(AuditoriaSensivel $auditoria): void
    {
        // Nova consulta: o resultado anterior sai já, para um pedido barrado
        // (CPF inválido, limite) não reler as fontes no render.
        $this->limparResultado();

        $this->validate([
            'cpf' => ['required', 'string', function (string $atributo, mixed $valor, \Closure $falha): void {
                if (Cpf::completo(is_string($valor) ? $valor : null) === null) {
                    $falha('CPF inválido.');
                }
            }],
            'nome' => ['nullable', 'string', 'max:200'],
        ]);

        if ($this->limiteEstourado()) {
            return;
        }

        $cpf = (string) Cpf::completo($this->cpf);
        $nome = trim($this->nome);

        abort_unless($auditoria->liberar($this->usuario(), 'consulta_cpf', $cpf, $nome !== '' ? 'nome:'.NomeSocio::norm($nome) : null), 403);

        $this->consultado = $cpf;
        $this->nomeEscolhido = $nome !== '' ? mb_substr($nome, 0, 200) : null;
    }

    /** Escolhe, entre os candidatos, o nome usado nas fontes mascaradas (nova consulta, registrada). */
    public function escolherNome(string $nome, AuditoriaSensivel $auditoria): void
    {
        abort_if($this->consultado === null, 404);

        $nome = mb_substr(trim($nome), 0, 200);
        abort_if($nome === '', 422);

        if ($this->limiteEstourado()) {
            $this->limparResultado();

            return;
        }

        abort_unless($auditoria->liberar($this->usuario(), 'consulta_cpf', $this->consultado, 'nome:'.NomeSocio::norm($nome)), 403);

        $this->nomeEscolhido = $nome;
    }

    public function render(ConsultaCpfService $consulta): View
    {
        return view('livewire.pessoas.consulta-cpf', [
            'r' => $this->consultado !== null ? $consulta->para($this->consultado, $this->nomeEscolhido) : null,
        ]);
    }

    private function limparResultado(): void
    {
        $this->consultado = null;
        $this->nomeEscolhido = null;
    }

    /** Conta a consulta no limite por minuto; estourado, avisa e não consulta. */
    private function limiteEstourado(): bool
    {
        $chave = 'consulta-cpf:'.$this->usuario()->id;

        if (RateLimiter::tooManyAttempts($chave, self::POR_MINUTO)) {
            $this->addError('cpf', 'Muitas consultas em pouco tempo. Aguarde um minuto.');

            return true;
        }

        RateLimiter::hit($chave);

        return false;
    }

    private function usuario(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
