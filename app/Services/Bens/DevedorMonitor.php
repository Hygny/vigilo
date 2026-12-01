<?php

declare(strict_types=1);

namespace App\Services\Bens;

use App\DTO\Bens\ConsultaDevedor;
use App\DTO\Bens\DireitoMinerario;
use App\DTO\Bens\Marca;
use App\DTO\Contratos\ContratoPublico;
use App\DTO\Contratos\RecursoRecebido;
use App\Models\MonitoredCompany;
use App\Models\RecuperacaoItem;
use App\Services\Contratos\ContratosPublicos;
use App\Services\Contratos\RecebimentosPublicos;
use App\Services\Graph\OwnershipGraphService;
use App\Support\Cnpj;
use App\Support\ConsultaComTimeout;
use App\Support\RazaoSocial;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Monitor de DEVEDORA (recuperação de crédito): para uma empresa da carteira
 * marcada como devedora, compara o que ela tem agora com o conhecido
 * (`recuperacao_itens`) e devolve só o que é NOVO —
 *
 * - aeronave ativa em nome dela (RAB/ANAC) — bem a penhorar;
 * - participação societária (quotas/ações);
 * - contrato federal vigente (crédito a receber do governo);
 * - marca do INPI (registro em vigor ou pedido em andamento — bem móvel);
 * - direito minerário (ANM), participação em usina (ANEEL), ações em
 *   companhia aberta (CVM) e contrato de financiamento do BNDES;
 * - órgão federal que passou a pagar a devedora (fonte pagadora — crédito a
 *   penhorar na fonte), pelo Portal da Transparência;
 * - possível sucessora (empresa surgida depois da dívida, 2+ sinais).
 *
 * Cada tipo só é comparado quando a fonte respondeu COMPLETA (lista inteira,
 * sem teto nem falha) — senão a volta da fonte viraria "novo". Item que some só
 * é esquecido depois de algumas rodadas seguidas. Linha de base POR TIPO: a 1ª
 * vez que um tipo responde completo, grava sem alertar (inclusive na ativação).
 * Marcar/desmarcar e aplicar disputam a mesma trava da linha da empresa.
 */
final class DevedorMonitor
{
    public const AERONAVE = 'aeronave';

    public const PARTICIPACAO = 'participacao';

    public const CONTRATO = 'contrato';

    public const SUCESSORA = 'sucessora';

    public const MARCA = 'marca';

    public const MINERARIO = 'minerario';

    public const USINA = 'usina';

    public const ACAO = 'acao_cvm';

    public const FINANCIAMENTO = 'bndes';

    public const PROPRIEDADE_INDUSTRIAL = 'inpi_pi';

    public const PAGADOR = 'pagador';

    /**
     * Rótulo (contagem) de cada tipo de item, na ordem de exibição — fonte única
     * do menu Recuperação e do card da devedora.
     */
    public const ROTULOS_CONTAGEM = [
        self::AERONAVE => 'aeronave(s)',
        self::MARCA => 'marca(s)',
        self::PROPRIEDADE_INDUSTRIAL => 'patente(s), desenho(s) ou programa(s)',
        self::MINERARIO => 'direito(s) minerário(s)',
        self::USINA => 'usina(s)',
        self::ACAO => 'posição(ões) em companhia aberta',
        self::PARTICIPACAO => 'participação(ões)',
        self::CONTRATO => 'contrato(s) vigente(s)',
        self::PAGADOR => 'órgão(s) pagador(es)',
        self::FINANCIAMENTO => 'financiamento(s) do BNDES',
        self::SUCESSORA => 'possível(is) sucessora(s)',
    ];

    /**
     * "2 aeronave(s) · 1 marca(s) · …" — só os tipos com algum item, na ordem
     * de exibição; nenhum = "nada encontrado nas fontes".
     *
     * @param  array<string, int>|Collection<string, int>  $contagem
     */
    public static function resumoConhecidos(array|Collection $contagem): string
    {
        $partes = [];

        foreach (self::ROTULOS_CONTAGEM as $tipo => $rotulo) {
            $n = (int) ($contagem[$tipo] ?? 0);

            if ($n > 0) {
                $partes[] = $n.' '.$rotulo;
            }
        }

        return $partes !== [] ? implode(' · ', $partes) : 'nada encontrado nas fontes';
    }

