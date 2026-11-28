<?php

declare(strict_types=1);

namespace Rta\ApiHealth;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The "went down" / "recovered" email. */
class HealthAlert extends Notification
{
    public const DOWN = 'down';
    public const RECOVERED = 'recovered';

    private function __construct(
        public readonly string $type,
        public readonly string $monitor,
        public readonly CarbonImmutable $downSince,
        public readonly ?CheckResult $result = null,
        public readonly ?CarbonImmutable $recoveredAt = null,
        public readonly ?int $downtimeSeconds = null,
    ) {
    }

    public static function down(CheckResult $result): self
    {
        return new self(self::DOWN, $result->monitor, $result->checkedAt, $result);
    }

    public static function recovered(string $monitor, CarbonImmutable $downSince, CarbonImmutable $recoveredAt): self
    {
        $downtime = max(0, $recoveredAt->getTimestamp() - $downSince->getTimestamp());

        return new self(self::RECOVERED, $monitor, $downSince, null, $recoveredAt, $downtime);
    }

    /** @return list<string> */
    public function via(mixed $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(mixed $notifiable): MailMessage
    {
        return $this->type === self::DOWN ? $this->downMail() : $this->recoveredMail();
    }

    public static function humanDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds.' '.($seconds === 1 ? 'second' : 'seconds');
        }

        return CarbonInterval::seconds($seconds)->cascade()->forHumans(['parts' => 2]);
    }

    private function downMail(): MailMessage
    {
        $r = $this->result;

        $mail = (new MailMessage())
            ->error()
            ->subject(sprintf('[%s] API down: %s', config('app.name'), $this->monitor))
            ->greeting(sprintf('%s is down', $this->monitor))
            ->line(sprintf('**Monitor:** %s', $this->monitor))
            ->line(sprintf('**Down since:** %s', $this->downSince->toDateTimeString()))
            ->line(sprintf('**Reason:** %s', $r?->error ?? 'Unknown error'));

        if ($r?->errorSource !== null) {
            $mail->line(sprintf('**Error source:** %s', $r->errorSource));
        }

        if ($r?->httpStatus !== null) {
            $mail->line(sprintf('**HTTP status:** %d', $r->httpStatus));
        }

        return $mail->line('You will get another email when it recovers.');
    }

    private function recoveredMail(): MailMessage
    {
        return (new MailMessage())
            ->success()
            ->subject(sprintf('[%s] API recovered: %s', config('app.name'), $this->monitor))
            ->greeting(sprintf('%s is back up', $this->monitor))
            ->line(sprintf('**Monitor:** %s', $this->monitor))
            ->line(sprintf('**Down since:** %s', $this->downSince->toDateTimeString()))
            ->line(sprintf('**Recovered at:** %s', $this->recoveredAt?->toDateTimeString()))
            ->line(sprintf('**Downtime:** %s', self::humanDuration((int) $this->downtimeSeconds)));
    }
}
