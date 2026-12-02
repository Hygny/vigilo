#!/usr/bin/env python3
"""Converte os ZIPs da Dívida Ativa da União (PGFN) em CSVs prontos para COPY.

Lê cada CSV de dentro dos zips em STREAMING (stdlib zipfile — nada é
descompactado em disco; o "Não Previdenciário" tem ~10 GB aberto) e escreve:

- no stdout, os devedores PESSOA JURÍDICA (documento com 14 dígitos), com as
  colunas da tabela de carga:

    cnpj, cnpj_basico, tipo, tipo_devedor, numero_inscricao, tipo_situacao,
    situacao, receita, data_inscricao (ISO), ajuizado (t/f), valor

- com `--pf <arquivo>`, os devedores PESSOA FÍSICA nesse arquivo (Vigilo
  interno, desde 2026-12-02: exibidos só a quem pode ver dado sensível). A PGFN
  publica o CPF mascarado (`XXX456.789XX`): ficam os 6 dígitos do meio + o nome
  (e o nome normalizado igual ao NomeSocio::norm do app), nunca o CPF inteiro:

    cpf_meio, nome, nome_norm, uf, tipo, tipo_devedor, numero_inscricao,
    tipo_situacao, situacao, receita, data_inscricao (ISO), ajuizado (t/f), valor

Formato do dump (validado no 2026_trimestre_03): Latin-1, `;`, sem aspas, CNPJ
formatado (`10.496.760/0001-95`), data dd/mm/aaaa, valor com ponto decimal,
INDICADOR_AJUIZADO SIM/NAO, vários CSVs (um por UF/lote) dentro de cada zip.

Uso:
    pgfn_carga.py [--pf pf.csv] <tipo>=<zip> [<tipo>=<zip> ...] > carga.csv

A contagem por tipo vai para o stderr. Sai != 0 em qualquer erro (cabeçalho
diferente do esperado, zip corrompido, linhas tortas demais) — o chamador NÃO
troca a tabela com dado parcial.
"""
from __future__ import annotations

import csv
import io
import re
import sys
import unicodedata
import zipfile

# Colunas que usamos → nomes EXATOS aceitos no cabeçalho (o 1º presente vale).
# Layout mudou = falha alta, em vez de carregar valor da coluna errada. O
# previdenciário chama a receita de TIPO_CREDITO; os outros, RECEITA_PRINCIPAL.
REQUIRED = {
    "documento": ("CPF_CNPJ",),
    "tipo_devedor": ("TIPO_DEVEDOR",),
    "numero": ("NUMERO_INSCRICAO",),
    "tipo_situacao": ("TIPO_SITUACAO_INSCRICAO",),
    "situacao": ("SITUACAO_INSCRICAO",),
    "receita": ("RECEITA_PRINCIPAL", "TIPO_CREDITO"),
    "data": ("DATA_INSCRICAO",),
    "ajuizado": ("INDICADOR_AJUIZADO",),
    "valor": ("VALOR_CONSOLIDADO",),
}

# Só para a saída de pessoa física (opcionais: ausentes = vazio).
OPCIONAIS = {
    "nome": ("NOME_DEVEDOR",),
    "uf": ("UF_DEVEDOR",),
}

# Tolerância a linha torta (nº de colunas ≠ cabeçalho): acima disto, aborta.
MAX_BAD_RATIO = 0.001

