#!/usr/bin/env bash
#
# Testes do deploy/cnpj-db/bin/pgfn.sh + pgfn_carga.py num Postgres DE VERDADE,
# com os zips da PGFN trocados por fixtures locais (file://) e um banco
# descartável (vigilo_pgfn_teste) — nada encosta na tabela em uso. Cobre a carga
# de PJ (cobre o DT-26) e a de pessoa física (CPF mascarado: 6 dígitos do meio +
# nome), a paridade do nome normalizado com o app (NomeSocio::norm), o no-op do
# trimestre já carregado, os pisos de PJ e de PF, linhas tortas, o layout
# quebrado e a limpeza depois de uma falha.
#
# Rodar na VM da base (usa o contêiner do Postgres e python3):
#   bash tests/deploy/pgfn.test.sh
set -uo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
SCRIPT="$HERE/../../deploy/cnpj-db/bin/pgfn.sh"
CONTAINER="${CNPJ_PG_CONTAINER:-cnpj-postgres}"
DB=vigilo_pgfn_teste
TRI=2026_trimestre_03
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
ok_se() { # ok_se <descrição> <comando…>: passa se o comando sai 0
    local desc="$1"
    shift
    if "$@"; then
        echo "  ok   $desc"
    else
        echo "  FAIL $desc"
        sed 's/^/       /' "$T/saida" 2>/dev/null | tail -5
        FAILS=$((FAILS + 1))
    fi
}
rodar() { # rodar [--force]   (MIN_ROWS_T troca o piso de PJ)
    PGFN_BASE_URL="file://$T/cdn" PGFN_WORK_ROOT="$T/work" PGFN_DB="$DB" PGFN_LOCK="$T/lock" CNPJ_PG_CONTAINER="$CONTAINER" \
        PGFN_MIN_FREE_GB=0 PGFN_MIN_ROWS="${MIN_ROWS_T:-1}" PGFN_MIN_ROWS_PF=1 \
        bash "$SCRIPT" "$TRI" "$@" >"$T/saida" 2>&1
    echo $? >"$T/rc"
}
# Falhou e deixou tudo como estava: saída 1, as duas tabelas com as contagens
# em uso, nenhuma tabela de carga sobrando e o pf.csv apagado.
falhou_intacto() { # falhou_intacto <descrição> <PJ> <PF>
    check "$1: sai 1 e mantém as tabelas" "1|$2|$3" \
        "SELECT $(cat "$T/rc") || '|' || (SELECT count(*) FROM pgfn_dividas) || '|' || (SELECT count(*) FROM pgfn_dividas_pf)"
    check "$1: nenhuma tabela de carga sobrando" "0" "SELECT count(*) FROM pg_tables WHERE tablename LIKE 'pgfn_%_carga'"
    ok_se "$1: pf.csv apagado" test ! -e "$T/work/$TRI/pf.csv"
}
mensagem() { # mensagem <descrição> <trecho esperado na saída>
    if grep -qF -- "$2" "$T/saida"; then
        echo "  ok   $1"
    else
        echo "  FAIL $1 (esperava: $2)"
        sed 's/^/       /' "$T/saida" | tail -5
        FAILS=$((FAILS + 1))
    fi
}

CAB='CPF_CNPJ;TIPO_PESSOA;TIPO_DEVEDOR;NOME_DEVEDOR;UF_DEVEDOR;UNIDADE_RESPONSAVEL;ENTIDADE_RESPONSAVEL;UNIDADE_INSCRICAO;NUMERO_INSCRICAO;TIPO_SITUACAO_INSCRICAO;SITUACAO_INSCRICAO;RECEITA_PRINCIPAL;DATA_INSCRICAO;INDICADOR_AJUIZADO;VALOR_CONSOLIDADO'

# zip <arquivo.zip> <linhas…>: um CSV Latin-1 dentro, como a PGFN publica.
zip_pgfn() {
    local destino="$1"
    shift
    python3 - "$destino" "$CAB" "$@" <<'PY'
import sys, zipfile
destino, cab, *linhas = sys.argv[1:]
conteudo = (cab + "\n" + "\n".join(linhas) + "\n").encode("latin-1")
with zipfile.ZipFile(destino, "w") as z:
    z.writestr("arquivo_lai_1.csv", conteudo)
PY
}

