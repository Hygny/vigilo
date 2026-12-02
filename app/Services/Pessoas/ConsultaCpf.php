<?php

declare(strict_types=1);

namespace App\Services\Pessoas;

use App\DTO\Pessoas\ConsultaCpfReport;
use App\DTO\Pessoas\PessoaEncontrada;
use App\Services\Bens\AeronavesLookup;
use App\Services\Vigilancia\BuscaPessoas;
use App\Support\Cpf;
use App\Support\NomeSocio;
use App\Support\Tentar;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * Consulta por CPF (Vigilo interno). Quem chama já passou pela permissão e
 * registrou a consulta (AuditoriaSensivel::liberar) — este serviço só lê.
 *
 * Com o CPF completo: sanções da CGU e ações/participações da CVM (vínculo
 * certo) e os nomes que as acompanham. Com os 6 dígitos do meio: os sócios da
 * Receita com o mesmo CPF mascarado (candidatos de nome). Escolhido o nome
 * ({@see nomeEscolhido()}), as fontes mascaradas: dívida ativa (PGFN), direitos
 * minerários (ANM), usinas (ANEEL) e, só pelo nome, aeronaves (ANAC).
 *
 * Cada fonte degrada sozinha, por {@see Tentar::semVazar()}: o erro vai para o
 * log SEM o SQL (que traria o CPF ou o nome consultado).
 */
final class ConsultaCpf
{
    /** Dívidas listadas (o resumo conta todas). */
    public const DIVIDAS_LISTADAS = 50;

    /** Processos minerários e usinas listados (o total vem junto, para o "mostrando N de M"). */
    public const LISTADOS_POR_FONTE = 200;

    public function __construct(
        private readonly string $connection,
        private readonly BuscaPessoas $busca,
        private readonly AeronavesLookup $aeronaves,
    ) {}

    public function para(string $cpf, ?string $nome = null): ConsultaCpfReport
    {
        $cpf = Cpf::completo($cpf) ?? throw new InvalidArgumentException('CPF inválido');
        $meio = (string) Cpf::meio($cpf);

        /** @var list<stdClass>|null $sancoes */
        $sancoes = Tentar::semVazar('Consulta por CPF: sanções da CGU', fn (): array => array_values(
            DB::table('pf_sancoes_cgu')->where('cpf', $cpf)->orderByDesc('data_inicio')->get()->all(),
        ));
        /** @var list<stdClass>|null $acoes */
        $acoes = Tentar::semVazar('Consulta por CPF: ações da CVM', fn (): array => array_values(
            DB::table('pf_acoes_cvm')->where('cpf', $cpf)->orderByDesc('direta')->orderByDesc('percentual')->get()->all(),
        ));

        $confirmados = [];
        foreach ([...($sancoes ?? []), ...($acoes ?? [])] as $linha) {
            if (is_string($linha->nome) && trim($linha->nome) !== '') {
                $confirmados[NomeSocio::norm($linha->nome)] ??= trim($linha->nome);
            }
        }

        $receita = Tentar::semVazar('Consulta por CPF: sócios da Receita', fn (): array => $this->busca->porDocumentoMascarado('***'.$meio.'**'));
        $pessoasReceita = $receita['lista'] ?? null;
        $escolhido = $this->nomeEscolhido($nome, $confirmados, $pessoasReceita);

        if ($escolhido === null) {
            return new ConsultaCpfReport($cpf, $meio, null, null, $confirmados, $pessoasReceita, $sancoes, $acoes, $receita['total'] ?? 0);
        }

        [$nomeNorm, $nomeExibido] = $escolhido;
        $dividas = Tentar::semVazar('Consulta por CPF: dívida ativa (PGFN)', fn (): array => $this->dividas($meio, $nomeNorm));
        $minerarios = Tentar::semVazar('Consulta por CPF: direitos minerários (ANM)', fn (): array => $this->porPessoa('pf_minerarios', $meio, $nomeNorm, 'processo'));
        $usinas = Tentar::semVazar('Consulta por CPF: usinas (ANEEL)', fn (): array => $this->porPessoa('pf_usinas', $meio, $nomeNorm, 'ceg'));

        return new ConsultaCpfReport(
            cpf: $cpf,
            meio: $meio,
            nome: $nomeExibido,
            nomeNorm: $nomeNorm,
            nomesConfirmados: $confirmados,
            pessoasReceita: $pessoasReceita,
            sancoes: $sancoes,
            acoes: $acoes,
            pessoasReceitaTotal: $receita['total'] ?? 0,
            dividas: $dividas['lista'] ?? null,
            resumoDividas: $dividas['resumo'] ?? null,
            minerarios: $minerarios['lista'] ?? null,
            minerariosTotal: $minerarios['total'] ?? 0,
            usinas: $usinas['lista'] ?? null,
            usinasTotal: $usinas['total'] ?? 0,
            aeronaves: Tentar::semVazar('Consulta por CPF: aeronaves (ANAC)', fn (): ?array => $this->aeronaves->disponivel() ? $this->aeronaves->daPessoa($nomeExibido) : null),
            socioReceita: $this->socio($pessoasReceita, $nomeNorm),
        );
    }

