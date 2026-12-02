<?php

declare(strict_types=1);

namespace App\Services\Fontes;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Base das cópias locais de fontes abertas de BENS (ANM, ANEEL, CVM, BNDES).
 *
 * - Versão = hash do Last-Modified/ETag dos arquivos: igual à carregada = no-op
 *   de alguns HEADs (`$forcar` recarrega).
 * - Download direto para o disco; leitura em streaming; INSERT em lotes.
 * - Troca total DENTRO de uma transação, com os pisos conferidos antes do
 *   commit (mínimo absoluto, queda em relação à carga anterior, linhas tortas):
 *   arquivo torto ou parcial nunca substitui a cópia boa.
 * - As tabelas de empresa guardam só pessoa JURÍDICA (CNPJ de 14 dígitos). A
 *   pessoa física (Vigilo interno, desde 2026-12-02) vai para as tabelas `pf_*`,
 *   exibidas só a quem pode ver dado sensível: CPF inteiro só onde a fonte o
 *   publica (CVM); nas mascaradas (ANM, ANEEL), os 6 dígitos do meio + o nome.
 */
abstract class ImportadorFonte
{
    /** Linhas por INSERT. */
    protected const LOTE = 500;

    /** Linhas lidas e tortas da rodada (para o teto de tortas). */
    protected int $lidas = 0;

    protected int $tortas = 0;

    /** Nome curto: chave em `fontes_bens_cargas` e kind "fonte_{nome}" da rotina. */
    abstract public function nome(): string;

    abstract public function rotulo(): string;

    /**
     * Arquivos a baixar (url => obrigatório?). Opcional que responde 404 fica fora.
     *
     * @return array<string, bool>
     */
    abstract protected function arquivos(): array;

    /** @return list<string> tabelas que a carga substitui */
    abstract protected function tabelas(): array;

    /** Piso absoluto de linhas gravadas. */
    abstract protected function minimo(): int;

    /**
     * Grava as linhas (tabelas já vazias, dentro da transação). Devolve o total gravado.
     *
     * @param  array<string, string>  $baixados  url => caminho local (só os que existiam)
     */
    abstract protected function gravar(array $baixados): int;

    public function kind(): string
    {
        return 'fonte_'.$this->nome();
    }

    /**
     * Carrega se a versão publicada mudou (ou `$forcar`). Devolve o resumo da rodada.
     */
    public function carregar(bool $forcar = false): string
    {
        $versao = $this->versao();
        $anterior = DB::table('fontes_bens_cargas')->where('fonte', $this->nome())->first(['versao', 'linhas']);

        if (! $forcar && $versao !== null && $anterior !== null && $anterior->versao === $versao) {
            return $this->rotulo().': versão já carregada ('.number_format((int) $anterior->linhas, 0, ',', '.').' registros)';
        }

        $baixados = [];

        try {
            foreach ($this->arquivos() as $url => $obrigatorio) {
                $caminho = $this->baixar($url, $obrigatorio);

                if ($caminho !== null) {
                    $baixados[$url] = $caminho;
                }
            }

            $this->lidas = 0;
            $this->tortas = 0;

            $linhas = DB::transaction(function () use ($baixados, $anterior, $versao): int {
                foreach ($this->tabelas() as $tabela) {
                    DB::table($tabela)->delete();
                }

                $linhas = $this->gravar($baixados);
                $this->conferirPisos($linhas, (int) ($anterior->linhas ?? 0));

                DB::table('fontes_bens_cargas')->updateOrInsert(
                    ['fonte' => $this->nome()],
                    ['versao' => $versao, 'linhas' => $linhas, 'carregado_em' => now()],
                );

                return $linhas;
            });
        } finally {
            foreach ($baixados as $caminho) {
                @unlink($caminho);
            }
        }

        return $this->rotulo().': '.number_format($linhas, 0, ',', '.').' registros de empresas';
    }

    /** Hash do Last-Modified/ETag de todos os arquivos; null = não deu para saber (carrega). */
    public function versao(): ?string
    {
        $partes = [];

        foreach ($this->arquivos() as $url => $obrigatorio) {
            try {
                $r = $this->http()->head($url);
            } catch (Throwable) {
                return null;
            }

            if (! $obrigatorio && $r->status() === 404) {
                $partes[] = $url.'=ausente';

                continue;
            }

            $marca = $r->successful() ? ($r->header('Last-Modified') ?: $r->header('ETag')) : '';

            if ($marca === '') {
                return null;
            }

            $partes[] = $url.'='.$marca;
        }

        return hash('sha256', implode("\n", $partes));
    }

    /** Arquivo torto, parcial ou de formato novo: exceção → rollback, cópia anterior mantida. */
    private function conferirPisos(int $linhas, int $anterior): void
    {
        $tetoTortas = (float) config('bens.fontes.tortas_max', 0.01);

        if ($this->lidas > 0 && $this->tortas > $this->lidas * $tetoTortas) {
            throw new RuntimeException("{$this->tortas} de {$this->lidas} linhas tortas (formato mudou?) — cópia anterior mantida");
        }

        if ($linhas < $this->minimo()) {
            throw new RuntimeException("só {$linhas} registros (mínimo {$this->minimo()}) — cópia anterior mantida");
        }

        $queda = min(1.0, max(0.0, (float) config('bens.fontes.queda_maxima', 0.2)));

        if ($anterior > 0 && $linhas < $anterior * (1 - $queda)) {
            throw new RuntimeException("só {$linhas} registros contra {$anterior} na carga anterior — cópia anterior mantida");
        }
    }

