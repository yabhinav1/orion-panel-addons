<?php

/*
 * Orion Hosting version 1.9: support tickets.
 *
 * A member asks for help on "My servers" (a subject, optionally which server, and the question). The site
 * owner sees it under Admin -> Hosting -> Tickets and gets a Discord line; the answer goes to the member
 * by mail and shows on My servers. Either side can close a ticket; a member's reply opens it again.
 *
 * Tables: orion_hosting_tickets (id, user_id, server_id, subject, status open|answered|closed, timestamps)
 *         orion_hosting_ticket_msgs (id, ticket_id, user_id, staff, body, created_at)
 */

use App\Exceptions\DisplayException;
use App\Models\Server;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

class OrionHostingTickets
{
    public const TABLE = 'orion_hosting_tickets';
    public const MSGS = 'orion_hosting_ticket_msgs';
    public const OPEN_MAX = 3;

    public static function ready(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $t): void {
                $t->increments('id');
                $t->unsignedInteger('user_id')->index();
                $t->unsignedInteger('server_id')->nullable();
                $t->string('subject', 120);
                $t->string('status', 12)->default('open')->index();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable(self::MSGS)) {
            Schema::create(self::MSGS, function (Blueprint $t): void {
                $t->increments('id');
                $t->unsignedInteger('ticket_id')->index();
                $t->unsignedInteger('user_id');
                $t->boolean('staff')->default(false);
                $t->text('body');
                $t->timestamp('created_at')->nullable();
            });
        }
    }

    private static function slow(User $user): void
    {
        $key = 'orion-hosting:tickets:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 8)) {
            throw new DisplayException('That was a lot of messages. Wait a few minutes, or ask in our Discord.');
        }
        RateLimiter::hit($key, 900);
    }

    private static function body(Request $request): string
    {
        $body = trim(str_replace("\r", '', (string) $request->input('body')));
        if (mb_strlen($body) < 5) {
            throw new DisplayException('Write a few words about what is wrong.');
        }

        return mb_substr($body, 0, 3000);
    }

    /** For My servers: this member's last tickets with their messages. */
    public static function mine(User $user): array
    {
        $out = [];
        foreach (DB::table(self::TABLE)->where('user_id', $user->id)->orderByRaw("status = 'closed'")->orderByDesc('updated_at')->limit(10)->get() as $t) {
            $out[] = [
                'id' => (int) $t->id,
                'subject' => $t->subject,
                'status' => $t->status,
                'server' => $t->server_id ? (string) Server::query()->whereKey($t->server_id)->value('name') : '',
                'when' => Carbon::parse($t->updated_at)->diffForHumans(),
                'messages' => DB::table(self::MSGS)->where('ticket_id', $t->id)->orderBy('id')->get()
                    ->map(fn ($m) => ['staff' => (bool) $m->staff, 'body' => $m->body, 'when' => Carbon::parse($m->created_at)->format('j M, H:i')])->all(),
            ];
        }

        return $out;
    }

    /** POST /tickets {subject, server (identifier, optional), body} */
    public static function open(Request $request): JsonResponse
    {
        self::ready();
        if (! OrionHosting::on('tickets_on')) {
            throw new DisplayException('Tickets are switched off. Ask in our Discord.');
        }
        $user = $request->user();
        self::slow($user);
        $subject = mb_substr(trim((string) $request->input('subject')), 0, 120);
        if (mb_strlen($subject) < 3) {
            throw new DisplayException('Give it a short title, like "Server does not start".');
        }
        $body = self::body($request);
        if (DB::table(self::TABLE)->where('user_id', $user->id)->where('status', '!=', 'closed')->count() >= self::OPEN_MAX) {
            throw new DisplayException('You have '.self::OPEN_MAX.' open tickets. Add to one of them, or close one first.');
        }
        $serverId = null;
        $name = '';
        $identifier = (string) $request->input('server', '');
        if ($identifier !== '') {
            [$server] = OrionHostingShare::reach($request, $identifier);
            $serverId = (int) $server->id;
            $name = (string) $server->name;
        }
        $id = DB::table(self::TABLE)->insertGetId(['user_id' => $user->id, 'server_id' => $serverId, 'subject' => $subject, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table(self::MSGS)->insert(['ticket_id' => $id, 'user_id' => $user->id, 'staff' => false, 'body' => $body, 'created_at' => now()]);
        OrionHosting::tellOwner('**New ticket #'.$id.'** from '.$user->username.($name !== '' ? ' about "'.$name.'"' : '').': '.$subject."\n> ".mb_substr(str_replace("\n", ' ', $body), 0, 300)."\nAnswer it under Admin -> Hosting -> Tickets.");

        return new JsonResponse(['ok' => true, 'id' => $id]);
    }

    /** POST /tickets/{id}/reply {body}: the member adds to a ticket (a closed one opens again). */
    public static function reply(Request $request, int $id): JsonResponse
    {
        self::ready();
        $user = $request->user();
        $t = DB::table(self::TABLE)->where('id', $id)->where('user_id', $user->id)->first();
        if ($t === null) {
            throw new DisplayException('That ticket was not found.');
        }
        self::slow($user);
        $body = self::body($request);
        DB::table(self::MSGS)->insert(['ticket_id' => $id, 'user_id' => $user->id, 'staff' => false, 'body' => $body, 'created_at' => now()]);
        DB::table(self::TABLE)->where('id', $id)->update(['status' => 'open', 'updated_at' => now()]);
        OrionHosting::tellOwner('Ticket #'.$id.' ('.$t->subject.'): '.$user->username.' wrote again.'."\n> ".mb_substr(str_replace("\n", ' ', $body), 0, 300));

        return new JsonResponse(['ok' => true]);
    }

    /** POST /tickets/{id}/close: the member closes it. */
    public static function close(Request $request, int $id): JsonResponse
    {
        self::ready();
        $done = DB::table(self::TABLE)->where('id', $id)->where('user_id', $request->user()->id)->update(['status' => 'closed', 'updated_at' => now()]);
        if (! $done) {
            throw new DisplayException('That ticket was not found.');
        }

        return new JsonResponse(['ok' => true]);
    }

    // ------------------------------------------------------------------ the owner's side

    public static function openCount(): int
    {
        self::ready();

        return DB::table(self::TABLE)->where('status', 'open')->count();
    }

    /** Admin: answer (and maybe close) a ticket. */
    public static function staffReply(Request $r, int $id, User $staff): string
    {
        self::ready();
        $t = DB::table(self::TABLE)->where('id', $id)->first();
        if ($t === null) {
            throw new \InvalidArgumentException('That ticket is gone.');
        }
        $body = mb_substr(trim(str_replace("\r", '', (string) $r->input('body'))), 0, 5000);
        $close = $r->boolean('close');
        if ($body === '' && ! $close) {
            throw new \InvalidArgumentException('Write an answer first.');
        }
        if ($body !== '') {
            DB::table(self::MSGS)->insert(['ticket_id' => $id, 'user_id' => $staff->id, 'staff' => true, 'body' => $body, 'created_at' => now()]);
        }
        DB::table(self::TABLE)->where('id', $id)->update(['status' => $close ? 'closed' : 'answered', 'updated_at' => now()]);
        $member = User::query()->find($t->user_id);
        if ($member !== null && $body !== '') {
            $lines = ['We answered your ticket **#'.$id.': '.$t->subject.'**'.($close ? ' and closed it' : '').'.'];
            foreach (array_slice(preg_split('/\n{2,}/', $body) ?: [], 0, 12) as $part) {
                $lines[] = $part;
            }
            $lines[] = $close ? 'Still not solved? Write again on My servers and it opens again.' : 'Reply on My servers, under "Help".';
            OrionHostingWatch::alert($member, 'Answer to ticket #'.$id, $lines, 'Open My servers', url('/my-servers#help'));
        }

        return $body !== '' ? 'Answer sent to the member by mail.' : 'Ticket closed.';
    }

    public static function staffState(int $id, string $status): void
    {
        self::ready();
        DB::table(self::TABLE)->where('id', $id)->update(['status' => $status, 'updated_at' => now()]);
    }

    /** Admin: the list. Open ones first, each with its messages and a reply form. */
    public static function block(callable $form): string
    {
        self::ready();
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $rows = DB::table(self::TABLE)->orderByRaw("FIELD(status, 'open', 'answered', 'closed')")->orderByDesc('updated_at')->limit(60)->get();
        if ($rows->isEmpty()) {
            return '<p class="muted">No tickets yet. Members ask on My servers, under "Help".</p>';
        }
        $users = User::query()->whereIn('id', $rows->pluck('user_id')->all())->get(['id', 'username', 'email'])->keyBy('id');
        $html = '';
        foreach ($rows as $t) {
            $u = $users[$t->user_id] ?? null;
            $server = $t->server_id ? Server::query()->find($t->server_id) : null;
            $thread = '';
            foreach (DB::table(self::MSGS)->where('ticket_id', $t->id)->orderBy('id')->get() as $m) {
                $thread .= '<div class="msg'.($m->staff ? ' staff' : '').'"><small>'.($m->staff ? 'You' : $e($u->username ?? 'member')).' &middot; '.$e(Carbon::parse($m->created_at)->format('j M, H:i')).'</small><div>'.nl2br($e($m->body)).'</div></div>';
            }
            $pill = $t->status === 'open' ? '<span class="pill bad">waiting for you</span>' : ($t->status === 'answered' ? '<span class="pill ok">answered</span>' : '<span class="pill">closed</span>');
            $html .= '<details class="ticket"'.($t->status === 'open' ? ' open' : '').'><summary><b>#'.(int) $t->id.' '.$e($t->subject).'</b> '.$pill
                .'<small> &middot; '.$e($u->username ?? 'deleted member').($server ? ' &middot; server <a class="u" href="/admin/servers/'.(int) $server->id.'/edit">'.$e($server->name).'</a>' : '').' &middot; '.$e(Carbon::parse($t->updated_at)->diffForHumans()).'</small></summary>'
                .'<div class="thread">'.$thread.'</div>'
                .$form('/tickets/'.(int) $t->id.'/reply', '<textarea name="body" rows="3" maxlength="5000" placeholder="Your answer (the member gets it by mail)"></textarea>'
                    .'<div class="row"><label class="tick"><input type="checkbox" name="close" value="1"> close it after this</label><button class="btn main small">Send answer</button></div>')
                .($t->status === 'closed'
                    ? $form('/tickets/'.(int) $t->id.'/reopen', '<button class="btn small">Open again</button>', 'inline')
                    : $form('/tickets/'.(int) $t->id.'/close', '<button class="btn small">Close without answer</button>', 'inline'))
                .'</details>';
        }

        return $html;
    }

    public static function forget(int $serverId): void
    {
        if (Schema::hasTable(self::TABLE)) {
            DB::table(self::TABLE)->where('server_id', $serverId)->update(['server_id' => null]);
        }
    }
}
