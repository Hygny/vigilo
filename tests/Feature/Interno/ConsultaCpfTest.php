<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Livewire\Pessoas\ConsultaCpf;
use App\Models\ConsultaSensivel;
use App\Models\Organization;
use App\Models\User;
use App\Services\Vigilancia\BuscaPessoas;
use App\Support\PessoaChave;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

function cpfUsuario(bool $interna = true, Role $papel = Role::Admin): User
{
    $org = Organization::factory()->create();
    $org->forceFill(['interna' => $interna])->save();
    $user = User::factory()->for($org)->create();
    $user->forceFill(['role' => $papel])->save();

    return $user->fresh();
}

/** Base CNPJ (SQLite) com os sócios da Receita e a dívida ativa de PF. */
function cpfBase(): void
{
    useCnpjSqlite();
    $schema = Schema::connection('cnpj');
    $schema->create('socios', function (Blueprint $t): void {
        foreach (['cnpj_basico', 'nome_socio', 'cnpj_cpf_do_socio', 'identificador_de_socio'] as $c) {
            $t->string($c)->nullable();
        }
    });
    $schema->create('pgfn_dividas_pf', function (Blueprint $t): void {
        foreach (['cpf_meio', 'nome', 'nome_norm', 'uf', 'tipo', 'tipo_devedor', 'numero_inscricao', 'tipo_situacao', 'situacao', 'receita', 'data_inscricao'] as $c) {
            $t->string($c)->nullable();
        }
        $t->boolean('ajuizado')->default(false);
        $t->decimal('valor', 16, 2)->nullable();
    });
}

/** Sócio PF (CPF mascarado) em $empresas empresas diferentes. */
function cpfSocio(string $nome, string $documento, int $empresas = 1): void
{
    static $basico = 10000000;

    for ($i = 0; $i < $empresas; $i++) {
        DB::connection('cnpj')->table('socios')->insert([
            'cnpj_basico' => (string) $basico++, 'nome_socio' => $nome.' ', 'cnpj_cpf_do_socio' => $documento, 'identificador_de_socio' => '2',
        ]);
    }
}

/** Maria Souza: CPF 529.982.247-25 (meio 982247) — sancionada, acionista, mineradora (fontes locais). */
function cpfMaria(): void
{
    DB::table('pf_sancoes_cgu')->insert(['fonte' => 'ceis', 'cpf' => '52998224725', 'cpf_meio' => '982247', 'nome' => 'MARIA SOUZA', 'nome_norm' => 'MARIA SOUZA', 'categoria' => 'Inidoneidade', 'orgao' => 'CGU', 'data_inicio' => '2024-02-01']);
    DB::table('pf_acoes_cvm')->insert([
        ['cpf' => '52998224725', 'cpf_meio' => '982247', 'nome' => 'Maria Souza', 'nome_norm' => 'MARIA SOUZA', 'cnpj_companhia' => '11444777000161', 'companhia' => 'BRASIL ACUCAR SA', 'percentual' => 3, 'quantidade' => 300, 'controlador' => false, 'direta' => true, 'via_companhia' => null],
        ['cpf' => '52998224725', 'cpf_meio' => '982247', 'nome' => 'Maria Souza', 'nome_norm' => 'MARIA SOUZA', 'cnpj_companhia' => '22333444000155', 'companhia' => 'HOLDING SOUZA SA', 'percentual' => 80, 'quantidade' => null, 'controlador' => true, 'direta' => false, 'via_companhia' => 'BRASIL ACUCAR SA'],
    ]);
    DB::table('pf_minerarios')->insert(['cpf_meio' => '982247', 'nome' => 'Maria Souza', 'nome_norm' => 'MARIA SOUZA', 'processo' => '830004/2021', 'fase' => 'Autorização de Pesquisa', 'substancias' => 'QUARTZITO']);
    DB::table('pf_minerarios')->insert(['cpf_meio' => '982247', 'nome' => 'Mario Santos', 'nome_norm' => 'MARIO SANTOS', 'processo' => '830005/2021', 'fase' => 'Licenciamento', 'substancias' => 'AREIA']); // outra pessoa, mesmo CPF parcial
    DB::table('pf_usinas')->insert(['cpf_meio' => '982247', 'nome' => 'MARIA SOUZA', 'nome_norm' => 'MARIA SOUZA', 'ceg' => 'PCH.PH.MG.000001-0.1', 'usina' => 'PCH Aurora', 'participacao' => 5, 'tipo' => 'PCH', 'uf' => 'MG', 'fase' => 'Operação']);
}

