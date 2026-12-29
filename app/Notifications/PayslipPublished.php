<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Payslip;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Spec F13: the email a staff member gets when HR publishes the run holding their
 * payslip (and, for a run published before that email existed, from payroll:payslip-ready
 * on the 5th). It names the month and links to the payslip behind the login; it carries
 * no money amount at all (decided 29 Dec 2026). Only the payslip id and the words for the
 * email are kept, so no amount sits in the queued job either.
 */
class PayslipPublished extends Notification implements ShouldQueue
{
    use Queueable;

    public readonly int $payslipId;

    public readonly string $label;

    /**
     * The payment date as the email states it, or null to leave the line out: final pay
     * held for CP22A stays out of the bank file until HR releases it, so the run's date
     * is not true for that person.
     */
    public readonly ?string $paymentDate;

    public function __construct(Payslip $payslip)
    {
        $run = $payslip->payrollRun;
        $this->payslipId = $payslip->id;
        $this->label = $run?->label ?? 'payroll';
        $this->paymentDate = $payslip->held_for_cp22a ? null : ($run?->payment_date?->format('j F Y') ?? 'to be confirmed');
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Your '.$this->label.' payslip is ready')
            ->greeting('Hi '.$notifiable->name.',')
            ->line('Your payslip for '.$this->label.' has been issued.')
            ->action('View payslip', route('app.screen', ['screen' => 'payroll-my', 'payslip' => $this->payslipId]));

        return $this->paymentDate === null ? $mail : $mail->line('Payment date: '.$this->paymentDate.'.');
    }
}
