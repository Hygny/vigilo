<?php

declare(strict_types=1);

use App\Http\Controllers\AsaasWebhookController;
use App\Http\Controllers\CompanyDossieController;
use App\Http\Controllers\StopImpersonationController;
use App\Livewire\Admin\Organizations\Index as AdminOrganizations;
use App\Livewire\Admin\Organizations\Show as AdminOrganizationShow;
use App\Livewire\Admin\Users;
use App\Livewire\Alerts\Inbox;
use App\Livewire\Billing\Index as Billing;
use App\Livewire\Companies\Graph as CompanyGraph;
use App\Livewire\Companies\RecuperacaoPagina as CompanyRecuperacao;
use App\Livewire\Companies\Show as CompanyShow;
use App\Livewire\Dashboard;
use App\Livewire\Empresas\Busca as EmpresasBusca;
use App\Livewire\Empresas\Grafo as EmpresasGrafo;
use App\Livewire\Empresas\Perfil as EmpresasPerfil;
use App\Livewire\Empresas\Recuperacao as EmpresasRecuperacao;
use App\Livewire\Integrations\Index as Integrations;
use App\Livewire\Pessoas\Busca as PessoasBusca;
use App\Livewire\Pessoas\ConsultaCpf as PessoasConsultaCpf;
use App\Livewire\Pessoas\Grafo as PessoasGrafo;
use App\Livewire\Pessoas\Perfil as PessoasPerfil;
use App\Livewire\Portfolios\Index as PortfolioIndex;
use App\Livewire\Portfolios\Show as PortfolioShow;
use App\Livewire\Recuperacao\Index as RecuperacaoIndex;
use App\Livewire\Recuperacao\Pessoas as RecuperacaoPessoas;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/login');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', Dashboard::class)->name('dashboard');

    Route::get('portfolios', PortfolioIndex::class)->name('portfolios.index');
    Route::get('portfolios/{portfolio}', PortfolioShow::class)->name('portfolios.show');

    Route::get('companies/{company}', CompanyShow::class)->name('companies.show');
    Route::get('companies/{company}/grafo', CompanyGraph::class)->name('companies.graph');
    Route::get('companies/{company}/recuperacao', CompanyRecuperacao::class)->name('companies.recuperacao');
    Route::get('companies/{company}/dossie', CompanyDossieController::class)->name('companies.dossie');

    Route::get('alerts', Inbox::class)->name('alerts.index');

    // Busca por nome e perfil de QUALQUER empresa da base CNPJ (não só da carteira).
    Route::get('empresas', EmpresasBusca::class)->name('empresas.busca');
    Route::get('empresas/{cnpj}', EmpresasPerfil::class)->where('cnpj', '[0-9]{14}')->name('empresas.perfil');
    Route::get('empresas/{cnpj}/grafo', EmpresasGrafo::class)->where('cnpj', '[0-9]{14}')->name('empresas.grafo');
    Route::get('empresas/{cnpj}/recuperacao', EmpresasRecuperacao::class)->where('cnpj', '[0-9]{14}')->name('empresas.recuperacao');

    Route::get('recuperacao', RecuperacaoIndex::class)->name('recuperacao.index');
    // Pessoas físicas monitoradas (Vigilo interno): a permissão é conferida no componente, em todo request.
    Route::get('recuperacao/pessoas', RecuperacaoPessoas::class)->name('recuperacao.pessoas');

    // Busca de PESSOAS (sócios) por nome. A página da pessoa vai pela chave opaca
    // (uuid) — nome e CPF mascarado nunca na URL.
    Route::get('pessoas', PessoasBusca::class)->name('pessoas.busca');
    // Consulta por CPF (Vigilo interno): a permissão é conferida no componente, em todo request.
    Route::get('pessoas/cpf', PessoasConsultaCpf::class)->name('pessoas.cpf');
    Route::get('pessoas/{chave}', PessoasPerfil::class)->where('chave', '[0-9a-fA-F-]{36}')->name('pessoas.perfil');
    Route::get('pessoas/{chave}/grafo', PessoasGrafo::class)->where('chave', '[0-9a-fA-F-]{36}')->name('pessoas.grafo');

    Route::get('usuarios', Users::class)->name('users.index')->middleware('admin');

    // Assinatura da organização — só o admin do tenant gerencia a cobrança.
    Route::get('assinatura', Billing::class)->name('billing.index')->middleware('admin');

    // Integrações (webhook de saída) — só o admin do tenant configura.
    Route::get('integracoes', Integrations::class)->name('integrations.index')->middleware('admin');
});

// Webhook de pagamento do Asaas: público (sem sessão), autenticado pelo token no
// header. Fica fora do grupo auth e é isento de CSRF (ver bootstrap/app.php).
Route::post('webhooks/asaas', AsaasWebhookController::class)->name('webhooks.asaas')->middleware('throttle:120,1');

Route::view('profile', 'profile')
    ->middleware(['auth'])
    ->name('profile');

// Encerra a personificação (disparada pelo banner na sessão personificada).
Route::post('impersonate/stop', StopImpersonationController::class)
    ->middleware('auth')
    ->name('impersonate.stop');

// Painel do super-admin (dono da plataforma) — back-office sobre todas as orgs.
Route::middleware(['auth', 'super-admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::redirect('/', '/admin/organizations');
        Route::get('organizations', AdminOrganizations::class)->name('organizations.index');
        Route::get('organizations/{organization}', AdminOrganizationShow::class)->name('organizations.show');
    });

require __DIR__.'/auth.php';
