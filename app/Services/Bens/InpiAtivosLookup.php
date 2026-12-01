<?php

declare(strict_types=1);

namespace App\Services\Bens;

use App\DTO\Bens\RegistroInpi;
use App\Support\DataReceita;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Patentes, desenhos industriais e programas de computador do INPI de titular
 * pessoa jurídica, pela raiz do CNPJ — cópia na base CNPJ da VM
 * (`inpi_ativos`, carga semanal pelo deploy/cnpj-db/bin/inpi-ativos.sh).
 * Vínculo certo (CNPJ do titular atual). Pessoa física não está na cópia.
 *
 * O ESTADO é corrigido pelo prazo NA LEITURA (`prazo_ate`): concedido além da
 * vigência = extinto; pedido além de quando ainda poderia virar bem =
 * arquivado. Assim nada fica "em vigor" entre duas publicações do INPI.
 */
final class InpiAtivosLookup
{
    /** Estado com o corte de prazo de hoje (2 bindings: a data de hoje). */
    private const ESTADO = "case when estado = 'em_vigor' and prazo_ate is not null and prazo_ate < ? then 'extinto'"
        ." when estado = 'pedido' and prazo_ate is not null and prazo_ate < ? then 'arquivado' else estado end";

    public function __construct(private readonly string $connection) {}

    /**
     * Data (AAAA-MM-DD) da carga em uso, ou null se nunca carregada.
     *
     * @throws QueryException base CNPJ indisponível (ou cópia nunca criada)
     */
    public function referencia(): ?string
    {
        return DataReceita::ymd(DB::connection($this->connection)->table('inpi_ativos_cargas')->max('carregado_em'));
    }

    /**
     * Os registros de um tipo (em vigor e pedidos primeiro, mais recentes antes)
     * e as contagens por estado — de todos, não só dos listados.
     *
     * @return array{itens: list<RegistroInpi>, porEstado: array<string, int>}
     *
     * @throws QueryException base CNPJ indisponível
     */
    public function daEmpresa(string $cnpj, string $tipo, int $limite): array
    {
        $basico = $this->basico($cnpj);
        $porEstado = array_fill_keys([RegistroInpi::EM_VIGOR, RegistroInpi::PEDIDO, RegistroInpi::EXTINTO, RegistroInpi::ARQUIVADO], 0);

        if ($basico === null) {
            return ['itens' => [], 'porEstado' => $porEstado];
        }

        $base = fn (): Builder => $this->tabela()->where('cnpj_basico', $basico)->where('tipo', $tipo);

        // Matriz e filial co-titulares: um registro só (DISTINCT sobre a subconsulta
        // — no Postgres o ORDER BY de um DISTINCT só aceita colunas da seleção).
        $itens = array_values(DB::connection($this->connection)->query()
            ->fromSub($this->selecionar($base()), 'r')
            ->distinct()
            ->orderBy('ordem')
            ->orderByDesc('data_deposito')
            ->orderBy('numero_inpi')
            ->limit($limite)
            ->get()
            ->map(fn (stdClass $r): RegistroInpi => $this->registro($r, $tipo))
            ->all());

        $contagem = DB::connection($this->connection)->query()
            ->fromSub($this->selecionar($base()), 'r')
            ->selectRaw('estado_efetivo, count(distinct numero_inpi) as n')
            ->groupBy('estado_efetivo')
            ->get();

        foreach ($contagem as $r) {
            $estado = (string) $r->estado_efetivo;

            if (isset($porEstado[$estado])) {
                $porEstado[$estado] = (int) $r->n;
            }
        }

        return ['itens' => $itens, 'porEstado' => $porEstado];
    }

    /**
     * Só os registros com valor (em vigor e pedidos, com o corte de prazo), dos
     * três tipos — para o monitor de devedora.
     *
     * @return list<RegistroInpi>
     *
     * @throws QueryException base CNPJ indisponível
     */
    public function ativosDaEmpresa(string $cnpj, int $limite): array
    {
        $basico = $this->basico($cnpj);

        if ($basico === null) {
            return [];
        }

        return array_values(DB::connection($this->connection)->query()
            ->fromSub($this->selecionar($this->tabela()->where('cnpj_basico', $basico))->addSelect('tipo'), 'r')
            ->whereIn('estado_efetivo', [RegistroInpi::EM_VIGOR, RegistroInpi::PEDIDO])
            ->distinct()
            ->orderBy('tipo')
            ->orderBy('numero_inpi')
            ->limit($limite)
            ->get()
            ->map(fn (stdClass $r): RegistroInpi => $this->registro($r, (string) $r->tipo))
            ->all());
    }

    private function tabela(): Builder
    {
        return DB::connection($this->connection)->table('inpi_ativos');
    }

    /** Colunas do registro + o estado com o corte de prazo de hoje + a ordem de interesse. */
    private function selecionar(Builder $q): Builder
    {
        $hoje = now()->toDateString();

        return $q->select('numero_inpi', 'natureza', 'titulo', 'data_deposito', 'data_concessao', 'prazo_ate')
            ->selectRaw(self::ESTADO.' as estado_efetivo', [$hoje, $hoje])
            ->selectRaw('case ('.self::ESTADO.") when 'em_vigor' then 0 when 'pedido' then 1 else 2 end as ordem", [$hoje, $hoje]);
    }

    private function basico(string $cnpj): ?string
    {
        $basico = substr(preg_replace('/\D/', '', $cnpj) ?? '', 0, 8);

        return strlen($basico) === 8 ? $basico : null;
    }

    private function registro(stdClass $r, string $tipo): RegistroInpi
    {
        return new RegistroInpi(
            tipo: $tipo,
            numero: (string) $r->numero_inpi,
            natureza: is_string($r->natureza) && $r->natureza !== '' ? $r->natureza : null,
            titulo: is_string($r->titulo) && trim($r->titulo) !== '' ? trim($r->titulo) : null,
            dataDeposito: DataReceita::ymd($r->data_deposito),
            dataConcessao: DataReceita::ymd($r->data_concessao),
            estado: (string) $r->estado_efetivo,
            prazoAte: DataReceita::ymd($r->prazo_ate),
        );
    }
}
