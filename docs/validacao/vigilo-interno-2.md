# Validação — Vigilo interno · Fatia 2: dados de pessoa física das fontes abertas

- **Data:** 2026-12-02
- **Objetivo:** gravar a pessoa física que as fontes abertas publicam, para a consulta por CPF, os bens dos sócios PF e o monitoramento de PF devedora (fatias 3 a 5).
  - CPF completo só onde a fonte o publica (CGU, CVM).
  - Nas fontes mascaradas (PGFN, ANM, ANEEL), ficam os 6 dígitos do meio + o nome normalizado.
  - Nunca se reconstrói um CPF cruzando máscaras.
- **Ciclo 1:** APROVADO_COM_RESSALVAS, **83/100** (`seguir`), sem blockers.
- **Dimensões:**

  | Dimensão | Nota |
  |---|---|
  | Aceite | 4 |
  | Corretude | 4 |
  | Segurança | 5 |
  | Arquitetura | 5 |
  | Banco | 4 |
  | Testes | 3 |
  | Legibilidade | 4 |

- **Portões:**
  - No ciclo 1: Pint ok · PHPStan nível 8 ok · Pest 891/891 · migrations reversíveis.
  - Depois das ressalvas: Pest 893/893 · `tests/deploy/pgfn.test.sh` 41/41 na VM.

## Escopo
- **`App\Support\Cpf`:**
  - `completo()` aceita 11 dígitos com dígitos verificadores válidos;
  - `meio()` extrai os 6 dígitos do meio do CPF completo e das máscaras da Receita, PGFN, ANM e ANEEL.
- **Tabelas novas.** Todas têm índice em (`cpf_meio`, `nome_norm`) e são exibidas só a quem pode ver dado sensível:
  - `pf_sancoes_cgu` (CEIS/CNEP, CPF completo);
  - `pf_acoes_cvm` (acionista PF direto ou por trás de uma holding, CPF completo);
  - `pf_minerarios` (ANM, mascarado);
  - `pf_usinas` (ANEEL, mascarado).
- **Importadores CGU, CVM, ANM e ANEEL:** gravam a PF na mesma troca atômica da PJ. Os pisos continuam contando só a PJ.
- **PGFN:**
  - `pgfn_carga.py --pf` grava o CSV de PF e o `pgfn.sh` carrega `pgfn_dividas_pf` na mesma troca da `pgfn_dividas`;
  - a carga tem piso próprio, índice coberto, dono `vigilo_app` e a coluna `pgfn_cargas.inscricoes_pf`.

## Ressalvas do ciclo 1 e resolução
| ID | Severidade | Achado | Resolução |
|---|---|---|---|
| A1 | média | `nome_norm` do Python divergia do `NomeSocio::norm`: ´, ß, Æ, Ø, Þ, ð, NBSP, `strip()`/`\s` Unicode. O vínculo se perdia calado. | ✅ Réplica caractere a caractere, detalhada abaixo. |
| A2 | média | `MIN_FREE_GB` / `MIN_ROWS_PF` sem calibração para a PF | ✅ **DT-37**, medido na 1ª carga real: 19,9 M inscrições de PF, pico de 19,1 GB de disco. `MIN_FREE_GB` 30 → 35 e `MIN_ROWS_PF` → 5 M |
| A3 | média | `pgfn.test.sh` cobria o DT-26 só em parte | ✅ Ampliado: 41 checagens na VM, detalhadas abaixo. **DT-26 resolvido.** |
| A4 | baixa | Comentários e doc diziam que PF nunca entra | ✅ `ImportadorFonte` (cabeçalho e `cnpj()`), cabeçalho do `pgfn.sh`, `docs/vigilo-cnpj-oracle-migracao.md` (seção da PF na PGFN) |
| A5 | baixa | Mapeamento de campos PJ/PF copiado | ✅ Construtores privados dos campos comuns (abaixo) e `NomeSocio::paraColuna()` para o `nome_norm` de 200 caracteres (CGU, CVM, ANM, ANEEL). |
| A6 | baixa | Tabelas PF vazias depois do deploy (carga não roda para versão já carregada) | ✅ `docs/deploy.md` → "Mudei o que um importador grava (recarga forçada)"; rodadas no deploy desta fatia |

**A1 — como a réplica funciona:**
- O dump da PGFN é Latin-1, então o domínio inteiro é U+0000–U+00FF.
- O `pgfn_carga.py` embute o `Str::ascii` de cada caractere desse intervalo que ele muda (159 entradas, geradas do PHP).
- Ele também imita o `trim()` do PHP e o `\s` sem a flag `u`, e calcula a chave a partir do nome bruto.
- A fixture `tests/deploy/fixtures/nome_norm.json` tem 1.046 casos: cada byte Latin-1 em 4 contextos, mais nomes reais.
- Ela prende os dois lados: o `tests/Unit/NomeNormParidadeTest.php` confere o PHP e roda o Python quando há um Python 3; o `pgfn.test.sh` confere o Python na VM.

**A3 — o que o `pgfn.test.sh` passou a cobrir:**
- linhas tortas acima da tolerância;
- valor pt-BR;
- pisos absoluto e proporcional de PJ;
- limpeza depois de cada falha (tabelas de carga e `pf.csv`);
- CPF sem máscara fora das duas tabelas;
- dono `vigilo_app` e índice coberto;
- `SANT´ANNA` → `SANTANNA` de ponta a ponta;
- a paridade da fixture.

Na mesma ampliação apareceu e foi corrigido um falso positivo antigo: os cenários depois de uma falha reaproveitavam os zips guardados pelo `pgfn.sh`.

**A5 — construtores extraídos:**
- `ImportCguSancoes::sancao()`;
- `ImportadorAneel::participacao()`;
- `ImportadorCvm::posicao()`.