# Linhas de PJ do SIDA (o teste do piso de PJ esvazia).
SIDA_PJ=(
    '11.222.333/0001-81;Pessoa jurídica;PRINCIPAL;PADARIA AURORA LTDA;SP;U;E;U;1001;Em cobrança;Ativa em cobrança;IRPJ;01/03/2020;SIM;1000.50'
    '44.555.666/0001-00;Pessoa jurídica;PRINCIPAL;OUTRA LTDA;RJ;U;E;U;1002;Em cobrança;Ativa em cobrança;IRPJ;01/03/2021;NAO;10'
)
montar_cdn() { # montar_cdn <linhas PF do SIDA…>
    # Depois de uma falha o pgfn.sh guarda os zips (a próxima tentativa não
    # baixa de novo): sem limpar, o cenário seguinte rodaria com os zips velhos.
    rm -rf "$T/cdn" "$T/work"
    mkdir -p "$T/cdn/$TRI"
    zip_pgfn "$T/cdn/$TRI/Dados_abertos_Sistema_SIDA.zip" "${SIDA_PJ[@]}" "$@"
    zip_pgfn "$T/cdn/$TRI/Dados_abertos_Previdenciario.zip" \
        '11.222.333/0001-81;Pessoa jurídica;Principal;PADARIA AURORA LTDA;SP;U;E;U;2001;Em cobrança;Ativa;Contribuição;10/05/2021;NAO;500'
    zip_pgfn "$T/cdn/$TRI/Dados_abertos_FGTS.zip" \
        'XXX111.222XX;Pessoa física;PRINCIPAL;MARIA SOUZA;MG;U;E;U;3001;Em cobrança;Ativa;FGTS;01/01/2022;NAO;250'
}
PF_OK=(
    'XXX982.247XX;Pessoa física;CORRESPONSAVEL;José  da Silva;SP;U;E;U;1003;Em cobrança;Ativa em cobrança;IRPF;15/06/2019;SIM;3500.75'
    'XXX982.247XX;Pessoa física;PRINCIPAL;JOSE DA SILVA;SP;U;E;U;1004;Em cobrança;Ativa em cobrança;IRPF;15/06/2020;NAO;100'
    'XXX12.3XX;Pessoa física;PRINCIPAL;MASCARA TORTA;SP;U;E;U;1005;Em cobrança;Ativa;IRPF;15/06/2020;NAO;1'
    '529.982.247-25;Pessoa física;PRINCIPAL;CPF SEM MASCARA;SP;U;E;U;1006;Em cobrança;Ativa;IRPF;15/06/2020;NAO;2'
    'XXX333.444XX;Pessoa física;PRINCIPAL;MARIA SANT´ANNA;BA;U;E;U;1007;Em cobrança;Ativa;IRPF;15/06/2020;NAO;1.234,56'
)

docker exec "$CONTAINER" psql -U cnpj -d cnpj -X -q -c "DROP DATABASE IF EXISTS $DB" >/dev/null 2>&1
docker exec "$CONTAINER" psql -U cnpj -d cnpj -X -q -c "CREATE DATABASE $DB" >/dev/null || { echo "não consegui criar $DB"; exit 1; }

echo "nome normalizado (Python × PHP)"
ok_se "pgfn_carga.nome_norm = NomeSocio::norm em toda a fixture (todo byte Latin-1)" \
    python3 -I "$HERE/nome_norm_paridade.py" "$HERE/../../deploy/cnpj-db/bin" "$HERE/fixtures/nome_norm.json"

echo "pgfn.sh"
montar_cdn "${PF_OK[@]}"
rodar
check "1ª carga termina bem" "0" "SELECT $(cat "$T/rc")"
[ "$(cat "$T/rc")" = 0 ] || cat "$T/saida"
check "PJ: 3 inscrições (SIDA + previdenciário; nenhuma PF)" "3" "SELECT count(*) FROM pgfn_dividas"
check "PJ: valor e ajuizado" "1000.50|true" "SELECT valor || '|' || ajuizado FROM pgfn_dividas WHERE numero_inscricao = '1001'"
check "PF: só as máscaras válidas (6 dígitos do meio + nome)" "4" "SELECT count(*) FROM pgfn_dividas_pf"
check "PF: meio, nome normalizado, devedor e valor" "982247|JOSE DA SILVA|CORRESPONSAVEL|true|3500.75" \
    "SELECT cpf_meio || '|' || nome_norm || '|' || tipo_devedor || '|' || ajuizado || '|' || valor FROM pgfn_dividas_pf WHERE numero_inscricao = '1003'"
check "PF: nome original preservado" "José  da Silva" "SELECT nome FROM pgfn_dividas_pf WHERE numero_inscricao = '1003'"
check "PF: mesma pessoa em duas grafias cai na mesma chave" "2" "SELECT count(*) FROM pgfn_dividas_pf WHERE cpf_meio = '982247' AND nome_norm = 'JOSE DA SILVA'"
check "PF: acento agudo solto some como no app (SANT´ANNA → SANTANNA)" "MARIA SANTANNA" "SELECT nome_norm FROM pgfn_dividas_pf WHERE numero_inscricao = '1007'"
check "PF: valor em formato pt-BR (1.234,56)" "1234.56" "SELECT valor FROM pgfn_dividas_pf WHERE numero_inscricao = '1007'"
check "PF: FGTS também entra" "fgts|111222" "SELECT tipo || '|' || cpf_meio FROM pgfn_dividas_pf WHERE numero_inscricao = '3001'"
check "CPF sem máscara (11 dígitos) não entra em tabela nenhuma" "0|0" \
    "SELECT (SELECT count(*) FROM pgfn_dividas_pf WHERE numero_inscricao = '1006') || '|' || (SELECT count(*) FROM pgfn_dividas WHERE numero_inscricao = '1006')"
