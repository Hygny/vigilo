<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Degradação por bloco: roda uma consulta e, se ela falhar, registra o erro
 * (`report`) e devolve null — quem chama mostra "indisponível" naquele bloco em
 * vez de derrubar a página inteira. Fonte única (perfil, risco, risco ao redor).
 */
final class Tentar
{
    /**
     * @template T
     *
     * @param  callable(): T  $consulta
     * @return T|null
     */
    public static function ouNull(callable $consulta): mixed
    {
        try {
            return $consulta();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Como o ouNull, para consulta de dado pessoal (CPF, nome): o log não pode
     * guardar o dado consultado, e ele vaza por dois caminhos — a mensagem da
     * QueryException (o SQL com os bindings) e o stack trace de QUALQUER
     * exceção (os argumentos de cada chamada, ex.: para('<cpf>', '<nome>')).
     * Por isso registra um aviso só com o rótulo, a classe e o código do erro,
     * sem objeto de exceção nenhum (sem trace). A imagem também liga o
     * zend.exception_ignore_args (deploy/Dockerfile).
     *
     * @template T
     *
     * @param  callable(): T  $consulta
     * @return T|null
     */
    public static function semVazar(string $rotulo, callable $consulta): mixed
    {
        try {
            return $consulta();
        } catch (Throwable $e) {
            self::registrarSemVazar($rotulo, $e);

            return null;
        }
    }

    /** O registro do semVazar, para quem precisa tratar a falha por conta própria. */
    public static function registrarSemVazar(string $rotulo, Throwable $e): void
    {
        Log::warning($rotulo.': a consulta falhou — detalhes omitidos (dado pessoal)', [
            'erro' => $e::class,
            'codigo' => (string) $e->getCode(),
        ]);
    }
}
