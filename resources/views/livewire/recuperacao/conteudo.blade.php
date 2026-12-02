{{-- Conteúdo da aba "Recuperação de bens" (perfil público e carteira). Espera $cnpj e $marco (?AAAA-MM-DD da devedora). Cada bloco é lazy. --}}
<livewire:empresas.divida-ativa-resumo :cnpj="$cnpj" lazy :key="'divida-'.$cnpj" />

<livewire:empresas.bens-recebiveis :cnpj="$cnpj" lazy :key="'bens-'.$cnpj" />

<livewire:empresas.ativos-registrados :cnpj="$cnpj" lazy :key="'ativos-'.$cnpj" />

{{-- Vigilo interno: bens dos sócios PF só para quem pode ver dado sensível (o componente confere e registra de novo). --}}
@if (auth()->user()?->podeVerDadosSensiveis())
    <livewire:empresas.bens-socios-pf :cnpj="$cnpj" lazy :key="'socios-pf-'.$cnpj" />
@endif

<livewire:empresas.recebimentos-publicos :cnpj="$cnpj" lazy :key="'recebimentos-'.$cnpj" />

<livewire:empresas.indicios-esvaziamento :cnpj="$cnpj" :marco="$marco" lazy :key="'esvaziamento-'.$cnpj.'-'.($marco ?? 'pgfn')" />

@include('partials.recuperacao-fontes-externas')