    /** Itens lidos por fonte nova (no teto a lista pode estar cortada → não compara). */
    private const FONTES_LIMITE = 500;

    /** Patentes, desenhos e programas com valor lidos por devedora (como as marcas). */
    private const INPI_LIMITE = 3000;

    /** @var array<string, string>|null datas das cópias locais, lidas uma vez por consultar() */
    private ?array $referencias = null;

    /** Rodadas seguidas sem o item até esquecê-lo. */
    private const AUSENCIAS_PARA_ESQUECER = 3;

    /** Participações lidas (no teto a lista pode estar cortada → não compara). */
    private const PARTICIPACOES = 300;

    /** Tamanho do objeto do contrato na descrição do alerta. */
    private const OBJETO = 120;

    public function __construct(
        private readonly AeronavesLookup $aeronaves,
        private readonly OwnershipGraphService $grafo,
        private readonly ContratosPublicos $contratos,
        private readonly IndiciosEsvaziamento $indicios,
        private readonly MarcasLookup $marcas,
        private readonly FontesBensLookup $fontes,
        private readonly InpiAtivosLookup $inpi,
        private readonly RecebimentosPublicos $recebimentos,
    ) {}

    /**
     * Marca a empresa como devedora (ou troca a data da dívida), sob a trava da
     * linha. Outra data muda quem é "possível sucessora": refaz só a linha de
     * base delas. Devolve true se passou a ser monitorada agora.
     */
    public function marcar(MonitoredCompany $company, ?Carbon $marco): bool
    {
        return DB::transaction(function () use ($company, $marco): bool {
            $atual = MonitoredCompany::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $nova = ! $atual->emRecuperacao();
            $mudouMarco = $atual->recuperacao_marco?->toDateString() !== $marco?->toDateString();

            if (! $nova && $mudouMarco) {
                $atual->recuperacaoItens()->where('tipo', self::SUCESSORA)->delete();
                $atual->recuperacao_tipos = $this->semTipo($atual->tiposSincronizados(), self::SUCESSORA);
            }

            $atual->forceFill(['recuperacao_desde' => $atual->recuperacao_desde ?? now(), 'recuperacao_marco' => $marco])->save();
            $company->setRawAttributes($atual->getAttributes(), sync: true);

            return $nova;
        });
    }

    /** Desliga o monitoramento e esquece o conhecido, sob a trava da linha. */
    public function desmarcar(MonitoredCompany $company): void
    {
        DB::transaction(function () use ($company): void {
            $atual = MonitoredCompany::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $atual->forceFill(['recuperacao_desde' => null, 'recuperacao_marco' => null, 'recuperacao_synced_at' => null, 'recuperacao_tipos' => null])->save();
            $atual->recuperacaoItens()->delete();
            $company->setRawAttributes($atual->getAttributes(), sync: true);
        });
    }

    /**
     * Itens atuais por tipo (fora de transação: base CNPJ, cópia do RAB, Portal).
     */
    public function consultar(MonitoredCompany $company): ConsultaDevedor
    {
        $this->referencias = null; // a carga das cópias pode ter mudado desde a devedora anterior
        $falhou = false;
        $marco = $company->recuperacao_marco?->toDateString();

        $itens = [
            self::AERONAVE => $this->tentar(fn (): ?array => $this->aeronaves($company->cnpj), $falhou),
            self::PARTICIPACAO => $this->tentar(fn (): ?array => $this->participacoes($company->cnpj), $falhou),
            self::CONTRATO => $this->tentar(fn (): ?array => $this->contratos($company->cnpj), $falhou),
            self::PAGADOR => $this->tentar(fn (): ?array => $this->pagadores($company->cnpj), $falhou),
            self::MARCA => $this->tentar(fn (): ?array => $this->marcas($company->cnpj), $falhou),
            self::MINERARIO => $this->tentar(fn (): ?array => $this->minerarios($company->cnpj), $falhou),
            self::USINA => $this->tentar(fn (): ?array => $this->usinas($company->cnpj), $falhou),
            self::ACAO => $this->tentar(fn (): ?array => $this->acoes($company->cnpj), $falhou),
            self::FINANCIAMENTO => $this->tentar(fn (): ?array => $this->financiamentos($company->cnpj), $falhou),
            self::PROPRIEDADE_INDUSTRIAL => $this->tentar(fn (): ?array => $this->propriedadeIndustrial($company->cnpj), $falhou),
            // closure (não arrow fn): o erro da base dentro dos indícios precisa chegar ao $falhou de fora
            self::SUCESSORA => $this->tentar(function () use ($company, $marco, &$falhou): ?array {
                return $this->sucessoras($company->cnpj, $marco, $falhou);
            }, $falhou),
        ];

        return new ConsultaDevedor($itens, $falhou, $marco);
    }

