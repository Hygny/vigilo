<?php

declare(strict_types=1);

use App\Enums\ChangeType;
use App\Enums\Severity;
use App\Livewire\Companies\Recuperacao as MonitorDevedora;
use App\Livewire\Companies\RecuperacaoPagina;
use App\Livewire\Companies\Show;
use App\Livewire\Empresas\BensRecebiveis;
use App\Livewire\Empresas\DividaAtivaResumo;
use App\Livewire\Empresas\IndiciosEsvaziamento;
use App\Livewire\Empresas\Perfil;
use App\Livewire\Empresas\Recuperacao as RecuperacaoPublica;
use App\Livewire\Recuperacao\Index;
use App\Models\ChangeEvent;
use App\Models\CompanySnapshot;
use App\Models\MonitoredCompany;
use App\Models\Organization;
use App\Models\Portfolio;
use App\Models\RecuperacaoItem;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/** Base CNPJ mínima para o cabeçalho do perfil (empresa encontrada). */
function abaBase(): void
{
    useCnpjSqlite();
    $schema = Schema::connection('cnpj');
    $schema->create('estabelecimentos', function (Blueprint $t): void {
        foreach (['cnpj_basico', 'cnpj_ordem', 'cnpj_dv', 'situacao_cadastral', 'data_situacao_cadastral', 'data_inicio_atividade', 'nome_fantasia',
            'cnae_fiscal_principal', 'tipo_logradouro', 'logradouro', 'numero', 'complemento', 'bairro', 'cep', 'municipio', 'uf'] as $c) {
            $t->string($c)->nullable();
        }
    });
    $schema->create('empresas', function (Blueprint $t): void {
        foreach (['cnpj_basico', 'razao_social', 'natureza_juridica', 'porte', 'capital_social'] as $c) {
            $t->string($c)->nullable();
        }
    });
    foreach (['municipios', 'cnaes', 'naturezas_juridicas', 'qualificacoes_socios'] as $tabela) {
        $schema->create($tabela, function (Blueprint $t): void {
            $t->string('codigo');
            $t->string('descricao')->nullable();
        });
    }
    $schema->create('socios', function (Blueprint $t): void {
        foreach (['cnpj_basico', 'nome_socio', 'cnpj_cpf_do_socio', 'identificador_de_socio', 'qualificacao_do_socio', 'data_entrada_sociedade'] as $c) {
            $t->string($c)->nullable();
        }
    });
    createPgfnTables();
    DB::connection('cnpj')->table('estabelecimentos')->insert(['cnpj_basico' => '11222333', 'cnpj_ordem' => '0001', 'cnpj_dv' => '81', 'situacao_cadastral' => '08', 'uf' => 'SP']);
    DB::connection('cnpj')->table('empresas')->insert(['cnpj_basico' => '11222333', 'razao_social' => 'PADARIA AURORA LTDA']);
}

function abaEmpresa(?Organization $org = null, array $atributos = []): MonitoredCompany
{
    $org ??= Organization::factory()->create();
    $company = MonitoredCompany::factory()->for(Portfolio::factory()->for($org))->create(['cnpj' => '11222333000181'] + $atributos);
    CompanySnapshot::factory()->create(['monitored_company_id' => $company->id, 'razao_social' => 'PADARIA AURORA LTDA']);

    return $company;
}

it('has a separate "Recuperação de bens" tab on the public profile, with the recovery blocks only there', function () {
    abaBase();
    $user = User::factory()->for(Organization::factory())->create();

    Livewire::actingAs($user)->test(Perfil::class, ['cnpj' => '11222333000181'])
        ->assertSee('Recuperação de bens')
        ->assertSee(route('empresas.recuperacao', '11222333000181'), false)
        ->assertDontSeeLivewire(BensRecebiveis::class)
        ->assertDontSeeLivewire(IndiciosEsvaziamento::class);

    Livewire::actingAs($user)->test(RecuperacaoPublica::class, ['cnpj' => '11222333000181'])
        ->assertSee('PADARIA AURORA LTDA')
        ->assertSee(route('empresas.perfil', '11222333000181'), false) // aba "Visão geral"
        ->assertSeeLivewire(DividaAtivaResumo::class)
        ->assertSeeLivewire(BensRecebiveis::class)
        ->assertSeeLivewire(IndiciosEsvaziamento::class)
        ->assertSee('Onde mais procurar')
        ->assertSee('pesquisaprotesto.com.br');
});

