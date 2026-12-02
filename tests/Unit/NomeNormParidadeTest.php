<?php

declare(strict_types=1);

use App\Support\NomeSocio;
use Symfony\Component\Process\Process;

/*
 * O nome normalizado é a chave que cruza a dívida ativa de pessoa física (PGFN,
 * carregada pelo deploy/cnpj-db/bin/pgfn_carga.py) com as fontes do app
 * (NomeSocio::norm). Uma fixture só, gerada do PHP, prende os dois lados:
 * todo byte Latin-1 (o domínio do dump da PGFN) em vários contextos + nomes reais.
 */

const NOME_NORM_FIXTURE = __DIR__.'/../deploy/fixtures/nome_norm.json';

/** @return list<array{in: string, out: string}> */
function nomeNormCasos(): array
{
    /** @var list<array{in: string, out: string}> $casos */
    $casos = json_decode((string) file_get_contents(NOME_NORM_FIXTURE), true, flags: JSON_THROW_ON_ERROR);

    return $casos;
}

/** Um Python 3 de verdade (no Windows, `python3` pode ser o atalho da Microsoft Store). */
function nomeNormPython(): ?string
{
    foreach (['python3', 'python'] as $candidato) {
        $versao = new Process([$candidato, '--version']);
        try {
            $versao->run();
        } catch (Throwable) {
            continue;
        }
        if ($versao->isSuccessful() && str_starts_with(trim($versao->getOutput().$versao->getErrorOutput()), 'Python 3.')) {
            return $candidato;
        }
    }

    return null;
}

it('keeps NomeSocio::norm giving what the shared fixture says (every Latin-1 byte included)', function () {
    $casos = nomeNormCasos();
    expect(count($casos))->toBeGreaterThan(1000);

    foreach ($casos as $caso) {
        expect(NomeSocio::norm($caso['in']))->toBe($caso['out'], 'entrada '.json_encode($caso['in']));
    }

    // Os casos que separavam o Python antigo (NFKD + strip/\s Unicode) do PHP.
    expect(NomeSocio::norm("SANT\u{B4}ANNA"))->toBe('SANTANNA')
        ->and(NomeSocio::norm("STRA\u{DF}E"))->toBe('STRASSE')
        ->and(NomeSocio::norm("\u{A0}ANA\u{A0}"))->toBe(' ANA ');
});

it('gives the same normalized name in the PGFN loader (Python) as in the app', function () {
    $python = nomeNormPython();
    if ($python === null) {
        test()->markTestSkipped('Python 3 indisponível (o tests/deploy/pgfn.test.sh confere na VM).');
    }

    $processo = new Process([
        $python, '-I', __DIR__.'/../deploy/nome_norm_paridade.py',
        __DIR__.'/../../deploy/cnpj-db/bin', NOME_NORM_FIXTURE,
    ]);
    $processo->run();

    expect($processo->getExitCode())->toBe(0, $processo->getOutput().$processo->getErrorOutput())
        ->and($processo->getOutput())->toContain(' 0 diferentes');
});
