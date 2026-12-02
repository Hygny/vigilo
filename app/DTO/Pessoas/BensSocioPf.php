<?php

declare(strict_types=1);

namespace App\DTO\Pessoas;

use App\DTO\Bens\Aeronave;
use stdClass;

/**
 * Um sócio PESSOA FÍSICA da devedora e o que as fontes abertas mostram dele
 * (Vigilo interno — só para quem pode ver dado sensível, com auditoria).
 *
 * A Receita publica o CPF do sócio mascarado (`***456789**`): tudo aqui é
 * PROVÁVEL (6 dígitos do meio + nome, as duas chaves juntas), e as aeronaves
 * POSSÍVEIS (só o nome). `null` numa fonte = não consultada (fora do ar).
 * As listas trazem até BensSociosPf::ITENS_POR_FONTE; o total de cada uma vem em `totais`.
 */
final readonly class BensSocioPf
{
    /**
     * @param  array{total: float, inscricoes: int, ajuizadas: int}|null  $dividas  resumo da dívida ativa (PGFN); zeros = nenhuma
     * @param  list<stdClass>|null  $sancoes
     * @param  list<stdClass>|null  $acoes
     * @param  list<stdClass>|null  $minerarios
     * @param  list<stdClass>|null  $usinas
     * @param  list<Aeronave>|null  $aeronaves
     * @param  array<string, int>  $totais  por fonte (sancoes, acoes, minerarios, usinas, aeronaves)
     */
    public function __construct(
        public string $nome,
        public string $documento,
        public ?string $qualificacao,
        public ?string $desde,
        public string $chave,
        public ?array $dividas,
        public ?array $sancoes,
        public ?array $acoes,
        public ?array $minerarios,
        public ?array $usinas,
        public ?array $aeronaves,
        public array $totais = [],
    ) {}

    /** Alguma fonte achou algo (para destacar o sócio)? */
    public function temAchado(): bool
    {
        return ($this->dividas['inscricoes'] ?? 0) > 0
            || array_sum($this->totais) > 0;
    }

    public function total(string $fonte): int
    {
        return $this->totais[$fonte] ?? 0;
    }
}
