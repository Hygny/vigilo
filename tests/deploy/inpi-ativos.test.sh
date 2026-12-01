#!/usr/bin/env bash
#
# Testes do deploy/cnpj-db/bin/inpi-ativos.sh num Postgres DE VERDADE, com os
# CSVs do INPI trocados por fixtures locais (file://) e um banco descartável
# (vigilo_inpi_teste) — nada encosta na tabela em uso. Cobre o estado de cada
# sequência de despachos, o prazo de vigência, o filtro PJ/titular atual, o
# no-op de versão e o piso de queda por tipo.
#
# Rodar na VM da base (usa o contêiner do Postgres):
#   bash tests/deploy/inpi-ativos.test.sh
set -uo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
SCRIPT="$HERE/../../deploy/cnpj-db/bin/inpi-ativos.sh"
CONTAINER="${CNPJ_PG_CONTAINER:-cnpj-postgres}"
DB=vigilo_inpi_teste
FAILS=0
T="$(mktemp -d)"
trap 'rm -rf "$T"; docker exec "$CONTAINER" psql -U cnpj -d cnpj -X -q -c "DROP DATABASE IF EXISTS $DB" >/dev/null 2>&1' EXIT

q() { docker exec -i "$CONTAINER" psql -U cnpj -d "$DB" -X -q -At -v ON_ERROR_STOP=1 -c "$1"; }
check() { # check <descrição> <esperado> <sql>
    local got
    got="$(q "$3" 2>&1)"
    if [ "$got" = "$2" ]; then
        echo "  ok   $1"
    else
        echo "  FAIL $1"
        echo "       esperado: $2"
        echo "       obtido:   $got"
        FAILS=$((FAILS + 1))
    fi
}
rodar() { # rodar [args] — o script contra as fixtures e o banco de teste
    INPI_BASE_URL="file://$T/inpi" CNPJ_PG_CONTAINER="$CONTAINER" INPI_ATIVOS_DB="$DB" INPI_ATIVOS_LOCK="$T/lock" \
        INPI_ATIVOS_MIN_FREE_GB=0 INPI_MIN_PATENTES=1 INPI_MIN_DESENHOS=1 INPI_MIN_PROGRAMAS=1 \
        bash "$SCRIPT" "$@" >"$T/saida" 2>&1
    echo $? >"$T/rc"
}

mkdir -p "$T/inpi/patentes" "$T/inpi/desenhos_industriais" "$T/inpi/programas_de_computador"
P="$T/inpi/patentes"
D="$T/inpi/desenhos_industriais"
G="$T/inpi/programas_de_computador"

