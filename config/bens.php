<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Bens e recebíveis (recuperação de crédito)
    |--------------------------------------------------------------------------
    |
    | Aeronaves: cópia local do Registro Aeronáutico Brasileiro (ANAC, dados
    | abertos, atualizado todo dia, ~24 MB / ~35 mil aeronaves) — carregada pelo
    | `vigilo:aeronaves-anac` (agendado). Imóveis, veículos e contas não têm fonte
    | aberta (ONR/cartórios pagos, Detran por convênio, RENAJUD/SISBAJUD só juízo).
    |
    */

    'aeronaves' => [
        'url' => env('ANAC_RAB_URL', 'https://sistemas.anac.gov.br/dadosabertos/Aeronaves/RAB/dados_aeronaves.csv'),

        'timeout' => (int) env('ANAC_RAB_TIMEOUT', 180),

        // Piso de aeronaves lidas: abaixo, o arquivo está torto e a cópia boa fica.
        'min_aeronaves' => (int) env('ANAC_RAB_MIN_AERONAVES', 10000),

        // Queda máxima de aeronaves em relação à carga anterior (0,2 = aceita até
        // 20% a menos). Acima disso o arquivo é tido como parcial e a cópia boa fica.
        'queda_maxima' => (float) env('ANAC_RAB_QUEDA_MAXIMA', 0.2),

    ],

    /*
    | Outras fontes abertas de bens, copiadas para o banco do app pelo
    | `vigilo:fontes-bens` (agendado todo dia; versão igual = só os HEADs):
    | ANM (direitos minerários), ANEEL (usinas), CVM (ações em companhias
    | abertas) e BNDES (financiamentos não automáticos — os automáticos vêm
    | com o CNPJ mascarado e não servem para casar).
    */
    'fontes' => [
        'timeout' => (int) env('FONTES_BENS_TIMEOUT', 300),

        // Queda máxima de linhas em relação à carga anterior (arquivo parcial).
        'queda_maxima' => (float) env('FONTES_BENS_QUEDA_MAXIMA', 0.2),

        // Teto da fração de linhas tortas (colunas a menos) — formato mudou?
        'tortas_max' => (float) env('FONTES_BENS_TORTAS_MAX', 0.01),

        'anm' => [
            'base' => env('ANM_SCM_URL', 'https://dadosabertos.anm.gov.br/SCM/'),
            // Um CSV por situação do processo; mesmo layout (o Cessoes_de_Direitos e o
            // Guia_de_Utilizacao_Autorizada têm outro e ficam fora).
            'arquivos' => [
                'Portaria_de_Lavra', 'Licenciamento', 'PLG', 'Registro_de_Extracao_Publicado',
                'Requerimento_de_Lavra', 'Relatorio_de_Pesquisa_Aprovado', 'Alvara_de_Pesquisa',
                'Requerimento_de_Pesquisa', 'Requerimento_de_Licenciamento', 'Requerimento_de_PLG',
                'Requerimento_de_Registro_de_Extracao_Protocolizado',
            ],
            // O servidor manda a cadeia TLS incompleta: a intermediária vai junto do bundle do sistema.
            'intermediaria' => resource_path('certs/sectigo-public-server-authentication-ca-ov-r36.pem'),
            'minimo' => (int) env('ANM_MIN_LINHAS', 50000),
        ],

        'aneel' => [
            'agentes' => env('ANEEL_AGENTES_URL', 'https://dadosabertos.aneel.gov.br/dataset/283a0172-3966-49e7-ae45-d2885ad17b03/resource/20ef769f-a072-489d-9df4-c834529f8a78/download/agentes-geracao-energia-eletrica.csv'),
            'usinas' => env('ANEEL_SIGA_URL', 'https://dadosabertos.aneel.gov.br/dataset/6d90b77c-c5f5-4d81-bdec-7bc619494bb9/resource/11ec447d-698d-4ab8-977f-b424d5deee6a/download/siga-empreendimentos-geracao.csv'),
            'minimo' => (int) env('ANEEL_MIN_LINHAS', 10000),
        ],

        'cvm' => [
            // fre_cia_aberta_{ANO}.zip — o do ano corrente pode ainda não existir em janeiro.
            'base' => env('CVM_FRE_URL', 'https://dados.cvm.gov.br/dados/CIA_ABERTA/DOC/FRE/DADOS/'),
            'minimo' => (int) env('CVM_MIN_LINHAS', 500),
        ],

        'bndes' => [
            'url' => env('BNDES_OPERACOES_URL', 'https://dadosabertos.bndes.gov.br/dataset/10e21ad1-568e-45e5-a8af-43f2c05ef1a2/resource/6f56b78c-510f-44b6-8274-78a5b7e931f4/download/operacoes-financiamento-operacoes-nao-automaticas.csv'),
            'minimo' => (int) env('BNDES_MIN_LINHAS', 10000),
        ],
    ],

    /*
    | Indícios de esvaziamento e sucessão: o que mudou em volta da devedora
    | depois do marco da dívida (1ª inscrição na PGFN ou data informada).
    */
    'esvaziamento' => [
        // statement_timeout das varreduras na base CNPJ (endereço, empresas dos sócios)
        'timeout_ms' => (int) env('ESVAZIAMENTO_TIMEOUT_MS', 8000),

        // Cache do relatório completo (a base muda por mês; 0 desliga)
        'cache_minutos' => (int) env('ESVAZIAMENTO_CACHE_MINUTOS', 60),
    ],

];
