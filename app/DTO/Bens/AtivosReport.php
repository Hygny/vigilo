<?php

declare(strict_types=1);

namespace App\DTO\Bens;

/**
 * "Direitos e ativos registrados" de uma empresa, das cópias locais de fontes
 * abertas: direitos minerários (ANM), usinas (ANEEL), ações em companhias
 * abertas e participações declaradas (CVM) e financiamentos (BNDES). Cada
 * fonte degrada sozinha (FonteAtivos::naoConsultada()).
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
    ) {}
}
