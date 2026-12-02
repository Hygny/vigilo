<?php

declare(strict_types=1);

use App\Livewire\Companies\RecuperacaoPagina;
use App\Livewire\Empresas\AtivosRegistrados;
use App\Models\MaintenanceRun;
use App\Models\MonitoredCompany;
use App\Models\Organization;
use App\Models\Portfolio;
use App\Models\User;
use App\Services\Admin\StatusRotinas;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

beforeEach(function (): void {
    config()->set('bens.fontes.anm.base', 'https://anm.test/SCM/');
    config()->set('bens.fontes.anm.arquivos', ['Portaria_de_Lavra', 'Alvara_de_Pesquisa']);
    config()->set('bens.fontes.aneel.agentes', 'https://aneel.test/agentes.csv');
    config()->set('bens.fontes.aneel.usinas', 'https://aneel.test/siga.csv');
    config()->set('bens.fontes.cvm.base', 'https://cvm.test/FRE/');
    config()->set('bens.fontes.bndes.url', 'https://bndes.test/nao-automaticas.csv');

    foreach (['anm', 'aneel', 'cvm', 'bndes'] as $fonte) {
        config()->set("bens.fontes.{$fonte}.minimo", 1);
    }
});

const FONTES_ANM_CABECALHO = '"Superintendência","Processo","Tipo de requerimento","Fase Atual","CPF/CNPJ do titular","Titular","Municipio(s)","Substância(s)","Tipo(s) de Uso","Situação"';

/** CSV da ANM em Windows-1252 (como a ANM publica). */
function fontesAnmCsv(array $linhas): string
{
    return mb_convert_encoding(FONTES_ANM_CABECALHO."\n".implode("\n", $linhas)."\n", 'Windows-1252', 'UTF-8');
}

/** @return array<string, string> arquivo => corpo */
function fontesAnmArquivos(): array
{
    return [
        'Portaria_de_Lavra' => fontesAnmCsv([
            '"Gerência Regional / MG","830001/2010","Requerimento de Lavra","Concessão de Lavra","11.222.333/0001-81","PADARIA AURORA LTDA","BELO HORIZONTE - MG","MINÉRIO DE OURO","Industrial","Sim"',
            '"Gerência Regional / MG","830009/2001","Requerimento de Lavra","Concessão de Lavra","123.456.789-01","JOSE DA SILVA","BETIM - MG","AREIA","Construção civil","Sim"',
        ]),
        'Alvara_de_Pesquisa' => fontesAnmCsv([
            // repetido do arquivo de lavra: uma linha só
            '"Gerência Regional / MG","830001/2010","Requerimento de Lavra","Concessão de Lavra","11.222.333/0001-81","PADARIA AURORA LTDA","BELO HORIZONTE - MG","MINÉRIO DE OURO","Industrial","Sim"',
            // filial da mesma empresa
            '"Gerência Regional / MG","830002/2015","Requerimento de Autorização de Pesquisa","Autorização de Pesquisa","11.222.333/0002-62","PADARIA AURORA LTDA","CONTAGEM - MG","AREIA","Construção civil","Sim"',
            // aspas soltas no município partem a linha em colunas a mais
            '"Gerência Regional / RS","810544/2020","Requerimento de Autorização de Pesquisa","Autorização de Pesquisa","44.555.666/0001-00","OUTRA MINERADORA LTDA","Área Operacional "Lagoa Mirim" - RS, SANTA VITÓRIA DO PALMAR - RS","AREIA, ARGILA","Construção civil, Industrial","Sim"',
            // pessoa física: nunca entra na tabela de empresas
            '"Gerência Regional / MG","830003/2020","Requerimento de Autorização de Pesquisa","Autorização de Pesquisa","123.456.789-01","JOSE DA SILVA","BETIM - MG","AREIA","Construção civil","Sim"',
            // pessoa física com o CPF mascarado como a ANM publica: vai para pf_minerarios
            '"Gerência Regional / MG","830004/2021","Requerimento de Autorização de Pesquisa","Autorização de Pesquisa","***.982.247-**","Maria  Souza","BETIM - MG","QUARTZITO","Industrial","Sim"',
        ]),
    ];
}

