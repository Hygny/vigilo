<?php

declare(strict_types=1);

use App\Jobs\RefreshMonitoredCompanyJob;
use App\Livewire\Empresas\BensRecebiveis;
use App\Livewire\Empresas\ContratosPublicos;
use App\Livewire\Empresas\IndiciosEsvaziamento;
use App\Livewire\Empresas\Perfil;
use App\Livewire\Empresas\PerfilEstrutura;
use App\Livewire\Empresas\Recuperacao;
use App\Livewire\Empresas\RiscoPerfil;
use App\Models\MonitoredCompany;
use App\Models\Organization;
use App\Models\Portfolio;
use App\Models\User;
use App\Support\Cnpj;
use App\Support\PessoaChave;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/** Base CNPJ (sqlite) com o schema que o EmpresaLookup lê + a PADARIA AURORA (MEI-like). */
function seedPerfilBase(bool $comPgfn = true, bool $comHistorico = true, bool $comSimples = true): void
{
    useCnpjSqlite();
    $schema = Schema::connection('cnpj');

    $schema->create('estabelecimentos', function (Blueprint $t): void {
        foreach (['cnpj_basico', 'cnpj_ordem', 'cnpj_dv', 'situacao_cadastral', 'data_situacao_cadastral', 'data_inicio_atividade',
            'nome_fantasia', 'cnae_fiscal_principal', 'tipo_logradouro', 'logradouro', 'numero', 'complemento', 'bairro', 'cep', 'municipio', 'uf'] as $c) {
            $t->string($c)->nullable();
        }
    });
    $schema->create('empresas', function (Blueprint $t): void {
        $t->string('cnpj_basico');
        $t->string('razao_social')->nullable();
        $t->string('natureza_juridica')->nullable();
        $t->string('porte')->nullable();
        $t->float('capital_social')->nullable();
    });
    $schema->create('naturezas_juridicas', function (Blueprint $t): void {
        $t->string('codigo');
        $t->string('descricao')->nullable();
    });
    if ($comSimples) {
        $schema->create('dados_simples', function (Blueprint $t): void {
            foreach (['cnpj_basico', 'opcao_pelo_simples', 'data_opcao_pelo_simples', 'data_exclusao_do_simples', 'opcao_pelo_mei', 'data_opcao_pelo_mei', 'data_exclusao_do_mei'] as $c) {
                $t->string($c)->nullable();
            }
        });
    }
    $schema->create('socios', function (Blueprint $t): void {
        foreach (['cnpj_basico', 'nome_socio', 'cnpj_cpf_do_socio', 'identificador_de_socio', 'qualificacao_do_socio', 'data_entrada_sociedade'] as $c) {
            $t->string($c)->nullable();
        }
    });
    foreach (['municipios', 'cnaes', 'qualificacoes_socios'] as $tabela) {
        $schema->create($tabela, function (Blueprint $t): void {
            $t->string('codigo');
            $t->string('descricao')->nullable();
        });
    }

    $db = DB::connection('cnpj');
    $db->table('estabelecimentos')->insert([
        'cnpj_basico' => '11222333', 'cnpj_ordem' => '0001', 'cnpj_dv' => '81', 'situacao_cadastral' => '02',
        'data_situacao_cadastral' => '2020-01-01', 'data_inicio_atividade' => '2020-01-01', 'nome_fantasia' => 'PAO DA AURORA',
        'cnae_fiscal_principal' => '1091102', 'tipo_logradouro' => 'RUA', 'logradouro' => 'DAS FLORES', 'numero' => '10',
        'bairro' => 'CENTRO', 'cep' => '01001000', 'municipio' => '7107', 'uf' => 'SP',
    ]);
    $db->table('empresas')->insert(['cnpj_basico' => '11222333', 'razao_social' => 'MARIA SOUZA 12345678901', 'natureza_juridica' => '2135', 'porte' => '01', 'capital_social' => 15000.5]);
    $db->table('naturezas_juridicas')->insert(['codigo' => '2135', 'descricao' => 'Empresário (Individual)']);
    if ($comSimples) {
        $db->table('dados_simples')->insert([
            'cnpj_basico' => '11222333', 'opcao_pelo_simples' => 'S', 'data_opcao_pelo_simples' => '2020-01-01',
            'opcao_pelo_mei' => 'N', 'data_opcao_pelo_mei' => '2020-01-01', 'data_exclusao_do_mei' => '2022-12-31',
        ]);
    }
    // Uma filial da PADARIA e uma empresa em que a PADARIA é sócia PJ (participação).
    $db->table('estabelecimentos')->insert([
        'cnpj_basico' => '11222333', 'cnpj_ordem' => '0002', 'cnpj_dv' => '62', 'situacao_cadastral' => '08',
        'nome_fantasia' => 'PAO DA AURORA FILIAL', 'municipio' => '7107', 'uf' => 'SP',
    ]);
    $db->table('estabelecimentos')->insert(['cnpj_basico' => '55666777', 'cnpj_ordem' => '0001', 'cnpj_dv' => '00', 'situacao_cadastral' => '02', 'uf' => 'SE']);
    $db->table('empresas')->insert(['cnpj_basico' => '55666777', 'razao_social' => 'CONFEITARIA FILHA LTDA']);
    $db->table('socios')->insert([
        'cnpj_basico' => '55666777', 'nome_socio' => 'MARIA SOUZA', 'cnpj_cpf_do_socio' => '11222333000181',
        'identificador_de_socio' => '1', 'qualificacao_do_socio' => '49', 'data_entrada_sociedade' => '2023-03-01',
    ]);
    $db->table('socios')->insert([
        'cnpj_basico' => '11222333', 'nome_socio' => 'MARIA SOUZA', 'cnpj_cpf_do_socio' => '***456789**',
        'identificador_de_socio' => '2', 'qualificacao_do_socio' => '49', 'data_entrada_sociedade' => '2020-01-01',
    ]);
    $db->table('municipios')->insert(['codigo' => '7107', 'descricao' => 'SAO PAULO']);
    $db->table('cnaes')->insert(['codigo' => '1091102', 'descricao' => 'Padaria e confeitaria']);
    $db->table('qualificacoes_socios')->insert(['codigo' => '49', 'descricao' => 'Sócio-Administrador']);

    if ($comPgfn) {
        createPgfnTables();
        seedPgfnDivida('11222333000181', 1500.00, ajuizado: true);
    }

    if ($comHistorico) {
        createHistoricoTables();
        $db->table('historico_execucoes')->insert(['referencia' => '2026-10', 'status' => 'ok']);
        seedHistorico('11222333000181', 'situacao', '04', '02', now()->subMonth()->toDateTimeString());
    }
}

