# Validação — Recuperação 2.0 · Fatia 4: recebimentos do governo federal

- **Data:** 2026-12-01
- **Ciclo:** 1
- **Veredito:** APROVADO COM RESSALVAS, **84/100** (`acao: seguir`), sem blockers.
- **Portões (Juiz):** Pint ok · PHPStan nível 8 ok · Pest 863/863 (869/869 após as ressalvas) · migration reversível

## Escopo
- **Portal da Transparência, ao vivo com cache de 24 h:**
  - resumo do CNPJ (`pessoa-juridica`, com as marcas do que existe sobre ela);
  - pagamentos recebidos nos últimos 12 meses, por unidade gestora e mês (`despesas/recursos-recebidos`): quem paga a empresa;
  - convênios como convenente (`convenios`, filtrado pelo nome e revalidado pela raiz do CNPJ).
- **Só lê o que o resumo diz existir.** As NF-e vêm sem ordem de data e por isso ficam só como link.
- **Leitura compartilhada:** `PaginasPortal::ler()` (lotes paralelos, teto, prazo total) serve aos contratos e aos recebimentos.
- **Tela:** card lazy "Recebimentos do governo federal" na aba de recuperação.
- **Monitor:** tipo `pagador` ("Novo órgão pagador").
- **Dossiê PDF:** seção nova.
- **Migration:** `recuperacao_tipos` com 255 caracteres.

## Ressalvas e resolução
| ID | Severidade | Achado | Resolução |
|---|---|---|---|
| A1 | média | "Nenhum convênio" com a busca cortada no teto ou sem achar o que o resumo diz existir; idem pagamentos truncados | ✅ Mensagem "o Portal indica convênios, mas a busca pelo nome não os localizou — veja no Portal"; pagamentos vazios e truncados não viram "nenhum" (card e PDF); teste |
| A2 | baixa | Sem teste de teto/truncado, prazo e resumo que não é objeto | ✅ Testes: teto (piso na tela, monitor não compara), prazo esgotado entre lotes, resumo HTML e lista, CNPJ desconhecido do Portal |
| A3 | baixa | Laço de leitura em lotes duplicado | ✅ `App\Services\Contratos\PaginasPortal::ler()` usado pelos contratos e pelos recebimentos |
| A4 | baixa | Segunda leitura do Portal no PDF agrava o DT-34 | ✅ Prazo próprio de 8 s no PDF; anotado no DT-34 |
| A5 | baixa | Teto 10 chumbado na Blade | ✅ `RecebimentosPublicos::MOSTRAR` |
| A6 | baixa (suspeita) | Convênio rescindido/cancelado contado como vigente | ✅ Situação terminal tira de vigente; teste |
| obs. | — | `phpunit.xml` não zerava a chave do Portal | ✅ `PORTAL_TRANSPARENCIA_API_KEY` vazia nos testes |