    /** Baixa para um temporário, direto no disco (quem chama apaga). Opcional ausente = null. */
    private function baixar(string $url, bool $obrigatorio): ?string
    {
        $caminho = tempnam(sys_get_temp_dir(), 'fonte-');

        if ($caminho === false) {
            throw new RuntimeException('não foi possível criar o arquivo temporário');
        }

        try {
            $resposta = $this->http()->sink($caminho)->get($url);
        } catch (Throwable $e) {
            @unlink($caminho);

            throw $e;
        }

        if (! $resposta->successful()) {
            @unlink($caminho);

            if (! $obrigatorio && $resposta->status() === 404) {
                return null;
            }

            throw new RuntimeException('download falhou (HTTP '.$resposta->status().'): '.$this->semConsulta($url));
        }

        return $caminho;
    }

    protected function http(): PendingRequest
    {
        return Http::timeout((int) config('bens.fontes.timeout', 300))
            ->withHeaders(['User-Agent' => 'Vigilo/1.0 (+dados abertos)']);
    }

    /**
     * Linhas de um CSV como cabeçalho => valor (UTF-8, aparadas). Linha com
     * colunas A MENOS = torta (conta para o teto e fica fora); com colunas A MAIS
     * vem com as células cruas em `_extra` (cada fonte decide). Confere as colunas
     * obrigatórias no cabeçalho.
     *
     * @param  list<string>  $obrigatorias
     * @return Generator<int, array<string, mixed>>
     */
    protected function csv(string $caminho, string $separador, array $obrigatorias): Generator
    {
        $fh = fopen($caminho, 'rb');

        if ($fh === false) {
            throw new RuntimeException('não foi possível abrir o arquivo baixado');
        }

        try {
            $cabecalho = fgetcsv($fh, 0, $separador, '"', '');

            if (! is_array($cabecalho)) {
                throw new RuntimeException('arquivo sem cabeçalho');
            }

            $cabecalho = array_map(fn (?string $h): string => trim($this->utf8((string) $h), "\u{FEFF} \""), $cabecalho);

            foreach ($obrigatorias as $coluna) {
                if (! in_array($coluna, $cabecalho, true)) {
                    throw new RuntimeException("coluna \"{$coluna}\" ausente no cabeçalho (formato mudou?)");
                }
            }

            $n = count($cabecalho);

            while (($r = fgetcsv($fh, 0, $separador, '"', '')) !== false) {
                if ($r === [null]) {
                    continue; // linha em branco
                }

                $this->lidas++;
                $celulas = array_map(fn (?string $v): string => trim($this->utf8((string) $v)), $r);

                if (count($celulas) < $n) {
                    $this->tortas++;

                    continue;
                }

                $linha = array_combine($cabecalho, array_slice($celulas, 0, $n));

                if (count($celulas) > $n) {
                    $linha['_extra'] = $celulas;
                }

                yield $linha;
            }
        } finally {
            fclose($fh);
        }
    }

    protected function utf8(string $v): string
    {
        return mb_check_encoding($v, 'UTF-8') ? $v : mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
    }

    /** CNPJ de 14 dígitos — ou null (CPF, estrangeiro, mascarado, vazio: fora das tabelas de empresa). */
    protected function cnpj(string $doc): ?string
    {
        $d = preg_replace('/\D/', '', $doc) ?? '';

        return strlen($d) === 14 && $d !== '00000000000000' ? $d : null;
    }

    /** "1.234,56", "1234,5", ",01" ou "1234.56" → float; vazio/inválido → null. */
    protected function decimal(string $v): ?float
    {
        $v = trim($v);

        if ($v === '' || $v === '-') {
            return null;
        }

        if (str_contains($v, ',')) {
            $v = str_replace(['.', ','], ['', '.'], $v);
        }

        if (str_starts_with($v, '.')) {
            $v = '0'.$v;
        }

        return is_numeric($v) ? (float) $v : null;
    }

    /** AAAA-MM-DD, DD-MM-AAAA ou DD/MM/AAAA → AAAA-MM-DD (ou null). */
    protected function data(string $v): ?string
    {
        $v = trim($v);

        if (preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $v, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return "{$m[1]}-{$m[2]}-{$m[3]}";
        }

        if (preg_match('#^(\d{2})[/-](\d{2})[/-](\d{4})#', $v, $m) === 1 && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return "{$m[3]}-{$m[2]}-{$m[1]}";
        }

        return null;
    }

    /** Texto aparado e cortado; vazio ou marcador de vazio ("-", "----------") → null. */
    protected function texto(?string $v, int $max): ?string
    {
        $v = trim((string) $v, " \t\"");

        if ($v === '' || preg_match('/^-+$/', $v) === 1) {
            return null;
        }

        return mb_substr(preg_replace('/\s+/', ' ', $v) ?? $v, 0, $max);
    }

    /**
     * Acumula a linha e grava o lote quando enche (ou no fim, com `$fim`).
     *
     * @param  list<array<string, mixed>>  $lote
     */
    protected function inserir(string $tabela, array &$lote, bool $fim = false): void
    {
        if ($lote !== [] && ($fim || count($lote) >= self::LOTE)) {
            DB::table($tabela)->insert($lote);
            $lote = [];
        }
    }

    /** URL sem a query (nunca vai para o log com parâmetros). */
    private function semConsulta(string $url): string
    {
        return strtok($url, '?') ?: $url;
    }
}
