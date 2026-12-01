#!/usr/bin/env bash
#
# Carrega PATENTES, DESENHOS INDUSTRIAIS e PROGRAMAS DE COMPUTADOR do INPI
# (dados abertos, dadosabertos.inpi.gov.br) de titulares PESSOA JURÍDICA na
# base desta VM — tabela `inpi_ativos`, por raiz de CNPJ. Patente, registro de
# desenho industrial e programa registrado são bens móveis (direitos
# patrimoniais) penhoráveis: entram em "Direitos e ativos registrados" e no
# monitoramento de devedora do app. Complementa o inpi-marcas.sh.
#
# Chamado toda semana pelo reimport-mensal.sh do VPS via SSH (verbo `inpi-ativos`
# do gateway.sh). Versão = Last-Modified de todos os arquivos usados: enquanto
# for a já carregada, a chamada é um no-op.
#
# Fluxo, um tipo por vez para não somar o staging (~2,3 GB no pior momento):
# COPY dos CSVs (streaming, HEADER MATCH — layout novo aborta) em tabelas
# UNLOGGED → só titular PJ ATUAL (CNPJ de 14 dígitos, sem data de fim) →
# título, depósito e ESTADO a partir dos despachos → tabela de CARGA →
# sanidade por tipo → troca atômica → registra em `inpi_ativos_cargas`. Falha
# no meio deixa a carga anterior servindo.
#
# Estado = categoria do ÚLTIMO despacho decisivo (por data da RPI), pelas
# tabelas de códigos de despacho do INPI:
#   patente  — concedida: 16.1, e as restaurações 24.4, 21.8 e 18.11;
#              extinta: 21.1, 21.2, 21.6, 21.7, 18.3, 24.3, 24.8 e 24.10;
#              pedido vivo: 3.1, 9.1, 8.7, 12.x (recurso), 16.4 (concessão
#              anulada), 11.13/11.14 (arquivamento anulado), 11.34.1
#              (desarquivamento), 100.1, 100.2 e 102 (recurso provido);
#              arquivada: 3.6, 8.6, 8.11, 8.12, 9.2, 10.1, 10.9, 11.x e 111/112
#              (recurso negado). Um "pedido vivo" depois da concessão (ex.: recurso
#              de terceiro) não desfaz a concessão.
#   desenho  — concedido: 158 (tabela atual, desde dez/2023) ou 39 (tabela
#              anterior, 1997–out/2023: está em 100% dos registros extintos por
#              falta de pagamento ou fim de prazo); extinto: 161, 414, 870 e 530;
#              arquivado: 24, 33, 47, 91, 106, 112, 113 e 139.
#   programa — registrado: 730 (certificado), 120 (concessão), 090 (deferimento)
#              e 745 (restauração judicial); extinto: 106/709 (renúncia) e 744
#              (nulidade judicial); arquivado: 105 (desistência).
#
# PRAZO (`prazo_ate`) é aplicado NA LEITURA pelo app (assim o estado não fica
# congelado entre duas publicações do INPI): concedido até o fim da vigência —
# patente 20 anos do depósito (15 para modelo de utilidade) ou, se concedida
# antes de 12/05/2021 (modulação da ADI 5529), no mínimo 10 anos (7) da
# concessão; desenho até 25 anos do depósito. Pedido: até quando ainda poderia
# virar bem (patente: o mesmo prazo do depósito; desenho: 5 anos — o exame leva
# meses e os arquivamentos da tabela antiga não são publicados).
#
# LGPD: titular pessoa física NÃO é guardado, nem o nome do titular (a empresa
# é achada pelo CNPJ).
#
# Uso: inpi-ativos.sh [--force]
# Saída 3 = SÓ sem espaço em /data (o psql também sai 3 em erro de script com
# ON_ERROR_STOP — por isso toda etapa de SQL termina em `|| die ... 1`).
# Testes: tests/deploy/inpi-ativos.test.sh (Postgres de verdade, banco descartável).
set -euo pipefail

