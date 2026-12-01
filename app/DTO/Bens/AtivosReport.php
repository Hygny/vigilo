<?php

declare(strict_types=1);

namespace App\DTO\Bens;

/**
 * "Direitos e ativos registrados" de uma empresa, das cópias de fontes
 * abertas: direitos minerários (ANM), usinas (ANEEL), ações em companhias
 * abertas e participações declaradas (CVM), financiamentos (BNDES) e
 * patentes, desenhos industriais e programas de computador (INPI, na base
 * CNPJ). Cada fonte degrada sozinha (FonteAtivos::naoConsultada()).
 */
final readonly class AtivosReport
{
    /**
     * @param  FonteAtivos<DireitoMinerario>  $minerarios
     * @param  array<string, int>  $minerariosPorEstagio  estágio => total (todos, não só os listados)
     * @param  FonteAtivos<Usina>  $usinas
     * @param  FonteAtivos<AcaoCvm>  $acoes
     * @param  FonteAtivos<ParticipacaoCvm>  $participacoesCvm
     * @param  FonteAtivos<FinanciamentoBndes>  $financiamentos
     * @param  int  $financiamentosAtivos  contratos ativos (todos, não só os listados)
     * @param  float  $valorFinanciamentosAtivos  soma contratada dos ativos
     * @param  array<string, FonteAtivos<RegistroInpi>>  $inpi  tipo (patente|desenho|programa) => os em vigor e pedidos (total = em vigor + pedidos)
     * @param  array<string, array<string, int>>  $inpiPorEstado  tipo => estado => total
     */
    public function __construct(
        public FonteAtivos $minerarios,
        public array $minerariosPorEstagio,
        public FonteAtivos $usinas,
        public FonteAtivos $acoes,
        public FonteAtivos $participacoesCvm,
        public FonteAtivos $financiamentos,
        public int $financiamentosAtivos = 0,
        public float $valorFinanciamentosAtivos = 0.0,
        public array $inpi = [],
        public array $inpiPorEstado = [],
    ) {}

    /** @return FonteAtivos<RegistroInpi> */
    public function inpi(string $tipo): FonteAtivos
    {
        return $this->inpi[$tipo] ?? FonteAtivos::naoConsultada();
    }

    public function inpiEstado(string $tipo, string $estado): int
    {
        return $this->inpiPorEstado[$tipo][$estado] ?? 0;
    }
}
