<?php

use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransportFactory;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

if (! class_exists('AnnieMailTransport')) {
    /**
     * Sends every panel mail over one of two routes:
     *   main:   Brevo, from noreply@annie.monster
     *   backup: Oracle's mail service, from noreply@annie.dpdns.org
     * The backup is used when the main route refuses or cannot be reached, and at once (without
     * trying the main route) when the main domain is no longer ours: its name servers are not
     * the expected ones any more.
     */
    final class AnnieMailTransport implements TransportInterface
    {
        /** How long the answer to "is the main domain still ours" is remembered, in seconds. */
        private const DOMAIN_CHECK_EVERY = 1800;

        private array $settings;
        private ?bool $mainAlive = null;
        private int $checkedAt = 0;

        public function __construct(array $settings)
        {
            $this->settings = $settings;
        }

        /** Reads and checks the settings file. Returns null when it cannot be used. */
        public static function readSettings(string $file): ?array
        {
            if (! is_readable($file)) {
                return null;
            }
            $data = json_decode((string) file_get_contents($file), true);
            if (! is_array($data)) {
                return null;
            }
            foreach (['main', 'backup'] as $route) {
                foreach (['host', 'port', 'user', 'pass', 'from_address', 'from_name'] as $key) {
                    if (empty($data[$route][$key])) {
                        return null;
                    }
                }
            }

            return $data;
        }

        public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
        {
            if (! $message instanceof Email) {
                // Not a normal mail object (the panel never sends these): main route, unchanged.
                return $this->smtp('main')->send($message, $envelope);
            }

            if ($this->mainDomainAlive()) {
                try {
                    return $this->sendOver('main', $message);
                } catch (\Throwable $e) {
                    Log::warning('annie-mail: main route failed, using the backup. '.$e->getMessage());
                }
            }

            return $this->sendOver('backup', $message);
        }

        public function __toString(): string
        {
            return 'annie://main-then-backup';
        }

        private function sendOver(string $route, Email $original): ?SentMessage
        {
            $cfg = $this->settings[$route];
            $mail = clone $original;
            $mail->from(new Address($cfg['from_address'], $cfg['from_name']));
            if (! empty($cfg['reply_to'])) {
                $mail->replyTo(new Address($cfg['reply_to']));
            }

            return $this->smtp($route)->send($mail, Envelope::create($mail));
        }

        private function smtp(string $route): TransportInterface
        {
            $cfg = $this->settings[$route];

            // Port 587: the connection starts plain and is switched to encrypted (STARTTLS) by itself.
            return (new EsmtpTransportFactory())->create(
                new Dsn('smtp', $cfg['host'], $cfg['user'], $cfg['pass'], (int) $cfg['port'])
            );
        }

        /**
         * Is the main domain still ours? Looks up its name servers and expects the configured
         * ending (cloudflare.com). An expired domain is moved to the seller's parking servers, or
         * disappears: both count as "gone". A lookup that fails outright counts as "still ours",
         * because then the main route is simply tried and the backup takes over if it fails.
         */
        private function mainDomainAlive(): bool
        {
            $check = $this->settings['main_domain_check'] ?? null;
            if (empty($check['domain']) || empty($check['nameserver_ends_with'])) {
                return true;
            }
            if ($this->mainAlive !== null && time() - $this->checkedAt < self::DOMAIN_CHECK_EVERY) {
                return $this->mainAlive;
            }
            $records = @dns_get_record($check['domain'], DNS_NS);
            if ($records === false) {
                $alive = true;
            } else {
                $alive = false;
                foreach ($records as $record) {
                    if (str_ends_with(strtolower($record['target'] ?? ''), strtolower($check['nameserver_ends_with']))) {
                        $alive = true;
                    }
                }
                if (! $alive) {
                    Log::warning('annie-mail: '.$check['domain'].' no longer uses the expected name servers; sending from the backup address.');
                }
            }
            $this->mainAlive = $alive;
            $this->checkedAt = time();

            return $alive;
        }
    }
}
