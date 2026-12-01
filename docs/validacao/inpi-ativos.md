# Validação — Recuperação 2.0 · Fatia 3: patentes, desenhos industriais e programas do INPI

- **Data:** 2026-12-01
- **Ciclo:** 1
- **Veredito:** APROVADO COM RESSALVAS, **83/100** (`acao: seguir`), sem blockers.
- **Portões (Juiz):** Pint ok · PHPStan nível 8 ok · Pest 854/854 (861/861 após as ressalvas) · `tests/deploy` 18/18 + `inpi-ativos.test.sh` 29/29 (na VM)

## Escopo
- **`deploy/cnpj-db/bin/inpi-ativos.sh` (VM, verbo `inpi-ativos`)**:
  - patentes, desenhos industriais e programas de computador de titular PJ atual;
  - COPY em streaming com `HEADER MATCH`;
  - estado pelo último despacho decisivo da RPI e `prazo_ate` aplicado na leitura;
  - pisos por tipo e troca atômica.
- **Carga em produção:** 111.928 patentes, 59.253 desenhos e 54.414 programas.
- **Agenda:** `reimport-mensal.sh` roda as duas cópias do INPI toda semana e registra `vigilo:rotina inpi_ativos`.
- **App:** `InpiAtivosLookup`, que corta pelo prazo na leitura, e `RegistroInpi`.
- **Tela, monitor e dossiê:**
  - três seções no card "Direitos e ativos registrados", listando os em vigor e os pedidos e contando os extintos e arquivados;
  - tipo `inpi_pi` no monitor de devedora (o pedido que é concedido também alerta);
  - seção no dossiê;
  - linha no card Rotinas.

## Ressalvas e resolução
| ID | Severidade | Achado | Resolução |
|---|---|---|---|
| A1 | média | O último despacho decisivo ignorava o recurso negado (111/112) e tratava 11.13/11.14 (arquivamento anulado) como arquivamento | ✅ Categorias por código: 111/112 arquivam; 11.13, 11.14, 11.34.1, 100.1, 100.2 e 102 voltam a pedido; testado |
| A2 | média | Extinção "para sempre" e códigos faltando | ✅ Extinção também pelo último decisivo: 24.4, 21.8 e 18.11 restauram; 24.3, 24.8 e 24.10 extinguem. Recurso depois da concessão não a desfaz; 16.4 desfaz |
| A3 | baixa | Programa com renúncia ou nulidade seguia registrado | ✅ 106/709/744 extinguem, 105 arquiva e 745 restaura (66 extintos na carga real) |
| A4 | baixa | Estado por prazo congelado até o INPI republicar | ✅ `prazo_ate` na tabela, corte aplicado pelo app na leitura. A vigência considera a extensão da ADI 5529 para concessões anteriores a 12/05/2021. Resíduo (fármacos, prorrogação de desenho) → **DT-35** |
| A5 | baixa | Piso de 80% só no total | ✅ Contagens por tipo em `inpi_ativos_cargas` e piso por tipo; testado |
| A6 | média | Regra de estado sem teste; monitor sem teste de teto e de cópia ausente | ✅ `tests/deploy/inpi-ativos.test.sh` (29 verificações em Postgres real, fixtures `file://`) + 2 testes Pest no monitor + teste do corte por prazo |
| A7 | baixa | Docblock trocado e método copiado no StatusRotinas | ✅ `copiaInpi()` parametrizado, docblocks no lugar |
| A8 | baixa | Runbook sem a tabela nova | ✅ Seção em `docs/vigilo-cnpj-oracle-migracao.md` |
| A9 | baixa | Rótulos por tipo na Blade | ✅ `RegistroInpi::rotuloResumo()` e `rotuloNenhum()` |
| A10 | baixa | `data_concessao` sem uso | ✅ A linha mostra "concedido em" e "protegido até" |
