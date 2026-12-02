<?php

declare(strict_types=1);

use App\Support\Cpf;

it('accepts only a full CPF with valid check digits', function () {
    expect(Cpf::completo('529.982.247-25'))->toBe('52998224725')
        ->and(Cpf::completo('52998224726'))->toBeNull() // dígito errado
        ->and(Cpf::completo('111.111.111-11'))->toBeNull() // repetido
        ->and(Cpf::completo('***.982.247-**'))->toBeNull() // mascarado
        ->and(Cpf::completo('11.222.333/0001-81'))->toBeNull() // CNPJ
        ->and(Cpf::completo(null))->toBeNull();
});

it('takes the 6 middle digits from a full CPF and from the masks the sources publish', function () {
    expect(Cpf::meio('529.982.247-25'))->toBe('982247')
        ->and(Cpf::meio('***.982.247-**'))->toBe('982247') // ANM, ANEEL
        ->and(Cpf::meio('***982247**'))->toBe('982247') // Receita
        ->and(Cpf::meio('XXX982.247XX'))->toBe('982247') // PGFN
        ->and(Cpf::meio('***455***'))->toBeNull() // INPI: só 3 dígitos, não serve
        ->and(Cpf::meio('52998224726'))->toBeNull(); // completo inválido
});

it('formats and masks', function () {
    expect(Cpf::formatado('52998224725'))->toBe('529.982.247-25')
        ->and(Cpf::mascarado('982247'))->toBe('***.982.247-**');
});
