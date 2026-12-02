<?php

declare(strict_types=1);

namespace App\Services\Fontes;

use App\Support\Cpf;
use App\Support\NomeSocio;
use Illuminate\Http\Client\PendingRequest;

/**
 * Cadastro Mineiro da ANM (dados abertos, atualizado todo dia): um CSV por
 * situação do processo (título de lavra, autorização de pesquisa,
 * requerimentos…), todos com o mesmo layout — Processo, Fase Atual, CPF/CNPJ do
 * titular, Titular, municípios, substâncias, usos. Direito minerário é bem
 * (penhorável e cessível com anuência da ANM). Titular PJ em `bens_minerarios`;
 * titular PESSOA FÍSICA (a ANM publica só os 6 dígitos do meio do CPF) em
 * `pf_minerarios`, com o nome — Vigilo interno, só para quem pode ver dado sensível.
 *
 * O mesmo processo aparece em mais de um arquivo (o de "relatório de pesquisa
 * aprovado" repete quem já virou lavra): uma linha por processo e titular.
 */
final class ImportadorAnm extends ImportadorFonte
{
    private const COLUNAS = ['Processo', 'Fase Atual', 'CPF/CNPJ do titular', 'Titular', 'Municipio(s)', 'Substância(s)', 'Tipo(s) de Uso'];

    public function nome(): string
    {
        return 'anm';
    }

    public function rotulo(): string
    {
        return 'Direitos minerários (ANM)';
    }

    protected function arquivos(): array
    {
        $base = rtrim((string) config('bens.fontes.anm.base'), '/').'/';
        $arquivos = [];

        foreach ((array) config('bens.fontes.anm.arquivos', []) as $nome) {
            $arquivos[$base.$nome.'.csv'] = true;
        }

        return $arquivos;
    }

    protected function tabelas(): array
    {
        return ['bens_minerarios', 'pf_minerarios'];
    }

    protected function minimo(): int
    {
        return (int) config('bens.fontes.anm.minimo', 50000);
    }

    protected function gravar(array $baixados): int
    {
        $vistos = [];
        $lote = [];
        $pessoas = [];
        $total = 0;

        foreach ($baixados as $caminho) {
            foreach ($this->csv($caminho, ',', self::COLUNAS) as $r) {
                $cnpj = $this->cnpj((string) $r['CPF/CNPJ do titular']);
                $processo = $this->texto((string) $r['Processo'], 20);
                $fase = $this->texto((string) $r['Fase Atual'], 60);

                if ($cnpj === null && $processo !== null && $fase !== null) {
                    $this->titularPessoaFisica($r, $processo, $fase, $vistos, $pessoas);

                    continue;
                }

                if ($cnpj === null || $processo === null || $fase === null || isset($vistos[$processo.$cnpj])) {
                    continue;
                }

                $vistos[$processo.$cnpj] = true;
                [$municipios, $substancias, $usos] = $this->locais($r);

                $lote[] = [
                    'cnpj' => $cnpj,
                    'cnpj_basico' => substr($cnpj, 0, 8),
                    'processo' => $processo,
                    'fase' => $fase,
                    'tipo_requerimento' => $this->texto((string) ($r['Tipo de requerimento'] ?? ''), 100),
                    'titular' => $this->texto((string) $r['Titular'], 200),
                    'municipios' => $municipios,
                    'substancias' => $substancias,
                    'usos' => $usos,
                ];
                $total++;
                $this->inserir('bens_minerarios', $lote);
            }
        }

        $this->inserir('bens_minerarios', $lote, fim: true);
        $this->inserir('pf_minerarios', $pessoas, fim: true);

        return $total; // o piso conta só os titulares PJ
    }

    /**
     * Titular PF: CPF mascarado (6 dígitos do meio) + nome; uma linha por processo e pessoa.
     *
     * @param  array<string, mixed>  $r
     * @param  array<string, bool>  $vistos
     * @param  list<array<string, mixed>>  $pessoas
     */
    private function titularPessoaFisica(array $r, string $processo, string $fase, array &$vistos, array &$pessoas): void
    {
        $meio = Cpf::meio((string) $r['CPF/CNPJ do titular']);
        $nome = $this->texto((string) $r['Titular'], 200);

        if ($meio === null || $nome === null) {
            return;
        }

        $nomeNorm = (string) NomeSocio::paraColuna($nome);

        if (isset($vistos[$processo.'|'.$meio.'|'.$nomeNorm])) {
            return;
        }

        $vistos[$processo.'|'.$meio.'|'.$nomeNorm] = true;
        [$municipios, $substancias, $usos] = $this->locais($r);

        $pessoas[] = [
            'cpf_meio' => $meio,
            'nome' => $nome,
            'nome_norm' => $nomeNorm,
            'processo' => $processo,
            'fase' => $fase,
            'substancias' => $substancias,
            'municipios' => $municipios,
            'usos' => $usos,
        ];
        $this->inserir('pf_minerarios', $pessoas);
    }

    /**
     * Municípios, substâncias e usos. O nome de município com aspas soltas
     * ("Área Operacional Lagoa Mirim" - RS) parte a linha em colunas a mais: as
     * três últimas são substâncias, usos e situação; o que sobra no meio é município.
     *
     * @param  array<string, mixed>  $r
     * @return array{?string, ?string, ?string}
     */
    private function locais(array $r): array
    {
        if (isset($r['_extra']) && is_array($r['_extra'])) {
            $c = array_values($r['_extra']);
            $n = count($c);

            return [
                $this->texto(str_replace('"', '', implode(', ', array_slice($c, 6, $n - 9))), 500),
                $this->texto((string) $c[$n - 3], 300),
                $this->texto((string) $c[$n - 2], 200),
            ];
        }

        return [
            $this->texto(str_replace('"', '', (string) $r['Municipio(s)']), 500),
            $this->texto((string) $r['Substância(s)'], 300),
            $this->texto((string) $r['Tipo(s) de Uso'], 200),
        ];
    }

    /** O servidor da ANM manda a cadeia TLS sem a intermediária: vai junto do bundle do sistema. */
    protected function http(): PendingRequest
    {
        $bundle = CadeiaTls::comIntermediaria((string) config('bens.fontes.anm.intermediaria'), 'anm');

        return $bundle !== null ? parent::http()->withOptions(['verify' => $bundle]) : parent::http();
    }
}
