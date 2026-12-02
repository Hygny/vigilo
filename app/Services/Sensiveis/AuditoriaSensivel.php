<?php

declare(strict_types=1);

namespace App\Services\Sensiveis;

use App\Models\ConsultaSensivel;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Porta única dos dados sensíveis de pessoa física: diz se o usuário pode vê-los
 * (gate `ver-dados-sensiveis`: super-admin ou admin de organização interna) e
 * registra cada exibição em `consultas_sensiveis`. Quem mostra CPF chama
 * `liberar()` antes — sem permissão, nada é mostrado nem registrado.
 */
final class AuditoriaSensivel
{
    public const GATE = 'ver-dados-sensiveis';

    public function pode(?User $user): bool
    {
        return $user !== null && Gate::forUser($user)->allows(self::GATE);
    }

    /**
     * Permissão + registro da exibição. Devolve false (e não registra) sem
     * permissão ou com CPF fora do formato de 11 dígitos.
     *
     * @param  string  $contexto  tela/rotina (ex.: "consulta_cpf", "socios_devedora")
     * @param  string|null  $cpf  CPF exibido (11 dígitos) — ou null quando o alvo é outro
     * @param  string|null  $alvo  o que foi consultado quando não é um CPF (ex.: "cnpj:11222333000181")
     */
    public function liberar(?User $user, string $contexto, ?string $cpf = null, ?string $alvo = null): bool
    {
        if (! $this->pode($user)) {
            return false;
        }

        $digitos = $cpf !== null ? (preg_replace('/\D/', '', $cpf) ?? '') : '';

        // CPF informado fora do formato (zero à esquerda perdido, máscara): recusa —
        // a trilha nunca fica sem dizer de quem era o dado exibido.
        if ($cpf !== null && strlen($digitos) !== 11) {
            return false;
        }

        $personificador = $this->personificador();

        ConsultaSensivel::query()->create([
            'user_id' => $user?->id,
            'user_email' => $user?->email,
            'user_nome' => $user?->name,
            'organization_id' => $user?->organization_id,
            'impersonator_id' => $personificador?->id,
            'impersonator_email' => $personificador?->email,
            'contexto' => mb_substr($contexto, 0, 40),
            'cpf' => $cpf !== null ? $digitos : null,
            'alvo' => $alvo !== null ? mb_substr($alvo, 0, 120) : null,
            'ip' => request()->ip(),
        ]);

        return true;
    }

    /** Super-admin que está personificando o usuário da sessão (ou null). */
    private function personificador(): ?User
    {
        $request = request();
        $id = $request->hasSession() ? $request->session()->get('impersonator_id') : null;

        return is_numeric($id) ? User::query()->find((int) $id) : null;
    }
}
