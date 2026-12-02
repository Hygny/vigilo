#!/usr/bin/env bash
#
# Carrega a Dívida Ativa da União (PGFN, dados abertos) INTEIRA na base desta
# VM — tabela `pgfn_dividas` (devedores pessoa jurídica: o sinal de dívida
# ativa para QUALQUER CNPJ — API OSINT, grafo, dossiê, carteira) e, desde
# 2026-12-02 (Vigilo interno), `pgfn_dividas_pf` (devedores pessoa física: a
# PGFN publica o CPF mascarado — ficam os 6 dígitos do meio + o nome; exibida
# só a quem pode ver dado sensível). As duas são trocadas na mesma transação.
#
# Chamado toda semana pelo reimport-mensal.sh do VPS via SSH (verbo `pgfn` do
# gateway.sh). A PGFN publica por trimestre: enquanto o trimestre mais novo do
# CDN já estiver em `pgfn_cargas`, a chamada é um no-op de segundos.
#
# Fluxo: detecta o trimestre → baixa os 3 zips → pgfn_carga.py (streaming: PJ
# no stdout, PF num CSV à parte) → COPY nas tabelas de CARGA → sanidade (pisos
# de PJ e de PF) → índices → troca atômica das duas → registra em
# `pgfn_cargas`. As tabelas em uso só saem depois que as novas estão prontas:
# falha no meio deixa a carga anterior servindo.
#
# Uso: pgfn.sh [TRIMESTRE|latest] [--force]
#   pgfn.sh                      # trimestre mais novo; no-op se já carregado
#   pgfn.sh 2026_trimestre_03    # trimestre fixo
#   pgfn.sh latest --force       # recarrega mesmo se já carregado
#
# "Já carregado" = é o trimestre EM USO (a última troca). Trimestre fixo pode
# ser mais antigo que o em uso (decisão do operador); o automático, nunca.
#
# Saída 3 = sem espaço em /data; 5 = CDN só mostra trimestre mais antigo que o
# em uso.
set -euo pipefail

DIR="$(dirname "$(dirname "$(readlink -f "$0")")")"
BASE_URL="${PGFN_BASE_URL:-https://dadosabertos.pgfn.gov.br}"
WORK_ROOT="${PGFN_WORK_ROOT:-/data/pgfn}"
# Banco/contêiner/trava (os testes apontam para um banco descartável).
PG_CONTAINER="${CNPJ_PG_CONTAINER:-cnpj-postgres}"
PG_DB="${PGFN_DB:-cnpj}"
LOCK="${PGFN_LOCK:-/tmp/cnpj-pgfn.lock}"
# Folga para o pico da carga, medido na 1ª carga com PF (2026-12-02,
# 2026_trimestre_03): 19,1 GB — zips (1,5 GB) + pf.csv (4,0 GB, apagado depois
# do COPY) + as tabelas novas de PJ (7,3 GB) e PF (5,5 GB) coexistindo com as
# antigas. Com 35 GB, sobram ≥ 15 GB no fundo do pico. Só vale quando há
# trimestre novo (o no-op sai antes desta checagem).
MIN_FREE_GB="${PGFN_MIN_FREE_GB:-35}"
# Sanidade: uma carga com bem menos linhas que a anterior (ou quase vazia) é
# layout quebrado/download truncado — não troca.
MIN_ROWS="${PGFN_MIN_ROWS:-1000000}"
MIN_RATIO_PCT="${PGFN_MIN_RATIO_PCT:-50}"
# Pessoa física (Vigilo interno, desde 2026-12-02): CPF mascarado — 6 dígitos do
# meio + nome — em pgfn_dividas_pf, trocada junto com a de PJ. 1ª carga
# (2026_trimestre_03): 19,9 M inscrições de 7,1 M pessoas; o piso absoluto pega
# layout quebrado/arquivo truncado, a queda de 50% vale como na PJ.
MIN_ROWS_PF="${PGFN_MIN_ROWS_PF:-5000000}"