BASE_URL="${INPI_BASE_URL:-https://dadosabertos.inpi.gov.br/download}"
PAT_DEP="$BASE_URL/patentes/PATENTES_DEPOSITANTES.csv"
PAT_BIB="$BASE_URL/patentes/PATENTES_DADOS_BIBLIOGRAFICOS.csv"
PAT_CONT="$BASE_URL/patentes/PATENTES_CONTEUDO.csv"
PAT_DESP="$BASE_URL/patentes/PATENTES_DESPACHOS.csv"
DI_DEP="$BASE_URL/desenhos_industriais/DI_DEPOSITANTES.csv"
DI_BIB="$BASE_URL/desenhos_industriais/DI_DADOS_BIBLIOGRAFICOS.csv"
DI_CONT="$BASE_URL/desenhos_industriais/DI_CONTEUDO.csv"
DI_DESP="$BASE_URL/desenhos_industriais/DI_DESPACHOS.csv"
PC_TIT="$BASE_URL/programas_de_computador/PROG_COMP_TITULAR.csv"
PC_BAS="$BASE_URL/programas_de_computador/PROG_COMP_DADOS_BASICOS.csv"
PC_DESP="$BASE_URL/programas_de_computador/PROG_COMP_DESPACHOS.csv"
ARQUIVOS=("$PAT_DEP" "$PAT_BIB" "$PAT_CONT" "$PAT_DESP" "$DI_DEP" "$DI_BIB" "$DI_CONT" "$DI_DESP" "$PC_TIT" "$PC_BAS" "$PC_DESP")

# Maior staging (conteúdo das patentes, ~0,8 GB) + tabela nova coexistindo com
# a antiga, sem encostar no mínimo de 25 GB do reimport da Receita.
MIN_FREE_GB="${INPI_ATIVOS_MIN_FREE_GB:-30}"
MIN_PATENTES="${INPI_MIN_PATENTES:-10000}"
MIN_DESENHOS="${INPI_MIN_DESENHOS:-10000}"
MIN_PROGRAMAS="${INPI_MIN_PROGRAMAS:-3000}"
MIN_RATIO_PCT="${INPI_MIN_RATIO_PCT:-80}"
# Banco/contêiner (os testes apontam para um banco descartável).
PG_CONTAINER="${CNPJ_PG_CONTAINER:-cnpj-postgres}"
PG_DB="${INPI_ATIVOS_DB:-cnpj}"
LOCK="${INPI_ATIVOS_LOCK:-/tmp/cnpj-inpi-ativos.lock}"

FORCE=0
[ "${1:-}" = --force ] && FORCE=1

log() { echo "==> [$(date -Is)] $*"; }
die() { echo "!! [$(date -Is)] $*" >&2; exit "${2:-1}"; }

psql_cnpj() { docker exec -i "$PG_CONTAINER" psql -U cnpj -d "$PG_DB" -X -q -v ON_ERROR_STOP=1 "$@"; }

STAGING="inpi_stg_pat_dep, inpi_stg_pat_bib, inpi_stg_pat_cont, inpi_stg_pat_desp, inpi_stg_pat_titulo, inpi_stg_pat_estado, inpi_stg_di_dep, inpi_stg_di_bib, inpi_stg_di_cont, inpi_stg_di_desp, inpi_stg_pc_tit, inpi_stg_pc_bas, inpi_stg_pc_desp, inpi_ativos_pj, inpi_ativos_carga"

exec 9>"$LOCK"
flock -n 9 || { log "outra carga de patentes/desenhos/programas do INPI já em andamento — saindo"; exit 0; }

