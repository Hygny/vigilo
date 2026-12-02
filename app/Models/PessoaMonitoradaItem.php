<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Item conhecido de uma pessoa monitorada (bem) — base de comparação do
 * PessoaMonitor, como o RecuperacaoItem das empresas.
 *
 * @property int $id
 * @property int $pessoa_monitorada_id
 * @property string $tipo
 * @property string $chave
 * @property Carbon $visto_em
 * @property int $ausencias rodadas seguidas sem o item
 */
class PessoaMonitoradaItem extends Model
{
    protected $table = 'pessoa_monitorada_itens';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['pessoa_monitorada_id', 'tipo', 'chave', 'visto_em', 'ausencias'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['visto_em' => 'datetime'];
    }
}
