<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso de bens novos em pessoas físicas monitoradas (Vigilo interno). Só para
 * quem pode ver dado sensível, e SEM dado pessoal: nem CPF, nem nome, nem o
 * bem — o e-mail sai do controle do app; os detalhes ficam na tela, que
 * confere a permissão e registra a consulta. Nunca vai para webhook.
 */
class PessoasMonitoradasNovidades extends Notification implements ShouldQueue
{
    use Queueable;

    /** Na fila, com novas tentativas: SMTP fora não derruba a varredura nem perde o aviso. */
    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public function __construct(public readonly int $total) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("[Vigilo] {$this->total} bem(ns) novo(s) em pessoas físicas monitoradas")
            ->greeting('Recuperação de crédito')
            ->line("A varredura encontrou {$this->total} bem(ns) novo(s) em pessoas físicas que a sua organização monitora.")
            ->line('Por ser dado sensível, os detalhes ficam só no Vigilo (acesso restrito e registrado).')
            ->action('Ver no Vigilo', route('recuperacao.pessoas'));
    }
}
