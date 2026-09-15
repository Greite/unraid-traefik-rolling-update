# traefik.rolling.update - Unraid plugin

## Layout
- `source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update/` - what ships: `scripts/rolling_update` (PHP CLI, all side effects), `include/rolling.php` (pure logic + self-test), `RollingUpdate.Docker.page` (JS override of Update/Update All, injected only when INCLUDE is non-empty), `RollingUpdateSettings.page`, `README.md` (Plugins-tab display name), `default.cfg`
- `docs/superpowers/specs/*.md` is the design authority; `docs/superpowers/plans/*.md` is historical
- `traefik.rolling.update.plg` is committed and read from `main` by every install; the `.txz` lives on GitHub Releases (never in git, `dist/` is ignored). Display name `Traefik Rolling Update` (plugin id stays `traefik.rolling.update`)

## Commands
- `make selftest` - pure checks (Traefik detection, eligibility, injection), local PHP, no Docker (run before every commit)
- `make deploy` - rsync to the test server RAM disk; overwrites a package install (same files, fine)
- `make build [VERSION=]` - local build to `dist/` (`scripts/build.sh`), only for inspection: never commit a txz or bump the .plg by hand
- `bash scripts/test_php_syntax.sh`, `xmllint --noout --noent traefik.rolling.update.plg`, `bash scripts/test_build.sh` - what CI runs besides `make selftest`
- `make testct` / `make testbg [LABELS=1|port HEALTH=fail PORTS=1]` - throwaway containers `RollingTest` / `RollingBG` with a simulated "update ready" (old nginx tag); `make select CT=RollingBG [HPATH=/path HCODE= HTEXT=]` checks it in the plugin cfg (and sets/clears its HTTP healthcheck); never touch other containers on the test server
- `make measure [SCHEME= PORT= HOSTHDR=]` - 60 s request loop on the server, works for any host behind Traefik (`HOSTHDR=<host> PORT=4443`); counts every non-200 as a failure, so an app that answers 301 on `/` reads as 100% failures; the real blue/green host comes from git-ignored `local.mk` (`BGHOST=`)
- `ROLLING_STDOUT=1 /usr/local/emhttp/plugins/traefik.rolling.update/scripts/rolling_update <name>` over SSH - run the script outside the UI modal
- A blank Settings page = PHP error in the `.page`: `ssh <host> tail /var/log/phplog`

## Unraid 7.3.2 gotchas (all verified on a real server)
- `DockerClient::getContainerDetails()` returns the 404 JSON body for a missing container: test `['Id']`, never `!empty()`
- `DockerUpdate::reloadUpdateStatus()` reuses the cached `local` digest: after re-tagging an image, reset it with `setUpdateStatus(repo, inspectLocalVersion(repo))`
- `connectExtraNetworks()` does not exist on 7.3.2: keep the `function_exists` guard
- `notify -x` deduplicates by event name: never use it for per-update notifications
- The Docker tab caches `updated` per container in `state/plugins/dynamix.docker.manager/docker.json`; native `removeContainer()` drops the entry, our rename does not: call `forget_webui_info($name)` after any change (`make checkbadge CT=<name>` shows what the tab will display)
- `xmlToCommand()` emits `--name=` + `escapeshellarg(name)` and interpolates ExtraParams/PostArgs raw
- `openDocker('<script> <args>')` runs any `plugins/*/scripts/<script>`; output goes to nchan channel `docker`, end with `_DONE_`
- Traefik's Docker provider skips `starting`/`unhealthy` containers (the health gate is what makes blue/green safe)
- Traefik binds a router without `.service` to the container's default service `Normalize(name)` ONLY when no `traefik.<proto>.services.*` label is declared; with one declared it binds to that one, with several it drops the router (`traefik_service()` mirrors this; a wrong service name on `.new` = router conflict = outage during the overlap)
- Post Arguments are pasted raw after the image and often name the container (`&& docker network connect mariadb <name>`): `postargs_for_new()` rewrites the name for `<name>.new`, `docker rename` then renames the endpoints
- Unraid keeps `templates-user/my-<name>.xml` after a container is removed: list containers from `getContainerDetails()['Id']`, never from templates alone
- The native `*_nchan` helpers in `rolling_update` are verbatim GPL copies of Unraid's `update_container`: keep them verbatim
- `.page` pipeline: markdown (`Label:` / `: field` -> `dl/dt/dd`) is converted BEFORE the PHP is evaluated, so PHP-generated rows must be emitted as `<dl><dt>..</dt><dd>..</dd></dl>`; the `_(...)_` translator works per line: never put `_(` and a later `)_` around PHP code on one line (blank page, `unexpected token "&"` in `/var/log/phplog`)

## Conventions
- UI/log strings, code comments and commit messages all in English
- No per-container labels: the only configuration is the Settings page - checklist (`INCLUDE`, comma-separated names -> zero-downtime update; everything else -> native update) and an optional HTTP healthcheck per checked container (`HEALTHCHECKS`, base64 JSON, overrides the image's healthcheck when a path is set). Missing Traefik `service`/`server.port` labels and healthchecks are injected on the new instance, never written to the template
- Single branch `main` (no gitflow since 2026-09-14): short-lived `feature/*` branches merged `--no-ff` into `main`; commit messages in English (conventional commits)
- Never commit or mention in commits: the test server name, personal domains, real hosts (use `local.mk`); never pass `-c user.email` - the repo's git profile signs commits

## Release
- Changelog goes under a `###next` heading in `<CHANGES>` as features land. Release = Actions -> **Release** -> Run workflow (`release.yml`): tests, `scripts/build.sh`, GitHub Release with txz+md5, then a bot commit `release: <version> [skip ci]` that bumps version/md5 and renames `###next` -> `###<version>`. Version = UTC date, letter suffix on collision (Unraid compares versions with strcmp). No manual tags
- Community Applications: template `traefik-rolling-update/traefik-rolling-update.xml` in the `Greite/unraid-templates` repo (already claimed by CA), icon = `images/traefik.rolling.update.png` served raw from `main`
- `.plg` `author` is `GreiteTurtle` and GitHub paths are `Greite/...` (same as the other plugins); the Plugins tab reads `plugins/<id>/README.md` (first bold line = display name); `scripts/make_icon.py` regenerates the icon
- raw.githubusercontent.com caches the .plg/.txz for a few minutes after a push: do not `plugin install` from the URL right away
- The test server name lives in git-ignored `local.mk` (`HOST = ...`), never in committed files
