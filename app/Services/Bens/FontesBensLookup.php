<?php

declare(strict_types=1);

namespace App\Services\Bens;

use App\DTO\Bens\AcaoCvm;
use App\DTO\Bens\DireitoMinerario;
use App\DTO\Bens\FinanciamentoBndes;
use App\DTO\Bens\ParticipacaoCvm;
use App\DTO\Bens\Usina;
use Illuminate\Support\Facades\DB;

/**
 * Leitura das cópias locais de ANM, ANEEL, CVM e BNDES (`vigilo:fontes-bens`),
 * sempre pela RAIZ do CNPJ (matriz e filiais são a mesma pessoa jurídica). Cada
 * método devolve os primeiros `$limite` itens na ordem de interesse e o total.
 */
final class FontesBensLookup
{
    public const ANM = 'anm';

    public const ANEEL = 'aneel';

    public const CVM = 'cvm';

    public const BNDES = 'bndes';

    /**
     * Data (AAAA-MM-DD) da carga de cada fonte já carregada; fonte ausente =
     * nunca carregada ("não consultado", nunca "nenhum").
     *
     * @return array<string, string>
     */
    public function referencias(): array
    {
        return DB::table('fontes_bens_cargas')->pluck('carregado_em', 'fonte')
            ->map(fn ($data): string => substr((string) $data, 0, 10))
            ->all();
    }

    /**
     * @return array{itens: list<DireitoMinerario>, total: int, porEstagio: array<string, int>}
     */
    public function minerarios(string $cnpj, int $limite): array
    {
        $basico = $this->basico($cnpj);
        $estagio = 'case when fase in (?, ?, ?, ?) then 0 when fase in (?, ?) then 1 else 2 end';
        $fases = [...DireitoMinerario::FASES_TITULO, ...DireitoMinerario::FASES_PESQUISA];

        // Mesmo processo em nome da matriz e de uma filial: uma linha só.
        $itens = array_values(DB::table('bens_minerarios')
            ->where('cnpj_basico', $basico)
            ->groupBy('processo', 'fase', 'substancias', 'municipios', 'usos')
            ->orderByRaw($estagio, $fases)
            ->orderBy('processo')
            ->limit($limite)
            ->get(['processo', 'fase', 'substancias', 'municipios', 'usos'])
            ->map(fn (object $r): DireitoMinerario => new DireitoMinerario(
                processo: (string) $r->processo,
                fase: (string) $r->fase,
                substancias: $this->textoOuNull($r->substancias),
                municipios: $this->textoOuNull($r->municipios),
                usos: $this->textoOuNull($r->usos),
            ))
            ->all());

        $porEstagio = array_fill_keys(DireitoMinerario::ESTAGIOS, 0);

        DB::table('bens_minerarios')
            ->where('cnpj_basico', $basico)
            ->select('fase')
            ->selectRaw('count(distinct processo) as n')
            ->groupBy('fase')
            ->get()
            ->each(function (object $r) use (&$porEstagio): void {
                $porEstagio[DireitoMinerario::estagioDaFase((string) $r->fase)] += (int) $r->n;
            });

        return ['itens' => $itens, 'total' => array_sum($porEstagio), 'porEstagio' => $porEstagio];
    }

    /**
     * Maior potência atribuível primeiro (potência × participação).
     *
     * @return array{itens: list<Usina>, total: int}
     */
    public function usinas(string $cnpj, int $limite): array
    {
        $basico = $this->basico($cnpj);

        $itens = array_values(DB::table('bens_usinas')
            ->where('cnpj_basico', $basico)
            ->groupBy('ceg', 'nome', 'tipo', 'fase', 'uf', 'municipios', 'potencia_kw', 'regime')
            ->selectRaw('ceg, nome, tipo, fase, uf, municipios, potencia_kw, regime, sum(participacao) as participacao')
            ->orderByRaw('coalesce(potencia_kw, 0) * coalesce(sum(participacao), 0) desc')
            ->orderBy('ceg')
            ->limit($limite)
            ->get()
            ->map(fn (object $r): Usina => new Usina(
                ceg: (string) $r->ceg,
                nome: $this->textoOuNull($r->nome),
                participacao: $r->participacao !== null ? min(100.0, (float) $r->participacao) : null,
                tipo: $this->textoOuNull($r->tipo),
                fase: $this->textoOuNull($r->fase),
                uf: $this->textoOuNull($r->uf),
                municipios: $this->textoOuNull($r->municipios),
                potenciaKw: $r->potencia_kw !== null ? (float) $r->potencia_kw : null,
                regime: $this->textoOuNull($r->regime),
            ))
            ->all());

        $total = (int) DB::table('bens_usinas')->where('cnpj_basico', $basico)->distinct()->count('ceg');

        return ['itens' => $itens, 'total' => $total];
    }