check "PF: nada do CPF além do meio" "0" "SELECT count(*) FROM information_schema.columns WHERE table_name = 'pgfn_dividas_pf' AND column_name IN ('cpf', 'cpf_cnpj', 'documento')"
check "PF: índice coberto (meio + nome) para o app" "1" \
    "SELECT count(*) FROM pg_indexes WHERE tablename = 'pgfn_dividas_pf' AND indexname = 'idx_pgfn_dividas_pf_pessoa' AND indexdef LIKE '%(cpf_meio, nome_norm) INCLUDE (valor, ajuizado)'"
if [ "$(q "SELECT count(*) FROM pg_roles WHERE rolname = 'vigilo_app'")" = 1 ]; then
    check "dono das tabelas é o vigilo_app (o app lê com ele)" "vigilo_app|vigilo_app|vigilo_app" \
        "SELECT string_agg(tableowner, '|' ORDER BY tablename) FROM pg_tables WHERE tablename IN ('pgfn_dividas', 'pgfn_dividas_pf', 'pgfn_cargas')"
else
    echo "  --   papel vigilo_app inexistente neste Postgres: dono das tabelas não conferido"
fi
check "contagens registradas" "3|4" "SELECT inscricoes || '|' || inscricoes_pf FROM pgfn_cargas"
check "sem tabela de carga sobrando" "0" "SELECT count(*) FROM pg_tables WHERE tablename LIKE 'pgfn_%_carga'"
ok_se "pf.csv apagado depois da carga" test ! -e "$T/work/$TRI/pf.csv"

rodar
check "trimestre já carregado = no-op" "0|1" "SELECT $(cat "$T/rc") || '|' || $(grep -c 'nada a fazer' "$T/saida")"

# Queda de PF (4 → 1): o piso vale para a PF também e as duas tabelas ficam.
montar_cdn
rodar --force
falhou_intacto "queda de PF" 3 4
mensagem "mensagem do piso de PF" "PF: carga nova (1) abaixo de 50% da anterior (4)"

# Queda de PJ (3 → 1): o piso proporcional de PJ.
SIDA_PJ=()
montar_cdn "${PF_OK[@]}"
rodar --force
falhou_intacto "queda de PJ" 3 4
mensagem "mensagem do piso proporcional de PJ" "carga nova (1) abaixo de 50% da anterior (3)"

# Piso absoluto de PJ (o de produção é 1 milhão).
SIDA_PJ=(
    '11.222.333/0001-81;Pessoa jurídica;PRINCIPAL;PADARIA AURORA LTDA;SP;U;E;U;1001;Em cobrança;Ativa em cobrança;IRPJ;01/03/2020;SIM;1000.50'
    '44.555.666/0001-00;Pessoa jurídica;PRINCIPAL;OUTRA LTDA;RJ;U;E;U;1002;Em cobrança;Ativa em cobrança;IRPJ;01/03/2021;NAO;10'
)
montar_cdn "${PF_OK[@]}"
MIN_ROWS_T=100 rodar --force
falhou_intacto "piso absoluto de PJ" 3 4
mensagem "mensagem do piso absoluto de PJ" "só 3 linhas (mínimo 100)"

# Linha torta (nº de colunas ≠ cabeçalho) acima da tolerância: aborta antes de trocar.
montar_cdn "${PF_OK[@]}" 'XXX555.666XX;Pessoa física;PRINCIPAL;COLUNA A MENOS;SP;U;E;U;1008;Em cobrança;Ativa;IRPF;15/06/2020;NAO'
rodar --force
falhou_intacto "linhas tortas demais" 3 4
mensagem "mensagem das linhas tortas" "linhas tortas — layout mudou?"

# Layout novo (coluna obrigatória sumiu): falha alta, nada trocado.
CAB="${CAB/INDICADOR_AJUIZADO/AJUIZADO}"
montar_cdn 'XXX982.247XX;Pessoa física;PRINCIPAL;JOSE DA SILVA;SP;U;E;U;1004;Em cobrança;Ativa;IRPF;15/06/2020;NAO;100'
rodar --force
falhou_intacto "layout novo" 3 4
mensagem "mensagem do layout novo" "coluna ausente no cabeçalho"

if [ "$FAILS" -gt 0 ]; then
    echo "$FAILS teste(s) falharam"
    exit 1
fi
echo "todos os testes passaram"
