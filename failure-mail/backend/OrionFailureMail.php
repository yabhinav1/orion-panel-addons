<?php

// The three small classes of Orion Failure Mail. backend/hooks/boot.php explains what they are for.

use App\Models\User;
use App\Notifications\ServerInstalled;
use App\Services\Notifications\NotificationPreferenceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

if (! class_exists('OrionNotificationPreferences', false)) {
    /** The panel's notice settings, with an Email switch that works for two more kinds. */
    class OrionNotificationPreferences extends NotificationPreferenceService
    {
        /** The kinds that get an email here. Their default stays off. */
        public const WITH_EMAIL = ['server-failures', 'extension-alerts'];

        public function definitions(User $user): array
        {
            return array_map(function (array $row): array {
                if (in_array($row['category'] ?? '', self::WITH_EMAIL, true)) {
                    $row['emailAvailable'] = true;
                }

                return $row;
            }, parent::definitions($user));
        }

        public function update(User $user, string $category, bool $database, bool $email): array
        {
            if (! in_array($category, self::WITH_EMAIL, true)) {
                return parent::update($user, $category, $database, $email);
            }
            // The panel would force "email" to off for these two; save what the member chose.
            DB::table('notification_preferences')->updateOrInsert(
                ['user_id' => $user->id, 'category' => $category],
                ['database' => $database, 'email' => $email],
            );

            return ['category' => $category, 'database' => $database, 'email' => $email];
        }
    }

    /** The panel's "server installed" notice, which can now also mail a failure. */
    class OrionServerInstalled extends ServerInstalled
    {
        public function via(?User $notifiable = null): array
        {
            $channels = parent::via($notifiable);
            if (! $notifiable || $this->successful || ! $this->sendEmail || in_array('mail', $channels, true)) {
                return $channels;
            }
            $event = $this->initialInstall ? 'install-failed' : 'reinstall-failed';
            if (app(NotificationPreferenceService::class)->isEnabled($notifiable, $event, 'email')) {
                $channels[] = 'mail';
            }

            return $channels;
        }

        public function toMail(): MailMessage
        {
            if ($this->successful) {
                return parent::toMail();
            }
            $again = $this->initialInstall ? 'installed' : 'reinstalled';

            return (new MailMessage())
                ->error()
                ->subject(($this->initialInstall ? 'Installation failed' : 'Reinstallation failed').': '.$this->server->name)
                ->greeting('Hello '.$this->user->username.'.')
                ->line('Your server could not be '.$again.'. It will not start until an install goes through.')
                ->line('Server Name: '.$this->server->name)
                ->line('Open the server to see what went wrong. You can run the install again from its Settings page.')
                ->action('Open the server', url('/server/'.$this->server->uuidShort));
        }
    }

    /** The email an admin gets when an add-on threw an error (the notice in the panel is the panel's own). */
    class OrionExtensionFailedMail extends Notification implements ShouldQueue
    {
        use Queueable;

        public function __construct(public string $name) {}

        public function via(?User $notifiable = null): array
        {
            return ['mail'];
        }

        public function toMail(): MailMessage
        {
            return (new MailMessage())
                ->error()
                ->subject('Extension error: '.$this->name)
                ->line('The add-on "'.$this->name.'" threw an error in the panel.')
                ->line('The panel keeps running; the part that add-on provides may not work until it is repaired.')
                ->line('You get this email at most once every 6 hours for the same add-on.')
                ->action('Open Extensions', url('/admin/extensions'));
        }
    }
}