it('points the public tab to the portfolio tab when the organization monitors the company', function () {
    abaBase();
    $org = Organization::factory()->create();
    $company = abaEmpresa($org);

    Livewire::actingAs(User::factory()->for($org)->create())->test(RecuperacaoPublica::class, ['cnpj' => '11222333000181'])
        ->assertSee(route('companies.recuperacao', $company), false)
        ->assertSee('Monitorar como devedora (carteira)');
});

it('handles the limits on the public tab: invalid CNPJ, no organization, rate limit, base down', function () {
    $org = Organization::factory()->create();

    Livewire::actingAs(User::factory()->for($org)->create())->test(RecuperacaoPublica::class, ['cnpj' => '11222333000182'])->assertNotFound();
    Livewire::actingAs(User::factory()->create(['organization_id' => null]))->test(RecuperacaoPublica::class, ['cnpj' => '11222333000181'])->assertForbidden();

    // Base CNPJ dos testes fora (porta 1): aviso, nada de "não encontrado".
    Livewire::actingAs(User::factory()->for($org)->create())->test(RecuperacaoPublica::class, ['cnpj' => '11222333000181'])
        ->assertSee('Base CNPJ indisponível no momento')
        ->assertDontSee('CNPJ não encontrado');

    config()->set('cnpj.perfil.per_minute', 1);
    $user = User::factory()->for($org)->create();
    Livewire::actingAs($user)->test(RecuperacaoPublica::class, ['cnpj' => '11222333000181'])->assertSet('limitado', false);
    Livewire::actingAs($user)->test(RecuperacaoPublica::class, ['cnpj' => '11222333000181'])->assertSet('limitado', true);
});

it('says the CNPJ was not found on the public tab, without the recovery blocks', function () {
    abaBase();

    Livewire::actingAs(User::factory()->for(Organization::factory())->create())->test(RecuperacaoPublica::class, ['cnpj' => '11444777000161'])
        ->assertSee('CNPJ não encontrado')
        ->assertSee('11.444.777/0001-61')
        ->assertDontSeeLivewire(BensRecebiveis::class)
        ->assertDontSeeLivewire(DividaAtivaResumo::class)
        ->assertDontSee('Onde mais procurar');
});

it('has the recovery tab on the portfolio company page, with the debtor monitoring and its debt date', function () {
    $org = Organization::factory()->create();
    $company = abaEmpresa($org, ['recuperacao_desde' => now(), 'recuperacao_marco' => '2021-06-30']);
    $user = User::factory()->for($org)->create();

    Livewire::actingAs($user)->test(Show::class, ['company' => $company])
        ->assertSee(route('companies.recuperacao', $company), false)
        ->assertDontSeeLivewire(MonitorDevedora::class)
        ->assertDontSeeLivewire(BensRecebiveis::class);

    $pagina = Livewire::actingAs($user)->test(RecuperacaoPagina::class, ['company' => $company])
        ->assertSee('PADARIA AURORA LTDA')
        ->assertSee('Devedora monitorada')
        ->assertSeeLivewire(MonitorDevedora::class)
        ->assertSeeLivewire(DividaAtivaResumo::class)
        ->assertSeeLivewire(BensRecebiveis::class)
        ->assertSeeLivewire(IndiciosEsvaziamento::class);

    expect($pagina->html())->toContain('2021-06-30'); // marco da devedora no card de indícios

    Livewire::actingAs(User::factory()->for(Organization::factory())->create())->test(RecuperacaoPagina::class, ['company' => $company])->assertForbidden();
});

