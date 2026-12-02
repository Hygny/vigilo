<?php

declare(strict_types=1);

namespace App\Services\Pessoas;

use App\DTO\Bens\DireitoMinerario;
use App\Models\PessoaMonitorada;
use App\Models\PessoaMonitoradaItem;
use App\Models\User;
use App\Services\Bens\AeronavesLookup;
use App\Services\Bens\FontesBensLookup;
use App\Support\ConsultaComTimeout;
use App\Support\Cpf;
use App\Support\NomeSocio;
use App\Support\RazaoSocial;
use App\Support\Tentar;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Monitor de PESSOA FÍSICA devedora (Vigilo interno): compara os bens que as
 * fontes abertas mostram agora com o conhecido (`pessoa_monitorada_itens`) e
 * devolve só o que é NOVO —
 *
 * - participação societária (sócio na Receita: CPF mascarado + nome);
 * - ações/participações em companhia aberta (CVM, pelo CPF completo);
 * - direito minerário (ANM) e participação em usina (ANEEL): 6 dígitos + nome;
 * - aeronave ativa (ANAC) — só pelo nome, "possível".
 *
 * `grave` (destaque na tela): título de lavra e aeronave ativa sem ônus.
 *
 * Mesma regra do DevedorMonitor das empresas: cada tipo só é comparado com a
 * fonte COMPLETA (sem teto nem falha); linha de base por tipo (a 1ª vez grava
 * sem alertar); item que some só é esquecido depois de algumas rodadas. Toda
 * leitura passa por {@see Tentar::semVazar()} (CPF/nome nunca vão ao log).
 */
final class PessoaMonitor
{
    public const PARTICIPACAO = 'participacao';

    public const ACAO = 'acao_cvm';

    public const MINERARIO = 'minerario';

    public const USINA = 'usina';

    public const AERONAVE = 'aeronave';

    /** Rótulo de cada tipo, na ordem de exibição. */
    public const ROTULOS = [
        self::PARTICIPACAO => 'Participação societária',
        self::ACAO => 'Ações em companhia aberta (CVM)',
        self::MINERARIO => 'Direito minerário (ANM)',
        self::USINA => 'Usina de energia (ANEEL)',
        self::AERONAVE => 'Aeronave (ANAC, só pelo nome)',
    ];

    /** Linhas de sócio lidas por CPF mascarado; acima disso a lista conta como incompleta. */
    public const LIMITE_SOCIOS = 2000;

    private const AUSENCIAS_PARA_ESQUECER = 3;

    /** @var array<string, string>|null cópias locais carregadas (uma leitura por consulta) */
    private ?array $referencias = null;

    public function __construct(
        private readonly string $connection,
        private readonly AeronavesLookup $aeronaves,
        private readonly FontesBensLookup $fontes,
        private readonly int $timeoutMs = 5000,
    ) {}

    /**
     * Passa a monitorar a pessoa na organização (ou devolve a já monitorada com
     * os mesmos 6 dígitos + nome).
     *
     * @return array{0: PessoaMonitorada, 1: bool} [pessoa, nova?]
     */
    public function monitorar(int $organizationId, string $cpf, string $nome, ?User $por): array
    {
        $cpf = Cpf::completo($cpf) ?? throw new InvalidArgumentException('CPF inválido');
        $nome = mb_substr(trim($nome), 0, 200);
        $norm = self::chaveDoNome($nome);

        if ($norm === '') {
            throw new InvalidArgumentException('Nome vazio');
        }

        $meio = (string) Cpf::meio($cpf);

        if (($pessoa = $this->mesmaPessoa($organizationId, $meio, $norm)->first()) !== null) {
            return [$pessoa, false];
        }

        try {
            $pessoa = new PessoaMonitorada;
            $pessoa->forceFill([
                'organization_id' => $organizationId,
                'cpf' => $cpf,
                'cpf_meio' => $meio,
                'nome' => $nome,
                'nome_norm' => $norm,
                'criado_por_id' => $por?->id,
                'desde' => now(),
            ])->save();

            return [$pessoa, true];
        } catch (UniqueConstraintViolationException) {
            // Dois cliques ao mesmo tempo: a outra requisição criou primeiro.
            return [$this->mesmaPessoa($organizationId, $meio, $norm)->firstOrFail(), false];
        }
    }

    /** A pessoa (6 dígitos do meio + nome) já monitorada pela organização, ou null. */
    public function monitorada(int $organizationId, string $meio, string $nome): ?PessoaMonitorada
    {
        $norm = self::chaveDoNome($nome);

        return $norm === '' ? null : $this->mesmaPessoa($organizationId, $meio, $norm)->first();
    }

    /** O `nome_norm` da chave única — a mesma conta para gravar e para procurar. */
    private static function chaveDoNome(string $nome): string
    {
        return (string) NomeSocio::paraColuna(mb_substr(trim($nome), 0, 200));
    }

    /** @return Builder<PessoaMonitorada> a chave única: organização + 6 dígitos + nome normalizado */
    private function mesmaPessoa(int $organizationId, string $meio, string $norm): Builder
    {
        return PessoaMonitorada::query()
            ->where('organization_id', $organizationId)
            ->where('cpf_meio', $meio)
            ->where('nome_norm', $norm);
    }

