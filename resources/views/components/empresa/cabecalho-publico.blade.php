{{--
    Cabeçalho das telas públicas de uma empresa (perfil e aba de recuperação) e
    os avisos de antes dele: teto de perfis, base indisponível, CNPJ não
    encontrado. O slot `acoes` leva os botões; o conteúdo da página vem depois,
    só quando nenhum aviso apareceu e a empresa foi encontrada.
--}}
@props(['empresa', 'formatado', 'limitado' => false, 'indisponivel' => false])

@if ($limitado)
    <div class="flex items-start gap-2 rounded-btn border border-line bg-surface px-4 py-3 text-sm text-ink-2 shadow-card">
        <x-ui.icon name="hourglass_top" :size="18" class="mt-0.5 text-ink-muted" />Muitos perfis abertos em pouco tempo. Aguarde um minuto e recarregue a página.
    </div>
@elseif ($indisponivel)
    <div class="flex items-start gap-2 rounded-btn border border-line bg-surface px-4 py-3 text-sm text-ink-2 shadow-card">
        <x-ui.icon name="cloud_off" :size="18" class="mt-0.5 text-ink-muted" />Base CNPJ indisponível no momento. Tente novamente em instantes.
    </div>
@elseif ($empresa === null)
    <x-ui.card class="p-[22px]">
        <h1 class="text-[20px] font-bold text-ink">CNPJ não encontrado</h1>
        <p class="mt-1 text-sm text-ink-muted">O CNPJ <span class="font-mono">{{ $formatado }}</span> não está na base da Receita Federal.</p>
    </x-ui.card>
@else
    @php($razao = \App\Support\RazaoSocial::exibir($empresa->razaoSocial))
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-[26px] font-bold tracking-[-0.03em] text-ink">{{ $razao ?? $empresa->nomeFantasia ?? 'Empresa' }}</h1>
                @if ($empresa->situacao !== '')
                    <x-ui.badge :tone="$empresa->situacao === 'ATIVA' ? 'ok' : 'crit'">{{ $empresa->situacao }}</x-ui.badge>
                @endif
            </div>
            @if ($empresa->nomeFantasia && $empresa->nomeFantasia !== $razao)
                <p class="mt-0.5 text-sm text-ink-2">{{ $empresa->nomeFantasia }}</p>
            @endif
            <p class="mt-1 font-mono text-sm text-ink-muted">{{ $formatado }}</p>
        </div>
        @isset($acoes)
            <div class="flex flex-wrap items-center gap-2">{{ $acoes }}</div>
        @endisset
    </div>
@endif
