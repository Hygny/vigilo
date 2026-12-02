<?php

declare(strict_types=1);

namespace App\Services\Pessoas;

use App\DTO\Pessoas\BensSocioPf;
use App\Services\Bens\AeronavesLookup;
use App\Support\ConsultaComTimeout;
use App\Support\Cpf;
use App\Support\DataReceita;
use App\Support\NomeSocio;
use App\Support\PessoaChave;
use App\Support\Tentar;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Bens dos sócios PESSOA FÍSICA da devedora (Vigilo interno). Quem chama já
 * passou pela permissão e registrou a consulta (AuditoriaSensivel::liberar) —
 * este serviço só lê.
 *
 * Sócios PF do quadro atual da Receita (CPF mascarado `***456789**` + nome) e,
 * para cada um, pelos 6 dígitos do meio + nome normalizado (as duas chaves
 * sempre juntas — nunca se reconstrói CPF): dívida ativa da União (PGFN),
 * sanções (CGU), ações (CVM), direitos minerários (ANM), usinas (ANEEL); só
 * pelo nome, aeronaves (ANAC). Uma consulta por fonte para todos os sócios
 * (duas nas cópias locais: o total e as primeiras ITENS_POR_FONTE de cada um).
 * Cada fonte degrada sozinha por {@see Tentar::semVazar()} (nada de CPF/nome no log).
 */
final class BensSociosPf
{
    /** Sócios PF analisados por empresa (o quadro raramente passa disso). */
    public const MAX_SOCIOS = 30;

    /** Itens listados por fonte e sócio (o total vem junto). */
    public const ITENS_POR_FONTE = 10;

    /** Identificador de sócio PESSOA FÍSICA na base da Receita. */
    private const SOCIO_PF = '2';

    public function __construct(
        private readonly string $connection,
        private readonly AeronavesLookup $aeronaves,
        private readonly int $timeoutMs = 5000,
    ) {}

