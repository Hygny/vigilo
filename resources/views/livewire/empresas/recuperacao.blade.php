<div class="py-8">
    <div class="mx-auto max-w-[1000px] space-y-5 px-5 sm:px-8">
        <a href="{{ route('empresas.busca') }}" wire:navigate class="inline-flex items-center gap-1 text-[13px] font-medium text-ink-muted hover:text-ink-2">
            <x-ui.icon name="arrow_back" :size="17" />Voltar à busca
        </a>

        <x-empresa.cabecalho-publico :empresa="$empresa" :formatado="$formatado" :limitado="$limitado" :indisponivel="$indisponivel">
            @if ($monitorada)
                <x-slot:acoes>
                    <x-ui.button :href="route('companies.recuperacao', $monitorada)" icon="crisis_alert" wire:navigate>{{ $monitorada->emRecuperacao() ? 'Ver devedora na carteira' : 'Monitorar como devedora (carteira)' }}</x-ui.button>
                </x-slot:acoes>
            @endif
        </x-empresa.cabecalho-publico>

        @if (! $limitado && ! $indisponivel && $empresa !== null)
            <x-empresa.abas :abas="\App\Support\AbasEmpresa::publica($cnpj, \App\Support\AbasEmpresa::RECUPERACAO)" />

            @include('livewire.recuperacao.conteudo', ['cnpj' => $cnpj, 'marco' => null])
        @endif
    </div>
</div>
