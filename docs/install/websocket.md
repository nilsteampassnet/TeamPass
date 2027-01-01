<!-- docs/install/websocket.md -->


## WebSocket Server

TeamPass includes an optional WebSocket server that provides real-time notifications to connected users. When enabled, users receive instant updates when items, folders, or Knowledge Base articles are created, modified or deleted by other users, without needing to refresh the page.

> :bulb: **Note:** The WebSocket feature is optional. TeamPass works perfectly without it. Enable it only if you need real-time collaboration features.

## Real-time features

The WebSocket server currently supports:

| Area | Real-time behavior |
|------|--------------------|
| **Items** | Item and folder refresh events, edition lock indicators, and consultation presence |
| **Knowledge Base** | Article refresh events, edition lock indicators, lock release notifications, and consultation presence |

Edition locks are still enforced by the server-side HTTP endpoints and database tables. WebSocket only broadcasts the state changes so connected clients can update their UI immediately.


## 1. Prerequisites

### PHP extensions

The WebSocket server requires two additional PHP extensions:

* `pcntl`
* `posix`

These are **CLI-only extensions** (not available in Apache/FPM). You must check them from the command line:

```
php -m | grep -E "(pcntl|posix)"
```

If missing, install them (Debian/Ubuntu example):

```
sudo apt install php8.2-pcntl php8.2-posix
```

> :bulb: **Note:** Adapt the PHP version number to your environment.

### Web server modules

The WebSocket server binds to `127.0.0.1:8080` (local only). Your web server must proxy the `/ws` route to it.

**Apache** - enable the required modules:

```
sudo a2enmod proxy proxy_wstunnel rewrite
sudo systemctl restart apache2
```

**Nginx** - no extra module is needed (proxy support is built-in).


## 2. Reverse Proxy Configuration

### Apache

Add the following to your VirtualHost block (typically in your SSL vhost):

```apache
<VirtualHost *:443>
    # ... existing SSL configuration ...

    RewriteEngine On
    RewriteCond %{HTTP:Upgrade} websocket [NC]
    RewriteCond %{HTTP:Connection} upgrade [NC]
    RewriteRule ^/ws/?(.*)$ ws://127.0.0.1:8080/$1 [P,L]

    ProxyPass /ws/ ws://127.0.0.1:8080/
    ProxyPassReverse /ws/ ws://127.0.0.1:8080/
</VirtualHost>
```

Restart Apache:

```
sudo systemctl restart apache2
```

### Nginx

Add a `location` block inside your `server` block:

```nginx
location /ws {
    proxy_pass http://127.0.0.1:8080;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host $host;
    proxy_read_timeout 86400;
}
```

Reload Nginx:

```
sudo systemctl reload nginx
```


## 3. Enable WebSocket in TeamPass

1. Log in as Admin
2. Go to **Administration > Settings**
3. Locate the **WebSocket** section
4. Set **Enable WebSocket** to On
5. Adjust **Host** and **Port** if needed (defaults: `127.0.0.1` / `8080`)
6. Save settings


## 4. Start the Server

### Option A: Systemd service (recommended)

Install the service file:

```
sudo cp /path/to/teampass/app/websocket/config/teampass-websocket.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable teampass-websocket
sudo systemctl start teampass-websocket
```

> :bulb: **Note:** If your TeamPass installation path differs from `/var/www/html/TeamPass`, edit the service file and update `WorkingDirectory` and `ExecStart` before enabling it.

Check status:

```
sudo systemctl status teampass-websocket
```

### Option B: Manual start

```
sudo -u www-data php /path/to/teampass/app/websocket/bin/server.php
```

Press `Ctrl+C` to stop.

### Option C: From the admin panel

Go to **Administration > Dashboard**. The health check section shows the WebSocket status with a Start/Stop button.

When the daemon is a systemd service (option A), this button calls `sudo systemctl start|stop teampass-websocket`, which the web server account may not run by default. To allow it, add a rule limited to these two commands, and nothing else, with `sudo visudo -f /etc/sudoers.d/teampass-websocket`:

```
www-data ALL=(root) NOPASSWD: /usr/bin/systemctl start teampass-websocket, /usr/bin/systemctl stop teampass-websocket
```

