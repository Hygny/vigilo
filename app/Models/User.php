<?php

declare(strict_types=1);

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\Role;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property int|null $organization_id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property Role $role
 * @property bool $is_super_admin
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization|null $organization
 */
// organization_id e role ficam FORA do fillable: são atribuídos server-side via
// forceFill (createUser/setRole), nunca por mass assignment — um fluxo futuro de
// convite/registro descuidado não auto-atribui tenant nem papel (escalonamento).
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Default de atributos em memória — garante que is_super_admin nunca seja
     * null em instâncias novas/de factory (o padrão do banco também é false).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_super_admin' => false,
    ];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function isAdmin(): bool
    {
        return $this->role === Role::Admin;
    }

    /**
     * Dono da plataforma: opera fora do escopo de organização, no painel /admin.
     */
    public function isSuperAdmin(): bool
    {
        return $this->is_super_admin === true;
    }

    /**
     * Pode ver dado sensível de pessoa física (CPF completo etc.): o super-admin,
     * ou admin de organização interna ativa. Toda exibição é auditada
     * (App\Services\Sensiveis\AuditoriaSensivel).
     */
    public function podeVerDadosSensiveis(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        $organizacao = $this->organization;

        return $this->isAdmin() && $organizacao !== null && $organizacao->isInterna() && ! $organizacao->isSuspended();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'is_super_admin' => 'boolean',
        ];
    }
}
