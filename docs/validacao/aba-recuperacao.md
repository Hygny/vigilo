# Validação — Recuperação 2.0 · Fatia 1: aba separada "Recuperação de bens"

- **Data:** 2026-12-01
- **Ciclo:** 1
- **Veredito:** APROVADO COM RESSALVAS, **86/100** (`acao: seguir`), sem blockers.
- **Portões (Juiz):** Pint ok · PHPStan nível 8 ok · Pest 829/829 (831/831 após as ressalvas) · sem migration

## Escopo
- **Aba no perfil público** (`/empresas/{cnpj}/recuperacao`, `Empresas\Recuperacao`):
  - mesmos avisos e limites do perfil: teto de perfis, base indisponível, CNPJ não encontrado, 404 e 403;
  - o cabeçalho é o componente `x-empresa.cabecalho-publico`, comum às duas telas;
  - quando a organização monitora a empresa, há um botão para a aba da carteira.
- **Aba na empresa da carteira** (`/companies/{company}/recuperacao`, `Companies\RecuperacaoPagina`):
  - o monitoramento de devedora fica no topo e o selo "Devedora monitorada" no cabeçalho;
  - a data da dívida serve de marco dos indícios;
  - policy `view`.
- **Conteúdo comum** (`livewire.recuperacao.conteudo`), todo lazy:
  - resumo da dívida ativa da União (`DividaAtivaResumo`: total, inscrições, ajuizadas, 1ª inscrição; "indisponível" nunca vira "sem inscrição");
  - bens e recebíveis;
  - indícios de esvaziamento;
  - "Onde mais procurar", com o link da ONR e o da CENPROT e os sistemas judiciais (SISBAJUD, RENAJUD, INFOJUD, Junta).
- **Menu "Recuperação"** (`/recuperacao`, `Recuperacao\Index`):
  - devedoras da organização, paginadas;
  - o que já se sabe de cada uma (só depois da 1ª checagem);
  - alertas de bem ou sucessora nos últimos 30 dias.
- **O que saiu:** os cards de bens, indícios e monitor deixaram a "Visão geral" do perfil e da carteira.

## Ressalvas e resolução
| ID | Severidade | Achado | Resolução |
|---|---|---|---|
| A1 | média | O menu lia o histórico inteiro de snapshots de cada devedora, sem paginação | ✅ `latestSnapshot` com colunas mínimas + `paginate(25)` |
| A2 | média | Contagens "0 aeronave(s)…" antes da 1ª checagem | ✅ Só aparecem com `recuperacao_synced_at`; teste |
| A3 | baixa | Selo do cabeçalho velho depois de ativar ou desativar o monitor | ✅ Evento `recuperacao-atualizada` → `RecuperacaoPagina::recarregar()` |
| A4 | baixa | Rótulo do botão da aba pública não refletia a devedora já monitorada | ✅ "Ver devedora na carteira" / "Monitorar como devedora (carteira)" |
| A5 | baixa | Rótulos das contagens duplicados entre as telas | ✅ `DevedorMonitor::ROTULOS_CONTAGEM` + `resumoConhecidos()` |
| A6 | baixa | Cabeçalho público copiado do perfil | ✅ Componente `x-empresa.cabecalho-publico` usado pelas duas telas |
| A7 | baixa | Faltavam testes de "CNPJ não encontrado" e de devedora sem 1ª checagem | ✅ Dois testes novos |
| A8 | info | Link da ONR | ✅ Conferido (200) |