/** Maria Souza na base CNPJ: devedora (PGFN) e sócia (Receita), com um homônimo de CPF parcial. */
function cpfMariaNaBase(): void
{
    DB::connection('cnpj')->table('pgfn_dividas_pf')->insert([
        ['cpf_meio' => '982247', 'nome' => 'MARIA SOUZA', 'nome_norm' => 'MARIA SOUZA', 'tipo' => 'nao-previdenciario', 'tipo_devedor' => 'CORRESPONSAVEL', 'numero_inscricao' => '1003', 'receita' => 'IRPJ', 'data_inscricao' => '2019-06-15', 'ajuizado' => true, 'valor' => 3500.75],
        ['cpf_meio' => '982247', 'nome' => 'MARIA SOUZA', 'nome_norm' => 'MARIA SOUZA', 'tipo' => 'nao-previdenciario', 'tipo_devedor' => 'PRINCIPAL', 'numero_inscricao' => '1004', 'receita' => 'IRPF', 'data_inscricao' => '2020-06-15', 'ajuizado' => false, 'valor' => 100],
    ]);
    cpfSocio('MARIA SOUZA', '***982247**', 3);
    cpfSocio('MARIO SANTOS', '***982247**', 1);
}

it('opens only for whoever may see sensitive data, and shows the menu entry only to them', function () {
    test()->get(route('pessoas.cpf'))->assertRedirect(route('login'));

    $superAdmin = User::factory()->for(Organization::factory())->create();
    $superAdmin->forceFill(['is_super_admin' => true])->save();

    Livewire::actingAs(cpfUsuario())->test(ConsultaCpf::class)->assertOk();
    Livewire::actingAs($superAdmin->fresh())->test(ConsultaCpf::class)->assertOk();
    Livewire::actingAs(cpfUsuario(interna: false))->test(ConsultaCpf::class)->assertForbidden();
    Livewire::actingAs(cpfUsuario(papel: Role::User))->test(ConsultaCpf::class)->assertForbidden();

    test()->actingAs(cpfUsuario())->get(route('pessoas.cpf'))->assertOk()->assertSee('Consulta por CPF');
    test()->actingAs(cpfUsuario(interna: false))->get(route('pessoas.cpf'))->assertForbidden();
    test()->actingAs(cpfUsuario())->get(route('dashboard'))->assertSee(route('pessoas.cpf'), false);
    test()->actingAs(cpfUsuario(interna: false))->get(route('dashboard'))->assertDontSee(route('pessoas.cpf'), false);
});

it('confirms by the full CPF, picks the only confirmed name and shows the probable sources — and records the consultation', function () {
    cpfBase();
    cpfMaria();
    cpfMariaNaBase();
    $admin = cpfUsuario();

    Livewire::actingAs($admin)->test(ConsultaCpf::class)
        ->set('cpf', '529.982.247-25')
        ->call('consultar')
        ->assertHasNoErrors()
        ->assertSee('529.982.247-25')
        ->assertSee('Nome(s) que acompanham este CPF nas fontes oficiais')
        ->assertSee('CEIS — Inidoneidade')
        ->assertSee('BRASIL ACUCAR SA')
        ->assertSee('via holding')
        ->assertSee('HOLDING SOUZA SA')
        ->assertSee('Provável · CPF parcial + nome')
        ->assertSee('R$ 3.600,75')
        ->assertSee('2 inscrição(ões) · 1 ajuizada(s) · 1 como corresponsável')
        ->assertSee('830004/2021')
        ->assertDontSee('830005/2021') // mesmo CPF parcial, outro nome
        ->assertSee('PCH Aurora')
        ->assertSee(route('pessoas.perfil', PessoaChave::para('***982247**', 'MARIA SOUZA')), false)
        ->assertSee('sócio(a) de 3 empresa(s)')
        ->assertSee('nome em uso');

    $registro = ConsultaSensivel::query()->sole();
    expect($registro->cpf)->toBe('52998224725')
        ->and($registro->contexto)->toBe('consulta_cpf')
        ->and($registro->alvo)->toBeNull() // nenhum nome digitado
        ->and($registro->user_id)->toBe($admin->id);
});

