{{-- Pessoas físicas monitoradas (Vigilo interno). Espera $pessoas (paginator), $itens (por pessoa e tipo), $alertas, $horarios. --}}
@php
    $M = \App\Services\Pessoas\PessoaMonitor::class;
    $data = fn ($d): ?string => $d ? \Illuminate\Support\Carbon::parse($d)->format('d/m/Y') : null;
    $chip = 'rounded-full bg-surface-2 px-2.5 py-0.5 text-[12px] text-ink-2 ring-1 ring-inset ring-line';
@endphp
<div class="py-8">
    <div class="mx-auto max-w-[1000px] space-y-5 px-5 sm:px-8">
        <div>
            <a href="{{ route('recuperacao.index') }}" wire:navigate class="inline-flex items-center gap-1 text-[13px] font-medium text-ink-muted hover:text-ink-2"><x-ui.icon name="arrow_back" :size="17" />Recuperação</a>
            <h1 class="mt-2 text-[26px] font-bold tracking-[-0.03em] text-ink">Pessoas físicas monitoradas</h1>
            <p class="mt-1 flex items-center gap-1.5 text-sm text-ink-muted"><x-ui.icon name="lock" :size="16" />Dado sensível: acesso restrito, e esta consulta foi registrada. Varredura {{ $horarios }}.</p>
        </div>

        @if (session('status'))
            <div class="rounded-btn border border-line bg-surface px-4 py-3 text-sm text-ink-2">{{ session('status') }}</div>
        @endif

        {{-- Bens novos --}}
        <x-ui.card class="p-[22px]">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 class="flex items-center gap-2 text-[15px] font-semibold text-ink"><x-ui.icon name="notifications" :size="20" class="text-accent" />Bens novos (últimos {{ \App\Livewire\Recuperacao\Pessoas::DIAS_ALERTAS }} dias)</h2>
                @if ($alertas->whereNull('visto_em')->isNotEmpty())
                    <button type="button" wire:click="marcarVistos" class="text-[13px] font-medium text-accent hover:underline">marcar todos como vistos</button>
                @endif
            </div>
            @if ($alertas->isEmpty())
                <p class="text-sm text-ink-muted">Nenhum bem novo no período. A 1ª varredura de cada pessoa só registra o que ela já tem (sem alertar).</p>
            @else
                <ul class="divide-y divide-line">
                    @foreach ($alertas as $a)
                        <li class="flex flex-wrap items-start justify-between gap-2 py-2 text-sm {{ $a->visto_em ? 'opacity-70' : '' }}">
                            <span class="min-w-0">
                                <span class="font-medium text-ink">{{ $a->descricao }}</span>
                                <span class="block text-[12.5px] text-ink-muted">{{ $M::ROTULOS[$a->tipo] ?? $a->tipo }} · {{ $a->pessoa->nome }} ({{ $a->pessoa->cpfMascarado() }})</span>
                            </span>
                            <span class="flex items-center gap-2 text-[12.5px] text-ink-muted">
                                {{ $data($a->detectado_em) }}
                                @if ($a->grave)<span class="rounded-md bg-ok-soft px-1.5 py-0.5 text-[11px] font-semibold text-ok" title="Título de lavra ou aeronave ativa sem ônus">penhorável à 1ª vista</span>@endif
                                @if (! $a->visto_em)<span class="rounded-md bg-accent-soft px-1.5 py-0.5 text-[11px] font-semibold text-accent">novo</span>@endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-ui.card>

        {{-- Pessoas --}}
        <x-ui.card class="p-[22px]">
            <h2 class="mb-3 flex items-center gap-2 text-[15px] font-semibold text-ink"><x-ui.icon name="person_search" :size="20" class="text-accent" />Pessoas ({{ $pessoas->total() }})</h2>
            @if ($pessoas->isEmpty())
                <p class="text-sm text-ink-muted">Nenhuma pessoa monitorada. Para monitorar, faça a <a href="{{ route('pessoas.cpf') }}" wire:navigate class="font-medium text-accent hover:underline">consulta por CPF</a> e use "Monitorar esta pessoa".</p>
            @else
                <ul class="divide-y divide-line">
                    @foreach ($pessoas as $p)
                        <li wire:key="pessoa-{{ $p->id }}" class="flex flex-wrap items-start justify-between gap-3 py-3 text-sm">
                            <span class="min-w-0">
                                <span class="font-semibold text-ink">{{ $p->nome }}</span>
                                <span class="font-mono text-[12.5px] text-ink-muted">{{ $p->cpfMascarado() }}</span>
                                <span class="block text-[12.5px] text-ink-muted">monitorada desde {{ $data($p->desde) }} · {{ $p->synced_at ? 'última checagem '.$p->synced_at->format('d/m/Y H:i') : 'aguardando a 1ª checagem' }}</span>
                                <span class="mt-1.5 flex flex-wrap gap-1.5">
                                    @forelse ($itens->get($p->id, collect()) as $i)
                                        <span class="{{ $chip }}">{{ $i->total }} · {{ $M::ROTULOS[$i->tipo] ?? $i->tipo }}</span>
                                    @empty
                                        <span class="text-[12.5px] text-ink-muted">nenhum bem conhecido ainda</span>
                                    @endforelse
                                </span>
                            </span>
                            <button type="button" wire:click="parar({{ $p->id }})" wire:confirm="Parar de monitorar {{ $p->nome }}? O conhecido e os alertas dessa pessoa serão apagados." class="text-[12.5px] font-medium text-danger hover:underline">parar de monitorar</button>
                        </li>
                    @endforeach
                </ul>
                <div class="mt-3">{{ $pessoas->links() }}</div>
            @endif
        </x-ui.card>

        <p class="text-[12px] text-ink-muted">Participação, minerário e usina: vínculo pelos 6 dígitos do CPF + nome (provável). Ações da CVM: pelo CPF completo. Aeronaves: só pelo nome (possível). O e-mail de aviso não leva nome nem CPF.</p>
    </div>
</div>
