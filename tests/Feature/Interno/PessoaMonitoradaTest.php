<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Jobs\SincronizarPessoaJob;
use App\Livewire\Pessoas\ConsultaCpf;
use App\Livewire\Recuperacao\Index as RecuperacaoIndex;
use App\Livewire\Recuperacao\Pessoas;
use App\Models\ConsultaSensivel;
use App\Models\MaintenanceRun;
use App\Models\Organization;
use App\Models\PessoaMonitorada;
use App\Models\PessoaMonitoradaAlerta;
use App\Models\PessoaMonitoradaItem;
use App\Models\User;
use App\Notifications\PessoasMonitoradasNovidades;
use App\Services\Bens\AeronavesLookup;
use App\Services\Pessoas\PessoaMonitor;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

function pmUsuario(?Organization $org = null, bool $interna = true, Role $papel = Role::Admin): User
{
    if ($org === null) {
        $org = Organization::factory()->create();
        $org->forceFill(['interna' => $interna])->save();
    }
    $user = User::factory()->for($org)->create();
    $user->forceFill(['role' => $papel])->save();

    return $user->fresh();
}

/** Base CNPJ (SQLite): Maria Souza (***982247**) sócia da PADARIA AURORA. */
function pmBase(): void
{
    useCnpjSqlite();
    $schema = Schema::connection('cnpj');
    $schema->create('socios', function (Blueprint $t): void {
        foreach (['cnpj_basico', 'nome_socio', 'cnpj_cpf_do_socio', 'identificador_de_socio'] as $c) {
            $t->string($c)->nullable();
        }
    });
    $schema->create('empresas', function (Blueprint $t): void {
        $t->string('cnpj_basico');
        $t->string('razao_social')->nullable();
    });
    pmSocia('11222333', 'PADARIA AURORA LTDA', 'MARIA SOUZA');
}

function pmSocia(string $basico, string $razao, string $nome, string $documento = '***982247**'): void
{
    $db = DB::connection('cnpj');
    $db->table('socios')->insert(['cnpj_basico' => $basico, 'nome_socio' => $nome, 'cnpj_cpf_do_socio' => $documento, 'identificador_de_socio' => '2']);
    if ($db->table('empresas')->where('cnpj_basico', $basico)->doesntExist()) {
        $db->table('empresas')->insert(['cnpj_basico' => $basico, 'razao_social' => $razao]);
    }
}

/** Cópias locais carregadas, com os bens de hoje da Maria (e um homônimo de CPF parcial). */
function pmCopias(): void
{
    foreach (['anm', 'aneel', 'cvm'] as $fonte) {
        DB::table('fontes_bens_cargas')->insert(['fonte' => $fonte, 'versao' => 'v1', 'linhas' => 1, 'carregado_em' => now()]);
    }
    DB::table('pf_acoes_cvm')->insert(['cpf' => '52998224725', 'cpf_meio' => '982247', 'nome' => 'Maria Souza', 'nome_norm' => 'MARIA SOUZA', 'cnpj_companhia' => '11444777000161', 'companhia' => 'BRASIL ACUCAR SA', 'percentual' => 3, 'controlador' => false, 'direta' => true]);
    DB::table('pf_minerarios')->insert(['cpf_meio' => '982247', 'nome' => 'Maria Souza', 'nome_norm' => 'MARIA SOUZA', 'processo' => '830004/2021', 'fase' => 'Autorização de Pesquisa']);
}

function pmMaria(Organization $org): PessoaMonitorada
{
    [$pessoa] = app(PessoaMonitor::class)->monitorar($org->id, '529.982.247-25', 'Maria Souza', null);

    return $pessoa;
}

