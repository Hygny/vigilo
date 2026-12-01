<?php

declare(strict_types=1);

use App\Livewire\Empresas\AtivosRegistrados;
use App\Models\Organization;
use App\Models\User;
use App\Services\Admin\StatusRotinas;
use App\Services\Bens\InpiAtivosLookup;
use Livewire\Livewire;

function inpiUsuario(): User
{
    return User::factory()->for(Organization::factory())->create();
}

it('lists patents, industrial designs and software of the company (in force first) and only counts the dead ones', function () {
    useCnpjSqlite();
    createInpiTables();
    seedRegistroInpi('11222333000181', 'patente', 'PI0000001', 'pedido', 'FREIO REGENERATIVO', '2024-05-01');
    seedRegistroInpi('11222333000181', 'patente', 'PI0000002', 'em_vigor', 'MOTOR DE COMBUSTÃO', '2015-03-01');
    seedRegistroInpi('11222333000181', 'patente', 'PI0000003', 'extinto', 'PATENTE VELHA', '1990-01-01');
    seedRegistroInpi('11222333000262', 'desenho', '302020000001', 'em_vigor', 'GARRAFA'); // filial: mesma empresa
    seedRegistroInpi('11222333000181', 'programa', '512026000001', 'em_vigor', 'SISTEMA AURORA');
    seedRegistroInpi('44555666000100', 'patente', 'PI0000009', 'em_vigor', 'DE OUTRA EMPRESA');

    Livewire::actingAs(inpiUsuario())->test(AtivosRegistrados::class, ['cnpj' => '11222333000181'])
        ->assertSee('1 patente(s) em vigor')
        ->assertSee('1 desenho(s) industrial(is) em vigor')
        ->assertSee('1 programa(s) registrado(s)')
        ->assertSeeInOrder(['MOTOR DE COMBUSTÃO', 'patente concedida', 'FREIO REGENERATIVO', 'pedido em andamento'])
        ->assertSee('+ 1 extinto(s) ou arquivado(s), não listados.')
        ->assertDontSee('PATENTE VELHA')
        ->assertSee('GARRAFA')
        ->assertSee('registro concedido')
        ->assertSee('SISTEMA AURORA')
        ->assertDontSee('DE OUTRA EMPRESA')
        ->assertSee('A situação vem dos despachos publicados na RPI');
});

it('says "none" only when the INPI copy was read, and "not checked" before it is loaded or with the base down', function () {
    useCnpjSqlite();
    createInpiTables();

    Livewire::actingAs(inpiUsuario())->test(AtivosRegistrados::class, ['cnpj' => '11222333000181'])
        ->assertSee('Cópia do INPI indisponível no momento') // nunca carregada
        ->assertDontSee('Nenhuma patente');

    seedRegistroInpi('44555666000100', 'patente', 'PI0000009', 'em_vigor');
    Livewire::actingAs(inpiUsuario())->test(AtivosRegistrados::class, ['cnpj' => '11222333000181'])
        ->assertSee('Nenhuma patente em vigor ou pedido em andamento em nome desta empresa')
        ->assertSee('Nenhum desenho industrial em vigor')
        ->assertSee('Nenhum programa em vigor');
});

it('says "not checked" for the INPI when the CNPJ base is down', function () {
    // base CNPJ dos testes fora (porta 1)
    Livewire::actingAs(inpiUsuario())->test(AtivosRegistrados::class, ['cnpj' => '11222333000181'])
        ->assertSee('Cópia do INPI indisponível no momento')
        ->assertDontSee('Nenhuma patente');
});

it('records the weekly INPI copy routine and shows it on the admin card', function () {
    useCnpjSqlite();
    createInpiTables();
    seedRegistroInpi('11222333000181', 'patente', 'PI0000001', 'em_vigor');

    test()->artisan('vigilo:rotina', ['tipo' => 'inpi_ativos', 'resultado' => 'ok', '--message' => 'patentes, desenhos e programas do INPI carregados'])->assertSuccessful();

    $linha = collect(app(StatusRotinas::class)->todas())->firstWhere('nome', 'Patentes, desenhos e programas do INPI (cópia)');

    expect($linha?->situacao)->toBe('ok')
        ->and($linha?->detalhe)->toContain('1 registros de empresas, cópia de 30/11/2026.');
});

it('applies the protection deadline when reading: past it, granted is extinct and a pending one is archived', function () {
    useCnpjSqlite();
    createInpiTables();
    seedRegistroInpi('11222333000181', 'patente', 'PI0000001', 'em_vigor', 'MOTOR ATUAL', '2015-01-01', prazoAte: '2035-01-01', concessao: '2020-01-01');
    seedRegistroInpi('11222333000181', 'patente', 'PI0000002', 'em_vigor', 'MOTOR VENCIDO', '2000-01-01', prazoAte: '2020-01-01', concessao: '2005-01-01');
    seedRegistroInpi('11222333000181', 'patente', 'PI0000003', 'pedido', 'PEDIDO VENCIDO', '2000-01-01', prazoAte: '2020-01-01');

    Livewire::actingAs(inpiUsuario())->test(AtivosRegistrados::class, ['cnpj' => '11222333000181'])
        ->assertSee('1 patente(s) em vigor')
        ->assertSee('MOTOR ATUAL')
        ->assertSee('concedido em 01/01/2020')
        ->assertSee('protegido até 01/01/2035')
        ->assertDontSee('MOTOR VENCIDO')
        ->assertDontSee('PEDIDO VENCIDO')
        ->assertSee('+ 2 extinto(s) ou arquivado(s), não listados.');

    $ativos = app(InpiAtivosLookup::class)->ativosDaEmpresa('11222333000181', 100);
    expect(array_map(fn ($r) => $r->numero, $ativos))->toBe(['PI0000001']);
});
