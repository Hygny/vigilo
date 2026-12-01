<?php

declare(strict_types=1);

namespace App\Services\Fontes;

/**
 * ANEEL (dados abertos, atualizado todo dia): agentes de geração — quem tem
 * qual % de cada usina (pelo CEG) — enriquecidos com o SIGA (UF, municípios,
 * potência e fim da outorga). Participação em usina é ativo de valor (receita
 * de energia, penhorável). Só agente PJ.
 */
final class ImportadorAneel extends ImportadorFonte
{
    public function nome(): string
    {
        return 'aneel';
    }

    public function rotulo(): string
    {
        return 'Usinas de energia (ANEEL)';
    }

    protected function arquivos(): array
    {
        return [
            (string) config('bens.fontes.aneel.usinas') => false, // SIGA fora do ar (404): carrega sem os dados da usina
            (string) config('bens.fontes.aneel.agentes') => true,
        ];
    }

    protected function tabelas(): array
    {
        return ['bens_usinas'];
    }

    protected function minimo(): int
    {
        return (int) config('bens.fontes.aneel.minimo', 10000);
    }

    protected function gravar(array $baixados): int
    {
        $usinas = $this->usinas($baixados[(string) config('bens.fontes.aneel.usinas')] ?? null);
        $agentes = $baixados[(string) config('bens.fontes.aneel.agentes')] ?? null;

        if ($agentes === null) {
            return 0;
        }

        $vistos = [];
        $lote = [];
        $total = 0;

        foreach ($this->csv($agentes, ';', ['NumCPFCNPJ', 'CodCEG', 'NomEmpreendimento', 'PctParticipacao']) as $r) {
            $cnpj = $this->cnpj((string) $r['NumCPFCNPJ']);
            $ceg = $this->texto((string) $r['CodCEG'], 40);

            if ($cnpj === null || $ceg === null || isset($vistos[$cnpj.$ceg])) {
                continue;
            }

            $vistos[$cnpj.$ceg] = true;
            $usina = $usinas[$ceg] ?? [];
            $participacao = $this->decimal((string) $r['PctParticipacao']);

            $lote[] = [
                'cnpj' => $cnpj,
                'cnpj_basico' => substr($cnpj, 0, 8),
                'ceg' => $ceg,
                'nome' => $this->texto((string) $r['NomEmpreendimento'], 200),
                'participacao' => $participacao !== null && $participacao >= 0 && $participacao <= 100 ? $participacao : null,
                'regime' => $this->texto((string) ($r['DscRegimeExploracao'] ?? ''), 80),
                'tipo' => $this->texto((string) ($r['SigTipoGeracao'] ?? ''), 10),
                'fase' => $this->texto((string) ($r['DscFaseUsina'] ?? ''), 40),
                'uf' => $usina['uf'] ?? null,
                'municipios' => $usina['municipios'] ?? null,
                'potencia_kw' => $usina['potencia_kw'] ?? null,
                'fim_vigencia' => $usina['fim_vigencia'] ?? null,
            ];
            $total++;
            $this->inserir('bens_usinas', $lote);
        }

        $this->inserir('bens_usinas', $lote, fim: true);

        return $total;
    }

    /**
     * Dados da usina por CEG (SIGA). SIGA ausente (404) não derruba a carga: os
     * campos da usina ficam vazios. Coluna obrigatória só o que casa (CEG) e a UF.
     *
     * @return array<string, array{uf: ?string, municipios: ?string, potencia_kw: ?float, fim_vigencia: ?string}>
     */
    private function usinas(?string $caminho): array
    {
        if ($caminho === null) {
            return [];
        }

        $out = [];

        foreach ($this->csv($caminho, ';', ['CodCEG', 'SigUFPrincipal']) as $r) {
            $ceg = $this->texto((string) $r['CodCEG'], 40);

            if ($ceg === null) {
                continue;
            }

            $uf = strtoupper(trim((string) $r['SigUFPrincipal']));
            $potencia = $this->decimal((string) ($r['MdaPotenciaFiscalizadaKw'] ?? ''));

            $out[$ceg] = [
                'uf' => preg_match('/^[A-Z]{2}$/', $uf) === 1 ? $uf : null,
                'municipios' => $this->texto((string) ($r['DscMuninicpios'] ?? $r['DscMunicipios'] ?? ''), 300),
                'potencia_kw' => $potencia !== null && $potencia > 0 ? $potencia : $this->decimal((string) ($r['MdaPotenciaOutorgadaKw'] ?? '')),
                'fim_vigencia' => $this->data((string) ($r['DatFimVigencia'] ?? '')),
            ];
        }

        return $out;
    }
}