# O app lê com o papel vigilo_app (dono das tabelas — ver papel-app.sh): a tabela
# de controle nasce dele, senão uma 1ª carga que falhe deixa o app sem ler nada.
psql_cnpj <<'SQL' || die "não consegui criar inpi_ativos_cargas" 1
SET client_min_messages = warning;
CREATE TABLE IF NOT EXISTS inpi_ativos_cargas (
    versao text PRIMARY KEY,
    linhas bigint NOT NULL,
    carregado_em timestamptz NOT NULL DEFAULT now()
);
-- Contagens por tipo (o piso de queda vale para cada um, não só para o total).
ALTER TABLE inpi_ativos_cargas ADD COLUMN IF NOT EXISTS patentes bigint;
ALTER TABLE inpi_ativos_cargas ADD COLUMN IF NOT EXISTS desenhos bigint;
ALTER TABLE inpi_ativos_cargas ADD COLUMN IF NOT EXISTS programas bigint;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vigilo_app') THEN
        ALTER TABLE inpi_ativos_cargas OWNER TO vigilo_app;
    END IF;
END
$$;
SQL

# Versão publicada = Last-Modified de todos os arquivos (todos têm de responder).
ultima_mod() { curl -fsIL --max-time 60 "$1" | tr -d '\r' | awk -F': ' 'tolower($1) == "last-modified" { v = $2 } END { print v }'; }
VERSAO=""
for url in "${ARQUIVOS[@]}"; do
    mod="$(ultima_mod "$url" || true)"
    [[ "$mod" =~ [0-9]{4} ]] || die "não consegui ler a versão de ${url##*/} (INPI fora do ar?)"
    VERSAO="${VERSAO}${url##*/}=${mod};"
done
VERSAO="$(printf '%s' "$VERSAO" | sha256sum | cut -c1-64)"

EM_USO="$(psql_cnpj -tAc "SELECT versao FROM inpi_ativos_cargas ORDER BY carregado_em DESC LIMIT 1")"
if [ "$FORCE" = 0 ] && [ "$VERSAO" = "$EM_USO" ]; then
    log "patentes, desenhos e programas do INPI já carregados (versão ${VERSAO:0:12}) — nada a fazer"
    exit 0
fi

# Sobras de uma rodada que morreu sem passar pelo trap (SIGKILL, reboot).
psql_cnpj -c "SET client_min_messages = warning; DROP TABLE IF EXISTS $STAGING" >/dev/null 2>&1 || true

free_gb="$(df -BG --output=avail /data | tail -1 | tr -dc '0-9')"
[ -n "$free_gb" ] || die "não consegui medir o espaço livre em /data" 3
[ "$free_gb" -ge "$MIN_FREE_GB" ] || die "/data com ${free_gb} GB livres (mínimo ${MIN_FREE_GB}) — carga do INPI abortada" 3

limpar() {
    local rc=$?
    psql_cnpj -c "SET client_min_messages = warning; DROP TABLE IF EXISTS $STAGING" >/dev/null 2>&1 || true
    exit "$rc"
}
trap limpar EXIT

# copiar <tabela> <url>: download em streaming direto no COPY (HEADER MATCH:
# coluna renomeada/removida pelo INPI aborta em vez de carregar torto).
copiar() {
    curl -fsSL --max-time 7200 "$2" \
        | psql_cnpj -c "\\copy $1 FROM STDIN WITH (FORMAT csv, HEADER MATCH)" \
        || die "download/COPY de ${2##*/} falhou" 1
}

psql_cnpj <<'SQL' || die "não consegui criar a tabela de carga" 1
CREATE TABLE inpi_ativos_carga (
    tipo varchar(10) NOT NULL,          -- patente | desenho | programa
    numero_inpi varchar(20) NOT NULL,
    cnpj varchar(14) NOT NULL,
    cnpj_basico varchar(8) NOT NULL,
    natureza varchar(30),
    titulo varchar(300),
    data_deposito date,
    data_concessao date,
    estado varchar(10) NOT NULL,        -- em_vigor | pedido | extinto | arquivado
    prazo_ate date                      -- aplicado na leitura (ver o cabeçalho)
);
SQL

