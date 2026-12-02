{{-- Consulta por CPF (Vigilo interno). Espera $r (ConsultaCpfReport|null). --}}
@php
    $C = \App\Support\Cpf::class;
    $reais = fn ($v): string => 'R$ '.number_format((float) $v, 2, ',', '.');
    $data = fn ($d): ?string => $d ? \Illuminate\Support\Carbon::parse((string) $d)->format('d/m/Y') : null;
    $pct = fn ($v): ?string => $v === null ? null : number_format((float) $v, fmod((float) $v, 1.0) === 0.0 ? 0 : 2, ',', '.').'%';
    $h3 = 'mb-2 mt-5 text-[11px] font-semibold uppercase tracking-wide text-ink-muted';
    $selo = 'rounded-md px-1.5 py-0.5 text-[11px] font-semibold';
@endphp
<div class="py-8">
    <div class="mx-auto max-w-[1000px] space-y-5 px-5 sm:px-8">
        <div>
            <h1 class="text-[26px] font-bold tracking-[-0.03em] text-ink">Consulta por CPF</h1>
            <p class="mt-1 flex items-center gap-1.5 text-sm text-ink-muted"><x-ui.icon name="lock" :size="16" />Dado sensível de pessoa física: acesso restrito e cada consulta é registrada (quem, quando, qual CPF).</p>
        </div>

        <x-ui.card class="p-[22px]">
            <form wire:submit="consultar" class="flex flex-wrap items-end gap-3">
                <div class="min-w-[220px] flex-1">
                    <label for="cpf" class="mb-1.5 block text-[13px] font-semibold text-ink">CPF</label>
                    <div class="ui-input-wrap"><x-ui.icon name="badge" :size="19" class="text-ink-muted" /><input wire:model="cpf" id="cpf" type="text" inputmode="numeric" autocomplete="off" placeholder="000.000.000-00" class="ui-input" /></div>
                    @error('cpf') <p class="mt-1 text-sm text-danger">{{ $message }}</p> @enderror
                </div>
                <div class="min-w-[220px] flex-1">
                    <label for="nome" class="mb-1.5 block text-[13px] font-semibold text-ink">Nome <span class="font-normal text-ink-muted">(opcional)</span></label>
                    <div class="ui-input-wrap"><x-ui.icon name="person" :size="19" class="text-ink-muted" /><input wire:model="nome" id="nome" type="text" autocomplete="off" placeholder="Como aparece nos cadastros" class="ui-input" /></div>
                </div>
                <x-ui.button type="submit" icon="search">Consultar</x-ui.button>
            </form>
        </x-ui.card>

        @if (session('status'))
            <div class="rounded-btn border border-line bg-surface px-4 py-3 text-sm text-ink-2">{{ session('status') }}</div>
        @endif

        @if ($r !== null)
            {{-- Pessoa --}}
            <x-ui.card class="p-[22px]">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="flex flex-wrap items-center gap-2">
                        <x-ui.icon name="person_search" :size="20" class="text-accent" />
                        <h2 class="text-[15px] font-semibold text-ink">{{ $r->nome ?? 'Pessoa' }}</h2>
                        <span class="font-mono text-[13px] text-ink-muted">{{ $C::formatado($r->cpf) }}</span>
                    </span>
                    @if ($r->nome !== null)
                        @if ($monitorada)
                            <a href="{{ route('recuperacao.pessoas') }}" wire:navigate class="{{ $selo }} bg-ok-soft text-ok hover:underline">monitorada desde {{ $monitorada->desde->format('d/m/Y') }}</a>
                        @else
                            <x-ui.button type="button" variant="secondary" icon="notifications" wire:click="monitorar(@js($r->nome))">Monitorar esta pessoa</x-ui.button>
                        @endif
                    @endif
                </div>

                @if ($r->nomesConfirmados !== [])
                    <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-2">
                        <span>Nome(s) que acompanham este CPF nas fontes oficiais:</span>
                        @foreach ($r->nomesConfirmados as $norm => $exibido)
                            <span class="inline-flex items-center gap-1.5">
                                <span class="font-medium">{{ $exibido }}</span>
                                @if ($r->emUso((string) $norm))
                                    <span class="{{ $selo }} bg-ok-soft text-ok">nome em uso</span>
                                @elseif (count($r->nomesConfirmados) > 1)
                                    <button type="button" wire:click="escolherNome(@js($exibido))" class="text-[12.5px] font-medium text-accent hover:underline">usar este nome</button>
                                @endif
                            </span>
                        @endforeach
                    </div>
                @endif

                <h3 class="{{ $h3 }}">Sócios na Receita com o CPF {{ $C::mascarado($r->meio) }}</h3>
                @if ($r->pessoasReceita === null)
                    <p class="text-sm text-ink-muted">Base CNPJ indisponível no momento — não consultado.</p>
                @elseif ($r->pessoasReceita === [])
                    <p class="text-sm text-ink-muted">Nenhum sócio de empresa com esse CPF parcial.</p>
                @else
                    <ul class="divide-y divide-line">
                        @foreach ($r->pessoasReceita as $p)
                            <li class="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                                <span class="min-w-0">
                                    <a href="{{ route('pessoas.perfil', $p->chave) }}" wire:navigate class="font-medium text-ink hover:underline">{{ $p->nome }}</a>
                                    <span class="text-[12.5px] text-ink-muted">· sócio(a) de {{ $p->empresas }} empresa(s)</span>
                                </span>
                                @if ($r->socioReceita?->chave === $p->chave)
                                    <span class="{{ $selo }} bg-ok-soft text-ok">nome em uso</span>
                                @else
                                    <button type="button" wire:click="escolherNome(@js($p->nome))" class="text-[12.5px] font-medium text-accent hover:underline">usar este nome</button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($r->pessoasReceitaTotal > count($r->pessoasReceita))
                        <p class="mt-2 text-[12px] text-ink-muted">Mostrando {{ count($r->pessoasReceita) }} de {{ number_format($r->pessoasReceitaTotal, 0, ',', '.') }} nomes com este CPF parcial (mais empresas primeiro). Se a pessoa não estiver na lista, informe o nome no campo acima.</p>
                    @endif
                    <p class="mt-2 text-[12px] text-ink-muted">A Receita publica só os 6 dígitos do meio do CPF: pessoas diferentes podem ter o mesmo CPF parcial — o nome desempata.</p>
                @endif

                @if ($r->precisaEscolherNome())
                    <p class="mt-3 rounded-btn border border-line bg-surface-2 px-3 py-2 text-sm text-ink-2">Escolha o nome acima (ou informe no campo "Nome") para consultar dívida ativa, direitos minerários, usinas e aeronaves — essas fontes publicam o CPF mascarado. Sócio da Receita com outro nome e os mesmos 6 dígitos pode ser outra pessoa.</p>
                @endif
            </x-ui.card>

            {{-- Confirmado pelo CPF completo --}}
            <x-ui.card class="p-[22px]">
                <div class="flex items-center gap-2">
                    <x-ui.icon name="verified" :size="20" class="text-accent" />
                    <h2 class="text-[15px] font-semibold text-ink">Confirmado pelo CPF</h2>
                    <span class="text-[12.5px] text-ink-muted">· a fonte publica o CPF completo</span>
                </div>

                <h3 class="{{ $h3 }}">Sanções (CGU — CEIS/CNEP)</h3>
                @if ($r->sancoes === null)
                    <p class="text-sm text-ink-muted">Cópia das sanções indisponível no momento — não consultado.</p>
                @elseif ($r->sancoes === [])
                    <p class="text-sm text-ink-muted">Nenhuma sanção com este CPF.</p>
                @else
                    <ul class="divide-y divide-line">
                        @foreach ($r->sancoes as $s)
                            <li class="py-2 text-sm">
                                <span class="font-medium text-ink">{{ strtoupper((string) $s->fonte) }} — {{ $s->categoria ?? 'Sanção' }}</span>
                                <span class="block text-[12.5px] text-ink-muted">{{ collect([$s->orgao, $data($s->data_inicio) ? 'desde '.$data($s->data_inicio) : null, $data($s->data_fim) ? 'até '.$data($s->data_fim) : null, $s->valor_multa ? 'multa '.$reais($s->valor_multa) : null, $s->processo ? 'processo '.$s->processo : null])->filter()->implode(' · ') }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif

                <h3 class="{{ $h3 }}">Ações e participações (CVM)</h3>
                @if ($r->acoes === null)
                    <p class="text-sm text-ink-muted">Cópia da CVM indisponível no momento — não consultado.</p>
                @elseif ($r->acoes === [])
                    <p class="text-sm text-ink-muted">Não aparece como acionista no Formulário de Referência das companhias abertas.</p>
                @else
                    <ul class="divide-y divide-line">
                        @foreach ($r->acoes as $a)
                            <li class="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                                <span class="min-w-0">
                                    <a href="{{ route('empresas.perfil', $a->cnpj_companhia) }}" wire:navigate class="font-medium text-ink hover:underline">{{ $a->companhia }}</a>
                                    @if (! $a->direta)<span class="block text-[12.5px] text-ink-muted">sócia desta sociedade, que é acionista de {{ $a->via_companhia }}</span>@endif
                                </span>
                                <span class="flex flex-wrap items-center gap-2 text-[12.5px] text-ink-muted">
                                    {{ collect([$pct($a->percentual), $a->quantidade ? number_format((int) $a->quantidade, 0, ',', '.').' ações' : null])->filter()->implode(' · ') }}
                                    @if ($a->controlador)<span class="{{ $selo }} bg-surface-2 text-ink-2 ring-1 ring-inset ring-line">controle</span>@endif
                                    <span class="{{ $selo }} {{ $a->direta ? 'bg-ok-soft text-ok' : 'bg-surface-2 text-ink-2 ring-1 ring-inset ring-line' }}">{{ $a->direta ? 'ações da companhia aberta' : 'via holding' }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                    <p class="mt-2 text-[12px] text-ink-muted">Ações e quotas são penhoráveis; a posição atual fica no escriturador (companhia aberta) ou no contrato social (holding).</p>
                @endif
            </x-ui.card>

            {{-- Provável: CPF parcial + nome --}}
            @if (! $r->precisaEscolherNome())
                <x-ui.card class="p-[22px]">
                    <div class="flex items-center gap-2">
                        <x-ui.icon name="rule" :size="20" class="text-accent" />
                        <h2 class="text-[15px] font-semibold text-ink">Provável · CPF parcial + nome</h2>
                        <span class="text-[12.5px] text-ink-muted">· {{ $C::mascarado($r->meio) }} e "{{ $r->nome }}"</span>
                    </div>

                    <h3 class="{{ $h3 }}">Dívida ativa da União (PGFN)</h3>
                    @if ($r->dividas === null)
                        <p class="text-sm text-ink-muted">Dívida ativa de pessoa física indisponível no momento — não consultado.</p>
                    @elseif ($r->dividas === [])
                        <p class="text-sm text-ink-muted">Nenhuma inscrição em dívida ativa da União com este CPF parcial e nome.</p>
                    @else
                        <p class="text-sm text-ink-2"><span class="font-semibold">{{ $reais($r->resumoDividas['total']) }}</span> em {{ $r->resumoDividas['inscricoes'] }} inscrição(ões) · {{ $r->resumoDividas['ajuizadas'] }} ajuizada(s){{ $r->resumoDividas['corresponsavel'] > 0 ? ' · '.$r->resumoDividas['corresponsavel'].' como corresponsável' : '' }}</p>
                        <ul class="mt-2 divide-y divide-line">
                            @foreach ($r->dividas as $d)
                                <li class="flex flex-wrap items-center justify-between gap-2 py-1.5 text-sm">
                                    <span class="min-w-0 text-ink-2">{{ $d->receita ?: 'Inscrição' }} <span class="font-mono text-[12px] text-ink-muted">nº {{ $d->numero_inscricao }}</span></span>
                                    <span class="flex flex-wrap items-center gap-2 text-[12.5px] text-ink-muted">
                                        {{ collect([$reais($d->valor), $data($d->data_inscricao), strtolower((string) $d->tipo_devedor), $d->ajuizado ? 'ajuizada' : null])->filter()->implode(' · ') }}
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                        @if ($r->resumoDividas['inscricoes'] > count($r->dividas))
                            <p class="mt-2 text-[12px] text-ink-muted">Mostrando {{ count($r->dividas) }} de {{ $r->resumoDividas['inscricoes'] }} (maior valor primeiro).</p>
                        @endif
                    @endif

                    <h3 class="{{ $h3 }}">Direitos minerários (ANM)</h3>
                    @if ($r->minerarios === null)
                        <p class="text-sm text-ink-muted">Não consultado agora.</p>
                    @elseif ($r->minerarios === [])
                        <p class="text-sm text-ink-muted">Nenhum processo minerário com este CPF parcial e nome.</p>
                    @else
                        <ul class="divide-y divide-line">
                            @foreach ($r->minerarios as $m)
                                <li class="flex flex-wrap items-center justify-between gap-2 py-1.5 text-sm">
                                    <span class="min-w-0"><span class="font-mono font-semibold text-ink">{{ $m->processo }}</span> <span class="text-ink-2">· {{ $m->substancias ?? 'substância não informada' }}</span></span>
                                    <span class="text-[12.5px] text-ink-muted">{{ $m->fase }}</span>
                                </li>
                            @endforeach
                        </ul>
                        @if ($r->minerariosTotal > count($r->minerarios))
                            <p class="mt-2 text-[12px] text-ink-muted">Mostrando {{ count($r->minerarios) }} de {{ number_format($r->minerariosTotal, 0, ',', '.') }} processos.</p>
                        @endif
                    @endif

                    <h3 class="{{ $h3 }}">Usinas de energia (ANEEL)</h3>
                    @if ($r->usinas === null)
                        <p class="text-sm text-ink-muted">Não consultado agora.</p>
                    @elseif ($r->usinas === [])
                        <p class="text-sm text-ink-muted">Não aparece como dona de usina.</p>
                    @else
                        <ul class="divide-y divide-line">
                            @foreach ($r->usinas as $u)
                                <li class="flex flex-wrap items-center justify-between gap-2 py-1.5 text-sm">
                                    <span class="min-w-0 font-medium text-ink">{{ $u->usina ?? $u->ceg }}</span>
                                    <span class="text-[12.5px] text-ink-muted">{{ collect([$pct($u->participacao) ? $pct($u->participacao).' da usina' : null, $u->tipo, $u->uf, $u->fase])->filter()->implode(' · ') }}</span>
                                </li>
                            @endforeach
                        </ul>
                        @if ($r->usinasTotal > count($r->usinas))
                            <p class="mt-2 text-[12px] text-ink-muted">Mostrando {{ count($r->usinas) }} de {{ number_format($r->usinasTotal, 0, ',', '.') }} usinas.</p>
                        @endif
                    @endif
                </x-ui.card>

                {{-- Possível: só o nome --}}
                <x-ui.card class="p-[22px]">
                    <div class="flex items-center gap-2">
                        <x-ui.icon name="flight" :size="20" class="text-accent" />
                        <h2 class="text-[15px] font-semibold text-ink">Possível · só pelo nome</h2>
                        <span class="text-[12.5px] text-ink-muted">· homônimos são possíveis</span>
                    </div>
                    <h3 class="{{ $h3 }}">Aeronaves (ANAC)</h3>
                    @if ($r->aeronaves === null)
                        <p class="text-sm text-ink-muted">Cópia do registro de aeronaves indisponível — não consultado.</p>
                    @elseif ($r->aeronaves === [])
                        <p class="text-sm text-ink-muted">Nenhuma aeronave com este nome.</p>
                    @else
                        <ul class="divide-y divide-line">
                            @foreach ($r->aeronaves as $a)
                                <li class="flex flex-wrap items-center justify-between gap-2 py-1.5 text-sm">
                                    <span><span class="font-mono font-semibold text-ink">{{ $a->marca }}</span> <span class="text-ink-2">· {{ $a->descricao() }}</span></span>
                                    <span class="text-[12.5px] text-ink-muted">{{ $a->rotuloPapeis(empresa: false) }}{{ $a->cancelada() ? ' · matrícula cancelada' : '' }}</span>
                                </li>
                            @endforeach
                        </ul>
                        <p class="mt-2 text-[12px] text-ink-muted">A ANAC mascara outros dígitos do CPF: o vínculo é só pelo nome. Confirme na certidão da ANAC.</p>
                    @endif
                </x-ui.card>
            @endif

            <p class="text-[12px] text-ink-muted">Fontes: CGU (CEIS/CNEP), CVM (Formulário de Referência), Receita Federal (sócios), PGFN (dívida ativa), ANM, ANEEL e ANAC — dados abertos. Use só para a finalidade de recuperação de crédito.</p>
        @endif
    </div>
</div>