function fontesAneelSiga(): string
{
    return implode("\n", [
        '"DatGeracaoConjuntoDados";"NomEmpreendimento";"IdeNucleoCEG";"CodCEG";"SigUFPrincipal";"SigTipoGeracao";"DscFaseUsina";"DscOrigemCombustivel";"DscFonteCombustivel";"DscTipoOutorga";"NomFonteCombustivel";"DatEntradaOperacao";"MdaPotenciaOutorgadaKw";"MdaPotenciaFiscalizadaKw";"MdaGarantiaFisicaKw";"IdcGeracaoQualificada";"NumCoordNEmpreendimento";"NumCoordEEmpreendimento";"DatInicioVigencia";"DatFimVigencia";"DscPropriRegimePariticipacao";"DscSubBacia";"DscMuninicpios"',
        '"2026-12-01";"PCH Aurora";"000001";"PCH.PH.MG.000001-0.1";"MG";"PCH";"Operação";"Hídrica";"Potencial hidráulico";"Autorização";"Potencial hidráulico";"2001-01-01";"12000,00";"11500";",00";"Não";"-20,1";"-43,8";"2000-07-07";"2030-07-07";"60% para PADARIA AURORA LTDA";"Rio";"Nova Lima - MG"',
        '"2026-12-01";"Eólica Ventos";"000002";"EOL.CV.RN.000002-1.1";"RN";"EOL";"Construção não iniciada";"Eólica";"Cinética do vento";"Outorga";"Cinética do vento";"";"850,00";"";",00";"Não";"-5,1";"-36,8";"2024-01-01";"2059-01-01";"100% para PADARIA AURORA LTDA";"";"Touros - RN"',
    ])."\n";
}

function fontesAneelAgentes(): string
{
    return implode("\n", [
        '"DatGeracaoConjuntoDados";"NumCPFCNPJ";"NomAgente";"IdeNucleoCEG";"CodCEG";"NomEmpreendimento";"PctParticipacao";"DscRegimeExploracao";"SigTipoGeracao";"DscFaseUsina"',
        '"01-12-2026";"11222333000181";"PADARIA AURORA LTDA";"1";"PCH.PH.MG.000001-0.1";"PCH Aurora";"60,00";"Produção Independente de Energia";"PCH";"Operação"',
        '"01-12-2026";"44555666000100";"OUTRA ENERGIA SA";"1";"PCH.PH.MG.000001-0.1";"PCH Aurora";"40,00";"Produção Independente de Energia";"PCH";"Operação"',
        '"01-12-2026";"11222333000181";"PADARIA AURORA LTDA";"2";"EOL.CV.RN.000002-1.1";"Eólica Ventos";"100,00";"Produção Independente de Energia";"EOL";"Construção não iniciada"',
        '"01-12-2026";"12345678901";"JOSE DA SILVA";"3";"UFV.RS.MG.000003-2.1";"Solar José";"100,00";"Registro";"UFV";"Operação"',
        '"01-12-2026";"***.982.247-**";"MARIA SOUZA";"4";"PCH.PH.MG.000001-0.1";"PCH Aurora";"5,00";"Registro";"PCH";"Operação"',
    ])."\n";
}