    /**
     * Aplica ao conhecido, travando a linha da empresa (varredura manual ×
     * agendada × marcar/desmarcar não se atropelam).
     *
     * @param  bool  $soLinhaDeBase  só grava os tipos ainda sem linha de base e não conta como checagem (job da ativação: nunca engole alerta nem adia a varredura)
     * @return list<array{tipo: string, chave: string, descricao: string, grave: bool}>
     */
    public function aplicar(MonitoredCompany $company, ConsultaDevedor $consulta, bool $soLinhaDeBase = false): array
    {
        return DB::transaction(function () use ($company, $consulta, $soLinhaDeBase): array {
            $atual = MonitoredCompany::query()->whereKey($company->id)->lockForUpdate()->first();

            if ($atual === null || ! $atual->emRecuperacao()) {
                return []; // saiu da carteira ou deixou de ser devedora no meio da varredura
            }

            $itensPorTipo = $consulta->itens;

            if ($atual->recuperacao_marco?->toDateString() !== $consulta->marco) {
                $itensPorTipo[self::SUCESSORA] = null; // a data mudou depois da consulta: sucessoras de outro marco
            }

            $sincronizados = $atual->tiposSincronizados();
            $novidades = [];

            foreach ($itensPorTipo as $tipo => $itens) {
                if ($itens === null) {
                    continue; // fonte incompleta: não mexe no conhecido desse tipo
                }

                $baseline = ! in_array($tipo, $sincronizados, true);

                if ($soLinhaDeBase && ! $baseline) {
                    continue; // a varredura já cuida desse tipo
                }

                $sincronizados[] = $tipo;
                array_push($novidades, ...$this->comparar($atual, $tipo, $itens, $baseline));
            }

            $atual->recuperacao_tipos = implode(',', array_values(array_unique($sincronizados))) ?: null;

            // Checagem do dia só quando nenhuma fonte deu erro (senão a 2ª passada tenta de novo).
            if (! $soLinhaDeBase && ! $consulta->falhou) {
                $atual->recuperacao_synced_at = now();
            }

            $atual->save();

            return $novidades;
        });
    }

    /**
     * @param  array<array-key, array{descricao: string, grave: bool}>  $itens
     * @return list<array{tipo: string, chave: string, descricao: string, grave: bool}>
     */
    private function comparar(MonitoredCompany $atual, string $tipo, array $itens, bool $baseline): array
    {
        /** @var array<string, RecuperacaoItem> $conhecidos */
        $conhecidos = $atual->recuperacaoItens()->where('tipo', $tipo)->get()->keyBy('chave')->all();
        $novidades = [];
        $vistos = [];
        $agora = now();

        foreach ($itens as $chave => $item) {
            $chave = (string) $chave; // raiz numérica vira chave int no array do PHP

            if (! isset($conhecidos[$chave]) && ! $baseline) {
                $novidades[] = ['tipo' => $tipo, 'chave' => $chave] + $item;
            }

            $vistos[] = ['monitored_company_id' => $atual->id, 'tipo' => $tipo, 'chave' => $chave, 'visto_em' => $agora, 'ausencias' => 0];
        }

        foreach (array_chunk($vistos, 500) as $lote) {
            RecuperacaoItem::query()->upsert($lote, ['monitored_company_id', 'tipo', 'chave'], ['visto_em', 'ausencias']);
        }

        foreach ($conhecidos as $chave => $item) {
            if (isset($itens[(string) $chave])) {
                continue;
            }

            $item->ausencias + 1 >= self::AUSENCIAS_PARA_ESQUECER
                ? $item->delete()
                : $item->forceFill(['ausencias' => $item->ausencias + 1])->save();
        }

        return $novidades;
    }

