<?php

declare(strict_types=1);

namespace App\Services\Bens;

use App\DTO\Bens\AtivosReport;
use App\DTO\Bens\DireitoMinerario;
use App\DTO\Bens\FonteAtivos;
use App\DTO\Bens\RegistroInpi;
use App\Support\Tentar;

/**
 * Junta, para uma empresa, o que as cópias locais de fontes abertas mostram
 * além de aeronaves e marcas: direitos minerários (ANM), usinas (ANEEL), ações
 * em companhias abertas e participações declaradas (CVM), financiamentos
 * (BNDES) e patentes, desenhos industriais e programas de computador (INPI).
 * Fonte nunca carregada ou leitura com erro = "não consultado" daquela seção;
 * as outras seguem.
 */
final class AtivosRegistrados
{
    /** Itens listados por seção no card e no dossiê (o total vem à parte). */
    public const LISTADOS = 10;

    public function __construct(
        private readonly FontesBensLookup $fontes,
        private readonly InpiAtivosLookup $inpi,
    ) {}

    public function daEmpresa(string $cnpj): AtivosReport
    {
        $de = Tentar::ouNull(fn (): array => $this->fontes->referencias()) ?? [];

        $minerarios = isset($de[FontesBensLookup::ANM]) ? Tentar::ouNull(fn (): array => $this->fontes->minerarios($cnpj, self::LISTADOS)) : null;
        $usinas = isset($de[FontesBensLookup::ANEEL]) ? Tentar::ouNull(fn (): array => $this->fontes->usinas($cnpj, self::LISTADOS)) : null;
        $acoes = isset($de[FontesBensLookup::CVM]) ? Tentar::ouNull(fn (): array => $this->fontes->acoes($cnpj, self::LISTADOS)) : null;
        $participacoes = isset($de[FontesBensLookup::CVM]) ? Tentar::ouNull(fn (): array => $this->fontes->participacoesCvm($cnpj, self::LISTADOS)) : null;
        $inpi = $this->inpi($cnpj);
        $financiamentos = isset($de[FontesBensLookup::BNDES]) ? Tentar::ouNull(fn (): array => $this->fontes->financiamentos($cnpj, self::LISTADOS)) : null;

        return new AtivosReport(
            minerarios: $minerarios !== null ? new FonteAtivos($minerarios['itens'], $minerarios['total'], $de[FontesBensLookup::ANM]) : FonteAtivos::naoConsultada(),
            minerariosPorEstagio: $minerarios['porEstagio'] ?? array_fill_keys(DireitoMinerario::ESTAGIOS, 0),
            usinas: $usinas !== null ? new FonteAtivos($usinas['itens'], $usinas['total'], $de[FontesBensLookup::ANEEL]) : FonteAtivos::naoConsultada(),
            acoes: $acoes !== null ? new FonteAtivos($acoes['itens'], $acoes['total'], $de[FontesBensLookup::CVM]) : FonteAtivos::naoConsultada(),
            participacoesCvm: $participacoes !== null ? new FonteAtivos($participacoes['itens'], $participacoes['total'], $de[FontesBensLookup::CVM]) : FonteAtivos::naoConsultada(),
            financiamentos: $financiamentos !== null ? new FonteAtivos($financiamentos['itens'], $financiamentos['total'], $de[FontesBensLookup::BNDES]) : FonteAtivos::naoConsultada(),
            financiamentosAtivos: $financiamentos['ativos'] ?? 0,
            valorFinanciamentosAtivos: $financiamentos['valorAtivos'] ?? 0.0,
            inpi: $inpi['inpi'],
            inpiPorEstado: $inpi['inpiPorEstado'],
        );
    }

    /**
     * Patentes, desenhos e programas: lista só os com valor (em vigor e
     * pedidos); extintos e arquivados entram só nas contagens.
     *
     * @return array{inpi: array<string, FonteAtivos<RegistroInpi>>, inpiPorEstado: array<string, array<string, int>>}
     */
    private function inpi(string $cnpj): array
    {
        $de = Tentar::ouNull(fn (): ?string => $this->inpi->referencia());
        $fontes = [];
        $porEstado = [];

        foreach (RegistroInpi::TIPOS as $tipo) {
            $r = $de !== null ? Tentar::ouNull(fn (): array => $this->inpi->daEmpresa($cnpj, $tipo, self::LISTADOS)) : null;

            if ($r === null) {
                $fontes[$tipo] = FonteAtivos::naoConsultada();

                continue;
            }

            $ativos = array_values(array_filter($r['itens'], fn (RegistroInpi $i): bool => $i->ativo()));
            $fontes[$tipo] = new FonteAtivos($ativos, $r['porEstado'][RegistroInpi::EM_VIGOR] + $r['porEstado'][RegistroInpi::PEDIDO], $de);
            $porEstado[$tipo] = $r['porEstado'];
        }

        return ['inpi' => $fontes, 'inpiPorEstado' => $porEstado];
    }
}