_NON_DIGITS = re.compile(r"\D")
_DATE = re.compile(r"^(\d{2})/(\d{2})/(\d{4})$")
# CPF mascarado da PGFN (XXX456.789XX) e variações com * — os 6 dígitos do meio.
_CPF_MASCARADO = re.compile(r"^[X*]{3}\.?(\d{3})\.?(\d{3})-?[X*]{2}$", re.IGNORECASE)
# Réplica do App\Support\NomeSocio::norm (PHP), que é a chave do cruzamento com
# as outras fontes — qualquer diferença perde o vínculo calado. Lá: trim() →
# preg_replace('/\s+/', ' ') SEM a flag u (só espaço ASCII: NBSP fica) →
# Str::ascii (voku: ´ some, ß vira ss, Æ vira AE, NBSP vira espaço) → maiúsculas.
#
# O dump é Latin-1 (decodificado como tal), então o domínio inteiro é
# U+0000–U+00FF: a tabela abaixo é o Str::ascii de cada caractere desse
# intervalo que ele muda (os 128 não-ASCII e os controles ASCII, que somem ou
# viram espaço), gerada do PHP. O NomeNormParidadeTest (Pest) e o
# tests/deploy/pgfn.test.sh conferem os dois lados contra a mesma fixture,
# tests/deploy/fixtures/nome_norm.json (todo byte Latin-1 em vários contextos).
# Fora do Latin-1 (não acontece com este dump) cai no NFKD.
_TRIM_PHP = " \t\n\r\0\x0b"
_ESPACOS_ASCII = re.compile(r"[ \t\n\r\f\v]+")
_ASCII_LATIN1 = {
    0x00: "", 0x01: "", 0x02: "", 0x03: "", 0x04: "", 0x05: "", 0x06: "", 0x07: "",
    0x08: "", 0x09: " ", 0x0A: " ", 0x0B: "", 0x0C: "", 0x0D: " ", 0x0E: "", 0x0F: "",
    0x11: "", 0x12: "", 0x14: "", 0x15: "", 0x16: "", 0x17: "", 0x18: "", 0x19: "",
    0x1A: "", 0x1B: "", 0x1C: "", 0x1D: "", 0x1E: "", 0x1F: "", 0x7F: "", 0x80: "",
    0x81: "", 0x82: "", 0x83: "", 0x84: "", 0x85: "", 0x86: "", 0x87: "", 0x88: "",
    0x89: "", 0x8A: "", 0x8B: "", 0x8C: "", 0x8D: "", 0x8E: "", 0x8F: "", 0x90: "",
    0x91: "", 0x92: "", 0x93: "", 0x94: "", 0x95: "", 0x96: "", 0x97: "", 0x98: "",
    0x99: "", 0x9A: "", 0x9B: "", 0x9C: "", 0x9D: "", 0x9E: "", 0x9F: "", 0xA0: " ",
    0xA1: "", 0xA2: "c", 0xA3: "PS", 0xA4: "$?", 0xA5: "YEN", 0xA6: "", 0xA7: "", 0xA8: "",
    0xA9: "", 0xAA: "a", 0xAB: "<<", 0xAC: "", 0xAD: "", 0xAE: "", 0xAF: "", 0xB0: "",
    0xB1: "", 0xB2: "2", 0xB3: "3", 0xB4: "", 0xB5: "", 0xB6: "", 0xB7: "", 0xB8: "",
    0xB9: "1", 0xBA: "o", 0xBB: ">>", 0xBC: "", 0xBD: "", 0xBE: "", 0xBF: "", 0xC0: "A",
    0xC1: "A", 0xC2: "A", 0xC3: "A", 0xC4: "A", 0xC5: "A", 0xC6: "AE", 0xC7: "C", 0xC8: "E",
    0xC9: "E", 0xCA: "E", 0xCB: "E", 0xCC: "I", 0xCD: "I", 0xCE: "I", 0xCF: "I", 0xD0: "D",
    0xD1: "N", 0xD2: "O", 0xD3: "O", 0xD4: "O", 0xD5: "O", 0xD6: "O", 0xD7: "", 0xD8: "O",
    0xD9: "U", 0xDA: "U", 0xDB: "U", 0xDC: "U", 0xDD: "Y", 0xDE: "TH", 0xDF: "ss", 0xE0: "a",
    0xE1: "a", 0xE2: "a", 0xE3: "a", 0xE4: "a", 0xE5: "a", 0xE6: "ae", 0xE7: "c", 0xE8: "e",
    0xE9: "e", 0xEA: "e", 0xEB: "e", 0xEC: "i", 0xED: "i", 0xEE: "i", 0xEF: "i", 0xF0: "d",
    0xF1: "n", 0xF2: "o", 0xF3: "o", 0xF4: "o", 0xF5: "o", 0xF6: "o", 0xF7: "", 0xF8: "o",
    0xF9: "u", 0xFA: "u", 0xFB: "u", 0xFC: "u", 0xFD: "y", 0xFE: "th", 0xFF: "y",
}

_TRADUZ_LATIN1 = str.maketrans(_ASCII_LATIN1)


def nome_norm(nome: str) -> str:
    """Igual ao App\\Support\\NomeSocio::norm, caractere a caractere (ver acima)."""
    colapsado = _ESPACOS_ASCII.sub(" ", nome.strip(_TRIM_PHP))
    ascii_ = colapsado.translate(_TRADUZ_LATIN1)
    if not ascii_.isascii():
        ascii_ = unicodedata.normalize("NFKD", ascii_).encode("ascii", "ignore").decode("ascii")
    return ascii_.upper()


def cpf_meio(doc: str) -> str:
    """Os 6 dígitos do meio do CPF mascarado ("" se o formato não for esse)."""
    match = _CPF_MASCARADO.match(doc.strip())
    return match.group(1) + match.group(2) if match else ""


def parse_valor(raw: str) -> str:
    """Valor em ponto decimal ("5177.43"); com vírgula, trata como pt-BR ("1.234,56")."""
    value = raw.strip()
    if value == "":
        return ""
    if "," in value:
        value = value.replace(".", "").replace(",", ".")
    float(value)  # ValueError → linha torta
    return value


def parse_data(raw: str) -> str:
    match = _DATE.match(raw.strip())
    if not match:
        return ""
    dia, mes, ano = match.groups()
    # O dump usa 01/01/1000 como "sem data".
    if int(ano) < 1900 or not (1 <= int(mes) <= 12 and 1 <= int(dia) <= 31):
        return ""
    return f"{ano}-{mes}-{dia}"


