<?php

declare(strict_types=1);

namespace App\Support;

/**
 * CPF de pessoa física nas fontes abertas. Algumas publicam o CPF COMPLETO (CVM,
 * CGU) e outras só os 6 dígitos do meio (Receita `***456789**`, PGFN
 * `XXX456.789XX`, ANM/ANEEL `***.456.789-**`). Os 6 do meio + o nome são a chave
 * que liga uma pessoa entre as fontes mascaradas e, com o CPF completo,
 * confirma o vínculo — nunca se remonta CPF a partir de máscaras.
 */
final class Cpf
{
    /** CPF completo e válido (dígitos verificadores), só dígitos — ou null. */
    public static function completo(?string $doc): ?string
    {
        $d = preg_replace('/\D/', '', (string) $doc) ?? '';

        return strlen($d) === 11 && ! str_contains((string) $doc, '*') && self::valido($d) ? $d : null;
    }

    /**
     * Os 6 dígitos do meio (posições 4 a 9): de um CPF completo ou de uma
     * máscara que os preserve. Null se não houver exatamente esses 6.
     */
    public static function meio(?string $doc): ?string
    {
        $doc = trim((string) $doc);

        if (($completo = self::completo($doc)) !== null) {
            return substr($completo, 3, 6);
        }

        // Máscaras com os 3 primeiros e os 2 últimos ocultos: ***.456.789-**, ***456789**, XXX456.789XX
        if (preg_match('/^[*Xx]{3}\.?(\d{3})\.?(\d{3})-?[*Xx]{2}$/', $doc, $m) === 1) {
            return $m[1].$m[2];
        }

        return null;
    }

    /** "123.456.789-09". */
    public static function formatado(string $cpf): string
    {
        $d = preg_replace('/\D/', '', $cpf) ?? '';

        return strlen($d) === 11 ? substr($d, 0, 3).'.'.substr($d, 3, 3).'.'.substr($d, 6, 3).'-'.substr($d, 9) : $cpf;
    }

    /** "***.456.789-**" a partir do meio (como as fontes publicam). */
    public static function mascarado(string $meio): string
    {
        return strlen($meio) === 6 ? '***.'.substr($meio, 0, 3).'.'.substr($meio, 3).'-**' : $meio;
    }

    private static function valido(string $d): bool
    {
        if (preg_match('/^(\d)\1{10}$/', $d) === 1) {
            return false; // 000.000.000-00, 111..., inválidos que passam na conta
        }

        for ($t = 9; $t < 11; $t++) {
            $soma = 0;

            for ($i = 0; $i < $t; $i++) {
                $soma += (int) $d[$i] * (($t + 1) - $i);
            }

            if ((int) $d[$t] !== ((10 * $soma) % 11) % 10) {
                return false;
            }
        }

        return true;
    }
}
