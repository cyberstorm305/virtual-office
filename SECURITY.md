# Security

Please report security problems privately, not in a public issue. Use GitHub's
**Report a vulnerability** button on this repository (Security → Advisories). Include what you found,
how to reproduce it and what an attacker could do with it.

We'll reply as soon as we can and credit you in the fix unless you'd rather not be named.

## Design notes

- Everyone signs in with a password and two-factor authentication. Admins can reset a member's 2FA or
  password; only the office owner can reset another admin's, and nobody can reset the owner's from there.
- Each Mac gets its own token, which can only report sessions. Revoke it from **My Macs** or **People**.
- The helper never sends code, file contents, prompts, replies or full paths (see README.md).
- The helper's local page on port 7777 only answers your hub's origin and localhost. It asks you to
  confirm before it stops a session for the hub; opening one in Terminal (`claude attach`) does not ask.
- Names and session titles are always drawn as text, never as HTML.