    /**
     * @return array{socios: list<BensSocioPf>, total: int, indisponiveis: list<string>}|null null = base CNPJ fora (sócios não consultados)
     */
    public function daEmpresa(string $cnpj): ?array
    {
        $basico = substr(preg_replace('/\D/', '', $cnpj) ?? '', 0, 8);
        $vazio = ['socios' => [], 'total' => 0, 'indisponiveis' => []];

        if (strlen($basico) !== 8) {
            return $vazio;
        }

        $socios = Tentar::semVazar('Bens dos sócios PF: sócios da Receita', fn (): array => $this->socios($basico));

        if ($socios === null) {
            return null;
        }

        $total = count($socios);
        $socios = array_slice($socios, 0, self::MAX_SOCIOS);

        if ($socios === []) {
            return $vazio;
        }

        $dividas = Tentar::semVazar('Bens dos sócios PF: dívida ativa (PGFN)', fn (): array => $this->dividas($socios));
        $locais = [
            'sancoes' => Tentar::semVazar('Bens dos sócios PF: pf_sancoes_cgu', fn (): array => $this->porPessoa('pf_sancoes_cgu', $socios, ['fonte', 'categoria', 'orgao', 'data_inicio'], 'data_inicio desc')),
            'acoes' => Tentar::semVazar('Bens dos sócios PF: pf_acoes_cvm', fn (): array => $this->porPessoa('pf_acoes_cvm', $socios, ['companhia', 'percentual', 'direta', 'via_companhia'], 'percentual desc')),
            'minerarios' => Tentar::semVazar('Bens dos sócios PF: pf_minerarios', fn (): array => $this->porPessoa('pf_minerarios', $socios, ['processo', 'substancias', 'fase'], 'processo asc')),
            'usinas' => Tentar::semVazar('Bens dos sócios PF: pf_usinas', fn (): array => $this->porPessoa('pf_usinas', $socios, ['ceg', 'usina', 'participacao', 'tipo', 'uf'], 'ceg asc')),
        ];
        $aeronaves = Tentar::semVazar('Bens dos sócios PF: aeronaves (ANAC)', fn (): ?array => $this->aeronaves->disponivel()
            ? $this->aeronaves->daPessoas(array_column($socios, 'nome'))
            : null);

        $resultado = [];
        foreach ($socios as $chave => $s) {
            $totais = array_map(fn (?array $porPessoa): int => $porPessoa['totais'][$chave] ?? 0, $locais);
            $daPessoa = $aeronaves === null ? null : ($aeronaves[$s['norm']] ?? []);
            $totais['aeronaves'] = count($daPessoa ?? []);

            $resultado[] = new BensSocioPf(
                nome: $s['nome'],
                documento: $s['documento'],
                qualificacao: $s['qualificacao'],
                desde: $s['desde'],
                chave: PessoaChave::para($s['documento'], $s['nome']),
                dividas: $dividas === null ? null : ($dividas[$chave] ?? ['total' => 0.0, 'inscricoes' => 0, 'ajuizadas' => 0]),
                sancoes: $this->primeiros($locais['sancoes'], $chave),
                acoes: $this->primeiros($locais['acoes'], $chave),
                minerarios: $this->primeiros($locais['minerarios'], $chave),
                usinas: $this->primeiros($locais['usinas'], $chave),
                aeronaves: $daPessoa === null ? null : array_slice($daPessoa, 0, self::ITENS_POR_FONTE),
                totais: $totais,
            );
        }

        $rotulos = ['sancoes' => 'sanções (CGU)', 'acoes' => 'ações (CVM)', 'minerarios' => 'direitos minerários (ANM)', 'usinas' => 'usinas (ANEEL)'];
        $indisponiveis = [];
        foreach ($locais as $fonte => $porPessoa) {
            if ($porPessoa === null) {
                $indisponiveis[] = $rotulos[$fonte];
            }
        }
        if ($aeronaves === null) {
            $indisponiveis[] = 'aeronaves (ANAC)';
        }

        return ['socios' => $resultado, 'total' => $total, 'indisponiveis' => $indisponiveis];
    }

    /**
     * Sócios PF do quadro atual, um por (6 dígitos do meio + nome normalizado),
     * pelo `idx_socios_cnpj_basico`.
     *
     * @return array<string, array{nome: string, documento: string, meio: string, norm: string, qualificacao: ?string, desde: ?string}>
     */
    private function socios(string $basico): array
    {
        $db = DB::connection($this->connection);

        $linhas = ConsultaComTimeout::executar($db, $this->timeoutMs, fn (): array => $db->table('socios as s')
            ->leftJoin('qualificacoes_socios as q', 's.qualificacao_do_socio', '=', 'q.codigo')
            ->where('s.cnpj_basico', $basico)
            ->where('s.identificador_de_socio', self::SOCIO_PF)
            ->orderBy('s.nome_socio')
            ->get(['s.nome_socio', 's.cnpj_cpf_do_socio', 's.data_entrada_sociedade', 'q.descricao as qualificacao'])
            ->all());

        $socios = [];
        foreach ($linhas as $l) {
            $nome = is_string($l->nome_socio ?? null) ? trim($l->nome_socio, ' ') : '';
            $documento = is_string($l->cnpj_cpf_do_socio ?? null) ? $l->cnpj_cpf_do_socio : '';
            $meio = preg_match('/^\*{3}\d{6}\*{2}$/', $documento) === 1 ? Cpf::meio($documento) : null;

            if ($nome === '' || $meio === null) {
                continue; // sem nome ou documento fora da máscara da Receita: nada a casar
            }

            $norm = NomeSocio::norm($nome);
            $socios[$meio.'|'.$norm] ??= [
                'nome' => $nome,
                'documento' => $documento,
                'meio' => $meio,
                'norm' => $norm,
                'qualificacao' => is_string($l->qualificacao ?? null) ? $l->qualificacao : null,
                'desde' => DataReceita::ymd($l->data_entrada_sociedade ?? null),
            ];
        }

        return $socios;
    }