it('monitors the consulted person from the CPF screen — CPF stored encrypted, recorded, baseline queued, no duplicates', function () {
    Queue::fake();
    pmCopias();
    $admin = pmUsuario();

    $tela = Livewire::actingAs($admin)->test(ConsultaCpf::class)
        ->set('cpf', '52998224725')
        ->call('consultar')
        ->assertSee('Monitorar esta pessoa')
        ->call('monitorar', 'Maria Souza')
        ->assertSee('Pessoa monitorada: a partir de agora avisamos')
        ->assertSee('monitorada desde');

    $pessoa = PessoaMonitorada::query()->sole();
    expect($pessoa->organization_id)->toBe($admin->organization_id)
        ->and($pessoa->cpf)->toBe('52998224725')
        ->and($pessoa->cpf_meio)->toBe('982247')
        ->and($pessoa->nome_norm)->toBe('MARIA SOUZA')
        ->and(DB::table('pessoas_monitoradas')->value('cpf'))->not->toContain('52998224725'); // cifrado no banco
    Queue::assertPushed(SincronizarPessoaJob::class, fn (SincronizarPessoaJob $j): bool => $j->pessoaMonitoradaId === $pessoa->id);
    expect(ConsultaSensivel::query()->where('contexto', 'monitorar_pf')->sole()->cpf)->toBe('52998224725');

    $tela->call('monitorar', 'MARIA  SOUZA')->assertSee('já era monitorada');
    expect(PessoaMonitorada::query()->count())->toBe(1);
});

it('records a baseline without alerting, then alerts only the NEW assets of that person — mail without personal data, only to who may see', function () {
    Notification::fake();
    pmBase();
    pmCopias();
    $admin = pmUsuario();
    $comum = pmUsuario($admin->organization, papel: Role::User);
    $pessoa = pmMaria($admin->organization);

    (new SincronizarPessoaJob($pessoa->id))->handle(app(PessoaMonitor::class));

    expect(PessoaMonitoradaItem::query()->orderBy('tipo')->pluck('chave', 'tipo')->all())->toBe([
        PessoaMonitor::ACAO => '11444777000161',
        PessoaMonitor::MINERARIO => '830004/2021:pesquisa',
        PessoaMonitor::PARTICIPACAO => '11222333',
    ])->and(PessoaMonitoradaAlerta::query()->count())->toBe(0)
        ->and($pessoa->fresh()->tiposSincronizados())->not->toContain(PessoaMonitor::AERONAVE); // cópia do RAB nunca carregada

    // Bens novos dela + um processo novo de outra pessoa com o mesmo CPF parcial.
    pmSocia('55666777', 'NOVA EMPRESA LTDA', 'Maria Souza ');
    DB::table('pf_minerarios')->insert([
        ['cpf_meio' => '982247', 'nome' => 'MARIA SOUZA', 'nome_norm' => 'MARIA SOUZA', 'processo' => '830099/2022', 'fase' => 'Licenciamento'],
        ['cpf_meio' => '982247', 'nome' => 'MARIO SANTOS', 'nome_norm' => 'MARIO SANTOS', 'processo' => '830100/2022', 'fase' => 'Licenciamento'],
    ]);
    DB::table('pf_usinas')->insert(['cpf_meio' => '982247', 'nome' => 'MARIA SOUZA', 'nome_norm' => 'MARIA SOUZA', 'ceg' => 'PCH.PH.MG.000009-0.1', 'usina' => 'PCH Nova', 'participacao' => 10]);
    pmSocia('88777666', 'EMPRESA DO MARIO LTDA', 'MARIO SANTOS');

    test()->artisan('vigilo:varrer-pessoas')->assertSuccessful();

    expect(PessoaMonitoradaAlerta::query()->orderBy('tipo')->pluck('descricao')->all())->toBe([
        'Direito minerário 830099/2022 — Licenciamento',
        'Sócia(o) de NOVA EMPRESA LTDA',
        'Participação em usina: 10,00% de PCH Nova',
    ])->and($pessoa->fresh()->synced_at)->not->toBeNull()
        ->and(MaintenanceRun::ultima(MaintenanceRun::KIND_PESSOAS)?->isSuccess())->toBeTrue();

    Notification::assertSentTo($admin, PessoasMonitoradasNovidades::class, function (PessoasMonitoradasNovidades $n) use ($admin): bool {
        $mail = $n->toMail($admin);
        $texto = $mail->subject.' '.implode(' ', $mail->introLines);

        return $n->total === 3 && ! str_contains($texto, 'MARIA') && ! str_contains($texto, 'Maria') && ! str_contains($texto, '982247');
    });
    Notification::assertNotSentTo($comum, PessoasMonitoradasNovidades::class);

    // A 2ª rodada não repete o alerta.
    test()->artisan('vigilo:varrer-pessoas', ['--all' => true])->assertSuccessful();
    expect(PessoaMonitoradaAlerta::query()->count())->toBe(3);
});