it('summarizes the PGFN debt at the top of the tab (never "no debt" when it was not checked)', function () {
    abaBase();
    DB::connection('cnpj')->table('pgfn_dividas')->insert([
        ['cnpj' => '11222333000181', 'cnpj_basico' => '11222333', 'tipo' => 'nao-previdenciario', 'data_inscricao' => '2020-03-01', 'ajuizado' => true, 'valor' => 1000],
        ['cnpj' => '11222333000181', 'cnpj_basico' => '11222333', 'tipo' => 'fgts', 'data_inscricao' => '2021-05-01', 'ajuizado' => false, 'valor' => 500.5],
    ]);
    $user = User::factory()->for(Organization::factory())->create();

    Livewire::actingAs($user)->test(DividaAtivaResumo::class, ['cnpj' => '11222333000181'])
        ->assertSee('R$ 1.500,50')
        ->assertSee('2 inscrição(ões)')
        ->assertSee('1 ajuizada(s)')
        ->assertSee('1ª inscrição em 01/03/2020');

    Livewire::actingAs($user)->test(DividaAtivaResumo::class, ['cnpj' => '11444777000161'])
        ->assertSee('Sem inscrição em dívida ativa da União');

    Schema::connection('cnpj')->drop('pgfn_dividas');
    Livewire::actingAs($user)->test(DividaAtivaResumo::class, ['cnpj' => '11222333000181'])
        ->assertSee('indisponível no momento')
        ->assertDontSee('Sem inscrição');
});

it('lists the monitored debtors of the organization only, with what is known and the recent alerts', function () {
    $org = Organization::factory()->create();
    $devedora = abaEmpresa($org, ['recuperacao_desde' => now()->subDays(3), 'recuperacao_marco' => '2021-06-30', 'recuperacao_synced_at' => now()]);
    MonitoredCompany::factory()->for(Portfolio::factory()->for($org))->create(['cnpj' => '44555666000100']); // não é devedora
    $outraOrg = abaEmpresa(null, ['cnpj' => '77888999000100', 'recuperacao_desde' => now()]);
    CompanySnapshot::query()->where('monitored_company_id', $outraOrg->id)->update(['razao_social' => 'OUTRA ORGANIZACAO LTDA']);

    foreach (['PRAAA', 'PRBBB'] as $marca) {
        RecuperacaoItem::query()->create(['monitored_company_id' => $devedora->id, 'tipo' => 'aeronave', 'chave' => $marca, 'visto_em' => now()]);
    }
    $snapshotId = CompanySnapshot::query()->where('monitored_company_id', $devedora->id)->value('id');
    ChangeEvent::query()->create(['monitored_company_id' => $devedora->id, 'to_snapshot_id' => $snapshotId, 'type' => ChangeType::BemNovo, 'field' => 'recuperacao_aeronave', 'new_value' => 'Aeronave: PRBBB', 'severity' => Severity::High, 'detected_at' => now()]);
    ChangeEvent::query()->create(['monitored_company_id' => $devedora->id, 'to_snapshot_id' => $snapshotId, 'type' => ChangeType::BemNovo, 'field' => 'recuperacao_aeronave', 'new_value' => 'Aeronave: velha', 'severity' => Severity::High, 'detected_at' => now()->subDays(40)]);

    Livewire::actingAs(User::factory()->for($org)->create())->test(Index::class)
        ->assertSee('PADARIA AURORA LTDA')
        ->assertSee('dívida de 30/06/2021')
        ->assertSee('2 aeronave(s)')
        ->assertDontSee('0 marca(s)') // só os tipos com algum item
        ->assertSee('1 alerta(s) em 30 dias')
        ->assertSee(route('companies.recuperacao', $devedora), false)
        ->assertDontSee('OUTRA ORGANIZACAO LTDA')
        ->assertDontSee('44.555.666/0001-00');
});

it('does not show zero counts for a debtor that was never checked', function () {
    $org = Organization::factory()->create();
    abaEmpresa($org, ['recuperacao_desde' => now(), 'recuperacao_synced_at' => null]);

    Livewire::actingAs(User::factory()->for($org)->create())->test(Index::class)
        ->assertSee('PADARIA AURORA LTDA')
        ->assertSee('aguardando a 1ª checagem')
        ->assertDontSee('aeronave(s)')
        ->assertDontSee('nada encontrado');
});

it('explains how to start when no debtor is monitored, and shows the menu entry', function () {
    $user = User::factory()->for(Organization::factory())->create();

    Livewire::actingAs($user)->test(Index::class)
        ->assertSee('Nenhuma devedora monitorada ainda')
        ->assertSee('Monitorar como devedora');

    test()->actingAs($user)->get(route('dashboard'))->assertSee(route('recuperacao.index'), false)->assertSee('Recuperação');
    Livewire::actingAs(User::factory()->create(['organization_id' => null]))->test(Index::class)->assertForbidden();
});
