<?php

declare(strict_types=1);

namespace App\Services\Contratos;

use App\Services\Risco\Exceptions\PortalUnavailable;
use Closure;

/**
 * Leitura em lotes das listas paginadas do Portal da Transparência (15 por
 * página, sem total e sem ordem): a 1ª página sozinha (o caso comum termina
 * nela), depois lotes paralelos até a última página (a que vem com menos de
 * 15) ou o teto — aí marca truncado. Passou do prazo total entre os lotes =
 * {@see PortalUnavailable} (o card lazy não pode morrer no max_execution_time).
 * Usada pelos contratos e pelos recebimentos.
 */
final class PaginasPortal
{
    /** Registros por página da API (página com menos = a última). */
    public const POR_PAGINA = 15;

    /** Páginas pedidas em paralelo por rodada. */
    private const LOTE = 5;

    /**
     * @param  Closure(list<int>): array<int, list<array<string, mixed>>>  $buscar  páginas => registros por página
     * @return array{list<array<string, mixed>>, bool} registros (na ordem das páginas) e se truncou no teto
     *
     * @throws PortalUnavailable
     */
    public static function ler(Closure $buscar, int $teto, float $inicioEm, int $prazoSegundos, string $alvo): array
    {
        $registros = [];
        $teto = max(1, $teto);
        $acabou = false;

        for ($inicio = 1, $tamanho = 1; $inicio <= $teto && ! $acabou; $inicio += $tamanho, $tamanho = self::LOTE) {
            if ($inicio > 1 && microtime(true) - $inicioEm > $prazoSegundos) {
                throw PortalUnavailable::unreachable($alvo, 'prazo total de '.$prazoSegundos.' s esgotado');
            }

            $lote = $buscar(range($inicio, min($inicio + $tamanho - 1, $teto)));
            ksort($lote);

            foreach ($lote as $pagina) {
                array_push($registros, ...$pagina);

                if (count($pagina) < self::POR_PAGINA) {
                    $acabou = true; // última página (as seguintes do lote vêm vazias)

                    break;
                }
            }
        }

        return [$registros, ! $acabou];
    }
}
