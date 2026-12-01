<?php

declare(strict_types=1);

use App\DTO\Contratos\ConvenioPublico;
use App\DTO\Contratos\RecebimentosReport;
use App\DTO\Contratos\RecursoRecebido;
use App\Livewire\Companies\RecuperacaoPagina;
use App\Livewire\Empresas\RecebimentosPublicos as RecebimentosCard;
use App\Models\MonitoredCompany;
use App\Models\Organization;
use App\Models\Portfolio;
use App\Models\User;
use App\Services\Bens\DevedorMonitor;
use App\Services\Contratos\RecebimentosPublicos;
use App\Services\Risco\PortalTransparenciaClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/** Um pagamento como a API devolve (despesas/recursos-recebidos). */
function recursoApi(int $anoMes, string $ug, string $codigoUg, float $valor, string $cnpj = '11.222.333/0001-81'): array
{
    return [
        'anoMes' => $anoMes, 'codigoPessoa' => $cnpj, 'nomePessoa' => 'PADARIA AURORA LTDA', 'tipoPessoa' => 'Entidades Empresariais Privadas',
        'codigoUG' => $codigoUg, 'nomeUG' => $ug, 'codigoOrgao' => '26000', 'nomeOrgao' => 'Universidade Federal X', 'nomeOrgaoSuperior' => 'Ministério da Educação', 'valor' => $valor,
    ];
}

function convenioApi(string $numero, string $cnpj, string $fim, float $liberado): array
{
    return [
        'id' => (int) preg_replace('/\D/', '', $numero), 'dataInicioVigencia' => '2024-01-01', 'dataFinalVigencia' => $fim, 'situacao' => 'EM EXECUÇÃO',
        'valor' => $liberado * 2, 'valorLiberado' => $liberado,
        'convenente' => ['cnpjFormatado' => $cnpj, 'nome' => 'PADARIA AURORA LTDA', 'tipo' => 'Entidades Sem Fins Lucrativos'],
        'orgao' => ['nome' => 'Ministério da Cidadania'],
        'dimConvenio' => ['codigo' => '1', 'numero' => $numero, 'objeto' => 'Oficina de panificação para jovens'],
    ];
}

/**
 * Fake do Portal por recurso: resumo, páginas de pagamentos e de convênios.
 *
 * @param  array<string, mixed>|null  $resumo
 * @param  array<int, list<array<string, mixed>>>  $recursos  página => registros
 * @param  array<int, list<array<string, mixed>>>  $convenios
 */
function fakePortalRecebimentos(?array $resumo, array $recursos = [], array $convenios = [], bool $fora = false): void
{
    // Os stubs do Http::fake se acumulam (o 1º que casa responde): registra uma
    // vez por teste e, nas chamadas seguintes, só troca as respostas.
    app()->instance('portal.recebimentos', compact('resumo', 'recursos', 'convenios', 'fora'));

    if (app()->bound('portal.recebimentos.fake')) {
        return;
    }

    app()->instance('portal.recebimentos.fake', true);

    Http::fake(function (Request $request) {
        ['resumo' => $resumo, 'recursos' => $recursos, 'convenios' => $convenios, 'fora' => $fora] = app('portal.recebimentos');
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
        $pagina = (int) ($q['pagina'] ?? 1);

        return match (true) {
            $fora => Http::response('erro', 500),
            str_contains($request->url(), '/pessoa-juridica') => $resumo === null ? Http::response('', 404) : Http::response($resumo),
            str_contains($request->url(), '/despesas/recursos-recebidos') => Http::response($recursos[$pagina] ?? []),
            str_contains($request->url(), '/convenios') => Http::response($convenios[$pagina] ?? []),
            default => Http::response('', 500),
        };
    });
}

function resumoPortal(bool $despesas = true, bool $convenios = false): array
{
    return [
        'cnpj' => '11.222.333/0001-81', 'razaoSocial' => 'PADARIA AURORA LTDA', 'favorecidoDespesas' => $despesas, 'possuiContratacao' => true,
        'convenios' => $convenios, 'emitiuNFe' => true, 'sancionadoCEIS' => false,
    ];
}