    /**
     * Resumo da dívida ativa por sócio, numa consulta só (índice coberto
     * `idx_pgfn_dividas_pf_pessoa`).
     *
     * @param  array<string, array{meio: string, norm: string}>  $socios
     * @return array<string, array{total: float, inscricoes: int, ajuizadas: int}>
     */
    private function dividas(array $socios): array
    {
        $db = DB::connection($this->connection);

        $linhas = ConsultaComTimeout::executar($db, $this->timeoutMs, fn (): array => $db->table('pgfn_dividas_pf')
            ->where(fn (Builder $w) => $this->pares($w, $socios))
            ->groupBy('cpf_meio', 'nome_norm')
            ->selectRaw('cpf_meio, nome_norm, count(*) as inscricoes, coalesce(sum(valor), 0) as total, sum(case when ajuizado then 1 else 0 end) as ajuizadas')
            ->get()
            ->all());

        $resumo = [];
        foreach ($linhas as $l) {
            $resumo[$l->cpf_meio.'|'.$l->nome_norm] = [
                'total' => (float) $l->total,
                'inscricoes' => (int) $l->inscricoes,
                'ajuizadas' => (int) $l->ajuizadas,
            ];
        }

        return $resumo;
    }

    /**
     * As primeiras ITENS_POR_FONTE linhas de cada sócio numa tabela `pf_*` local
     * (só as colunas exibidas — nada de CPF completo) e o total de cada um.
     *
     * @param  array<string, array{meio: string, norm: string}>  $socios
     * @param  list<string>  $colunas
     * @param  literal-string  $ordem
     * @return array{linhas: array<string, list<stdClass>>, totais: array<string, int>}
     */
    private function porPessoa(string $tabela, array $socios, array $colunas, string $ordem): array
    {
        $totais = [];
        foreach (DB::table($tabela)->where(fn (Builder $w) => $this->pares($w, $socios))->groupBy('cpf_meio', 'nome_norm')
            ->selectRaw('cpf_meio, nome_norm, count(*) as total')->get() as $t) {
            $totais[$t->cpf_meio.'|'.$t->nome_norm] = (int) $t->total;
        }

        $numeradas = DB::table($tabela)
            ->where(fn (Builder $w) => $this->pares($w, $socios))
            ->select(['cpf_meio', 'nome_norm', ...$colunas])
            ->selectRaw('row_number() over (partition by cpf_meio, nome_norm order by '.$ordem.') as ordem_no_socio');

        $linhas = [];
        foreach (DB::query()->fromSub($numeradas, 't')->where('ordem_no_socio', '<=', self::ITENS_POR_FONTE)->orderBy('ordem_no_socio')->get() as $l) {
            $linhas[$l->cpf_meio.'|'.$l->nome_norm][] = $l;
        }

        return ['linhas' => $linhas, 'totais' => $totais];
    }

    /**
     * Os primeiros ITENS_POR_FONTE do sócio numa fonte (null = fonte não consultada).
     *
     * @param  array{linhas: array<string, list<stdClass>>, totais: array<string, int>}|null  $porPessoa
     * @return list<stdClass>|null
     */
    private function primeiros(?array $porPessoa, string $chave): ?array
    {
        return $porPessoa === null ? null : ($porPessoa['linhas'][$chave] ?? []);
    }

    /**
     * (cpf_meio = ? AND nome_norm = ?) OR … — as duas chaves sempre juntas.
     *
     * @param  array<string, array{meio: string, norm: string}>  $socios
     */
    private function pares(Builder $w, array $socios): void
    {
        foreach ($socios as $s) {
            $w->orWhere(fn (Builder $par) => $par->where('cpf_meio', $s['meio'])->where('nome_norm', $s['norm']));
        }
    }
}
