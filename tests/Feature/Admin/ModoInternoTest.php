<?php

declare(strict_types=1);

use App\Enums\BillingStatus;
use App\Enums\Role;
use App\Livewire\Admin\Organizations\Index as OrganizationIndex;
use App\Livewire\Admin\Organizations\Show as OrganizationShow;
use App\Livewire\Billing\Index as BillingIndex;
use App\Models\ApiAccessLog;
use App\Models\ChangeEvent;
use App\Models\ConsultaSensivel;
use App\Models\MonitoredCompany;
use App\Models\Organization;
use App\Models\Portfolio;
use App\Models\User;
use App\Notifications\CompanyChangeDetected;
use App\Services\Alerts\CompanyAlertNotifier;
use App\Services\Sensiveis\AuditoriaSensivel;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

function internoUsuario(bool $interna, Role $papel = Role::Admin, bool $suspensa = false): User
{
    $org = Organization::factory()->create();
    $org->forceFill(['interna' => $interna, 'suspended_at' => $suspensa ? now() : null])->save();

    $user = User::factory()->for($org)->create();
    $user->forceFill(['role' => $papel])->save();

    return $user->fresh();
}

function internoSuperAdmin(?Organization $org = null): User
{
    $user = User::factory()->for($org ?? Organization::factory()->create())->create();
    $user->forceFill(['is_super_admin' => true])->save();

    return $user->fresh();
}

it('lets only admins of an internal organization and the super-admin see sensitive data', function () {
    $auditoria = app(AuditoriaSensivel::class);

    expect($auditoria->pode(internoUsuario(true)))->toBeTrue()
        ->and($auditoria->pode(internoUsuario(true, Role::User)))->toBeFalse() // usuário comum da interna
        ->and($auditoria->pode(internoUsuario(false)))->toBeFalse() // admin de organização externa
        ->and($auditoria->pode(internoUsuario(true, suspensa: true)))->toBeFalse() // interna suspensa
        ->and($auditoria->pode(internoSuperAdmin()))->toBeTrue() // super-admin, mesmo fora de org interna
        ->and($auditoria->pode(null))->toBeFalse();
});

it('records every release of sensitive data, and nothing when the user may not see it', function () {
    $auditoria = app(AuditoriaSensivel::class);
    $admin = internoUsuario(true);

    expect($auditoria->liberar($admin, 'consulta_cpf', '123.456.789-09'))->toBeTrue()
        ->and($auditoria->liberar(internoUsuario(false), 'consulta_cpf', '12345678909'))->toBeFalse()
        ->and($auditoria->liberar($admin, 'socios_devedora', alvo: 'cnpj:11222333000181'))->toBeTrue();

    $registros = ConsultaSensivel::query()->orderBy('id')->get();
    expect($registros)->toHaveCount(2)
        ->and($registros[0]->cpf)->toBe('12345678909')
        ->and($registros[0]->user_id)->toBe($admin->id)
        ->and($registros[0]->user_email)->toBe($admin->email)
        ->and($registros[0]->organization_id)->toBe($admin->organization_id)
        ->and($registros[0]->contexto)->toBe('consulta_cpf')
        ->and($registros[0]->impersonator_id)->toBeNull()
        ->and($registros[1]->cpf)->toBeNull()
        ->and($registros[1]->alvo)->toBe('cnpj:11222333000181');
});

it('keeps saying who consulted after the user deletes the account, and the trail cannot be edited or erased', function () {
    $admin = internoUsuario(true);
    app(AuditoriaSensivel::class)->liberar($admin, 'consulta_cpf', '12345678909');
    $email = $admin->email;
    $nome = $admin->name;

    $admin->delete();

    $registro = ConsultaSensivel::query()->sole();
    expect($registro->user_email)->toBe($email)
        ->and($registro->user_nome)->toBe($nome)
        ->and(fn () => $registro->forceFill(['cpf' => '00000000000'])->save())->toThrow(LogicException::class)
        ->and(fn () => $registro->delete())->toThrow(LogicException::class)
        ->and(ConsultaSensivel::query()->sole()->cpf)->toBe('12345678909');
});

it('records the super-admin when the consultation happens while impersonating', function () {
    $superAdmin = internoSuperAdmin();
    $admin = internoUsuario(true);

    test()->actingAs($admin)->withSession(['impersonator_id' => $superAdmin->id]);
    request()->setLaravelSession(app('session.store'));
    app('session.store')->put('impersonator_id', $superAdmin->id);

    app(AuditoriaSensivel::class)->liberar($admin, 'consulta_cpf', '12345678909');

    $registro = ConsultaSensivel::query()->sole();
    expect($registro->user_id)->toBe($admin->id)
        ->and($registro->impersonator_id)->toBe($superAdmin->id)
        ->and($registro->impersonator_email)->toBe($superAdmin->email);
});