QUARTER="${1:-latest}"
FORCE=0
[ "${2:-}" = --force ] && FORCE=1

log() { echo "==> [$(date -Is)] $*"; }
die() { echo "!! [$(date -Is)] $*" >&2; exit "${2:-1}"; }

psql_cnpj() { docker exec -i "$PG_CONTAINER" psql -U cnpj -d "$PG_DB" -X -q -v ON_ERROR_STOP=1 "$@"; }

exec 9>"$LOCK"
flock -n 9 || { log "outra carga da PGFN já em andamento — saindo"; exit 0; }

psql_cnpj -c "CREATE TABLE IF NOT EXISTS pgfn_cargas (
    trimestre varchar(20) PRIMARY KEY,
    inscricoes bigint NOT NULL,
    carregado_em timestamptz NOT NULL DEFAULT now()
)"
psql_cnpj -c "SET client_min_messages = warning; ALTER TABLE pgfn_cargas ADD COLUMN IF NOT EXISTS inscricoes_pf bigint"

# Tabelas de carga que sobraram de uma rodada que morreu sem passar pelo trap
# (SIGKILL, reboot): ~7 GB que não podem contar contra a checagem de espaço.
psql_cnpj -c "DROP TABLE IF EXISTS pgfn_dividas_carga, pgfn_dividas_pf_carga" 2>/dev/null

# Falhou depois de criar a tabela de carga (sanidade, layout, COPY): solta o
# espaço na hora — os zips ficam para a próxima tentativa não baixar de novo.
CARGA_CRIADA=0
limpar_carga() {
    local rc=$?
    if [ "$rc" != 0 ] && [ "$CARGA_CRIADA" = 1 ]; then
        psql_cnpj -c "DROP TABLE IF EXISTS pgfn_dividas_carga, pgfn_dividas_pf_carga" >/dev/null 2>&1 || true
    fi
    rm -f "${WORK:-/nonexistent}/pf.csv"
    exit "$rc"
}
trap limpar_carga EXIT

# tipo interno -> nome(s) do arquivo no CDN, o 1º publicado vale. Em out/2026 a
# PGFN renomeou o não-previdenciário para "Sistema_SIDA" (mesmo layout) — o nome
# antigo dava 404 e a detecção caía no trimestre anterior.
declare -A SISTEMA=(
    [nao-previdenciario]="Dados_abertos_Sistema_SIDA Dados_abertos_Nao_Previdenciario"
    [previdenciario]=Dados_abertos_Previdenciario
    [fgts]=Dados_abertos_FGTS
)

# URL do arquivo de um tipo num trimestre (vazio = não publicado).
arquivo_url() {
    local nome
    for nome in ${SISTEMA[$2]}; do
        if curl -fsIL --max-time 60 "$BASE_URL/$1/$nome.zip" >/dev/null 2>&1; then
            echo "$BASE_URL/$1/$nome.zip"
            return
        fi
    done
}

# Um trimestre só está "pronto" quando o não-previdenciário (o maior, último a
# subir) já foi publicado.
quarter_exists() { [ -n "$(arquivo_url "$1" nao-previdenciario)" ]; }

# Trimestre EM USO = o da última troca (é o que o app mostra como referência).
EM_USO="$(psql_cnpj -tAc "SELECT trimestre FROM pgfn_cargas ORDER BY carregado_em DESC LIMIT 1")"