it('uses the typed name for the masked sources and records it normalized', function () {
    cpfBase();
    cpfMaria();
    cpfMariaNaBase();

    Livewire::actingAs(cpfUsuario())->test(ConsultaCpf::class)
        ->set('cpf', '52998224725')
        ->set('nome', '  Mário   Santos ')
        ->call('consultar')
        ->assertSee('830005/2021')
        ->assertDontSee('830004/2021')
        ->assertDontSee('R$ 3.600,75') // a dívida é da Maria, não do Mário
        ->assertSee('Nenhuma inscrição em dívida ativa da União com este CPF parcial e nome');

    expect(ConsultaSensivel::query()->sole()->alvo)->toBe('nome:MARIO SANTOS');
});

it('uses the only Receita partner with the partial CPF when no source confirms a name', function () {
    cpfBase();
    cpfSocio('ANA LIMA', '***444777**', 2);
    DB::table('pf_minerarios')->insert(['cpf_meio' => '444777', 'nome' => 'ANA LIMA', 'nome_norm' => 'ANA LIMA', 'processo' => '830010/2022', 'fase' => 'Licenciamento']);

    Livewire::actingAs(cpfUsuario())->test(ConsultaCpf::class)
        ->set('cpf', '11144477735')
        ->call('consultar')
        ->assertDontSee('Escolha o nome acima')
        ->assertSee('Provável · CPF parcial + nome')
        ->assertSee('830010/2022')
        ->assertSee('nome em uso');
});

it('asks to choose the name when the CPF is only partial in the sources, and records the choice', function () {
    cpfBase();
    cpfSocio('JOAO PEREIRA', '***444777**', 2);
    cpfSocio('JOANA PERES', '***444777**', 1);
    DB::table('pf_minerarios')->insert(['cpf_meio' => '444777', 'nome' => 'JOAO PEREIRA', 'nome_norm' => 'JOAO PEREIRA', 'processo' => '830009/2022', 'fase' => 'Licenciamento']);
    $admin = cpfUsuario();

    $tela = Livewire::actingAs($admin)->test(ConsultaCpf::class)
        ->set('cpf', '11144477735')
        ->call('consultar')
        ->assertSee('Escolha o nome acima')
        ->assertSee('JOAO PEREIRA')
        ->assertSee('JOANA PERES')
        ->assertDontSee('830009/2022');

    $tela->call('escolherNome', 'JOAO PEREIRA')
        ->assertSee('830009/2022')
        ->assertSee('Nenhuma inscrição em dívida ativa da União com este CPF parcial e nome');

    expect(ConsultaSensivel::query()->orderBy('id')->pluck('alvo')->all())->toBe([null, 'nome:JOAO PEREIRA']);
});

it('with two confirmed spellings, takes the Receita partner only if he carries one of them — else offers the confirmed names', function () {
    cpfBase();
    cpfMaria();
    DB::table('pf_sancoes_cgu')->insert(['fonte' => 'cnep', 'cpf' => '52998224725', 'cpf_meio' => '982247', 'nome' => 'MARIA DE SOUZA', 'nome_norm' => 'MARIA DE SOUZA', 'categoria' => 'Multa', 'orgao' => 'CGU', 'data_inicio' => '2025-01-10']);
    cpfSocio('MARIO SANTOS', '***982247**'); // mesmo CPF parcial, nome que o CPF completo não confirma
    $admin = cpfUsuario();

    $tela = Livewire::actingAs($admin)->test(ConsultaCpf::class)
        ->set('cpf', '52998224725')
        ->call('consultar')
        ->assertSee('Escolha o nome acima')
        ->assertSee('usar este nome')
        ->assertDontSee('830005/2021'); // o do Mário não entra sozinho

    $tela->call('escolherNome', 'MARIA DE SOUZA')
        ->assertDontSee('Escolha o nome acima')
        ->assertSee('Nenhum processo minerário com este CPF parcial e nome');

    // Com a Maria Souza também na Receita, ela é a única candidata confirmada.
    cpfSocio('MARIA SOUZA', '***982247**', 2);
    Livewire::actingAs($admin)->test(ConsultaCpf::class)
        ->set('cpf', '52998224725')
        ->call('consultar')
        ->assertDontSee('Escolha o nome acima')
        ->assertSee('830004/2021');
});

