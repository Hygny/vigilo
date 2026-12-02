# Validação — Vigilo interno · Fatia 1: modo interno, permissão de dado sensível e auditoria

- **Data:** 2026-12-02
- **Decisão do dono:** o Vigilo vira ferramenta interna e passa a usar CPF completo de pessoa física (onde a fonte aberta o publica) para recuperação de crédito.
  - Veem dado sensível só os admins das organizações internas (Moveedu e Auditoria Moveedu) e o super-admin.
  - Cada consulta é auditada.
  - As demais organizações são bloqueadas (Hygnuz), de forma reversível.
  - Cadastro público e planos ficam desligados.
- **Ciclo 1:** REPROVADO, 73/100 (`retomar_fatia`). Achados:
  - A1: auditoria perdia a identidade após a exclusão do usuário;
  - A2: personificação não registrada;
  - A3: `setPlan` criava cobrança e tirava a suspensão com os planos desligados;
  - A4: org bloqueada seguia recebendo alertas;
  - A5: teste do webhook não provava nada;
  - A6–A10: baixos.

  Todos foram corrigidos.
- **Ciclo 2:** APROVADO, **85/100** (`seguir`), sem blockers.
- **Portões:** Pint ok · PHPStan nível 8 ok · Pest 881/881 no ciclo 2 (886/886 após as ressalvas) · migration reversível.

## Escopo
- **`organizations.interna`:** só o super-admin muda, com confirmação; selo na lista e no detalhe.
- **Gate `ver-dados-sensiveis`:** `User::podeVerDadosSensiveis()` — super-admin, ou admin de org interna não suspensa.
- **`AuditoriaSensivel::pode()/liberar()` + `consultas_sensiveis`:** a tabela guarda e-mail e nome copiados, o super-admin personificador, contexto, CPF, alvo e IP. É só-inserção no model.
- **Planos desligados (`PLANOS_ATIVOS`, `App\Support\Planos`):**
  - sem tela de assinatura e sem seletor de plano;
  - webhook do Asaas ignorado;
  - quota de 100 mil;
  - textos de plano escondidos.
- **Bloqueio (suspensão):** vale para tela, login, tokens da API e alertas (inclusive os já enfileirados). O super-admin é sempre isento.

## Ressalvas do ciclo 2 e resolução
| ID | Severidade | Achado | Resolução |
|---|---|---|---|
| A1 | baixa | CPF fora do formato liberado e gravado sem titular | ✅ `liberar()` recusa CPF que não tem 11 dígitos; teste |
| A2 | baixa | Alertas já enfileirados saíam depois da suspensão | ✅ `SendWebhookNotification` re-checa a suspensão; `CompanyChangeDetected::shouldSend()` só deixa o super-admin; teste |
| A3 | baixa | Só-inserção vale só no model | ⏳ **DT-36** (trigger no banco) |
| A4 | baixa | Textos de plano restantes (selo na lista, "faça upgrade" no import, motivo cru) | ✅ Condicionados a `Planos::ativos()` |
| A5 | baixa | Lacunas de teste | ✅ Selo na lista, CPF fora do formato, 403 OSINT do membro bloqueado registrado no log, personificação pela tela |
| A6 | baixa | Padrão duplicado entre `Planos` e `config/plans.php` | ✅ O padrão mora só no config |
