<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Orion Hosting (version 2.12): share links in "URL Download" on a server's Files page.
 *
 * The panel hands the link to the machine as it is, and the machine saves whatever answers. A share
 * link (Google Drive, Dropbox, a GitHub file page) answers with a web page, so the member got a small
 * useless file with a strange name and no message. This sits in front of that one request
 * (POST /api/client/servers/ID/files/pull, see hooks/boot.php) and:
 *
 *   1. turns a share link into the link that hands over the file itself
 *        Google Drive file   drive.google.com/file/d/ID/view, /open?id=ID, /uc?id=ID
 *        Dropbox file/folder www.dropbox.com/scl/fi/..., /s/..., /scl/fo/... (a folder arrives as a zip)
 *        GitHub              a file page (.../blob/...), a release file (.../releases/download/...),
 *                            .../raw/... and .../archive/...
 *   2. asks that link once whether a file really comes back (only the first answer is read, nothing is
 *      downloaded here). If a web page comes back instead (not shared with "Anyone with the link", a
 *      wrong link, Google limiting a popular file) the member gets a plain message at once.
 *      The machines do not follow a link that forwards to another address (they stop with "302"), and
 *      Dropbox and GitHub always forward. So the address the file was finally found at is what the
 *      machine gets, as long as it still belongs to the same service.
 *   3. gives the file its real name when the member typed none (otherwise it would be called "download")
 *   4. for links that can never work this way (OneDrive, Mega, MediaFire, a Drive folder, a Google Doc)
 *      says so, and what to do instead.
 *
 * Every other link passes through untouched. The check in step 2 only ever goes to the fixed addresses
 * of those three services, never to an address a member picked. If anything in here goes wrong the
 * request carries on as if this add-on was not there.
 */
final class OrionHostingPull
{
    private const NAMES = ['drive' => 'Google Drive', 'dropbox' => 'Dropbox', 'github' => 'GitHub'];

    /** Where each service may forward a download to (the end of the address). */
    private const HOMES = [
        'drive' => ['google.com', 'googleusercontent.com'],
        'dropbox' => ['dropbox.com', 'dropboxusercontent.com'],
        'github' => ['github.com', 'githubusercontent.com'],
    ];

    private const INSTEAD = ' Download it to your computer and upload it on this page, or use SFTP for a big file.';

    public function handle(Request $request, \Closure $next): mixed
    {
        $message = null;
        try {
            if ($request->isMethod('POST')
                && preg_match('#^api/client/servers/[^/]+/files/pull$#', trim($request->path(), '/'))
                && $request->user() !== null
                && is_string($request->input('url'))) {
                $message = self::prepare($request);
            }
        } catch (\Throwable $e) {
            Log::warning('orion-hosting: a download link could not be looked at: '.$e->getMessage());
        }
        if ($message !== null) {
            throw ValidationException::withMessages(['url' => [$message]]);
        }

        return $next($request);
    }

