{{-- Menu "Recuperação": devedoras monitoradas da organização. --}}
@php($M = \App\Services\Bens\DevedorMonitor::class)
<div class="py-8">
    <div class="mx-auto max-w-[1100px] space-y-5 px-5 sm:px-8">
        <div>
            <h1 class="text-[26px] font-bold tracking-[-0.03em] text-ink">Recuperação de bens</h1>
            <p class="mt-1 text-sm text-ink-muted">Devedoras que a sua organização monitora: avisamos quando surge bem, crédito a receber ou possível sucessora nova.</p>
        </div>

        {{-- Vigilo interno: pessoas físicas monitoradas, só para quem pode ver dado sensível. --}}
        @if (auth()->user()?->podeVerDadosSensiveis())
            <a href="{{ route('recuperacao.pessoas') }}" wire:navigate class="flex items-center justify-between gap-3 rounded-btn border border-line bg-surface px-4 py-3 text-sm shadow-card hover:bg-surface-2">
                <span class="flex flex-wrap items-center gap-2 text-ink"><x-ui.icon name="person_search" :size="20" class="text-accent" /><span class="font-medium">Pessoas físicas monitoradas</span><span class="text-[12.5px] text-ink-muted">· dado sensível, acesso registrado</span></span>
                <x-ui.icon name="chevron_right" :size="20" class="text-ink-muted" />
            </a>
        @endif

        @if ($devedoras->isEmpty())
            <x-ui.card class="p-[22px]">
                <div class="flex items-start gap-3">
                    <x-ui.icon name="crisis_alert" :size="22" class="mt-0.5 text-accent" />
                    <div class="text-sm text-ink-2">
                        <p class="font-medium text-ink">Nenhuma devedora monitorada ainda.</p>
                        <p class="mt-1">Abra uma empresa da carteira, vá à aba <span class="font-medium">Recuperação de bens</span> e clique em <span class="font-medium">Monitorar como devedora</span>. Para pesquisar uma empresa que não está na carteira, use a <a href="{{ route('empresas.busca') }}" wire:navigate class="font-medium text-accent hover:underline">Busca</a> — o perfil dela também tem a aba de recuperação.</p>
                    </div>
                </div>
            </x-ui.card>
        @else
            <x-ui.card>
                <ul class="divide-y divide-line">
                    @foreach ($devedoras as $d)
                        @php($conhecidos = ($itens[$d->id] ?? collect())->pluck('total', 'tipo'))
                        <li>
                            <a href="{{ route('companies.recuperacao', $d) }}" wire:navigate class="flex flex-wrap items-center justify-between gap-3 px-[22px] py-4 hover:bg-surface-2">
                                <div class="min-w-0">
                                    <p class="truncate font-medium text-ink">{{ \App\Support\RazaoSocial::exibir($d->latestSnapshot?->razao_social) ?? $d->label ?? $d->formattedCnpj() }}</p>
                                    <p class="mt-0.5 text-[12.5px] text-ink-muted">
                                        <span class="font-mono">{{ $d->formattedCnpj() }}</span>
                                        · monitorada desde {{ $d->recuperacao_desde->format('d/m/Y') }}
                                        @if ($d->recuperacao_marco) · dívida de {{ $d->recuperacao_marco->format('d/m/Y') }}@endif
                                        · {{ $d->recuperacao_synced_at ? 'checada em '.$d->recuperacao_synced_at->timezone(config('risco.sweep.timezone'))->format('d/m H:i') : 'aguardando a 1ª checagem' }}
                                    </p>
                                    @if ($d->recuperacao_synced_at)
                                        <p class="mt-1 text-[12.5px] text-ink-2">{{ $M::resumoConhecidos($conhecidos) }}</p>
                                    @endif
                                </div>
                                @if (($alertas[$d->id] ?? 0) > 0)
                                    <x-ui.badge tone="high" dot>{{ $alertas[$d->id] }} alerta(s) em {{ \App\Livewire\Recuperacao\Index::DIAS_ALERTAS }} dias</x-ui.badge>
                                @else
                                    <span class="text-[12.5px] text-ink-muted">sem alertas em {{ \App\Livewire\Recuperacao\Index::DIAS_ALERTAS }} dias</span>
                                @endif
                            </a>
                        </li>
                    @endforeach
                </ul>
            </x-ui.card>
            {{ $devedoras->links() }}
        @endif
    </div>
</div>
