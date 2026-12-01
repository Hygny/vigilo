{{-- Conteúdo da aba "Recuperação de bens" (perfil público e carteira). Espera $cnpj e $marco (?AAAA-MM-DD da devedora). Cada bloco é lazy. --}}
<livewire:empresas.divida-ativa-resumo :cnpj="$cnpj" lazy :key="'divida-'.$cnpj" />

<livewire:empresas.bens-recebiveis :cnpj="$cnpj" lazy :key="'bens-'.$cnpj" />

<livewire:empresas.ativos-registrados :cnpj="$cnpj" lazy :key="'ativos-'.$cnpj" />

<livewire:empresas.recebimentos-publicos :cnpj="$cnpj" lazy :key="'recebimentos-'.$cnpj" />

<livewire:empresas.indicios-esvaziamento :cnpj="$cnpj" :marco="$marco" lazy :key="'esvaziamento-'.$cnpj.'-'.($marco ?? 'pgfn')" />

@include('partials.recuperacao-fontes-externas')
