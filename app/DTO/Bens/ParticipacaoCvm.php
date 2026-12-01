<?php

declare(strict_types=1);

namespace App\DTO\Bens;

/**
 * Sociedade em que a companhia aberta declara participação no Formulário de
 * Referência (CVM), com o percentual — complementa a lista da Receita, que não
 * traz o %.
 */
final readonly class ParticipacaoCvm
{
    public function __construct(
        public string $cnpjInvestida,
        public string $investida,
        public ?float $participacao,
    ) {}
}
