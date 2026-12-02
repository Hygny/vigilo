<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Organizations;

use App\Enums\Plan;
use App\Enums\Role;
use App\Models\ImpersonationLog;
use App\Models\Organization;
use App\Models\User;
use App\Services\Asaas\Exceptions\AsaasException;
use App\Services\Billing\SubscriptionService;
use App\Support\LastAdminGuard;
use App\Support\Planos;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Detalhe de uma organização no back-office: usuários, portfólios e uso, com as
 * ações do super-admin — suspender/reativar a org e promover/rebaixar papéis.
 * Todo método público re-checa isSuperAdmin().
 */
#[Layout('layouts.admin')]
class Show extends Component
{
    public Organization $organization;

    public function mount(Organization $organization): void
    {
        abort_unless($this->currentUser()->isSuperAdmin(), 403);

        $this->organization = $organization;
    }

    public function suspend(): void
    {
        abort_unless($this->currentUser()->isSuperAdmin(), 403);

        if (! $this->organization->isSuspended()) {
            $this->organization->forceFill(['suspended_at' => Carbon::now()])->save();
        }

        session()->flash('status', 'Organização suspensa.');
    }

    /** Marca/desmarca a organização como interna (os admins dela passam a ver dado sensível). */
    public function setInterna(bool $interna): void
    {
        abort_unless($this->currentUser()->isSuperAdmin(), 403);

        $this->organization->forceFill(['interna' => $interna])->save();

        session()->flash('status', $interna
            ? 'Organização marcada como interna: os admins dela passam a ver dados sensíveis (com auditoria).'
            : 'Organização deixou de ser interna: os admins dela não veem mais dados sensíveis.');
    }

    public function reactivate(): void
    {
        abort_unless($this->currentUser()->isSuperAdmin(), 403);

        if ($this->organization->isSuspended()) {
            $this->organization->forceFill(['suspended_at' => null])->save();
        }

        session()->flash('status', 'Organização reativada.');
    }

    public function setPlan(string $plan, SubscriptionService $subscriptions): void
    {
        abort_unless($this->currentUser()->isSuperAdmin(), 403);
        abort_unless(Planos::ativos(), 404); // ferramenta interna: troca de plano criaria cobrança e tiraria a suspensão

        $newPlan = Plan::tryFrom($plan);

        if ($newPlan === null) {
            return;
        }

        // plan fica fora do $fillable — atribuição explícita via forceFill.
        $this->organization->forceFill(['plan' => $newPlan->value])->save();

        // Reconcilia a assinatura no Asaas com o novo plano. Uma falha de
        // integração (ex.: credencial ausente no .env) não desfaz a troca de
        // plano — o super-admin só é avisado para configurar a cobrança.
        try {
            $subscriptions->syncForPlan($this->organization, $newPlan);
            session()->flash('status', "Plano alterado para {$newPlan->label()}.");
        } catch (AsaasException $e) {
            report($e);
            session()->flash('status', "Plano alterado para {$newPlan->label()}, mas a cobrança no Asaas não foi atualizada — verifique a configuração.");
        }

        $this->organization->refresh();
    }

    public function setRole(int $userId, string $role): void
    {
        abort_unless($this->currentUser()->isSuperAdmin(), 403);

        $newRole = Role::tryFrom($role);

        if ($newRole === null) {
            return;
        }

        /** @var User $target */
        $target = $this->organization->users()->findOrFail($userId);

        DB::transaction(function () use ($target, $newRole): void {
            $orgUsers = User::query()->where('organization_id', $this->organization->id);

            if (LastAdminGuard::wouldOrphan($orgUsers, $target, $newRole !== Role::Admin)) {
                $this->addError('role', 'A organização precisa de ao menos um administrador.');

                return;
            }

            // role está fora do #[Fillable] → atribuição explícita via forceFill.
            $target->forceFill(['role' => $newRole])->save();
            session()->flash('status', 'Papel atualizado.');
        });
    }

    /**
     * Personifica um usuário da org ("logar como"): registra a auditoria, guarda
     * o id do super-admin na sessão e troca a identidade. O retorno é pelo banner
     * (rota impersonate.stop). Redirect completo (navigate:false) para o app do
     * tenant carregar já com a nova identidade.
     */
    public function impersonate(int $userId): void
    {
        $admin = $this->currentUser();
        abort_unless($admin->isSuperAdmin(), 403);

        /** @var User $target */
        $target = $this->organization->users()->findOrFail($userId);

        // Nunca personificar outro super-admin nem a si mesmo.
        if ($target->isSuperAdmin() || $target->id === $admin->id) {
            return;
        }

        ImpersonationLog::create([
            'impersonator_id' => $admin->id,
            'impersonator_email' => $admin->email,
            'impersonated_user_id' => $target->id,
            'impersonated_email' => $target->email,
            'organization_id' => $this->organization->id,
        ]);

        session(['impersonator_id' => $admin->id]);
        Auth::login($target);

        $this->redirect(route('dashboard'), navigate: false);
    }

    public function render(): View
    {
        $users = $this->organization->users()->orderByDesc('id')->get();

        $portfolios = $this->organization->portfolios()
            ->withoutGlobalScopes()
            ->withCount('monitoredCompanies')
            ->orderByDesc('id')
            ->get();

        return view('livewire.admin.organizations.show', [
            'users' => $users,
            'portfolios' => $portfolios,
            'companiesTotal' => (int) $portfolios->sum('monitored_companies_count'),
            'plans' => Plan::cases(),
            'maxCompanies' => $this->organization->maxMonitoredCompanies(),
        ]);
    }

    private function currentUser(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
}