it('lets the super-admin mark an organization as internal (and back), never anyone else', function () {
    $org = Organization::factory()->create();
    $superAdmin = internoSuperAdmin();

    Livewire::actingAs($superAdmin)->test(OrganizationShow::class, ['organization' => $org])
        ->call('setInterna', true)
        ->assertSee('Interna · vê dados sensíveis');
    expect($org->fresh()->isInterna())->toBeTrue();

    Livewire::actingAs($superAdmin)->test(OrganizationShow::class, ['organization' => $org])->call('setInterna', false);
    expect($org->fresh()->isInterna())->toBeFalse();

    $org->fill(['interna' => true]);
    expect($org->isInterna())->toBeFalse(); // fora do $fillable

    Livewire::actingAs(internoUsuario(true))->test(OrganizationShow::class, ['organization' => $org])->assertForbidden();
});

it('turns the plans off for the internal tool: no billing screen, no plan picker, no quota, no plan texts', function () {
    config()->set('plans.ativos', false);
    $admin = internoUsuario(true);
    $org = Organization::factory()->create();
    $org->forceFill(['suspended_at' => now()])->save();

    test()->actingAs($admin)->get(route('dashboard'))->assertOk()->assertDontSee(route('billing.index'), false);
    Livewire::actingAs($admin)->test(BillingIndex::class)->assertNotFound();
    expect($admin->organization->maxMonitoredCompanies())->toBe(100000);

    // O seletor de plano some e não age: trocar de plano criaria cobrança e tiraria a suspensão.
    Livewire::actingAs(internoSuperAdmin())->test(OrganizationShow::class, ['organization' => $org])
        ->assertDontSee('Define a quota de CNPJs')
        ->call('setPlan', 'business')
        ->assertNotFound();
    expect($org->fresh()->isSuspended())->toBeTrue();

    $portfolio = Portfolio::factory()->for($admin->organization)->create();
    test()->actingAs($admin)->get(route('portfolios.show', $portfolio))->assertOk()->assertDontSee('CNPJs</span>', false)->assertDontSee('Plano Free');

    config()->set('plans.ativos', true);
    test()->actingAs($admin)->get(route('dashboard'))->assertSee(route('billing.index'), false);
});

it('ignores Asaas billing events with the plans off (never suspends nor downgrades), but still requires the token', function () {
    config()->set('asaas.webhook_token', 'token-teste');
    $org = Organization::factory()->create();
    $org->forceFill(['asaas_subscription_id' => 'sub_x', 'billing_status' => BillingStatus::Active->value])->save();
    $evento = ['event' => 'PAYMENT_OVERDUE', 'payment' => ['subscription' => 'sub_x']];

    config()->set('plans.ativos', false);
    test()->postJson('/webhooks/asaas', $evento, ['asaas-access-token' => 'token-teste'])->assertNoContent();
    test()->postJson('/webhooks/asaas', $evento, ['asaas-access-token' => 'errado'])->assertForbidden();
    expect($org->fresh()->isSuspended())->toBeFalse()
        ->and($org->fresh()->billing_status)->toBe(BillingStatus::Active);

    // Prova de que o evento suspenderia com os planos ligados.
    config()->set('plans.ativos', true);
    test()->postJson('/webhooks/asaas', $evento, ['asaas-access-token' => 'token-teste'])->assertNoContent();
    expect($org->fresh()->isSuspended())->toBeTrue();
});

it('keeps a suspended (blocked) organization out, but never the super-admin who belongs to it', function () {
    $bloqueada = Organization::factory()->create();
    $bloqueada->forceFill(['suspended_at' => now()])->save();
    $membro = User::factory()->for($bloqueada)->create();
    $superAdmin = internoSuperAdmin($bloqueada);

    test()->actingAs($membro)->get(route('dashboard'))->assertRedirect(route('login'));
    test()->actingAs($superAdmin)->get(route('dashboard'))->assertOk();
    expect(app(AuditoriaSensivel::class)->pode($superAdmin))->toBeTrue();
});