    /** Para de monitorar: esquece o conhecido e os alertas (cascata). */
    public function parar(PessoaMonitorada $pessoa): void
    {
        $pessoa->delete();
    }

    /**
     * Bens atuais por tipo (null = fonte incompleta ou fora) e se alguma fonte falhou.
     *
     * @return array{itens: array<string, array<string, array{descricao: string, grave: bool}>|null>, falhou: bool}
     */
    public function consultar(PessoaMonitorada $pessoa): array
    {
        $this->referencias = null;
        $falhou = false;
        $itens = [];

        foreach ([
            self::PARTICIPACAO => fn (): ?array => $this->participacoes($pessoa),
            self::ACAO => fn (): ?array => $this->acoes($pessoa),
            self::MINERARIO => fn (): ?array => $this->minerarios($pessoa),
            self::USINA => fn (): ?array => $this->usinas($pessoa),
            self::AERONAVE => fn (): ?array => $this->aeronavesDa($pessoa),
        ] as $tipo => $fonte) {
            // null = incompleta (sem erro) ou falha; só a falha impede a checagem do dia.
            try {
                $itens[$tipo] = $fonte();
            } catch (Throwable $e) {
                Tentar::registrarSemVazar("Pessoa monitorada: {$tipo}", $e);
                $itens[$tipo] = null;
                $falhou = true;
            }
        }

        return ['itens' => $itens, 'falhou' => $falhou];
    }

    /**
     * Aplica ao conhecido sob a trava da linha da pessoa (varredura × parar × job).
     *
     * @param  array{itens: array<string, array<string, array{descricao: string, grave: bool}>|null>, falhou: bool}  $consulta
     * @param  bool  $soLinhaDeBase  só os tipos ainda sem linha de base, sem contar como checagem (job da ativação)
     * @return list<array{tipo: string, chave: string, descricao: string, grave: bool}>
     */
    public function aplicar(PessoaMonitorada $pessoa, array $consulta, bool $soLinhaDeBase = false): array
    {
        return DB::transaction(function () use ($pessoa, $consulta, $soLinhaDeBase): array {
            $atual = PessoaMonitorada::query()->whereKey($pessoa->id)->lockForUpdate()->first();

            if ($atual === null) {
                return []; // deixou de ser monitorada no meio da varredura
            }

            $sincronizados = $atual->tiposSincronizados();
            $novidades = [];

            foreach ($consulta['itens'] as $tipo => $itens) {
                if ($itens === null) {
                    continue; // fonte incompleta: não mexe no conhecido desse tipo
                }

                $baseline = ! in_array($tipo, $sincronizados, true);

                if ($soLinhaDeBase && ! $baseline) {
                    continue;
                }

                $sincronizados[] = $tipo;
                array_push($novidades, ...$this->comparar($atual, $tipo, $itens, $baseline));
            }

            $atual->tipos = implode(',', array_values(array_unique($sincronizados))) ?: null;

            if (! $soLinhaDeBase && ! $consulta['falhou']) {
                $atual->synced_at = now();
            }

            $atual->save();

            foreach ($novidades as $n) {
                $atual->alertas()->create($n + ['detectado_em' => now()]);
            }

            return $novidades;
        });
    }

    /**
     * @param  array<string, array{descricao: string, grave: bool}>  $itens
     * @return list<array{tipo: string, chave: string, descricao: string, grave: bool}>
     */
    private function comparar(PessoaMonitorada $atual, string $tipo, array $itens, bool $baseline): array
    {
        /** @var array<string, PessoaMonitoradaItem> $conhecidos */
        $conhecidos = PessoaMonitoradaItem::query()
            ->where('pessoa_monitorada_id', $atual->id)
            ->where('tipo', $tipo)
            ->get()
            ->mapWithKeys(fn (PessoaMonitoradaItem $i): array => [(string) $i->chave => $i])
            ->all();
        $novidades = [];
        $vistos = [];
        $agora = now();

        foreach ($itens as $chave => $item) {
            $chave = (string) $chave; // raiz numérica vira chave int no array do PHP

            if (! isset($conhecidos[$chave]) && ! $baseline) {
                $novidades[] = ['tipo' => $tipo, 'chave' => $chave, 'descricao' => mb_substr($item['descricao'], 0, 300), 'grave' => $item['grave']];
            }

            $vistos[] = ['pessoa_monitorada_id' => $atual->id, 'tipo' => $tipo, 'chave' => $chave, 'visto_em' => $agora, 'ausencias' => 0];
        }

        foreach (array_chunk($vistos, 500) as $lote) {
            PessoaMonitoradaItem::query()->upsert($lote, ['pessoa_monitorada_id', 'tipo', 'chave'], ['visto_em', 'ausencias']);
        }

        foreach ($conhecidos as $chave => $item) {
            if (isset($itens[$chave])) {
                continue;
            }

            $item->ausencias + 1 >= self::AUSENCIAS_PARA_ESQUECER
                ? $item->delete()
                : $item->forceFill(['ausencias' => $item->ausencias + 1])->save();
        }

        return $novidades;
    }