it('keeps the known items and does not count the day when the CNPJ base is down — without CPF or name in the log', function () {
    Exceptions::fake();
    $logs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$logs): void {
        $logs[] = $m;
    });
    pmCopias(); // base CNPJ dos testes fora
    $pessoa = pmMaria(pmUsuario()->organization);

    test()->artisan('vigilo:varrer-pessoas')->assertSuccessful();

    $pessoa->refresh();
    expect($pessoa->synced_at)->toBeNull() // a 2ª passada tenta de novo
        ->and($pessoa->tiposSincronizados())->toContain(PessoaMonitor::MINERARIO)
        ->and($pessoa->tiposSincronizados())->not->toContain(PessoaMonitor::PARTICIPACAO)
        ->and(PessoaMonitoradaAlerta::query()->count())->toBe(0);

    Exceptions::assertNothingReported();
    $texto = collect($logs)->map(fn (MessageLogged $m): string => $m->message.' '.json_encode($m->context))->implode("\n");
    expect($texto)->toContain('Pessoa monitorada: participacao')
        ->not->toContain('982247')
        ->not->toContain('52998224725')
        ->not->toContain('MARIA');
});

it('lists the people and the new assets only to who may see — masked CPF, recorded — and lets them mark as seen or stop', function () {
    $admin = pmUsuario();
    $pessoa = pmMaria($admin->organization);
    $pessoa->alertas()->create(['tipo' => PessoaMonitor::MINERARIO, 'chave' => '830099/2022', 'descricao' => 'Direito minerário 830099/2022 — Licenciamento', 'grave' => false, 'detectado_em' => now()]);
    $outra = pmMaria(pmUsuario()->organization); // a mesma pessoa monitorada por OUTRA organização

    $tela = Livewire::actingAs($admin)->test(Pessoas::class)
        ->assertSee('Maria Souza')
        ->assertSee('***.982.247-**')
        ->assertDontSee('529.982.247-25')
        ->assertDontSee('52998224725')
        ->assertSee('Direito minerário 830099/2022 — Licenciamento')
        ->assertSee('novo')
        ->assertSee('Pessoas (1)');
    expect(ConsultaSensivel::query()->where('contexto', 'pessoas_monitoradas')->sole()->alvo)->toBe('org:'.$admin->organization_id);

    $tela->call('marcarVistos');
    expect(PessoaMonitoradaAlerta::query()->whereNull('visto_em')->count())->toBe(0);

    Livewire::actingAs($admin)->test(Pessoas::class)->call('parar', $outra->id)->assertNotFound(); // de outra organização
    Livewire::actingAs($admin)->test(Pessoas::class)->call('parar', $pessoa->id)->assertSee('Monitoramento desligado');
    expect(PessoaMonitorada::query()->pluck('id')->all())->toBe([$outra->id])
        ->and(PessoaMonitoradaAlerta::query()->count())->toBe(0);

    Livewire::actingAs(pmUsuario(interna: false))->test(Pessoas::class)->assertForbidden();
    Livewire::actingAs(pmUsuario($admin->organization, papel: Role::User))->test(Pessoas::class)->assertForbidden();
});

