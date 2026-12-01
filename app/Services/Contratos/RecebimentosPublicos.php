<?php

declare(strict_types=1);

namespace App\Services\Contratos;

use App\DTO\Contratos\ConvenioPublico;
use App\DTO\Contratos\RecebimentosReport;
use App\DTO\Contratos\RecursoRecebido;
use App\Services\Risco\Exceptions\PortalUnavailable;
use App\Services\Risco\PortalTransparenciaClient;
use Illuminate\Support\Facades\Cache;

/**
 * Dinheiro do governo federal para uma empresa, consultado na hora no Portal da
 * Transparência (com cache):
 *
 * 1. resumo do CNPJ (`pessoa-juridica`): razão social e as marcas do que existe
 *    sobre ela — as leituras abaixo só acontecem quando o resumo diz que há algo
 *    (poupa o limite da API);
 * 2. pagamentos recebidos nos últimos `meses` por órgão/unidade gestora e mês
 *    (`despesas/recursos-recebidos`) — quem paga a devedora: crédito penhorável;
 * 3. convênios como convenente (`convenios`, filtrado pelo NOME — revalidado
 *    pela raiz do CNPJ de cada registro).
 *
 * Lê em lotes paralelos até a última página ou o teto (marca truncado). Só
 * resultado bom vai para o cache; falha vira "indisponível" por alguns minutos.
 */
final class RecebimentosPublicos
{
    public function __construct(
        private readonly PortalTransparenciaClient $portal,
        private readonly int $meses = 12,
        private readonly int $maxPaginas = 20,
        private readonly int $maxPaginasConvenios = 10,
        private readonly int $cacheMinutos = 1440,
        private readonly int $falhaMinutos = 5,
        private readonly int $prazoSegundos = 20,
    ) {}

    /**
     * @param  int|null  $prazoSegundos  prazo total menor que o padrão (o dossiê, que
     *                                   lê outras fontes na mesma requisição)
     */
    public function para(string $cnpj, ?int $prazoSegundos = null): RecebimentosReport
    {
        $digits = preg_replace('/\D/', '', $cnpj) ?? '';

        if (strlen($digits) !== 14) {
            return RecebimentosReport::indisponivel($digits);
        }

        if (! $this->portal->isConfigured()) {
            return RecebimentosReport::naoConfigurado($digits);
        }

        $chave = 'recebimentos-publicos:'.$digits;
        $cache = Cache::get($chave);

        if ($cache instanceof RecebimentosReport) {
            return $cache;
        }

        if (Cache::has($chave.':falha')) {
            return RecebimentosReport::indisponivel($digits);
        }

        try {
            $report = $this->consultar($digits, $prazoSegundos ?? $this->prazoSegundos);
        } catch (PortalUnavailable $e) {
            report($e);
            Cache::put($chave.':falha', true, now()->addMinutes(max(1, $this->falhaMinutos)));

            return RecebimentosReport::indisponivel($digits);
        }

        Cache::put($chave, $report, now()->addMinutes(max(1, $this->cacheMinutos)));

        return $report;
    }