# ---------------------------------------------------------------- patentes
log "patentes: titulares (versão ${VERSAO:0:12})"
psql_cnpj <<'SQL' || die "não consegui criar o staging das patentes" 1
CREATE UNLOGGED TABLE inpi_stg_pat_dep (
    codigo_interno text, numero_inpi text, ordem text, pais text, estado text, depositante text,
    cgccpfdepositante text, tipopessoadepositante text, data_inicio_depositante text, data_fim_depositante text
);
SQL
copiar inpi_stg_pat_dep "$PAT_DEP"
psql_cnpj <<'SQL' || die "seleção dos titulares PJ das patentes falhou" 1
CREATE UNLOGGED TABLE inpi_ativos_pj AS
SELECT DISTINCT trim(numero_inpi) AS numero_inpi, cgccpfdepositante AS cnpj
FROM inpi_stg_pat_dep
WHERE tipopessoadepositante ILIKE 'pessoa jur%'
  AND cgccpfdepositante ~ '^\d{14}$'
  AND coalesce(trim(data_fim_depositante), '') = ''
  AND trim(numero_inpi) ~ '^[A-Z0-9]{1,20}$';
CREATE INDEX ON inpi_ativos_pj (numero_inpi);
DROP TABLE inpi_stg_pat_dep;
CREATE UNLOGGED TABLE inpi_stg_pat_bib (
    codigo_interno text, numero_inpi text, data_deposito text, data_protocolo text, data_publicacao text,
    numero_pct text, numero_wo text, data_publicacao_wo text, data_entrada_fase_nacional text, sigilo text
);
CREATE UNLOGGED TABLE inpi_stg_pat_cont (codigo_interno text, numero_inpi text, titulo text, resumo text);
CREATE UNLOGGED TABLE inpi_stg_pat_desp (
    codigo_interno text, numero_inpi text, numero_rpi text, data_rpi text, codigo_despacho text, complemento_despacho text
);
SQL

log "patentes: dados bibliográficos e títulos"
copiar inpi_stg_pat_bib "$PAT_BIB"
copiar inpi_stg_pat_cont "$PAT_CONT"
# O conteúdo traz o resumo (~0,8 GB): fica só o título dos que interessam.
psql_cnpj <<'SQL' || die "títulos das patentes falharam" 1
CREATE UNLOGGED TABLE inpi_stg_pat_titulo AS
SELECT DISTINCT ON (trim(c.numero_inpi)) trim(c.numero_inpi) AS numero_inpi, left(c.titulo, 300) AS titulo
FROM inpi_stg_pat_cont c
WHERE trim(c.numero_inpi) IN (SELECT numero_inpi FROM inpi_ativos_pj)
ORDER BY trim(c.numero_inpi);
DROP TABLE inpi_stg_pat_cont;
SQL

log "patentes: despachos (estado)"
copiar inpi_stg_pat_desp "$PAT_DESP"
psql_cnpj <<'SQL' || die "estado das patentes falhou" 1
-- Categoria de cada despacho decisivo: G concedida, E extinta, P pedido vivo, A arquivada.
CREATE UNLOGGED TABLE inpi_stg_pat_estado AS
SELECT numero_inpi,
       max(data) FILTER (WHERE codigo = '16.1') AS concedida_em,
       (array_agg(cat ORDER BY data DESC NULLS LAST, rpi DESC NULLS LAST) FILTER (WHERE cat IS NOT NULL))[1] AS ultima_cat,
       (array_agg(codigo ORDER BY data DESC NULLS LAST, rpi DESC NULLS LAST) FILTER (WHERE cat IS NOT NULL))[1] AS ultimo_codigo
