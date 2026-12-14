<?php

/*
 * Orion Hosting version 2.2: backups to the member's own storage.
 *
 * The owner of a server on a plan can send its backups to a place of their own instead of ours:
 *
 *   A bucket      any S3-style storage on the list below (Backblaze B2, Cloudflare R2, Amazon S3,
 *                 Wasabi, DigitalOcean Spaces, Oracle). They type the address, bucket, key and secret;
 *                 the panel writes and deletes a small test file before saving, so a wrong key is
 *                 found at once. Only those providers' addresses are taken, and never one that
 *                 points inside a private network.
 *   Google Drive  "Connect Google Drive" asks Google for the right to add files (drive.file: we can
 *                 only see the files we made, nothing else in their Drive). A folder "Orion backups"
 *                 is made there. Needs the Drive API and the return addresses in Google Cloud, so it
 *                 stays off until the site owner switches "drive_on" on.
 *
 * Then "Where backups go" on Manage says "Our storage" or "My own storage". With their own storage:
 *   - the daily backup goes there (no size limit of ours, any plan, also with no backup places)
 *   - "Back up now" sends one there at once (4 a day at most)
 *   - the last N copies are kept (they pick N, 1 to 10); only our own files are ever deleted there
 * Backups made in the panel itself still go to our storage as before.
 *
 * The copying is done on the machine that holds the server, by the helper orion-store
 * (store/orion-store.py): it asks /orion-hosting/store/next with the machine key (the same key as the
 * sleep helper), packs the server's folder and streams it straight to their storage with rclone
 * (nothing is written to our disk), then tells /orion-hosting/store/done how it went.
 *
 * Their keys and the Drive token are kept encrypted with the panel's own key and are never shown again.
 *
 * Tables: orion_hosting_store (one per server), orion_hosting_store_jobs (each copy).
 */