    /**
     * @throws PortalUnavailable
     */
    private function consultar(string $digits, int $prazoSegundos): RecebimentosReport
    {
        $inicioEm = microtime(true);
        $resumo = $this->portal->pessoaJuridica($digits);
        $marcas = array_filter($resumo ?? [], fn ($v): bool => is_bool($v));

        $ate = now()->startOfMonth();
        $de = $ate->copy()->subMonths(max(1, $this->meses) - 1);

        // O resumo diz se há despesas a favor dela; sem resumo (CNPJ que o
        // Portal não conhece), lê assim mesmo — custa 1 página.
        $recursos = null;
        $recursosTruncados = false;

        if ($resumo === null || ($marcas['favorecidoDespesas'] ?? false)) {
            [$registros, $recursosTruncados] = PaginasPortal::ler(
                fn (array $paginas): array => $this->portal->recursosRecebidosPaginas($digits, $de->format('m/Y'), $ate->format('m/Y'), $paginas),
                $this->maxPaginas,
                $inicioEm,
                $prazoSegundos,
                'recursos-recebidos',
            );
            $recursos = array_values(array_filter(array_map(fn (array $r): ?RecursoRecebido => $this->recurso($r, $digits), $registros)));
        }

        $convenios = null;
        $conveniosTruncados = false;
        $nome = is_string($resumo['razaoSocial'] ?? null) ? trim($resumo['razaoSocial']) : '';

        if (($marcas['convenios'] ?? false) && $nome !== '') {
            [$registros, $conveniosTruncados] = PaginasPortal::ler(
                fn (array $paginas): array => $this->portal->conveniosPorConvenentePaginas($nome, $paginas),
                $this->maxPaginasConvenios,
                $inicioEm,
                $prazoSegundos,
                'convenios',
            );
            $convenios = [];

            foreach ($registros as $r) {
                $convenio = $this->convenio($r, substr($digits, 0, 8));

                if ($convenio !== null) {
                    $convenios[$convenio->numero ?? 'n'.count($convenios)] = $convenio; // dedup pelo número
                }
            }

            $convenios = array_values($convenios);
            usort($convenios, fn (ConvenioPublico $a, ConvenioPublico $b): int => strcmp((string) $b->fimVigencia, (string) $a->fimVigencia));
        }

        return new RecebimentosReport(
            cnpj: $digits,
            configurado: true,
            disponivel: true,
            marcas: $marcas,
            recursos: $recursos,
            recursosTruncados: $recursosTruncados,
            convenios: $convenios,
            conveniosTruncados: $conveniosTruncados,
            deAnoMes: (int) $de->format('Ym'),
            ateAnoMes: (int) $ate->format('Ym'),
        );
    }

    /** @param  array<string, mixed>  $r */
    private function recurso(array $r, string $digits): ?RecursoRecebido
    {
        // Revalida o favorecido (nunca atribui pagamento alheio).
        if ((preg_replace('/\D/', '', $this->texto($r['codigoPessoa'] ?? null) ?? '') ?? '') !== $digits) {
            return null;
        }

        $anoMes = (int) ($r['anoMes'] ?? 0);
        $valor = $r['valor'] ?? null;

        if ($anoMes < 190001 || ! is_numeric($valor)) {
            return null;
        }

        return new RecursoRecebido(
            anoMes: $anoMes,
            codigoUg: $this->texto($r['codigoUG'] ?? null),
            ug: $this->texto($r['nomeUG'] ?? null),
            codigoOrgao: $this->texto($r['codigoOrgao'] ?? null),
            orgao: $this->texto($r['nomeOrgao'] ?? null),
            orgaoSuperior: $this->texto($r['nomeOrgaoSuperior'] ?? null),
            valor: (float) $valor,
        );
    }

    /** @param  array<string, mixed>  $r */
    private function convenio(array $r, string $raiz): ?ConvenioPublico
    {
        $cnpj = preg_replace('/\D/', '', $this->texto(data_get($r, 'convenente.cnpjFormatado')) ?? '') ?? '';

        if (strlen($cnpj) !== 14 || substr($cnpj, 0, 8) !== $raiz) {
            return null; // homônimo: o filtro da API é pelo nome
        }

        return new ConvenioPublico(
            numero: $this->texto(data_get($r, 'dimConvenio.numero')),
            objeto: $this->texto(data_get($r, 'dimConvenio.objeto')),
            orgao: $this->texto(data_get($r, 'orgao.nome')),
            situacao: $this->texto($r['situacao'] ?? null),
            valor: is_numeric($r['valor'] ?? null) ? (float) $r['valor'] : null,
            valorLiberado: is_numeric($r['valorLiberado'] ?? null) ? (float) $r['valorLiberado'] : null,
            inicioVigencia: $this->data($r['dataInicioVigencia'] ?? null),
            fimVigencia: $this->data($r['dataFinalVigencia'] ?? null),
        );
    }

    private function texto(mixed $v): ?string
    {
        if (! is_scalar($v)) {
            return null;
        }

        $v = trim((string) $v);

        return $v === '' ? null : $v;
    }

    private function data(mixed $v): ?string
    {
        $v = $this->texto($v);

        return $v !== null && preg_match('/^\d{4}-\d{2}-\d{2}/', $v) === 1 ? substr($v, 0, 10) : null;
    }
}
