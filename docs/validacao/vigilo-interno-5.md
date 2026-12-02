# Validação — Vigilo interno · Fatia 5: monitorar pessoa física devedora

- **Data:** 2026-12-02
- **Objetivo:** a partir da consulta por CPF, monitorar uma pessoa física devedora.
  - Uma varredura diária avisa de bem NOVO em nome dela: participação societária, ações (CVM), direito minerário (ANM), usina (ANEEL) e aeronave (ANAC, só pelo nome).
  - Tudo só para quem pode ver dado sensível.
- **Padrões de produto** (avisados ao dono):
  - Alerta só para quem pode ver dado sensível, e nunca por webhook.
  - O e-mail não leva dado pessoal: nem nome, nem CPF, nem o bem.
  - O CPF completo é guardado cifrado.
- **Ciclo 1:** APROVADO_COM_RESSALVAS, **78/100** (`seguir`), sem blockers.
  - As 7 ressalvas foram corrigidas antes do commit e do deploy, sem 2º ciclo.
  - Portões depois delas: Pint ok · PHPStan nível 8 ok · Pest 928/928 (9 testes no `PessoaMonitoradaTest`).
- **Notas:**

  | Dimensão | Nota |
  |---|---|
  | Aceite | 4 |
  | Corretude | 3 |
  | Segurança | 4 |
  | Arquitetura | 4 |
  | Banco | 5 |
  | Testes | 4 |
  | Legibilidade | 4 |

- **MySQL 8.4 local:**
  - a migration fez up → rollback → up, depois de corrigir um nome de índice automático com 66 caracteres, que derrubaria o deploy (o SQLite dos testes não pega);
  - ponta a ponta: CPF cifrado no banco, linha de base, upsert repetido e "parar" em cascata.

## Escopo
- **Tabelas:** `pessoas_monitoradas` (CPF cifrado, com chave única organização + 6 dígitos + nome normalizado), `pessoa_monitorada_itens` (o conhecido) e `pessoa_monitorada_alertas` (bens novos, sem CPF).
- **`Services\Pessoas\PessoaMonitor`:** mesma regra do `DevedorMonitor`:
  - linha de base por tipo;
  - só compara fonte completa (cópia carregada, sem teto, sem erro);
  - homônimo de CPF parcial filtrado pelo nome;
  - item ausente esquecido na 3ª rodada;
  - trava a linha.
- **`SincronizarPessoaJob`:** grava a linha de base na ativação.
- **`vigilo:varrer-pessoas`:** roda às 08:20 e 13:20, tem disjuntor, registra a rodada em `maintenance_runs` e aparece no card Rotinas.
- **`PessoasMonitoradasNovidades`:** e-mail na fila, só para quem pode ver dado sensível.
- **Telas:**
  - "Monitorar esta pessoa" na consulta por CPF (registrado como `monitorar_pf`);
  - `/recuperacao/pessoas`, com permissão no `mount` e no `hydrate` e abertura registrada como `pessoas_monitoradas`. Mostra o CPF mascarado, os bens novos com destaque para "penhorável à 1ª vista", "marcar como vistos" e "parar";
  - atalho no menu Recuperação.

## Ressalvas e resolução
| ID | Severidade | Achado | Resolução |
|---|---|---|---|
| A1 | média | Estágio do direito minerário fora da chave: a pesquisa que vira lavra não alertava | ✅ Chave `processo:estágio`, como no `DevedorMonitor`; título de lavra = `grave`. Teste da passagem pesquisa → lavra |
| A2 | média | E-mail síncrono: com o SMTP fora, a varredura caía antes de registrar a rodada | ✅ `ShouldQueue`, com 4 tentativas e backoff de 60/300/900 s. Falha ao enfileirar é registrada sem dado pessoal e não interrompe a rodada |
| A3 | média | A rodada não aparecia no card Rotinas | ✅ `StatusRotinas` inclui "Monitoramento de pessoas físicas (alertas)" |
| A4 | baixa | Consultas com 6 dígitos + nome sem proteção de log | ✅ O selo "monitorada desde" passa por `Tentar::semVazar`. Uma falha em `monitorar()` é registrada sem SQL e mostra erro na tela |
| A5 | baixa | Predicado da chave única duplicado, com normalização divergente | ✅ `PessoaMonitor::monitorada()` e `chaveDoNome()`: a mesma conta para gravar e para procurar |
| A6 | baixa | Faltavam testes | ✅ Testes de esquecer após 3 ausências, teto de sócios e de aeronaves, disjuntor (`FAILURE`) e `hydrate` da tela |
| A7 | baixa | `cpfMascarado` duplicado, `grave` sem uso, número mágico | ✅ Delega a `Cpf::mascarado`. `grave` = título de lavra ou aeronave ativa sem ônus, exibido na tela. Constante `ALERTAS_LISTADOS` |
