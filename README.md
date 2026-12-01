# Self-hosted Startpage

A self-hosted browser start page inspired by start.me: tabs, translucent widget cards (bookmarks, notes, RSS, clock), locally cached favicons, Brave search and JSON/HTML import-export. Plain PHP with JSON-file storage: no database, no framework, no external resources loaded by the browser. The interface is in French.

![Screenshot](docs/screenshot.png)

## Installation

Requirements: PHP 8.0+, a web server (Apache recommended, `AllowOverride All`) and outbound Internet access for favicons/RSS. The `curl`, `mbstring`, `gd`, `xml` extensions are optional (fallbacks are built in).

```bash
git clone https://github.com/<user>/self-hosted-startpage.git
cd self-hosted-startpage

# Quick local test
php -S 127.0.0.1:8080

# Apache (Debian): copy to the web root and let PHP write data/
sudo rsync -a --exclude .git ./ /var/www/startpage/
sudo mkdir -p /var/www/startpage/data && sudo chown -R www-data:www-data /var/www/startpage/data
sudo a2enmod headers expires && sudo systemctl reload apache2
```

`data/` is created on first launch with an empty template page. Settings are in `src/config.php` (timeouts, size limits, `allow_private_fetch` for LAN favicons).

## Commands

| Command | Description |
|---|---|
| `index.php` | Start page; `?page=<slug>` opens a given tab |
| `index.php?action=<name>` / `api.php?action=<name>` | JSON API (GET reads, POST writes with CSRF token) |
| `./backup.sh [dest]` | Archives `data/` (default `/var/backups/start-me`), keeps the last 30 |
| `outils/export-depuis-startme.js` | Paste in the browser console on a start.me page to export its bookmarks as importable JSON |
| `state`, `export`, `rss`, `favicons_domains` | API reads: full state, JSON export, RSS feed, cached favicon domains |
| `page_create` / `page_update` / `page_delete` / `page_reorder` | Manage tabs |
| `page_bg_upload` / `page_bg_url` | Set a page background from a file or URL |
| `widget_create` / `widget_update` / `widget_delete` / `widget_layout` | Manage widgets and their layout |
| `link_create` / `link_update` / `link_delete` / `links_reorder` | Manage bookmark links |
| `favicon_fetch` / `favicon_refresh` / `favicons_purge` | Fetch, refresh (if >7 days old) or purge favicons |
| `import_json` / `import_bookmarks` | Import a JSON export or a browser bookmarks HTML file |
| `settings_update` / `page_visit` | Global settings, remember last opened tab |

Edit mode: hover the top-right corner and click **Edit** (or press `Esc` to leave).

## Compatibility

| OS / Device | Version | Supported |
|---|---|---|
| Linux (Apache) | PHP 8.0+ | ✅ |
| Linux (Nginx / PHP built-in server) | PHP 8.0+ | ⚠️ `.htaccess` ignored; data files stay unreadable, but `src/` is not blocked |
| Windows / macOS | PHP 8.0+ | ⚠️ App runs; `backup.sh` needs a POSIX shell |
| Shared hosting | PHP 8.0+ | ✅ |
| PHP | < 8.0 | ❌ |
| Browsers (Chrome, Firefox, Edge, Safari) | Recent (ES modules) | ✅ |
| Mobile / touch screens | Recent browsers | ✅ |

## License

MIT, see [LICENSE](LICENSE). Bundles SortableJS (MIT) and the Inter font (OFL, `assets/fonts/LICENSE-Inter.txt`).
