# Virtual Office

A shared 3D office for your team's Claude Code sessions. Every session on every Mac becomes a little
developer at a desk. Busy ones type, finished ones head to the break room, and ones waiting for a person
put their hand up. Anyone on the team can see who's working, who's stuck and whose agent needs an
answer, without having to ask.

![The office: people at their desks with their Claude Code agents, the meeting room and the break room](docs/screenshots/office-3d.jpg)

Works with [Claude Code](https://claude.com/claude-code). Not made by, affiliated with or endorsed by
Anthropic.

## What you get

- **The office** in the browser, in 3D or as a plain 2D list. Each person has a desk and each Claude Code
  session is a little developer, coloured by its state. Subagents gather round their lead in the meeting
  room.
- **"Needs you"** counts in the header, plus optional browser notifications when one of *your* agents is
  waiting on you. Press N to jump to the next one.
- **A whiteboard** showing what everyone is working on and what got finished today.
- **Token history**: each person's tokens per day, kept for good, on a History page (7 days to all time),
  and a weekly leaderboard on the office wall that admins can switch off. Reinstalling the helper brings
  in about the last month from your Mac.
- **Usage**: each person's tokens today, plus Claude plan usage (5-hour and weekly) if Claude Code
  reports it.
- **Teams, admins and invites**, with two-factor authentication required for everyone.
- **Office music**: share a Spotify Jam link, and optionally show what's playing on the jukebox.

## How it works

There are two parts:

1. **The hub** is a small Laravel app you run yourself: one Docker container plus a scheduler. It holds
   your team's accounts and draws the office.
2. **The Mac helper** is a small Python script (standard library only) that runs in the background on
   each person's Mac. It reads Claude Code's local session files and reports each session's state to your
   hub every few seconds.

### What the helper sends

- Each Claude Code session's title, its state (working, waiting, blocked or done), when it started and
  how many subagents it is running.
- The name of the project folder each session runs in, without its full path.
- Daily token counts (input, output and cache) and your Claude plan usage percentages, if Claude Code
  reports them. On first run it also sends the daily counts for about the last month.
- A one-way scrambled identifier of your Mac, so its history isn't counted twice after a rename or
  reinstall.
- The name of your Mac.

It never sends your code, file contents, prompts, Claude's replies or full file paths, and it only talks
to your own hub. It also serves a page on `http://localhost:7777` so the office can open or stop a
session on your own Mac. That page refuses requests from anywhere other than your Mac and your hub.

## Run the hub

You need a machine with Docker that your team can reach. That can be a small cloud server, a spare Mac
or Linux box in the office, or anything in between.

```bash
git clone https://github.com/cyberstorm305/virtual-office.git
cd virtual-office
cp office.env.example office.env    # then set APP_URL (and anything else you want)
docker compose up -d
docker compose exec app php artisan office:make-admin
```

Open your `APP_URL` (<http://localhost:8080> by default), sign in as the admin you just created and set
up two-factor authentication. Then invite your team from **People**.

Your data lives in two Docker volumes. `storage` holds the SQLite database and the app key; back it up.
`caddy` holds HTTPS certificates.

### HTTPS

The helper and browser notifications work best over HTTPS. Choose one of these:

- **Let the hub do it.** Point a domain at the machine. In `office.env`, set
  `SERVER_NAME=office.example.com` and `APP_URL=https://office.example.com`. Then publish ports 80 and 443
  with `HTTP_PORT=80 HTTPS_PORT=443 docker compose up -d`. Caddy gets and renews the certificate itself.
- **Use your own proxy**, such as nginx, Traefik or Cloudflare Tunnel. Keep `SERVER_NAME=":80"` and point
  the proxy at port 8080. Set `APP_URL` to the public https address and `TRUSTED_PROXIES` to the proxy's
  address (for example `TRUSTED_PROXIES=127.0.0.1`, or the Docker network's range such as `172.16.0.0/12`).
  Publish port 8080 on the loopback address only, with `HTTP_PORT=127.0.0.1:8080 docker compose up -d`, so
  nobody can skip the proxy and send their own `X-Forwarded-For` header past the sign-in rate limits. Only
  use `TRUSTED_PROXIES=*` when port 8080 is reachable from the proxy and nothing else. The hub refuses request
  bodies over 1 MB; give your proxy the same limit (nginx: `client_max_body_size 1m;`).
- **Stay on plain HTTP** on a trusted local network, for trying the office out. The Mac helper needs an
  `https://` address (or `http://localhost`), so its installer refuses a plain-http office on the network.

Set `APP_URL` before anyone connects a Mac, because each helper download is given that address.

### Email

Email is optional. Without it, invitation and password-reset links are shown to the admin to pass on.
To send them by email, set the `MAIL_*` settings and `OFFICE_MAIL_ENABLED=true` in `office.env`. Then
check it works with `docker compose exec app php artisan office:mail-test`.

### MySQL or MariaDB

SQLite is fine for a team. To use MySQL or MariaDB instead, set the `DB_*` settings in `office.env`.

### Updating

```bash
git pull
docker compose up -d --build
```

The database is migrated when the hub starts.

## Connect a Mac

Each person signs in, opens **My Macs**, chooses **Connect another Mac** and downloads the helper. Then
they unzip it, open Terminal in that folder and run:

```bash
bash install.sh
```

When it asks, they paste the pairing code shown on the page. The helper needs macOS, `python3` (the Xcode
command line tools are enough) and Claude Code. It starts at login. Downloading and installing it again
updates it.

## Development

```bash
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate
php artisan serve
```

- `.env.example` ships with the safe production defaults `APP_ENV=production` and `APP_DEBUG=false`.
  For development, set `APP_ENV=local` and `APP_DEBUG=true` in your `.env` (the demo seeder and
  `/demo-login` below need `local`). Never run a reachable hub with those two settings.
- Run `php artisan db:seed --class=DemoOfficeSeeder` to fill a demo office, then sign in at `/demo-login`.
  Both only work in the local environment.
- To run the tests:
  - PHP: `php artisan test`
  - office JavaScript: `node --test tests/js/*.mjs`
  - helper: `cd helper && python3 -m unittest discover -s tests`, then `bash tests/test_install.sh`
- The office is plain ES modules in `public/js/office/`, with Three.js vendored in `public/vendor/`, so
  there's no build step.
- Pages load the Poppins font from Google Fonts.

## Licence

MIT. See [LICENSE](LICENSE). Three.js (vendored) is MIT licensed by the Three.js authors.