cat >"$P/PATENTES_DEPOSITANTES.csv" <<'CSV'
codigo_interno,numero_inpi,ordem,pais,estado,depositante,cgccpfdepositante,tipopessoadepositante,data_inicio_depositante,data_fim_depositante
1,PI0000001,1,BR,SP,EMPRESA A,11222333000181,pessoa jurídica,2015-01-01,
2,PI0000002,1,BR,SP,EMPRESA A,11222333000181,pessoa jurídica,2016-01-01,
3,PI0000003,1,BR,SP,EMPRESA A,11222333000181,pessoa jurídica,2016-01-01,
4,PI0000004,1,BR,SP,EMPRESA A,11222333000181,pessoa jurídica,2016-01-01,
5,PI0000005,1,BR,SP,EMPRESA A,11222333000181,pessoa jurídica,2016-01-01,
6,PI0000006,1,BR,SP,EMPRESA A,11222333000181,pessoa jurídica,2000-01-01,
7,MU0000007,1,BR,SP,EMPRESA A,11222333000181,pessoa jurídica,2005-01-01,
8,PI0000008,1,BR,SP,FULANO,***123456**,pessoa física,2016-01-01,
9,PI0000009,1,BR,SP,EMPRESA A,11222333000181,pessoa jurídica,2016-01-01,2020-01-01
9,PI0000009,2,BR,SP,EMPRESA B,44555666000100,pessoa jurídica,2020-01-01,
10,PI0000010,1,BR,SP,EMPRESA A,11222333000181,pessoa jurídica,2016-01-01,
11,PI0000011,1,BR,SP,EMPRESA A,11222333000181,pessoa jurídica,2016-01-01,
CSV
cat >"$P/PATENTES_DADOS_BIBLIOGRAFICOS.csv" <<'CSV'
codigo_interno,numero_inpi,data_deposito,data_protocolo,data_publicacao,numero_pct,numero_wo,data_publicacao_wo,data_entrada_fase_nacional,sigilo
1,PI0000001,2015-01-01,,,,,,,
2,PI0000002,2016-01-01,,,,,,,
3,PI0000003,2016-01-01,,,,,,,
4,PI0000004,2016-01-01,,,,,,,
5,PI0000005,2016-01-01,,,,,,,
6,PI0000006,2000-01-01,,,,,,,
7,MU0000007,2005-01-01,,,,,,,
8,PI0000008,2016-01-01,,,,,,,
9,PI0000009,2016-01-01,,,,,,,
10,PI0000010,2016-01-01,,,,,,,
11,PI0000011,2016-01-01,,,,,,,
CSV
cat >"$P/PATENTES_CONTEUDO.csv" <<'CSV'
codigo_interno,numero_inpi,titulo,resumo
1,PI0000001,"FORNO, ELÉTRICO",um resumo longo
2,PI0000002,MOLDE,
CSV
cat >"$P/PATENTES_DESPACHOS.csv" <<'CSV'
codigo_interno,numero_inpi,numero_rpi,data_rpi,codigo_despacho,complemento_despacho
1,PI0000001,1,2016-06-01,3.1,
1,PI0000001,2,2020-01-01,16.1,
2,PI0000002,1,2017-01-01,3.1,
2,PI0000002,2,2018-01-01,9.2,
2,PI0000002,3,2018-06-01,12.2,
2,PI0000002,4,2019-01-01,111,
3,PI0000003,1,2017-01-01,3.1,
3,PI0000003,2,2018-01-01,11.1,
3,PI0000003,3,2018-03-01,11.13,
4,PI0000004,1,2018-01-01,16.1,
4,PI0000004,2,2020-01-01,21.6,
4,PI0000004,3,2020-06-01,24.4,
5,PI0000005,1,2018-01-01,16.1,
5,PI0000005,2,2021-01-01,24.8,
6,PI0000006,1,2019-06-01,16.1,
7,MU0000007,1,2022-01-01,16.1,
9,PI0000009,1,2017-01-01,16.1,
10,PI0000010,1,2017-01-01,16.1,
10,PI0000010,2,2018-01-01,12.6,
11,PI0000011,1,2017-01-01,16.1,
11,PI0000011,2,2017-06-01,16.4,
CSV

cat >"$D/DI_DEPOSITANTES.csv" <<'CSV'
codigo_interno,numero_inpi,ordem,depositante,cgccpfdepositante,tipopessoadepositante,pais,estado
21,302010000001,1,EMPRESA A,11222333000181,J,BR,SP
22,302015000002,1,EMPRESA A,11222333000181,J,BR,SP
23,302020000003,1,EMPRESA A,11222333000181,J,BR,SP
24,302026000004,1,EMPRESA A,11222333000181,J,BR,SP
25,302020000005,1,FULANO,***455***,J,BR,SP
CSV
cat >"$D/DI_DADOS_BIBLIOGRAFICOS.csv" <<'CSV'
codigo_interno,numero_inpi,data_deposito,data_protocolo,data_publicacao
21,302010000001,03/21/2010,,
22,302015000002,01/10/2015,,
23,302020000003,02/02/2020,,
24,302026000004,06/01/2026,,
25,302020000005,02/02/2020,,
CSV
cat >"$D/DI_CONTEUDO.csv" <<'CSV'
codigo_interno,numero_inpi,titulo
21,302010000001,GARRAFA
CSV
cat >"$D/DI_DESPACHOS.csv" <<'CSV'
codigo_interno,numero_inpi,numero_rpi,data_rpi,codigo_despacho,complemento_despacho
21,302010000001,1,2010-09-01,39,
22,302015000002,1,2024-01-01,158,
22,302015000002,2,2025-06-01,870,
23,302020000003,1,2020-06-01,24,
CSV

