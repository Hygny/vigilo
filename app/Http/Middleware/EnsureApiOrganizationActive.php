<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mesma regra do EnsureOrganizationActive, para a API: token de usuário cuja
 * organização foi suspensa (bloqueada) recebe 403 — o bloqueio vale para a
 * tela E para os tokens. Super-admin passa sempre (é o dono da plataforma).
 */
class EnsureApiOrganizationActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && ! $user->isSuperAdmin() && $user->organization?->isSuspended()) {
            return response()->json([
                'error' => ['code' => 'organizacao_suspensa', 'message' => 'Organização suspensa: acesso à API bloqueado.'],
            ], 403);
        }

        return $next($request);
    }
}
