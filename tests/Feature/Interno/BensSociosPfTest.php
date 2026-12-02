<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Livewire\Companies\RecuperacaoPagina;
use App\Livewire\Empresas\BensSociosPf;
use App\Livewire\Empresas\Recuperacao as RecuperacaoPublica;
use App\Models\CompanySnapshot;
use App\Models\ConsultaSensivel;
use App\Models\MonitoredCompany;
use App\Models\Organization;
use App\Models\Portfolio;
use App\Models\User;
use App\Services\Pessoas\BensSociosPf as BensSociosPfService;
use App\Support\PessoaChave;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

function sociosPfUsuario(bool $interna = true, Role $papel = Role::Admin): User
{
    $org = Organization::factory()->create();
    $org->forceFill(['interna' => $interna])->save();
    $user = User::factory()->for($org)->create();
    $user->forceFill(['role' => $papel])->save();

    return $user->fresh();
}

/**
 * Base CNPJ (SQLite) da PADARIA AURORA (11.222.333/0001-81): no quadro, Maria
 * Souza (PF, sócia-administradora), José Lima (PF, sem nada), uma holding (PJ) e
 * um estrangeiro. Com $pgfn, a dívida ativa de PF.
 */
function sociosPfBase(bool $pgfn = true): void
{
    useCnpjSqlite();
    $schema = Schema::connection('cnpj');
    $schema->create('socios', function (Blueprint $t): void {
        foreach (['cnpj_basico', 'nome_socio', 'cnpj_cpf_do_socio', 'identificador_de_socio', 'qualificacao_do_socio', 'data_entrada_sociedade'] as $c) {
            $t->string($c)->nullable();
        }
    });
    $schema->create('qualificacoes_socios', function (Blueprint $t): void {
        $t->string('codigo');
        $t->string('descricao')->nullable();
    });
    $db = DB::connection('cnpj');
    $db->table('qualificacoes_socios')->insert([['codigo' => '49', 'descricao' => 'Sócio-Administrador'], ['codigo' => '22', 'descricao' => 'Sócio']]);
    $db->table('socios')->insert([
        ['cnpj_basico' => '11222333', 'nome_socio' => 'MARIA SOUZA', 'cnpj_cpf_do_socio' => '***982247**', 'identificador_de_socio' => '2', 'qualificacao_do_socio' => '49', 'data_entrada_sociedade' => '20150310'],
        ['cnpj_basico' => '11222333', 'nome_socio' => 'JOSE LIMA', 'cnpj_cpf_do_socio' => '***111222**', 'identificador_de_socio' => '2', 'qualificacao_do_socio' => '22', 'data_entrada_sociedade' => '20180101'],
        ['cnpj_basico' => '11222333', 'nome_socio' => 'HOLDING SOUZA SA', 'cnpj_cpf_do_socio' => '22333444000155', 'identificador_de_socio' => '1', 'qualificacao_do_socio' => '22', 'data_entrada_sociedade' => '20150310'],
        ['cnpj_basico' => '11222333', 'nome_socio' => 'JOHN DOE', 'cnpj_cpf_do_socio' => null, 'identificador_de_socio' => '3', 'qualificacao_do_socio' => '22', 'data_entrada_sociedade' => '20150310'],
        ['cnpj_basico' => '99888777', 'nome_socio' => 'OUTRA EMPRESA PF', 'cnpj_cpf_do_socio' => '***555666**', 'identificador_de_socio' => '2', 'qualificacao_do_socio' => '22', 'data_entrada_sociedade' => '20150310'],
    ]);

    if ($pgfn) {
        $schema->create('pgfn_dividas_pf', function (Blueprint $t): void {
            foreach (['cpf_meio', 'nome', 'nome_norm', 'tipo', 'tipo_devedor', 'numero_inscricao', 'receita'] as $c) {
                $t->string($c)->nullable();
            }
            $t->boolean('ajuizado')->default(false);
            $t->decimal('valor', 16, 2)->nullable();
        });
        $db->table('pgfn_dividas_pf')->insert([
            ['cpf_meio' => '982247', 'nome' => 'MARIA SOUZA', 'nome_norm' => 'MARIA SOUZA', 'tipo' => 'nao-previdenciario', 'tipo_devedor' => 'PRINCIPAL', 'numero_inscricao' => '1', 'receita' => 'IRPF', 'ajuizado' => true, 'valor' => 3500.75],
            ['cpf_meio' => '982247', 'nome' => 'MARIA SOUZA', 'nome_norm' => 'MARIA SOUZA', 'tipo' => 'fgts', 'tipo_devedor' => 'PRINCIPAL', 'numero_inscricao' => '2', 'receita' => 'FGTS', 'ajuizado' => false, 'valor' => 100],
            ['cpf_meio' => '982247', 'nome' => 'MARIO SANTOS', 'nome_norm' => 'MARIO SANTOS', 'tipo' => 'fgts', 'tipo_devedor' => 'PRINCIPAL', 'numero_inscricao' => '3', 'receita' => 'FGTS', 'ajuizado' => false, 'valor' => 999999], // mesmo CPF parcial, outra pessoa
        ]);
    }
}

