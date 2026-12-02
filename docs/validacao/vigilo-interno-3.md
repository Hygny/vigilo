# Validação — Vigilo interno · Fatia 3: consulta por CPF

- **Data:** 2026-12-02
- **Objetivo:** tela `/pessoas/cpf` para quem pode ver dado sensível (super-admin, ou admin de organização interna).
  - Mostra o que as fontes abertas dizem de um CPF, em três níveis de certeza.
  - Cada consulta e cada escolha de nome ficam registradas em `consultas_sensiveis`.
- **Ciclo 1:** REPROVADO, 73/100 (`retomar_fatia`), sem blockers.
- **Ciclo 2:** APROVADO_COM_RESSALVAS, **77/100** (`seguir`).
  - As 4 ressalvas foram corrigidas antes do commit e do deploy, sem 3º ciclo.
  - Portões depois delas: Pint ok · PHPStan nível 8 ok · Pest 908/908 (15 testes no `ConsultaCpfTest`).
- **Notas do ciclo 2:**

  | Dimensão | Nota |
  |---|---|
  | Aceite | 5 |
  | Corretude | 3 |
  | Segurança | 2 |
  | Arquitetura | 5 |
  | Banco | 4 |
  | Testes | 4 |
  | Legibilidade | 4 |

## Escopo
- **`Pessoas\ConsultaCpf` (Livewire):**
  - permissão conferida no `mount` e no `hydrate`;
  - CPF validado pelos dígitos verificadores e nunca na URL;
  - registro antes de ler (`consulta_cpf`, com alvo `nome:<normalizado>` quando há nome);
  - limite de 30 por minuto, que cobre a consulta e a escolha de nome;
  - item "CPF" no menu só para quem pode.
- **`Services\Pessoas\ConsultaCpf`:**
  - **Confirmado** pelo CPF completo: CGU e CVM (direta e via holding).
  - **Provável**, por 6 dígitos + nome: candidatos da Receita, PGFN PF (resumo e lista), ANM e ANEEL.
  - **Possível**, só pelo nome: ANAC.
  - Cada fonte degrada sozinha por `Tentar::semVazar`.
- **`BuscaPessoas::porDocumentoMascarado`:** candidatos lidos da `socios` pelo `idx_socios_documento`. A `busca_pessoa` não indexa o documento. Mediu 277 ms a frio na VM.

## Ciclo 1 — achados e resolução
| ID | Severidade | Achado | Resolução |
|---|---|---|---|
| A1 | alta | Candidatos lidos da `busca_pessoa` (18,4 M linhas) sem índice no documento | ✅ Lê a `socios` pelo `idx_socios_documento`, no mesmo agrupamento e com a mesma chave do `pessoas-montar.sql` |
| A2 | média | Sem teste do nome informado, do único candidato da Receita e da ANAC | ✅ Testes novos; o `alvo` é conferido no caminho feliz |
| A3 | baixa | CGU/CVM sem tratamento: CPF no log e página derrubada | ✅ `Tentar::semVazar` em todas as leituras; o bloco mostra "não consultado" (ver o A1 do ciclo 2) |
| A4 | baixa | Dois ou mais nomes confirmados sem botão; desvio da ordem literal | ✅ Botão "usar este nome" nos confirmados. A decisão está no docblock: o único candidato da Receita só vale se o nome dele for um dos confirmados |
| A5 | baixa | `socioReceita` sem uso | ✅ A view compara as chaves e usa `emUso()` |
| A6 | baixa | `limit(200)` chumbado e silencioso | ✅ `LISTADOS_POR_FONTE`, com "mostrando N de M" |

## Ciclo 2 — ressalvas e resolução
| ID | Severidade | Achado | Resolução |
|---|---|---|---|
| A1 | alta | CPF e nome iam ao `laravel.log` pelo stack trace da exceção reportada: o frame `para('<cpf>', '<nome>')`, com `zend.exception_ignore_args` desligado na imagem | ✅ Duas camadas, detalhadas abaixo |
| A2 | média | Candidatos da Receita cortados em 20, sem aviso | ✅ Até 200 (`CANDIDATOS_POR_DOCUMENTO`), com o total pelo `count(*) over ()` e "mostrando N de M: informe o nome se não estiver na lista"; teste com 201 nomes |
| A3 | baixa | O render relia todas as fontes num pedido barrado | ✅ `consultar` limpa o resultado antes do `validate`, e a escolha de nome limpa quando estoura o limite. O teste conta as leituras e foi conferido por mutação |
| A4 | baixa | Candidatos contados por grafia, não por nome normalizado | ✅ Distintos por `NomeSocio::norm`; teste |

**Como o A1 do ciclo 2 foi fechado:**
- `Tentar::semVazar` registra só um `Log::warning` com rótulo, classe e código, sem objeto de exceção e, portanto, sem trace.
- A imagem liga `zend.exception_ignore_args = On` (`deploy/Dockerfile`, o padrão do php.ini-production). Isso também cobre o `ConsultaComTimeout::reportarSemDados`, que já existia.
- O teste confere que nada foi reportado e que os logs não trazem o CPF, o meio nem o nome.
