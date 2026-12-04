<p align="center">
  <img src="https://github.com/user-attachments/assets/a07ba3fb-5b64-49fa-8ccc-fc78d3321570" alt="SIMPEDA logo" width="220">
</p>

<h1 align="center">SIMPEDA</h1>

<p align="center">
  Self-hosted server monitoring in one PHP file.<br>
  Watch many servers, see history, check services, get alerts.
</p>

Inspired by [Nezha](https://github.com/nezhahq/nezha). Data lives in [PocketBase](https://pocketbase.io).

![Dashboard](assets/dashboard.jpg)

## Features

- **Dashboard**: CPU, memory, disk, network speed, load, uptime and traffic for every server. Cards or table, search, online/offline filter.
- **History**: charts for CPU, memory, network, load and disk. Ranges: 1h, 6h, 24h, 7d.
- **Agents**: any Linux box with PHP reports in with one command. One token per server.
- **Monitors**: HTTP(S), TCP and ping checks with latency and 24h uptime.
- **Alerts**: server offline, high CPU/memory/disk, failing monitors. Sent to Discord, Telegram or a webhook, with recovery notices.
- **Status page**: optional public page. Shows only what you mark public.
- **Light and dark theme**, works on phones.

## How it works

```mermaid
flowchart LR
    subgraph servers["Your servers"]
        A1["agent<br/>php index.php agent"]
        A2["agent"]
        A3["agent"]
    end

    subgraph host["Dashboard host"]
        APP["index.php<br/>web UI + JSON API"]
        W["worker<br/>php index.php worker"]
        PB[("PocketBase<br/>servers, metrics,<br/>monitors, alerts")]
    end

    U(["You<br/>browser"])
    V(["Visitors"])
    T["Websites, ports,<br/>hosts"]
    N["Discord / Telegram /<br/>webhook"]

    A1 & A2 & A3 -- "metrics every 5s<br/>(token, HTTPS)" --> APP
    APP <--> PB
    U -- "login" --> APP
    V -. "/status (opt-in)" .-> APP
    W <--> PB
    W -- "HTTP / TCP / ping" --> T
    W -- "offline, high load,<br/>monitor down, recovered" --> N
```

- Agents push metrics. The dashboard stores one sample per minute and keeps the latest values live.
- The worker runs the monitors, checks alert rules and deletes old data.
- PocketBase is only reached by the app, never by browsers or agents.

## Screenshots

| Server detail | Monitors |
| --- | --- |
| ![Server detail](assets/server.jpg) | ![Monitors](assets/monitors.jpg) |

| Public status page | On a phone |
| --- | --- |
| ![Status page](assets/status.jpg) | <img src="assets/mobile.jpg" width="260" alt="Mobile"> |

## Quick start

You need Linux, PHP 8.2+ with `curl`, and `unzip`.

```bash
php build.php build            # or download index.php from a release
cd build
php index.php install          # asks for an email and a hidden password
php -S 0.0.0.0:8000 index.php  # dev server (use PHP-FPM in production)
php index.php worker           # in a second terminal: monitors and alerts
```

Open `http://localhost:8000` and sign in with the account you just created.

`install` downloads PocketBase (checksum verified), creates your admin account, the database and a service account. There is no web installer, so nobody can claim a fresh instance from the browser.

## Add a server

1. **Settings → Add server**, enter a name.
2. Copy the command shown (the token appears once) and run it as root on that server:

```bash
curl -fsSL https://dash.example.com/install/agent.sh | sudo bash -s -- --token spk_...
```

The script installs PHP if it is missing, downloads the agent, tests the token with one report, and starts a systemd service. The agent is one small file. It does **not** download or run a database: all data is stored in the dashboard's PocketBase.

Read the script first with `curl -fsSL https://dash.example.com/install/agent.sh | less`.

| Option | Meaning |
| --- | --- |
| `--token TOKEN` | Server token (or set `SIMPEDA_AGENT_TOKEN`) |
| `--url URL` | Dashboard address (default: the one you downloaded the script from) |
| `--interval N` | Seconds between reports (default 5) |
| `--insecure` | Allow a plain `http://` dashboard. Without it the installer requires `https://`, because the token is sent in clear text over http |
| `--no-service` | Install and test only, no systemd service |
| `--update` | Download the latest agent and restart the service |
| `--uninstall` | Remove the service and files |

No systemd or no root? Run the agent by hand instead:

```bash
curl -fsSL https://dash.example.com/download/agent -o simpeda.php
php simpeda.php agent --url=https://dash.example.com --token=spk_...   # add --once to test
```

To watch the dashboard host itself, add it like any other server.

## Usage

### Pages

| Page | What it does |
| --- | --- |
| `/dashboard` | All servers, live. |
| `/server?id=…` | One server: live numbers, charts, host info. |
| `/monitors` | Add, pause, edit and chart monitors. |
| `/settings` | Servers and tokens, public page, alert limits, notifications, recent alerts. |
| `/status` | Public page (off until you enable it). |

### Commands

| Command | Purpose |
| --- | --- |
| `php index.php install` | Create the admin, set up PocketBase. |
| `php index.php migrate` | Apply schema changes after an upgrade. |
| `php index.php worker` | Run monitors, send alerts, delete old data. Keep it running. |
| `php index.php agent --url=… --token=…` | Report this machine to a dashboard. `--interval=5`, `--once`. |

### Alerts

Set limits in **Settings → Alert thresholds** and a channel in **Notifications** (Discord webhook, Telegram bot, or a generic JSON webhook). Use **Send test** to check it. Alerts are sent by the worker, so it must be running. Each alert is sent once and followed by a recovery message.

### Public status page

Enable it in Settings, then mark servers and monitors as **public**. The page shows name, status, CPU, memory, disk, network and uptime. It never shows IPs, hostnames, processes or logs.

### API

JSON under `/api/*`. Sign in first and send `X-CSRF-Token` (from `GET /api/session`) on writes. Agents use `POST /api/agent/report` with their token. `GET /api/public` is open when the status page is on.

## Configuration

Set as environment variables.

| Variable | Default | Purpose |
| --- | --- | --- |
| `SIMPEDA_PB_DIR` | `pocketbase` | Folder with PocketBase, its data and service credentials |
| `SIMPEDA_RETENTION_DAYS` | `7` | Days of history kept (1 to 90) |
| `SIMPEDA_PB_PORT` | `8090` | Port PocketBase listens on (127.0.0.1). Change it if 8090 is taken |
| `SIMPEDA_POCKETBASE_URL` | `http://127.0.0.1:<port>` | PocketBase address, if it runs elsewhere |
| `SIMPEDA_STATUS_CACHE_TTL` | `10` | Seconds the public status page is cached (0 turns it off) |
| `SIMPEDA_LOGIN_MAX` | `5` | Failed logins per client address before it is blocked (per account: 4x) |
| `SIMPEDA_LOGIN_WINDOW` | `900` | Seconds a failed login counts, and the block lasts |
| `SIMPEDA_VERIFY_INTERVAL` | `300` | Seconds a login is trusted before PocketBase re-checks it |
| `SIMPEDA_AGENT_TOKEN` | – | Agent token, instead of `--token` |
| `SIMPEDA_URL` | – | Dashboard address for the agent, instead of `--url` |
| `SIMPEDA_INTERVAL` | `5` | Agent report interval, instead of `--interval` |
| `SIMPEDA_VERSION` | `git describe` | Version shown in the UI (build time) |

## Production notes

- Serve `index.php` with PHP-FPM behind nginx or Apache, over HTTPS. Route every request to `index.php`.
- **Block the `pocketbase/` folder** (it holds the database and credentials) or move it with `SIMPEDA_PB_DIR`:

  ```nginx
  location ^~ /pocketbase/ { deny all; }
  location / { try_files $uri /index.php$is_args$args; }
  ```

- Run the worker as a service:

  ```ini
  # /etc/systemd/system/simpeda-worker.service
  [Service]
  WorkingDirectory=/var/www/simpeda
  ExecStart=/usr/bin/php index.php worker
  Restart=always
  [Install]
  WantedBy=multi-user.target
  ```

- After upgrading, run `php index.php migrate` and restart the worker.
- PocketBase's `superuser create` takes the password as an argument, so it is visible in the process list for a few seconds during install.

## Security

Admin login is checked against PocketBase. Failed logins are rate limited (5 per address and 15 minutes by default; behind a reverse proxy pass the real client address as `REMOTE_ADDR`). Forms and API writes need a CSRF token. A strict Content-Security-Policy is sent. Agent tokens are stored as SHA-256 hashes. Use HTTPS so agent tokens are never sent in clear text.

## Development

```bash
composer install     # PHPStan only
composer check       # lint, PHPStan, build, smoke tests
composer test:e2e    # real PocketBase, needs network, ports 18000/18090/18099, ~2 min
php build.php serve 8000   # build, watch, serve
```

`src/` is concatenated into `build/index.php`. `src/api.php` runs first, so other files must only declare functions and classes.

- `tests/smoke.sh`: quick auth checks against a stub PocketBase.
- `tests/e2e.sh`: install, agents, history, monitors, worker, alerts, status page, CSP.

CI (`.github/workflows/ci.yml`) runs lint on PHP 8.2 to 8.5, PHPStan, build, smoke and e2e. A `v*` tag builds a draft release with a SHA-256 checksum and a provenance attestation (`gh attestation verify index.php --repo Zxce3/simpeda`). Actions are pinned by SHA and updated by Dependabot.

## Layout

```
src/api.php        routing, CLI, PocketBase install
src/lib/           agent, worker, JSON API, store, schema, auth, UI css/js
src/components/    page layout
src/pages/         pages
build.php          build script
tests/             smoke and e2e tests
assets/            README screenshots
```

## License

MIT. See [LICENSE](LICENSE).