/** O cabeçalho da empresa na base CNPJ (a aba de recuperação só mostra os blocos com a empresa encontrada). */
function sociosPfEmpresaNaBase(): void
{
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
    foreach (['municipios', 'cnaes', 'naturezas_juridicas'] as $tabela) {
        $schema->create($tabela, function (Blueprint $t): void {
            $t->string('codigo');
            $t->string('descricao')->nullable();
        });
    }
    createPgfnTables();
    DB::connection('cnpj')->table('estabelecimentos')->insert(['cnpj_basico' => '11222333', 'cnpj_ordem' => '0001', 'cnpj_dv' => '81', 'situacao_cadastral' => '08', 'uf' => 'SP']);
    DB::connection('cnpj')->table('empresas')->insert(['cnpj_basico' => '11222333', 'razao_social' => 'PADARIA AURORA LTDA']);
}

/** Bens da Maria nas cópias locais, e um homônimo de CPF parcial que não pode aparecer. */
function sociosPfBensLocais(): void
{
    DB::table('pf_acoes_cvm')->insert(['cpf' => '52998224725', 'cpf_meio' => '982247', 'nome' => 'Maria Souza', 'nome_norm' => 'MARIA SOUZA', 'cnpj_companhia' => '11444777000161', 'companhia' => 'BRASIL ACUCAR SA', 'percentual' => 3, 'quantidade' => 300, 'controlador' => false, 'direta' => true, 'via_companhia' => null]);
    DB::table('pf_minerarios')->insert([
        ['cpf_meio' => '982247', 'nome' => 'Maria Souza', 'nome_norm' => 'MARIA SOUZA', 'processo' => '830004/2021', 'fase' => 'Autorização de Pesquisa', 'substancias' => 'QUARTZITO', 'municipios' => null, 'usos' => null],
        ['cpf_meio' => '982247', 'nome' => 'Mario Santos', 'nome_norm' => 'MARIO SANTOS', 'processo' => '830005/2021', 'fase' => 'Licenciamento', 'substancias' => 'AREIA', 'municipios' => null, 'usos' => null],
    ]);
    DB::table('pf_usinas')->insert(['cpf_meio' => '982247', 'nome' => 'MARIA SOUZA', 'nome_norm' => 'MARIA SOUZA', 'ceg' => 'PCH.PH.MG.000001-0.1', 'usina' => 'PCH Aurora', 'participacao' => 5, 'tipo' => 'PCH', 'uf' => 'MG', 'fase' => 'Operação']);
    DB::table('pf_sancoes_cgu')->insert(['fonte' => 'ceis', 'cpf' => '52998224725', 'cpf_meio' => '982247', 'nome' => 'MARIA SOUZA', 'nome_norm' => 'MARIA SOUZA', 'categoria' => 'Inidoneidade', 'orgao' => 'CGU', 'data_inicio' => '2024-02-01']);
}

it('shows the probable assets of each PF partner of the debtor — by the 6 middle digits AND the name — and records the consultation', function () {
    sociosPfBase();
    sociosPfBensLocais();
    $admin = sociosPfUsuario();

    Livewire::actingAs($admin)->test(BensSociosPf::class, ['cnpj' => '11.222.333/0001-81'])
        ->assertSee('Bens dos sócios (pessoa física)')
        ->assertSee('MARIA SOUZA')
        ->assertSee('***982247**')
        ->assertSee('Sócio-Administrador · desde 10/03/2015')
        ->assertSee('dívida ativa da União: R$ 3.600,75 em 2 inscrição(ões) · 1 ajuizada(s)')
        ->assertDontSee('999.999') // a dívida é do outro homem com o mesmo CPF parcial
        ->assertSee('BRASIL ACUCAR SA')
        ->assertSee('830004/2021')
        ->assertDontSee('830005/2021')
        ->assertSee('PCH Aurora')
        ->assertSee('CEIS — Inidoneidade')
        ->assertSee(route('pessoas.perfil', PessoaChave::para('***982247**', 'MARIA SOUZA')), false)
        ->assertSee('JOSE LIMA')
        ->assertSee('sem dívida ativa da União')
        ->assertDontSee('HOLDING SOUZA SA') // sócio PJ: fora (não é pessoa física)
        ->assertDontSee('JOHN DOE')         // estrangeiro sem CPF: nada a casar
        ->assertDontSee('OUTRA EMPRESA PF');

    $registro = ConsultaSensivel::query()->sole();
    expect($registro->contexto)->toBe('bens_socios_pf')
        ->and($registro->alvo)->toBe('cnpj:11222333000181')
        ->and($registro->cpf)->toBeNull()
        ->and($registro->user_id)->toBe($admin->id);
});

