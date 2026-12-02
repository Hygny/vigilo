<?php

declare(strict_types=1);

namespace App\Services\Fontes;

use App\Support\Cpf;
use App\Support\NomeSocio;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use ZipArchive;

/**
 * Formulário de Referência das companhias abertas (CVM, dados abertos; um zip
 * por ano, atualizado toda semana):
 *
 * - posição acionária: quem tem quantas ações de cada companhia → as AÇÕES que
 *   uma empresa tem em companhias abertas (penhoráveis e líquidas);
 * - participações em sociedades: as investidas que a companhia aberta declara, com %.
 *
 * Só a versão MAIS RECENTE do formulário de cada companhia (o zip traz todas as
 * reapresentações), olhando o ano corrente e o anterior. Só acionista direto
 * (a composição dos acionistas PJ fica fora). Acionista PESSOA FÍSICA com CPF
 * completo vai para `pf_acoes_cvm` (Vigilo interno, só para quem pode ver
 * dado sensível); o piso da carga conta só as linhas de empresas.
 */
final class ImportadorCvm extends ImportadorFonte
{
    public function nome(): string
    {
        return 'cvm';
    }

    public function rotulo(): string
    {
        return 'Ações e participações (CVM)';
    }

    protected function arquivos(): array
    {
        $base = rtrim((string) config('bens.fontes.cvm.base'), '/').'/';
        $ano = (int) now()->format('Y');

        // O do ano corrente pode ainda não existir em janeiro.
        return [
            $base.'fre_cia_aberta_'.($ano - 1).'.zip' => true,
            $base.'fre_cia_aberta_'.$ano.'.zip' => false,
        ];
    }

    protected function tabelas(): array
    {
        return ['bens_acoes_cvm', 'bens_participacoes_cvm', 'pf_acoes_cvm'];
    }

    protected function minimo(): int
    {
        return (int) config('bens.fontes.cvm.minimo', 500);
    }

    protected function gravar(array $baixados): int
    {
        $zips = [];

        foreach ($baixados as $url => $caminho) {
            if (preg_match('/fre_cia_aberta_(\d{4})\.zip$/', $url, $m) !== 1) {
                continue;
            }

            $zip = new ZipArchive;

            if ($zip->open($caminho) !== true) {
                throw new RuntimeException("zip do FRE {$m[1]} ilegível");
            }

            $zip->close();
            $zips[(int) $m[1]] = $caminho;
        }

        $documentos = $this->documentosMaisRecentes($zips);

        $acoes = [];
        $participacoes = [];
        $pessoas = [];

        foreach ($zips as $ano => $caminho) {
            $this->acoes($this->entrada($caminho, "fre_cia_aberta_posicao_acionaria_{$ano}.csv"), $documentos, $acoes, $pessoas);
            $this->participacoes($this->entrada($caminho, "fre_cia_aberta_participacao_sociedade_{$ano}.csv"), $documentos, $participacoes);
        }

        foreach ([['bens_acoes_cvm', $acoes], ['bens_participacoes_cvm', $participacoes], ['pf_acoes_cvm', $pessoas]] as [$tabela, $linhas]) {
            foreach (array_chunk(array_values($linhas), self::LOTE) as $lote) {
                DB::table($tabela)->insert($lote);
            }
        }

        return count($acoes) + count($participacoes); // o piso conta só as linhas de empresas
    }

    /**
     * O formulário mais recente de cada companhia (data de referência, depois versão).
     *
     * @param  array<int, string>  $zips  ano => caminho
     * @return array<string, string> CNPJ da companhia => ID_DOC
     */
    private function documentosMaisRecentes(array $zips): array
    {
        $melhor = [];

        foreach ($zips as $ano => $caminho) {
            foreach ($this->csv($this->entrada($caminho, "fre_cia_aberta_{$ano}.csv"), ';', ['CNPJ_CIA', 'DT_REFER', 'VERSAO', 'ID_DOC']) as $r) {
                $cnpj = $this->cnpj((string) $r['CNPJ_CIA']);

                if ($cnpj === null) {
                    continue;
                }

                $ordem = sprintf('%s|%06d', (string) $r['DT_REFER'], (int) $r['VERSAO']);

                if (! isset($melhor[$cnpj]) || strcmp($ordem, $melhor[$cnpj][0]) > 0) {
                    $melhor[$cnpj] = [$ordem, (string) $r['ID_DOC']];
                }
            }
        }

        return array_map(fn (array $m): string => $m[1], $melhor);
    }