cat >"$G/PROG_COMP_TITULAR.csv" <<'CSV'
codigo_interno,numero_inpi,nome_titular,data_inicio_titular,data_fim_titular,cnpj_cpf_titular,pais,estado
31,512020000001,EMPRESA A,2020-01-01,,11222333000181,BR,SP
32,512020000002,EMPRESA A,2020-01-01,,11222333000181,BR,SP
33,512020000003,EMPRESA A,2020-01-01,,11222333000181,BR,SP
34,512026000004,EMPRESA A,2026-01-01,,11222333000181,BR,SP
35,512020000005,FULANO,2020-01-01,,***061***,BR,SP
CSV
cat >"$G/PROG_COMP_DADOS_BASICOS.csv" <<'CSV'
codigo_interno,numero_inpi,data_deposito,titulo_programa
31,512020000001,28/11/2020,Sistema Aurora
32,512020000002,28/11/2020,Outro
33,512020000003,28/11/2020,Terceiro
34,512026000004,10/07/2026,Novo
CSV
cat >"$G/PROG_COMP_DESPACHOS.csv" <<'CSV'
codigo_interno,numero_inpi,numero_rpi,data_rpi,numero_despacho,descricao_despacho,complemento_despacho
31,512020000001,1,2021-01-01,090,Deferimento de pedido de registro de programa de computador.,
32,512020000002,1,2021-01-01,730,"Expedição do Certificado de Registro
",
32,512020000002,2,2022-01-01,709,Renúncia do Registro,
33,512020000003,1,2021-01-01,105,Desistência de pedido de registro de programa de computador homologada.,
CSV

docker exec "$CONTAINER" psql -U cnpj -d cnpj -X -q -c "DROP DATABASE IF EXISTS $DB" >/dev/null 2>&1
docker exec "$CONTAINER" psql -U cnpj -d cnpj -X -q -c "CREATE DATABASE $DB" >/dev/null || { echo "não consegui criar $DB"; exit 1; }

echo "inpi-ativos.sh"
rodar --force
check "1ª carga termina bem" "0" "SELECT $(cat "$T/rc")"
[ "$(cat "$T/rc")" = 0 ] || cat "$T/saida"