it('lists aircraft by name only, as a possible match', function () {
    cpfMaria();
    DB::table('aeronave_cargas')->insert(['data_arquivo' => '2026-11-01', 'aeronaves' => 1, 'carregado_em' => now()]);
    DB::table('aeronaves')->insert(['marca' => 'PRTST', 'modelo' => '172S', 'fabricante' => 'CESSNA', 'ano_fabricacao' => 2010]);
    DB::table('aeronave_vinculos')->insert(['marca' => 'PRTST', 'papel' => 'proprietario', 'tipo' => 'PF', 'nome_norm' => 'MARIA SOUZA']);

    Livewire::actingAs(cpfUsuario())->test(ConsultaCpf::class)
        ->set('cpf', '52998224725')
        ->call('consultar')
        ->assertSee('Possível · só pelo nome')
        ->assertSee('PRTST')
        ->assertSee('o vínculo é só pelo nome');
});

it('never says "none" when the CNPJ base is down (Receita and PGFN not checked)', function () {
    cpfMaria(); // só as tabelas locais (a base CNPJ dos testes está fora)

    Livewire::actingAs(cpfUsuario())->test(ConsultaCpf::class)
        ->set('cpf', '52998224725')
        ->call('consultar')
        ->assertSee('Base CNPJ indisponível no momento — não consultado')
        ->assertSee('Dívida ativa de pessoa física indisponível no momento — não consultado')
        ->assertDontSee('Nenhuma inscrição em dívida ativa')
        ->assertSee('CEIS — Inidoneidade'); // as fontes locais seguem
});

it('degrades every source on its own and never writes the consulted CPF or name to the log', function () {
    Exceptions::fake();
    $logs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$logs): void {
        $logs[] = $m;
    });
    cpfMaria();
    Schema::drop('pf_sancoes_cgu');
    Schema::drop('pf_acoes_cvm');
    Schema::drop('pf_minerarios');

    Livewire::actingAs(cpfUsuario())->test(ConsultaCpf::class)
        ->set('cpf', '52998224725')
        ->set('nome', 'Mario Santos')
        ->call('consultar')
        ->assertOk()
        ->assertSee('Cópia das sanções indisponível no momento — não consultado')
        ->assertSee('Cópia da CVM indisponível no momento — não consultado')
        ->assertSee('Dívida ativa de pessoa física indisponível no momento — não consultado')
        ->assertSee('Não aparece como dona de usina.') // a ANEEL segue (a usina é da Maria, o nome aqui é outro)
        ->assertDontSee('PCH Aurora');

    // Nenhuma exceção reportada: o stack trace carregaria os argumentos (para('<cpf>', '<nome>')).
    Exceptions::assertNothingReported();

    $texto = collect($logs)->map(fn (MessageLogged $m): string => $m->message.' '.json_encode($m->context))->implode("\n");
    expect($texto)->toContain('sanções da CGU')
        ->toContain('ações da CVM')
        ->toContain('sócios da Receita')
        ->toContain('dívida ativa (PGFN)')
        ->toContain('direitos minerários (ANM)')
        ->not->toContain('52998224725')
        ->not->toContain('982247')
        ->not->toContain('MARIO')
        ->not->toContain('Mario');
});

