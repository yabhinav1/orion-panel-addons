<?php

// Orion Discord Join: a member who links Discord on their Account page is also added to the
// Annie support server. Discord shows them "Join servers for you" on its permission screen
// first, so nobody is added without agreeing.
//
// How it works: Discord lets an app add a person to a server when (1) the person allowed it
// (the "guilds.join" permission, asked only while linking, never at a normal Discord login)
// and (2) the app's own bot is a member of that server with the "Create Invite" permission.
// Our app is the Discord application "Orion" (the same one the panel's Discord login uses).
//
// Settings: /srv/pterodactyl/var/orion-discord.json (inside the panel: /app/var/...)
//   { "bot_token": "the Orion app's bot token", "guild_id": "the support server's id" }
// No file, or an empty token: this add-on does nothing and linking works as before.

//
// Since 1.1 the same class also makes "Create account with Discord / Google" work (see its
// header), so it is always put in place; the support-server part alone needs the settings file.

require_once __DIR__.'/../OrionDiscordJoin.php';

app()->bind(\App\Http\Controllers\Auth\SocialLoginController::class, OrionDiscordJoinController::class);
