<?php

declare(strict_types=1);

namespace App\DTO\Bens;

/**
 * Posição da empresa como acionista DIRETA de uma companhia aberta, pelo
 * Formulário de Referência mais recente entregue à CVM. Ação de companhia
 * aberta é bem penhorável e de liquidez.
 */
final readonly class AcaoCvm
{
    public function __construct(
        public string $cnpjCompanhia,
        public string $companhia,
        public ?float $percentual,
        public ?int $quantidade,
        public bool $controlador,
        public ?string $dataReferencia,
    ) {}
}