if [ "$QUARTER" = latest ]; then
    Y="$(date +%Y)"
    QUARTER=""
    for y in "$Y" "$((Y - 1))"; do
        for q in 04 03 02 01; do
            if quarter_exists "${y}_trimestre_${q}"; then QUARTER="${y}_trimestre_${q}"; break 2; fi
        done
    done
    [ -n "$QUARTER" ] || die "nenhum trimestre da PGFN encontrado no CDN"
    # O automático nunca volta no tempo: o CDN "mostrar" um trimestre mais velho
    # que o em uso é arquivo renomeado/fora do ar — falha visível, base intacta.
    if [ -n "$EM_USO" ] && [[ "$QUARTER" < "$EM_USO" ]]; then
        die "CDN da PGFN só mostra ${QUARTER}, mais antigo que o em uso (${EM_USO}) — arquivo renomeado ou fora do ar? Nada trocado" 5
    fi
fi
[[ "$QUARTER" =~ ^[0-9]{4}_trimestre_0[1-4]$ ]] || die "trimestre inválido: $QUARTER"

if [ "$FORCE" = 0 ] && [ "$QUARTER" = "$EM_USO" ]; then
    log "PGFN ${QUARTER} já carregada — nada a fazer"
    exit 0
fi

free_gb="$(df -BG --output=avail /data | tail -1 | tr -dc '0-9')"
[ -n "$free_gb" ] || die "não consegui medir o espaço livre em /data" 3
[ "$free_gb" -ge "$MIN_FREE_GB" ] || die "/data com ${free_gb} GB livres (mínimo ${MIN_FREE_GB}) — carga da PGFN abortada" 3

WORK="$WORK_ROOT/$QUARTER"
mkdir -p "$WORK" || die "não consegui criar $WORK (a pasta /data/pgfn do ubuntu vem do provisionar-vm.sh)"
log "PGFN ${QUARTER}: baixando os zips em ${WORK}"
ARGS=()
for tipo in nao-previdenciario previdenciario fgts; do
    f="$WORK/$tipo.zip"
    if [ ! -s "$f" ]; then
        url="$(arquivo_url "$QUARTER" "$tipo")"
        [ -n "$url" ] || die "PGFN ${QUARTER}: arquivo ${tipo} não publicado no CDN (${SISTEMA[$tipo]})"
        curl -fL --retry 3 --retry-delay 30 --max-time 3600 -sS -o "$f.part" "$url"
        mv "$f.part" "$f"
    fi
    ARGS+=("$tipo=$f")
done

log "carregando nas tabelas de carga (pessoa jurídica e pessoa física)"
CARGA_CRIADA=1
psql_cnpj <<'SQL'
DROP TABLE IF EXISTS pgfn_dividas_carga, pgfn_dividas_pf_carga;
CREATE TABLE pgfn_dividas_pf_carga (
    cpf_meio char(6) NOT NULL,
    nome text,
    nome_norm text,
    uf varchar(2),
    tipo varchar(20) NOT NULL,
    tipo_devedor text,
    numero_inscricao text,
    tipo_situacao text,
    situacao text,
    receita text,
    data_inscricao date,
    ajuizado boolean NOT NULL,
    valor numeric(16, 2)
);
CREATE TABLE pgfn_dividas_carga (
    cnpj varchar(14) NOT NULL,
    cnpj_basico varchar(8) NOT NULL,
    tipo varchar(20) NOT NULL,
    tipo_devedor text,
    numero_inscricao text,
    tipo_situacao text,
    situacao text,
    receita text,
    data_inscricao date,
    ajuizado boolean NOT NULL,
    valor numeric(16, 2)
);
SQL
python3 "$DIR/bin/pgfn_carga.py" --pf "$WORK/pf.csv" "${ARGS[@]}" \
    | psql_cnpj -c "\copy pgfn_dividas_carga FROM STDIN WITH (FORMAT csv)"
psql_cnpj -c "\copy pgfn_dividas_pf_carga FROM STDIN WITH (FORMAT csv)" < "$WORK/pf.csv"
rm -f "$WORK/pf.csv"

