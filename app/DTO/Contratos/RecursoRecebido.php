<?php

declare(strict_types=1);

namespace App\DTO\Contratos;

/**
 * Valor que um órgão federal (unidade gestora) pagou à empresa num mês — Portal
 * da Transparência, "recebimento de recursos por favorecido". Mostra QUEM paga
 * a devedora: crédito a receber penhorável na fonte pagadora.
 */
final readonly class RecursoRecebido
{
    public function __construct(
        public int $anoMes, // AAAAMM
        public ?string $codigoUg,
        public ?string $ug,
        public ?string $codigoOrgao,
        public ?string $orgao,
        public ?string $orgaoSuperior,
        public float $valor,
    ) {}

    /** "04/2026". */
    public static function mesFormatado(int $anoMes): string
    {
        return sprintf('%02d/%04d', $anoMes % 100, intdiv($anoMes, 100));
    }
}