    /** Changes the request where needed. Returns a message when the link cannot work, else null. */
    private static function prepare(Request $request): ?string
    {
        $plan = self::plan(trim((string) $request->input('url')));
        if ($plan === null) {
            return null;
        }
        if (isset($plan['refuse'])) {
            return $plan['refuse'];
        }

        $name = $plan['name'] ?? null;
        $url = $plan['url'];
        $forwards = $plan['kind'] !== 'drive';      // Dropbox and GitHub forward; the machine cannot follow that
        $userId = (int) $request->user()->id;
        $limit = 'orion-hosting:pull:'.$userId;
        if (RateLimiter::tooManyAttempts($limit, 20)) {
            if ($forwards) {
                return 'Too many link downloads in one minute. Wait a moment and try again.';
            }
        } else {
            RateLimiter::hit($limit, 60);
            $seen = self::look($plan['kind'], $url);
            if ($seen === null) {
                if ($forwards) {
                    return self::NAMES[$plan['kind']].' did not answer just now. Try again in a minute.';
                }
            } else {
                if (! $seen['file']) {
                    return $seen['status'] === -1
                        ? self::NAMES[$plan['kind']].' sent this link somewhere unexpected, so it was not downloaded.'.self::INSTEAD
                        : self::why($plan['kind'], $seen['status']);
                }
                if ($seen['name'] !== null && ($plan['kind'] !== 'github' || $name === null)) {
                    $name = $seen['name'];
                }
                if ($seen['url'] !== null && $seen['url'] !== $url) {
                    if (! self::sameService($plan['kind'], $seen['url'])) {
                        Log::warning('orion-hosting: a '.$plan['kind'].' link forwarded to an address that is not theirs: '.substr($seen['url'], 0, 120));

                        return self::NAMES[$plan['kind']].' sent this link somewhere unexpected, so it was not downloaded.'.self::INSTEAD;
                    }
                    $url = $seen['url'];
                }
            }
        }

        $change = ['url' => $url];
        $typed = $request->input('filename');
        if (! is_string($typed) || trim($typed) === '') {
            if ($name !== null) {
                $change['filename'] = $name;
                $change['use_header'] = false;      // the name above wins over what the far side calls it
            } else {
                $change['use_header'] = true;       // the check was skipped: let the machine read the name itself
            }
        }
        $request->merge($change);

        return null;
    }

    /**
     * What to do with a link: null = not ours, leave it alone; ['refuse' => message]; or
     * ['kind' => drive|dropbox|github, 'url' => the link that hands over the file, 'name' => a file name or null].
     */
    public static function plan(string $url): ?array
    {
        $p = parse_url($url);
        if (! is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https' || empty($p['host'])) {
            return null;
        }
        $host = strtolower((string) $p['host']);
        $path = (string) ($p['path'] ?? '/');
        parse_str((string) ($p['query'] ?? ''), $q);

        // Google Drive
        if (in_array($host, ['drive.google.com', 'docs.google.com', 'drive.usercontent.google.com'], true)) {
            if (preg_match('#/(drive/)?folders/#', $path) || str_contains($path, '/folderview')) {
                return ['refuse' => 'This is a Google Drive folder. Only a single file can be downloaded from a link: zip the folder, share the zip with "Anyone with the link" and paste that link.'];
            }
            if (preg_match('#^/(document|spreadsheets|presentation|forms|drawings)/#', $path)) {
                return ['refuse' => 'This is a Google Docs page, not a file.'.self::INSTEAD];
            }
            $id = null;
            if (preg_match('#/file/(?:u/\d+/)?d/([A-Za-z0-9_-]{10,})#', $path, $m)) {
                $id = $m[1];
            } elseif (isset($q['id']) && is_string($q['id']) && preg_match('/^[A-Za-z0-9_-]{10,}$/', $q['id'])) {
                $id = $q['id'];
            }
            if ($id === null) {
                return null;
            }
            $out = 'https://drive.usercontent.google.com/download?id='.$id.'&export=download&confirm=t';
            if (isset($q['resourcekey']) && is_string($q['resourcekey']) && preg_match('/^[A-Za-z0-9_-]{1,80}$/', $q['resourcekey'])) {
                $out .= '&resourcekey='.$q['resourcekey'];
            }

            return ['kind' => 'drive', 'url' => $out, 'name' => null];
        }

        // Dropbox: the same link with dl=1 hands over the file (a folder comes as a zip)
        if (in_array($host, ['dropbox.com', 'www.dropbox.com'], true)) {
            if (! preg_match('#^/(scl/fi|scl/fo|s|sh)/#', $path)) {
                return null;
            }
            $q['dl'] = '1';
            unset($q['raw']);
            // The name comes from the link itself (the final address cannot be asked, see look()).
            $name = preg_match('#^/(scl/fi|s)/#', $path) ? self::clean(rawurldecode(basename($path))) : 'dropbox-folder.zip';
            if ($name !== null && ! str_contains($name, '.')) {
                $name = null;      // /s/ID with no file name behind it: the machine reads the name itself
            }

            return ['kind' => 'dropbox', 'url' => 'https://www.dropbox.com'.$path.'?'.http_build_query($q), 'name' => $name];
        }

        // GitHub: the page that shows a file -> the file itself; release files and the like -> where they really are
        if (in_array($host, ['github.com', 'www.github.com'], true)) {
            if (preg_match('#^/([^/]+)/([^/]+)/blob/(.+)$#', $path, $m)) {
                return ['kind' => 'github', 'url' => 'https://raw.githubusercontent.com/'.$m[1].'/'.$m[2].'/'.$m[3], 'name' => self::clean(rawurldecode(basename($path)))];
            }
            // already the file itself, but GitHub forwards these to its storage, which the machine does not follow
            if (preg_match('#^/[^/]+/[^/]+/(raw|archive|releases/download|releases/latest/download)/.+#', $path)) {
                return ['kind' => 'github', 'url' => 'https://github.com'.$path.(isset($p['query']) ? '?'.$p['query'] : ''), 'name' => self::clean(rawurldecode(basename($path)))];
            }

            return null;
        }

        // Known not to work: say so instead of saving a web page
        if ($host === '1drv.ms' || $host === 'onedrive.live.com' || str_ends_with($host, '.sharepoint.com')) {
            return ['refuse' => 'OneDrive links cannot be downloaded this way: OneDrive only hands the file to a browser.'.self::INSTEAD.' A Google Drive or Dropbox link works here.'];
        }
        if ($host === 'mega.nz' || $host === 'mega.co.nz' || str_ends_with($host, '.mega.nz')) {
            return ['refuse' => 'Mega links cannot be downloaded this way: Mega files are locked and only open in a browser or the Mega app.'.self::INSTEAD.' A Google Drive or Dropbox link works here.'];
        }
        if ($host === 'mediafire.com' || str_ends_with($host, '.mediafire.com')) {
            if (preg_match('#^download\d*\.mediafire\.com$#', $host)) {
                return null;      // already the file itself
            }

            return ['refuse' => 'This MediaFire link opens a page, not the file.'.self::INSTEAD.' A Google Drive or Dropbox link works here.'];
        }

        return null;
    }