function fontesBndesCsv(): string
{
    $linhas = [
        '"cliente";"cnpj";"descricao_do_projeto";"uf";"municipio";"municipio_codigo";"numero_do_contrato";"data_da_contratacao";"valor_contratado_reais";"valor_desembolsado_reais";"fonte_de_recurso_desembolsos";"custo_financeiro";"juros";"prazo_carencia_meses";"prazo_amortizacao_meses";"modalidade_de_apoio";"forma_de_apoio";"produto";"instrumento_financeiro";"inovacao";"area_operacional";"setor_cnae";"subsetor_cnae_agrupado";"subsetor_cnae_codigo";"subsetor_cnae_nome";"setor_bndes";"subsetor_bndes";"porte_do_cliente";"natureza_do_cliente";"instituicao_financeira_credenciada";"cnpj_da_instituicao_financeira_credenciada";"tipo_de_garantia";"tipo_de_excepcionalidade";"situacao_do_contrato"',
        // dois subcréditos do mesmo contrato
        '"PADARIA AURORA LTDA";"11.222.333/0001-81";"AMPLIACAO DA FABRICA DE PAES E COMPRA DE FORNOS";"MG";"BELO HORIZONTE";3106200;5550001;"2024-03-10";"1000000,0";"800000,0";"X";"TLP";"2,5";12;60;"REEMBOLSÁVEL";"DIRETA";"BNDES FINEM";"BNDES FINEM - INDUSTRIA";"NÃO";"AREA";"INDUSTRIA";"X";"C1091";"PANIFICACAO";"INDUSTRIA";"X";"MEDIA";"PRIVADA";"----------";"----------";"REAL";"----------";"ATIVO"',
        '"PADARIA AURORA LTDA";"11.222.333/0001-81";"AMPLIACAO DA FABRICA DE PAES E COMPRA DE FORNOS";"MG";"BELO HORIZONTE";3106200;5550001;"2024-03-10";"250000,5";"0,0";"X";"TLP";"2,5";12;60;"REEMBOLSÁVEL";"DIRETA";"BNDES FINEM";"BNDES FINEM - INDUSTRIA";"NÃO";"AREA";"INDUSTRIA";"X";"C1091";"PANIFICACAO";"INDUSTRIA";"X";"MEDIA";"PRIVADA";"----------";"----------";"REAL";"----------";"ATIVO"',
        '"PADARIA AURORA LTDA";"11.222.333/0001-81";"CAPITAL DE GIRO";"MG";"BELO HORIZONTE";3106200;4440001;"2015-01-05";"300000,0";"300000,0";"X";"TJLP";"2,5";6;24;"REEMBOLSÁVEL";"INDIRETA";"BNDES AUTOMÁTICO";"BNDES PROGIRO";"NÃO";"AREA";"INDUSTRIA";"X";"C1091";"PANIFICACAO";"INDUSTRIA";"X";"MEDIA";"PRIVADA";"BANCO AURORA SA";"99.888.777/0001-66";"PESSOAL";"----------";"LIQUIDADO"',
        '"MUNICIPIO X";"**.*16.560/0001-**";"OBRA";"RS";"X";1;3330001;"2010-01-01";"1,0";"1,0";"X";"X";"0";0;0;"X";"DIRETA";"X";"X";"NÃO";"X";"X";"X";"X";"X";"X";"X";"X";"X";"----------";"----------";"X";"----------";"ATIVO"',
    ];

    return mb_convert_encoding(implode("\n", $linhas)."\n", 'Windows-1252', 'UTF-8');
}

