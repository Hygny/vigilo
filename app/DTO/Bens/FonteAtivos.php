<?php

declare(strict_types=1);

namespace App\DTO\Bens;

/**
 * Uma seção de "Direitos e ativos registrados": os itens listados (os
 * primeiros, na ordem de interesse), o total e a data da cópia. `itens` null =
 * não consultado (cópia nunca carregada ou leitura falhou) — a tela nunca diz
 * "nenhum" nesse caso.
 *
 * @template T
 */
final readonly class FonteAtivos
{
    /**
     * @param  list<T>|null  $itens
     */
    public function __construct(
        public ?array $itens,
        public int $total = 0,
        public ?string $de = null,
    ) {}

    /** @return self<never> */
    public static function naoConsultada(): self
    {
        return new self(null);
    }

    public function consultada(): bool
    {
        return $this->itens !== null;
    }

    /** Há mais do que os listados. */
    public function truncada(): bool
    {
        return $this->itens !== null && $this->total > count($this->itens);
    }
}
