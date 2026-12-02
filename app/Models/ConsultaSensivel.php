<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Uma exibição de dado sensível de pessoa física (CPF completo etc.): quem viu
 * (com e-mail/nome copiados e o super-admin, se era personificação), de qual
 * organização, onde e quando. Só inserção: editar ou apagar lança exceção.
 *
 * @property int $id
 * @property int|null $user_id
 * @property string|null $user_email
 * @property string|null $user_nome
 * @property int|null $impersonator_id
 * @property string|null $impersonator_email
 * @property int|null $organization_id
 * @property string $contexto
 * @property string|null $cpf
 * @property string|null $alvo
 * @property string|null $ip
 * @property Carbon|null $created_at
 */
final class ConsultaSensivel extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'consultas_sensiveis';

    /** @var list<string> */
    protected $fillable = ['user_id', 'user_email', 'user_nome', 'organization_id', 'impersonator_id', 'impersonator_email', 'contexto', 'cpf', 'alvo', 'ip'];

    protected static function booted(): void
    {
        $somenteInsercao = static function (): never {
            throw new LogicException('consultas_sensiveis é só-inserção (trilha de auditoria).');
        };

        self::updating($somenteInsercao);
        self::deleting($somenteInsercao);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