function perfilUser(?Organization $org = null): User
{
    return User::factory()->for($org ?? Organization::factory())->create();
}

it('shows any company of the base with partners, PGFN debt and cadastral history', function () {
    seedPerfilBase();

    $this->actingAs(perfilUser())
        ->get(route('empresas.perfil', '11222333000181'))
        ->assertOk()
        ->assertSee('MARIA SOUZA ***456789**')       // CPF do MEI mascarado no título
        ->assertDontSee('12345678901')
        ->assertSee('PAO DA AURORA')
        ->assertSee('1091-1/02 — Padaria e confeitaria')
        ->assertSee('01001-000')
        ->assertSee('Sócio-Administrador')
        ->assertSee('1 inscrição · R$ 1.500,00')
        ->assertSee('1 ajuizada(s)')
        ->assertSee('Situação cadastral:')
        ->assertSee('INAPTA')
        ->assertSee('registradas desde 10/2026');
});

it('says "no PGFN debt" only when the PGFN was checked, and degrades otherwise', function () {
    seedPerfilBase(comPgfn: false, comHistorico: false);

    $this->actingAs(perfilUser())
        ->get(route('empresas.perfil', '11222333000181'))
        ->assertOk()
        ->assertSee('Não foi possível consultar a dívida ativa agora')
        ->assertDontSee('Nenhuma inscrição em dívida ativa')
        ->assertSee('Histórico indisponível no momento');

    createPgfnTables();

    $this->actingAs(perfilUser())
        ->get(route('empresas.perfil', '11222333000181'))
        ->assertSee('Nenhuma inscrição em dívida ativa');
});

it('adds the company to a portfolio of the organization and queues its first check', function () {
    Queue::fake();
    seedPerfilBase();
    $org = Organization::factory()->create();
    $portfolio = Portfolio::factory()->for($org)->create(['name' => 'Fornecedores']);

    Livewire::actingAs(perfilUser($org))->test(Perfil::class, ['cnpj' => '11222333000181'])
        ->set('portfolioId', $portfolio->id)
        ->call('adicionar')
        ->assertHasNoErrors()
        ->assertSee('Ver na carteira')
        ->assertSee('a primeira checagem já está na fila');

    expect($portfolio->monitoredCompanies()->where('cnpj', '11222333000181')->exists())->toBeTrue();
    Queue::assertPushed(RefreshMonitoredCompanyJob::class, 1);
    Queue::assertPushed(
        RefreshMonitoredCompanyJob::class,
        fn (RefreshMonitoredCompanyJob $job): bool => $job->company->cnpj === '11222333000181' && ! $job->rebaseline,
    );
});

