# mail

Sends the panel's mail over one SMTP provider, with a second one as backup.

The backup is used when the main one refuses or cannot be reached. It is also used at once when the main sending domain is no longer yours (its name servers changed), so mail keeps working if a domain is lost.

Needs `annie-mail.json` in the panel's `var` folder with two routes, `main` and `backup`. Without it the panel keeps its normal mail setting.