    /**
     * Controladora primeiro, depois a maior posição.
     *
     * @return array{itens: list<AcaoCvm>, total: int}
     */
    public function acoes(string $cnpj, int $limite): array
    {
        $basico = $this->basico($cnpj);

        $itens = array_values(DB::table('bens_acoes_cvm')
            ->where('cnpj_basico', $basico)
            ->groupBy('cnpj_companhia', 'companhia')
            ->selectRaw('cnpj_companhia, companhia, sum(percentual) as percentual, sum(quantidade) as quantidade, max(controlador) as controlador, max(data_referencia) as data_referencia')
            ->orderByRaw('max(controlador) desc, sum(percentual) desc')
            ->orderBy('companhia')
            ->limit($limite)
            ->get()
            ->map(fn (object $r): AcaoCvm => new AcaoCvm(
                cnpjCompanhia: (string) $r->cnpj_companhia,
                companhia: (string) $r->companhia,
                percentual: $r->percentual !== null ? min(100.0, (float) $r->percentual) : null,
                quantidade: $r->quantidade !== null ? (int) $r->quantidade : null,
                controlador: (bool) $r->controlador,
                dataReferencia: $r->data_referencia !== null ? substr((string) $r->data_referencia, 0, 10) : null,
            ))
            ->all());

        $total = (int) DB::table('bens_acoes_cvm')->where('cnpj_basico', $basico)->distinct()->count('cnpj_companhia');

        return ['itens' => $itens, 'total' => $total];
    }

    /**
     * @return array{itens: list<ParticipacaoCvm>, total: int}
     */
    public function participacoesCvm(string $cnpj, int $limite): array
    {
        $basico = $this->basico($cnpj);

        $itens = array_values(DB::table('bens_participacoes_cvm')
            ->where('cnpj_basico', $basico)
            ->groupBy('cnpj_investida', 'investida')
            ->selectRaw('cnpj_investida, investida, max(participacao) as participacao')
            ->orderByRaw('max(participacao) desc')
            ->orderBy('investida')
            ->limit($limite)
            ->get()
            ->map(fn (object $r): ParticipacaoCvm => new ParticipacaoCvm(
                cnpjInvestida: (string) $r->cnpj_investida,
                investida: (string) $r->investida,
                participacao: $r->participacao !== null ? (float) $r->participacao : null,
            ))
            ->all());

        $total = (int) DB::table('bens_participacoes_cvm')->where('cnpj_basico', $basico)->distinct()->count('cnpj_investida');

        return ['itens' => $itens, 'total' => $total];
    }

    /**
     * Um item por contrato (subcréditos somados), ativos e mais recentes primeiro.
     *
     * @return array{itens: list<FinanciamentoBndes>, total: int, ativos: int, valorAtivos: float}
     */
    public function financiamentos(string $cnpj, int $limite): array
    {
        $basico = $this->basico($cnpj);

        $itens = array_values(DB::table('bndes_financiamentos')
            ->where('cnpj_basico', $basico)
            ->groupBy('contrato')
            ->selectRaw("contrato, min(data_contratacao) as data_contratacao, sum(valor_contratado) as valor_contratado,
                sum(valor_desembolsado) as valor_desembolsado, max(produto) as produto, max(forma) as forma,
                max(agente) as agente, max(garantia) as garantia, max(projeto) as projeto, count(*) as subcreditos,
                max(case when situacao = 'ATIVO' then 1 else 0 end) as ativo")
            ->orderByRaw("max(case when situacao = 'ATIVO' then 1 else 0 end) desc, min(data_contratacao) desc")
            ->orderBy('contrato')
            ->limit($limite)
            ->get()
            ->map(fn (object $r): FinanciamentoBndes => new FinanciamentoBndes(
                contrato: (string) $r->contrato,
                dataContratacao: $r->data_contratacao !== null ? substr((string) $r->data_contratacao, 0, 10) : null,
                valorContratado: $r->valor_contratado !== null ? (float) $r->valor_contratado : null,
                valorDesembolsado: $r->valor_desembolsado !== null ? (float) $r->valor_desembolsado : null,
                produto: $this->textoOuNull($r->produto),
                forma: $this->textoOuNull($r->forma),
                agente: $this->textoOuNull($r->agente),
                garantia: $this->textoOuNull($r->garantia),
                ativo: (bool) $r->ativo,
                projeto: $this->textoOuNull($r->projeto),
                subcreditos: (int) $r->subcreditos,
            ))
            ->all());

        $totais = DB::table('bndes_financiamentos')
            ->where('cnpj_basico', $basico)
            ->selectRaw("count(distinct contrato) as total, count(distinct case when situacao = 'ATIVO' then contrato end) as ativos,
                sum(case when situacao = 'ATIVO' then valor_contratado else 0 end) as valor_ativos")
            ->first();

        return [
            'itens' => $itens,
            'total' => (int) ($totais->total ?? 0),
            'ativos' => (int) ($totais->ativos ?? 0),
            'valorAtivos' => (float) ($totais->valor_ativos ?? 0),
        ];
    }

    private function basico(string $cnpj): string
    {
        return substr(preg_replace('/\D/', '', $cnpj) ?? '', 0, 8);
    }

    private function textoOuNull(mixed $v): ?string
    {
        return $v === null || $v === '' ? null : (string) $v;
    }
}