    /**
     * O nome para as fontes mascaradas, nesta ordem:
     *
     * 1. o informado pelo usuário;
     * 2. o único nome confirmado pelo CPF completo (CGU/CVM);
     * 3. o único sócio da Receita (por nome normalizado) com o mesmo CPF mascarado — e, havendo nomes
     *    confirmados (2 ou mais grafias), só se o nome dele for um deles: um
     *    sócio de outro nome com os mesmos 6 dígitos é outra pessoa provável, e
     *    usá-lo poria a dívida/os bens dela na consulta;
     * 4. senão, null: o usuário escolhe entre os confirmados e os candidatos.
     *
     * @param  array<string, string>  $confirmados  por nome normalizado
     * @param  list<PessoaEncontrada>|null  $receita
     * @return array{string, string}|null [normalizado, para exibir]
     */
    private function nomeEscolhido(?string $nome, array $confirmados, ?array $receita): ?array
    {
        $nome = $nome !== null ? trim($nome) : '';

        if ($nome !== '') {
            return [NomeSocio::norm($nome), $nome];
        }

        if (count($confirmados) === 1) {
            return [(string) array_key_first($confirmados), (string) reset($confirmados)];
        }

        $candidatos = $receita ?? [];

        // Por nome NORMALIZADO: grafias que normalizam igual ("MARIA  SOUZA" e
        // "MARIA SOUZA") são o mesmo candidato — as fontes mascaradas casam por ele.
        $porNome = [];
        foreach ($candidatos as $p) {
            $norm = NomeSocio::norm($p->nome);

            if ($confirmados === [] || isset($confirmados[$norm])) {
                $porNome[$norm] ??= $p->nome;
            }
        }

        return count($porNome) === 1 ? [(string) array_key_first($porNome), (string) reset($porNome)] : null;
    }

    /**
     * @return array{lista: list<stdClass>, resumo: array{total: float, inscricoes: int, ajuizadas: int, corresponsavel: int}}
     */
    private function dividas(string $meio, string $nomeNorm): array
    {
        $base = fn () => DB::connection($this->connection)->table('pgfn_dividas_pf')
            ->where('cpf_meio', $meio)
            ->where('nome_norm', $nomeNorm);

        /** @var list<stdClass> $lista */
        $lista = array_values($base()->orderByDesc('valor')->limit(self::DIVIDAS_LISTADAS)->get()->all());

        $r = $base()->selectRaw("count(*) as inscricoes, coalesce(sum(valor), 0) as total,
            sum(case when ajuizado then 1 else 0 end) as ajuizadas,
            sum(case when tipo_devedor like 'CORRESP%' then 1 else 0 end) as corresponsavel")->first();

        return ['lista' => $lista, 'resumo' => [
            'total' => (float) ($r->total ?? 0),
            'inscricoes' => (int) ($r->inscricoes ?? 0),
            'ajuizadas' => (int) ($r->ajuizadas ?? 0),
            'corresponsavel' => (int) ($r->corresponsavel ?? 0),
        ]];
    }

    /**
     * As primeiras LISTADOS_POR_FONTE linhas e o total (contado só quando a lista enche).
     *
     * @return array{lista: list<stdClass>, total: int}
     */
    private function porPessoa(string $tabela, string $meio, string $nomeNorm, string $ordem): array
    {
        $base = fn () => DB::table($tabela)->where('cpf_meio', $meio)->where('nome_norm', $nomeNorm);

        /** @var list<stdClass> $linhas */
        $linhas = array_values($base()->orderBy($ordem)->limit(self::LISTADOS_POR_FONTE + 1)->get()->all());

        if (count($linhas) <= self::LISTADOS_POR_FONTE) {
            return ['lista' => $linhas, 'total' => count($linhas)];
        }

        return ['lista' => array_slice($linhas, 0, self::LISTADOS_POR_FONTE), 'total' => $base()->count()];
    }

    /** @param  list<PessoaEncontrada>|null  $receita */
    private function socio(?array $receita, string $nomeNorm): ?PessoaEncontrada
    {
        foreach ($receita ?? [] as $p) {
            if (NomeSocio::norm($p->nome) === $nomeNorm) {
                return $p;
            }
        }

        return null;
    }
}
