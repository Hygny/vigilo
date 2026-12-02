<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Bem novo de uma pessoa monitorada (alerta). A descrição é o bem — nunca o CPF.
 *
 * @property int $id
 * @property int $pessoa_monitorada_id
 * @property string $tipo
 * @property string $chave
 * @property string $descricao
 * @property bool $grave
 * @property Carbon $detectado_em
 * @property Carbon|null $visto_em
 * @property-read PessoaMonitorada $pessoa
 */
class PessoaMonitoradaAlerta extends Model
{
    protected $table = 'pessoa_monitorada_alertas';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['pessoa_monitorada_id', 'tipo', 'chave', 'descricao', 'grave', 'detectado_em', 'visto_em'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['grave' => 'boolean', 'detectado_em' => 'datetime', 'visto_em' => 'datetime'];
    }

    /** @return BelongsTo<PessoaMonitorada, $this> */
    public function pessoa(): BelongsTo
    {
        return $this->belongsTo(PessoaMonitorada::class, 'pessoa_monitorada_id');
    }
}