    /**
     * Asks the link whether a file comes back, following forwards one step at a time, and reads only each
     * answer's first lines (nothing is downloaded here). Returns ['file' => bool, 'status' => int,
     * 'name' => string|null, 'url' => the address the file is finally at], or null when the far side did
     * not answer in time (then nothing is judged). Status -1 = forwarded to an address that is not theirs.
     *
     * Dropbox's final address (….dl.dropboxusercontent.com) works ONCE: asking it here would use it up
     * and the machine would get "403". So for Dropbox the walk stops as soon as it is forwarded there,
     * and that address is handed over unasked.
     */
    private static function look(string $kind, string $url): ?array
    {
        if (! function_exists('curl_init')) {
            return null;
        }
        for ($hop = 0; $hop < 7; $hop++) {
            if ($hop > 0) {
                if (! self::sameService($kind, $url)) {
                    return ['file' => false, 'status' => -1, 'name' => null, 'url' => null];
                }
                if ($kind === 'dropbox' && str_ends_with(strtolower((string) parse_url($url, PHP_URL_HOST)), '.dropboxusercontent.com')) {
                    return ['file' => true, 'status' => 200, 'name' => null, 'url' => $url];
                }
            }
            $headers = [];
            $c = curl_init($url);
            curl_setopt_array($c, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; orion-panel link check)',
                CURLOPT_HTTPHEADER => ['Accept: */*'],
                CURLOPT_HEADERFUNCTION => function ($c, string $line) use (&$headers): int {
                    if (stripos($line, 'HTTP/') === 0) {
                        $headers = [];
                    } elseif (strpos($line, ':') !== false) {
                        [$key, $value] = explode(':', $line, 2);
                        $headers[strtolower(trim($key))] = trim($value);
                    }

                    return strlen($line);
                },
                // "enough": stops the answer as soon as the file itself starts coming
                CURLOPT_WRITEFUNCTION => fn ($c, string $data): int => -1,
            ]);
            curl_exec($c);
            $errno = curl_errno($c);
            $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            $error = curl_error($c);
            unset($c);
            // 0 = an answer with nothing in it, 23 = we stopped it ourselves
            if (($errno !== 0 && $errno !== 23) || $status === 0) {
                Log::info('orion-hosting: link check got no answer: '.$error);

                return null;
            }
            $next = (string) ($headers['location'] ?? '');
            if (in_array($status, [301, 302, 303, 307, 308], true) && $next !== '') {
                if (($cut = strpos($next, '#')) !== false) {
                    $next = substr($next, 0, $cut);
                }
                if (str_starts_with($next, '/') && ! str_starts_with($next, '//')) {
                    $next = 'https://'.parse_url($url, PHP_URL_HOST).$next;
                }
                $url = $next;

                continue;
            }
            $type = strtolower((string) ($headers['content-type'] ?? ''));
            $disposition = (string) ($headers['content-disposition'] ?? '');
            $attached = stripos($disposition, 'attachment') !== false;
            $page = str_starts_with($type, 'text/html') && ! $attached;
            $file = ($status === 200 || $status === 206) && ! $page;