/** Zip do FRE de um ano (índice, posição acionária, participações), como a CVM publica. */
function fontesCvmZip(int $ano, string $percentual = '10.500000', int $id = 101, bool $comAurora = true, ?int $anoReferencia = null): string
{
    $ref = ($anoReferencia ?? $ano).'-12-31';
    $velho = $id - 1;
    $aurora = $comAurora ? "11.222.333/0001-81;{$ref};1;PADARIA AURORA SA;002;FRE WEB;200;{$ano}-05-01;x" : null;
    $indice = implode("\n", [
        'CNPJ_CIA;DT_REFER;VERSAO;DENOM_CIA;CD_CVM;CATEG_DOC;ID_DOC;DT_RECEB;LINK_DOC',
        "77.888.999/0001-00;{$ref};1;BRASIL ACUCAR SA;001;FRE WEB;{$velho};{$ano}-05-01;x",
        "77.888.999/0001-00;{$ref};2;BRASIL ACUCAR SA;001;FRE WEB;{$id};{$ano}-06-01;x",
        ...array_filter([$aurora]),
    ]);
    $posicao = implode("\n", [
        'CNPJ_Companhia;Data_Referencia;Versao;ID_Documento;Nome_Companhia;ID_Acionista;Acionista;Tipo_Pessoa_Acionista;CPF_CNPJ_Acionista;ID_Acionista_Relacionado;Acionista_Relacionado;Tipo_Pessoa_Acionista_Relacionado;CPF_CNPJ_Acionista_Relacionado;Quantidade_Acao_Ordinaria_Circulacao;Percentual_Acao_Ordinaria_Circulacao;Quantidade_Acao_Preferencial_Circulacao;Percentual_Acao_Preferencial_Circulacao;Quantidade_Total_Acoes_Circulacao;Percentual_Total_Acoes_Circulacao;Nacionalidade;Sigla_UF;Residente_Exterior;Representante_Legal;Tipo_Pessoa_Representante_Legal;CPF_CNPJ_Representante_legal;Data_Composicao_Capital_Social;Data_Ultima_Alteracao;Acionista_Controlador;Participante_Acordo_Acionistas',
        // versão velha do formulário: fora
        "77.888.999/0001-00;{$ref};1;{$velho};BRASIL ACUCAR SA;1;PADARIA AURORA LTDA;PJ;11.222.333/0001-81;;;;;1;99.000000;0;0;1;99.000000;Brasil;;N;;;;;;S;N",
        // versão nova: acionista PJ direta
        "77.888.999/0001-00;{$ref};2;{$id};BRASIL ACUCAR SA;2;PADARIA AURORA LTDA;PJ;11.222.333/0001-81;;;;;1000;{$percentual};0;0;1000;{$percentual};Brasil;;N;;;;;;S;N",
        // pessoa física: fora
        "77.888.999/0001-00;{$ref};2;{$id};BRASIL ACUCAR SA;3;JOSE DA SILVA;PF;123.456.789-01;;;;;500;5.000000;0;0;500;5.000000;Brasil;;N;;;;;;N;N",
        // composição de um acionista PJ (relacionado): fora
        "77.888.999/0001-00;{$ref};2;{$id};BRASIL ACUCAR SA;4;OUTRA HOLDING SA;PJ;44.555.666/0001-00;2;PADARIA AURORA LTDA;PJ;11.222.333/0001-81;10;50.000000;0;0;10;50.000000;Brasil;;N;;;;;;N;N",
        // pessoa física DIRETA com CPF completo e válido: pf_acoes_cvm
        "77.888.999/0001-00;{$ref};2;{$id};BRASIL ACUCAR SA;5;Maria Souza;PF;529.982.247-25;;;;;300;3.000000;0;0;300;3.000000;Brasil;;N;;;;;;N;N",
        // pessoa física por trás do acionista PJ (sócia da holding relacionada): pf_acoes_cvm indireta
        "77.888.999/0001-00;{$ref};2;{$id};BRASIL ACUCAR SA;6;JOAO PEREIRA;PF;111.444.777-35;7;HOLDING PEREIRA SA;PJ;22.333.444/0001-55;0;0.000000;0;0;0;80.000000;Brasil;;N;;;;;;S;N",
    ]);
    $participacoes = implode("\n", [
        'CNPJ_Companhia;Data_Referencia;Versao;ID_Documento;Nome_Companhia;ID_Sociedade;Razao_Social;CNPJ;Tipo_Sociedade;Descricao_Atividades;Pais_Sede;UF_Sede;Municipio_Sede;Participacao_Emissor;Possui_Registro_CVM;Codigo_CVM;Razao_Aquisicao_Manutencao;Data_Valor_Mercado;Data_Valor_Contabil;Valor_Mercado;Valor_Contabil',
        "11.222.333/0001-81;{$ref};1;200;PADARIA AURORA SA;1;Aurora Logistica Ltda;44555666000100;;;;;;60.00000000;;;;;;;",
    ]);

    $caminho = tempnam(sys_get_temp_dir(), 'fre-');
    $zip = new ZipArchive;
    $zip->open($caminho, ZipArchive::OVERWRITE);
    $zip->addFromString("fre_cia_aberta_{$ano}.csv", mb_convert_encoding($indice, 'ISO-8859-1', 'UTF-8'));
    $zip->addFromString("fre_cia_aberta_posicao_acionaria_{$ano}.csv", mb_convert_encoding($posicao, 'ISO-8859-1', 'UTF-8'));
    $zip->addFromString("fre_cia_aberta_participacao_sociedade_{$ano}.csv", mb_convert_encoding($participacoes, 'ISO-8859-1', 'UTF-8'));
    $zip->close();
    $conteudo = (string) file_get_contents($caminho);
    @unlink($caminho);

    return $conteudo;
}

/**
 * Fontes falsas: corpo por URL, Last-Modified fixo (versão estável). O zip do
 * ano corrente da CVM responde 404 (como em janeiro).
 *
 * @param  array<string, string>  $troca  url (parte) => corpo
 */