it('appears in the recovery tab only for whoever may see sensitive data, and refuses everyone else', function () {
    sociosPfBase(pgfn: false);
    sociosPfEmpresaNaBase();
    $superAdmin = User::factory()->for(Organization::factory())->create();
    $superAdmin->forceFill(['is_super_admin' => true])->save();

    Livewire::actingAs(sociosPfUsuario())->test(RecuperacaoPublica::class, ['cnpj' => '11222333000181'])
        ->assertSeeLivewire(BensSociosPf::class);
    Livewire::actingAs($superAdmin->fresh())->test(RecuperacaoPublica::class, ['cnpj' => '11222333000181'])
        ->assertSeeLivewire(BensSociosPf::class);
    Livewire::actingAs(sociosPfUsuario(interna: false))->test(RecuperacaoPublica::class, ['cnpj' => '11222333000181'])
        ->assertDontSeeLivewire(BensSociosPf::class);
    Livewire::actingAs(sociosPfUsuario(papel: Role::User))->test(RecuperacaoPublica::class, ['cnpj' => '11222333000181'])
        ->assertDontSeeLivewire(BensSociosPf::class);

    // Mesmo chamado direto, quem não pode leva 403 e nada é registrado.
    Livewire::actingAs(sociosPfUsuario(interna: false))->test(BensSociosPf::class, ['cnpj' => '11222333000181'])->assertForbidden();
    Livewire::actingAs(sociosPfUsuario(papel: Role::User))->test(BensSociosPf::class, ['cnpj' => '11222333000181'])->assertForbidden();
    expect(ConsultaSensivel::query()->count())->toBe(0);
});

it('stops answering when the user loses the permission in the middle of the session', function () {
    sociosPfBase();
    $admin = sociosPfUsuario();
    $card = Livewire::actingAs($admin)->test(BensSociosPf::class, ['cnpj' => '11222333000181'])->assertSee('MARIA SOUZA');

    $admin->organization->forceFill(['interna' => false])->save();

    $card->call('$refresh')->assertForbidden();
});

it('says the partners were not consulted when the CNPJ base is down — and never says "none"', function () {
    sociosPfBensLocais(); // base CNPJ dos testes fora

    Livewire::actingAs(sociosPfUsuario())->test(BensSociosPf::class, ['cnpj' => '11222333000181'])
        ->assertSee('Base CNPJ indisponível no momento — sócios não consultados')
        ->assertDontSee('não tem sócio pessoa física');
});

it('degrades the debt summary and the local copies one by one, without writing CPF or name to the log', function () {
    Exceptions::fake();
    $logs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$logs): void {
        $logs[] = $m;
    });
    sociosPfBase(pgfn: false);
    sociosPfBensLocais();
    Schema::drop('pf_minerarios');

    Livewire::actingAs(sociosPfUsuario())->test(BensSociosPf::class, ['cnpj' => '11222333000181'])
        ->assertSee('MARIA SOUZA')
        ->assertSee('dívida ativa: não consultada')
        ->assertSee('Não consultado agora (cópia indisponível): direitos minerários (ANM), aeronaves (ANAC).')
        ->assertSee('PCH Aurora'); // a ANEEL segue

    Exceptions::assertNothingReported();
    $texto = collect($logs)->map(fn (MessageLogged $m): string => $m->message.' '.json_encode($m->context))->implode("\n");
    expect($texto)->toContain('dívida ativa (PGFN)')
        ->toContain('pf_minerarios')
        ->not->toContain('982247')
        ->not->toContain('MARIA');
});

