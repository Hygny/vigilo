<?php

declare(strict_types=1);

namespace App\Services\Fontes;

use App\Support\Cpf;
use App\Support\NomeSocio;

/**
 * ANEEL (dados abertos, atualizado todo dia): agentes de geração — quem tem
 * qual % de cada usina (pelo CEG) — enriquecidos com o SIGA (UF, municípios,
 * potência e fim da outorga). Participação em usina é ativo de valor (receita
 * de energia, penhorável). Agente PJ em `bens_usinas`; agente PESSOA FÍSICA
 * (CPF mascarado, 6 dígitos do meio) em `pf_usinas` — Vigilo interno.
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
        return ['bens_usinas', 'pf_usinas'];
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
        $pessoas = [];
        $total = 0;

        foreach ($this->csv($agentes, ';', ['NumCPFCNPJ', 'CodCEG', 'NomEmpreendimento', 'PctParticipacao']) as $r) {
            $cnpj = $this->cnpj((string) $r['NumCPFCNPJ']);
            $ceg = $this->texto((string) $r['CodCEG'], 40);
            $meio = $cnpj === null ? Cpf::meio((string) $r['NumCPFCNPJ']) : null;
            $nomeAgente = $this->texto((string) ($r['NomAgente'] ?? ''), 200);

            if ($meio !== null && $ceg !== null && $nomeAgente !== null) {
                $pessoas[] = [
                    ...$this->participacao($r, $ceg, $usinas[$ceg] ?? []),
                    'cpf_meio' => $meio,
                    'nome' => $nomeAgente,
                    'nome_norm' => NomeSocio::paraColuna($nomeAgente),
                    'usina' => $this->texto((string) $r['NomEmpreendimento'], 200),
                ];
                $this->inserir('pf_usinas', $pessoas);

                continue;
            }

            if ($cnpj === null || $ceg === null || isset($vistos[$cnpj.$ceg])) {
                continue;
            }

            $vistos[$cnpj.$ceg] = true;
            $usina = $usinas[$ceg] ?? [];

            $lote[] = [
                ...$this->participacao($r, $ceg, $usina),
                'cnpj' => $cnpj,
                'cnpj_basico' => substr($cnpj, 0, 8),
                'nome' => $this->texto((string) $r['NomEmpreendimento'], 200),
                'regime' => $this->texto((string) ($r['DscRegimeExploracao'] ?? ''), 80),
                'municipios' => $usina['municipios'] ?? null,
                'fim_vigencia' => $usina['fim_vigencia'] ?? null,
            ];
            $total++;
            $this->inserir('bens_usinas', $lote);
        }

        $this->inserir('bens_usinas', $lote, fim: true);
        $this->inserir('pf_usinas', $pessoas, fim: true);

        return $total; // o piso conta só os agentes PJ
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

    /**
     * A participação do agente na usina — igual para agente PJ (`bens_usinas`)
     * e PF (`pf_usinas`).
     *
     * @param  array<string, mixed>  $r
     * @param  array<string, mixed>  $usina  dados do SIGA (UF, potência…)
     * @return array<string, mixed>
     */
    private function participacao(array $r, string $ceg, array $usina): array
    {
        $participacao = $this->decimal((string) $r['PctParticipacao']);

        return [
            'ceg' => $ceg,
            'participacao' => $participacao !== null && $participacao >= 0 && $participacao <= 100 ? $participacao : null,
            'tipo' => $this->texto((string) ($r['SigTipoGeracao'] ?? ''), 10),
            'fase' => $this->texto((string) ($r['DscFaseUsina'] ?? ''), 40),
            'uf' => $usina['uf'] ?? null,
            'potencia_kw' => $usina['potencia_kw'] ?? null,
        ];
    }
}
