# signup

Email-confirmed sign-up for the panel.

The panel's own registration makes an account at once. With this add-on an account is only made after the person presses the link mailed to them, so nobody can make accounts with addresses they do not own.

- The link works for 60 minutes (a setting).
- Limits against junk: sign-ups per connection per hour, minutes between two mails to the same mailbox, and all sign-up mails per day.
- A list of throwaway mailbox services is refused.
- The panel's own robot check (captcha) and request limit stay in front of it.

Settings: `backend/settings.php`. Install again after a change.
