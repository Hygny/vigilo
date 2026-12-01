# Validação — Recuperação 2.0 · Fatia 2: cópias locais de ANM, ANEEL, CVM e BNDES

- **Data:** 2026-12-01
- **Ciclo:** 1
- **Veredito:** APROVADO, **88/100** (`acao: seguir`), sem blockers.
- **Portões (Juiz):** Pint ok · PHPStan nível 8 ok · Pest 844/844 (848/848 após as ressalvas) · migration reversível

## Escopo
- **`vigilo:fontes-bens {fonte?*} {--forcar}`**, agendado todo dia às 07:30 (America/Sao_Paulo), antes da varredura das devedoras. Carrega no MySQL do app:
  - **ANM (Cadastro Mineiro):** direitos minerários de titular PJ, uma linha por processo e titular — 177.526 na carga real;
  - **ANEEL:** participação (%) de cada agente nas usinas, com UF, municípios e potência do SIGA — 25.162;
  - **CVM (Formulário de Referência):** ações diretas de acionista PJ em companhias abertas e participações declaradas, só a versão mais recente do formulário de cada companhia — 7.494;
  - **BNDES:** operações diretas e indiretas não automáticas, uma linha por subcrédito — 24.022.
- **Como cada carga se protege:**
  - versão igual à carregada = no-op;
  - troca total numa transação;
  - pisos conferidos antes do commit: mínimo, queda acima de 20%, mais de 1% de linhas tortas, colunas obrigatórias;
  - a falha de uma fonte não para as outras;
  - cada fonte tem sua linha no card Rotinas.
- **Só pessoa jurídica:** o CPF publicado pela ANM e pela CVM nunca é guardado.
- **ANM:** a intermediária Sectigo é anexada ao bundle do sistema e a verificação TLS continua ligada. O User-Agent é o honesto do Vigilo.
- **Tela:** card lazy "Direitos e ativos registrados" na aba de recuperação, buscando pela raiz do CNPJ.
- **Monitor de devedora:** tipos `minerario`, `usina`, `acao_cvm` e `bndes`.
- **Dossiê PDF:** seção nova.

## Ressalvas e resolução
| ID | Severidade | Achado | Resolução |
|---|---|---|---|
| A1 | média | Sem teste da CVM com os zips dos dois anos, do teto de linhas tortas, da cópia carregada que não lê e do teto 500 do monitor | ✅ Quatro testes novos: formulário mais recente no ano corrente e no anterior, linhas tortas, "não consultado" com a tabela ilegível, teto do monitor |
| A2 | baixa | SIGA tratado como obrigatório, contra o comentário, e exigindo `DatFimVigencia` | ✅ SIGA opcional (404 carrega sem os dados da usina); obrigatórias só `CodCEG` e `SigUFPrincipal` |
| A3 | baixa | `--forcar` não ignora o piso de queda e a saída não estava documentada | ✅ Procedimento em `docs/fontes-de-dados.md` (`FONTES_BENS_QUEDA_MAXIMA=1` + `config:cache`, só depois de confirmar a queda) |
| A4 | baixa | Formatação de usina e de processo minerário repetida | ✅ `Usina::detalhes()` e `DireitoMinerario::descricao()`, usados pelo monitor e pelo PDF |
| A5 | baixa | Métodos sem uso nos DTOs | ✅ Removidos `vazio()`, `rotuloEstagio()` e `garantiaReal()` |
| A6 | baixa | `referencias()` lida 4 vezes por devedora | ✅ Lida uma vez por `consultar()` |
| A7 | baixa (suspeita) | A raiz Sectigo R46 podia faltar no container | ✅ Conferido no container de produção: HEAD na ANM com o bundle do sistema + intermediária → HTTP 200, sem erro de TLS |
