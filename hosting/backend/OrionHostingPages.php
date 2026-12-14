<?php

use App\Models\Node;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Orion Hosting: the pages anyone can open without logging in.
 *
 *   /home     the home page: what you get, the plans with their stock, common questions
 *   /status   is everything working: notes from the owner, each machine now, and day by day for 30 days
 *   /rules    the rules, how free and paid servers work, and refunds
 *   /login, /register   the website's own log in and sign-up forms (the panel's accounts)
 *   /my-servers         a member's servers and orders: create, renew, upgrade, pay
 *
 * A visitor who is not logged in also gets the home page at "/" (switch in the admin page).
 *
 * The look: a block game. The top of the home page is a night sky with a small 3D island made of
 * cubes (three.js, see scene-src/). Scrolling down is digging down: grass, dirt, stone, deep stone,
 * bedrock. Plans are cards with an ore block each, the three plain rules are wooden signs, buttons
 * look like game buttons. The small pictures are drawn here dot by dot (pix()), there are no image files.
 */
final class OrionHostingPages
{
    public static function e(mixed $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** The panel's own look (Admin -> Designify), with safe values if something is missing. */
    public static function look(): array
    {
        $look = [];
        try {
            $look = (fn () => $this->reviactylDefaults)->call(new \App\Http\ViewComposers\DesignifyComposer());
        } catch (\Throwable) {
            // keep the plain values below
        }
        $hex = fn (string $key, string $fallback): string => preg_match('/^#[0-9a-fA-F]{3,8}$/', (string) ($look[$key] ?? '')) ? (string) $look[$key] : $fallback;
        $font = preg_replace('/[^A-Za-z0-9 +]/', '', (string) ($look['fontFamily'] ?? 'Poppins')) ?: 'Poppins';

        return [
            'name' => (string) config('app.name', 'Orion'),
            'logo' => (string) (config('app.logo') ?: '/reviactyl/logo.png'),
            'icon' => (string) ($look['site_favicon'] ?? '/reviactyl/icon.png'),
            'font' => str_replace('+', ' ', $font),
            'radius' => preg_match('/^\d+(px|rem)$/', (string) ($look['radius'] ?? '')) ? (string) $look['radius'] : '15px',
            'primary' => $hex('colorPrimary', '#3b82f6'),
            'success' => $hex('colorSuccess', '#3D8F1F'),
            'danger' => $hex('colorDanger', '#8F1F20'),
            'c50' => $hex('color50', '#fafafa'),
            'c300' => $hex('color300', '#d4d4d8'),
            'c400' => $hex('color400', '#9f9fa9'),
            'c700' => $hex('color700', '#3f3f46'),
            'c800' => $hex('color800', '#27272a'),
            'c900' => $hex('color900', '#18181b'),
            'c950' => $hex('color950', '#09090b'),
            'muted' => $hex('colorMutedText', '#9f9fa9'),
        ];
    }

    /** Style of the owner's page (it follows the panel's own colours). The public pages use siteCss(). */
    public static function css(array $l): string
    {
        return <<<CSS
:root{--p:{$l['primary']};--ok:#34d399;--warn:#fbbf24;--bad:#f87171;--t:{$l['c50']};--m:{$l['muted']};--b7:{$l['c700']};--b8:{$l['c800']};--b9:{$l['c900']};--bg:{$l['c950']};--r:{$l['radius']}}
*{box-sizing:border-box}html{scroll-behavior:smooth}
body{margin:0;background:var(--bg);color:var(--t);font-family:"{$l['font']}",system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;font-size:16px;line-height:1.55;-webkit-font-smoothing:antialiased}
a{color:inherit;text-decoration:none}
.wrap{max-width:1120px;margin:0 auto;padding:0 20px}
.nav{position:sticky;top:0;z-index:20;background:color-mix(in srgb,var(--bg) 86%,transparent);backdrop-filter:blur(10px);border-bottom:1px solid var(--b8)}
.nav .wrap{display:flex;align-items:center;gap:22px;height:64px}
.brand{display:flex;align-items:center;gap:10px;font-weight:700;font-size:18px}
.brand img{height:34px;width:auto;max-width:150px;object-fit:contain}
.links{display:flex;gap:20px;margin-left:14px;flex:1;color:var(--m);font-size:15px}
.links a:hover{color:var(--t)}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:10px 18px;border-radius:calc(var(--r) * .7);border:1px solid var(--b7);background:var(--b9);color:var(--t);font:inherit;font-size:15px;font-weight:600;cursor:pointer;white-space:nowrap}
.btn:hover{border-color:var(--m)}
.btn.main{background:var(--p);border-color:var(--p);color:#fff}
.btn.main:hover{filter:brightness(1.1)}
.btn.small{padding:6px 12px;font-size:13px}
.btn.off,.btn[disabled]{opacity:.45;cursor:not-allowed;pointer-events:none}
.btn.red{border-color:color-mix(in srgb,var(--bad) 50%,var(--b7));color:var(--bad)}
.card{background:var(--b9);border:1px solid var(--b8);border-radius:var(--r);padding:22px}
.card h3{margin:0 0 6px;font-size:17px}
.card p{margin:0;color:var(--m);font-size:14.5px}
.muted{color:var(--m)}
@media(max-width:860px){.links{display:none}.nav .wrap{gap:10px}.nav .btn{padding:8px 12px;font-size:14px}}
CSS;
    }

    // ------------------------------------------------------------------ small pictures, drawn dot by dot

    /**
     * A picture made of square dots. Every row is a string, every letter a colour from $colours,
     * "." is see-through. Returned as an <svg>, or ready to be used as a CSS background.
     */
    private static function pix(array $rows, array $colours, int $dot = 4, bool $background = false): string
    {
        $height = count($rows);
        $width = strlen($rows[0]);
        $rects = '';
        foreach ($rows as $y => $row) {
            $x = 0;
            while ($x < $width) {
                $letter = $row[$x] ?? '.';
                $run = 1;
                while ($x + $run < $width && ($row[$x + $run] ?? '.') === $letter) {
                    $run++;
                }
                if (isset($colours[$letter])) {
                    $rects .= '<rect x="'.$x.'" y="'.$y.'" width="'.$run.'" height="1" fill="'.$colours[$letter].'"/>';
                }
                $x += $run;
            }
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$width.' '.$height.'" width="'.($width * $dot).'" height="'.($height * $dot).'" shape-rendering="crispEdges"'.($background ? '' : ' aria-hidden="true"').'>'.$rects.'</svg>';

        return $background ? "url('data:image/svg+xml,".rawurlencode($svg)."')" : $svg;
    }

    /** Specks for a layer of ground: the same every time, so the page does not flicker between visits. */
    private static function specks(string $light, string $dark, int $seed): string
    {
        $rows = [];
        for ($y = 0; $y < 16; $y++) {
            $row = '';
            for ($x = 0; $x < 16; $x++) {
                $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
                $n = ($seed >> 8) % 100;
                $row .= $n < 7 ? 'd' : ($n < 12 ? 'l' : '.');
            }
            $rows[] = $row;
        }

        return self::pix($rows, ['l' => $light, 'd' => $dark], 6, true);
    }

    /** The ragged line where one layer of ground meets the next. */
    private static function edge(string $above, string $below): string
    {
        $tile = self::pix(['aabaaaabaaabaaaa', 'babbabbbbabbbbab'], ['a' => $above, 'b' => $below], 6, true);

        return '<div class="edge" aria-hidden="true" style="background-image:'.$tile.'"></div>';
    }

    private const INK = '#0d0a14';

    private const ORES = [
        'iron' => ['#e6c9a8', '#fff3e2'],
        'gold' => ['#f5c542', '#fff6b8'],
        'diamond' => ['#4fd6e0', '#d4fbff'],
        'amethyst' => ['#a86be0', '#e3ccff'],
        'emerald' => ['#2fc47a', '#b4f5d1'],
        'redstone' => ['#e5484d', '#ffa9ac'],
    ];

    /** The small pictures: a grass block, ore blocks, and one for each thing on the "what you get" list. */
    private static function icon(string $name, int $dot = 4): string
    {
        $k = self::INK;
        if (isset(self::ORES[$name])) {
            return self::pix([
                'kkkkkkkkkkkk',
                'kssSsssssSsk',
                'kshoSsssssSk',
                'ksoosssohssk',
                'kSsssssoossk',
                'ksssSssssoSk',
                'ksshosssSssk',
                'kssoosssssSk',
                'kSssssSshosk',
                'ksssssssoosk',
                'kssSsssSsssk',
                'kkkkkkkkkkkk',
            ], ['k' => $k, 's' => '#8d8fa3', 'S' => '#74768b', 'o' => self::ORES[$name][0], 'h' => self::ORES[$name][1]], $dot);
        }

        return match ($name) {
            'grass' => self::pix([
                'kkkkkkkkkkkk',
                'kglgggGggglk',
                'kggggGgggggk',
                'kGgdggGdgGgk',
                'kdGdgdddGddk',
                'kdDdddddddDk',
                'kddddDdddddk',
                'kdddddddDddk',
                'kdDddddddddk',
                'kddddDdddDdk',
                'kdddddddddDk',
                'kkkkkkkkkkkk',
            ], ['k' => $k, 'g' => '#5fbf4a', 'l' => '#86db6c', 'G' => '#3f8f36', 'd' => '#8a5a3a', 'D' => '#6e4630'], $dot),
            'mods' => self::pix([
                'kkkkkkkkkkkk',
                'kplppppppppk',
                'kpppPwwPpppk',
                'kppppwwppppk',
                'kpPppwwppPpk',
                'kpwwwwwwwwpk',
                'kpwwwwwwwwpk',
                'kpPppwwppPpk',
                'kppppwwppppk',
                'kpppPwwPpppk',
                'kppppppppPpk',
                'kkkkkkkkkkkk',
            ], ['k' => $k, 'p' => '#8b5cf6', 'l' => '#b79cff', 'P' => '#6d3fe0', 'w' => '#fff3d6'], $dot),
            'sign' => self::pix([
                'kkkkkkkkkkkk',
                'kwwwwwwwwwwk',
                'kwkkwkkkwkwk',
                'kwwwwwwwwwwk',
                'kwkkkwkwkkwk',
                'kwwwwwwwwwwk',
                'kWWWWWWWWWWk',
                'kkkkkkkkkkkk',
                '....kppk....',
                '....kppk....',
                '....kppk....',
                '....kkkk....',
            ], ['k' => $k, 'w' => '#d9a86c', 'W' => '#b07f47', 'p' => '#6b4a2e'], $dot),
            'phone' => self::pix([
                '..kkkkkkkk..',
                '..kssssssk..',
                '..kbbbbbbk..',
                '..kbbwwbbk..',
                '..kbbbbbbk..',
                '..kbgbbbbk..',
                '..kgggbggk..',
                '..kddggggk..',
                '..kddddddk..',
                '..kssssssk..',
                '..ksskksskk.',
                '..kkkkkkkk..',
            ], ['k' => $k, 's' => '#3a3650', 'b' => '#6ec3ff', 'w' => '#ffffff', 'g' => '#5fbf4a', 'd' => '#8a5a3a'], $dot),
            'chest' => self::pix([
                '............',
                'kkkkkkkkkkkk',
                'kwwwwwwwwwwk',
                'kwWWWWWWWWwk',
                'kwwwwwwwwwwk',
                'kkkkkyykkkkk',
                'kwwwwyywwwwk',
                'kwWWWWWWWWwk',
                'kwwwwwwwwwwk',
                'kwWWWWWWWWwk',
                'kwwwwwwwwwwk',
                'kkkkkkkkkkkk',
            ], ['k' => $k, 'w' => '#c98a3c', 'W' => '#9c6526', 'y' => '#f5c542'], $dot),
            'robot' => self::pix([
                '.....kk.....',
                '....krrk....',
                '.kkkkkkkkkk.',
                '.kmmmmmmmmk.',
                '.kmccmmccmk.',
                '.kmccmmccmk.',
                '.kmmmmmmmmk.',
                '.kmMkkkkMmk.',
                '.kmmmmmmmmk.',
                '.kkkkkkkkkk.',
                '..kMk..kMk..',
                '..kkk..kkk..',
            ], ['k' => $k, 'm' => '#b9bdd4', 'M' => '#8d8fa3', 'c' => '#4fd6e0', 'r' => '#e5484d'], $dot),
            'moon' => self::pix([
                '...mmmm...',
                '..mmmmmm..',
                '.mmmMmmmm.',
                'mmmmmmmMmm',
                'mmMmmmmmmm',
                'mmmmmmmmmm',
                'mmmmmMMmmm',
                '.mMmmmmmm.',
                '..mmmmmm..',
                '...mmmm...',
            ], ['m' => '#fff1c9', 'M' => '#e3cf9c'], $dot),
            default => '',
        };
    }

    /** Style of the public pages. */
    public static function siteCss(array $l): string
    {
        $dirt = self::specks('#7d5238', '#5c3a27', 11);
        $stone = self::specks('#686a82', '#4d4f63', 23);
        $deep = self::specks('#33314a', '#211f2d', 37);
        $bed = self::specks('#22212d', '#0b0a10', 51);
        $turf = self::pix([
            '..g.....g..g....',
            'gglGgggggGgglgGg',
            'GgggGgGggggGgggg',
            'dGddGdddGdGddGdd',
            'dddDdddddddDdddd',
        ], ['g' => '#5fbf4a', 'l' => '#86db6c', 'G' => '#3f8f36', 'd' => '#6e4630', 'D' => '#5c3a27'], 6, true);

        return <<<CSS
:root{
  --ink:#1a1326;--cream:#fff3d6;--paper:#f6efe0;--paper2:#e4d8bd;--soft:#544a63;--nav:#150f24;
  --grass:#5fbf4a;--grassd:#3f8f36;--dirt:#6e4630;--stone:#5b5d73;--deep:#2a2838;--bed:#15141c;
  --gold:#f5c542;--diamond:#4fd6e0;--red:#e5484d;--wood:#c79358;--woodd:#6b4a2e;
  --ok:#22803a;--warn:#e8a317;--bad:#b3262b;--accent:{$l['primary']};
  --px:"Pixelify Sans","Courier New",monospace;--body:"Rubik",system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;
}
*{box-sizing:border-box}
html{scroll-behavior:smooth}
body{margin:0;background:var(--bed);color:var(--cream);font-family:var(--body);font-size:16.5px;line-height:1.6;-webkit-font-smoothing:antialiased}
a{color:inherit;text-decoration:none}
img{max-width:100%}
:focus-visible{outline:3px solid var(--gold);outline-offset:3px}
.wrap{max-width:1160px;margin:0 auto;padding:0 24px}
h1,h2,h3{font-family:var(--px);font-weight:700;margin:0;line-height:1.1;text-wrap:balance}
body{font-variant-ligatures:none}
h2{font-size:clamp(28px,3.6vw,42px);text-shadow:3px 3px 0 #00000059}
h3{font-size:21px;font-weight:600}
p{margin:0}

.notebar{background:var(--gold);color:var(--ink);border-bottom:3px solid #000;font-size:15px}
.notebar .wrap{display:flex;gap:12px;align-items:baseline;padding-top:8px;padding-bottom:8px;flex-wrap:wrap}
.notebar b{font-family:var(--px);font-size:17px}
.notebar.problem{background:var(--red);color:#fff}
.notebar a{text-decoration:underline}

.nav{position:sticky;top:0;z-index:30;background:var(--nav);border-bottom:3px solid #000}
.nav .wrap{display:flex;align-items:center;gap:26px;height:66px}
.brand{display:flex;align-items:center;font-family:var(--px);font-size:24px;color:#a78bfa}
.brand img{height:19px;width:auto;display:block}
.links{display:flex;gap:26px;flex:1;font-family:var(--px);font-size:18px;color:#cfc6e6}
.links a:hover{color:var(--gold)}

/* buttons like in a game menu: a raised block that goes down when pressed */
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:8px 18px 10px;border:3px solid #000;background:#70738c;color:#fff;font-family:var(--px);font-size:18px;font-weight:600;line-height:1.2;cursor:pointer;white-space:nowrap;text-shadow:2px 2px 0 #00000073;box-shadow:inset 3px 3px 0 #ffffff4d,inset -3px -3px 0 #00000047}
.btn:hover{filter:brightness(1.12)}
.btn:active{transform:translateY(2px);box-shadow:inset 3px 3px 0 #00000047,inset -3px -3px 0 #ffffff26}
.btn.main{background:var(--grassd)}
.btn.gold{background:var(--gold);color:var(--ink);text-shadow:none}
.btn.big{padding:12px 26px 14px;font-size:21px}
.btn.off{background:#bdb5a2;color:#5d5648;text-shadow:none;box-shadow:none;pointer-events:none}

/* the sky */
.hero{position:relative;overflow:hidden;background:linear-gradient(to bottom,#0f0c2b 0 11%,#151138 11% 23%,#1c1646 23% 36%,#261b58 36% 50%,#33206a 50% 64%,#45277a 64% 78%,#5a2d83 78% 90%,#74368a 90% 96.5%,#9a4689 96.5% 100%)}
#stars,#island{position:absolute;inset:0;width:100%;height:100%}
#stars{image-rendering:pixelated;pointer-events:none}
#island canvas{display:block;width:100%;height:100%;image-rendering:pixelated;touch-action:pan-y;opacity:0;transition:opacity .7s}
#island.ready canvas{opacity:1}
#island.near canvas{cursor:grab}
#island.held canvas{cursor:grabbing}
.moon{position:absolute;top:38px;right:6%;line-height:0;pointer-events:none}
.hero .wrap{position:relative;display:grid;grid-template-columns:minmax(0,1.02fr) minmax(0,.98fr);gap:40px;align-items:center;padding-top:56px;padding-bottom:92px;pointer-events:none}
.say{pointer-events:auto}
#island-spot{position:relative;aspect-ratio:1/1;width:100%;max-width:560px;justify-self:end}
.nametag,.spin{position:absolute;left:50%;transform:translateX(-50%);font-family:var(--px);white-space:nowrap;opacity:0;transition:opacity .6s .5s}
.nametag{top:2px;background:#000000a6;color:#fff;font-size:16px;padding:2px 10px 4px}
.spin{bottom:0;font-size:14px;color:#ffffff80}
#island.ready ~ .wrap .nametag,#island.ready ~ .wrap .spin{opacity:1}
.live{display:inline-flex;align-items:center;gap:10px;font-family:var(--px);font-size:16px;color:#e8e1ff;background:#0b0920;border:3px solid #000;padding:3px 12px 5px;box-shadow:inset 2px 2px 0 #ffffff24}
.live i{width:10px;height:10px;background:#58e06c}
.live.bad i{background:var(--red)}
.hero h1{font-size:clamp(38px,5.2vw,66px);line-height:1.02;margin:22px 0 18px;text-shadow:4px 4px 0 #07051a}
.hero .lede{color:#d8d0f2;font-size:18.5px;max-width:520px}
.cta{display:flex;gap:14px;flex-wrap:wrap;margin:28px 0 20px}
.under{font-family:var(--px);font-size:17px;color:#b9b0db}
.under b{color:var(--gold);font-weight:600}
.turf{position:absolute;left:0;right:0;bottom:0;height:30px;background:{$turf} repeat-x 0 0/96px 30px;pointer-events:none}

/* under the grass: every part of the page is one layer deeper */
.layer{position:relative;padding:68px 0 80px;background-size:96px 96px}
.layer.dirt{background-color:var(--dirt);background-image:{$dirt}}
.layer.stone{background-color:var(--stone);background-image:{$stone}}
.layer.deep{background-color:var(--deep);background-image:{$deep}}
.edge{height:12px;background-repeat:repeat-x;background-size:96px 12px}
.depth{display:inline-block;font-family:var(--px);font-size:15px;background:#00000061;color:#ffffffd9;padding:1px 9px 3px;margin-bottom:12px}
.sub{margin-top:12px;max-width:620px;color:#ffffffd6;font-size:17px}
.panel{background:var(--paper);color:var(--ink);border:3px solid #000;box-shadow:6px 6px 0 #00000059}

.feats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:20px;margin-top:36px}
.feat{padding:20px 22px 22px}
.feat svg{display:block;margin-bottom:14px}
.feat p{color:var(--soft);font-size:15.5px;margin-top:6px}

.grouphead{display:flex;align-items:baseline;gap:14px;flex-wrap:wrap;margin:40px 0 20px}
.grouphead h3{font-size:26px;text-shadow:2px 2px 0 #00000059}
.grouphead span{color:#ffffffc7;font-size:15.5px}
.plantabs{margin:26px 0 0}
.planbox.js .plangroup:not(.on){display:none}
.planbox.js .plangroup:not(.open) .plan.extra{display:none}
.planbox.js .plantabs+.plangroup .grouphead,.planbox.js .plantabs~.plangroup .grouphead{margin-top:22px}
.planbox.js .plantabs~.plangroup .grouphead h3{display:none}
.types{display:flex;flex-wrap:wrap;gap:9px;margin:-6px 0 24px}
.types span{font-family:var(--px);font-size:16.5px;line-height:1.2;padding:3px 10px 5px;background:var(--nav);color:var(--cream);border:2px solid #000;box-shadow:inset 0 2px 0 #ffffff1f,3px 3px 0 #00000059}
.moreplans{margin-top:22px;text-align:center}
.deal{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-top:14px;padding-top:12px;border-top:2px dotted #cdbf9f;font-size:14.5px;color:var(--soft)}
.deal select,.deal input{width:auto;max-width:100%;padding:6px 10px;font-size:15px}
.deal input{width:150px;text-transform:uppercase}
.sizes{margin-top:14px;padding-top:12px;border-top:2px dotted #cdbf9f}
.sizes h4{margin:0 0 8px;font-family:var(--px);font-size:18px}
.sizes .slide{display:block;margin:10px 0}
.sizes .slide span{display:block;font-size:14.5px;color:var(--soft);margin-bottom:4px}
.sizes .slide b{color:inherit;font-family:var(--px);font-size:17px}
.sizes input[type=range]{width:100%;padding:0;accent-color:#3f9e3a;border:0;background:none;box-shadow:none}
.sizes .explain b{font-family:var(--px);font-size:20px}
.quote{margin:14px 0 0;font-size:15.5px}
.quote b{font-family:var(--px);font-size:20px}
.quote s{color:var(--soft)}
.invite{padding:16px 20px 18px;margin:26px 0 0}
.invite h3{margin-bottom:4px}
.invite p{color:var(--soft);font-size:15px;margin:4px 0 12px}
.invite .link{display:flex;gap:10px;flex-wrap:wrap}
.invite .link input{flex:1;min-width:220px;width:auto;font-family:ui-monospace,Consolas,monospace;font-size:14.5px}
.tag.zz{background:#cfd8ff}
.manage{margin-top:14px;padding-top:14px;border-top:2px dotted #cdbf9f}
.manage .stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px}
.manage .say{color:var(--soft);font-size:14px;margin:2px 0 6px}
.manage .stats > div{background:#00000010;border:2px solid #0000001f;padding:8px 10px 10px}
.manage .stats span{display:block;font-size:13px;color:var(--soft)}
.manage .stats b{font-family:var(--px);font-size:19px}
.manage .stats small{display:block;font-size:12.5px;color:var(--soft)}
.st.running{color:#2f8a3a}.st.starting,.st.stopping{color:#a57a12}.st.offline,.st.asleep{color:#555}.st.suspended,.st.unreachable{color:#b3261e}
.meter{position:relative;height:22px;background:#0000001a;border:2px solid #0000002e;margin-top:4px;overflow:hidden}
.meter i{position:absolute;left:0;top:0;bottom:0;background:#5fbf4a}
.meter span{position:relative;display:block;font-size:12.5px;line-height:18px;padding:0 6px;color:#222}
.manage .addr{margin:12px 0 0;font-size:15px}
.manage .power{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}
.manage .share{margin-top:16px}
.manage .share h4{margin:0 0 2px;font-family:var(--px);font-size:17px}
.manage .share ul{list-style:none;padding:0;margin:8px 0}
.manage .share li{display:flex;align-items:center;gap:10px;padding:6px 0;border-bottom:1px dashed #cdbf9f}
.manage .share li b{flex:1}
.manage .add{display:flex;gap:8px;flex-wrap:wrap;margin-top:8px}
.manage .add input{flex:1;min-width:200px;width:auto}
.manage .graph,.manage .care,.manage .give{margin-top:16px}
.manage .graph h4,.manage .care h4,.manage .give h4{margin:0 0 2px;font-family:var(--px);font-size:17px}
.manage svg.spark{display:block;width:100%;height:90px;background:#00000010;border:2px solid #0000001f;margin-top:6px}
.manage .key{font-size:13px;color:var(--soft);margin-top:4px}
.manage .key i{display:inline-block;width:10px;height:10px;margin:0 5px 0 0;vertical-align:middle}
.manage .key i + span,.manage .key span + i{margin-left:12px}
.manage .opt{display:flex;align-items:center;gap:12px;padding:9px 0;border-bottom:1px dashed #cdbf9f}
.manage .opt > div{flex:1;min-width:0}
.manage .opt b{display:block}
.manage .opt small{display:block;color:var(--soft);font-size:13.5px;overflow-wrap:anywhere}
.manage .opt small a{text-decoration:underline}
.manage .opt .btn{min-width:64px}
.manage .store .say{color:var(--soft);font-size:14px;margin:6px 0}
.manage .storeform{display:grid;grid-template-columns:1fr 1fr;gap:8px 12px;margin-top:10px}
.manage .storeform .say,.manage .storeform .power{grid-column:1/-1}
.manage .field{display:block}
.manage .field span{display:block;font-size:13px;color:var(--soft);margin-bottom:3px}
.manage .field input,.manage .field select{width:100%;box-sizing:border-box}
.manage .keep{display:flex;align-items:center;gap:6px;font-size:14px;white-space:nowrap}
.manage .keep select{width:auto;min-width:64px}
.manage .jobs{list-style:none;padding:0;margin:10px 0 0;font-size:14px}
.manage .jobs li{padding:4px 0;border-bottom:1px dashed #cdbf9f;overflow-wrap:anywhere}
.manage .jobs li.bad{color:#b3261e}
.manage .danger{margin-top:22px;padding-top:12px;border-top:2px dashed #e0a39e}
.manage .danger h4{color:#b3261e}
@media (max-width:640px){.manage .storeform{grid-template-columns:1fr}}
.tag.ok{background:#c9efc0}
.help{padding:16px 20px 18px;margin:26px 0 0}
.help h3{margin-bottom:4px}
.help .say{color:var(--soft);font-size:15px;margin:4px 0 10px}
.help .say a{text-decoration:underline}
.help textarea,.help input,.help select{width:100%;font:inherit;font-size:15px}
.help .newt{display:grid;gap:8px;margin-top:12px}
.help .newt .row{display:flex;gap:8px;flex-wrap:wrap}
.tkt{border-top:2px dotted #cdbf9f;padding:10px 0}
.tkt .row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.tkt .row small{color:var(--soft)}
.tkt .m{background:#00000010;border:2px solid #0000001f;padding:8px 12px;margin:8px 0;white-space:pre-wrap;font-size:15px;overflow-wrap:anywhere}
.tkt .m.us{background:#e2f3da}
.tkt .m small{display:block;color:var(--soft);font-size:12.5px;white-space:normal}
.pub-facts{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px}
.pub-facts > div{background:#00000010;border:2px solid #0000001f;padding:10px 14px}
.pub-facts span,.pub-addr span{display:block;font-size:14px;color:var(--soft)}
.pub-facts small{display:block;font-size:13px;color:var(--soft)}
.pub-facts b{font-family:var(--px);font-size:26px}
.pub-st.on{color:#2f8a3a}.pub-st.zz{color:#4a56a8}.pub-st.off{color:#9b2b2b}
.pub-motd{margin:16px 0 0;padding:10px 14px;background:#1a1326;color:#e8e1ff;font-family:var(--px);font-size:17px;overflow-wrap:anywhere}
.pub-addr{display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin:20px 0 6px}
.pub-addr span{width:100%}
.pub-addr code{font-size:20px;background:#fff;border:2px solid #000;padding:4px 10px;overflow-wrap:anywhere}
.pub-foot{margin-top:16px;color:var(--soft);font-size:14px}
.pub-foot a{text-decoration:underline}
.plans{display:grid;grid-template-columns:repeat(auto-fill,minmax(204px,1fr));gap:20px 18px;align-items:stretch}
.plan{position:relative;display:flex;flex-direction:column}
.plan .band{height:12px;border-bottom:3px solid #000}
.plan .in{display:flex;flex-direction:column;gap:12px;padding:16px 16px 18px;flex:1}
.plan .who{display:flex;gap:12px;align-items:center}
.plan .who svg{flex:none}
.plan .who b{font-family:var(--px);font-size:24px;line-height:1.05}
.plan .blurb{color:var(--soft);font-size:14px;line-height:1.45}
.plan .price{font-family:var(--px);font-weight:700;font-size:38px;line-height:1}
.plan .price small{font-size:16px;font-weight:500;color:var(--soft)}
.plan ul{list-style:none;margin:0;padding:0;border-top:3px solid var(--paper2)}
.plan li{display:flex;justify-content:space-between;gap:8px;padding:6px 0;border-bottom:2px dotted #cdbf9f;font-size:14.5px}
.plan li span{color:var(--soft)}
.plan li b{font-weight:500}
.stock{font-family:var(--px);font-size:16px;display:inline-flex;align-items:center;gap:8px}
.stock:before{content:"";width:9px;height:9px;background:currentColor}
.stock.in{color:var(--ok)}.stock.few{color:#9a6100}.stock.out{color:var(--bad)}
.plan .act{margin-top:auto;display:flex;flex-direction:column;gap:8px}
.plan .btn{width:100%}
.plan .tell{text-align:center;font-size:13.5px;color:var(--soft);text-decoration:underline}
.plan.pick{box-shadow:0 0 0 3px var(--gold),0 0 0 6px #000,9px 9px 0 3px #00000059}
.ribbon{position:absolute;top:-15px;right:10px;background:var(--gold);color:var(--ink);border:3px solid #000;font-family:var(--px);font-size:14px;font-weight:600;padding:0 8px 2px}
.fine{color:#ffffffc7;font-size:14.5px;margin-top:24px;max-width:760px}

.steps{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:20px;margin-top:36px}
.step{padding:22px}
.step .n{display:inline-flex;align-items:center;justify-content:center;width:46px;height:46px;border:3px solid #000;font-family:var(--px);font-weight:700;font-size:26px;color:var(--ink);box-shadow:inset 3px 3px 0 #ffffff80,inset -3px -3px 0 #00000033;margin-bottom:14px}
.step p{color:var(--soft);font-size:15.5px;margin-top:6px}
/* the three plain rules, written on wooden signs */
.signs{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:20px;margin-top:52px;padding-bottom:26px}
.sign{position:relative;background:var(--wood);color:#2a1a0e;border:3px solid #000;padding:16px 20px 24px;box-shadow:inset 0 3px 0 #dcae74,inset 0 -8px 0 #a97a44}
.sign:after{content:"";position:absolute;left:50%;top:100%;width:18px;height:26px;margin:3px 0 0 -12px;background:var(--woodd);border:3px solid #000;border-top:0;box-sizing:content-box}
.sign p{font-size:15.5px;margin-top:6px;color:#3d2814}

.qa{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px 20px;margin-top:30px;align-items:start}
.qa details{background:#383552;border:3px solid #000;box-shadow:inset 3px 3px 0 #ffffff17}
.qa summary{cursor:pointer;list-style:none;display:flex;justify-content:space-between;gap:16px;padding:13px 18px 15px;font-family:var(--px);font-size:19px;font-weight:500}
.qa summary::-webkit-details-marker{display:none}
.qa summary:after{content:"+";color:var(--gold);font-weight:700}
.qa details[open] summary:after{content:"-"}
.qa p{padding:0 18px 16px;color:#d5d1ea;white-space:pre-line;font-size:15.5px}

.end{display:flex;align-items:center;justify-content:space-between;gap:28px;flex-wrap:wrap;margin-top:64px;padding:32px 32px 34px;background:var(--grassd);border:3px solid #000;box-shadow:inset 0 6px 0 var(--grass),inset 0 -8px 0 #2f6e29,6px 6px 0 #00000059}
.end h2{font-size:clamp(26px,3vw,36px)}
.end p{color:#e9ffe2;margin-top:8px}
.end .cta{margin:0}

footer{background-color:var(--bed);background-image:{$bed};background-size:96px 96px;padding:30px 0 44px;color:#a29eb6;font-size:14.5px}
footer .wrap{display:flex;gap:22px;flex-wrap:wrap;align-items:center}
footer .sp{flex:1}
footer a:hover{color:var(--gold)}

/* status and rules pages: a strip of sky with the title, then everything sits in the ground */
.sky{position:relative;overflow:hidden;padding:50px 0 76px;background:linear-gradient(to bottom,#151138 0 25%,#1c1646 25% 50%,#261b58 50% 75%,#33206a 75% 100%)}
.sky .moon{top:26px}
.sky h1{font-size:clamp(32px,4.4vw,52px);text-shadow:4px 4px 0 #07051a}
.sky .lede{color:#d8d0f2;margin-top:10px;max-width:640px;font-size:18px}
.page{min-height:60vh;padding-top:44px}
.tagline{font-family:var(--px);font-size:15px;color:var(--soft)}
.banner{display:flex;align-items:center;gap:16px;padding:18px 22px;margin:0 0 16px}
.banner:before{content:"";flex:none;width:24px;height:24px;background:#3fb950;border:3px solid #000;box-shadow:inset 3px 3px 0 #ffffff73}
.banner.bad:before{background:var(--red)}
.banner b{font-family:var(--px);font-size:25px;line-height:1.1}
.banner small{display:block;color:var(--soft);font-size:14px;margin-top:2px}
.snote{padding:16px 22px 18px 32px;margin:0 0 16px;box-shadow:inset 10px 0 0 var(--gold),6px 6px 0 #00000059}
.snote.problem{box-shadow:inset 10px 0 0 var(--red),6px 6px 0 #00000059}
.snote.over{opacity:.8;box-shadow:inset 10px 0 0 #b9ad92,6px 6px 0 #00000059}
.snote p{color:var(--soft);margin-top:6px;white-space:pre-line;font-size:15px}
.comp{padding:20px 22px 22px;margin-bottom:16px}
.comp .top{display:flex;align-items:baseline;gap:12px;flex-wrap:wrap}
.comp .top b{font-family:var(--px);font-size:22px}
.comp .top .where{color:var(--soft);font-size:14.5px}
.comp .top .state{margin-left:auto;font-family:var(--px);font-size:18px;font-weight:600}
.state.ok{color:var(--ok)}.state.bad{color:var(--bad)}
.outside{font-size:14px;color:var(--soft);margin-top:6px}
.outside a{text-decoration:underline}
.meters2{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:18px;margin-top:18px}
.smeter .lab{display:flex;justify-content:space-between;font-size:13.5px;color:var(--soft);margin-bottom:6px}
.smeter .lab b{color:var(--ink);font-weight:500}
.bar2{height:16px;border:3px solid #000;background:#d9cdb2}
.bar2 i{display:block;height:100%;background:#3fb950;box-shadow:inset 0 3px 0 #ffffff59}
.bar2 i.hot{background:var(--warn)}.bar2 i.max{background:var(--red)}
.days{display:flex;gap:3px;margin-top:20px;height:30px}
.days i{flex:1;background:#d9cdb2}
.days i.g{background:#3fb950}.days i.y{background:var(--warn)}.days i.r{background:var(--red)}
.daysnote{display:flex;justify-content:space-between;color:var(--soft);font-size:13px;margin-top:7px}
.legend{color:#ffffffd1;font-size:14.5px;margin-top:22px;max-width:760px}
.legend a{text-decoration:underline}
.earlier{font-size:26px;margin:44px 0 16px;text-shadow:2px 2px 0 #00000059}
.doc{max-width:820px;padding:8px 34px 34px}
.doc h2{font-size:25px;margin:30px 0 10px;text-shadow:none}
.doc h2.hgroup{font-size:28px;margin:40px 0 4px;padding-top:20px;border-top:3px solid #0000001f}
.doc h3{font-size:20px;margin:24px 0 8px;scroll-margin-top:16px}
.hcontents b{display:block;margin:14px 0 2px}
.hcontents li{margin:4px 0}
.doc ol,.doc ul{margin:0;padding-left:22px;color:#3d354a}
.doc li{margin:8px 0;padding-left:4px}
.doc li::marker{color:var(--grassd);font-family:var(--px);font-weight:700}
.doc p{color:#3d354a;margin:10px 0}
.doc a{text-decoration:underline}

/* the member's side: log in, sign up, my servers */
[hidden]{display:none!important}
input[type=text],input[type=email],input[type=password],select{font:inherit;font-size:16px;width:100%;padding:9px 12px;border:3px solid #000;border-radius:0;background:#fffaf0;color:var(--ink);box-shadow:inset 3px 3px 0 #0000001a}
input:focus-visible,select:focus-visible{outline:3px solid var(--gold);outline-offset:0}
input:disabled,select:disabled{opacity:.6}
button.btn{appearance:none}
button.btn:disabled{filter:grayscale(.7);opacity:.6;cursor:not-allowed}
.btn.red{background:#b3262b}
label>span{display:block;font-family:var(--px);font-size:16px;margin-bottom:4px}
.msg{padding:12px 16px 13px 26px;margin:0 0 16px;white-space:pre-line;font-size:15.5px;background:var(--paper);color:var(--ink);border:3px solid #000}
.msg.good{box-shadow:inset 10px 0 0 #3fb950}
.msg.bad{box-shadow:inset 10px 0 0 var(--red)}
.msg a,.srv a:not(.btn),.paybox a:not(.btn),.authbox a,.form a{text-decoration:underline}
.sky.auth{padding:44px 0 96px;min-height:calc(100vh - 170px);display:flex;align-items:center}
.sky.auth .wrap{width:100%;display:flex;justify-content:center}
.authbox{width:min(430px,100%);padding:24px 26px 22px;display:flex;flex-direction:column;gap:14px}
.authbox.wide{width:min(560px,100%)}
.authbox .socials{display:flex;flex-direction:column;gap:10px}
.authbox .btn.social{width:100%;text-decoration:none}
.authbox .btn.social.discord{background:#5865f2;color:#fff}
.authbox .btn.social.google{background:#fffdf3;color:#1d1b2e;text-shadow:none}
.authbox .btn.social:hover{filter:brightness(1.08)}
.authbox .or{display:flex;align-items:center;gap:12px;margin:0;font-size:14px;opacity:.75}
.authbox .or:before,.authbox .or:after{content:"";flex:1;border-top:2px solid currentColor;opacity:.35}
.authbox h1{font-size:34px;text-shadow:none;color:var(--ink)}
.authbox [data-step]{display:flex;flex-direction:column;gap:14px}
.authbox .hint{color:var(--soft);font-size:15px;margin-top:-8px}
.authbox .msg{margin:0;border-width:2px}
.authbox .two{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.authbox .small,.small{font-size:14px;color:var(--soft)}
.authbox .btn{width:100%}
#captcha{min-height:65px}
.whoami{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:26px;font-size:15.5px;color:#ffffffd9}
.whoami b{font-family:var(--px);font-size:19px;color:var(--cream)}
.whoami .sp,.row .sp{flex:1}
.page.mine{min-height:0;padding-bottom:44px}
.creds{display:grid;grid-template-columns:max-content 1fr;gap:6px 18px;margin:14px 0 0;font-size:15px;align-items:center}
.creds dt{color:var(--soft)}
.creds dd{margin:0;font-family:ui-monospace,Consolas,monospace;word-break:break-all}
.creds dd .btn{font-size:14px;padding:2px 10px 4px;margin-left:8px}
.creds .pick{user-select:all}
.mine h2{font-size:30px;margin:0 0 16px}
.mine h2.again{margin-top:38px}
.connect{padding:16px 20px 18px;margin-bottom:26px;box-shadow:inset 10px 0 0 var(--gold),6px 6px 0 #00000059;padding-left:30px}
.connect p{color:var(--soft);font-size:15px;margin:4px 0 12px}
.connect .cta{margin:0}
.srv,.ord{padding:16px 20px 18px;margin-bottom:16px}
.srv.bad{box-shadow:inset 10px 0 0 var(--red),6px 6px 0 #00000059;padding-left:30px}
.srv.due{box-shadow:inset 10px 0 0 var(--gold),6px 6px 0 #00000059;padding-left:30px}
.row{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.row .who b{display:block;font-family:var(--px);font-size:22px;line-height:1.15}
.row .who span{color:var(--soft);font-size:14.5px}
.tag{font-family:var(--px);font-size:15px;padding:0 8px 2px;border:2px solid #000}
.tag.bad{background:var(--red);color:#fff}
.line{font-size:14.5px;color:var(--soft);margin-top:8px}
.line.bad{color:var(--bad);font-weight:500}.line.due{color:#8a5a00;font-weight:500}
.more{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-top:14px;padding-top:12px;border-top:2px dotted #cdbf9f;font-size:14.5px;color:var(--soft)}
.more select{width:auto;max-width:100%;padding:6px 10px;font-size:15px}
.paybox{display:flex;flex-wrap:wrap;gap:20px;margin-top:14px;padding:16px;background:#fffaf0;border:3px solid #000}
.paybox .code{text-align:center;font-size:13px;color:var(--soft)}
.paybox .code img{display:block;background:#fff;border:3px solid #000;margin-bottom:6px}
.paybox .how{flex:1;min-width:240px;font-size:15px}
.paybox .how p{margin:8px 0}
.paybox h3{font-size:24px}
.paybox .way{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin:10px 0}
.paybox .way img{background:#fff;border:3px solid #000}
.paybox .copy{user-select:all;word-break:break-all}
.paybox .pre{white-space:pre-line;color:var(--soft)}
.paybox .sent{color:var(--ok);font-weight:500}
.paybox .paid{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}
.paybox .paid input{flex:1;min-width:200px;width:auto}
.tabs{display:flex;gap:10px;flex-wrap:wrap;margin:18px 0 6px}
.stepname{font-size:23px;margin:26px 0 16px;text-shadow:2px 2px 0 #00000059}
.plan.sel{box-shadow:0 0 0 3px var(--grass),0 0 0 6px #000,9px 9px 0 3px #00000059}
.plan button.tell{background:none;border:0;cursor:pointer;font:inherit;font-size:13.5px;color:var(--soft);text-decoration:underline;padding:0}
.form{padding:20px 22px 22px}
.form.idle{opacity:.7}
.form .fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:16px}
.form .fields label.wide{grid-column:1/-1}
.form .explain{color:var(--soft);font-size:15px;margin:16px 0}
.form .rules{font-size:14.5px;color:var(--soft)}

@media(max-width:980px){
  .hero .wrap{grid-template-columns:1fr;gap:6px;padding-top:40px;padding-bottom:56px}
  #island-spot{max-width:430px;justify-self:center}
  .moon{right:5%;top:18px}
  .feats{grid-template-columns:repeat(2,minmax(0,1fr))}
  .steps,.signs{grid-template-columns:1fr}
  .signs{gap:46px}
  .qa{grid-template-columns:1fr}
  .meters2{grid-template-columns:repeat(2,minmax(0,1fr))}
  .layer{padding:52px 0 62px}
}
@media(max-width:640px){
  .links{display:none}
  .brand{margin-right:auto}
  .nav .wrap{gap:10px}
  .nav .btn{padding:5px 11px 7px;font-size:16px}
  .wrap{padding:0 18px}
  .feats{grid-template-columns:1fr}
  .plans{grid-template-columns:repeat(2,minmax(0,1fr));gap:18px 14px}
  .end{padding:24px 20px 28px}
  .authbox .two{grid-template-columns:1fr}
  .sky.auth{padding-top:28px}
  .doc{padding:4px 20px 24px}
}
@media(max-width:450px){.plans{grid-template-columns:1fr}}
@media(prefers-reduced-motion:reduce){html{scroll-behavior:auto}#island canvas,.nametag,.spin{transition:none}}
CSS;
    }

    /** Top of every public page: notes from the owner, the logo, links, and "Log in" (it turns into "Dashboard" for someone who is logged in). */
    private static function top(array $l, string $title, string $description, bool $refresh = false, bool $noteBar = true): string
    {
        $e = [self::class, 'e'];
        $css = self::siteCss($l);
        $signup = config('panel.auth.registration_enabled', false) ? '<a class="btn main" data-guest href="/register">Create account</a>' : '';
        $discord = OrionHosting::setting('discord_url');
        $discordLink = str_starts_with($discord, 'https://') ? '<a href="'.$e($discord).'" target="_blank" rel="noopener">Discord</a>' : '';
        // The name in the corner is the word alone, without the small picture (the owner asked, 2026-12-08).
        // For the name "Orion" it is the word cut out of the logo; any other name is written as text.
        $brand = strtolower($l['name']) === 'orion'
            ? '<img src="/extensions/orion-hosting/orion-word.png" alt="'.$e($l['name']).'">'
            : $e($l['name']);
        $meta = $refresh ? '<meta http-equiv="refresh" content="60">' : '';
        $bar = '';
        if ($noteBar) {
            foreach (array_slice(OrionHosting::notes(), 0, 2) as $note) {
                $bar .= '<div class="notebar '.$e($note->kind).'"><div class="wrap"><b>'.$e($note->kind === 'problem' ? 'Problem' : ($note->kind === 'maintenance' ? 'Planned work' : 'News')).'</b><span>'.$e($note->title).'</span><a href="/status">Details</a></div></div>';
            }
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$e($title)}</title>
<meta name="description" content="{$e($description)}">
<meta property="og:title" content="{$e($title)}">
<meta property="og:description" content="{$e($description)}">
<meta name="theme-color" content="#150f24">
<link rel="icon" href="{$e($l['icon'])}">
{$meta}
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Pixelify+Sans:wght@400..700&family=Rubik:wght@400;500;700&display=swap">
<style>{$css}</style>
</head>
<body>
{$bar}
<div class="nav"><div class="wrap">
  <a class="brand" href="/home">{$brand}</a>
  <div class="links"><a href="/home#plans">Plans</a><a href="/home#included">What you get</a><a href="/home#questions">Questions</a><a href="/help">Help</a><a href="/status">Status</a>{$discordLink}</div>
  <a class="btn" data-login href="/login">Log in</a>
  {$signup}
  <a class="btn main" data-mine hidden href="/my-servers">My servers</a>
</div></div>
HTML;
    }

    /** The strip of sky with the title, on the status and rules pages. */
    private static function sky(string $title, string $lede): string
    {
        $e = [self::class, 'e'];

        return '<div class="sky"><div class="moon" aria-hidden="true">'.self::icon('moon', 5).'</div><div class="wrap"><h1>'.$e($title).'</h1>'
            .($lede !== '' ? '<p class="lede">'.$e($lede).'</p>' : '').'</div><div class="turf" aria-hidden="true"></div></div>';
    }

    private static function bottom(array $l, string $above = '#6e4630'): string
    {
        $e = [self::class, 'e'];
        $year = date('Y');
        $discord = OrionHosting::setting('discord_url');
        $discordLink = str_starts_with($discord, 'https://') ? '<a href="'.$e($discord).'" target="_blank" rel="noopener">Discord</a>' : '';
        $edge = self::edge($above, '#15141c');

        return <<<HTML
{$edge}
<footer><div class="wrap">
  <span>&copy; {$year} {$e($l['name'])}</span><span class="sp"></span>
  <a href="/home#plans">Plans</a><a href="/help">Help</a><a href="/status">Status</a><a href="/rules">Rules and refunds</a><a href="/privacy">Privacy</a><a href="/contact">Contact</a>{$discordLink}<a href="/my-servers">My servers</a>
</div></footer>
<script>
// Someone who is already logged in sees "My servers" and "Open panel" (new tab) instead of "Log in" and "Create account".
fetch('/api/client/account',{credentials:'same-origin',headers:{Accept:'application/json'}}).then(function(r){
  if(!r.ok)return;
  document.querySelectorAll('[data-login]').forEach(function(a){a.textContent='Open panel';a.href='/';a.target='_blank';a.rel='noopener'});
  document.querySelectorAll('[data-guest]').forEach(function(a){a.remove()});
  document.querySelectorAll('[data-mine]').forEach(function(a){a.hidden=false});
  document.querySelectorAll('[data-start]').forEach(function(a){a.href='/my-servers'});
}).catch(function(){});
</script>
</body>
</html>
HTML;
    }

    private static function page(string $html): Response
    {
        return new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-cache, private']);
    }

    // ------------------------------------------------------------------ home

    /** One plan as a card. $block is the small picture on it: "grass" for a free plan, an ore for a paid one. */
    private static function planCard(object $plan, array $machines, string $block): string
    {
        $e = [self::class, 'e'];
        [$ok, $label] = OrionHosting::availability($plan, null, $machines);
        $free = (float) $plan->price <= 0;
        // no stock numbers for visitors: an available plan shows nothing, a full one says "Sold out"
        $soldOut = ! $ok && $label === 'Out of stock';
        $tag = $ok ? '' : '<span class="stock out">'.$e($soldOut ? 'Sold out' : $label).'</span>';
        $custom = OrionHosting::customOf($plan);      // "pick your size": ranges and "From ..."
        $price = $free ? 'Free' : ($custom ? '<small>From </small>' : '').$e(OrionHosting::money($plan)).'<small> /mo</small>';
        $button = $ok
            ? '<a class="btn main" href="/my-servers?plan='.(int) $plan->id.'">'.($free ? 'Get it free' : ($custom ? 'Pick your size' : 'Order')).'</a>'
            : ($soldOut ? '<a class="btn" href="/my-servers?plan='.(int) $plan->id.'">Tell me when it is back</a>' : '<span class="btn off">'.$e($label).'</span>');
        $pick = $plan->featured ? ' pick' : '';
        $ribbon = $plan->featured ? '<span class="ribbon">Recommended</span>' : '';
        $band = $block === 'grass' ? '#5fbf4a' : self::ORES[$block][0];
        $icon = self::icon($block, 4);
        $blurb = trim((string) $plan->blurb) !== '' ? '<p class="blurb">'.$e($plan->blurb).'</p>' : '';
        // a VPS is a whole machine: cores instead of a share of one, and root access instead of backups
        $vps = $plan->kind === 'vps';
        $top = $custom ? (object) ['cpu' => (int) $custom['max'][2]] : null;
        $rows = '<li><span>Memory</span><b>'.$e(OrionHosting::size((int) $plan->memory)).($custom ? ' – '.$e(OrionHosting::size((int) $custom['max'][0])) : '').'</b></li>'
            .'<li><span>CPU</span><b>'.($vps
                ? ($custom ? $e(rtrim(OrionHostingVps::cores($plan), ' cores')).' – '.$e(OrionHostingVps::cores($top)) : $e(OrionHostingVps::cores($plan)))
                : OrionHosting::cpuShown($plan).'%'.($custom ? ' – '.OrionHosting::cpuShown($top).'%' : '')).'</b></li>'
            .'<li><span>Storage</span><b>'.$e(OrionHosting::size((int) $plan->disk)).($custom ? ' – '.$e(OrionHosting::size((int) $custom['max'][1])) : '').'</b></li>'
            .($vps ? '<li><span>Root access</span><b>Yes</b></li>' : '<li><span>Backups</span><b>'.(int) $plan->backups.'</b></li>');
        // said openly on the card when servers of this plan are stopped while empty (OrionHostingSleep.php)
        $sleeps = OrionHosting::on('sleep_on') && ! in_array($plan->kind, ['bot', 'vps'], true) && ($plan->sleeps ?? false)
            ? '<p class="blurb">Sleeps while nobody is online. Wakes when you join.</p>' : '';

        return <<<HTML
<div class="plan panel{$pick}">
  {$ribbon}
  <div class="band" style="background:{$band}"></div>
  <div class="in">
    <div class="who">{$icon}<b>{$e($plan->name)}</b></div>
    {$blurb}
    <div><span class="price">{$price}</span></div>
    <ul>{$rows}</ul>
    {$tag}
    {$sleeps}
    <div class="act">{$button}</div>
  </div>
</div>
HTML;
    }

    public static function home(Request $request): Response
    {
        OrionHosting::enter($request);
        $e = [self::class, 'e'];
        $l = self::look();
        $s = OrionHosting::settings();
        $machines = OrionHosting::machines();
        $freeDays = OrionHosting::days('free_days');
        $deleteDays = OrionHosting::days('delete_days', 0);

        // Paid plans get an ore each, cheapest first: the further down the list, the rarer the ore.
        $ores = ['minecraft' => ['iron', 'gold', 'diamond', 'amethyst', 'emerald', 'redstone'], 'bot' => ['redstone', 'diamond', 'gold', 'amethyst', 'emerald', 'iron'], 'vps' => ['diamond', 'amethyst', 'emerald', 'gold', 'iron', 'redstone']];
        $paidSeen = ['minecraft' => 0, 'bot' => 0, 'vps' => 0];
        $groups = ['minecraft' => [], 'bot' => [], 'vps' => []];
        $cheapest = null;
        $hasFree = false;
        foreach (OrionHosting::plans() as $plan) {
            $kind = in_array($plan->kind, ['bot', 'vps'], true) ? $plan->kind : 'minecraft';
            if ((float) $plan->price <= 0) {
                $hasFree = true;
                $block = 'grass';
            } else {
                $block = $ores[$kind][$paidSeen[$kind]++ % 6];
                if ($cheapest === null || OrionHosting::priceOf($plan) < OrionHosting::priceOf($cheapest)) {
                    $cheapest = $plan;
                }
            }
            $groups[$kind][] = [self::planCard($plan, $machines, $block), (bool) $plan->featured];
        }
        // One kind of plan at a time (buttons on top), and at most three cards of it: the rest come
        // with "More plans". Ten cards under each other is a very long page on a phone. Which three:
        // the first three in the owner's order, and the recommended one always among them.
        // Without JavaScript everything is simply shown.
        $heads = [
            'minecraft' => ['Minecraft servers', 'Java, and Bedrock with one click. Every plan runs any of these:'],
            'bot' => ['Discord bots and apps', 'Your own code or a ready-made bot. Every plan runs any of these:'],
            'vps' => ['VPS', 'A whole Linux machine of your own, with root access. Set up by hand after you order, with the system you pick:'],
        ];
        // What a plan of each kind can run, as a row of small tags above its cards: once per kind,
        // not on every card. The names come from the owner's lists in Settings.
        $picks = [
            'minecraft' => array_map([OrionHosting::class, 'typeLabel'], array_values(OrionHosting::types('minecraft'))),
            'bot' => array_map([OrionHosting::class, 'typeLabel'], array_values(OrionHosting::types('bot'))),
            'vps' => array_values(array_unique(array_merge(OrionHostingVps::systems(), OrionHostingCloud::makesFree() ? array_keys(OrionHostingCloud::SYSTEMS) : []))),
        ];
        $plans = '';
        $tabs = '';
        foreach ($groups as $kind => $cards) {
            if ($cards === []) {
                continue;
            }
            $front = array_slice(array_keys($cards), 0, 3);
            foreach ($cards as $i => $card) {
                if ($card[1] && ! in_array($i, $front, true) && count($front) === 3) {
                    $front[2] = $i;
                }
            }
            $html = '';
            foreach ($cards as $i => $card) {
                $html .= in_array($i, $front, true) ? $card[0] : preg_replace('/class="plan panel/', 'class="plan panel extra', $card[0], 1);
            }
            $more = count($cards) - count($front);
            $first = $tabs === '';
            $tabs .= '<button type="button" class="btn'.($first ? ' main' : '').'" data-kind="'.$kind.'" aria-pressed="'.($first ? 'true' : 'false').'">'.$e($heads[$kind][0]).'</button>';
            $plans .= '<div class="plangroup'.($first ? ' on' : '').'" data-kind="'.$kind.'"><div class="grouphead"><h3>'.$e($heads[$kind][0]).'</h3><span>'.$e($picks[$kind] === [] ? rtrim(preg_replace('/[^.]*:$/', '', $heads[$kind][1]) ?: $heads[$kind][1]) : $heads[$kind][1]).'</span></div>'
                .($picks[$kind] === [] ? '' : '<div class="types">'.implode('', array_map(fn ($name) => '<span>'.$e($name).'</span>', $picks[$kind])).'</div>')
                .'<div class="plans">'.$html.'</div>'
                .($more > 0 ? '<div class="moreplans"><button type="button" class="btn" data-more>More plans ('.$more.')</button></div>' : '')
                .'</div>';
        }
        if ($plans !== '') {
            $plans = '<div class="planbox" id="planbox">'.(substr_count($tabs, '<button') > 1 ? '<div class="tabs plantabs">'.$tabs.'</div>' : '').$plans.'</div>'
                .'<script>(function(){var b=document.getElementById("planbox");if(!b)return;b.className+=" js";'
                .'var t=b.querySelectorAll(".plantabs button"),g=b.querySelectorAll(".plangroup");'
                .'function show(k){for(var i=0;i<g.length;i++)g[i].classList.toggle("on",g[i].getAttribute("data-kind")===k);'
                .'for(var j=0;j<t.length;j++){var on=t[j].getAttribute("data-kind")===k;t[j].classList.toggle("main",on);t[j].setAttribute("aria-pressed",on?"true":"false")}}'
                .'for(var j=0;j<t.length;j++)t[j].addEventListener("click",function(){show(this.getAttribute("data-kind"))});'
                .'var m=b.querySelectorAll("[data-more]");for(var n=0;n<m.length;n++)m[n].addEventListener("click",function(){this.closest(".plangroup").classList.add("open");this.parentNode.remove()});'
                .'})();</script>';
        }
        if ($plans === '') {
            $plans = '<p class="fine">Plans are being set up. Check back soon.</p>';
        }

        $online = 0;
        foreach ($machines as $m) {
            $online += OrionHosting::live($m['node'])['ok'] ? 1 : 0;
        }
        $allGood = $machines !== [] && $online === count($machines);
        $live = '<a class="live'.($allGood ? '' : ' bad').'" href="/status"><i></i>'.($allGood ? 'All systems working' : 'Some trouble right now').(trim($s['location']) !== '' ? ' &middot; '.$e($s['location']) : '').'</a>';

        $under = [];
        if ($hasFree) {
            $under[] = '<b>Free plan</b>, no card';
        }
        if ($cheapest !== null) {
            $under[] = 'paid from <b>'.$e(OrionHosting::money($cheapest)).'</b> a month';
        }
        $underLine = implode(' &nbsp;/&nbsp; ', $under);

        $features = [
            ['grass', 'Paper, Purpur, Fabric, NeoForge, Forge, Vanilla', 'Pick one when you create the server. Change the type or the Minecraft version later from a menu, without starting over.'],
            ['mods', 'Mods, plugins and whole modpacks', 'Search Modrinth and CurseForge inside the panel and press install. Uploading files by hand still works if you prefer it.'],
            ['sign', 'A name instead of numbers', 'Give your server a free name like myserver.orionmc.dpdns.org, or point a domain you own at it. Players join without typing a port.'],
            ['phone', 'Phone and console players can join', 'One button sets up Geyser and gives the server a second port. It works on Paper, Purpur, Fabric and NeoForge.'],
            ['chest', 'Backups and databases', 'Make a backup before you try something risky and bring it back with a click. Plans that list databases include MySQL.'],
            ['robot', 'Discord bots that stay on', 'Upload your code, press start. Node.js, Python, Java, Bun, Deno or Go, each in its own box with its own memory.'],
        ];
        $featureCards = '';
        foreach ($features as [$picture, $title, $text]) {
            $featureCards .= '<div class="feat panel">'.self::icon($picture, 4).'<h3>'.$e($title).'</h3><p>'.$e($text).'</p></div>';
        }

        $payAnswer = self::payAnswer($s);
        $questions = [
            ['Is the free plan really free?', 'Yes. No card, and no trial that turns into a bill. You keep it by pressing Renew once every '.$freeDays.' days.'],
            ['What happens if I forget to renew?', 'You get a mail before it runs out. A free server that is not renewed is suspended, and '.$deleteDays.' days later it is deleted with its files. Renewing in those '.$deleteDays.' days brings it straight back. A paid server is only suspended: nothing is deleted, and it comes back when you renew.'],
            ['Free is sold out. When is it back?', 'Free servers are limited by the room on our machines. Places come back when servers are not renewed and when we add more. Press "Tell me when it is back" on the plan and you get a mail.'],
            ['How do I pay for a paid plan?', $payAnswer],
            ['Can I upgrade later?', 'Yes. Press Upgrade on your server and pick a bigger plan. Your world and files stay as they are.'],
            ['Can Bedrock players join?', 'Yes. Open your server, go to Subdomain and press the Bedrock button. It shows the address and port to share.'],
            ['Where are the servers?', trim($s['location']) !== '' ? 'In '.$s['location'].'.' : ''],
            ['What is not allowed?', 'Mining, attacks, spam and raid bots. The full list and the refund rules are on the Rules page.'],
        ];
        $questionRows = '';
        foreach ($questions as [$q, $a]) {
            if (trim((string) $a) !== '') {
                $questionRows .= '<details><summary>'.$e($q).'</summary><p>'.$e($a).'</p></details>';
            }
        }
        $freeNote = $hasFree
            ? 'Free servers are renewed with one press every '.$freeDays.' days. Paid prices are per month, with no setup fee.'
            : 'Prices are per month, with no setup fee.';

        $moon = self::icon('moon', 6);
        $toStone = self::edge('#6e4630', '#5b5d73');
        $toDeep = self::edge('#5b5d73', '#2a2838');
        $scene = '/extensions/orion-hosting/scene.js?v='.rawurlencode(OrionHosting::VERSION);

        $html = self::top($l, $l['name'].' - Minecraft and bot hosting', $s['hero_text'])
            .<<<HTML
<div class="hero">
  <canvas id="stars" aria-hidden="true"></canvas>
  <div class="moon" aria-hidden="true">{$moon}</div>
  <div id="island" aria-hidden="true"></div>
  <div class="wrap">
    <div class="say">
      {$live}
      <h1>{$e($s['hero_title'])}</h1>
      <p class="lede">{$e($s['hero_text'])}</p>
      <div class="cta"><a class="btn main big" data-start href="#plans">Start a server</a><a class="btn big" href="#included">See what you get</a></div>
      <p class="under">{$underLine}</p>
    </div>
    <div id="island-spot" aria-hidden="true"><span class="nametag">skyrealm.orionmc.dpdns.org</span><span class="spin">drag to turn it</span></div>
  </div>
  <div class="turf" aria-hidden="true"></div>
</div>

<section class="layer dirt" id="included"><div class="wrap">
  <span class="depth">Y 64</span>
  <h2>The fiddly parts are already done.</h2>
  <p class="sub">Things you would normally set up by hand with guides and file uploads are a button in the panel.</p>
  <div class="feats">{$featureCards}</div>
</div></section>
{$toStone}
<section class="layer stone" id="plans"><div class="wrap">
  <span class="depth">Y 32</span>
  <h2>Pick a size. Change it later.</h2>
  {$plans}
  <p class="fine">{$e($freeNote)} When a plan says sold out, our machines are full for it.</p>
</div></section>
{$toDeep}
<section class="layer deep" id="how"><div class="wrap">
  <span class="depth">Y 0</span>
  <h2>Three steps, about a minute.</h2>
  <div class="steps">
    <div class="step panel"><span class="n" style="background:#5fbf4a">1</span><h3>Create an account</h3><p>Sign up with your email and press the link we send you.</p></div>
    <div class="step panel"><span class="n" style="background:#f5c542">2</span><h3>Pick a plan and a type</h3><p>Choose the size, choose Paper, Fabric or another type, and give the server a name.</p></div>
    <div class="step panel"><span class="n" style="background:#4fd6e0">3</span><h3>Start it and share the address</h3><p>The server shows up in your dashboard. Press start and send your friends the address.</p></div>
  </div>
  <div class="signs">
    <div class="sign"><h3>Free means free</h3><p>No card. Press Renew once every {$freeDays} days and it stays yours. We mail you before it runs out.</p></div>
    <div class="sign"><h3>Not renewed, not kept</h3><p>A free server that is not renewed is suspended, and deleted {$deleteDays} days after that. Its place goes to the next person.</p></div>
    <div class="sign"><h3>Paid is never deleted</h3><p>You order, pay, and get a receipt by mail. Forgot to renew? A paid server is only suspended. Your files wait for you.</p></div>
  </div>
</div></section>

<section class="layer deep" id="questions" style="padding-top:20px"><div class="wrap">
  <span class="depth">Y -32</span>
  <h2>What people ask first.</h2>
  <div class="qa">{$questionRows}</div>
  <div class="end">
    <div><h2>Your world is one minute away.</h2><p>Make an account, pick a plan, press start.</p></div>
    <div class="cta"><a class="btn gold big" data-start href="/register">Create account</a><a class="btn big" href="/status">Check the status</a></div>
  </div>
</div></section>
<script>
// Square stars behind the headline. The same stars every time (fixed seed), drawn once, small, and shown big.
(function(){
  var c=document.getElementById('stars');if(!c||!c.getContext)return;
  function draw(){
    var r=c.parentNode.getBoundingClientRect();
    c.width=Math.ceil(r.width/3);c.height=Math.ceil(r.height/3);
    var x=c.getContext('2d'),s=20261207;
    function rnd(){s=(s*1664525+1013904223)%4294967296;return s/4294967296}
    var n=Math.round(c.width*c.height/850);
    for(var i=0;i<n;i++){
      var px=Math.floor(rnd()*c.width),py=Math.floor(rnd()*rnd()*c.height*.86),kind=rnd();
      x.globalAlpha=.3+rnd()*.7;
      x.fillStyle=kind>.88?'#ffe9a8':(kind>.76?'#bcd6ff':'#ffffff');
      x.fillRect(px,py,1,1);
      if(kind>.955){x.fillRect(px-1,py,3,1);x.fillRect(px,py-1,1,3)}
    }
  }
  draw();var t;window.addEventListener('resize',function(){clearTimeout(t);t=setTimeout(draw,150)});
})();
</script>
<script type="module" src="{$e($scene)}"></script>
HTML
            .self::bottom($l, '#2a2838');

        return self::page($html);
    }

    // ------------------------------------------------------------------ status

    private static function meter(string $label, int $percent, string $text = '', bool $warn = true): string
    {
        $percent = max(0, min(100, $percent));
        $class = ! $warn ? '' : ($percent >= 92 ? 'max' : ($percent >= 80 ? 'hot' : ''));
        $value = $text !== '' ? $text : $percent.'%';

        return '<div class="smeter"><div class="lab"><span>'.self::e($label).'</span><b>'.self::e($value).'</b></div><div class="bar2"><i class="'.$class.'" style="width:'.$percent.'%"></i></div></div>';
    }

    /** 30 small bars, oldest on the left. $days is ['Y-m-d' => [good, all]]. Returns [html, percent or null]. */
    private static function days(array $days, int $count = 30): array
    {
        $html = '';
        $good = 0;
        $all = 0;
        for ($i = $count - 1; $i >= 0; $i--) {
            $day = now()->subDays($i)->format('Y-m-d');
            $nice = now()->subDays($i)->format('j M');
            if (! isset($days[$day]) || $days[$day][1] === 0) {
                $html .= '<i title="'.$nice.': no data"></i>';

                continue;
            }
            [$g, $a] = $days[$day];
            $good += $g;
            $all += $a;
            $share = $g / $a;
            $class = $share >= 0.995 ? 'g' : ($share >= 0.9 ? 'y' : 'r');
            $html .= '<i class="'.$class.'" title="'.$nice.': '.number_format($share * 100, $share >= 0.9995 ? 0 : 1).'% working"></i>';
        }

        return ['<div class="days">'.$html.'</div>', $all > 0 ? $good / $all * 100 : null];
    }

    private static function outsideLine(?array $seen): string
    {
        if ($seen === null) {
            return '';
        }
        $page = OrionHostingWatch::swap(OrionHosting::setting('outside_page'));
        $day = $seen['day'] !== null ? ', '.number_format($seen['day'] * 100, $seen['day'] >= 0.99995 ? 0 : 2).'% of the last 24 hours' : '';

        return '<p class="outside">Checked every minute from a separate server: '.($seen['up'] ? 'reachable' : '<b style="color:var(--bad)">not reachable</b>').$day.'.'
            .(str_starts_with($page, 'https://') ? ' <a href="'.self::e($page).'" target="_blank" rel="noopener">Independent status page</a>' : '').'</p>';
    }

    public static function status(Request $request): Response
    {
        $e = [self::class, 'e'];
        $l = self::look();
        $location = OrionHosting::setting('location');
        $history = OrionHosting::history(30);
        $nodes = Node::query()->orderBy('id')->get();
        $outside = OrionHosting::outside();

        $cards = '';
        $down = 0;
        foreach ($nodes as $index => $node) {
            $live = OrionHosting::live($node);
            if (! $live['ok']) {
                $down++;
            }
            [$bars, $percent] = self::days($history[(int) $node->id] ?? []);
            $uptime = $percent === null ? 'collecting data' : number_format($percent, $percent >= 99.995 ? 0 : 2).'% working, last 30 days';
            if ($live['ok']) {
                $upFor = $live['uptime'] >= 86400 ? floor($live['uptime'] / 86400).' days' : max(1, floor($live['uptime'] / 3600)).' hours';
                $meters = '<div class="meters2">'
                    .self::meter('CPU', $live['cpu'])
                    .self::meter('Memory', $live['memory'])
                    .self::meter('Storage', $live['disk'])
                    .self::meter('Servers on', $live['servers'] > 0 ? (int) round($live['running'] / $live['servers'] * 100) : 0, $live['running'].' of '.$live['servers'], false)
                    .'</div>';
                $state = '<span class="state ok">Working</span>';
                $where = (trim($location) !== '' ? $e($location).' &middot; ' : '').'on for '.$e($upFor);
            } else {
                $meters = '<p class="outside">This machine is not answering right now. Servers on it may be down. We have been told automatically.</p>';
                $state = '<span class="state bad">Not answering</span>';
                $where = $e($location);
            }
            $cards .= '<div class="comp panel"><div class="top"><b>Game machine "'.$e($node->name).'"</b><span class="where">'.$where.'</span>'.$state.'</div>'
                .($index === 0 ? self::outsideLine($outside['engine'] ?? null) : '')
                .$meters.$bars.'<div class="daysnote"><span>30 days ago</span><span>'.$e($uptime).'</span><span>today</span></div></div>';
        }

        // The website itself: it wrote a check every five minutes whenever it was up.
        $site = [];
        foreach ($history as $perDay) {
            foreach ($perDay as $day => [, $all]) {
                $site[$day] = max($site[$day] ?? 0, $all);
            }
        }
        $first = DB::table(OrionHosting::SAMPLES)->min('at');
        $siteDays = [];
        foreach ($site as $day => $count) {
            $expected = 288;
            if ($day === now()->format('Y-m-d')) {
                $expected = max(1, (int) floor(now()->diffInSeconds(now()->startOfDay(), true) / 300));
            }
            if ($first !== null && $day === substr((string) $first, 0, 10)) {
                $start = Carbon::parse($first);
                $end = $day === now()->format('Y-m-d') ? now() : $start->copy()->endOfDay();
                $expected = max(1, (int) floor($start->diffInSeconds($end, true) / 300));
            }
            $siteDays[$day] = [min($count, $expected), $expected];
        }
        [$siteBars, $sitePercent] = self::days($siteDays);
        $siteUptime = $sitePercent === null ? 'collecting data' : number_format($sitePercent, $sitePercent >= 99.995 ? 0 : 2).'% working, last 30 days';
        $siteCard = '<div class="comp panel"><div class="top"><b>Website and panel</b><span class="where">Log in, your dashboard, files</span><span class="state ok">Working</span></div>'
            .self::outsideLine($outside['panel'] ?? null)
            .$siteBars.'<div class="daysnote"><span>30 days ago</span><span>'.$e($siteUptime).'</span><span>today</span></div></div>';

        $notes = '';
        $earlier = '';
        foreach (OrionHosting::notes(7) as $note) {
            $kind = $note->kind === 'problem' ? 'Problem' : ($note->kind === 'maintenance' ? 'Planned work' : 'News');
            $when = Carbon::parse($note->created_at)->format('j M, H:i');
            $block = '<div class="snote panel '.$e($note->kind).($note->ended_at ? ' over' : '').'"><span class="tagline">'.$e($kind).' &middot; '.$e($when).($note->ended_at ? ' &middot; over since '.$e(Carbon::parse($note->ended_at)->format('j M, H:i')) : '').'</span><h3 style="margin-top:6px">'.$e($note->title).'</h3>'
                .(trim((string) $note->body) !== '' ? '<p>'.$e($note->body).'</p>' : '').'</div>';
            if ($note->ended_at) {
                $earlier .= $block;
            } else {
                $notes .= $block;
            }
        }
        if ($earlier !== '') {
            $earlier = '<h2 class="earlier">Earlier</h2>'.$earlier;
        }

        $checked = 'Checked '.$e(now()->format('j M Y, H:i T')).'. This page refreshes every minute.';
        $banner = $down === 0
            ? '<div class="banner panel"><div><b>All systems working</b><small>'.$checked.'</small></div></div>'
            : '<div class="banner panel bad"><div><b>'.($down === 1 ? 'One machine is' : $down.' machines are').' not answering</b><small>'.$checked.'</small></div></div>';

        $html = self::top($l, $l['name'].' status', 'Is '.$l['name'].' working right now, and how it did over the last 30 days.', true, false)
            .self::sky('Is it working?', 'Every machine right now, and day by day for the last 30 days.').'<div class="layer dirt page"><div class="wrap">'
            .$banner.$notes.$siteCard.$cards
            .'<p class="legend">Each small bar is one day. Green: working all day. Yellow: short trouble. Red: longer trouble. Grey: no data yet. Your own server not starting? Open it in the <a href="/" target="_blank" rel="noopener">panel</a> and look at its console.</p>'
            .$earlier.'</div></div>'.self::bottom($l);

        return self::page($html);
    }

    /**
     * "How do I pay?" in plain words. With online payment on for the visitor's currency, it says
     * checkout is automatic (the order approves itself, OrionHostingPay); otherwise the owner's own
     * pay text. Hand-written ways (UPI id, payMethods) are added either way.
     */
    private static function payAnswer(array $s): string
    {
        $currency = OrionHosting::currency();
        $online = OrionHostingPay::online($currency);
        $how = array_merge($online['razorpay'] ? ['UPI', 'card', 'netbanking'] : [], $online['crypto'] ? ['crypto'] : []);
        $ways = array_values(array_diff(OrionHosting::payNames($currency), ['UPI']));
        if ($how === []) {
            $ways = OrionHosting::payNames($currency);

            return trim($s[$currency === 'USD' ? 'pay_text_intl' : 'pay_text'].($ways !== [] ? "\nWe take: ".implode(', ', $ways).'.' : ''));
        }

        $last = array_pop($how);

        return 'Pick a plan and pay at checkout with '.($how !== [] ? implode(', ', $how).' or ' : '').$last.'. Your server is created as soon as the payment goes through, and you get a receipt by mail.'
            .' A VPS is set up by hand after you pay, and you get a mail when it is ready.'
            .($ways !== [] ? ' You can also pay with '.implode(', ', $ways).'.' : '');
    }

    // ------------------------------------------------------------------ rules

    private static function lines(string $text, string $tag = 'ol'): string
    {
        $items = '';
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            if (trim($line) !== '') {
                $items .= '<li>'.self::e(trim($line)).'</li>';
            }
        }

        return $items === '' ? '' : '<'.$tag.'>'.$items.'</'.$tag.'>';
    }

    public static function rules(Request $request): Response
    {
        $e = [self::class, 'e'];
        $l = self::look();
        $s = OrionHosting::settings();
        $freeDays = OrionHosting::days('free_days');
        $paidDays = OrionHosting::days('paid_days');
        $deleteDays = OrionHosting::days('delete_days', 0);
        $window = OrionHosting::days('renew_window');
        $expire = OrionHosting::on('expire_on');

        $free = self::lines(implode("\n", array_filter([
            'A free server costs nothing. There is no card and no hidden charge.',
            'It lasts '.$freeDays.' days. Press Renew on the "My servers" page to get '.$freeDays.' more. Renew opens '.$window.' days before the end, and we mail you a reminder.',
            $expire ? 'A server that is not renewed is suspended. If it is still not renewed '.$deleteDays.' days later, it is deleted with all its files, and its place goes back into stock.' : null,
            'Free servers are limited in number. When they are out of stock, you can ask to be mailed when they are back.',
        ])), 'ul');
        $paid = self::lines(implode("\n", array_filter([
            in_array(true, OrionHostingPay::online(OrionHosting::currency()), true)
                ? 'You pick a plan and pay at checkout. The server is created as soon as the payment goes through (a VPS is set up by hand), and you get a receipt by mail.'
                : 'You place an order, pay the amount shown, and we switch the server on after we see the payment. You get a receipt by mail.',
            'One payment covers '.$paidDays.' days. To keep the server, press Renew before the end and pay for the next '.$paidDays.' days.',
            'Upgrading to a bigger plan is an order too. A new '.$paidDays.' days start on the day of the upgrade.',
            $expire ? 'A paid server that is not renewed is suspended until you renew. It is not deleted: your files are kept. A renewal order that is waiting for us stops that clock.' : null,
            'Nothing is ever charged by itself. We do not store card details.',
        ])), 'ul');
        $discord = str_starts_with($s['discord_url'], 'https://') ? ' <a href="'.$e($s['discord_url']).'" target="_blank" rel="noopener" style="text-decoration:underline">Open Discord</a>' : '';

        $html = self::top($l, 'Rules and refunds - '.$l['name'], 'The rules of '.$l['name'].', how free and paid servers work, and refunds.')
            .self::sky('The short version of everything.', 'Plain rules, so nobody is surprised later.').'<div class="layer dirt page"><div class="wrap"><div class="doc panel">'
            .'<h2>Rules</h2>'.self::lines($s['rules_text'])
            .'<h2>Free servers</h2>'.$free
            .'<h2>Paid servers</h2>'.$paid
            .'<h2>Refunds</h2>'.self::lines($s['refund_text'], 'ul')
            .'<h2>Your files</h2><ul><li>Your files are yours. Download a backup from the Backups page whenever you like.</li><li>When a free server is deleted for not being renewed, its files and backups are deleted with it and cannot be brought back.</li></ul>'
            .'<h2>Questions</h2><p>Ask in our Discord. That is also where you pay and where problems get fixed fastest.'.$discord.'</p>'
            .'</div></div></div>'.self::bottom($l);

        return self::page($html);
    }

    /**
     * The help page (/help): short how-to answers. The text is a setting (Admin -> Hosting -> Settings ->
     * Help page): a line that starts with "#" is a question, the lines under it are the answer, and a
     * line that starts with "-" is a step in a list.
     */
    public static function help(Request $request): Response
    {
        $e = [self::class, 'e'];
        $l = self::look();
        $s = OrionHosting::settings();
        $body = '';
        $list = '';
        $close = function () use (&$body, &$list): void {
            if ($list !== '') {
                $body .= '<ol>'.$list.'</ol>';
                $list = '';
            }
        };
        // "## Group" = a group of questions, "# Question" = one answer, "- " = a step; **bold** works (version 2.5)
        $rich = fn (string $t): string => (string) preg_replace('/\*\*(.+?)\*\*/', '<b>$1</b>', $e($t));
        $contents = '';
        $n = 0;
        foreach (preg_split('/\r?\n/', (string) $s['help_text']) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '## ')) {
                $close();
                $title = trim(substr($line, 3));
                $body .= '<h2 class="hgroup">'.$e($title).'</h2>';
                $contents .= ($contents !== '' ? '</ul>' : '').'<b>'.$e($title).'</b><ul>';
            } elseif (str_starts_with($line, '#')) {
                $close();
                $n++;
                $title = ltrim($line, '# ');
                $body .= '<h3 id="q'.$n.'">'.$e($title).'</h3>';
                $contents .= ($contents === '' ? '<ul>' : '').'<li><a href="#q'.$n.'">'.$e($title).'</a></li>';
            } elseif (str_starts_with($line, '-')) {
                $list .= '<li>'.$rich(ltrim($line, '- ')).'</li>';
            } else {
                $close();
                $body .= '<p>'.$rich($line).'</p>';
            }
        }
        $close();
        if ($n >= 6) {
            $body = '<nav class="hcontents"><h2>Contents</h2>'.$contents.'</ul></nav>'.$body;
        }
        $discord = str_starts_with($s['discord_url'], 'https://') ? '<p><a href="'.$e($s['discord_url']).'" target="_blank" rel="noopener">Open our Discord</a></p>' : '';

        $html = self::top($l, 'Help - '.$l['name'], 'How to join your server, add plugins, run a bot, renew and pay at '.$l['name'].'.')
            .self::sky('Help', 'Short answers to what people ask most.').'<div class="layer dirt page"><div class="wrap"><div class="doc panel">'
            .$body.$discord
            .'</div></div></div>'.self::bottom($l);

        return self::page($html);
    }

    /** A server's public page (/s/ID): is it on, who is playing, how to join. Null when there is no such page. */
    public static function server(Request $request, string $identifier): ?Response
    {
        $info = OrionHostingCare::publicInfo($identifier);
        if ($info === null) {
            return null;
        }
        $e = [self::class, 'e'];
        $l = self::look();
        $words = ['running' => 'Online', 'asleep' => 'Sleeping', 'starting' => 'Starting', 'stopping' => 'Stopping', 'offline' => 'Offline', 'suspended' => 'Offline', 'installing' => 'Being set up', 'unknown' => 'Unknown'];
        $tone = $info['state'] === 'running' ? 'on' : ($info['state'] === 'asleep' ? 'zz' : 'off');
        $facts = '<div class="pub-facts"><div><span>Status</span><b class="pub-st '.$tone.'">'.$e($words[$info['state']] ?? ucfirst($info['state'])).'</b>'
            .($info['state'] === 'asleep' ? '<small>Join it to wake it up</small>' : '').'</div>'
            .($info['players'] !== null ? '<div><span>Players</span><b>'.(int) $info['players'].' / '.(int) $info['max'].'</b></div>' : '')
            .($info['version'] !== '' ? '<div><span>Version</span><b>'.$e($info['version']).'</b></div>' : '')
            .'</div>';
        $motd = $info['motd'] !== '' ? '<p class="pub-motd">'.$e($info['motd']).'</p>' : '';
        $address = $info['address'] !== ''
            ? '<div class="pub-addr"><span>'.($info['minecraft'] ? 'Join in Minecraft (Java), Multiplayer, Add Server' : 'Address').'</span><code id="addr">'.$e($info['address']).'</code>'
                .'<button class="btn" type="button" onclick="var b=this;navigator.clipboard&&navigator.clipboard.writeText(document.getElementById(\'addr\').textContent).then(function(){b.textContent=\'Copied\'})">Copy</button></div>'
            : '';
        $top = str_replace('<meta charset="utf-8">', '<meta charset="utf-8">'."\n".'<meta name="robots" content="noindex">',
            self::top($l, $info['name'].' - '.$l['name'], 'Is '.$info['name'].' online? Players, version and how to join.', true));
        $html = $top.self::sky($info['name'], $info['minecraft'] ? 'A Minecraft server on '.$l['name'].'.' : 'Hosted on '.$l['name'].'.')
            .'<div class="layer dirt page"><div class="wrap"><div class="doc panel pub">'.$facts.$motd.$address
            .'<p class="pub-foot">Checked every minute. <a href="/home">Get a server of your own</a></p></div></div></div>'.self::bottom($l);

        return self::page($html);
    }

    /** What we keep about people and why (/privacy). The points are a setting; Google asks for this page for "Log in with Google". */
    public static function privacy(Request $request): Response
    {
        $e = [self::class, 'e'];
        $l = self::look();
        $s = OrionHosting::settings();
        $discord = str_starts_with($s['discord_url'], 'https://') ? ' <a href="'.$e($s['discord_url']).'" target="_blank" rel="noopener" style="text-decoration:underline">Open Discord</a>' : '';

        $html = self::top($l, 'Privacy - '.$l['name'], 'What '.$l['name'].' keeps about you and why.')
            .self::sky('What we keep about you, and why.', 'Only what is needed to run your servers.').'<div class="layer dirt page"><div class="wrap"><div class="doc panel">'
            .'<h2>Privacy</h2>'.self::lines($s['privacy_text'], 'ul')
            .'<h2>Questions</h2><p>Ask in our Discord or by email, also if you want to see or delete what we keep about you.'.$discord
            .(filter_var($s['contact_email'], FILTER_VALIDATE_EMAIL) ? ' Email: <!--email_off--><a href="mailto:'.$e($s['contact_email']).'" style="text-decoration:underline">'.$e($s['contact_email']).'</a><!--/email_off-->' : '').'</p>'
            .'</div></div></div>'.self::bottom($l);

        return self::page($html);
    }

    /** How to reach us (/contact): the contact email, Discord and tickets. Payment companies ask for this page. */
    public static function contact(Request $request): Response
    {
        $e = [self::class, 'e'];
        $l = self::look();
        $s = OrionHosting::settings();
        $mail = filter_var($s['contact_email'], FILTER_VALIDATE_EMAIL) ? (string) $s['contact_email'] : '';
        $discord = str_starts_with($s['discord_url'], 'https://') ? $s['discord_url'] : '';

        $html = self::top($l, 'Contact - '.$l['name'], 'How to reach '.$l['name'].': email, Discord and support tickets.')
            .self::sky('Contact us', 'Questions about a server, a payment or a refund: we are happy to help.').'<div class="layer dirt page"><div class="wrap"><div class="doc panel">'
            .'<h2>Contact</h2><ul>'
            .($mail !== '' ? '<li><b>Email:</b> <!--email_off--><a href="mailto:'.$e($mail).'" style="text-decoration:underline">'.$e($mail).'</a><!--/email_off-->. We answer within 1 to 2 days.</li>' : '')
            .($discord !== '' ? '<li><b>Discord:</b> <a href="'.$e($discord).'" target="_blank" rel="noopener" style="text-decoration:underline">join our server</a> for the quickest answer.</li>' : '')
            .'<li><b>Support ticket:</b> log in and open <a href="/my-servers#help" style="text-decoration:underline">My servers</a>, then "Need help?". Best for anything about one of your servers.</li>'
            .'</ul>'
            .'<h2>Payments and refunds</h2><p>For a question about a payment, write the order number (for example "Order 12") and the payment ID from Razorpay or your crypto wallet. When refunds are given is written under <a href="/rules" style="text-decoration:underline">Rules and refunds</a>. A refund goes back the way you paid.</p>'
            .'<h2>Who we are</h2><p>'.$e($l['name']).' offers Minecraft servers, Discord bot hosting and small VPS machines, run by the team behind the Annie Discord bot. Prices are on the <a href="/home#plans" style="text-decoration:underline">plans</a> list.</p>'
            .'</div></div></div>'.self::bottom($l);

        return self::page($html);
    }

    // ------------------------------------------------------------------ the member's side of the website
    //
    // /login and /register are the website's own forms. They use the panel's accounts (one account
    // for both), so someone who logs in here is logged in to the panel too. /my-servers is where a
    // member gets, renews, upgrades and pays for servers. The panel is only for running them.

    private static function file(string $name): string
    {
        return '/extensions/orion-hosting/'.$name.'?v='.rawurlencode(OrionHosting::VERSION);
    }

    /** The robot check of the panel (Cloudflare Turnstile), if it is switched on. Returns the public key or ''. */
    private static function robotKey(): string
    {
        return config('captcha.provider') === 'turnstile' ? (string) config('captcha.turnstile.site_key') : '';
    }

    public static function mine(Request $request): Response
    {
        $l = self::look();
        $icons = '';
        foreach (array_merge(['grass'], array_keys(self::ORES)) as $name) {
            $icons .= '<template id="icon-'.$name.'">'.self::icon($name, 4).'</template>';
        }
        $html = self::top($l, 'My servers - '.$l['name'], 'Get a server, renew it, upgrade it and pay for it.', false, true)
            .self::sky('My servers', 'Get a server, renew it, upgrade it, pay for it. Console, files and backups are in the panel.')
            .'<section class="layer dirt page mine"><div class="wrap"><div id="who" class="whoami" hidden></div><div id="mine"><p class="fine">Loading...</p></div>'
            .'<noscript><p class="fine">This page needs JavaScript switched on.</p></noscript></div></section>'
            .'<div id="shop-layer" hidden>'.self::edge('#6e4630', '#5b5d73').'<section class="layer stone"><div class="wrap"><div id="shop"></div></div></section></div>'
            .$icons
            .'<script src="'.self::e(self::file('my-servers.js')).'" defer></script>'
            .self::bottom($l, '#5b5d73');

        return self::page($html);
    }

    /**
     * "Log in with Discord / Google" (and "Create account with ..." on the sign-up page), for the
     * logins switched on in the panel (Admin -> Settings). They go to the panel's own Discord / Google
     * login; the discord-join add-on (1.1+) makes the account when the sign-up button was used.
     */
    private static function socialButtons(bool $signup): string
    {
        $out = '';
        foreach (['discord' => 'Discord', 'google' => 'Google'] as $id => $name) {
            if (! config('panel.auth.'.$id.'_enabled') || empty(config('panel.auth.'.$id.'_client_id'))) {
                continue;
            }
            $out .= '<a class="btn social '.$id.'" href="/auth/login/'.$id.($signup ? '?signup=1' : '').'" data-via-panel>'
                .($signup ? 'Create account with ' : 'Log in with ').$name.'</a>';
        }
        if ($out === '') {
            return '';
        }

        return $signup
            ? '<div class="socials">'.$out.'</div><p class="or"><span>or with your email</span></p>'
            : '<p class="or"><span>or</span></p><div class="socials">'.$out.'</div>';
    }

    /** The log in page (also the second step, the code from an authenticator app, for accounts that use one). */
    public static function login(Request $request): Response
    {
        $e = [self::class, 'e'];
        $l = self::look();
        $key = self::robotKey();
        $signup = config('panel.auth.registration_enabled', false) ? 'No account yet? <a href="/register">Create one</a>' : '';
        $social = self::socialButtons(false);
        $html = self::top($l, 'Log in - '.$l['name'], 'Log in to manage your servers.', false, false)
            .<<<HTML
<div class="sky auth">
  <div class="moon" aria-hidden="true">{$e('')}</div>
  <div class="wrap">
    <form id="auth" class="panel authbox" data-mode="login" data-sitekey="{$e($key)}" novalidate>
      <h1>Log in</h1>
      <p class="hint">One account for this site and for the panel.</p>
      <div class="msg" id="auth-msg" hidden></div>
      <div data-step="1">
        <label><span>Username or email</span><input name="user" type="text" autocomplete="username" autocapitalize="none" spellcheck="false" required></label>
        <label><span>Password</span><input name="password" type="password" autocomplete="current-password" required></label>
        <div id="captcha"></div>
      </div>
      <div data-step="2" hidden>
        <label><span>Code from your authenticator app</span><input name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="64"></label>
        <p class="small">No app at hand? Type one of your recovery codes instead.</p>
      </div>
      <button class="btn main big" type="submit">Log in</button>
      {$social}
      <p class="small"><a href="/auth/password" data-via-panel>Forgot your password?</a> &nbsp;&middot;&nbsp; <a href="/auth/login" data-via-panel>Passkey login</a></p>
      <p class="small">{$signup}</p>
    </form>
  </div>
  <div class="turf" aria-hidden="true"></div>
</div>
HTML;
        $html = str_replace('<div class="moon" aria-hidden="true"></div>', '<div class="moon" aria-hidden="true">'.self::icon('moon', 5).'</div>', $html)
            .($key !== '' ? '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit" async defer></script>' : '')
            .'<script src="'.$e(self::file('auth.js')).'" defer></script>'
            .self::bottom($l);

        return self::page($html);
    }

    /** The sign-up page. The account is made after the link in the mail is pressed (the sign-up add-on does that). */
    public static function register(Request $request): Response
    {
        $e = [self::class, 'e'];
        $l = self::look();
        if (! config('panel.auth.registration_enabled', false)) {
            $html = self::top($l, 'Create account - '.$l['name'], 'Sign-up is closed at the moment.', false, false)
                .self::sky('Sign-up is closed at the moment', 'Ask in our Discord if you would like an account.')
                .'<section class="layer dirt page"><div class="wrap"><a class="btn main big" href="/login">Log in</a></div></section>'.self::bottom($l);

            return self::page($html);
        }
        $key = self::robotKey();
        $social = self::socialButtons(true);
        $html = self::top($l, 'Create account - '.$l['name'], 'Create an account to get a server.', false, false)
            .<<<HTML
<div class="sky auth">
  <div class="moon" aria-hidden="true"></div>
  <div class="wrap">
    <form id="auth" class="panel authbox wide" data-mode="register" data-sitekey="{$e($key)}" novalidate>
      <h1>Create account</h1>
      <p class="hint">Free. With Discord or Google it takes one click; with your email we send one mail with a link to confirm your address.</p>
      <div class="msg" id="auth-msg" hidden></div>
      {$social}
      <div data-step="1">
        <div class="two">
          <label><span>First name</span><input name="first_name" type="text" autocomplete="given-name" maxlength="191" required></label>
          <label><span>Last name</span><input name="last_name" type="text" autocomplete="family-name" maxlength="191" required></label>
        </div>
        <label><span>Username</span><input name="username" type="text" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="191" required></label>
        <label><span>Email</span><input name="email" type="email" autocomplete="email" maxlength="191" required></label>
        <div class="two">
          <label><span>Password (8 or more)</span><input name="password" type="password" autocomplete="new-password" required></label>
          <label><span>Password again</span><input name="password_confirmation" type="password" autocomplete="new-password" required></label>
        </div>
        <div id="captcha"></div>
      </div>
      <button class="btn main big" type="submit">Create account</button>
      <p class="small">By creating an account you accept the <a href="/rules" target="_blank" rel="noopener">rules</a> and the <a href="/privacy" target="_blank" rel="noopener">privacy page</a>. &nbsp;&middot;&nbsp; Already have one? <a href="/login">Log in</a></p>
    </form>
  </div>
  <div class="turf" aria-hidden="true"></div>
</div>
HTML;
        $html = str_replace('<div class="moon" aria-hidden="true"></div>', '<div class="moon" aria-hidden="true">'.self::icon('moon', 5).'</div>', $html)
            .($key !== '' ? '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit" async defer></script>' : '')
            .'<script src="'.$e(self::file('auth.js')).'" defer></script>'
            .self::bottom($l);

        return self::page($html);
    }
}
