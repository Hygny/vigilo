<?php

declare(strict_types=1);

namespace App\DTO\Contratos;

use Illuminate\Support\Str;

/**
 * Dinheiro do governo federal para a empresa, do Portal da Transparência:
 * pagamentos recebidos nos últimos meses (por órgão e mês), convênios como
 * convenente e o resumo do Portal (marcas do que existe sobre ela).
 *
 * `disponivel` false = não consultado agora (sem chave, Portal fora): a tela
 * nunca diz "nenhum" nesse caso. `recursos`/`convenios` null = aquela parte
 * não foi lida (o resumo disse que não há, ou faltou o nome para a busca).
 */
final readonly class RecebimentosReport
{
    /**
     * @param  array<string, bool>  $marcas  marcas booleanas do resumo do Portal (favorecidoDespesas, emitiuNFe, convenios…)
     * @param  list<RecursoRecebido>|null  $recursos
     * @param  list<ConvenioPublico>|null  $convenios
     */
    public function __construct(
        public string $cnpj,
        public bool $configurado,
        public bool $disponivel,
        public array $marcas = [],
        public ?array $recursos = null,
        public bool $recursosTruncados = false,
        public ?array $convenios = null,
        public bool $conveniosTruncados = false,
        public ?int $deAnoMes = null,
        public ?int $ateAnoMes = null,
    ) {}

    public static function naoConfigurado(string $cnpj): self
    {
        return new self($cnpj, configurado: false, disponivel: false);
    }

    public static function indisponivel(string $cnpj): self
    {
        return new self($cnpj, configurado: true, disponivel: false);
    }

    public function marca(string $nome): bool
    {
        return $this->marcas[$nome] ?? false;
    }

    public function totalRecebido(): float
    {
        return array_sum(array_map(fn (RecursoRecebido $r): float => $r->valor, $this->recursos ?? []));
    }

    public function ultimoMes(): ?int
    {
        $meses = array_map(fn (RecursoRecebido $r): int => $r->anoMes, $this->recursos ?? []);

        return $meses !== [] ? max($meses) : null;
    }

    /**
     * Quem paga: por unidade gestora, maior total primeiro.
     *
     * `orgao` vem nulo quando repete o nome da unidade gestora (só muda caixa ou acento).
     *
     * @return list<array{chave: string, ug: ?string, orgao: ?string, orgaoSuperior: ?string, total: float, ultimoMes: int, meses: int}>
     */
    public function pagadores(): array
    {
        $grupos = [];

        foreach ($this->recursos ?? [] as $r) {
            $chave = $r->codigoUg ?? $r->codigoOrgao ?? ($r->ug ?? $r->orgao ?? '?');
            $g = $grupos[$chave] ?? ['chave' => $chave, 'ug' => $r->ug, 'orgao' => $r->orgao, 'orgaoSuperior' => $r->orgaoSuperior, 'total' => 0.0, 'ultimoMes' => 0, 'mesesVistos' => []];
            $g['total'] += $r->valor;
            $g['ultimoMes'] = max($g['ultimoMes'], $r->anoMes);
            $g['mesesVistos'][$r->anoMes] = true;
            $grupos[$chave] = $g;
        }

        $lista = array_map(fn (array $g): array => [
            'chave' => (string) $g['chave'],
            'ug' => $g['ug'],
            'orgao' => $g['orgao'] !== null && self::comparavel($g['orgao']) !== self::comparavel($g['ug']) ? $g['orgao'] : null,
            'orgaoSuperior' => $g['orgaoSuperior'],
            'total' => $g['total'],
            'ultimoMes' => $g['ultimoMes'],
            'meses' => count($g['mesesVistos']),
        ], array_values($grupos));

        usort($lista, fn (array $a, array $b): int => [$b['total'], $b['ultimoMes']] <=> [$a['total'], $a['ultimoMes']]);

        return $lista;
    }

    /** Nome sem caixa nem acento ("UNIVERSIDADE FEDERAL DO PARANA" = "Universidade Federal do Paraná"). */
    private static function comparavel(?string $nome): string
    {
        return Str::lower(Str::ascii(trim((string) $nome)));
    }

    /** @return list<ConvenioPublico> */
    public function conveniosVigentes(): array
    {
        return array_values(array_filter($this->convenios ?? [], fn (ConvenioPublico $c): bool => $c->vigente()));
    }
}
