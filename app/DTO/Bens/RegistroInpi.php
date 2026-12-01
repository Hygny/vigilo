<?php

declare(strict_types=1);

namespace App\DTO\Bens;

/**
 * Patente, desenho industrial ou programa de computador de titular PJ no INPI
 * (cópia `inpi_ativos` na base CNPJ). O estado vem dos despachos publicados na
 * RPI, com o corte de prazo do dia: EM_VIGOR (patente concedida, registro
 * concedido/certificado expedido, dentro da vigência — até `prazoAte`), PEDIDO
 * (em andamento), EXTINTO e ARQUIVADO (sem valor como bem — só contados).
 */
final readonly class RegistroInpi
{
    public const PATENTE = 'patente';

    public const DESENHO = 'desenho';

    public const PROGRAMA = 'programa';

    public const TIPOS = [self::PATENTE, self::DESENHO, self::PROGRAMA];

    public const EM_VIGOR = 'em_vigor';

    public const PEDIDO = 'pedido';

    public const EXTINTO = 'extinto';

    public const ARQUIVADO = 'arquivado';

    public function __construct(
        public string $tipo,
        public string $numero,
        public ?string $natureza,
        public ?string $titulo,
        public ?string $dataDeposito,
        public ?string $dataConcessao,
        public string $estado,
        public ?string $prazoAte = null,
    ) {}

    /** Em vigor ou pedido em andamento: tem valor como bem (ou expectativa de direito). */
    public function ativo(): bool
    {
        return in_array($this->estado, [self::EM_VIGOR, self::PEDIDO], true);
    }

    public function rotuloEstado(): string
    {
        return match ($this->estado) {
            self::EM_VIGOR => match ($this->tipo) {
                self::PATENTE => 'patente concedida',
                self::DESENHO => 'registro concedido',
                default => 'registrado',
            },
            self::PEDIDO => 'pedido em andamento',
            self::EXTINTO => 'extinto',
            default => 'arquivado',
        };
    }

    /** "Patente (invenção) nº 102020000001 — TÍTULO (patente concedida)" (alerta e dossiê). */
    public function descricao(): string
    {
        $tipo = match ($this->tipo) {
            self::PATENTE => 'Patente'.($this->natureza !== null ? ' ('.$this->natureza.')' : ''),
            self::DESENHO => 'Desenho industrial',
            default => 'Programa de computador',
        };

        return sprintf('%s nº %s%s (%s)', $tipo, $this->numero, $this->titulo !== null ? ' — '.mb_strimwidth($this->titulo, 0, 120, '…') : '', $this->rotuloEstado());
    }

    /** Chip do resumo: "3 patente(s) em vigor". */
    public static function rotuloResumo(string $tipo, int $n): string
    {
        return $n.' '.match ($tipo) {
            self::PATENTE => 'patente(s) em vigor',
            self::DESENHO => 'desenho(s) industrial(is) em vigor',
            default => 'programa(s) registrado(s)',
        };
    }

    /** "Nenhuma patente" / "Nenhum desenho industrial" / "Nenhum programa". */
    public static function rotuloNenhum(string $tipo): string
    {
        return match ($tipo) {
            self::PATENTE => 'Nenhuma patente',
            self::DESENHO => 'Nenhum desenho industrial',
            default => 'Nenhum programa',
        };
    }

    public static function rotuloTipo(string $tipo): string
    {
        return match ($tipo) {
            self::PATENTE => 'Patentes',
            self::DESENHO => 'Desenhos industriais',
            default => 'Programas de computador',
        };
    }
}