    /**
     * Roda uma fonte; erro = null + `$falhou` (reportado sem o SQL).
     *
     * @param  callable(): (array<array-key, array{descricao: string, grave: bool}>|null)  $fonte
     * @return array<array-key, array{descricao: string, grave: bool}>|null
     */
    private function tentar(callable $fonte, bool &$falhou): ?array
    {
        try {
            return $fonte();
        } catch (Throwable $e) {
            ConsultaComTimeout::reportarSemDados($e);
            $falhou = true;

            return null;
        }
    }

    /** @return array<array-key, array{descricao: string, grave: bool}>|null */
    private function aeronaves(string $cnpj): ?array
    {
        if (! $this->aeronaves->disponivel()) {
            return null; // cópia do RAB nunca carregada: não se aplica
        }

        $lista = $this->aeronaves->daEmpresa($cnpj);

        if (count($lista) >= AeronavesLookup::LIMITE) {
            return null; // lista no teto: pode estar cortada
        }

        $out = [];

        foreach ($lista as $a) {
            if (! $a->ativa()) {
                continue;
            }

            $detalhes = array_filter([$a->rotuloPapeis(empresa: true), $a->onus() ?? ($a->livre() ? 'sem ônus' : null)]);
            $out[$a->marca] = [
                'descricao' => sprintf('%s — %s (%s)', $a->marca, $a->descricao(), implode(', ', $detalhes)),
                'grave' => $a->livre(), // dela, ativa e sem ônus: penhorável à primeira vista
            ];
        }

        return $out;
    }

    /** @return array<array-key, array{descricao: string, grave: bool}>|null */
    private function marcas(string $cnpj): ?array
    {
        if ($this->marcas->referencia() === null) {
            return null; // cópia do INPI nunca carregada: não se aplica
        }

        $r = $this->marcas->daEmpresa($cnpj);

        if (! $r['completa']) {
            return null; // leitura no teto: pode estar cortada
        }

        $out = [];

        foreach ($r['marcas'] as $m) {
            if ($m->estado() === Marca::INATIVA) {
                continue;
            }

            // Estado na chave: o pedido que vira registro (passa a ser penhorável) também alerta.
            $out[$m->numero.':'.($m->emVigor() ? 'registro' : 'pedido')] = [
                'descricao' => sprintf('%s (%s)', $m->descricao(), $m->emVigor() ? 'registro em vigor' : 'pedido: '.($m->situacao ?? 'em andamento')),
                'grave' => false,
            ];
        }

        return $out;
    }

    /** Fonte local ainda nunca carregada: o tipo não se aplica (nem linha de base). */
    private function carregada(string $fonte): bool
    {
        $this->referencias ??= $this->fontes->referencias(); // uma leitura por consulta

        return isset($this->referencias[$fonte]);
    }

    /**
     * Direito minerário: o estágio vai na chave — o requerimento que vira
     * título de lavra (passa a ser direito de explorar) também alerta.
     *
     * @return array<array-key, array{descricao: string, grave: bool}>|null
     */
    private function minerarios(string $cnpj): ?array
    {
        if (! $this->carregada(FontesBensLookup::ANM)) {
            return null;
        }

        $r = $this->fontes->minerarios($cnpj, self::FONTES_LIMITE);

        if (count($r['itens']) >= self::FONTES_LIMITE) {
            return null;
        }

        $out = [];

        foreach ($r['itens'] as $m) {
            $out[$m->processo.':'.$m->estagio()] = [
                'descricao' => $m->descricao().($m->municipios !== null ? ' · '.mb_strimwidth($m->municipios, 0, 80, '…') : ''),
                'grave' => $m->estagio() === DireitoMinerario::TITULO,
            ];
        }

        return $out;
    }

