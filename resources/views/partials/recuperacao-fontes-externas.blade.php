{{-- O que a base aberta não cobre: onde pedir (fora do Vigilo) a pesquisa de imóveis, veículos, contas e protestos. --}}
<x-ui.card class="p-[22px]">
    <div class="mb-3 flex items-center gap-2">
        <x-ui.icon name="travel_explore" :size="20" class="text-accent" />
        <h2 class="text-[15px] font-semibold text-ink">Onde mais procurar</h2>
        <span class="text-[12.5px] text-ink-muted">· fora dos dados abertos</span>
    </div>
    <ul class="divide-y divide-line text-sm">
        <li class="py-2.5">
            <span class="font-medium text-ink">Imóveis</span> — Pesquisa Nacional de Bens dos cartórios de registro de imóveis (todo o país, por CPF/CNPJ; paga por estado consultado).
            <a href="https://www.registrodeimoveis.org.br/servicos-interno/pesquisa-de-bens" target="_blank" rel="noopener noreferrer" class="font-medium text-accent hover:underline">registrodeimoveis.org.br</a>
        </li>
        <li class="py-2.5">
            <span class="font-medium text-ink">Protestos</span> — consulta gratuita por CPF/CNPJ na central dos cartórios de protesto.
            <a href="https://www.pesquisaprotesto.com.br" target="_blank" rel="noopener noreferrer" class="font-medium text-accent hover:underline">pesquisaprotesto.com.br</a>
        </li>
        <li class="py-2.5"><span class="font-medium text-ink">Contas e aplicações</span> — SISBAJUD, só por ordem do juízo da execução.</li>
        <li class="py-2.5"><span class="font-medium text-ink">Veículos</span> — RENAJUD (ordem judicial) ou certidão do Detran do estado.</li>
        <li class="py-2.5"><span class="font-medium text-ink">Declarações à Receita</span> — INFOJUD, só por ordem judicial.</li>
        <li class="py-2.5"><span class="font-medium text-ink">% de cada sócio e alterações</span> — contrato social e ficha cadastral na Junta Comercial do estado.</li>
    </ul>
</x-ui.card>
