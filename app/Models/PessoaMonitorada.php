<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Pessoas\PessoaMonitor;
use App\Support\Cpf;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Pessoa física devedora monitorada por uma organização (Vigilo interno) —
 * base do {@see PessoaMonitor}. O CPF completo fica cifrado e nunca sai em
 * alerta, e-mail ou log.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $cpf CPF completo (11 dígitos), cifrado no banco
 * @property string $cpf_meio
 * @property string $nome
 * @property string $nome_norm
 * @property int|null $criado_por_id
 * @property Carbon $desde
 * @property Carbon|null $synced_at
 * @property string|null $tipos tipos com linha de base, separados por vírgula
 * @property-read Organization $organization
 */
class PessoaMonitorada extends Model
{
    protected $table = 'pessoas_monitoradas';

    /** @var list<string> */
    protected $hidden = ['cpf'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'cpf' => 'encrypted',
            'desde' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return HasMany<PessoaMonitoradaItem, $this> */
    public function itens(): HasMany
    {
        return $this->hasMany(PessoaMonitoradaItem::class);
    }

    /** @return HasMany<PessoaMonitoradaAlerta, $this> */
    public function alertas(): HasMany
    {
        return $this->hasMany(PessoaMonitoradaAlerta::class);
    }

    /** @return list<string> */
    public function tiposSincronizados(): array
    {
        return $this->tipos === null || $this->tipos === '' ? [] : explode(',', $this->tipos);
    }

    /** `***.456.789-**` — o que a tela mostra fora da consulta por CPF. */
    public function cpfMascarado(): string
    {
        return Cpf::mascarado($this->cpf_meio);
    }
}
