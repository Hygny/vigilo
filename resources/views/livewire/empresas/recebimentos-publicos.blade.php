{{-- Recebimentos do governo federal (Portal da Transparência). Espera $r (RecebimentosReport). --}}
@php
    $RR = \App\DTO\Contratos\RecursoRecebido::class;
    $reais = fn (?float $v): string => 'R$ '.number_format((float) $v, 2, ',', '.');
    $data = fn (?string $d): ?string => $d === null ? null : \Illuminate\Support\Carbon::parse($d)->format('d/m/Y');
    $chip = 'rounded-full bg-surface-2 px-3 py-1 text-ink-2 ring-1 ring-inset ring-line';
    $selo = 'rounded-md px-1.5 py-0.5 text-[11px] font-semibold';
    $portal = 'https://portaldatransparencia.gov.br/pessoa-juridica/'.$r->cnpj;
@endphp
<div>
    <x-ui.card class="p-[22px]">
        <div class="mb-3 flex items-center gap-2">
            <x-ui.icon name="payments" :size="20" class="text-accent" />
            <h2 class="text-[15px] font-semibold text-ink">Recebimentos do governo federal</h2>
            <span class="text-[12.5px] text-ink-muted">· quem paga a empresa</span>
        </div>

        @if (! $r->configurado || ! $r->disponivel)
            <p class="text-sm text-ink-muted">Portal da Transparência não consultado agora — tente de novo em instantes.</p>
        @else
            {{-- Resumo do Portal --}}
            <div class="mb-4 flex flex-wrap gap-2 text-[12.5px]">
                @if ($r->recursos !== null && $r->recursos !== [])
                    <span class="{{ $chip }}">{{ $r->recursosTruncados ? 'ao menos ' : '' }}{{ $reais($r->totalRecebido()) }} recebidos de {{ count($r->pagadores()) }} unidade(s) pagadora(s)</span>
                @endif
                @if ($r->marca('emitiuNFe'))
                    <span class="{{ $chip }}">emitiu NF-e para órgãos federais</span>
                @endif
                @if ($r->marca('possuiContratacao'))
                    <span class="{{ $chip }}">tem contratos com o governo federal</span>
                @endif
                @if ($r->conveniosVigentes() !== [])
                    <span class="{{ $chip }}">{{ count($r->conveniosVigentes()) }} convênio(s) vigente(s)</span>
                @endif
            </div>

            {{-- Pagamentos recebidos --}}
            <h3 class="mb-2 text-[11px] font-semibold uppercase tracking-wide text-ink-muted">Pagamentos recebidos{{ $r->deAnoMes ? ' de '.$RR::mesFormatado($r->deAnoMes).' a '.$RR::mesFormatado((int) $r->ateAnoMes) : '' }}</h3>
            @if (($r->recursos ?? []) === [] && $r->recursosTruncados)
                <p class="text-sm text-ink-muted">A leitura dos pagamentos bateu no limite sem localizar registros deste CNPJ — consulte a página da empresa no Portal.</p>
            @elseif (($r->recursos ?? []) === [])
                <p class="text-sm text-ink-muted">Nenhum pagamento do governo federal a este CNPJ no período.</p>
            @else
                <ul class="divide-y divide-line">
                    @foreach (array_slice($r->pagadores(), 0, $mostrar) as $p)
                        <li class="flex items-start justify-between gap-3 py-2.5 text-sm">
                            <span class="min-w-0 flex-1">
                                <span class="font-medium text-ink">{{ $p['ug'] ?? $p['orgao'] ?? 'Unidade gestora' }}</span>
                                <span class="block truncate text-[12.5px] text-ink-muted">{{ collect([$p['ug'] !== null ? $p['orgao'] : null, $p['orgaoSuperior']])->filter()->implode(' · ') }}</span>
                            </span>
                            <span class="shrink-0 text-right">
                                <span class="block font-medium text-ink">{{ $reais($p['total']) }}</span>
                                <span class="block text-[12px] text-ink-muted">{{ $p['meses'] }} mês(es) · último {{ $RR::mesFormatado($p['ultimoMes']) }}</span>
                            </span>
                        </li>
                    @endforeach
                </ul>
                @if (count($r->pagadores()) > $mostrar)
                    <p class="mt-2 text-[12px] text-ink-muted">Mostrando {{ $mostrar }} de {{ count($r->pagadores()) }} unidades pagadoras (maior valor primeiro).</p>
                @endif
                @if ($r->recursosTruncados)
                    <p class="mt-1 text-[12px] text-ink-muted">A lista bateu no limite de leitura — os valores são um piso.</p>
                @endif
                <p class="mt-2 text-[12px] text-ink-muted">Pagamentos regulares de um órgão indicam créditos a receber: a penhora pode ser pedida na fonte pagadora. Valores do CNPJ consultado (as filiais aparecem no CNPJ delas).</p>
            @endif

            {{-- Convênios --}}
            @if ($r->convenios !== null)
                <h3 class="mb-2 mt-5 text-[11px] font-semibold uppercase tracking-wide text-ink-muted">Convênios como convenente</h3>
                @if ($r->convenios === [])
                    {{-- Só se chega aqui quando o resumo do Portal disse que há convênios: lista vazia = a busca pelo nome não os achou, não "nenhum". --}}
                    <p class="text-sm text-ink-muted">O Portal indica convênios desta empresa, mas a busca pelo nome {{ $r->conveniosTruncados ? 'bateu no limite de leitura e ' : '' }}não os localizou (homônimos ou razão social antiga) — consulte a página da empresa no Portal.</p>
                @else
                    <ul class="divide-y divide-line">
                        @foreach (array_slice($r->convenios, 0, $mostrar) as $c)
                            <li class="py-2.5 text-sm">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="min-w-0 font-medium text-ink">{{ \Illuminate\Support\Str::limit($c->objeto ?? 'Convênio', 120) }}</span>
                                    <span class="{{ $selo }} {{ $c->vigente() ? 'bg-med-soft text-med' : 'bg-surface-2 text-ink-2 ring-1 ring-inset ring-line' }}">{{ $c->vigente() ? 'vigente' : 'encerrado' }}</span>
                                </div>
                                <p class="mt-0.5 text-[12px] text-ink-muted">{{ collect([$c->numero ? 'nº '.$c->numero : null, $c->orgao, $c->valorLiberado !== null ? $reais($c->valorLiberado).' liberado' : null, $c->fimVigencia ? 'até '.$data($c->fimVigencia) : null, $c->situacao ? mb_strtolower($c->situacao) : null])->filter()->implode(' · ') }}</p>
                            </li>
                        @endforeach
                    </ul>
                    @if (count($r->convenios) > $mostrar || $r->conveniosTruncados)
                        <p class="mt-2 text-[12px] text-ink-muted">Mostrando {{ min($mostrar, count($r->convenios)) }} de {{ $r->conveniosTruncados ? 'ao menos ' : '' }}{{ count($r->convenios) }}.</p>
                    @endif
                    <p class="mt-2 text-[12px] text-ink-muted">Recurso público recebido para aplicação compulsória em educação, saúde ou assistência social é impenhorável (CPC, art. 833, IX).</p>
                @endif
            @endif

            <p class="mt-4 text-[12px] text-ink-muted">Fonte: Portal da Transparência (CGU), consultado na hora com cache de um dia. Notas fiscais emitidas ao governo e todos os detalhes: <a href="{{ $portal }}" target="_blank" rel="noopener" class="font-medium text-accent hover:underline">página da empresa no Portal</a>.</p>
        @endif
    </x-ui.card>
</div>