Replace `www-data` with the account your web server or PHP-FPM runs as, and check the path with `command -v systemctl` (`/bin/systemctl` on some distributions). Do not grant `ALL` commands, and do not use a wildcard after `systemctl`: the rule must name the two actions and the service exactly. Without this rule the button reports that the service is managed by systemd, and nothing is started or stopped; use `sudo systemctl` from a shell instead, which is the safer choice when you do not need the button.


## 5. Verify the Installation

API clients that support custom headers can send `Authorization: Bearer <JWT>` over WSS on the upgrade request. Forward this header to the daemon and exclude it from logs. The legacy query parameter remains supported, but URLs can appear in access logs.

A non-empty `?token=` takes precedence over the Authorization header, so an SSO proxy can add its own Bearer credential without interrupting browser connections. If the query token is absent or empty, an invalid or duplicate Bearer header fails authentication without falling back to a session cookie. Other schemes, such as Basic authentication at a reverse proxy, leave browser authentication unchanged.

The daemon keeps running the code it was started with: restart it after every TeamPass upgrade (`sudo systemctl restart teampass-websocket.service`).

After upgrading both the web application and daemon, reload open TeamPass pages so they receive current WebSocket credentials. Reconnect credentials are tied to the HTTP login that issued them, and REST JWT connections use the API login's expiry and revocation rules.

### Check the server is listening

```
ss -tlnp | grep 8080
```

You should see a `LISTEN` entry on `127.0.0.1:8080`.

### Check the reverse proxy

```
curl -i -N \
  -H "Connection: Upgrade" \
  -H "Upgrade: websocket" \
  -H "Sec-WebSocket-Version: 13" \
  -H "Sec-WebSocket-Key: $(openssl rand -base64 16)" \
  https://your-teampass-host/ws
```

Expected response: `HTTP/1.1 101 Switching Protocols`.

### Check the admin dashboard

Go to **Administration > Dashboard**. The WebSocket status badge should be green with "Running".


## 6. Logs and Troubleshooting

### Log files

Application log:

```
tail -f /path/to/teampass/app/websocket/logs/websocket.log
```

The service user must be able to create and append this file. On Debian/Ubuntu with the bundled systemd unit, the service and PHP-FPM normally both run as `www-data`:

```
sudo chown -R www-data:www-data /path/to/teampass/app/websocket/logs
sudo find /path/to/teampass/app/websocket/logs -type d -exec chmod 0750 {} \;
sudo find /path/to/teampass/app/websocket/logs -type f -exec chmod 0640 {} \;
```

If you changed `User=` in the systemd unit so the daemon no longer runs as the web server user, do **not** apply the commands above as-is: they would leave the daemon unable to write its own log. Give both accounts a shared group instead:

```
sudo groupadd -f teampass
sudo usermod -aG teampass www-data
sudo usermod -aG teampass <daemon_user>
sudo chown -R <daemon_user>:teampass /path/to/teampass/app/websocket/logs
sudo chmod 2770 /path/to/teampass/app/websocket/logs
sudo chmod 0660 /path/to/teampass/app/websocket/logs/websocket.log
```

The **Utilities > System Health > Logs** page displays the recent WebSocket entries and reports when the runtime user cannot read the file or write to the log directory. The remediation commands it suggests assume the daemon and PHP share the same user, and say so.

Systemd journal:

```
journalctl -u teampass-websocket -f
```

### Common issues

| Problem | Cause | Solution |
|---------|-------|----------|
| Port 8080 already in use | Another service uses the port | Change the port in **Settings** and in `app/websocket/config/websocket.php` |
| 502 Bad Gateway on `/ws` | WebSocket server is not running | Start the server (see section 4) |
| Connection refused in browser console | Reverse proxy not configured | Configure Apache or Nginx (see section 2) |
| Server starts but stops immediately | Missing PHP extension | Install `pcntl` and `posix` (see section 1) |

### Advanced configuration

The file `app/websocket/config/websocket.php` contains advanced options:

| Parameter | Default | Description |
|-----------|---------|-------------|
| `poll_interval_ms` | `200` | Database polling interval in milliseconds |
| `max_connections_per_user` | `5` | Maximum simultaneous connections per user |
| `rate_limit_messages` | `10` | Maximum client messages per second |
| `ping_interval_sec` | `30` | Heartbeat interval in seconds |
| `pong_timeout_sec` | `60` | Connection timeout if no heartbeat response |
| `log_level` | `info` | Log verbosity: `debug`, `info`, `warning`, `error` |
| `event_retention_hours` | `24` | How long processed events are kept in database |