it('alerts when a research permit becomes a mining title — highlighted — and forgets an item only after 3 absent rounds', function () {
    Notification::fake();
    pmCopias();
    $pessoa = pmMaria(pmUsuario()->organization);
    (new SincronizarPessoaJob($pessoa->id))->handle(app(PessoaMonitor::class));

    DB::table('pf_minerarios')->where('processo', '830004/2021')->update(['fase' => 'Concessão de Lavra']);
    test()->artisan('vigilo:varrer-pessoas', ['--all' => true])->assertSuccessful();

    $alerta = PessoaMonitoradaAlerta::query()->sole();
    expect($alerta->chave)->toBe('830004/2021:titulo')
        ->and($alerta->grave)->toBeTrue();

    // O item da fase antiga (pesquisa) some da fonte: esquecido só na 3ª rodada seguida sem ele.
    $antigo = fn (): ?PessoaMonitoradaItem => PessoaMonitoradaItem::query()->where('chave', '830004/2021:pesquisa')->first();
    expect($antigo()?->ausencias)->toBe(1);
    test()->artisan('vigilo:varrer-pessoas', ['--all' => true]);
    expect($antigo()?->ausencias)->toBe(2);
    test()->artisan('vigilo:varrer-pessoas', ['--all' => true]);
    expect($antigo())->toBeNull()
        ->and(PessoaMonitoradaAlerta::query()->count())->toBe(1);
});

it('treats a list at the cap (Receita partners, aircraft) as incomplete — no baseline, no alert', function () {
    pmBase();
    $db = DB::connection('cnpj');
    foreach (array_chunk(range(1, PessoaMonitor::LIMITE_SOCIOS + 1), 500) as $lote) {
        $db->table('socios')->insert(array_map(fn (int $i): array => ['cnpj_basico' => (string) (30000000 + $i), 'nome_socio' => 'HOMONIMO '.$i, 'cnpj_cpf_do_socio' => '***982247**', 'identificador_de_socio' => '2'], $lote));
    }
    DB::table('aeronave_cargas')->insert(['data_arquivo' => '2026-11-01', 'aeronaves' => 200, 'carregado_em' => now()]);
    foreach (array_chunk(range(1, AeronavesLookup::LIMITE), 100) as $lote) {
        DB::table('aeronaves')->insert(array_map(fn (int $i): array => ['marca' => sprintf('PR%03d', $i)], $lote));
        DB::table('aeronave_vinculos')->insert(array_map(fn (int $i): array => ['marca' => sprintf('PR%03d', $i), 'papel' => 'proprietario', 'tipo' => 'PF', 'nome_norm' => 'MARIA SOUZA'], $lote));
    }
    $pessoa = pmMaria(pmUsuario()->organization);

    (new SincronizarPessoaJob($pessoa->id))->handle(app(PessoaMonitor::class));

    expect($pessoa->fresh()->tiposSincronizados())->not->toContain(PessoaMonitor::PARTICIPACAO)
        ->not->toContain(PessoaMonitor::AERONAVE)
        ->and(PessoaMonitoradaItem::query()->count())->toBe(0);
});

it('aborts the round after consecutive failures, and records it as failed', function () {
    config()->set('risco.sweep.max_consecutive_failures', 2);
    $org = pmUsuario()->organization;
    foreach (['Maria Souza', 'Ana Lima', 'Joao Pereira'] as $nome) {
        app(PessoaMonitor::class)->monitorar($org->id, '52998224725', $nome, null);
    }
    // base CNPJ dos testes fora: cada pessoa falha na participação societária

    test()->artisan('vigilo:varrer-pessoas')->assertFailed();

    expect(MaintenanceRun::ultima(MaintenanceRun::KIND_PESSOAS)?->isSuccess())->toBeFalse()
        ->and(PessoaMonitorada::query()->whereNotNull('synced_at')->count())->toBe(0);
});

it('stops answering the people screen when the user loses the permission in the middle of the session', function () {
    $admin = pmUsuario();
    $tela = Livewire::actingAs($admin)->test(Pessoas::class);

    $admin->organization->forceFill(['interna' => false])->save();

    $tela->call('marcarVistos')->assertForbidden();
});

it('shows the shortcut in the Recovery menu only to who may see sensitive data', function () {
    Livewire::actingAs(pmUsuario())->test(RecuperacaoIndex::class)->assertSee(route('recuperacao.pessoas'), false);
    Livewire::actingAs(pmUsuario(interna: false))->test(RecuperacaoIndex::class)->assertDontSee(route('recuperacao.pessoas'), false);
});
