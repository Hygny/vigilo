<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Os planos comerciais estão ligados? (`PLANOS_ATIVOS`). Desde 2026-12-02 o
 * Vigilo é ferramenta interna: com os planos desligados não há tela de
 * assinatura, seletor de plano nem cobrança, a quota é `limite_sem_planos` e
 * o webhook do Asaas é ignorado. Fonte única desse predicado.
 */
final class Planos
{
    public static function ativos(): bool
    {
        return (bool) config('plans.ativos');
    }

    public static function limiteSemPlanos(): int
    {
        return (int) config('plans.limite_sem_planos');
    }
}
