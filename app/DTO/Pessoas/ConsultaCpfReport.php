<?php

declare(strict_types=1);

namespace App\DTO\Pessoas;

use App\DTO\Bens\Aeronave;
use stdClass;

/**
 * O que as fontes abertas mostram sobre um CPF (Vigilo interno — só para quem
 * pode ver dado sensível, com auditoria). Três graus de certeza:
 *
 * - CONFIRMADO pelo CPF completo: sanções da CGU e ações/participações da CVM;
 * - PROVÁVEL pelos 6 dígitos do meio + nome: sócio na Receita, dívida ativa da
 *   PGFN, direitos minerários (ANM) e usinas (ANEEL);
 * - POSSÍVEL só pelo nome: aeronaves (a ANAC mascara outros dígitos).
 *
 * Os blocos prováveis/possíveis só existem com um nome escolhido (`nome`);
 * `null` num bloco = não consultado (fonte fora ou sem nome) — nunca "nenhum".
 */
final readonly class ConsultaCpfReport
{
    /**
     * @param  array<string, string>  $nomesConfirmados  nomes que acompanham o CPF completo (CGU/CVM), por nome normalizado
     * @param  list<PessoaEncontrada>|null  $pessoasReceita  sócios da Receita com o mesmo CPF mascarado (null = base fora); os primeiros, total em $pessoasReceitaTotal
     * @param  list<stdClass>|null  $sancoes
     * @param  list<stdClass>|null  $acoes
     * @param  list<stdClass>|null  $dividas
     * @param  array{total: float, inscricoes: int, ajuizadas: int, corresponsavel: int}|null  $resumoDividas
     * @param  list<stdClass>|null  $minerarios  os primeiros LISTADOS_POR_FONTE; o total em $minerariosTotal
     * @param  list<stdClass>|null  $usinas  idem, total em $usinasTotal
     * @param  list<Aeronave>|null  $aeronaves
     */
    public function __construct(
        public string $cpf,
        public string $meio,
        public ?string $nome,
        public ?string $nomeNorm,
        public array $nomesConfirmados,
        public ?array $pessoasReceita,
        public ?array $sancoes,
        public ?array $acoes,
        public int $pessoasReceitaTotal = 0,
        public ?array $dividas = null,
        public ?array $resumoDividas = null,
        public ?array $minerarios = null,
        public int $minerariosTotal = 0,
        public ?array $usinas = null,
        public int $usinasTotal = 0,
        public ?array $aeronaves = null,
        public ?PessoaEncontrada $socioReceita = null,
    ) {}

    /** Ainda falta escolher o nome para as fontes mascaradas. */
    public function precisaEscolherNome(): bool
    {
        return $this->nome === null;
    }

    /** Este nome (normalizado) é o usado nas fontes mascaradas? */
    public function emUso(string $nomeNorm): bool
    {
        return $this->nomeNorm !== null && $nomeNorm === $this->nomeNorm;
    }
}