    /** @return array<array-key, array{descricao: string, grave: bool}>|null */
    private function usinas(string $cnpj): ?array
    {
        if (! $this->carregada(FontesBensLookup::ANEEL)) {
            return null;
        }

        $r = $this->fontes->usinas($cnpj, self::FONTES_LIMITE);

        if (count($r['itens']) >= self::FONTES_LIMITE) {
            return null;
        }

        $out = [];

        foreach ($r['itens'] as $u) {
            $out[$u->ceg] = [
                'descricao' => sprintf('%s (%s)', $u->nome ?? $u->ceg, implode(', ', $u->detalhes())),
                'grave' => $u->emOperacao(),
            ];
        }

        return $out;
    }

    /** @return array<array-key, array{descricao: string, grave: bool}>|null */
    private function acoes(string $cnpj): ?array
    {
        if (! $this->carregada(FontesBensLookup::CVM)) {
            return null;
        }

        $r = $this->fontes->acoes($cnpj, self::FONTES_LIMITE);

        if (count($r['itens']) >= self::FONTES_LIMITE) {
            return null;
        }

        $out = [];

        foreach ($r['itens'] as $a) {
            $out[$a->cnpjCompanhia] = [
                'descricao' => sprintf('%s (%s)%s', $a->companhia, $this->cnpjFormatado($a->cnpjCompanhia), $a->percentual !== null ? ' — '.number_format($a->percentual, 2, ',', '.').'% das ações' : ''),
                'grave' => true, // ação de companhia aberta: penhorável e líquida
            ];
        }

        return $out;
    }

    /** @return array<array-key, array{descricao: string, grave: bool}>|null */
    private function financiamentos(string $cnpj): ?array
    {
        if (! $this->carregada(FontesBensLookup::BNDES)) {
            return null;
        }

        $r = $this->fontes->financiamentos($cnpj, self::FONTES_LIMITE);

        if (count($r['itens']) >= self::FONTES_LIMITE) {
            return null;
        }

        $out = [];

        foreach ($r['itens'] as $f) {
            $partes = array_filter([
                $f->produto,
                $f->valorContratado !== null ? 'R$ '.number_format($f->valorContratado, 2, ',', '.') : null,
                $f->projeto !== null ? mb_strimwidth($f->projeto, 0, self::OBJETO, '…') : null,
            ]);
            $out['c'.$f->contrato] = ['descricao' => 'contrato '.$f->contrato.' · '.implode(' · ', $partes), 'grave' => false];
        }

        return $out;
    }

    /**
     * Patente, desenho industrial e programa (INPI): o estado vai na chave — o
     * pedido que é concedido (vira bem penhorável) também alerta.
     *
     * @return array<array-key, array{descricao: string, grave: bool}>|null
     */
    private function propriedadeIndustrial(string $cnpj): ?array
    {
        if ($this->inpi->referencia() === null) {
            return null; // cópia do INPI nunca carregada: não se aplica
        }

        $lista = $this->inpi->ativosDaEmpresa($cnpj, self::INPI_LIMITE);

        if (count($lista) >= self::INPI_LIMITE) {
            return null; // leitura no teto: pode estar cortada
        }

        $out = [];

        foreach ($lista as $r) {
            $out[$r->tipo.':'.$r->numero.':'.$r->estado] = [
                'descricao' => $r->descricao(),
                'grave' => false,
            ];
        }

        return $out;
    }

    /** @return array<array-key, array{descricao: string, grave: bool}>|null */
    private function participacoes(string $cnpj): ?array
    {
        $lista = $this->grafo->participations($cnpj, self::PARTICIPACOES);

        if (count($lista) >= self::PARTICIPACOES) {
            return null;
        }

        $out = [];

        foreach ($lista as $p) {
            $out[substr($p->cnpj, 0, 8)] = [
                'descricao' => sprintf('%s (%s) — quotas/ações', $this->nome($p->nome, $p->cnpj), $this->cnpjFormatado($p->cnpj)),
                'grave' => false,
            ];
        }

        return $out;
    }