    /**
     * Empresas em que a pessoa é sócia: as linhas com o CPF mascarado dela,
     * filtradas pelo nome normalizado (como as demais fontes mascaradas).
     *
     * @return array<string, array{descricao: string, grave: bool}>|null
     */
    private function participacoes(PessoaMonitorada $p): ?array
    {
        $db = DB::connection($this->connection);

        $linhas = ConsultaComTimeout::executar($db, $this->timeoutMs, fn (): array => $db->table('socios as s')
            ->leftJoin('empresas as e', 'e.cnpj_basico', '=', 's.cnpj_basico')
            ->where('s.cnpj_cpf_do_socio', '***'.$p->cpf_meio.'**')
            ->where('s.identificador_de_socio', '2')
            ->limit(self::LIMITE_SOCIOS + 1)
            ->get(['s.cnpj_basico', 's.nome_socio', 'e.razao_social'])
            ->all());

        if (count($linhas) > self::LIMITE_SOCIOS) {
            return null; // lista cortada: a volta do resto viraria "novo"
        }

        $out = [];
        foreach ($linhas as $l) {
            if (! is_string($l->nome_socio ?? null) || NomeSocio::norm(trim($l->nome_socio)) !== $p->nome_norm) {
                continue; // mesmo CPF parcial, outro nome: outra pessoa provável
            }

            $basico = (string) $l->cnpj_basico;
            $razao = RazaoSocial::exibir(is_string($l->razao_social ?? null) ? $l->razao_social : null) ?? $basico;
            $out[$basico] = ['descricao' => "Sócia(o) de {$razao}", 'grave' => false];
        }

        return $out;
    }

    /** @return array<string, array{descricao: string, grave: bool}>|null */
    private function acoes(PessoaMonitorada $p): ?array
    {
        if (! $this->carregada(FontesBensLookup::CVM)) {
            return null;
        }

        $out = [];
        foreach (DB::table('pf_acoes_cvm')->where('cpf', $p->cpf)->get() as $a) {
            $pct = $a->percentual !== null ? ' ('.number_format((float) $a->percentual, 2, ',', '.').'%)' : '';
            $out[(string) $a->cnpj_companhia] = [
                'descricao' => $a->direta
                    ? "Ações de {$a->companhia}{$pct}"
                    : "Participação em {$a->companhia}{$pct}, acionista de {$a->via_companhia}",
                'grave' => false,
            ];
        }

        return $out;
    }

    /** @return array<string, array{descricao: string, grave: bool}>|null */
    private function minerarios(PessoaMonitorada $p): ?array
    {
        if (! $this->carregada(FontesBensLookup::ANM)) {
            return null;
        }

        // O estágio vai na chave (como no DevedorMonitor): a pesquisa que vira
        // título de lavra — direito de explorar, de valor — também alerta.
        $out = [];
        foreach (DB::table('pf_minerarios')->where('cpf_meio', $p->cpf_meio)->where('nome_norm', $p->nome_norm)->get() as $m) {
            $estagio = DireitoMinerario::estagioDaFase((string) $m->fase);
            $out[$m->processo.':'.$estagio] = [
                'descricao' => sprintf('Direito minerário %s — %s%s', $m->processo, $m->fase, $m->substancias ? " ({$m->substancias})" : ''),
                'grave' => $estagio === DireitoMinerario::TITULO,
            ];
        }

        return $out;
    }

    /** @return array<string, array{descricao: string, grave: bool}>|null */
    private function usinas(PessoaMonitorada $p): ?array
    {
        if (! $this->carregada(FontesBensLookup::ANEEL)) {
            return null;
        }

        $out = [];
        foreach (DB::table('pf_usinas')->where('cpf_meio', $p->cpf_meio)->where('nome_norm', $p->nome_norm)->get() as $u) {
            $pct = $u->participacao !== null ? number_format((float) $u->participacao, 2, ',', '.').'% de ' : '';
            $out[(string) $u->ceg] = ['descricao' => 'Participação em usina: '.$pct.($u->usina ?? $u->ceg), 'grave' => false];
        }

        return $out;
    }

    /** @return array<string, array{descricao: string, grave: bool}>|null */
    private function aeronavesDa(PessoaMonitorada $p): ?array
    {
        if (! $this->aeronaves->disponivel()) {
            return null; // cópia do RAB nunca carregada
        }

        $lista = $this->aeronaves->daPessoa($p->nome);

        if (count($lista) >= AeronavesLookup::LIMITE) {
            return null; // no teto: pode estar cortada
        }

        $out = [];
        foreach ($lista as $a) {
            if ($a->ativa()) {
                $out[$a->marca] = [
                    'descricao' => sprintf('Aeronave %s — %s (possível: vínculo só pelo nome)', $a->marca, $a->descricao()),
                    'grave' => $a->livre(), // ativa e sem ônus: penhorável à primeira vista
                ];
            }
        }

        return $out;
    }

    private function carregada(string $fonte): bool
    {
        $this->referencias ??= $this->fontes->referencias();

        return isset($this->referencias[$fonte]);
    }
}