beforeEach(function (): void {
    config()->set('risco.portal.api_key', 'chave-teste');
    Cache::flush();
});

it('lists who paid the company in the last 12 months, by paying unit, revalidating the payee', function () {
    $p1 = array_map(fn (int $i) => recursoApi(202601 + ($i % 9), 'HOSPITAL UNIVERSITARIO', '155001', 1000.0), range(1, 14));
    $p1[] = recursoApi(202605, 'OUTRA UG', '999999', 5000.0, '99.888.777/0001-66'); // outro favorecido: fora
    fakePortalRecebimentos(resumoPortal(), [1 => $p1, 2 => [recursoApi(202611, 'UNIVERSIDADE FEDERAL X', '153079', 20000.5)]]);

    $r = app(RecebimentosPublicos::class)->para('11222333000181');
    $pagadores = $r->pagadores();

    expect($r->disponivel)->toBeTrue()
        ->and($r->recursosTruncados)->toBeFalse()
        ->and($r->totalRecebido())->toBe(34000.5)
        ->and($r->ultimoMes())->toBe(202611)
        ->and($pagadores)->toHaveCount(2)
        ->and($pagadores[0]['ug'])->toBe('UNIVERSIDADE FEDERAL X') // maior total primeiro
        ->and($pagadores[1]['total'])->toBe(14000.0)
        ->and($pagadores[1]['meses'])->toBe(9)
        ->and($r->convenios)->toBeNull(); // o resumo diz que não há convênio: nem consulta

    $hoje = now();
    Http::assertSent(fn (Request $q): bool => str_contains($q->url(), 'recursos-recebidos')
        && str_contains($q->url(), 'codigoFavorecido=11222333000181')
        && str_contains($q->url(), 'mesAnoFim='.urlencode($hoje->format('m/Y')))
        && str_contains($q->url(), 'mesAnoInicio='.urlencode($hoje->copy()->startOfMonth()->subMonths(11)->format('m/Y')))
        && $q->hasHeader('chave-api-dados', 'chave-teste'));
});

it('reads the agreements by the company name and keeps only those of the same CNPJ root', function () {
    fakePortalRecebimentos(resumoPortal(despesas: false, convenios: true), convenios: [1 => [
        convenioApi('900001/2025', '11.222.333/0002-62', '2099-12-31', 50000.0), // filial: mesma empresa
        convenioApi('800001/2020', '11.222.333/0001-81', '2021-12-31', 10000.0),
        convenioApi('700001/2024', '99.888.777/0001-66', '2099-12-31', 999.0), // homônimo: fora
    ]]);

    $r = app(RecebimentosPublicos::class)->para('11222333000181');

    expect(array_map(fn ($c) => $c->numero, $r->convenios ?? []))->toBe(['900001/2025', '800001/2020'])
        ->and($r->conveniosVigentes())->toHaveCount(1)
        ->and($r->recursos)->toBeNull(); // sem despesas a favor: nem consulta

    Http::assertSent(fn (Request $q): bool => str_contains($q->url(), '/convenios') && str_contains(urldecode(str_replace('+', ' ', $q->url())), 'convenente=PADARIA AURORA LTDA'));
    Http::assertNotSent(fn (Request $q): bool => str_contains($q->url(), 'recursos-recebidos'));
});