use App\Exceptions\DisplayException;
use App\Models\Server;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class OrionHostingStore
{
    public const TABLE = 'orion_hosting_store';
    public const JOBS = 'orion_hosting_store_jobs';
    public const MAX_GB = 60;            // bigger than this is not packed (it would take hours)
    public const MANUAL_PER_DAY = 4;
    public const FOLDER = 'Orion backups';

    /** Host ends with => the name shown. Nothing else is taken as an address. */
    private const HOSTS = [
        'backblazeb2.com' => 'Backblaze B2',
        'r2.cloudflarestorage.com' => 'Cloudflare R2',
        'amazonaws.com' => 'Amazon S3',
        'wasabisys.com' => 'Wasabi',
        'digitaloceanspaces.com' => 'DigitalOcean Spaces',
        'oraclecloud.com' => 'Oracle',
    ];

    private static bool $checked = false;

    public static function ready(): void
    {
        if (self::$checked) {
            return;
        }
        self::$checked = true;
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $t): void {
                $t->unsignedInteger('server_id')->primary();
                $t->string('kind', 10);                          // s3 | drive
                $t->text('secret');                              // encrypted JSON
                $t->string('label', 200)->default('');
                $t->unsignedTinyInteger('keep')->default(3);
                $t->boolean('use_own')->default(true);
                $t->timestamp('last_at')->nullable();
                $t->string('last_note', 200)->default('');
                $t->timestamp('created_at')->nullable();
            });
        }
        if (! Schema::hasTable(self::JOBS)) {
            Schema::create(self::JOBS, function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->unsignedInteger('server_id')->index();
                $t->string('why', 10);                           // daily | manual
                $t->string('state', 10)->default('waiting');     // waiting | working | done | failed
                $t->string('note', 200)->default('');
                $t->unsignedBigInteger('size')->default(0);
                $t->timestamp('created_at')->nullable();
                $t->timestamp('started_at')->nullable();
                $t->timestamp('finished_at')->nullable();
                $t->index(['state', 'created_at']);
            });
        }
    }

    private static function row(int $serverId): ?object
    {
        self::ready();

        return DB::table(self::TABLE)->where('server_id', $serverId)->first();
    }

    private static function secretOf(object $row): array
    {
        try {
            return (array) json_decode(Crypt::decryptString((string) $row->secret), true);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Is this server's daily backup going to the member's own storage? */
    public static function usesOwn(int $serverId): bool
    {
        if (! OrionHosting::on('store_on')) {
            return false;
        }
        $row = self::row($serverId);

        return $row !== null && (bool) $row->use_own && ($row->kind !== 'drive' || self::driveReady());
    }

    private static function driveReady(): bool
    {
        return OrionHosting::on('drive_on') && (string) config('panel.auth.google_client_id') !== '' && (string) config('panel.auth.google_client_secret') !== '';
    }

    private static function gb(float $bytes): string
    {
        return $bytes >= 1073741824 ? number_format($bytes / 1073741824, 1).' GB' : max(1, (int) round($bytes / 1048576)).' MB';
    }

    /** What Manage shows (owner of a server on a plan only; called from OrionHostingCare::info). */
    public static function summary(Server $server): array
    {
        $row = self::row((int) $server->id);
        $jobs = DB::table(self::JOBS)->where('server_id', $server->id)->orderByDesc('id')->limit(5)->get()
            ->map(fn ($j) => [
                'why' => $j->why === 'daily' ? 'Daily' : 'Backup now',
                'state' => $j->state,
                'when' => Carbon::parse($j->finished_at ?? $j->started_at ?? $j->created_at)->format('j M, H:i'),
                'size' => (int) $j->size > 0 ? self::gb((float) $j->size) : '',
                'note' => (string) $j->note,
            ])->all();

        return [
            'on' => OrionHosting::on('store_on'),
            'drive' => self::driveReady(),
            'providers' => array_values(self::HOSTS),
            'kind' => $row->kind ?? null,
            'label' => (string) ($row->label ?? ''),
            'keep' => (int) ($row->keep ?? 3),
            'use_own' => $row !== null && (bool) $row->use_own,
            'last' => (string) ($row->last_note ?? ''),
            'busy' => DB::table(self::JOBS)->where('server_id', $server->id)->whereIn('state', ['waiting', 'working'])->exists(),
            'jobs' => $jobs,
            'max_gb' => self::MAX_GB,
        ];
    }

    // ------------------------------------------------------------------ the member's buttons

    private static function mineOnPlan(Request $request, string $identifier): Server
    {
        self::ready();
        if (! OrionHosting::on('store_on')) {
            throw new DisplayException('Backups to your own storage are switched off right now.');
        }
        [$server] = OrionHostingShare::reach($request, $identifier, true);
        if (! DB::table(OrionHosting::SERVERS)->where('server_id', $server->id)->exists()) {
            throw new DisplayException('That is only for servers on a plan.');
        }

        return $server;
    }

    /** POST /servers/{id}/store/s3 {endpoint, region?, bucket, folder?, key_id, secret, keep?}: save after a test write. */
    public static function saveS3(Request $request, string $identifier): JsonResponse
    {
        $server = self::mineOnPlan($request, $identifier);
        $key = 'orion-hosting:store-test:'.$request->user()->id;
        if (Cache::get($key, 0) >= 10) {
            throw new DisplayException('Too many tries. Wait an hour and try again.');
        }
        Cache::put($key, (int) Cache::get($key, 0) + 1, 3600);

        $host = strtolower(trim((string) $request->input('endpoint', '')));
        $host = preg_replace('#^https?://#', '', $host);
        $host = rtrim(explode('/', (string) $host)[0], '.');
        $provider = null;
        foreach (self::HOSTS as $suffix => $name) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                $provider = $name;
                break;
            }
        }
        if ($provider === null || ! preg_match('/^[a-z0-9.-]{4,200}$/', $host)) {
            throw new DisplayException('That address is not one we can send to. It should look like s3.us-west-004.backblazeb2.com (works with '.implode(', ', array_values(self::HOSTS)).').');
        }
        $ips = @gethostbynamel($host) ?: [];
        if ($ips === []) {
            throw new DisplayException('That address does not exist. Copy it again from your storage provider.');
        }
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new DisplayException('That address is not one we can send to.');
            }
        }
        $bucket = trim((string) $request->input('bucket', ''));
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,62}$/', $bucket)) {
            throw new DisplayException('Type the bucket name as your provider shows it.');
        }
        $folder = trim(str_replace('\\', '/', (string) $request->input('folder', '')), '/ ');
        $folder = $folder === '' ? 'orion-backups' : $folder;
        if (! preg_match('#^[A-Za-z0-9._ -]+(/[A-Za-z0-9._ -]+)*$#', $folder) || str_contains($folder, '..') || strlen($folder) > 100) {
            throw new DisplayException('The folder name can only have letters, numbers, spaces, dots, dashes and slashes.');
        }
        $id = trim((string) $request->input('key_id', ''));
        $secret = trim((string) $request->input('secret', ''));
        if (! preg_match('/^[\x21-\x7e]{4,128}$/', $id) || ! preg_match('/^[\x21-\x7e]{8,256}$/', $secret)) {
            throw new DisplayException('Paste the key ID and the secret key from your storage provider.');
        }
        $region = strtolower(trim((string) $request->input('region', '')));
        if ($region !== '' && ! preg_match('/^[a-z0-9-]{2,40}$/', $region)) {
            throw new DisplayException('The region looks wrong. Leave it empty if you are not sure.');
        }
        if ($region === '') {
            $region = self::regionOf($host);
        }
        $keep = max(1, min(10, (int) $request->input('keep', 3)));

        // the test: write a small file and delete it again (deleting is needed to keep only the last copies)
        try {
            $client = new \Aws\S3\S3Client([
                'version' => 'latest', 'region' => $region, 'endpoint' => 'https://'.$host, 'use_path_style_endpoint' => true,
                'credentials' => ['key' => $id, 'secret' => $secret], 'http' => ['timeout' => 20, 'connect_timeout' => 8],
            ]);
            $test = $folder.'/orion-check-'.Str::random(6).'.txt';
            $client->putObject(['Bucket' => $bucket, 'Key' => $test, 'Body' => 'Orion checks it can write here. This file is deleted at once.']);
        } catch (\Aws\Exception\AwsException $e) {
            throw new DisplayException(self::s3Why((string) $e->getAwsErrorCode(), 'write to'));
        } catch (\Throwable $e) {
            throw new DisplayException('Could not reach your storage. Check the address and try again.');
        }
        try {
            $client->deleteObject(['Bucket' => $bucket, 'Key' => $test]);
        } catch (\Throwable $e) {
            throw new DisplayException('We could write but not delete (a test file is left in "'.$folder.'"). Give the key permission to delete too, so old backups can be removed.');
        }

        $label = $provider.': bucket '.$bucket.', folder '.$folder;
        $old = self::row((int) $server->id);
        if ($old !== null && $old->kind === 'drive') {
            self::revoke($old);
        }
        DB::table(self::TABLE)->updateOrInsert(['server_id' => $server->id], [
            'kind' => 's3',
            'secret' => Crypt::encryptString(json_encode(['host' => $host, 'region' => $region, 'bucket' => $bucket, 'folder' => $folder, 'id' => $id, 'secret' => $secret])),
            'label' => mb_substr($label, 0, 200), 'keep' => $keep, 'use_own' => true,
            'last_note' => '', 'last_at' => null, 'created_at' => now(),
        ]);
        Log::info('orion-hosting: "'.$server->name.'" now sends backups to '.$provider.'.');

        return new JsonResponse(['ok' => true, 'label' => $label]);
    }

    private static function regionOf(string $host): string
    {
        foreach ([
            '/^s3\.([a-z0-9-]+)\.backblazeb2\.com$/',
            '/^s3[.-]([a-z0-9-]+)\.amazonaws\.com$/',
            '/^s3\.([a-z0-9-]+)\.wasabisys\.com$/',
            '/\.compat\.objectstorage\.([a-z0-9-]+)\.oraclecloud\.com$/',
        ] as $pattern) {
            if (preg_match($pattern, $host, $m) && $m[1] !== 'dualstack') {
                return $m[1];
            }
        }

        return str_ends_with($host, 'r2.cloudflarestorage.com') ? 'auto' : 'us-east-1';
    }

    private static function s3Why(string $code, string $doing): string
    {
        return match ($code) {
            'InvalidAccessKeyId', 'InvalidAccessKey', 'InvalidToken' => 'Your storage does not know that key ID. Copy it again.',
            'SignatureDoesNotMatch' => 'The secret key does not match the key ID. Copy it again.',
            'NoSuchBucket' => 'There is no bucket with that name. Check the name, and that the address is the one for that bucket\'s region.',
            'AccessDenied', 'Forbidden', 'Unauthorized' => 'The key is not allowed to '.$doing.' that bucket. Give it read and write access to it.',
            'AuthorizationHeaderMalformed', 'IllegalLocationConstraintException', 'PermanentRedirect' => 'The region does not match the bucket. Type the region your provider shows for it.',
            default => 'Your storage said no ('.($code !== '' ? $code : 'no answer').'). Check the address, bucket and keys.',
        };
    }

    /** POST /servers/{id}/store/set {use_own?: 0/1, keep?: 1-10} */
    public static function set(Request $request, string $identifier): JsonResponse
    {
        $server = self::mineOnPlan($request, $identifier);
        $row = self::row((int) $server->id);
        if ($row === null) {
            throw new DisplayException('Connect your storage first.');
        }
        $values = [];
        if ($request->has('use_own')) {
            $values['use_own'] = $request->boolean('use_own');
        }
        if ($request->has('keep')) {
            $values['keep'] = max(1, min(10, (int) $request->input('keep')));
        }
        if ($values === []) {
            throw new DisplayException('Nothing to change.');
        }
        DB::table(self::TABLE)->where('server_id', $server->id)->update($values);

        return new JsonResponse(['ok' => true] + $values);
    }

    /** POST /servers/{id}/store/remove: forget their storage (the copies already there stay theirs). */
    public static function remove(Request $request, string $identifier): JsonResponse
    {
        $server = self::mineOnPlan($request, $identifier);
        $row = self::row((int) $server->id);
        if ($row !== null && $row->kind === 'drive') {
            self::revoke($row);
        }
        DB::table(self::TABLE)->where('server_id', $server->id)->delete();
        DB::table(self::JOBS)->where('server_id', $server->id)->where('state', 'waiting')->delete();

        return new JsonResponse(['ok' => true]);
    }

    /** The server was deleted: let go of their storage (Drive access is handed back) and its waiting copies. */
    public static function forget(int $serverId): void
    {
        self::ready();
        $row = self::row($serverId);
        if ($row !== null && $row->kind === 'drive') {
            self::revoke($row);
        }
        DB::table(self::TABLE)->where('server_id', $serverId)->delete();
        DB::table(self::JOBS)->where('server_id', $serverId)->delete();
    }

    /** POST /servers/{id}/store/now: one backup to their storage, now. */
    public static function now(Request $request, string $identifier): JsonResponse
    {
        $server = self::mineOnPlan($request, $identifier);
        $row = self::row((int) $server->id);
        if ($row === null || ($row->kind === 'drive' && ! self::driveReady())) {
            throw new DisplayException('Connect your storage first.');
        }
        $today = DB::table(self::JOBS)->where('server_id', $server->id)->where('why', 'manual')->where('created_at', '>', now()->subDay())->count();
        if ($today >= self::MANUAL_PER_DAY) {
            throw new DisplayException('That is '.self::MANUAL_PER_DAY.' backups to your storage in a day already. Try again tomorrow, or make one in the panel.');
        }
        if ($server->isSuspended() || $server->status !== null) {
            throw new DisplayException('The server is busy (installing, or suspended). Try again later.');
        }
        self::queue($server, 'manual');

        return new JsonResponse(['ok' => true]);
    }

    /** A copy waits for the helper. Nothing new when one is already waiting or running. Returns the line for the daily note. */
    public static function queue(Server $server, string $why): string
    {
        self::ready();
        $busy = DB::table(self::JOBS)->where('server_id', $server->id)->whereIn('state', ['waiting', 'working'])->exists();
        if (! $busy) {
            DB::table(self::JOBS)->insert(['server_id' => $server->id, 'why' => $why, 'state' => 'waiting', 'created_at' => now()]);
        }
        // only the last 30 copies of each server are remembered
        $ids = DB::table(self::JOBS)->where('server_id', $server->id)->orderByDesc('id')->skip(30)->take(100)->pluck('id')->all();
        if ($ids !== []) {
            DB::table(self::JOBS)->whereIn('id', $ids)->delete();
        }

        return 'Being sent to your own storage ('.now()->format('j M, H:i').').';
    }

    // ------------------------------------------------------------------ Google Drive

    private static function driveReturn(Request $request): string
    {
        $host = strtolower((string) $request->getHost());
        $base = in_array($host, ['panel.annie.dpdns.org', 'panel.annie.monster'], true) ? 'https://'.$host : rtrim((string) config('app.url'), '/');

        return $base.'/extensions/orion-hosting/drive/callback';
    }

    /** GET /servers/{id}/store/drive: where to send the member to let us add files to their Drive. */
    public static function driveStart(Request $request, string $identifier): JsonResponse
    {
        $server = self::mineOnPlan($request, $identifier);
        if (! self::driveReady()) {
            throw new DisplayException('Google Drive is not ready yet. Use a bucket for now.');
        }
        $state = Str::random(40);
        Cache::put('orion-hosting:drive:'.$state, ['user' => (int) $request->user()->id, 'server' => (int) $server->id, 'back' => self::driveReturn($request)], 900);

        return new JsonResponse(['url' => 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => (string) config('panel.auth.google_client_id'),
            'redirect_uri' => self::driveReturn($request),
            'response_type' => 'code',
            'scope' => 'openid email https://www.googleapis.com/auth/drive.file',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ])]);
    }

    /** GET /extensions/orion-hosting/drive/callback (web): Google sends the member back here. */
    public static function driveBack(Request $request): RedirectResponse
    {
        self::ready();
        $done = fn (string $what) => new RedirectResponse('/my-servers?store='.$what);
        $state = (string) $request->query('state', '');
        $ask = strlen($state) === 40 ? Cache::pull('orion-hosting:drive:'.$state) : null;
        if (! is_array($ask)) {
            return $done('expired');
        }
        $user = $request->user();
        if ($user === null || (int) $user->id !== (int) $ask['user']) {
            return $done('login');
        }
        if ((string) $request->query('code', '') === '') {
            return $done('cancelled');
        }
        $server = Server::query()->whereKey($ask['server'])->where('owner_id', $user->id)->first();
        if ($server === null) {
            return $done('failed');
        }
        try {
            $token = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
                'code' => (string) $request->query('code'),
                'client_id' => (string) config('panel.auth.google_client_id'),
                'client_secret' => (string) config('panel.auth.google_client_secret'),
                'redirect_uri' => (string) $ask['back'],
                'grant_type' => 'authorization_code',
            ]);
            $t = (array) $token->json();
            if (! $token->ok() || empty($t['access_token'])) {
                Log::warning('orion-hosting: Google Drive connect failed: '.($t['error'] ?? $token->status()));

                return $done('failed');
            }
            if (! str_contains((string) ($t['scope'] ?? ''), 'drive.file')) {
                return $done('noscope');
            }
            if (empty($t['refresh_token'])) {
                return $done('failed');
            }
            $email = '';
            $parts = explode('.', (string) ($t['id_token'] ?? ''));
            if (count($parts) === 3) {
                $claims = (array) json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true);
                $email = (string) ($claims['email'] ?? '');
            }
            $old = self::row((int) $server->id);
            $oldSecret = $old !== null && $old->kind === 'drive' ? self::secretOf($old) : [];
            $folder = ($oldSecret['email'] ?? null) === $email && ! empty($oldSecret['folder']) ? (string) $oldSecret['folder'] : '';
            if ($folder === '') {
                $made = Http::withToken((string) $t['access_token'])->timeout(20)
                    ->post('https://www.googleapis.com/drive/v3/files?fields=id', ['name' => self::FOLDER, 'mimeType' => 'application/vnd.google-apps.folder']);
                $folder = (string) ($made->json('id') ?? '');
                if ($folder === '') {
                    Log::warning('orion-hosting: could not make the Drive folder: '.$made->status());

                    return $done('failed');
                }
            }
            if ($old !== null && $old->kind === 'drive' && ($oldSecret['refresh'] ?? '') !== $t['refresh_token']) {
                self::revoke($old);
            }
            DB::table(self::TABLE)->updateOrInsert(['server_id' => $server->id], [
                'kind' => 'drive',
                'secret' => Crypt::encryptString(json_encode(['refresh' => (string) $t['refresh_token'], 'folder' => $folder, 'email' => $email])),
                'label' => mb_substr('Google Drive'.($email !== '' ? ' of '.$email : '').', folder "'.self::FOLDER.'"', 0, 200),
                'keep' => (int) ($old->keep ?? 3), 'use_own' => true, 'last_note' => '', 'last_at' => null, 'created_at' => now(),
            ]);
            Log::info('orion-hosting: "'.$server->name.'" now sends backups to Google Drive.');

            return $done('drive');
        } catch (\Throwable $e) {
            Log::warning('orion-hosting: Google Drive connect failed: '.$e->getMessage());

            return $done('failed');
        }
    }

    /** A fresh Drive access token, or the reason there is none. */
    private static function driveToken(array $secret): array
    {
        $answer = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
            'client_id' => (string) config('panel.auth.google_client_id'),
            'client_secret' => (string) config('panel.auth.google_client_secret'),
            'refresh_token' => (string) ($secret['refresh'] ?? ''),
            'grant_type' => 'refresh_token',
        ]);
        $t = (array) $answer->json();
        if ($answer->ok() && ! empty($t['access_token'])) {
            return [(string) $t['access_token'], (int) ($t['expires_in'] ?? 3600), ''];
        }
        if (($t['error'] ?? '') === 'invalid_grant') {
            return ['', 0, 'Google Drive does not let us in any more (it was disconnected in your Google account). Connect it again on Manage.'];
        }

        return ['', 0, 'Google did not answer. It is tried again with the next backup.'];
    }

    private static function revoke(object $row): void
    {
        try {
            $refresh = (string) (self::secretOf($row)['refresh'] ?? '');
            if ($refresh !== '') {
                Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/revoke', ['token' => $refresh]);
            }
        } catch (\Throwable $e) {
            // it runs out by itself when it is not used
        }
    }

    // ------------------------------------------------------------------ the helper on each machine

    /** GET /orion-hosting/store/{next|done} with the machine key (see the top of this file). */
    public static function api(Request $request, string $what): JsonResponse
    {
        OrionHosting::ready();
        self::ready();
        $given = (string) ($request->bearerToken() ?? '');
        if ($given === '' || ! hash_equals(OrionHostingSleep::key(), $given)) {
            return new JsonResponse(['error' => 'not found'], 404);
        }
        $node = (int) $request->query('node', 0);
        Cache::put('orion-hosting:store-helper:'.$node, time(), 600);
        // a copy that never reported back (the machine restarted): failed after 7 hours
        DB::table(self::JOBS)->where('state', 'working')->where('started_at', '<', now()->subHours(7))
            ->update(['state' => 'failed', 'note' => 'Stopped half way (the machine restarted). The next one is made as usual.', 'finished_at' => now()]);

        if ($what === 'ping') {
            return new JsonResponse(['ok' => true]);
        }
        if ($what === 'next') {
            return new JsonResponse(['job' => self::next($node)]);
        }
        if ($what === 'done') {
            self::done((int) $request->query('job', 0), $request->boolean('ok'), (int) $request->query('size', 0), mb_substr((string) $request->query('note', ''), 0, 180));

            return new JsonResponse(['ok' => true]);
        }

        return new JsonResponse(['error' => 'not found'], 404);
    }

    private static function next(int $node): ?array
    {
        $working = DB::table(self::JOBS)->join('servers', 'servers.id', '=', self::JOBS.'.server_id')
            ->where('servers.node_id', $node)->where(self::JOBS.'.state', 'working')->exists();
        if ($working) {
            return null;      // one at a time on each machine
        }
        $jobs = DB::table(self::JOBS)->join('servers', 'servers.id', '=', self::JOBS.'.server_id')
            ->where('servers.node_id', $node)->where(self::JOBS.'.state', 'waiting')
            ->orderBy(self::JOBS.'.id')->limit(5)->get([self::JOBS.'.*']);
        foreach ($jobs as $job) {
            $fail = function (string $why) use ($job): void {
                self::done((int) $job->id, false, 0, $why, true);
            };
            $server = Server::query()->find($job->server_id);
            $row = self::row((int) $job->server_id);
            if ($server === null || $row === null || ! DB::table(OrionHosting::SERVERS)->where('server_id', $job->server_id)->exists()) {
                DB::table(self::JOBS)->where('id', $job->id)->delete();

                continue;
            }
            $secret = self::secretOf($row);
            if ($secret === []) {
                $fail('Your storage settings could not be read. Connect it again on Manage.');

                continue;
            }
            $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(Str::ascii((string) $server->name))), '-');
            $file = now()->format('Y-m-d_Hi').($job->why === 'manual' ? '-now' : '').'-'.($slug !== '' ? mb_substr($slug, 0, 40) : 'server').'.tar.gz';
            if ($row->kind === 's3') {
                $env = [
                    'RCLONE_CONFIG_DEST_TYPE' => 's3',
                    'RCLONE_CONFIG_DEST_PROVIDER' => str_ends_with((string) $secret['host'], 'amazonaws.com') ? 'AWS' : (str_ends_with((string) $secret['host'], 'r2.cloudflarestorage.com') ? 'Cloudflare' : 'Other'),
                    'RCLONE_CONFIG_DEST_ACCESS_KEY_ID' => (string) $secret['id'],
                    'RCLONE_CONFIG_DEST_SECRET_ACCESS_KEY' => (string) $secret['secret'],
                    'RCLONE_CONFIG_DEST_ENDPOINT' => 'https://'.$secret['host'],
                    'RCLONE_CONFIG_DEST_REGION' => (string) $secret['region'],
                    'RCLONE_CONFIG_DEST_FORCE_PATH_STYLE' => 'true',
                    'RCLONE_CONFIG_DEST_NO_CHECK_BUCKET' => 'true',
                ];
                $dir = $secret['bucket'].'/'.$secret['folder'].'/'.$server->uuidShort;
            } else {
                if (! self::driveReady()) {
                    $fail('Google Drive is switched off here for now. Use a bucket, or wait until it is back.');

                    continue;
                }
                [$access, $life, $why] = self::driveToken($secret);
                if ($access === '') {
                    $fail($why);

                    continue;
                }
                $env = [
                    'RCLONE_CONFIG_DEST_TYPE' => 'drive',
                    'RCLONE_CONFIG_DEST_CLIENT_ID' => (string) config('panel.auth.google_client_id'),
                    'RCLONE_CONFIG_DEST_CLIENT_SECRET' => (string) config('panel.auth.google_client_secret'),
                    'RCLONE_CONFIG_DEST_SCOPE' => 'drive.file',
                    'RCLONE_CONFIG_DEST_ROOT_FOLDER_ID' => (string) $secret['folder'],
                    'RCLONE_CONFIG_DEST_TOKEN' => json_encode(['access_token' => $access, 'token_type' => 'Bearer', 'refresh_token' => (string) $secret['refresh'], 'expiry' => now()->addSeconds($life - 60)->toRfc3339String()]),
                ];
                $dir = mb_substr((string) $server->name, 0, 60).' ('.$server->uuidShort.')';
                $dir = str_replace(['/', '\\', ':'], '-', $dir);
            }
            DB::table(self::JOBS)->where('id', $job->id)->where('state', 'waiting')->update(['state' => 'working', 'started_at' => now()]);

            return [
                'id' => (int) $job->id, 'uuid' => (string) $server->uuid, 'name' => (string) $server->name,
                'env' => $env, 'dir' => $dir, 'file' => $file, 'keep' => (int) $row->keep, 'max_gb' => self::MAX_GB,
            ];
        }

        return null;
    }

    private static function done(int $jobId, bool $ok, int $size, string $note, bool $before = false): void
    {
        $job = DB::table(self::JOBS)->where('id', $jobId)->first();
        if ($job === null || in_array($job->state, ['done', 'failed'], true)) {
            return;
        }
        $at = now();
        $line = $ok
            ? 'Sent to your own storage on '.$at->format('j M, H:i').' ('.self::gb((float) $size).').'
            : 'Not sent to your own storage on '.$at->format('j M, H:i').': '.($note !== '' ? $note : 'something went wrong.');
        DB::table(self::JOBS)->where('id', $jobId)->update(['state' => $ok ? 'done' : 'failed', 'size' => max(0, $size), 'note' => mb_substr($ok ? '' : $note, 0, 200), 'finished_at' => $at] + ($before ? ['started_at' => $at] : []));
        DB::table(self::TABLE)->where('server_id', $job->server_id)->update(['last_at' => $at, 'last_note' => mb_substr($line, 0, 200)]);
        if ($job->why === 'daily') {
            DB::table(OrionHostingCare::WATCH)->where('server_id', $job->server_id)->update(['backup_note' => mb_substr($line, 0, 200)]);
        }
        $server = Server::query()->find($job->server_id);
        if ($server === null) {
            return;
        }
        Log::info('orion-hosting: backup of "'.$server->name.'" to its own storage '.($ok ? 'sent ('.self::gb((float) $size).')' : 'failed: '.$note));
        if (! $ok && Cache::add('orion-hosting:store-mail:'.$server->id, 1, 86400)) {
            $owner = User::query()->find($server->owner_id);
            if ($owner !== null) {
                OrionHostingWatch::alert($owner, 'A backup of "'.$server->name.'" was not saved', [
                    'We could not send a backup of **'.$server->name.'** to your own storage.',
                    'The reason: '.($note !== '' ? $note : 'something went wrong on the way.'),
                    'Open Manage on My servers to look at it. Until it works, switch "Where backups go" back to our storage so the daily backup is made there.',
                ], 'Open My servers', url('/my-servers'));
            }
        }
    }
}
