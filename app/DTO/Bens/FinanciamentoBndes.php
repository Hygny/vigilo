<?php

declare(strict_types=1);

namespace App\DTO\Bens;

/**
 * Contrato de financiamento do BNDES (operação direta ou indireta não
 * automática), com os subcréditos somados. Mostra o que a empresa financiou
 * (obras, máquinas, projetos) e a garantia dada — bem em garantia real tem ônus.
 */
final readonly class FinanciamentoBndes
{
    public function __construct(
        public string $contrato,
        public ?string $dataContratacao,
        public ?float $valorContratado,
        public ?float $valorDesembolsado,
        public ?string $produto,
        public ?string $forma,
        public ?string $agente,
        public ?string $garantia,
        public bool $ativo,
        public ?string $projeto,
        public int $subcreditos,
    ) {}
}
