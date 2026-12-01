# Fontes de dados — o que o Vigilo usa, o que foi avaliado e o que é pago

Atualizado em 2026-11-25 (roteiro "recuperação de bens"). Preços de tabela
informados pelos próprios fornecedores; **nada foi contratado**.

## Em uso (gratuitas, dados abertos)
| Fonte | Para quê | Onde mora |
|---|---|---|
| Receita Federal (CNPJ: empresas, estabelecimentos, sócios, Simples/MEI) | perfil, grafo, busca, pessoas, indícios | base CNPJ na VM (reimport mensal) |
| PGFN (dívida ativa da União, só PJ) | risco, marco dos indícios de esvaziamento | base CNPJ na VM (trimestral) |
| CGU (CEIS/CNEP/CEPIM) | sanções | cópia local no app (diária) |
| MTE (Lista Suja) | trabalho escravo | cópia local no app |
| Portal da Transparência (contratos por fornecedor) | contratos públicos, créditos a receber | API, cache 24 h |
| ANAC (Registro Aeronáutico Brasileiro) | aeronaves (bens) | cópia local no app (diária) |
| INPI (marcas, titular PJ) | marcas registradas (bens) | base CNPJ na VM (semanal) |
| INPI (patentes, desenhos industriais e programas de computador, titular PJ atual) | propriedade industrial (bens); estado pelos despachos da RPI | base CNPJ na VM (semanal, `inpi-ativos.sh`, verbo `inpi-ativos`) |
| ANM (Cadastro Mineiro, titular PJ) | direitos minerários (bens) | cópia local no app (diária, `vigilo:fontes-bens anm`) |
| ANEEL (agentes de geração + SIGA) | participação em usinas (bens) | cópia local no app (diária, `vigilo:fontes-bens aneel`) |
| CVM (Formulário de Referência) | ações diretas em companhias abertas, participações declaradas | cópia local no app (diária, `vigilo:fontes-bens cvm`) |
| BNDES (operações não automáticas) | financiamentos, projeto e garantias | cópia local no app (diária, `vigilo:fontes-bens bndes`) |

### Cópias locais de bens (`vigilo:fontes-bens`): quando uma fonte encolhe de verdade
Cada carga só substitui a cópia boa se passar pelos pisos: mínimo absoluto
(`ANM_MIN_LINHAS`, `ANEEL_MIN_LINHAS`, `CVM_MIN_LINHAS`, `BNDES_MIN_LINHAS`),
no máximo 1% de linhas tortas e queda de até 20% em relação à carga anterior
(`FONTES_BENS_QUEDA_MAXIMA`). O `--forcar` só ignora a versão já carregada —
**não** os pisos. Se uma fonte encolher de propósito (ex.: a ANM deixar de
publicar um dos CSVs), a rotina passa a falhar todo dia com "cópia anterior
mantida". Depois de conferir que a queda é real, no VPS:

1. Pôr `FONTES_BENS_QUEDA_MAXIMA=1` no `.env` e rodar `docker compose exec app php artisan config:cache`.
2. Rodar `docker compose exec app php artisan vigilo:fontes-bens <fonte> --forcar`.
3. Tirar a variável do `.env` e rodar `config:cache` de novo.

## Avaliadas e não implementadas
- **DataJud (CNJ, API pública de processos):**
  - **Instável:** em 2026-11-24 e 2026-11-25 respondeu 429 / `es_rejected_execution_exception` (sobrecarga).
  - **Sem busca por empresa:** a Portaria CNJ 374/2026 teria incluído "polo ativo e polo passivo, quando pessoas jurídicas" nos dados da API, mas CPF/CNPJ não é campo de busca indexado. Casar empresa ↔ processo seria só por nome, sujeito a homônimos.
  - **Documentação inacessível:** a wiki bloqueia cliente automatizado.
  - **Decisão:** não implementar agora. Reavaliar quando a API estabilizar e se o polo PJ vier pesquisável.
- **INPI BADEPI:** a suspeita de que não traria o CNPJ do titular **não se confirmou**: `MARCAS_DEPOSITANTES.csv` tem `cnpj_cpf_titular`. Implementada (marcas).

## Pagas — opções levantadas (sem contrato)
| Necessidade | Opção | Preço de tabela | Observação |
|---|---|---|---|
| Imóveis | ONR/SAEC "Pesquisa Nacional de Bens" (todo o país desde out/2026, ~3,6 mil cartórios) | emolumentos de cada UF consultada | resultado em < 1 min; não é certidão |
| Protestos | consulta gratuita em pesquisaprotesto.com.br (por CPF/CNPJ, sem API) | grátis (manual) | — |
| Protestos via API | Direct Data (homologada CENPROT) | R$ 2,95–3,50 por consulta | sem contrato mínimo (pré-pago) |
| Processos por CNPJ | Judit | contador R$ 0,50; histórico cobrado a cada 1.000 processos (Enterprise) | também consulta tribunais em tempo real (mais caro) |
| Processos por CNPJ | Escavador (Business), Digesto | sob proposta | — |
| Veículos | não há fonte que liste a frota de terceiro por CNPJ | — | Serpro e-Frotas só a frota da própria empresa; revendedores consultam por placa |
| % de participação no capital | contrato social (Juntas Comerciais / REDESIM) | por Junta | sem API nacional aberta |