it('caches a good answer and never says "none" when the Portal is down or not configured', function () {
    fakePortalRecebimentos(resumoPortal(), [1 => [recursoApi(202611, 'UG', '1', 10.0)]]);
    app(RecebimentosPublicos::class)->para('11222333000181');
    app(RecebimentosPublicos::class)->para('11222333000181');
    Http::assertSentCount(2); // resumo + 1 página; a 2ª chamada veio do cache

    Cache::flush();
    fakePortalRecebimentos(null, fora: true);
    $antes = count(Http::recorded());
    $falha = app(RecebimentosPublicos::class)->para('11222333000181');
    expect($falha->disponivel)->toBeFalse();
    app(RecebimentosPublicos::class)->para('11222333000181'); // dentro da janela de falha: não relê
    expect(count(Http::recorded()) - $antes)->toBe(1);

    config()->set('risco.portal.api_key', null);
    app()->forgetInstance(RecebimentosPublicos::class);
    app()->forgetInstance(PortalTransparenciaClient::class);
    expect(app(RecebimentosPublicos::class)->para('11222333000181')->configurado)->toBeFalse();
});

it('shows the paying units, agreements and the Portal link on the recovery tab card', function () {
    fakePortalRecebimentos(resumoPortal(convenios: true), [1 => [recursoApi(202610, 'HOSPITAL UNIVERSITARIO', '155001', 441508.89)]], [1 => [convenioApi('900001/2025', '11.222.333/0001-81', '2099-12-31', 50000.0)]]);
    $user = User::factory()->for(Organization::factory())->create();

    Livewire::actingAs($user)->test(RecebimentosCard::class, ['cnpj' => '11222333000181'])
        ->assertSee('R$ 441.508,89 recebidos de 1 unidade(s) pagadora(s)')
        ->assertSee('HOSPITAL UNIVERSITARIO')
        ->assertSee('1 mês(es) · último 10/2026')
        ->assertSee('emitiu NF-e para órgãos federais')
        ->assertSee('Oficina de panificação para jovens')
        ->assertSee('impenhorável (CPC, art. 833, IX)')
        ->assertSee('https://portaldatransparencia.gov.br/pessoa-juridica/11222333000181', false)
        ->assertDontSee('PADARIA AURORA LTDA'); // o nome do favorecido não vem para a tela

    fakePortalRecebimentos(null, fora: true);
    Cache::flush();
    Livewire::actingAs($user)->test(RecebimentosCard::class, ['cnpj' => '11222333000181'])
        ->assertSee('Portal da Transparência não consultado agora')
        ->assertDontSee('Nenhum pagamento');
});

it('is mounted lazily on the recovery tab and 404s/403s like the other cards', function () {
    $org = Organization::factory()->create();
    $user = User::factory()->for($org)->create();
    $company = MonitoredCompany::factory()->for(Portfolio::factory()->for($org))->create(['cnpj' => '11222333000181']);

    Livewire::actingAs($user)->test(RecuperacaoPagina::class, ['company' => $company])->assertSeeLivewire(RecebimentosCard::class);
    Livewire::actingAs($user)->test(RecebimentosCard::class, ['cnpj' => '11222333000182'])->assertNotFound();
    Livewire::actingAs(User::factory()->create(['organization_id' => null]))->test(RecebimentosCard::class, ['cnpj' => '11222333000181'])->assertForbidden();
});

/** O serviço com outra configuração (é singleton: relê a config). */
function recebimentosCom(array $config): RecebimentosPublicos
{
    foreach ($config as $chave => $valor) {
        config()->set("risco.recebimentos.{$chave}", $valor);
    }
    app()->forgetInstance(RecebimentosPublicos::class);

    return app(RecebimentosPublicos::class);
}

it('marks the list as a floor when it hits the page ceiling, and the debtor monitor does not compare it', function () {
    $cheia = array_map(fn (int $i) => recursoApi(202601 + ($i % 9), 'UG '.$i, (string) (1000 + $i), 10.0), range(1, 15));
    fakePortalRecebimentos(resumoPortal(), [1 => $cheia, 2 => $cheia]);

    $r = recebimentosCom(['max_paginas' => 1])->para('11222333000181');
    expect($r->recursosTruncados)->toBeTrue()->and($r->recursos)->toHaveCount(15);

    $user = User::factory()->for(Organization::factory())->create();
    Livewire::actingAs($user)->test(RecebimentosCard::class, ['cnpj' => '11222333000181'])
        ->assertSee('ao menos R$ 150,00')
        ->assertSee('os valores são um piso')
        ->assertSee('Mostrando 10 de 15 unidades pagadoras');

    $company = MonitoredCompany::factory()->for(Portfolio::factory()->for($user->organization))->create(['cnpj' => '11222333000181']);
    expect(app(DevedorMonitor::class)->consultar($company)->itens[DevedorMonitor::PAGADOR])->toBeNull();
});