    /**
     * @param  array<string, string>  $documentos
     * @param  array<string, array<string, mixed>>  $acoes
     * @param  array<string, array<string, mixed>>  $pessoas  acionistas PF com CPF completo
     */
    private function acoes(string $arquivo, array $documentos, array &$acoes, array &$pessoas): void
    {
        $colunas = ['CNPJ_Companhia', 'ID_Documento', 'Nome_Companhia', 'Tipo_Pessoa_Acionista', 'CPF_CNPJ_Acionista', 'ID_Acionista_Relacionado', 'Quantidade_Total_Acoes_Circulacao', 'Percentual_Total_Acoes_Circulacao'];

        foreach ($this->csv($arquivo, ';', $colunas) as $r) {
            $companhia = $this->cnpj((string) $r['CNPJ_Companhia']);
            $acionista = $this->cnpj((string) $r['CPF_CNPJ_Acionista']);

            if (strtoupper(trim((string) $r['Tipo_Pessoa_Acionista'])) === 'PF') {
                $this->acionistaPessoaFisica($r, $companhia, $documentos, $pessoas);

                continue;
            }

            // Só o formulário mais recente; só acionista DIRETO (a linha com
            // "relacionado" descreve quem está por trás de um acionista PJ) e PJ.
            if ($companhia === null || $acionista === null || $acionista === $companhia
                || ($documentos[$companhia] ?? null) !== (string) $r['ID_Documento']
                || trim((string) $r['ID_Acionista_Relacionado']) !== ''
                || strtoupper(trim((string) $r['Tipo_Pessoa_Acionista'])) !== 'PJ') {
                continue;
            }

            $percentual = $this->decimal((string) $r['Percentual_Total_Acoes_Circulacao']);
            $chave = $acionista.$companhia;

            // Mesmo acionista listado duas vezes: fica a maior posição.
            if (isset($acoes[$chave]) && ($acoes[$chave]['percentual'] ?? 0) >= ($percentual ?? 0)) {
                continue;
            }

            $acoes[$chave] = [
                ...$this->posicao($r),
                'cnpj' => $acionista,
                'cnpj_basico' => substr($acionista, 0, 8),
                'cnpj_companhia' => $companhia,
                'companhia' => $this->texto((string) $r['Nome_Companhia'], 200) ?? 'Companhia aberta',
            ];
        }
    }

