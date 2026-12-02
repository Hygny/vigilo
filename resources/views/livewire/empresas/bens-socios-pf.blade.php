{{-- Bens dos sócios PF da devedora (Vigilo interno). Espera $r (array{socios: list<BensSocioPf>, total: int, indisponiveis: list<string>}|null). --}}
@php
    $reais = fn ($v): string => 'R$ '.number_format((float) $v, 2, ',', '.');
    $data = fn ($d): ?string => $d ? \Illuminate\Support\Carbon::parse((string) $d)->format('d/m/Y') : null;
    $pct = fn ($v): ?string => $v === null ? null : number_format((float) $v, fmod((float) $v, 1.0) === 0.0 ? 0 : 2, ',', '.').'%';
    $chip = 'rounded-full bg-surface-2 px-3 py-1 text-ink-2 ring-1 ring-inset ring-line';
    $h4 = 'mb-1 mt-3 text-[11px] font-semibold uppercase tracking-wide text-ink-muted';
    $mais = fn (int $total, ?array $lista): ?string => $lista !== null && $total > count($lista) ? '+ '.($total - count($lista)).' não listado(s)' : null;
@endphp
<div>
    <x-ui.card class="p-[22px]">
        <div class="mb-1 flex flex-wrap items-center gap-2">
            <x-ui.icon name="family_restroom" :size="20" class="text-accent" />
            <h2 class="text-[15px] font-semibold text-ink">Bens dos sócios (pessoa física)</h2>
            <span class="text-[12.5px] text-ink-muted">· vínculo provável: 6 dígitos do CPF + nome</span>
        </div>
        <p class="mb-4 flex items-center gap-1.5 text-[12.5px] text-ink-muted"><x-ui.icon name="lock" :size="15" />Dado sensível: acesso restrito, e esta consulta foi registrada.</p>

        @if ($r === null)
            <p class="text-sm text-ink-muted">Base CNPJ indisponível no momento — sócios não consultados.</p>
        @elseif ($r['socios'] === [])
            <p class="text-sm text-ink-muted">A empresa não tem sócio pessoa física no quadro atual da Receita.</p>
        @else
            @if ($r['indisponiveis'] !== [])
                <p class="mb-3 rounded-btn border border-line bg-surface-2 px-3 py-2 text-[12.5px] text-ink-2">Não consultado agora (cópia indisponível): {{ implode(', ', $r['indisponiveis']) }}. O que aparece abaixo não inclui essas fontes.</p>
            @endif
            <div class="space-y-4">
                @foreach ($r['socios'] as $s)
                    <div class="rounded-btn border border-line p-4 {{ $s->temAchado() ? '' : 'opacity-80' }}">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="min-w-0">
                                <a href="{{ route('pessoas.perfil', $s->chave) }}" wire:navigate class="font-semibold text-ink hover:underline">{{ $s->nome }}</a>
                                <span class="font-mono text-[12.5px] text-ink-muted">{{ $s->documento }}</span>
                                <span class="block text-[12.5px] text-ink-muted">{{ collect([$s->qualificacao, $s->desde ? 'desde '.$data($s->desde) : null])->filter()->implode(' · ') }}</span>
                            </span>
                        </div>

                        {{-- Resumo --}}
                        <div class="mt-3 flex flex-wrap gap-2 text-[12.5px]">
                            @if ($s->dividas === null)
                                <span class="{{ $chip }}">dívida ativa: não consultada</span>
                            @elseif ($s->dividas['inscricoes'] > 0)
                                <span class="rounded-full bg-danger-soft px-3 py-1 font-medium text-danger">dívida ativa da União: {{ $reais($s->dividas['total']) }} em {{ $s->dividas['inscricoes'] }} inscrição(ões){{ $s->dividas['ajuizadas'] > 0 ? ' · '.$s->dividas['ajuizadas'].' ajuizada(s)' : '' }}</span>
                            @else
                                <span class="{{ $chip }}">sem dívida ativa da União</span>
                            @endif
                            @if ($s->total('acoes') > 0)<span class="{{ $chip }}">acionista de {{ $s->total('acoes') }} companhia(s)</span>@endif
                            @if ($s->total('minerarios') > 0)<span class="{{ $chip }}">{{ $s->total('minerarios') }} processo(s) minerário(s)</span>@endif
                            @if ($s->total('usinas') > 0)<span class="{{ $chip }}">participa de {{ $s->total('usinas') }} usina(s)</span>@endif
                            @if ($s->total('sancoes') > 0)<span class="{{ $chip }}">{{ $s->total('sancoes') }} sanção(ões) CGU</span>@endif
                            @if ($s->total('aeronaves') > 0)<span class="{{ $chip }}">{{ $s->total('aeronaves') }} aeronave(s) só pelo nome</span>@endif
                        </div>

                        @if ($s->acoes)
                            <h4 class="{{ $h4 }}">Ações e participações (CVM)</h4>
                            <ul class="text-sm text-ink-2">
                                @foreach ($s->acoes as $a)
                                    <li>{{ $a->companhia }} <span class="text-[12.5px] text-ink-muted">· {{ collect([$pct($a->percentual), $a->direta ? null : 'via holding, acionista de '.$a->via_companhia])->filter()->implode(' · ') }}</span></li>
                                @endforeach
                            </ul>
                            @if ($mais($s->total('acoes'), $s->acoes))<p class="text-[12px] text-ink-muted">{{ $mais($s->total('acoes'), $s->acoes) }}</p>@endif
                        @endif

                        @if ($s->minerarios)
                            <h4 class="{{ $h4 }}">Direitos minerários (ANM)</h4>
                            <ul class="text-sm text-ink-2">
                                @foreach ($s->minerarios as $m)
                                    <li><span class="font-mono font-semibold text-ink">{{ $m->processo }}</span> · {{ $m->substancias ?? 'substância não informada' }} <span class="text-[12.5px] text-ink-muted">· {{ $m->fase }}</span></li>
                                @endforeach
                            </ul>
                            @if ($mais($s->total('minerarios'), $s->minerarios))<p class="text-[12px] text-ink-muted">{{ $mais($s->total('minerarios'), $s->minerarios) }}</p>@endif
                        @endif

                        @if ($s->usinas)
                            <h4 class="{{ $h4 }}">Usinas de energia (ANEEL)</h4>
                            <ul class="text-sm text-ink-2">
                                @foreach ($s->usinas as $u)
                                    <li>{{ $u->usina ?? $u->ceg }} <span class="text-[12.5px] text-ink-muted">· {{ collect([$pct($u->participacao) ? $pct($u->participacao).' da usina' : null, $u->tipo, $u->uf])->filter()->implode(' · ') }}</span></li>
                                @endforeach
                            </ul>
                            @if ($mais($s->total('usinas'), $s->usinas))<p class="text-[12px] text-ink-muted">{{ $mais($s->total('usinas'), $s->usinas) }}</p>@endif
                        @endif

                        @if ($s->sancoes)
                            <h4 class="{{ $h4 }}">Sanções (CGU)</h4>
                            <ul class="text-sm text-ink-2">
                                @foreach ($s->sancoes as $x)
                                    <li>{{ strtoupper((string) $x->fonte) }} — {{ $x->categoria ?? 'Sanção' }} <span class="text-[12.5px] text-ink-muted">· {{ collect([$x->orgao, $data($x->data_inicio) ? 'desde '.$data($x->data_inicio) : null])->filter()->implode(' · ') }}</span></li>
                                @endforeach
                            </ul>
                            @if ($mais($s->total('sancoes'), $s->sancoes))<p class="text-[12px] text-ink-muted">{{ $mais($s->total('sancoes'), $s->sancoes) }}</p>@endif
                        @endif

                        @if ($s->aeronaves)
                            <h4 class="{{ $h4 }}">Aeronaves (ANAC) · possível, só pelo nome</h4>
                            <ul class="text-sm text-ink-2">
                                @foreach ($s->aeronaves as $av)
                                    <li><span class="font-mono font-semibold text-ink">{{ $av->marca }}</span> · {{ $av->descricao() }}{{ $av->cancelada() ? ' · matrícula cancelada' : '' }}</li>
                                @endforeach
                            </ul>
                            @if ($mais($s->total('aeronaves'), $s->aeronaves))<p class="text-[12px] text-ink-muted">{{ $mais($s->total('aeronaves'), $s->aeronaves) }}</p>@endif
                        @endif
                    </div>
                @endforeach
            </div>

            @if ($r['total'] > count($r['socios']))
                <p class="mt-3 text-[12px] text-ink-muted">Mostrando {{ count($r['socios']) }} de {{ $r['total'] }} sócios pessoa física.</p>
            @endif
            <p class="mt-3 text-[12px] text-ink-muted">A Receita publica o CPF do sócio mascarado: o vínculo com cada fonte é pelos 6 dígitos do meio + o nome (provável), e as aeronaves só pelo nome (possível). Confirme na fonte antes de pedir penhora. Bem de sócio só responde pela dívida da empresa com redirecionamento ou desconsideração da personalidade jurídica.</p>
        @endif
    </x-ui.card>
</div>
