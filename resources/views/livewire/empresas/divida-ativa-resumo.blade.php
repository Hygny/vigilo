{{-- Dívida ativa da União (PGFN) no topo da aba de recuperação. Espera $consultada, $resumo (?PgfnDebtSummary), $primeira (?AAAA-MM-DD). --}}
<div>
    <x-ui.card class="p-[22px]">
        <div class="mb-2 flex items-center gap-2">
            <x-ui.icon name="request_quote" :size="20" class="text-accent" />
            <h2 class="text-[15px] font-semibold text-ink">Dívida ativa da União</h2>
            <span class="text-[12.5px] text-ink-muted">· PGFN</span>
        </div>
        @if (! $consultada)
            <p class="text-sm text-ink-muted">Dívida ativa da União indisponível no momento — não consultada.</p>
        @elseif ($resumo === null)
            <p class="text-sm text-ink-2">Sem inscrição em dívida ativa da União para esta empresa (pela raiz do CNPJ).</p>
        @else
            <p class="text-[22px] font-bold tracking-[-0.02em] text-ink">{{ 'R$ '.number_format($resumo->total, 2, ',', '.') }}</p>
            <p class="mt-0.5 text-sm text-ink-2">
                {{ $resumo->inscricoes }} inscrição(ões)@if ($resumo->ajuizadas > 0) · {{ $resumo->ajuizadas }} ajuizada(s)@endif
                @if ($primeira) · 1ª inscrição em {{ \Illuminate\Support\Carbon::parse($primeira)->format('d/m/Y') }}@endif
            </p>
            <p class="mt-2 text-[12px] text-ink-muted">Dívida com a União (tributos federais, previdenciário e FGTS). Outros credores — bancos, fornecedores, trabalhistas — não aparecem aqui.</p>
        @endif
    </x-ui.card>
</div>