estado() { echo "SELECT estado FROM inpi_ativos WHERE numero_inpi = '$1' AND cnpj = '${2:-11222333000181}'"; }
check "patente concedida" "em_vigor" "$(estado PI0000001)"
check "indeferida, recurso negado (111) = arquivada" "arquivado" "$(estado PI0000002)"
check "arquivamento anulado (11.13) = pedido vivo" "pedido" "$(estado PI0000003)"
check "extinta e restaurada (24.4) = em vigor" "em_vigor" "$(estado PI0000004)"
check "extinção definitiva (24.8) = extinta" "extinto" "$(estado PI0000005)"
check "recurso depois da concessão não a desfaz" "em_vigor" "$(estado PI0000010)"
check "concessão anulada (16.4) = pedido" "pedido" "$(estado PI0000011)"
check "prazo: 20 anos do depósito" "2035-01-01" "SELECT prazo_ate FROM inpi_ativos WHERE numero_inpi = 'PI0000001'"
check "prazo: 10 anos da concessão anterior a 12/05/2021 (ADI 5529)" "2029-06-01" "SELECT prazo_ate FROM inpi_ativos WHERE numero_inpi = 'PI0000006'"
check "prazo: modelo de utilidade concedido depois de 2021 = 15 anos do depósito" "2020-01-01|modelo de utilidade" "SELECT prazo_ate || '|' || natureza FROM inpi_ativos WHERE numero_inpi = 'MU0000007'"
check "título com vírgula, sem o resumo" "FORNO, ELÉTRICO" "SELECT titulo FROM inpi_ativos WHERE numero_inpi = 'PI0000001'"
check "só o titular ATUAL (o anterior saiu em 2020)" "44555666000100" "SELECT string_agg(cnpj, ',') FROM inpi_ativos WHERE numero_inpi = 'PI0000009'"
check "pessoa física nunca entra" "0" "SELECT count(*) FROM inpi_ativos WHERE numero_inpi IN ('PI0000008', '302020000005', '512020000005')"
check "desenho: concessão da tabela antiga (39)" "em_vigor|2035-03-21|2010-09-01" "SELECT estado || '|' || prazo_ate || '|' || data_concessao FROM inpi_ativos WHERE numero_inpi = '302010000001'"
check "desenho: concedido e extinto (870)" "extinto" "$(estado 302015000002)"
check "desenho: indeferido (24)" "arquivado" "$(estado 302020000003)"
check "desenho: pedido recente, presunção de 5 anos" "pedido|2031-06-01" "SELECT estado || '|' || prazo_ate FROM inpi_ativos WHERE numero_inpi = '302026000004'"
check "programa: deferido no regime anterior (090)" "em_vigor|Sistema Aurora|2020-11-28" "SELECT estado || '|' || titulo || '|' || data_deposito FROM inpi_ativos WHERE numero_inpi = '512020000001'"
check "programa: renúncia (709) depois do certificado = extinto" "extinto" "$(estado 512020000002)"
check "programa: desistência (105) = arquivado" "arquivado" "$(estado 512020000003)"
check "programa: sem despacho = pedido" "pedido" "$(estado 512026000004)"
check "contagens por tipo registradas" "10|4|4|18" "SELECT patentes || '|' || desenhos || '|' || programas || '|' || linhas FROM inpi_ativos_cargas"
check "staging limpo" "0" "SELECT count(*) FROM pg_tables WHERE tablename LIKE 'inpi_stg_%' OR tablename IN ('inpi_ativos_pj', 'inpi_ativos_carga')"

rodar
check "versão igual = no-op" "0|1" "SELECT $(cat "$T/rc") || '|' || $(grep -c 'nada a fazer' "$T/saida")"

# Queda só nas patentes (10 → 1): o total cairia menos, mas o piso é por tipo.
head -2 "$P/PATENTES_DEPOSITANTES.csv" >"$T/dep" && mv "$T/dep" "$P/PATENTES_DEPOSITANTES.csv"
rodar --force
check "queda de um tipo aborta e mantém a tabela" "1|10" "SELECT $(cat "$T/rc") || '|' || (SELECT count(*) FROM inpi_ativos WHERE tipo = 'patente')"
grep -q "patentes: carga nova (1) abaixo de 80% da anterior (10)" "$T/saida" && echo "  ok   mensagem do piso por tipo" || { echo "  FAIL mensagem do piso por tipo"; cat "$T/saida"; FAILS=$((FAILS + 1)); }

# Layout novo (coluna renomeada): HEADER MATCH aborta em vez de carregar torto.
sed -i '1s/cgccpfdepositante/cpf_cnpj/' "$P/PATENTES_DEPOSITANTES.csv"
rodar --force
check "coluna renomeada aborta (HEADER MATCH)" "1" "SELECT $(cat "$T/rc")"
grep -q "download/COPY de PATENTES_DEPOSITANTES.csv falhou" "$T/saida" && echo "  ok   mensagem do layout novo" || { echo "  FAIL mensagem do layout novo"; cat "$T/saida"; FAILS=$((FAILS + 1)); }

if [ "$FAILS" -gt 0 ]; then
    echo "$FAILS teste(s) falharam"
    exit 1
fi
echo "todos os testes passaram"
