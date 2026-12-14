# eggs

Not an extension. These are PHP scripts run once inside the panel that adjust the server types ("eggs") in its database. The top of each file has the exact command. Each can be run again safely, and none of them touches a server that already exists.

| Script | What it does |
|---|---|
| `stable-paper.php` | "latest" on the Paper types means the newest finished Minecraft version with a stable Paper build, not a release candidate. |
| `newest-java-first.php` | Puts the newest Java first in every Minecraft type's list, so a new server does not start on Java 8. |
| `whitelist-off.php` | New servers start with the whitelist off and online mode on. A server that already has its settings file is never changed. |
| `lighter-servers.php` | Java uses 87% of the server's memory instead of 95%, and a brand-new world starts with a shorter view distance. |
| `faster-servers.php` | Aikar's Java flags in every Minecraft type's start line, and new Paper, Purpur and Folia worlds build the land around spawn before anyone plays (Chunky). |
| `more-types.php` | Repairs three stock types that came broken: Velocity, BungeeCord and Red. Start-up scripts adapted from [pelican-eggs](https://github.com/pelican-eggs/eggs) (MIT). |