rows="$(psql_cnpj -tAc "SELECT count(*) FROM pgfn_dividas_carga")"
rows_pf="$(psql_cnpj -tAc "SELECT count(*) FROM pgfn_dividas_pf_carga")"
prev="$(psql_cnpj -tAc "SELECT inscricoes FROM pgfn_cargas ORDER BY carregado_em DESC LIMIT 1")"
prev_pf="$(psql_cnpj -tAc "SELECT inscricoes_pf FROM pgfn_cargas ORDER BY carregado_em DESC LIMIT 1")"
log "carga com ${rows} inscrições de PJ (anterior: ${prev:-nenhuma}) e ${rows_pf} de PF (anterior: ${prev_pf:-nenhuma})"
[ "$rows" -ge "$MIN_ROWS" ] || die "só ${rows} linhas (mínimo ${MIN_ROWS}) — tabela em uso mantida"
if [ -n "$prev" ] && [ $((rows * 100)) -lt $((prev * MIN_RATIO_PCT)) ]; then
    die "carga nova (${rows}) abaixo de ${MIN_RATIO_PCT}% da anterior (${prev}) — tabela em uso mantida"
fi
[ "$rows_pf" -ge "$MIN_ROWS_PF" ] || die "só ${rows_pf} inscrições de PF (mínimo ${MIN_ROWS_PF}) — tabelas em uso mantidas"
if [ -n "$prev_pf" ] && [ $((rows_pf * 100)) -lt $((prev_pf * MIN_RATIO_PCT)) ]; then
    die "PF: carga nova (${rows_pf}) abaixo de ${MIN_RATIO_PCT}% da anterior (${prev_pf}) — tabelas em uso mantidas"
fi

log "indexando e trocando pela tabela em uso"
# Índice coberto: o resumo por empresa (contagem/soma/ajuizadas) sai só do índice.
psql_cnpj <<SQL
SET client_min_messages = warning;
CREATE INDEX pgfn_dividas_carga_basico ON pgfn_dividas_carga (cnpj_basico) INCLUDE (valor, ajuizado);
CREATE INDEX pgfn_dividas_pf_carga_pessoa ON pgfn_dividas_pf_carga (cpf_meio, nome_norm) INCLUDE (valor, ajuizado);
BEGIN;
DROP TABLE IF EXISTS pgfn_dividas;
ALTER TABLE pgfn_dividas_carga RENAME TO pgfn_dividas;
ALTER INDEX pgfn_dividas_carga_basico RENAME TO idx_pgfn_dividas_basico;
DROP TABLE IF EXISTS pgfn_dividas_pf;
ALTER TABLE pgfn_dividas_pf_carga RENAME TO pgfn_dividas_pf;
ALTER INDEX pgfn_dividas_pf_carga_pessoa RENAME TO idx_pgfn_dividas_pf_pessoa;
INSERT INTO pgfn_cargas (trimestre, inscricoes, inscricoes_pf) VALUES ('$QUARTER', $rows, $rows_pf)
    ON CONFLICT (trimestre) DO UPDATE SET inscricoes = EXCLUDED.inscricoes, inscricoes_pf = EXCLUDED.inscricoes_pf, carregado_em = now();
-- O app lê com o papel vigilo_app (dono das tabelas — ver papel-app.sh). Na
-- mesma transação, para a tabela nova nunca ficar ilegível para o app.
DO \$\$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vigilo_app') THEN
        ALTER TABLE pgfn_dividas OWNER TO vigilo_app;
        ALTER TABLE pgfn_dividas_pf OWNER TO vigilo_app;
        ALTER TABLE pgfn_cargas OWNER TO vigilo_app;
    END IF;
END
\$\$;
COMMIT;
ANALYZE pgfn_dividas;
ANALYZE pgfn_dividas_pf;
SQL

# Os zips só servem para esta carga (a próxima baixa de novo): libera o disco.
find "$WORK_ROOT" -mindepth 1 -maxdepth 1 -exec rm -rf {} +
log "PGFN ${QUARTER} carregada: ${rows} inscrições de pessoa jurídica e ${rows_pf} de pessoa física"
