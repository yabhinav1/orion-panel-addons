# discord-join

Two additions to the panel's Discord and Google login.

1. A member who connects Discord on their Account page is also added to your support server. Discord asks them to allow it first.
2. "Create account with Discord / Google": a visitor who pressed one of those buttons on the sign-up page gets an account made from their confirmed email, already connected and logged in.

What it will not do:

- It never makes an account from an unconfirmed email, or from a throwaway mailbox service.
- It never connects an existing account because the email matches. The owner of that account logs in with their password and connects it themselves.
- The same limits as the sign-up form apply.

Needs `orion-discord.json` (`bot_token`, `guild_id`) in the panel's `var` folder for the support-server part. Without it that part does nothing.
