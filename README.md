# atwx/silverstripe-nginx-cache

Full page caching for Silverstripe 6 with nginx's `fastcgi_cache`, where the app decides what may be
cached and what has to be refreshed.

- Front-end pages are marked `publicCache()`. The framework's own rules still apply: forms with a
  security token, session data, errors, redirects and a controller's own private `Cache-Control`
  make a response uncacheable. Only responses that are still public get `X-Accel-Expires:
  <NGINX_CACHE_TTL>`; nginx stores nothing else and never a response with `Set-Cookie`.
- Publishing, unpublishing or archiving (and writing the unversioned classes in
  `purge_on_write`) appends the URLs to refresh to a trigger file. A root service on the server
  refreshes them in place: visitors keep getting the old copy until the new one is stored.
- After a deploy the cache is emptied once the new release is live, then warmed from the sitemap.

The server side (nginx snippets, the `nginx-cache-purge` script and its systemd units) is in
[`server/`](server/), see [Server](#server).

## Setup

```
composer require atwx/silverstripe-nginx-cache
```

`.env`:

```
NGINX_CACHE_TTL=300                                        # seconds a page counts as fresh
NGINX_CACHE_PURGE_FILE=/var/lib/nginx-cache-purge/<site>   # trigger file the server watches
```

Without these the module does nothing. End of the deploy script:

```
php vendor/bin/sake tasks:nginx-cache-deploy
```

On Fluent sites the module switches off the `FluentLocale` cookie (`persist_cookie: false`), which
Fluent would otherwise set on every response.

## Configuration

```yaml
Atwx\NginxCache\NginxCache:
  # "all": every publish refreshes all sitemap URLs (fine for a few hundred URLs).
  # "page": only the published page in all locales, plus what updateNginxCacheUrls adds.
  publish_scope: all
  # Unversioned classes shown on the site: writing or deleting one refreshes like a publish.
  purge_on_write:
    - App\Models\TeamMember
```

Extensions name further URLs to refresh:

- `updateNginxCacheUrls(array &$urls)` on the published record, e.g. a JSON endpoint that shows it.
  With `publish_scope: page`, a record without any URL (an element, a file) refreshes everything.
- `updateNginxCacheDeployUrls(array &$urls)` on `DeployTask`: warmed first after a deploy.

Code can queue refreshes itself, e.g. after an import:

```php
NginxCache::singleton()->refresh('/products/cameradata', '/de/products/cameradata');
NginxCache::singleton()->refreshAll();
```

## Trigger file format

One entry per line, appended under `flock`:

| Line | Meaning |
|---|---|
| `https://host/path` | refresh this URL; dropped from the cache when no longer cacheable |
| `all` | refresh every sitemap URL in place, drop all other entries |
| `deploy <release dir>` | wait until the release is live, empty the cache, warm the sitemap |

Anything else (e.g. `date > file`) counts as `all`.

## Server

Needs nginx with PHP over FastCGI, systemd, bash, curl and flock. Files in [`server/`](server/);
`{{site}}` is the site's main domain, `{{zone}}` a cache zone name unique on the server
(e.g. `nc_example_org`). As root:

1. Once per server:
   - `nginx/nginx-cache.conf` → `/etc/nginx/conf.d/nginx-cache.conf` (http level)
   - `nginx-cache-purge` → `/usr/local/sbin/nginx-cache-purge`, mode 755
   - `systemd/nginx-cache-purge@.path` and `@.service` → `/etc/systemd/system/`, `systemctl daemon-reload`
   - `install -d -m 755 /var/lib/nginx-cache-purge /var/cache/nginx/fastcgi`
2. Per site:
   - `nginx/site-http.conf` at http level and `nginx/site-server.conf` inside the site's server block
     (on ploi: `/etc/nginx/ploi/<site>/before/` and `/etc/nginx/ploi/<site>/server/`), placeholders
     replaced
   - the trigger file, owned by the user PHP runs as:
     `install -m 644 -o <user> -g <user> /dev/null /var/lib/nginx-cache-purge/<site>`
   - `systemctl enable --now nginx-cache-purge@<site>.path`
   - `nginx -t && systemctl reload nginx`
3. `NGINX_CACHE_TTL` and `NGINX_CACHE_PURGE_FILE` in the site's `.env`, the deploy task at the end of
   its deploy script.

Check with the `X-Cache-Status` response header (`MISS`, `HIT`, `BYPASS`, `STALE`, `UPDATING`); the
refresh runs log to `journalctl -t nginx-cache-purge`.

After a `deploy` entry the script waits until the release is live, assuming zero-downtime deploys
with `/home/<trigger file owner>/<site>` as the symlink to the current release (ploi). Without that
path it empties and warms right away.