it('blocks the API tokens of a suspended organization too (never the super-admin)', function () {
    $org = Organization::factory()->create();
    $org->forceFill(['suspended_at' => now()])->save();
    $membro = User::factory()->for($org)->create();
    $superAdmin = internoSuperAdmin($org);

    $token = $membro->createToken('teste', ['*'])->plainTextToken;
    test()->withToken($token)->getJson('/api/cnpj/11222333000181')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'organizacao_suspensa');

    app('auth')->forgetGuards();
    $tokenSuper = $superAdmin->createToken('n8n', ['vigilancia:osint'])->plainTextToken;
    // Passa pelo bloqueio e chega à consulta (a base CNPJ dos testes está fora: 503).
    test()->withToken($tokenSuper)->getJson('/api/v1/vigilancia/cnpjs/11222333000181')->assertStatus(503);
});

it('does not send monitoring alerts to a blocked organization (only to its super-admin)', function () {
    Notification::fake();
    Queue::fake();
    $org = Organization::factory()->create();
    $org->forceFill(['suspended_at' => now(), 'webhook_url' => 'https://exemplo.test/hook', 'webhook_secret' => 'segredo'])->save();
    $membro = User::factory()->for($org)->create();
    $superAdmin = internoSuperAdmin($org);
    $company = MonitoredCompany::factory()->for(Portfolio::factory()->for($org))->create();
    $evento = ChangeEvent::factory()->for($company, 'monitoredCompany')->make();

    app(CompanyAlertNotifier::class)->notify($company, 'EMPRESA X', new EloquentCollection([$evento]));

    Notification::assertNotSentTo($membro, CompanyChangeDetected::class);
    Notification::assertSentTo($superAdmin, CompanyChangeDetected::class);
    Queue::assertNothingPushed(); // sem webhook de saída
});

it('refuses (and does not record) a CPF out of the 11-digit format', function () {
    $admin = internoUsuario(true);

    expect(app(AuditoriaSensivel::class)->liberar($admin, 'consulta_cpf', '1234567890'))->toBeFalse()
        ->and(app(AuditoriaSensivel::class)->liberar($admin, 'consulta_cpf', '***.456.789-**'))->toBeFalse()
        ->and(ConsultaSensivel::query()->count())->toBe(0);
});

it('records the super-admin when impersonating through the admin screen', function () {
    $superAdmin = internoSuperAdmin();
    $admin = internoUsuario(true);

    Livewire::actingAs($superAdmin)->test(OrganizationShow::class, ['organization' => $admin->organization])
        ->call('impersonate', $admin->id);
    expect(session('impersonator_id'))->toBe($superAdmin->id);
    request()->setLaravelSession(app('session.store')); // a requisição do teste não traz a sessão (a do Livewire, sim)

    app(AuditoriaSensivel::class)->liberar(auth()->user(), 'consulta_cpf', '12345678909');

    expect(ConsultaSensivel::query()->sole()->impersonator_email)->toBe($superAdmin->email);
});

it('shows the internal badge on the organizations list', function () {
    $org = Organization::factory()->create(['name' => 'Moveedu Teste']);
    $org->forceFill(['interna' => true])->save();

    Livewire::actingAs(internoSuperAdmin())->test(OrganizationIndex::class)
        ->assertSee('Moveedu Teste')
        ->assertSee('Interna');
});

it('answers 403 to a blocked member on the OSINT API and logs it', function () {
    $org = Organization::factory()->create();
    $org->forceFill(['suspended_at' => now()])->save();
    $membro = User::factory()->for($org)->create();
    $token = $membro->createToken('osint', ['vigilancia:osint'])->plainTextToken;

    test()->withToken($token)->getJson('/api/v1/vigilancia/cnpjs/11222333000181')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'organizacao_suspensa');

    expect(ApiAccessLog::query()->latest('id')->first()?->status)->toBe(403);
});

it('drops queued alerts of an organization blocked after they were queued', function () {
    $org = Organization::factory()->create();
    $membro = User::factory()->for($org)->create();
    $company = MonitoredCompany::factory()->for(Portfolio::factory()->for($org))->create();
    $notificacao = new CompanyChangeDetected($company, 'EMPRESA X', new EloquentCollection([ChangeEvent::factory()->for($company, 'monitoredCompany')->make()]));

    expect($notificacao->shouldSend($membro, 'mail'))->toBeTrue();

    $org->forceFill(['suspended_at' => now()])->save();
    expect($notificacao->shouldSend($membro->fresh(), 'mail'))->toBeFalse()
        ->and($notificacao->shouldSend(internoSuperAdmin($org), 'mail'))->toBeTrue();
});