FROM (
    SELECT trim(numero_inpi) AS numero_inpi, trim(codigo_despacho) AS codigo,
           CASE WHEN data_rpi ~ '^\d{4}-\d{2}-\d{2}$' THEN data_rpi::date END AS data,
           CASE WHEN numero_rpi ~ '^\d{1,9}$' THEN numero_rpi::int END AS rpi,
           CASE
               WHEN trim(codigo_despacho) IN ('16.1', '24.4', '21.8', '18.11') THEN 'G'
               WHEN trim(codigo_despacho) IN ('21.1', '21.2', '21.6', '21.7', '18.3', '24.3', '24.8', '24.10') THEN 'E'
               WHEN trim(codigo_despacho) IN ('3.1', '9.1', '8.7', '16.4', '11.13', '11.14', '11.34.1', '100.1', '100.2', '102')
                    OR trim(codigo_despacho) ~ '^12\.\d+$' THEN 'P'
               WHEN trim(codigo_despacho) IN ('3.6', '8.6', '8.11', '8.12', '9.2', '10.1', '10.9', '111', '112')
                    OR trim(codigo_despacho) ~ '^11\.\d+$' THEN 'A'
           END AS cat
    FROM inpi_stg_pat_desp
    WHERE trim(numero_inpi) IN (SELECT numero_inpi FROM inpi_ativos_pj)
) d
GROUP BY numero_inpi;
DROP TABLE inpi_stg_pat_desp;

INSERT INTO inpi_ativos_carga
SELECT 'patente', p.numero_inpi, p.cnpj, substr(p.cnpj, 1, 8),
       CASE WHEN mu.sim THEN 'modelo de utilidade'
            WHEN p.numero_inpi ~ '^C' THEN 'certificado de adição'
            ELSE 'invenção' END,
       nullif(trim(t.titulo), ''),
       b.deposito,
       CASE WHEN est.estado = 'em_vigor' THEN e.concedida_em END,
       est.estado,
       CASE est.estado
           WHEN 'em_vigor' THEN GREATEST(
               b.deposito + CASE WHEN mu.sim THEN interval '15 years' ELSE interval '20 years' END,
               CASE WHEN e.concedida_em < date '2021-05-12'
                    THEN e.concedida_em + CASE WHEN mu.sim THEN interval '7 years' ELSE interval '10 years' END END)::date
           WHEN 'pedido' THEN (b.deposito + CASE WHEN mu.sim THEN interval '15 years' ELSE interval '20 years' END)::date
       END
FROM inpi_ativos_pj p
CROSS JOIN LATERAL (SELECT p.numero_inpi ~ '^(MU|2)' AS sim) mu
LEFT JOIN (
    SELECT DISTINCT ON (trim(numero_inpi)) trim(numero_inpi) AS numero_inpi,
           CASE WHEN data_deposito ~ '^\d{4}-\d{2}-\d{2}$' THEN data_deposito::date END AS deposito
    FROM inpi_stg_pat_bib ORDER BY trim(numero_inpi)
) b ON b.numero_inpi = p.numero_inpi
LEFT JOIN inpi_stg_pat_titulo t ON t.numero_inpi = p.numero_inpi
LEFT JOIN inpi_stg_pat_estado e ON e.numero_inpi = p.numero_inpi
CROSS JOIN LATERAL (
    SELECT CASE
        WHEN e.ultima_cat = 'E' THEN 'extinto'
        WHEN e.ultima_cat = 'A' THEN 'arquivado'
        WHEN e.ultima_cat = 'G' THEN 'em_vigor'
        -- "pedido vivo" depois da concessão (recurso de terceiro…) não a desfaz; 16.4 desfaz
        WHEN e.concedida_em IS NOT NULL AND e.ultimo_codigo IS DISTINCT FROM '16.4' THEN 'em_vigor'
        ELSE 'pedido'
    END AS estado
) est;

DROP TABLE inpi_stg_pat_bib, inpi_stg_pat_titulo, inpi_stg_pat_estado, inpi_ativos_pj;
SQL