function fontesFake(array $troca = []): void
{
    $anoPassado = (int) now()->format('Y') - 1;
    $corpos = [
        'anm.test/SCM/Portaria_de_Lavra.csv' => fontesAnmArquivos()['Portaria_de_Lavra'],
        'anm.test/SCM/Alvara_de_Pesquisa.csv' => fontesAnmArquivos()['Alvara_de_Pesquisa'],
        'aneel.test/siga.csv' => fontesAneelSiga(),
        'aneel.test/agentes.csv' => fontesAneelAgentes(),
        'bndes.test/nao-automaticas.csv' => fontesBndesCsv(),
        "cvm.test/FRE/fre_cia_aberta_{$anoPassado}.zip" => fontesCvmZip($anoPassado),
    ];
    // Os stubs do Http::fake se acumulam (o 1º que casa responde): registra uma
    // vez por teste e, nas chamadas seguintes, só troca os corpos.
    app()->instance('fontes.corpos', array_merge($corpos, $troca));

    if (app()->bound('fontes.fake')) {
        return;
    }

    app()->instance('fontes.fake', true);

    Http::fake(function (Request $request) {
        /** @var array<string, string> $corpos */
        $corpos = app('fontes.corpos');

        foreach ($corpos as $url => $corpo) {
            if (str_contains($request->url(), $url)) {
                return Http::response($request->method() === 'HEAD' ? '' : $corpo, 200, ['Last-Modified' => 'Mon, 30 Nov 2026 06:00:00 GMT', 'X-Tamanho' => (string) strlen($corpo)]);
            }
        }

        return Http::response('', 404);
    });
}

function fontesEmpresa(): array
{
    $org = Organization::factory()->create();
    $company = MonitoredCompany::factory()->for(Portfolio::factory()->for($org))->create(['cnpj' => '11222333000181']);

    return [$company, User::factory()->for($org)->create()];
}

it('loads the ANM mining rights of companies only, once per process, reading Windows-1252 and broken municipality cells', function () {
    fontesFake();
    test()->artisan('vigilo:fontes-bens', ['fonte' => ['anm']])
        ->expectsOutputToContain('Direitos minerários (ANM): 3 registros de empresas')
        ->assertSuccessful();

    $linhas = DB::table('bens_minerarios')->orderBy('processo')->get()->keyBy('processo');

    expect($linhas->keys()->all())->toBe(['810544/2020', '830001/2010', '830002/2015'])
        ->and($linhas['830001/2010']->fase)->toBe('Concessão de Lavra')
        ->and($linhas['830001/2010']->substancias)->toBe('MINÉRIO DE OURO')
        ->and($linhas['830002/2015']->cnpj_basico)->toBe('11222333')
        ->and($linhas['810544/2020']->municipios)->toBe('Área Operacional Lagoa Mirim - RS, SANTA VITÓRIA DO PALMAR - RS')
        ->and($linhas['810544/2020']->substancias)->toBe('AREIA, ARGILA')
        ->and($linhas['810544/2020']->usos)->toBe('Construção civil, Industrial')
        ->and(DB::table('bens_minerarios')->where('titular', 'like', '%JOSE%')->exists())->toBeFalse()
        ->and(DB::table('bens_minerarios')->whereRaw('length(cnpj) <> 14')->exists())->toBeFalse();

    Http::assertSent(fn (Request $r): bool => $r->hasHeader('User-Agent', 'Vigilo/1.0 (+dados abertos)'));
});

it('loads the ANEEL plants with the share of each company and the plant data from SIGA', function () {
    fontesFake();
    test()->artisan('vigilo:fontes-bens', ['fonte' => ['aneel']])->assertSuccessful();

    $usinas = DB::table('bens_usinas')->where('cnpj_basico', '11222333')->orderBy('ceg')->get();

    expect($usinas)->toHaveCount(2)
        ->and((float) $usinas[1]->participacao)->toBe(60.0)
        ->and((float) $usinas[1]->potencia_kw)->toBe(11500.0) // fiscalizada
        ->and($usinas[1]->uf)->toBe('MG')
        ->and($usinas[1]->fim_vigencia)->toStartWith('2030-07-07')
        ->and((float) $usinas[0]->potencia_kw)->toBe(850.0) // sem fiscalizada: a outorgada
        ->and(DB::table('bens_usinas')->count())->toBe(3) // a PF ficou fora
        ->and(DB::table('bens_usinas')->where('nome', 'Solar José')->exists())->toBeFalse();
});

it('loads the BNDES contracts (one row per sub-credit) and never a masked document', function () {
    fontesFake();
    test()->artisan('vigilo:fontes-bens', ['fonte' => ['bndes']])->assertSuccessful();

    expect(DB::table('bndes_financiamentos')->count())->toBe(3)
        ->and(DB::table('bndes_financiamentos')->where('contrato', '5550001')->sum('valor_contratado'))->toEqual(1250000.5)
        ->and(DB::table('bndes_financiamentos')->where('contrato', '4440001')->value('agente'))->toBe('BANCO AURORA SA')
        ->and(DB::table('bndes_financiamentos')->where('contrato', '5550001')->value('agente'))->toBeNull() // "----------"
        ->and(DB::table('bndes_financiamentos')->where('contrato', '5550001')->value('produto'))->toBe('BNDES FINEM');
});

