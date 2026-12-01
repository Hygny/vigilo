<?php

declare(strict_types=1);

namespace App\DTO\Contratos;

/**
 * Convênio do Poder Executivo Federal em que a empresa é a CONVENENTE (recebe
 * o recurso). Recurso público recebido para aplicação compulsória em educação,
 * saúde ou assistência social é impenhorável (CPC, art. 833, IX) — o card
 * avisa; o convênio mostra o vínculo e o dinheiro liberado.
 */
final readonly class ConvenioPublico
{
    public function __construct(
        public ?string $numero,
        public ?string $objeto,
        public ?string $orgao,
        public ?string $situacao,
        public ?float $valor,
        public ?float $valorLiberado,
        public ?string $inicioVigencia,
        public ?string $fimVigencia,
    ) {}

    /** Situações que encerram o convênio antes da data de fim. */
    private const TERMINAIS = ['RESCIND', 'CANCEL', 'ANULAD', 'EXTINT', 'CONCLU', 'PRESTAÇÃO DE CONTAS', 'PRESTACAO DE CONTAS', 'ARQUIVAD'];

    /** Vigência ainda não terminou (ou sem data de fim) e a situação não o encerrou. */
    public function vigente(): bool
    {
        $situacao = mb_strtoupper((string) $this->situacao);

        foreach (self::TERMINAIS as $termo) {
            if (str_contains($situacao, $termo)) {
                return false;
            }
        }

        return $this->fimVigencia === null || $this->fimVigencia >= now()->toDateString();
    }
}