    /**
     * Acionista pessoa física com CPF completo e válido, do formulário mais recente:
     * DIRETO (ações da companhia aberta) ou por trás de um acionista PJ (a linha
     * com "relacionado" diz quanto a pessoa tem da HOLDING relacionada).
     *
     * @param  array<string, mixed>  $r
     * @param  array<string, string>  $documentos
     * @param  array<string, array<string, mixed>>  $pessoas
     */
    private function acionistaPessoaFisica(array $r, ?string $companhia, array $documentos, array &$pessoas): void
    {
        $cpf = Cpf::completo((string) $r['CPF_CNPJ_Acionista']);

        if ($companhia === null || $cpf === null || ($documentos[$companhia] ?? null) !== (string) $r['ID_Documento']) {
            return;
        }

        $direta = trim((string) $r['ID_Acionista_Relacionado']) === '';
        $holding = $direta ? null : $this->cnpj((string) ($r['CPF_CNPJ_Acionista_Relacionado'] ?? ''));

        if (! $direta && $holding === null) {
            return; // relacionado sem CNPJ (PF/estrangeiro): não há sociedade a apontar
        }

        $alvo = $direta ? $companhia : (string) $holding;
        $percentual = $this->decimal((string) $r['Percentual_Total_Acoes_Circulacao']);
        $chave = $cpf.$alvo;

        if (isset($pessoas[$chave]) && ($pessoas[$chave]['percentual'] ?? 0) >= ($percentual ?? 0)) {
            return;
        }

        $nome = $this->texto((string) ($r['Acionista'] ?? ''), 200);

        $pessoas[$chave] = [
            ...$this->posicao($r),
            'cpf' => $cpf,
            'cpf_meio' => (string) Cpf::meio($cpf),
            'nome' => $nome,
            'nome_norm' => NomeSocio::paraColuna($nome),
            'cnpj_companhia' => $alvo,
            'companhia' => $direta
                ? ($this->texto((string) $r['Nome_Companhia'], 200) ?? 'Companhia aberta')
                : ($this->texto((string) ($r['Acionista_Relacionado'] ?? ''), 200) ?? 'Sociedade acionista'),
            'direta' => $direta,
            'via_companhia' => $direta ? null : $this->texto((string) $r['Nome_Companhia'], 200),
        ];
    }

    /**
     * A posição do acionista (%, quantidade, controle, data) — igual para
     * acionista PJ (`bens_acoes_cvm`) e PF (`pf_acoes_cvm`).
     *
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private function posicao(array $r): array
    {
        $percentual = $this->decimal((string) $r['Percentual_Total_Acoes_Circulacao']);
        $quantidade = preg_replace('/\D/', '', (string) $r['Quantidade_Total_Acoes_Circulacao']) ?? '';

        return [
            'percentual' => $percentual !== null && $percentual >= 0 && $percentual <= 100 ? $percentual : null,
            'quantidade' => $quantidade !== '' && strlen($quantidade) <= 18 ? (int) $quantidade : null,
            'controlador' => strtoupper(trim((string) ($r['Acionista_Controlador'] ?? ''))) === 'S',
            'data_referencia' => $this->data((string) ($r['Data_Referencia'] ?? '')),
        ];
    }

    /**
     * @param  array<string, string>  $documentos
     * @param  array<string, array<string, mixed>>  $participacoes
     */
    private function participacoes(string $arquivo, array $documentos, array &$participacoes): void
    {
        foreach ($this->csv($arquivo, ';', ['CNPJ_Companhia', 'ID_Documento', 'Razao_Social', 'CNPJ', 'Participacao_Emissor']) as $r) {
            $companhia = $this->cnpj((string) $r['CNPJ_Companhia']);
            $investida = $this->cnpj((string) $r['CNPJ']);

            if ($companhia === null || $investida === null || $investida === $companhia
                || ($documentos[$companhia] ?? null) !== (string) $r['ID_Documento']) {
                continue;
            }

            $percentual = $this->decimal((string) $r['Participacao_Emissor']);

            $participacoes[$companhia.$investida] = [
                'cnpj_companhia' => $companhia,
                'cnpj_basico' => substr($companhia, 0, 8),
                'cnpj_investida' => $investida,
                'investida' => $this->texto((string) $r['Razao_Social'], 200) ?? 'Sociedade investida',
                'participacao' => $percentual !== null && $percentual >= 0 && $percentual <= 100 ? $percentual : null,
                'data_referencia' => $this->data((string) ($r['Data_Referencia'] ?? '')),
            ];
        }
    }

    /** Caminho de leitura de um CSV de dentro do zip (stream zip://, sem extrair). */
    private function entrada(string $zip, string $nome): string
    {
        $arquivo = new ZipArchive;

        if ($arquivo->open($zip) !== true || $arquivo->locateName($nome) === false) {
            throw new RuntimeException("{$nome} ausente no zip do FRE (formato mudou?)");
        }

        $arquivo->close();

        return 'zip://'.$zip.'#'.$nome;
    }
}
