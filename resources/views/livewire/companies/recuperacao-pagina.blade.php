<div class="py-8">
    <div class="mx-auto max-w-[1000px] space-y-5 px-5 sm:px-8">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <a href="{{ route('portfolios.show', $company->portfolio_id) }}" wire:navigate class="mb-2 inline-flex items-center gap-1 text-[13px] font-medium text-ink-muted hover:text-ink-2">
                    <x-ui.icon name="arrow_back" :size="17" />Voltar ao portfólio
                </a>
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="text-[26px] font-bold tracking-[-0.03em] text-ink">{{ \App\Support\RazaoSocial::exibir($latest?->razao_social) ?? $company->label ?? 'Empresa monitorada' }}</h1>
                    @if ($company->emRecuperacao())
                        <x-ui.badge tone="high" dot>Devedora monitorada</x-ui.badge>
                    @endif
                </div>
                <p class="mt-1 font-mono text-sm text-ink-muted">{{ $company->formattedCnpj() }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <x-ui.button :href="route('companies.graph', $company)" variant="secondary" icon="hub" wire:navigate>Grafo societário</x-ui.button>
                <x-ui.button :href="route('companies.dossie', $company)" variant="secondary" icon="picture_as_pdf">Dossiê (PDF)</x-ui.button>
            </div>
        </div>

        <x-empresa.abas :abas="\App\Support\AbasEmpresa::carteira($company, \App\Support\AbasEmpresa::RECUPERACAO)" />

        {{-- Monitoramento de devedora (alertas de bem, crédito e sucessora novos) --}}
        <livewire:companies.recuperacao :company="$company" />

        @include('livewire.recuperacao.conteudo', ['cnpj' => $company->cnpj, 'marco' => $company->recuperacao_marco?->toDateString()])
    </div>
</div>
