<?php

declare(strict_types=1);

namespace Backups;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Mails;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** A mail when backups fail. One when it happened twice in a row, and no further one until a backup was good again. */
final class Notice extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param array<string, string|int> $values */
    public function __construct(private readonly string $about, private readonly array $values, private readonly string $code, private readonly string $link) {}

    public static function aboutServer(Care $care, Server $server, string $code): void
    {
        if ($care->failures < 2 || $care->mailed_at !== null) {
            return;
        }
        $care->update(['mailed_at' => CarbonImmutable::now()]);
        $told = Told::server($code === 'incomplete' ? 'backup_incomplete' : 'backup_failed', $care, $server, ['count' => $care->failures], $code);
        $notice = fn (): self => new self('server', ['name' => $server->name, 'count' => $care->failures, 'last' => $care->good_at?->toDateTimeString('minute') ?? '-'], $code, url("/server/$server->uuidShort/backups-plus"));
        $owner = $server->user;
        if (! $told && Options::get('mail_person') && $owner !== null) {
            $owner->notify($notice()->locale($owner->language));
        }
        $address = Options::get('mail');
        if ($address !== '' && $address !== $owner?->email) {
            Mails::route('mail', $address)->notify($notice());
        }
    }

    /** The second copies of a server fail again and again. For whoever looks after the storages. */
    public static function aboutCopy(Care $care, Server $server, string $code): void
    {
        if ($care->copy_failures < 2 || $care->copy_mailed_at !== null) {
            return;
        }
        $care->update(['copy_mailed_at' => CarbonImmutable::now()]);
        Told::owner('copy_failed', $server, ['server' => $server->name, 'count' => $care->copy_failures], $code);
        self::toOwner(fn (): self => new self('copy', ['name' => $server->name, 'count' => $care->copy_failures], $code, url('/panel/backups-plus')));
    }

    public static function aboutPlace(Place $place, string $code): void
    {
        Told::owner('storage_failed', null, ['storage' => $place->name], $code);
        $notice = fn (): self => new self('place', ['name' => $place->name], $code, url('/panel/backups-plus'));
        self::toOwner($notice);
    }

    /** @param callable(): self $notice */
    private static function toOwner(callable $notice): void
    {
        $address = Options::get('mail');
        if ($address !== '') {
            Mails::route('mail', $address)->notify($notice());

            return;
        }
        User::query()->where('root_admin', true)->get()->each(fn (User $user) => $user->notify($notice()->locale($user->language)));
    }

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $word = fn (string $key): string => (string) trans("ext-backups-plus::mail.{$this->about}_$key", $this->values);

        return (new MailMessage)->error()->subject($word('subject'))->greeting($word('subject'))->line($word('text'))
            ->line((string) trans('ext-backups-plus::mail.reason', ['reason' => Refusal::words($this->code)]))->action((string) trans('ext-backups-plus::mail.open'), $this->link);
    }
}
