{{-- Abas de uma empresa (Visão geral | Recuperação de bens). Espera $abas: list<array{rotulo, icone, href, ativa}>. --}}
@props(['abas'])

<nav class="flex gap-1 overflow-x-auto overflow-y-hidden border-b border-line" aria-label="Seções da empresa">
    @foreach ($abas as $aba)
        <a href="{{ $aba['href'] }}" wire:navigate
           @if ($aba['ativa']) aria-current="page" @endif
           @class([
               '-mb-px inline-flex shrink-0 items-center gap-1.5 border-b-2 px-3 py-2.5 text-[13.5px] font-medium transition-colors',
               'border-accent text-ink' => $aba['ativa'],
               'border-transparent text-ink-muted hover:border-line-strong hover:text-ink-2' => ! $aba['ativa'],
           ])>
            <x-ui.icon :name="$aba['icone']" :size="17" />{{ $aba['rotulo'] }}
        </a>
    @endforeach
</nav>