            return ['file' => $file, 'status' => $status, 'name' => $file ? self::headerName($disposition) : null, 'url' => $file ? $url : null];
        }

        return ['file' => false, 'status' => 310, 'name' => null, 'url' => null];      // forwarded round and round
    }

    /** Is this address one of the service's own (https, and a name that ends in one of its homes)? */
    public static function sameService(string $kind, string $url): bool
    {
        $p = parse_url($url);
        if (! is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['port'])) {
            return false;
        }
        $host = strtolower((string) $p['host']);
        foreach (self::HOMES[$kind] ?? [] as $home) {
            if ($host === $home || str_ends_with($host, '.'.$home)) {
                return true;
            }
        }

        return false;
    }

    /** The file name out of a Content-Disposition line, or null. */
    public static function headerName(string $disposition): ?string
    {
        $name = null;
        if (preg_match("/filename\\*\\s*=\\s*(?:UTF-8|utf-8)''([^;]+)/", $disposition, $m)) {
            $name = rawurldecode(trim($m[1]));
        } elseif (preg_match('/filename\s*=\s*"((?:[^"\\\\]|\\\\.)*)"/', $disposition, $m)) {
            $name = stripcslashes($m[1]);
        } elseif (preg_match('/filename\s*=\s*([^;]+)/', $disposition, $m)) {
            $name = trim($m[1]);
        }
        $name = $name === null ? null : self::clean($name);

        return $name === 'unspecified' ? null : $name;      // Dropbox's word for "no name"
    }

    /** A name that is safe to save under: no folders, no odd characters. Null when nothing is left. */
    public static function clean(string $name): ?string
    {
        if (! mb_check_encoding($name, 'UTF-8')) {
            return null;
        }
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        $name = preg_replace('/[\x00-\x1F\x7F<>:"|?*$`]/u', '', $name) ?? '';
        $name = trim($name, " .\t");
        if ($name === '' || mb_strlen($name) > 200) {
            return null;
        }

        return $name;
    }

    private static function why(string $kind, int $status): string
    {
        if ($kind === 'drive') {
            if ($status === 404) {
                return 'Google Drive says this file does not exist. Check the link.';
            }

            return 'Google Drive did not hand over the file. Open the file in Drive, press Share and set it to "Anyone with the link", then try again. If it already is, Google is limiting downloads of this file for now: try later, or upload it another way.';
        }
        if ($kind === 'dropbox') {
            return 'Dropbox did not hand over the file. Check that the link still works and that anyone with the link can open it.';
        }

        return 'GitHub did not hand over the file. Check the link, and that the project is public.';
    }
}