it('gives up when the total deadline passes between batches (never a partial list as complete)', function () {
    $cheia = array_map(fn (int $i) => recursoApi(202601, 'UG '.$i, (string) $i, 10.0), range(1, 15));
    fakePortalRecebimentos(resumoPortal(), [1 => $cheia, 2 => $cheia, 3 => []]);

    $r = recebimentosCom(['prazo_segundos' => 0, 'max_paginas' => 5])->para('11222333000181');

    expect($r->disponivel)->toBeFalse();
});

it('treats a summary that is not an object (HTML, a list) as unavailable', function () {
    $resumo = '<html>manutenção</html>';
    Http::fake(['*/pessoa-juridica*' => function () use (&$resumo) {
        return is_string($resumo) ? Http::response($resumo, 200, ['Content-Type' => 'text/html']) : Http::response($resumo);
    }]);
    expect(app(RecebimentosPublicos::class)->para('11222333000181')->disponivel)->toBeFalse();

    Cache::flush();
    $resumo = [['razaoSocial' => 'X']]; // lista em vez de objeto
    expect(app(RecebimentosPublicos::class)->para('11222333000181')->disponivel)->toBeFalse();
});

it('reads the payments anyway when the Portal does not know the CNPJ (no summary)', function () {
    fakePortalRecebimentos(null, [1 => [recursoApi(202611, 'UG', '1', 10.0)]]); // 404 no resumo
    $r = app(RecebimentosPublicos::class)->para('11222333000181');
    expect($r->disponivel)->toBeTrue()->and($r->recursos)->toHaveCount(1)->and($r->convenios)->toBeNull();
});

it('never says "no agreement" when the Portal says there are some but the name search found none', function () {
    fakePortalRecebimentos(resumoPortal(despesas: false, convenios: true), convenios: [1 => [convenioApi('700001/2024', '99.888.777/0001-66', '2099-12-31', 999.0)]]);
    $user = User::factory()->for(Organization::factory())->create();

    Livewire::actingAs($user)->test(RecebimentosCard::class, ['cnpj' => '11222333000181'])
        ->assertSee('O Portal indica convênios desta empresa, mas a busca pelo nome não os localizou')
        ->assertDontSee('Nenhum convênio');
});

it('does not count a rescinded agreement as in force even with a future end date', function () {
    $c = new ConvenioPublico('1', 'Objeto', 'Órgão', 'RESCINDIDO', 10.0, 10.0, '2024-01-01', '2099-12-31');
    $vivo = new ConvenioPublico('2', 'Objeto', 'Órgão', 'EM EXECUÇÃO', 10.0, 10.0, '2024-01-01', '2099-12-31');

    expect($c->vigente())->toBeFalse()->and($vivo->vigente())->toBeTrue();
});

it('does not repeat the body name when it only differs from the paying unit by case or accents', function () {
    $r = new RecebimentosReport('11222333000181', true, true, recursos: [
        new RecursoRecebido(202611, '153079', 'UNIVERSIDADE FEDERAL DO PARANA', '26241', 'Universidade Federal do Paraná', 'Ministério da Educação', 10.0),
        new RecursoRecebido(202611, '155001', 'HOSPITAL UNIVERSITARIO', '26443', 'Ebserh', 'Ministério da Educação', 5.0),
    ]);

    expect(array_column($r->pagadores(), 'orgao'))->toBe([null, 'Ebserh']);
});
