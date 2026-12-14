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

The server side (nginx snippets, the `nginx-cache-purge` script and its systemd units) lives in
atwx/hosting-automation (`bin/nginx-cache-enable <site>`).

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
