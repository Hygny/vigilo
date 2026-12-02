<?php

declare(strict_types=1);

use App\Console\Commands\SweepDevedores;
use App\Console\Commands\SweepPessoasMonitoradas;
use App\Models\PessoaConsulta;
use App\Models\WebhookDelivery;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Alerta de sanção nova (CGU): varre a carteira inteira 1× por dia, fora do
// refresh da Receita, na janela em que a CGU libera mais req/min (00–06h de
// Brasília — a app roda em UTC, daí o fuso explícito). Duas passadas: a das
// 04:00 só retoma o que a da 01:00 não checou (disjuntor, deploy no meio).
// Um único evento = um único mutex, então as passadas nunca se sobrepõem. O
// teto do mutex (170 min) fica abaixo das 3h entre as passadas — se o processo
// em background morrer, a das 04:00 já encontra o mutex liberado. Comporta
// ~20 mil empresas a 120/min; acima disso, subir o teto junto com o intervalo
// entre as passadas. runInBackground para não segurar o scheduler.
Schedule::command('vigilo:varrer-sancoes')
    ->cron('0 1,4 * * *')
    ->timezone((string) config('risco.sweep.timezone'))
    ->name('vigilo-sweep-sanctions')
    ->withoutOverlapping(170)
    ->runInBackground();

// KYB contínuo: todo dia às 03:00 dispara os refreshes dos portfólios agendados
// para aquele dia (dia configurável, e vários dias, por portfólio).
Schedule::command('portfolios:run-scheduled')
    ->dailyAt('03:00')
    ->name('vigilo-portfolio-schedules')
    ->withoutOverlapping();

// Poda os logs append-only: entregas de webhook (retenção em config/webhook.php)
// e a trilha de consultas a pessoas (cnpj.pessoas.retencao_dias).
Schedule::command('model:prune', ['--model' => [WebhookDelivery::class, PessoaConsulta::class]])
    ->dailyAt('03:30')
    ->name('vigilo-prune-logs')
    ->withoutOverlapping();

// Cópia local das sanções da CGU (CEIS/CNEP/CEPIM) para o risco de qualquer
// empresa: todo dia, de manhã e no começo da tarde (cada fonte publica num dia
// e horário próprios; a 2ª passada pega o que saiu depois da 1ª). Arquivo já
// carregado = no-op de uma requisição por fonte.
Schedule::command('vigilo:sancoes-cgu')
    ->cron('30 8,14 * * *')
    ->timezone((string) config('risco.sweep.timezone'))
    ->name('vigilo-sancoes-cgu')
    ->withoutOverlapping(60)
    ->runInBackground();

// Risco das empresas LIGADAS à carteira (grafo + PGFN + cópia da CGU + Lista
// Suja, tudo local): todo dia depois da cópia da CGU (08:30). A 2ª passada só
// retoma quem a 1ª não checou (disjuntor/base fora).
Schedule::command('vigilo:varrer-risco-ao-redor')
    ->cron('30 9,12 * * *')
    ->timezone((string) config('risco.sweep.timezone'))
    ->name('vigilo-risco-ao-redor')
    ->withoutOverlapping(120)
    ->runInBackground();

// Devedoras monitoradas (recuperação de crédito): bem, crédito ou possível
// sucessora NOVOS viram alerta. Depois da cópia do RAB (07:15); a 2ª passada
// retoma quem a 1ª não checou.
Schedule::command('vigilo:varrer-devedores')
    ->cron(SweepDevedores::CRON)
    ->timezone((string) config('risco.sweep.timezone'))
    ->name('vigilo-devedores')
    ->withoutOverlapping(120)
    ->runInBackground();

// Pessoas físicas devedoras monitoradas (Vigilo interno): bem NOVO vira alerta
// na tela e e-mail sem dado pessoal, só para quem pode ver dado sensível.
Schedule::command('vigilo:varrer-pessoas')
    ->cron(SweepPessoasMonitoradas::CRON)
    ->timezone((string) config('risco.sweep.timezone'))
    ->name('vigilo-pessoas-monitoradas')
    ->withoutOverlapping(120)
    ->runInBackground();

// Cópia local do Registro Aeronáutico Brasileiro (ANAC, publicado todo dia):
// bens para recuperação de crédito. Arquivo já carregado = no-op de 1 download.
Schedule::command('vigilo:aeronaves-anac')
    ->dailyAt('07:15')
    ->timezone((string) config('risco.sweep.timezone'))
    ->name('vigilo-aeronaves-anac')
    ->withoutOverlapping(60)
    ->runInBackground();

// Cópias locais de direitos minerários (ANM), usinas (ANEEL), financiamentos
// (BNDES) e ações (CVM), antes da varredura das devedoras (08:00). Versão já
// carregada = só os HEADs.
Schedule::command('vigilo:fontes-bens')
    ->dailyAt('07:30')
    ->timezone((string) config('risco.sweep.timezone'))
    ->name('vigilo-fontes-bens')
    ->withoutOverlapping(120)
    ->runInBackground();