# ---------------------------------------------------------- desenhos industriais
log "desenhos industriais: titulares, dados, títulos e despachos"
psql_cnpj <<'SQL' || die "não consegui criar o staging dos desenhos" 1
CREATE UNLOGGED TABLE inpi_stg_di_dep (
    codigo_interno text, numero_inpi text, ordem text, depositante text, cgccpfdepositante text,
    tipopessoadepositante text, pais text, estado text
);
CREATE UNLOGGED TABLE inpi_stg_di_bib (codigo_interno text, numero_inpi text, data_deposito text, data_protocolo text, data_publicacao text);
CREATE UNLOGGED TABLE inpi_stg_di_cont (codigo_interno text, numero_inpi text, titulo text);
CREATE UNLOGGED TABLE inpi_stg_di_desp (
    codigo_interno text, numero_inpi text, numero_rpi text, data_rpi text, codigo_despacho text, complemento_despacho text
);
SQL
copiar inpi_stg_di_dep "$DI_DEP"
copiar inpi_stg_di_bib "$DI_BIB"
copiar inpi_stg_di_cont "$DI_CONT"
copiar inpi_stg_di_desp "$DI_DESP"
# Datas dos desenhos vêm como MM/DD/AAAA (1900 = vazio).
psql_cnpj <<'SQL' || die "montagem dos desenhos falhou" 1
CREATE UNLOGGED TABLE inpi_ativos_pj AS
SELECT DISTINCT trim(numero_inpi) AS numero_inpi, cgccpfdepositante AS cnpj
FROM inpi_stg_di_dep
WHERE upper(trim(tipopessoadepositante)) = 'J'
  AND cgccpfdepositante ~ '^\d{14}$'
  AND trim(numero_inpi) ~ '^[A-Z0-9]{1,20}$';
CREATE INDEX ON inpi_ativos_pj (numero_inpi);

INSERT INTO inpi_ativos_carga
SELECT 'desenho', p.numero_inpi, p.cnpj, substr(p.cnpj, 1, 8), 'desenho industrial',
       nullif(trim(t.titulo), ''),
       b.deposito,
       CASE WHEN est.estado = 'em_vigor' THEN e.concedido_em END,
       est.estado,
       CASE est.estado
           WHEN 'em_vigor' THEN (b.deposito + interval '25 years')::date
           WHEN 'pedido' THEN (b.deposito + interval '5 years')::date
       END
FROM inpi_ativos_pj p
LEFT JOIN (
    SELECT DISTINCT ON (trim(numero_inpi)) trim(numero_inpi) AS numero_inpi,
           CASE WHEN data_deposito ~ '^\d{2}/\d{2}/\d{4}$' AND right(data_deposito, 4)::int > 1900
                THEN to_date(data_deposito, 'MM/DD/YYYY') END AS deposito
    FROM inpi_stg_di_bib ORDER BY trim(numero_inpi)
) b ON b.numero_inpi = p.numero_inpi
LEFT JOIN (
    SELECT DISTINCT ON (trim(numero_inpi)) trim(numero_inpi) AS numero_inpi, left(titulo, 300) AS titulo
    FROM inpi_stg_di_cont ORDER BY trim(numero_inpi), titulo NULLS LAST
) t ON t.numero_inpi = p.numero_inpi
LEFT JOIN (
    SELECT numero_inpi,
           max(data) FILTER (WHERE cat = 'G') AS concedido_em,
           (array_agg(cat ORDER BY data DESC NULLS LAST, rpi DESC NULLS LAST) FILTER (WHERE cat IS NOT NULL))[1] AS ultima_cat
    FROM (
        SELECT trim(numero_inpi) AS numero_inpi,
               CASE WHEN data_rpi ~ '^\d{4}-\d{2}-\d{2}$' THEN data_rpi::date END AS data,
               CASE WHEN numero_rpi ~ '^\d{1,9}$' THEN numero_rpi::int END AS rpi,
               CASE
                   WHEN ltrim(trim(codigo_despacho), '0') IN ('158', '39') THEN 'G'
                   WHEN ltrim(trim(codigo_despacho), '0') IN ('161', '414', '870', '530') THEN 'E'
                   WHEN ltrim(trim(codigo_despacho), '0') IN ('24', '33', '47', '91', '106', '112', '113', '139') THEN 'A'
               END AS cat
        FROM inpi_stg_di_desp
        WHERE trim(numero_inpi) IN (SELECT numero_inpi FROM inpi_ativos_pj)
    ) d
    GROUP BY numero_inpi
) e ON e.numero_inpi = p.numero_inpi
CROSS JOIN LATERAL (
    SELECT CASE e.ultima_cat WHEN 'G' THEN 'em_vigor' WHEN 'E' THEN 'extinto' WHEN 'A' THEN 'arquivado' ELSE 'pedido' END AS estado
) est;

