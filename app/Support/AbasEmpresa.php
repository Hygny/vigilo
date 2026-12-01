<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\MonitoredCompany;

/**
 * Abas das telas de uma empresa: "Visão geral" e "Recuperação de bens" — no
 * perfil público (qualquer CNPJ) e na página da carteira. Fonte única dos
 * rótulos, ícones e rotas.
 */
final class AbasEmpresa
{
    public const VISAO_GERAL = 'visao-geral';

    public const RECUPERACAO = 'recuperacao';

    /** @return list<array{rotulo: string, icone: string, href: string, ativa: bool}> */
    public static function publica(string $cnpj, string $ativa): array
    {
        return self::abas(route('empresas.perfil', $cnpj), route('empresas.recuperacao', $cnpj), $ativa);
    }

    /** @return list<array{rotulo: string, icone: string, href: string, ativa: bool}> */
    public static function carteira(MonitoredCompany $company, string $ativa): array
    {
        return self::abas(route('companies.show', $company), route('companies.recuperacao', $company), $ativa);
    }

    /** @return list<array{rotulo: string, icone: string, href: string, ativa: bool}> */
    private static function abas(string $visaoGeral, string $recuperacao, string $ativa): array
    {
        return [
            ['rotulo' => 'Visão geral', 'icone' => 'description', 'href' => $visaoGeral, 'ativa' => $ativa === self::VISAO_GERAL],
            ['rotulo' => 'Recuperação de bens', 'icone' => 'account_balance_wallet', 'href' => $recuperacao, 'ativa' => $ativa === self::RECUPERACAO],
        ];
    }
}
