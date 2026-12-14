# subdomains

A name instead of numbers for a Minecraft server.

The server's owner picks a name on a "Subdomain" page, like `myserver.example.org`, and players join without typing a port. The add-on makes the DNS entries through the Cloudflare API and takes them out again when the name changes or the server is deleted.

- Several shared domains can be offered. A name can be used once only, whichever domain.
- A member can use a domain they own instead; the page shows the entries to add and checks them.
- One-click Bedrock: sets up Geyser on a second port so phone and console players can join.
- Blocked names and look-alikes of big names are refused (`backend/settings.php`).
- Optional: route a domain through TCPShield with mc-router, with an automatic switch back to direct entries when TCPShield stops answering.

Needs `orion-subdomains.json` in the panel's `var` folder. The top of `backend/OrionSubdomains.php` has a full example.
