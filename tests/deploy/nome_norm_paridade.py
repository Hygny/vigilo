"""Confere o nome_norm do pgfn_carga.py contra a fixture gerada do PHP.

A fixture (tests/deploy/fixtures/nome_norm.json) traz o NomeSocio::norm de cada
entrada; o NomeNormParidadeTest (Pest) garante que o PHP ainda dá aquilo, e
este script garante que o Python dá o mesmo. Chamado pelo Pest e pelo
tests/deploy/pgfn.test.sh:

    python3 tests/deploy/nome_norm_paridade.py <dir do pgfn_carga.py> <fixture>

Sai 0 com tudo igual; 1 listando as diferenças.
"""
import json
import sys

sys.dont_write_bytecode = True  # nada de __pycache__ ao lado do pgfn_carga.py
sys.path.insert(0, sys.argv[1])
from pgfn_carga import nome_norm  # noqa: E402

casos = json.load(open(sys.argv[2], encoding="utf-8"))
ruins = [(c["in"], c["out"], nome_norm(c["in"])) for c in casos if nome_norm(c["in"]) != c["out"]]
for entrada, esperado, obtido in ruins[:20]:
    print(f"entrada={ascii(entrada)} php={ascii(esperado)} python={ascii(obtido)}")
print(f"{len(casos)} casos, {len(ruins)} diferentes")
sys.exit(1 if ruins or not casos else 0)