it('reads nothing when a request is refused (invalid CPF or over the limit) and clears the previous result', function () {
    cpfMaria();
    $admin = cpfUsuario();
    $leituras = null;
    DB::listen(function ($q) use (&$leituras): void {
        if ($leituras !== null && str_contains($q->sql, 'pf_')) {
            $leituras++;
        }
    });

    $tela = Livewire::actingAs($admin)->test(ConsultaCpf::class)
        ->set('cpf', '52998224725')
        ->call('consultar')
        ->assertSee('CEIS — Inidoneidade');

    $tela->set('cpf', '529.982.247-26');
    $leituras = 0;
    $tela->call('consultar')->assertHasErrors('cpf')->assertDontSee('CEIS — Inidoneidade');
    expect($leituras)->toBe(0);

    $tela->set('cpf', '52998224725');
    for ($i = 0; $i < ConsultaCpf::POR_MINUTO; $i++) {
        RateLimiter::hit('consulta-cpf:'.$admin->id);
    }
    $leituras = 0;
    $tela->call('consultar')->assertHasErrors('cpf')->assertDontSee('CEIS — Inidoneidade');
    expect($leituras)->toBe(0)
        ->and(ConsultaSensivel::query()->count())->toBe(1);
});

it('says how many names share the partial CPF when the list is cut', function () {
    cpfBase();
    $linhas = [];
    for ($i = 0; $i <= BuscaPessoas::CANDIDATOS_POR_DOCUMENTO; $i++) {
        $linhas[] = ['cnpj_basico' => (string) (20000000 + $i), 'nome_socio' => sprintf('PESSOA %03d', $i), 'cnpj_cpf_do_socio' => '***444777**', 'identificador_de_socio' => '2'];
    }
    foreach (array_chunk($linhas, 100) as $lote) {
        DB::connection('cnpj')->table('socios')->insert($lote);
    }

    Livewire::actingAs(cpfUsuario())->test(ConsultaCpf::class)
        ->set('cpf', '11144477735')
        ->call('consultar')
        ->assertSee('Mostrando 200 de 201 nomes com este CPF parcial')
        ->assertSee('Escolha o nome acima');
});

it('treats spellings that normalize the same as one Receita candidate', function () {
    cpfBase();
    cpfSocio('ANA  LIMA', '***444777**');
    cpfSocio('Ana Lima', '***444777**');
    DB::table('pf_minerarios')->insert(['cpf_meio' => '444777', 'nome' => 'ANA LIMA', 'nome_norm' => 'ANA LIMA', 'processo' => '830011/2022', 'fase' => 'Licenciamento']);

    Livewire::actingAs(cpfUsuario())->test(ConsultaCpf::class)
        ->set('cpf', '11144477735')
        ->call('consultar')
        ->assertDontSee('Escolha o nome acima')
        ->assertSee('830011/2022');
});

it('rejects an invalid CPF without recording anything, and limits the consultations per minute', function () {
    $admin = cpfUsuario();

    Livewire::actingAs($admin)->test(ConsultaCpf::class)
        ->set('cpf', '529.982.247-26')
        ->call('consultar')
        ->assertHasErrors('cpf');
    expect(ConsultaSensivel::query()->count())->toBe(0);

    for ($i = 0; $i < ConsultaCpf::POR_MINUTO; $i++) {
        RateLimiter::hit('consulta-cpf:'.$admin->id);
    }
    Livewire::actingAs($admin)->test(ConsultaCpf::class)
        ->set('cpf', '52998224725')
        ->call('consultar')
        ->assertHasErrors('cpf');
    expect(ConsultaSensivel::query()->count())->toBe(0);
});

it('counts choosing a name against the same per-minute limit', function () {
    $admin = cpfUsuario();
    $tela = Livewire::actingAs($admin)->test(ConsultaCpf::class)->set('cpf', '52998224725')->call('consultar');
    expect(ConsultaSensivel::query()->count())->toBe(1);

    for ($i = 1; $i < ConsultaCpf::POR_MINUTO; $i++) {
        RateLimiter::hit('consulta-cpf:'.$admin->id);
    }

    $tela->call('escolherNome', 'MARIA SOUZA')->assertHasErrors('cpf');
    expect(ConsultaSensivel::query()->count())->toBe(1);
});

it('stops answering when the user loses the permission in the middle of the session', function () {
    $admin = cpfUsuario();
    $tela = Livewire::actingAs($admin)->test(ConsultaCpf::class);

    $admin->organization->forceFill(['interna' => false])->save();

    $tela->call('consultar')->assertForbidden(); // o hydrate barra antes de qualquer leitura
    expect(ConsultaSensivel::query()->count())->toBe(0);
});