it('lists aircraft by name only, labelled as possible, in one batch for all partners', function () {
    sociosPfBase();
    DB::table('aeronave_cargas')->insert(['data_arquivo' => '2026-11-01', 'aeronaves' => 2, 'carregado_em' => now()]);
    DB::table('aeronaves')->insert([
        ['marca' => 'PRTST', 'modelo' => '172S', 'fabricante' => 'CESSNA', 'ano_fabricacao' => 2010],
        ['marca' => 'PRLIM', 'modelo' => 'PA-28', 'fabricante' => 'PIPER', 'ano_fabricacao' => 1999],
    ]);
    DB::table('aeronave_vinculos')->insert([
        ['marca' => 'PRTST', 'papel' => 'proprietario', 'tipo' => 'PF', 'nome_norm' => 'MARIA SOUZA'],
        ['marca' => 'PRLIM', 'papel' => 'operador', 'tipo' => 'PF', 'nome_norm' => 'JOSE LIMA'],
    ]);
    $consultasAeronaves = 0;
    DB::listen(function ($q) use (&$consultasAeronaves): void {
        $consultasAeronaves += str_contains($q->sql, 'aeronave_vinculos') ? 1 : 0;
    });

    Livewire::actingAs(sociosPfUsuario())->test(BensSociosPf::class, ['cnpj' => '11222333000181'])
        ->assertSee('Aeronaves (ANAC) · possível, só pelo nome')
        ->assertSee('PRTST')
        ->assertSee('PRLIM')
        ->assertSee('1 aeronave(s) só pelo nome')
        ->assertDontSee('Não consultado agora');

    expect($consultasAeronaves)->toBe(1); // uma consulta para os dois sócios
});

it('says the aircraft copy was not consulted when it was never loaded — once per card', function () {
    sociosPfBase(); // aeronave_cargas vazia

    $html = Livewire::actingAs(sociosPfUsuario())->test(BensSociosPf::class, ['cnpj' => '11222333000181'])
        ->assertSee('Não consultado agora (cópia indisponível): aeronaves (ANAC).')
        ->html();

    expect(substr_count($html, 'Não consultado agora'))->toBe(1); // dois sócios, um aviso
});

it('caps the partners at 30 and each source at 10 items, with the totals', function () {
    sociosPfBase();
    $db = DB::connection('cnpj');
    for ($i = 1; $i <= BensSociosPfService::MAX_SOCIOS; $i++) {
        $db->table('socios')->insert(['cnpj_basico' => '11222333', 'nome_socio' => sprintf('SOCIO EXTRA %02d', $i), 'cnpj_cpf_do_socio' => sprintf('***%06d**', 300000 + $i), 'identificador_de_socio' => '2']);
    }
    for ($i = 1; $i <= BensSociosPfService::ITENS_POR_FONTE + 2; $i++) {
        DB::table('pf_minerarios')->insert(['cpf_meio' => '982247', 'nome' => 'MARIA SOUZA', 'nome_norm' => 'MARIA SOUZA', 'processo' => sprintf('8300%02d/2020', $i), 'fase' => 'Licenciamento']);
    }

    $tela = Livewire::actingAs(sociosPfUsuario())->test(BensSociosPf::class, ['cnpj' => '11222333000181'])
        ->assertSee('Mostrando 30 de 32 sócios pessoa física.')
        ->assertSee('12 processo(s) minerário(s)')
        ->assertSee('+ 2 não listado(s)');

    expect($tela->viewData('r')['socios'])->toHaveCount(BensSociosPfService::MAX_SOCIOS);
    $maria = collect($tela->viewData('r')['socios'])->firstWhere('nome', 'MARIA SOUZA');
    expect($maria->minerarios)->toHaveCount(BensSociosPfService::ITENS_POR_FONTE)
        ->and($maria->total('minerarios'))->toBe(12);
});

it('shows a partner once when the Receita lists the same 6 digits + name twice', function () {
    sociosPfBase();
    DB::connection('cnpj')->table('socios')->insert(['cnpj_basico' => '11222333', 'nome_socio' => 'Maria  Souza ', 'cnpj_cpf_do_socio' => '***982247**', 'identificador_de_socio' => '2']);

    $tela = Livewire::actingAs(sociosPfUsuario())->test(BensSociosPf::class, ['cnpj' => '11222333000181']);

    expect(collect($tela->viewData('r')['socios'])->pluck('documento')->all())->toBe(['***111222**', '***982247**']);
});

it('also appears on the portfolio recovery page', function () {
    sociosPfBase(pgfn: false);
    sociosPfEmpresaNaBase();
    $admin = sociosPfUsuario();
    $company = MonitoredCompany::factory()->for(Portfolio::factory()->for($admin->organization))->create(['cnpj' => '11222333000181']);
    CompanySnapshot::factory()->create(['monitored_company_id' => $company->id, 'razao_social' => 'PADARIA AURORA LTDA']);

    Livewire::actingAs($admin)->test(RecuperacaoPagina::class, ['company' => $company])
        ->assertSeeLivewire(BensSociosPf::class);
});

it('says so when the company has no PF partner', function () {
    sociosPfBase();
    DB::connection('cnpj')->table('socios')->where('identificador_de_socio', '2')->delete();

    Livewire::actingAs(sociosPfUsuario())->test(BensSociosPf::class, ['cnpj' => '11222333000181'])
        ->assertSee('A empresa não tem sócio pessoa física no quadro atual da Receita.');
});
