{{-- Direitos e ativos registrados (ANM, ANEEL, CVM, BNDES, INPI). Espera $ativos (AtivosReport). --}}
@php
    $DM = \App\DTO\Bens\DireitoMinerario::class;
    $RI = \App\DTO\Bens\RegistroInpi::class;
    $pct = fn (?float $v): ?string => $v === null ? null : number_format($v, fmod($v, 1.0) === 0.0 ? 0 : 2, ',', '.').'%';
    $reais = fn (?float $v): ?string => $v === null ? null : 'R$ '.number_format($v, 2, ',', '.');
    $data = fn (?string $d): ?string => $d === null ? null : \Illuminate\Support\Carbon::parse($d)->format('d/m/Y');
    $chip = 'rounded-full bg-surface-2 px-3 py-1 text-ink-2 ring-1 ring-inset ring-line';
    $selo = 'rounded-md px-1.5 py-0.5 text-[11px] font-semibold';
@endphp
<div>
    <x-ui.card class="p-[22px]">
        <div class="mb-3 flex items-center gap-2">
            <x-ui.icon name="inventory_2" :size="20" class="text-accent" />
            <h2 class="text-[15px] font-semibold text-ink">Direitos e ativos registrados</h2>
            <span class="text-[12.5px] text-ink-muted">· mineração, energia, ações, financiamentos e propriedade industrial</span>
        </div>

        {{-- Resumo --}}
        <div class="mb-4 flex flex-wrap gap-2 text-[12.5px]">
            @if ($ativos->minerarios->total > 0)
                <span class="{{ $chip }}">{{ $ativos->minerariosPorEstagio[$DM::TITULO] }} título(s) de lavra · {{ $ativos->minerariosPorEstagio[$DM::PESQUISA] }} pesquisa(s) · {{ $ativos->minerariosPorEstagio[$DM::REQUERIMENTO] }} requerimento(s)</span>
            @endif
            @if ($ativos->usinas->total > 0)
                <span class="{{ $chip }}">participa de {{ $ativos->usinas->total }} usina(s)</span>
            @endif
            @if ($ativos->acoes->total > 0)
                <span class="{{ $chip }}">acionista de {{ $ativos->acoes->total }} companhia(s) aberta(s)</span>
            @endif
            @foreach ($RI::TIPOS as $tipoInpi)
                @if ($ativos->inpiEstado($tipoInpi, $RI::EM_VIGOR) > 0)
                    <span class="{{ $chip }}">{{ $RI::rotuloResumo($tipoInpi, $ativos->inpiEstado($tipoInpi, $RI::EM_VIGOR)) }}</span>
                @endif
            @endforeach
            @if ($ativos->financiamentosAtivos > 0)
                <span class="{{ $chip }}">{{ $ativos->financiamentosAtivos }} financiamento(s) BNDES ativo(s) · {{ $reais($ativos->valorFinanciamentosAtivos) }}</span>
            @endif
        </div>

        {{-- Direitos minerários (ANM) --}}
        <h3 class="mb-2 text-[11px] font-semibold uppercase tracking-wide text-ink-muted">Direitos minerários (ANM)</h3>
        @if (! $ativos->minerarios->consultada())
            <p class="text-sm text-ink-muted">Cópia do Cadastro Mineiro indisponível no momento — não consultado.</p>
        @elseif ($ativos->minerarios->total === 0)
            <p class="text-sm text-ink-muted">Nenhum processo minerário em nome desta empresa.</p>
        @else
            <ul class="divide-y divide-line">
                @foreach ($ativos->minerarios->itens as $m)
                    <li class="flex items-start justify-between gap-3 py-2.5 text-sm">
                        <span class="min-w-0 flex-1">
                            <span class="font-mono font-semibold text-ink">{{ $m->processo }}</span>
                            <span class="text-ink-2">· {{ $m->substancias ?? 'substância não informada' }}</span>
                            @if ($m->municipios)<span class="block truncate text-[12.5px] text-ink-muted">{{ $m->municipios }}</span>@endif
                        </span>
                        <span class="flex shrink-0 flex-wrap items-center justify-end gap-2 text-[12.5px] text-ink-muted">
                            {{ $m->fase }}
                            @if ($m->estagio() === $DM::TITULO)
                                <span class="{{ $selo }} bg-ok-soft text-ok">título de lavra</span>
                            @elseif ($m->estagio() === $DM::PESQUISA)
                                <span class="{{ $selo }} bg-surface-2 text-ink-2 ring-1 ring-inset ring-line">pesquisa</span>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
            @if ($ativos->minerarios->truncada())
                <p class="mt-2 text-[12px] text-ink-muted">Mostrando {{ count($ativos->minerarios->itens) }} de {{ $ativos->minerarios->total }} (títulos de lavra primeiro).</p>
            @endif
            <p class="mt-2 text-[12px] text-ink-muted">Fonte: ANM (Cadastro Mineiro, dados abertos){{ $ativos->minerarios->de ? ' — cópia de '.$data($ativos->minerarios->de) : '' }}. Título de lavra e autorização de pesquisa têm valor econômico e podem ser penhorados; a cessão depende de anuência da ANM. Confirme a situação do processo no Cadastro Mineiro.</p>
        @endif

        {{-- Usinas (ANEEL) --}}
        <h3 class="mb-2 mt-5 text-[11px] font-semibold uppercase tracking-wide text-ink-muted">Usinas de energia (ANEEL)</h3>
        @if (! $ativos->usinas->consultada())
            <p class="text-sm text-ink-muted">Cópia dos agentes de geração indisponível no momento — não consultado.</p>
        @elseif ($ativos->usinas->total === 0)
            <p class="text-sm text-ink-muted">Não aparece como dona de usina de geração.</p>
        @else
            <ul class="divide-y divide-line">
                @foreach ($ativos->usinas->itens as $u)
                    <li class="flex items-start justify-between gap-3 py-2.5 text-sm">
                        <span class="min-w-0 flex-1">
                            <span class="font-medium text-ink">{{ $u->nome ?? $u->ceg }}</span>
                            <span class="text-ink-2">· {{ collect([$u->rotuloTipo(), $u->potencia(), $u->uf])->filter()->implode(' · ') }}</span>
                            @if ($u->municipios)<span class="block truncate text-[12.5px] text-ink-muted">{{ $u->municipios }}</span>@endif
                        </span>
                        <span class="flex shrink-0 flex-wrap items-center justify-end gap-2 text-[12.5px] text-ink-muted">
                            @if ($u->participacao !== null){{ $pct($u->participacao) }} da usina @endif
                            <span class="{{ $selo }} {{ $u->emOperacao() ? 'bg-ok-soft text-ok' : 'bg-surface-2 text-ink-2 ring-1 ring-inset ring-line' }}">{{ $u->fase ?? 'fase não informada' }}</span>
                        </span>
                    </li>
                @endforeach
            </ul>
            @if ($ativos->usinas->truncada())
                <p class="mt-2 text-[12px] text-ink-muted">Mostrando {{ count($ativos->usinas->itens) }} de {{ $ativos->usinas->total }} (maior potência primeiro).</p>
            @endif
            <p class="mt-2 text-[12px] text-ink-muted">Fonte: ANEEL (agentes de geração e SIGA, dados abertos){{ $ativos->usinas->de ? ' — cópia de '.$data($ativos->usinas->de) : '' }}. A participação em usina e a receita da energia vendida podem ser penhoradas.</p>
        @endif

        {{-- Ações em companhias abertas (CVM) --}}
        <h3 class="mb-2 mt-5 text-[11px] font-semibold uppercase tracking-wide text-ink-muted">Ações em companhias abertas (CVM)</h3>
        @if (! $ativos->acoes->consultada())
            <p class="text-sm text-ink-muted">Cópia dos formulários da CVM indisponível no momento — não consultado.</p>
        @elseif ($ativos->acoes->total === 0)
            <p class="text-sm text-ink-muted">Não aparece como acionista direta de companhia aberta.</p>
        @else
            <ul class="divide-y divide-line">
                @foreach ($ativos->acoes->itens as $a)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2.5 text-sm">
                        <a href="{{ route('empresas.perfil', $a->cnpjCompanhia) }}" wire:navigate class="truncate font-medium text-ink hover:underline">{{ $a->companhia }}</a>
                        <span class="flex flex-wrap items-center gap-2 text-[12.5px] text-ink-muted">
                            {{ collect([$a->percentual !== null ? $pct($a->percentual).' das ações' : null, $a->quantidade !== null ? number_format($a->quantidade, 0, ',', '.').' ações' : null])->filter()->implode(' · ') }}
                            @if ($a->controlador)<span class="{{ $selo }} bg-surface-2 text-ink-2 ring-1 ring-inset ring-line">controladora</span>@endif
                        </span>
                    </li>
                @endforeach
            </ul>
            @if ($ativos->acoes->truncada())
                <p class="mt-2 text-[12px] text-ink-muted">Mostrando {{ count($ativos->acoes->itens) }} de {{ $ativos->acoes->total }}.</p>
            @endif
            <p class="mt-2 text-[12px] text-ink-muted">Fonte: CVM (posição acionária do Formulário de Referência mais recente de cada companhia){{ $ativos->acoes->de ? ' — cópia de '.$data($ativos->acoes->de) : '' }}. Ações de companhia aberta são penhoráveis e têm liquidez; a posição atual fica no escriturador.</p>
        @endif

        @if ($ativos->participacoesCvm->total > 0)
            <h3 class="mb-2 mt-5 text-[11px] font-semibold uppercase tracking-wide text-ink-muted">Participações declaradas à CVM</h3>
            <ul class="divide-y divide-line">
                @foreach ($ativos->participacoesCvm->itens as $p)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                        <a href="{{ route('empresas.perfil', $p->cnpjInvestida) }}" wire:navigate class="truncate font-medium text-ink hover:underline">{{ $p->investida }}</a>
                        <span class="text-[12.5px] text-ink-muted">{{ $p->participacao !== null ? $pct($p->participacao) : '% não informado' }}</span>
                    </li>
                @endforeach
            </ul>
            @if ($ativos->participacoesCvm->truncada())
                <p class="mt-2 text-[12px] text-ink-muted">Mostrando {{ count($ativos->participacoesCvm->itens) }} de {{ $ativos->participacoesCvm->total }} (maior participação primeiro).</p>
            @endif
        @endif

        {{-- Financiamentos do BNDES --}}
        <h3 class="mb-2 mt-5 text-[11px] font-semibold uppercase tracking-wide text-ink-muted">Financiamentos do BNDES</h3>
        @if (! $ativos->financiamentos->consultada())
            <p class="text-sm text-ink-muted">Cópia das operações do BNDES indisponível no momento — não consultado.</p>
        @elseif ($ativos->financiamentos->total === 0)
            <p class="text-sm text-ink-muted">Nenhum financiamento direto ou indireto não automático do BNDES.</p>
        @else
            <ul class="divide-y divide-line">
                @foreach ($ativos->financiamentos->itens as $f)
                    <li class="py-2.5 text-sm">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="min-w-0">
                                <span class="font-medium text-ink">{{ $f->produto ?? 'Financiamento' }}</span>
                                <span class="font-mono text-[12px] text-ink-muted">nº {{ $f->contrato }}</span>
                            </span>
                            <span class="flex flex-wrap items-center gap-2 text-[12.5px] text-ink-muted">
                                {{ collect([$data($f->dataContratacao), $f->valorContratado !== null ? $reais($f->valorContratado).' contratado' : null])->filter()->implode(' · ') }}
                                <span class="{{ $selo }} {{ $f->ativo ? 'bg-med-soft text-med' : 'bg-surface-2 text-ink-2 ring-1 ring-inset ring-line' }}">{{ $f->ativo ? 'ativo' : 'liquidado' }}</span>
                            </span>
                        </div>
                        @if ($f->projeto)<p class="mt-0.5 text-[12.5px] text-ink-2">{{ \Illuminate\Support\Str::limit($f->projeto, 180) }}</p>@endif
                        <p class="mt-0.5 text-[12px] text-ink-muted">{{ collect([$f->garantia ? 'garantia: '.mb_strtolower($f->garantia) : null, $f->forma === 'INDIRETA' && $f->agente ? 'via '.$f->agente : null])->filter()->implode(' · ') }}</p>
                    </li>
                @endforeach
            </ul>
            @if ($ativos->financiamentos->truncada())
                <p class="mt-2 text-[12px] text-ink-muted">Mostrando {{ count($ativos->financiamentos->itens) }} de {{ $ativos->financiamentos->total }} contrato(s) (ativos e mais recentes primeiro).</p>
            @endif
            <p class="mt-2 text-[12px] text-ink-muted">Fonte: BNDES (operações não automáticas, dados abertos){{ $ativos->financiamentos->de ? ' — cópia de '.$data($ativos->financiamentos->de) : '' }}. O projeto mostra o que foi financiado (obras, máquinas, equipamentos); bem dado em garantia real ao BNDES tem ônus. As operações indiretas automáticas são publicadas com o CNPJ mascarado e não aparecem aqui.</p>
        @endif

        {{-- Patentes, desenhos industriais e programas de computador (INPI) --}}
        @foreach ($RI::TIPOS as $tipoInpi)
            @php($secao = $ativos->inpi($tipoInpi))
            @php($inativos = $ativos->inpiEstado($tipoInpi, $RI::EXTINTO) + $ativos->inpiEstado($tipoInpi, $RI::ARQUIVADO))
            <h3 class="mb-2 mt-5 text-[11px] font-semibold uppercase tracking-wide text-ink-muted">{{ $RI::rotuloTipo($tipoInpi) }} (INPI)</h3>
            @if (! $secao->consultada())
                <p class="text-sm text-ink-muted">Cópia do INPI indisponível no momento — não consultado.</p>
            @elseif ($secao->total === 0)
                <p class="text-sm text-ink-muted">{{ $RI::rotuloNenhum($tipoInpi) }} em vigor ou pedido em andamento em nome desta empresa{{ $inativos > 0 ? ' ('.$inativos.' extinto(s) ou arquivado(s))' : '' }}.</p>
            @else
                <ul class="divide-y divide-line">
                    @foreach ($secao->itens as $r)
                        <li class="flex items-start justify-between gap-3 py-2 text-sm">
                            <span class="min-w-0 flex-1">
                                <span class="font-medium text-ink">{{ $r->titulo ?? 'Sem título publicado' }}</span>
                                <span class="block text-[12px] text-ink-muted"><span class="font-mono">nº {{ $r->numero }}</span>{{ $r->natureza && $tipoInpi === $RI::PATENTE ? ' · '.$r->natureza : '' }}{{ $r->dataDeposito ? ' · depósito '.$data($r->dataDeposito) : '' }}{{ $r->dataConcessao ? ' · concedido em '.$data($r->dataConcessao) : '' }}{{ $r->estado === $RI::EM_VIGOR && $r->prazoAte ? ' · protegido até '.$data($r->prazoAte) : '' }}</span>
                            </span>
                            <span class="shrink-0 {{ $selo }} {{ $r->estado === $RI::EM_VIGOR ? 'bg-ok-soft text-ok' : 'bg-surface-2 text-ink-2 ring-1 ring-inset ring-line' }}">{{ $r->rotuloEstado() }}</span>
                        </li>
                    @endforeach
                </ul>
                @if ($secao->truncada())
                    <p class="mt-2 text-[12px] text-ink-muted">Mostrando {{ count($secao->itens) }} de {{ $secao->total }} (em vigor primeiro).</p>
                @endif
                @if ($inativos > 0)
                    <p class="mt-1 text-[12px] text-ink-muted">+ {{ $inativos }} extinto(s) ou arquivado(s), não listados.</p>
                @endif
            @endif
        @endforeach
        @if ($ativos->inpi($RI::PATENTE)->consultada())
            <p class="mt-2 text-[12px] text-ink-muted">Fonte: INPI (dados abertos){{ $ativos->inpi($RI::PATENTE)->de ? ' — cópia de '.$data($ativos->inpi($RI::PATENTE)->de) : '' }}. A situação vem dos despachos publicados na RPI. Patente, registro de desenho industrial e programa registrado são bens móveis e podem ser penhorados; confirme titularidade e situação na consulta do INPI.</p>
        @endif
    </x-ui.card>
</div>