DROP TABLE inpi_stg_di_dep, inpi_stg_di_bib, inpi_stg_di_cont, inpi_stg_di_desp, inpi_ativos_pj;
SQL

# ------------------------------------------------------- programas de computador
log "programas de computador: titulares, dados e despachos"
psql_cnpj <<'SQL' || die "não consegui criar o staging dos programas" 1
CREATE UNLOGGED TABLE inpi_stg_pc_tit (
    codigo_interno text, numero_inpi text, nome_titular text, data_inicio_titular text, data_fim_titular text,
    cnpj_cpf_titular text, pais text, estado text
);
CREATE UNLOGGED TABLE inpi_stg_pc_bas (codigo_interno text, numero_inpi text, data_deposito text, titulo_programa text);
CREATE UNLOGGED TABLE inpi_stg_pc_desp (
    codigo_interno text, numero_inpi text, numero_rpi text, data_rpi text, numero_despacho text,
    descricao_despacho text, complemento_despacho text
);
SQL
copiar inpi_stg_pc_tit "$PC_TIT"
copiar inpi_stg_pc_bas "$PC_BAS"
copiar inpi_stg_pc_desp "$PC_DESP"
# Datas dos programas vêm como DD/MM/AAAA.
psql_cnpj <<'SQL' || die "montagem dos programas falhou" 1
INSERT INTO inpi_ativos_carga
SELECT DISTINCT ON (p.numero_inpi, p.cnpj)
       'programa', p.numero_inpi, p.cnpj, substr(p.cnpj, 1, 8), 'programa de computador',
       nullif(left(trim(b.titulo_programa), 300), ''),
       CASE WHEN b.data_deposito ~ '^\d{2}/\d{2}/\d{4}$' THEN to_date(b.data_deposito, 'DD/MM/YYYY') END,
       CASE WHEN r.ultima_cat = 'G' THEN r.registrado_em END,
       CASE r.ultima_cat WHEN 'G' THEN 'em_vigor' WHEN 'E' THEN 'extinto' WHEN 'A' THEN 'arquivado' ELSE 'pedido' END,
       NULL::date -- registro de programa vale 50 anos: sem corte por prazo
FROM (
    SELECT DISTINCT trim(numero_inpi) AS numero_inpi, cnpj_cpf_titular AS cnpj
    FROM inpi_stg_pc_tit
    WHERE cnpj_cpf_titular ~ '^\d{14}$'
      AND coalesce(trim(data_fim_titular), '') = ''
      AND trim(numero_inpi) ~ '^[A-Z0-9]{1,20}$'
) p
LEFT JOIN inpi_stg_pc_bas b ON trim(b.numero_inpi) = p.numero_inpi
LEFT JOIN (
    SELECT numero_inpi,
           max(data) FILTER (WHERE cat = 'G') AS registrado_em,
           (array_agg(cat ORDER BY data DESC NULLS LAST, rpi DESC NULLS LAST) FILTER (WHERE cat IS NOT NULL))[1] AS ultima_cat
    FROM (
        SELECT trim(numero_inpi) AS numero_inpi,
               CASE WHEN data_rpi ~ '^\d{4}-\d{2}-\d{2}$' THEN data_rpi::date END AS data,
               CASE WHEN numero_rpi ~ '^\d{1,9}$' THEN numero_rpi::int END AS rpi,
               CASE
                   WHEN ltrim(trim(numero_despacho), '0') IN ('730', '120', '90', '745') THEN 'G'
                   WHEN ltrim(trim(numero_despacho), '0') IN ('106', '709', '744') THEN 'E'
                   WHEN ltrim(trim(numero_despacho), '0') = '105' THEN 'A'
               END AS cat
        FROM inpi_stg_pc_desp
    ) d
    GROUP BY numero_inpi
) r ON r.numero_inpi = p.numero_inpi
ORDER BY p.numero_inpi, p.cnpj, b.data_deposito;