    /**
     * Unidades gestoras federais que pagaram a devedora nos últimos meses: uma
     * nova é uma fonte pagadora nova (crédito a penhorar na fonte).
     *
     * @return array<array-key, array{descricao: string, grave: bool}>|null
     */
    private function pagadores(string $cnpj): ?array
    {
        $report = $this->recebimentos->para($cnpj);

        // Portal sem chave, fora (cache de falha) ou leitura no teto: não compara agora.
        if (! $report->configurado || ! $report->disponivel || $report->recursosTruncados) {
            return null;
        }

        $out = [];

        foreach ($report->pagadores() as $p) {
            $out['ug:'.$p['chave']] = [
                'descricao' => sprintf('%s%s — R$ %s em %d mês(es), último %s',
                    $p['ug'] ?? $p['orgao'] ?? 'Unidade gestora',
                    $p['ug'] !== null && $p['orgao'] !== null ? ' ('.$p['orgao'].')' : '',
                    number_format($p['total'], 2, ',', '.'),
                    $p['meses'],
                    RecursoRecebido::mesFormatado($p['ultimoMes']),
                ),
                'grave' => false,
            ];
        }

        return $out;
    }

    /** @return array<array-key, array{descricao: string, grave: bool}>|null */
    private function contratos(string $cnpj): ?array
    {
        $report = $this->contratos->para($cnpj);

        // Portal sem chave, fora (cache de falha) ou leitura no teto: não compara agora.
        if (! $report->configurado || ! $report->disponivel || $report->truncado) {
            return null;
        }

        $out = [];

        foreach (array_filter($report->contratos, fn (ContratoPublico $c): bool => $c->vigente()) as $c) {
            $chave = $c->id !== null ? (string) $c->id : ($c->numero !== null ? 'n'.$c->numero : null);

            if ($chave === null) {
                continue; // sem identificador estável: não dá para saber se é novo
            }

            $partes = array_filter([
                $c->objeto !== null ? mb_strimwidth($c->objeto, 0, self::OBJETO, '…') : null,
                $c->detalhe(),
                $c->valor() !== null ? 'R$ '.number_format((float) $c->valor(), 2, ',', '.') : null,
            ]);
            $out[$chave] = ['descricao' => implode(' · ', $partes), 'grave' => false];
        }

        return $out;
    }

    /** @return array<array-key, array{descricao: string, grave: bool}>|null */
    private function sucessoras(string $cnpj, ?string $marco, bool &$falhou): ?array
    {
        $report = $this->indicios->para($cnpj, $marco);

        if ($report->semMarco()) {
            $falhou = $falhou || ! $report->pgfnConsultada; // PGFN fora = erro; sem dívida = não se aplica

            return null;
        }

        if ($report->foraDaBase) {
            return null; // empresa ainda fora da base da Receita: não se aplica
        }

        // Varredura falhou, ou o histórico (de onde vêm os ex-sócios procurados) caiu:
        // a lista sairia incompleta e sucessora conhecida seria esquecida/re-alertada.
        if ($report->sucessoras === null || $report->saidas === null) {
            $falhou = true;

            return null;
        }

        if ($report->parcial || $report->totalSucessoras > count($report->sucessoras)) {
            return null; // lista cortada: não compara agora
        }

        $out = [];

        foreach ($report->sucessoras as $s) {
            $comuns = $s->sociosEmComum !== [] ? ' · '.implode(', ', array_slice($s->sociosEmComum, 0, 3)) : '';
            $out[substr($s->cnpj, 0, 8)] = [
                'descricao' => sprintf('%s (%s) — %s%s', $this->nome($s->nome, $s->cnpj), $this->cnpjFormatado($s->cnpj), implode(', ', $s->rotulos()), $comuns),
                'grave' => $s->forte(),
            ];
        }

        return $out;
    }

    /** Nome para o alerta (sai por e-mail/webhook): sem o CPF de MEI/EI, nem mascarado. */
    private function nome(string $nome, string $cnpj): string
    {
        return RazaoSocial::semDocumento($nome) ?? $this->cnpjFormatado($cnpj);
    }

    private function cnpjFormatado(string $cnpj): string
    {
        return Cnpj::tryFrom($cnpj)?->formatted() ?? $cnpj;
    }

    /**
     * @param  list<string>  $tipos
     */
    private function semTipo(array $tipos, string $tipo): ?string
    {
        $resto = array_values(array_diff($tipos, [$tipo]));

        return $resto === [] ? null : implode(',', $resto);
    }
}