it('loads only the latest CVM reference form of each company: direct corporate shareholders and declared stakes', function () {
    fontesFake();
    test()->artisan('vigilo:fontes-bens', ['fonte' => ['cvm']])->assertSuccessful();

    $acao = DB::table('bens_acoes_cvm')->sole();

    expect($acao->cnpj)->toBe('11222333000181')
        ->and($acao->companhia)->toBe('BRASIL ACUCAR SA')
        ->and((float) $acao->percentual)->toBe(10.5) // a versão 2, não a 1 (99%)
        ->and((int) $acao->quantidade)->toBe(1000)
        ->and((bool) $acao->controlador)->toBeTrue()
        ->and(DB::table('bens_participacoes_cvm')->sole()->investida)->toBe('Aurora Logistica Ltda');
});

it('skips an unchanged version, keeps the good copy when a file is broken, and reports each source apart', function () {
    fontesFake();
    test()->artisan('vigilo:fontes-bens')->assertSuccessful();
    test()->artisan('vigilo:fontes-bens')->expectsOutputToContain('versão já carregada (3 registros)')->assertSuccessful();

    // ANM sem a coluna do titular (formato mudou) e BNDES pela metade (abaixo da carga anterior).
    config()->set('bens.fontes.anm.arquivos', ['Portaria_de_Lavra']);
    $bndes = explode("\n", fontesBndesCsv());
    fontesFake([
        'anm.test/SCM/Portaria_de_Lavra.csv' => "\"Processo\",\"Fase Atual\"\n\"1/2020\",\"Lavra\"\n",
        'bndes.test/nao-automaticas.csv' => $bndes[0]."\n".$bndes[3]."\n",
    ]);
    test()->artisan('vigilo:fontes-bens', ['--forcar' => true])
        ->expectsOutputToContain('coluna "CPF/CNPJ do titular" ausente')
        ->expectsOutputToContain('cópia anterior mantida')
        ->assertFailed();

    expect(DB::table('bens_minerarios')->count())->toBe(3)
        ->and(DB::table('bndes_financiamentos')->count())->toBe(3)
        ->and(MaintenanceRun::ultima(MaintenanceRun::KIND_FONTE_ANM)?->isSuccess())->toBeFalse()
        ->and(MaintenanceRun::ultima(MaintenanceRun::KIND_FONTE_BNDES)?->isSuccess())->toBeFalse()
        ->and(MaintenanceRun::ultima(MaintenanceRun::KIND_FONTE_ANEEL)?->isSuccess())->toBeTrue() // as outras seguem
        ->and(MaintenanceRun::ultima(MaintenanceRun::KIND_FONTE_CVM)?->isSuccess())->toBeTrue();

    test()->artisan('vigilo:fontes-bens', ['fonte' => ['detran']])->assertExitCode(2);
});

it('is a set of routines on the admin card, run daily at 07:30 Brasília, before the debtor sweep', function () {
    fontesFake();
    test()->artisan('vigilo:fontes-bens')->assertSuccessful();

    $rotinas = collect(app(StatusRotinas::class)->todas())->keyBy('nome');

    foreach (['Direitos minerários (ANM)', 'Usinas de energia (ANEEL)', 'Financiamentos do BNDES', 'Ações e participações (CVM)'] as $nome) {
        expect($rotinas[$nome]->situacao ?? null)->toBe('ok');
    }

    $evento = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'vigilo:fontes-bens'));
    expect($evento?->expression)->toBe('30 7 * * *')
        ->and($evento?->timezone)->toBe('America/Sao_Paulo');
});

it('says "not checked" (never "none") for each source before its copy is loaded', function () {
    [, $user] = fontesEmpresa();

    Livewire::actingAs($user)->test(AtivosRegistrados::class, ['cnpj' => '11222333000181'])
        ->assertSee('Cópia do Cadastro Mineiro indisponível no momento')
        ->assertSee('Cópia dos agentes de geração indisponível no momento')
        ->assertSee('Cópia dos formulários da CVM indisponível no momento')
        ->assertSee('Cópia das operações do BNDES indisponível no momento')
        ->assertDontSee('Nenhum processo minerário');
});

