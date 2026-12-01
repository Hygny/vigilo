<?php

declare(strict_types=1);

namespace App\Services\Fontes;

/**
 * BNDES (dados abertos, atualizado todo dia): operações diretas e indiretas
 * NÃO automáticas — cliente com CNPJ inteiro, projeto, valores contratado e
 * desembolsado, garantias e situação. Mostram o que a devedora financiou (bens
 * do projeto) e o que deu em garantia. As automáticas (FINAME etc.) vêm com o
 * CNPJ mascarado e não servem para casar. Uma linha por subcrédito.
 */
final class ImportadorBndes extends ImportadorFonte
{
    public function nome(): string
    {
        return 'bndes';
    }

    public function rotulo(): string
    {
        return 'Financiamentos do BNDES';
    }

    protected function arquivos(): array
    {
        return [(string) config('bens.fontes.bndes.url') => true];
    }

    protected function tabelas(): array
    {
        return ['bndes_financiamentos'];
    }

    protected function minimo(): int
    {
        return (int) config('bens.fontes.bndes.minimo', 10000);
    }

    protected function gravar(array $baixados): int
    {
        $lote = [];
        $total = 0;
        $colunas = ['cnpj', 'numero_do_contrato', 'data_da_contratacao', 'valor_contratado_reais', 'valor_desembolsado_reais', 'situacao_do_contrato'];

        foreach ($baixados as $caminho) {
            foreach ($this->csv($caminho, ';', $colunas) as $r) {
                $cnpj = $this->cnpj((string) $r['cnpj']);
                $contrato = $this->texto((string) $r['numero_do_contrato'], 30);

                if ($cnpj === null || $contrato === null) {
                    continue;
                }

                $uf = strtoupper(trim((string) ($r['uf'] ?? '')));

                $lote[] = [
                    'cnpj' => $cnpj,
                    'cnpj_basico' => substr($cnpj, 0, 8),
                    'contrato' => $contrato,
                    'data_contratacao' => $this->data((string) $r['data_da_contratacao']),
                    'valor_contratado' => $this->decimal((string) $r['valor_contratado_reais']),
                    'valor_desembolsado' => $this->decimal((string) $r['valor_desembolsado_reais']),
                    'produto' => $this->texto((string) ($r['produto'] ?? ''), 120),
                    'instrumento' => $this->texto((string) ($r['instrumento_financeiro'] ?? ''), 160),
                    'forma' => $this->texto((string) ($r['forma_de_apoio'] ?? ''), 20),
                    'agente' => $this->texto((string) ($r['instituicao_financeira_credenciada'] ?? ''), 160),
                    'garantia' => $this->texto((string) ($r['tipo_de_garantia'] ?? ''), 200),
                    'situacao' => $this->texto((string) $r['situacao_do_contrato'], 20),
                    'projeto' => $this->texto((string) ($r['descricao_do_projeto'] ?? ''), 300),
                    'uf' => preg_match('/^[A-Z]{2}$/', $uf) === 1 ? $uf : null,
                    'municipio' => $this->texto((string) ($r['municipio'] ?? ''), 120),
                ];
                $total++;
                $this->inserir('bndes_financiamentos', $lote);
            }
        }

        $this->inserir('bndes_financiamentos', $lote, fim: true);

        return $total;
    }
}