DROP TABLE inpi_stg_pc_tit, inpi_stg_pc_bas, inpi_stg_pc_desp;
SQL

# ------------------------------------------------------------------- sanidade
contar() { psql_cnpj -tAc "SELECT count(*) FROM inpi_ativos_carga WHERE tipo = '$1'"; }
anterior() { psql_cnpj -tAc "SELECT $1 FROM inpi_ativos_cargas ORDER BY carregado_em DESC LIMIT 1"; }
patentes="$(contar patente)"
desenhos="$(contar desenho)"
programas="$(contar programa)"
rows=$((patentes + desenhos + programas))
log "carga com ${patentes} patentes, ${desenhos} desenhos e ${programas} programas de PJ (anterior: $(anterior linhas))"
[ "$patentes" -ge "$MIN_PATENTES" ] || die "só ${patentes} patentes (mínimo ${MIN_PATENTES}) — tabela em uso mantida"
[ "$desenhos" -ge "$MIN_DESENHOS" ] || die "só ${desenhos} desenhos (mínimo ${MIN_DESENHOS}) — tabela em uso mantida"
[ "$programas" -ge "$MIN_PROGRAMAS" ] || die "só ${programas} programas (mínimo ${MIN_PROGRAMAS}) — tabela em uso mantida"
# Piso de queda por tipo (a queda de um tipo não se esconde no total dos outros).
for tipo in patentes desenhos programas; do
    atual="${!tipo}"
    prev="$(anterior "$tipo")"
    if [ -n "$prev" ] && [ $((atual * 100)) -lt $((prev * MIN_RATIO_PCT)) ]; then
        die "${tipo}: carga nova (${atual}) abaixo de ${MIN_RATIO_PCT}% da anterior (${prev}) — tabela em uso mantida"
    fi
done

log "indexando e trocando pela tabela em uso"
psql_cnpj <<SQL || die "índices/troca da tabela falharam — a anterior segue em uso" 1
SET client_min_messages = warning;
ALTER TABLE inpi_ativos_carga ADD PRIMARY KEY (tipo, numero_inpi, cnpj);
CREATE INDEX inpi_ativos_carga_basico ON inpi_ativos_carga (cnpj_basico);
BEGIN;
DROP TABLE IF EXISTS inpi_ativos;
ALTER TABLE inpi_ativos_carga RENAME TO inpi_ativos;
ALTER INDEX inpi_ativos_carga_pkey RENAME TO inpi_ativos_pkey;
ALTER INDEX inpi_ativos_carga_basico RENAME TO idx_inpi_ativos_basico;
INSERT INTO inpi_ativos_cargas (versao, linhas, patentes, desenhos, programas) VALUES ('$VERSAO', $rows, $patentes, $desenhos, $programas)
    ON CONFLICT (versao) DO UPDATE SET linhas = EXCLUDED.linhas, patentes = EXCLUDED.patentes,
        desenhos = EXCLUDED.desenhos, programas = EXCLUDED.programas, carregado_em = now();
DO \$\$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vigilo_app') THEN
        ALTER TABLE inpi_ativos OWNER TO vigilo_app;
        ALTER TABLE inpi_ativos_cargas OWNER TO vigilo_app;
    END IF;
END
\$\$;
COMMIT;
ANALYZE inpi_ativos;
SQL

log "patentes, desenhos e programas do INPI carregados: ${patentes} + ${desenhos} + ${programas} de pessoa jurídica"
