<?php

declare(strict_types=1);

namespace App\DTO\Bens;

/**
 * Processo minerário da empresa no Cadastro Mineiro da ANM. O estágio diz o
 * peso como bem: TÍTULO (concessão de lavra, licenciamento, lavra garimpeira,
 * registro de extração — direito de explorar), PESQUISA (autorização de
 * pesquisa, direito de requerer a lavra) e REQUERIMENTO (pedido em análise).
 */
final readonly class DireitoMinerario
{
    public const TITULO = 'titulo';

    public const PESQUISA = 'pesquisa';

    public const REQUERIMENTO = 'requerimento';

    /** Estágios na ordem de interesse. */
    public const ESTAGIOS = [self::TITULO, self::PESQUISA, self::REQUERIMENTO];

    /** Fases da ANM que são título de lavra (direito de explorar a jazida). */
    public const FASES_TITULO = ['Concessão de Lavra', 'Licenciamento', 'Lavra Garimpeira', 'Registro de Extração'];

    /** Fases de pesquisa outorgada. */
    public const FASES_PESQUISA = ['Autorização de Pesquisa', 'Direito de Requerer a Lavra'];

    public function __construct(
        public string $processo,
        public string $fase,
        public ?string $substancias,
        public ?string $municipios,
        public ?string $usos,
    ) {}

    public static function estagioDaFase(string $fase): string
    {
        return match (true) {
            in_array($fase, self::FASES_TITULO, true) => self::TITULO,
            in_array($fase, self::FASES_PESQUISA, true) => self::PESQUISA,
            default => self::REQUERIMENTO,
        };
    }

    public function estagio(): string
    {
        return self::estagioDaFase($this->fase);
    }

    /** "processo 830001/2010 — OURO (Concessão de Lavra)" (alerta e dossiê). */
    public function descricao(): string
    {
        return sprintf('processo %s — %s (%s)', $this->processo, $this->substancias ?? 'substância não informada', $this->fase);
    }
}