it('does not add to a portfolio of another organization', function () {
    Queue::fake();
    seedPerfilBase();
    $alheio = Portfolio::factory()->for(Organization::factory())->create();

    Livewire::actingAs(perfilUser())->test(Perfil::class, ['cnpj' => '11222333000181'])
        ->set('portfolioId', $alheio->id)
        ->call('adicionar')
        ->assertHasErrors('portfolioId');

    expect(MonitoredCompany::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('respects the plan quota when adding from the profile', function () {
    Queue::fake();
    seedPerfilBase();
    config()->set('plans.free.max_companies', 1); // org nova = plano Free
    $org = Organization::factory()->create();
    $portfolio = Portfolio::factory()->for($org)->create();
    MonitoredCompany::factory()->for($portfolio)->create(['cnpj' => '99888777000166']);

    Livewire::actingAs(perfilUser($org))->test(Perfil::class, ['cnpj' => '11222333000181'])
        ->set('portfolioId', $portfolio->id)
        ->call('adicionar')
        ->assertHasErrors('portfolioId');

    expect($portfolio->monitoredCompanies()->count())->toBe(1);
    Queue::assertNothingPushed();
});

it('links to the portfolio company when the organization already monitors it', function () {
    seedPerfilBase();
    $org = Organization::factory()->create();
    $company = MonitoredCompany::factory()->for(Portfolio::factory()->for($org))->create(['cnpj' => '11222333000181']);

    $this->actingAs(perfilUser($org))
        ->get(route('empresas.perfil', '11222333000181'))
        ->assertSee(route('companies.show', $company), false)
        ->assertDontSee('Adicionar à carteira');
});

it('handles a CNPJ outside the base, an invalid CNPJ and a base outage', function () {
    seedPerfilBase();
    $user = perfilUser();

    $this->actingAs($user)->get(route('empresas.perfil', '11444777000161'))->assertOk()->assertSee('CNPJ não encontrado');
    $this->actingAs($user)->get('/empresas/11222333000182')->assertNotFound(); // DV inválido

    useCnpjSqlite(); // sem tabelas
    $this->actingAs($user)->get(route('empresas.perfil', '11222333000181'))->assertSee('Base CNPJ indisponível');
});

it('rate-limits profile views per user', function () {
    seedPerfilBase();
    config()->set('cnpj.perfil.per_minute', 1);
    $user = perfilUser();
    RateLimiter::clear('perfil-empresa:'.$user->getKey());

    $this->actingAs($user)->get(route('empresas.perfil', '11222333000181'))->assertSee('PAO DA AURORA');
    $this->actingAs($user)->get(route('empresas.perfil', '11222333000181'))
        ->assertSee('Muitos perfis abertos')
        ->assertDontSee('PAO DA AURORA');
});

it('requires an organization and a login', function () {
    $this->get(route('empresas.perfil', '11222333000181'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->superAdmin()->create())->get(route('empresas.perfil', '11222333000181'))->assertForbidden();
});

it('shows legal nature, size, capital and the Simples/MEI regimes', function () {
    seedPerfilBase();

    $this->actingAs(perfilUser())
        ->get(route('empresas.perfil', '11222333000181'))
        ->assertOk()
        ->assertSee('213-5 — Empresário (Individual)')
        ->assertSee('Microempresa (ME)')
        ->assertSee('R$ 15.000,50')
        ->assertSee('Simples: Optante desde 01/01/2020')
        ->assertSee('MEI: Não optante — excluída em 31/12/2022 (optou em 01/01/2020)');
});

it('says the Simples is unavailable (never "não optante") when its table cannot be read', function () {
    seedPerfilBase(comSimples: false);

    $this->actingAs(perfilUser())
        ->get(route('empresas.perfil', '11222333000181'))
        ->assertOk()
        ->assertSee('213-5 — Empresário (Individual)')
        ->assertSee('Indisponível no momento')
        ->assertDontSee('Simples: Não optante');
});

it('lists the beneficial owners, the participations and the other establishments', function () {
    seedPerfilBase();

    // A estrutura é o componente lazy do perfil.
    Livewire::actingAs(perfilUser())->test(PerfilEstrutura::class, ['cnpj' => '11222333000181'])
        ->assertSee('Beneficiários finais (estrutura)')
        ->assertSee('sócio direto')
        ->assertSee('sócia de 1 empresa(s)')
        ->assertSee('CONFEITARIA FILHA LTDA')
        ->assertSee('desde 01/03/2023')
        ->assertSee(route('empresas.perfil', Cnpj::matrizFromBasico('55666777')), false)
        ->assertSee('2 no total (matriz + filiais)')
        ->assertSee('PAO DA AURORA FILIAL')
        ->assertSee('BAIXADA');
});

it('links to the public graph of a company outside the portfolio', function () {
    seedPerfilBase();

    $this->actingAs(perfilUser())
        ->get(route('empresas.perfil', '11222333000181'))
        ->assertSee(route('empresas.grafo', '11222333000181'), false);
});

it('degrades each extra block on its own when the base breaks under it', function () {
    seedPerfilBase();
    Schema::connection('cnpj')->drop('naturezas_juridicas'); // derruba só a consulta de natureza/porte

    $this->actingAs(perfilUser())
        ->get(route('empresas.perfil', '11222333000181'))
        ->assertOk()
        ->assertSee('PAO DA AURORA')
        ->assertSee('Natureza jurídica, porte, capital e Simples/MEI indisponíveis no momento');

    Livewire::actingAs(perfilUser())->test(PerfilEstrutura::class, ['cnpj' => '11222333000181'])
        ->assertSee('CONFEITARIA FILHA LTDA');

    Schema::connection('cnpj')->drop('estabelecimentos'); // derruba filiais/participações; o resto da estrutura segue
    Livewire::actingAs(perfilUser())->test(PerfilEstrutura::class, ['cnpj' => '11222333000181'])
        ->assertSee('sócio direto')
        ->assertSee('Indisponível no momento.');
});

it('says "mostrando N de M" when the participations pass the list limit', function () {
    seedPerfilBase();
    config()->set('cnpj.perfil.participacoes_limite', 1);
    $db = DB::connection('cnpj');
    $db->table('empresas')->insert(['cnpj_basico' => '66777888', 'razao_social' => 'OUTRA INVESTIDA LTDA']);
    $db->table('socios')->insert([
        'cnpj_basico' => '66777888', 'nome_socio' => 'MARIA SOUZA', 'cnpj_cpf_do_socio' => '11222333',
        'identificador_de_socio' => '1', 'qualificacao_do_socio' => '49', 'data_entrada_sociedade' => '2024-01-01',
    ]);

    Livewire::actingAs(perfilUser())->test(PerfilEstrutura::class, ['cnpj' => '11222333000181'])
        ->assertSee('sócia de 2 empresa(s)')
        ->assertSee('Mostrando 1 de 2 (ativas primeiro)');
});

it('mounts the risk card lazily on the public profile', function () {
    seedPerfilBase();
    $user = User::factory()->for(Organization::factory())->create();

    Livewire::actingAs($user)->test(Perfil::class, ['cnpj' => '11222333000181'])
        ->assertSeeLivewire(RiscoPerfil::class);
});

it('links a natural-person partner of a company profile to the person page', function () {
    seedPerfilBase();

    $this->actingAs(perfilUser())->get(route('empresas.perfil', '11222333000181'))
        ->assertSee(route('pessoas.perfil', PessoaChave::para('***456789**', 'MARIA SOUZA')), false);
});

it('mounts the public contracts card lazily on the public profile', function () {
    seedPerfilBase();

    Livewire::actingAs(perfilUser())->test(Perfil::class, ['cnpj' => '11222333000181'])
        ->assertSeeLivewire(ContratosPublicos::class);
});

it('mounts the company structure lazily and keeps it out of the profile re-render', function () {
    seedPerfilBase();

    Livewire::actingAs(perfilUser())->test(Perfil::class, ['cnpj' => '11222333000181'])
        ->assertSeeLivewire(PerfilEstrutura::class)
        ->assertDontSee('CONFEITARIA FILHA LTDA'); // só no componente lazy

    $semOrg = User::factory()->create(['organization_id' => null]);
    Livewire::actingAs($semOrg)->test(PerfilEstrutura::class, ['cnpj' => '11222333000181'])->assertForbidden();
    Livewire::actingAs(perfilUser())->test(PerfilEstrutura::class, ['cnpj' => '11222333000182'])->assertNotFound();
});

it('mounts the assets & receivables card lazily on the public profile', function () {
    seedPerfilBase();

    Livewire::actingAs(perfilUser())->test(Recuperacao::class, ['cnpj' => '11222333000181'])
        ->assertSeeLivewire(BensRecebiveis::class);
});

it('mounts the asset-stripping signals card lazily on the public profile', function () {
    seedPerfilBase();

    Livewire::actingAs(perfilUser())->test(Recuperacao::class, ['cnpj' => '11222333000181'])
        ->assertSeeLivewire(IndiciosEsvaziamento::class);
});
