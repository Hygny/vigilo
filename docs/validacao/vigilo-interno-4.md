# Validação — Vigilo interno · Fatia 4: bens dos sócios PF da devedora

- **Data:** 2026-12-02
- **Objetivo:** card "Bens dos sócios (pessoa física)" na aba Recuperação, no perfil público e na carteira.
  - Para cada sócio PF do quadro atual da Receita, mostra o que as fontes abertas trazem pelos 6 dígitos do meio + o nome, sempre juntos.
  - Só aparece para quem pode ver dado sensível, e cada carga fica registrada em `consultas_sensiveis` (`bens_socios_pf`, alvo `cnpj:…`).
- **Ciclo 1:** APROVADO_COM_RESSALVAS, **76/100** (`seguir`), sem blockers.
  - As 6 ressalvas foram corrigidas antes do commit e do deploy, sem 2º ciclo.
  - Portões depois delas: Pint ok · PHPStan nível 8 ok · Pest 919/919 (11 testes no `BensSociosPfTest`).
- **Notas:**

  | Dimensão | Nota |
  |---|---|
  | Aceite | 3 |
  | Corretude | 4 |
  | Segurança | 5 |
  | Arquitetura | 4 |
  | Banco | 3 |
  | Testes | 4 |
  | Legibilidade | 4 |

- **Medido na VM:**
  - sócios PF por `cnpj_basico`: 1,9 ms (`idx_socios_cnpj_basico`);
  - resumo da PGFN por pares: 0,07 ms (Index Only Scan em `idx_pgfn_dividas_pf_pessoa`).
- **Medido no MySQL 8.4:** o teto por sócio com `row_number()` funciona. O maior titular da ANM tem 700 processos e o card lê só os 10 primeiros, com o total.

## Escopo
- **Livewire `Empresas\BensSociosPf`:**
  - carrega em modo lazy, e o registro acontece na carga real, não no placeholder;
  - confere a permissão no `mount` (403) e no `hydrate`;
  - entra no partial `recuperacao/conteudo` só para quem pode.
- **`Services\Pessoas\BensSociosPf`:**
  - lê só os sócios PF com a máscara da Receita, um por (6 dígitos + nome normalizado), até 30;
  - uma consulta por fonte para todos os sócios: PGFN (resumo), CGU, CVM, ANM, ANEEL (até 10 por sócio, com o total) e ANAC só pelo nome (`AeronavesLookup::daPessoas`, em lote);
  - cada fonte degrada sozinha por `Tentar::semVazar`, sem CPF nem nome no log.

## Ressalvas e resolução
| ID | Severidade | Achado | Resolução |
|---|---|---|---|
| A1 | média | ANAC indisponível sumia sem aviso | ✅ O serviço devolve `indisponiveis`; o card avisa "Não consultado agora (cópia indisponível): … aeronaves (ANAC)" |
| A2 | média | ANAC consultada por sócio (N+1) | ✅ `AeronavesLookup::daPessoas()`: uma consulta para todos, por `nome_norm`. A montagem do DTO foi extraída para `montar()`, compartilhado com o `buscar()`. O teste conta 1 consulta |
| A3 | baixa | Cópias locais com `select *` (inclusive CPF completo) e sem teto | ✅ Só as colunas exibidas, contagem agregada por par e as 10 primeiras de cada sócio por `row_number() over (partition by cpf_meio, nome_norm)` |
| A4 | baixa | Aviso de cópia fora repetido por sócio | ✅ Um aviso só por card; o teste confere que aparece uma vez |
| A5 | baixa | Sanções sem "+N" e aeronaves sem teto | ✅ "+N não listado(s)" nas sanções e nas aeronaves, que são cortadas em 10 com o total |
| A6 | média | Faltavam testes de ANAC, tetos, deduplicação e carteira | ✅ Testes novos: aeronaves com o rótulo "possível" e uma só consulta, ANAC não consultada, 30 sócios e 10 itens com os totais, deduplicação e o card na página da carteira |