it('shows mining rights, plants, shares, declared stakes and BNDES contracts on the recovery tab', function () {
    fontesFake();
    test()->artisan('vigilo:fontes-bens')->assertSuccessful();
    [$company, $user] = fontesEmpresa();

    Livewire::actingAs($user)->test(RecuperacaoPagina::class, ['company' => $company])->assertSeeLivewire(AtivosRegistrados::class);

    Livewire::actingAs($user)->test(AtivosRegistrados::class, ['cnpj' => '11222333000181'])
        ->assertSee('1 título(s) de lavra · 1 pesquisa(s) · 0 requerimento(s)')
        ->assertSee('830001/2010')
        ->assertSee('MINÉRIO DE OURO')
        ->assertSee('830002/2015') // da filial: mesma pessoa jurídica
        ->assertDontSee('810544/2020') // de outra empresa
        ->assertSee('PCH Aurora')
        ->assertSee('pequena central hidrelétrica · 11,5 MW · MG')
        ->assertSee('60% da usina')
        ->assertSee('BRASIL ACUCAR SA')
        ->assertSee('10,50% das ações')
        ->assertSee('controladora')
        ->assertSee(route('empresas.perfil', '77888999000100'), false)
        ->assertSee('Aurora Logistica Ltda')
        ->assertSee('1 financiamento(s) BNDES ativo(s) · R$ 1.250.000,50')
        ->assertSee('AMPLIACAO DA FABRICA DE PAES')
        ->assertSee('garantia: real')
        ->assertSee('via BANCO AURORA SA');

    // Empresa sem nada nas fontes já carregadas: "nenhum", agora sim.
    Livewire::actingAs($user)->test(AtivosRegistrados::class, ['cnpj' => '11444777000161'])
        ->assertSee('Nenhum processo minerário em nome desta empresa')
        ->assertSee('Não aparece como dona de usina de geração')
        ->assertSee('Não aparece como acionista direta de companhia aberta')
        ->assertSee('Nenhum financiamento direto ou indireto não automático do BNDES');
});

it('says how many are listed when a section hits the card limit', function () {
    DB::table('fontes_bens_cargas')->insert(['fonte' => 'anm', 'versao' => 'x', 'linhas' => 12, 'carregado_em' => now()]);
    for ($i = 1; $i <= 12; $i++) {
        DB::table('bens_minerarios')->insert(['cnpj' => '11222333000181', 'cnpj_basico' => '11222333', 'processo' => sprintf('8%05d/2020', $i), 'fase' => $i === 12 ? 'Concessão de Lavra' : 'Requerimento de Pesquisa']);
    }
    [, $user] = fontesEmpresa();

    Livewire::actingAs($user)->test(AtivosRegistrados::class, ['cnpj' => '11222333000181'])
        ->assertSee('Mostrando 10 de 12 (títulos de lavra primeiro)')
        ->assertSeeInOrder(['800012/2020', '800001/2020']);
});

it('404s an invalid CNPJ and 403s a user without an organization', function () {
    $user = User::factory()->for(Organization::factory())->create();

    Livewire::actingAs($user)->test(AtivosRegistrados::class, ['cnpj' => '11222333000182'])->assertNotFound();
    Livewire::actingAs(User::factory()->create(['organization_id' => null]))->test(AtivosRegistrados::class, ['cnpj' => '11222333000181'])->assertForbidden();
});

it('picks the latest CVM form of each company across both yearly files', function () {
    $ano = (int) now()->format('Y');
    // Ano corrente: Brasil Açúcar reapresentou (12%) e a Aurora ainda não entregou.
    fontesFake(["cvm.test/FRE/fre_cia_aberta_{$ano}.zip" => fontesCvmZip($ano, '12.000000', 501, comAurora: false)]);
    test()->artisan('vigilo:fontes-bens', ['fonte' => ['cvm']])->assertSuccessful();

    expect((float) DB::table('bens_acoes_cvm')->sole()->percentual)->toBe(12.0) // o do ano corrente
        ->and(DB::table('bens_participacoes_cvm')->sole()->investida)->toBe('Aurora Logistica Ltda'); // só no ano anterior: fica

    // Formulário do ano corrente mais velho que o do anterior (data de referência): vale o anterior.
    fontesFake(["cvm.test/FRE/fre_cia_aberta_{$ano}.zip" => fontesCvmZip($ano, '12.000000', 501, comAurora: false, anoReferencia: $ano - 2)]);
    test()->artisan('vigilo:fontes-bens', ['fonte' => ['cvm'], '--forcar' => true])->assertSuccessful();

    expect((float) DB::table('bens_acoes_cvm')->sole()->percentual)->toBe(10.5);
});

