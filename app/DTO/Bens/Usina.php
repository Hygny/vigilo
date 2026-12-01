<?php

declare(strict_types=1);

namespace App\DTO\Bens;

/**
 * Participação da empresa numa usina de geração (ANEEL: agentes de geração +
 * SIGA). Participação em usina é ativo de valor (receita de energia).
 */
final readonly class Usina
{
    private const TIPOS = [
        'UHE' => 'hidrelétrica',
        'PCH' => 'pequena central hidrelétrica',
        'CGH' => 'central geradora hidrelétrica',
        'EOL' => 'eólica',
        'UFV' => 'solar fotovoltaica',
        'UTE' => 'termelétrica',
        'UTN' => 'termonuclear',
        'CGU' => 'undi-elétrica',
    ];

    public function __construct(
        public string $ceg,
        public ?string $nome,
        public ?float $participacao,
        public ?string $tipo,
        public ?string $fase,
        public ?string $uf,
        public ?string $municipios,
        public ?float $potenciaKw,
        public ?string $regime,
    ) {}

    public function rotuloTipo(): ?string
    {
        return $this->tipo !== null ? (self::TIPOS[$this->tipo] ?? $this->tipo) : null;
    }

    /**
     * "pequena central hidrelétrica, 11,5 MW, MG, 60,00% da usina, Operação" (alerta e dossiê).
     *
     * @return list<string>
     */
    public function detalhes(): array
    {
        return array_values(array_filter([
            $this->rotuloTipo(),
            $this->potencia(),
            $this->uf,
            $this->participacao !== null ? number_format($this->participacao, 2, ',', '.').'% da usina' : null,
            $this->fase,
        ], fn (?string $v): bool => $v !== null && $v !== ''));
    }

    public function emOperacao(): bool
    {
        return $this->fase === 'Operação';
    }

    /** "1.140 MW" / "11,5 MW" / "850 kW". */
    public function potencia(): ?string
    {
        if ($this->potenciaKw === null || $this->potenciaKw <= 0) {
            return null;
        }

        if ($this->potenciaKw < 1000) {
            return number_format($this->potenciaKw, 0, ',', '.').' kW';
        }

        $mw = $this->potenciaKw / 1000;
        $casas = $mw < 100 && fmod($mw, 1.0) !== 0.0 ? 1 : 0;

        return number_format($mw, $casas, ',', '.').' MW';
    }
}