def carregar(tipo: str, zip_path: str, out: csv.writer, pf: csv.writer | None = None) -> tuple[int, int, int, int]:
    """Escreve as linhas PJ (e PF, se pedido) de um zip. Devolve (lidas, PJ, PF, tortas)."""
    lidas = gravadas = pessoas = tortas = 0

    with zipfile.ZipFile(zip_path) as zf:
        members = [n for n in zf.namelist() if n.lower().endswith(".csv")]
        if not members:
            raise ValueError(f"{zip_path}: nenhum .csv dentro do zip")

        for name in members:
            with zf.open(name) as raw:
                stream = io.TextIOWrapper(raw, encoding="latin-1", newline="")
                header = stream.readline().rstrip("\r\n").split(";")
                idx: dict[str, int] = {}
                for campo, nomes in REQUIRED.items():
                    presentes = [n for n in nomes if n in header]
                    if not presentes:
                        raise ValueError(f"{name}: coluna ausente no cabeçalho: {' ou '.join(nomes)}")
                    idx[campo] = header.index(presentes[0])
                for campo, nomes in OPCIONAIS.items():
                    presentes = [n for n in nomes if n in header]
                    idx[campo] = header.index(presentes[0]) if presentes else -1
                width = len(header)

                for line in stream:
                    cols = line.rstrip("\r\n").split(";")
                    lidas += 1

                    if len(cols) != width:
                        tortas += 1
                        continue

                    doc = _NON_DIGITS.sub("", cols[idx["documento"]])
                    if len(doc) != 14:
                        meio = cpf_meio(cols[idx["documento"]]) if pf is not None else ""
                        bruto = cols[idx["nome"]] if idx["nome"] >= 0 else ""
                        nome = bruto.strip()
                        if meio and nome:
                            try:
                                valor_pf = parse_valor(cols[idx["valor"]])
                            except ValueError:
                                tortas += 1
                                continue
                            pf.writerow((
                                meio,
                                nome[:200],
                                nome_norm(bruto)[:200],  # do bruto: o strip() do Python ≠ trim() do PHP
                                cols[idx["uf"]].strip()[:2] if idx["uf"] >= 0 else "",
                                tipo,
                                cols[idx["tipo_devedor"]].strip().upper(),
                                cols[idx["numero"]].strip(),
                                cols[idx["tipo_situacao"]].strip(),
                                cols[idx["situacao"]].strip(),
                                cols[idx["receita"]].strip(),
                                parse_data(cols[idx["data"]]),
                                "t" if cols[idx["ajuizado"]].strip().upper() == "SIM" else "f",
                                valor_pf,
                            ))
                            pessoas += 1
                        continue  # pessoa física (ou documento inválido): fora da saída de PJ

                    try:
                        valor = parse_valor(cols[idx["valor"]])
                    except ValueError:
                        tortas += 1
                        continue

                    out.writerow((
                        doc,
                        doc[:8],
                        tipo,
                        cols[idx["tipo_devedor"]].strip().upper(),  # "Principal" × "PRINCIPAL" entre sistemas
                        cols[idx["numero"]].strip(),
                        cols[idx["tipo_situacao"]].strip(),
                        cols[idx["situacao"]].strip(),
                        cols[idx["receita"]].strip(),
                        parse_data(cols[idx["data"]]),
                        "t" if cols[idx["ajuizado"]].strip().upper() == "SIM" else "f",
                        valor,
                    ))
                    gravadas += 1

    return lidas, gravadas, pessoas, tortas


def main(argv: list[str]) -> int:
    args = argv[1:]
    pf_path = None
    if len(args) >= 2 and args[0] == "--pf":
        pf_path = args[1]
        args = args[2:]
    pares = args
    if not pares or any("=" not in p for p in pares):
        print("uso: pgfn_carga.py [--pf pf.csv] <tipo>=<zip> [<tipo>=<zip> ...]", file=sys.stderr)
        return 2

    out = csv.writer(sys.stdout, lineterminator="\n")
    pf_file = open(pf_path, "w", encoding="utf-8", newline="") if pf_path else None
    pf = csv.writer(pf_file, lineterminator="\n") if pf_file else None

    try:
        return processar(pares, out, pf)
    finally:
        if pf_file:
            pf_file.close()


def processar(pares: list[str], out: csv.writer, pf: csv.writer | None) -> int:
    for par in pares:
        tipo, zip_path = par.split("=", 1)
        try:
            lidas, gravadas, pessoas, tortas = carregar(tipo, zip_path, out, pf)
        except (OSError, ValueError, zipfile.BadZipFile) as exc:
            print(f"!! {tipo}: {exc}", file=sys.stderr)
            return 1

        if lidas == 0:
            print(f"!! {tipo}: zip sem nenhuma linha de dado", file=sys.stderr)
            return 1

        if tortas / lidas > MAX_BAD_RATIO:
            print(f"!! {tipo}: {tortas} de {lidas} linhas tortas — layout mudou?", file=sys.stderr)
            return 1

        extra = f", {pessoas} de PF" if pf is not None else ""
        print(f"{tipo}: {lidas} inscrições lidas, {gravadas} de PJ gravadas{extra}, {tortas} tortas ignoradas", file=sys.stderr)

    sys.stdout.flush()
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