it('refuses a file with too many broken lines (format changed) and keeps the copy', function () {
    fontesFake();
    test()->artisan('vigilo:fontes-bens', ['fonte' => ['bndes']])->assertSuccessful();

    $linhas = explode("\n", trim(fontesBndesCsv()));
    $tortas = array_fill(0, 5, '"SO";"DUAS COLUNAS"');
    fontesFake(['bndes.test/nao-automaticas.csv' => implode("\n", [...$linhas, ...$tortas])."\n"]);
    test()->artisan('vigilo:fontes-bens', ['fonte' => ['bndes'], '--forcar' => true])
        ->expectsOutputToContain('linhas tortas (formato mudou?)')
        ->assertFailed();

    expect(DB::table('bndes_financiamentos')->count())->toBe(3);
});

it('says "not checked" when a loaded copy cannot be read (never "none")', function () {
    DB::table('fontes_bens_cargas')->insert(['fonte' => 'anm', 'versao' => 'x', 'linhas' => 1, 'carregado_em' => now()]);
    DB::table('fontes_bens_cargas')->insert(['fonte' => 'bndes', 'versao' => 'x', 'linhas' => 1, 'carregado_em' => now()]);
    Schema::drop('bens_minerarios');
    [, $user] = fontesEmpresa();

    Livewire::actingAs($user)->test(AtivosRegistrados::class, ['cnpj' => '11222333000181'])
        ->assertSee('Cópia do Cadastro Mineiro indisponível no momento')
        ->assertDontSee('Nenhum processo minerário')
        ->assertSee('Nenhum financiamento direto'); // as outras seções seguem
});

it('keeps individuals apart: CVM with the full CPF (direct and behind a holding), ANM and ANEEL with the masked CPF and name', function () {
    fontesFake();
    test()->artisan('vigilo:fontes-bens', ['fonte' => ['anm', 'aneel', 'cvm']])->assertSuccessful();

    $minerario = DB::table('pf_minerarios')->sole();
    expect($minerario->cpf_meio)->toBe('982247')
        ->and($minerario->nome_norm)->toBe('MARIA SOUZA')
        ->and($minerario->processo)->toBe('830004/2021')
        ->and($minerario->substancias)->toBe('QUARTZITO');

    $usina = DB::table('pf_usinas')->sole();
    expect($usina->cpf_meio)->toBe('982247')
        ->and($usina->usina)->toBe('PCH Aurora')
        ->and((float) $usina->participacao)->toBe(5.0)
        ->and($usina->uf)->toBe('MG');

    $acoes = DB::table('pf_acoes_cvm')->orderBy('cpf')->get()->keyBy('cpf');
    expect(DB::table('pf_acoes_cvm')->orderBy('cpf')->pluck('cpf')->all())->toBe(['11144477735', '52998224725'])
        ->and((bool) $acoes['52998224725']->direta)->toBeTrue()
        ->and($acoes['52998224725']->companhia)->toBe('BRASIL ACUCAR SA')
        ->and((float) $acoes['52998224725']->percentual)->toBe(3.0)
        ->and($acoes['52998224725']->cpf_meio)->toBe('982247')
        ->and((bool) $acoes['11144477735']->direta)->toBeFalse()
        ->and($acoes['11144477735']->cnpj_companhia)->toBe('22333444000155')
        ->and($acoes['11144477735']->companhia)->toBe('HOLDING PEREIRA SA')
        ->and($acoes['11144477735']->via_companhia)->toBe('BRASIL ACUCAR SA')
        ->and((float) $acoes['11144477735']->percentual)->toBe(80.0)
        ->and(DB::table('pf_acoes_cvm')->where('nome', 'like', '%JOSE%')->exists())->toBeFalse() // CPF inválido no fixture
        ->and(DB::table('bens_acoes_cvm')->count())->toBe(1); // a tabela de empresas como antes

    // Recarga troca também as tabelas de pessoa física (nada duplica).
    test()->artisan('vigilo:fontes-bens', ['fonte' => ['anm', 'aneel', 'cvm'], '--forcar' => true])->assertSuccessful();
    expect(DB::table('pf_minerarios')->count())->toBe(1)
        ->and(DB::table('pf_acoes_cvm')->count())->toBe(2)
        ->and(DB::table('pf_usinas')->count())->toBe(1);
});
