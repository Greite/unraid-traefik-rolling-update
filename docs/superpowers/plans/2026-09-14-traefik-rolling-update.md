# Traefik-only Rolling Update Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Turn `traefik.rolling.update` into a Traefik-only zero-downtime updater: the user checks containers in Settings, the plugin injects the missing Traefik labels and healthcheck itself, everything unchecked stays on Unraid's native Update.

**Architecture:** Strip the existing PHP CLI (`scripts/rolling_update`) down to the blue/green path plus the native fallback, invert the Settings list from `EXCLUDE` to `INCLUDE`, and add three pure functions in `include/rolling.php` (Traefik detection, eligibility, label/healthcheck injection) shared by the script and the Settings page. The Docker page override only intercepts checked containers and hands everything else to the original native JS functions.

**Tech Stack:** PHP 8 (Unraid 7.3.2 webgui, `DockerClient.php`), jQuery/swal from the native Docker page, GNU make + ssh/rsync for the test server, Traefik 3 Docker provider.

**Spec:** `docs/superpowers/specs/2026-09-14-traefik-rolling-update-design.md` (v1 facts in `docs/superpowers/specs/2026-08-28-traefik-rolling-update-v1-design.md` §2, §4bis stay valid).

## Global Constraints

- Plugin id stays `traefik.rolling.update`; display name becomes `Docker Rolling Update for Traefik` (README first bold line).
- UI strings, code comments and commit messages in English; conventional commits; work on `feature/traefik-only` (already created from `develop`).
- Never commit the test server name, personal domains or real hosts; they live in git-ignored `local.mk`.
- `make selftest` must pass before every commit (`php $(SRC)/include/rolling.php`).
- The five `*_nchan` helpers in `scripts/rolling_update` are verbatim GPL copies of Unraid's `update_container`: do not touch them.
- Unraid 7.3.2 gotchas (CLAUDE.md): test `['Id']` on `getContainerDetails()`, keep the `function_exists('connectExtraNetworks')` guard, call `forget_webui_info($name)` after any container change, never use `notify -x`.
- `make build` must be run and `archive/` + `traefik.rolling.update.plg` committed after ANY change under `source/` (last task).
- Config keys after this work: `INCLUDE`, `TIMEOUT`, `NOTIFY`, `NOTIFY_WARNING`, `NOTIFY_ERROR`. `ENABLED`, `GRACE`, `EXCLUDE` are gone (ignored if present in an old `.cfg`).
- Paths below: `SRC = source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update`.

---

## File map

| File | Responsibility after this plan |
|---|---|
| `SRC/include/rolling.php` | Pure functions + self-test: `template_info`, `extra_has_health`, `notify_wanted` (kept); `traefik_normalize`, `traefik_routers`, `traefik_managed`, `exposed_ports`, `traefik_port`, `traefik_eligible`, `traefik_inject`, `rolling_included` (new); `resolve_probe`, `traefik_missing`, `check_bluegreen`, `rolling_excluded` (deleted) |
| `SRC/scripts/rolling_update` | PHP CLI: pull, eligibility, blue/green with injected options, native fallback, rollback, summary. Safe mode deleted |
| `SRC/RollingUpdateSettings.page` | Detected Traefik containers (checkable / greyed with reasons), `TIMEOUT`, 3 `NOTIFY*` |
| `SRC/RollingUpdate.Docker.page` | JS override injected only when `INCLUDE` is non-empty; unchecked containers go to the saved native functions |
| `SRC/default.cfg`, `SRC/README.md` | New keys, new description |
| `tests/templates/my-RollingBG.xml`, `Makefile` | Test container without service/port labels and without healthcheck by default; `LABELS=1`, `HEALTH=fail`, `PORTS=1` variants; `make select CT=` |
| `CLAUDE.md` | Commands and conventions updated |

---

### Task 1: Pure functions and self-test (`rolling.php`)

**Files:**
- Modify: `SRC/include/rolling.php` (whole file: replace the four deleted functions, add the new ones, rewrite the self-test)
- Test: same file (`php SRC/include/rolling.php` runs `rolling_selftest()`)

**Interfaces:**
- Consumes: `template_info(string $xml): array` (kept as is: keys `network, myip, extra, tailscale, ports, labels`), `extra_has_health(string): bool`, `notify_wanted(string, array): bool`.
- Produces (used by Tasks 2 and 3):
  - `traefik_normalize(string $name): string`
  - `traefik_routers(array $labels): array` → `['http/a' => ['proto'=>'http','name'=>'a','service'=>'']]`
  - `traefik_managed(array $labels): bool`
  - `exposed_ports(?array $exposedPorts): ?array` → `['80','443']` from a Docker `Config.ExposedPorts` map, `null` in → `null` out
  - `traefik_port(array $labels, string $name, ?array $exposedPorts): ?string`
  - `traefik_eligible(array $info, string $name, ?array $exposedPorts): array` (list of blocking reasons, empty = eligible)
  - `traefik_inject(array $labels, string $name, array $exposedPorts, bool $hasHealth): array` (list of shell-escaped `docker run` options)
  - `rolling_included(string $name, array $cfg): bool`

- [ ] **Step 1: Replace the self-test with the new one (failing first)**

Replace everything from `function rolling_selftest(): bool {` to the end of the file with:

```php
function rolling_selftest(): bool {
  $fails = 0; $n = 0;
  $t = function (bool $cond, string $msg) use (&$fails, &$n) { $n++; if (!$cond) { $fails++; fwrite(STDERR, "FAIL: $msg\n"); } };

  $xml = <<<'XML'
<?xml version="1.0"?>
<Container version="2">
  <Name>Demo</Name>
  <Repository>nginx:stable-alpine</Repository>
  <Network>frontend</Network>
  <MyIP/>
  <ExtraParams>--health-cmd="wget -qO- http://127.0.0.1/ || exit 1" --health-interval=5s</ExtraParams>
  <TailscaleEnabled>false</TailscaleEnabled>
  <Config Name="HTTP" Target="80" Default="8080" Mode="tcp" Type="Port" Display="always" Required="false" Mask="false">8080</Config>
  <Config Name="enable" Target="traefik.enable" Default="true" Mode="" Type="Label" Display="always" Required="false" Mask="false"></Config>
  <Config Name="rule" Target="traefik.http.routers.demo.rule" Default="" Mode="" Type="Label" Display="always" Required="false" Mask="false">Host(`demo.test`)</Config>
</Container>
XML;
  // --- template_info (unchanged) ---
  $i = template_info($xml);
  $t($i['network'] === 'frontend', 'network');
  $t($i['myip'] === '', 'myip empty');
  $t($i['ports'] === 1, 'ports count');
  $t($i['labels']['traefik.enable'] === 'true', 'label falls back to Default when text is empty');
  $t($i['labels']['traefik.http.routers.demo.rule'] === 'Host(`demo.test`)', 'label value');
  $t($i['tailscale'] === false, 'tailscale off');
  $t(extra_has_health($i['extra']), 'extra has --health-cmd');
  $t(!extra_has_health('--restart=unless-stopped'), 'extra without --health-cmd');
  $t(template_info('not xml') === ['network'=>'', 'myip'=>'', 'extra'=>'', 'tailscale'=>false, 'ports'=>0, 'labels'=>[]], 'invalid xml gives defaults');

  // --- traefik_normalize (Traefik's provider.Normalize) ---
  $t(traefik_normalize('portfolio') === 'portfolio', 'normalize: plain name');
  $t(traefik_normalize('My_App') === 'My-App', 'normalize: underscore');
  $t(traefik_normalize('a.b--c') === 'a-b-c', 'normalize: runs collapse');
  $t(traefik_normalize('.x.') === 'x', 'normalize: leading/trailing');

  // --- traefik_routers / traefik_managed ---
  $r = traefik_routers(['traefik.http.routers.a.rule'=>'x', 'traefik.http.routers.a.service'=>' svc ', 'traefik.tcp.routers.b.rule'=>'y', 'traefik.enable'=>'true']);
  $t(array_keys($r) === ['http/a', 'tcp/b'], 'routers: keys');
  $t($r['http/a']['service'] === 'svc' && $r['tcp/b']['service'] === '', 'routers: service trimmed / empty');
  $t(traefik_routers([]) === [], 'routers: none');
  $t(traefik_managed(['traefik.enable'=>'true']), 'managed: enable only');
  $t(traefik_managed(['traefik.http.routers.a.rule'=>'x']), 'managed: router only');
  $t(!traefik_managed(['traefik.enable'=>'false']) && !traefik_managed([]), 'managed: no');

  // --- exposed_ports / traefik_port ---
  $t(exposed_ports(['443/tcp'=>[], '80/tcp'=>[]]) === ['80', '443'], 'exposed: sorted numerically');
  $t(exposed_ports(null) === null && exposed_ports([]) === [], 'exposed: null and empty');
  $t(traefik_port(['traefik.http.services.demo.loadbalancer.server.port'=>'8080'], 'demo', ['80']) === '8080', 'port: label for the default service wins');
  $t(traefik_port(['traefik.http.services.other.loadbalancer.server.port'=>'9000'], 'demo', ['80']) === '9000', 'port: any explicit service port label');
  $t(traefik_port([], 'demo', ['443', '80']) === '80', 'port: lowest exposed port (Traefik rule)');
  $t(traefik_port([], 'demo', []) === null, 'port: nothing exposed');
  $t(traefik_port([], 'demo', null) === null, 'port: unknown');

  // --- traefik_eligible ---
  $ok = ['network'=>'frontend', 'myip'=>'', 'extra'=>'', 'tailscale'=>false, 'ports'=>0, 'labels'=>['traefik.enable'=>'true', 'traefik.http.routers.a.rule'=>'r']];
  $t(traefik_eligible($ok, 'Demo', ['80']) === [], 'eligible: minimal real-world template');
  $t(traefik_eligible(['network'=>'bridge'] + $ok, 'Demo', ['80']) === [], 'eligible: default bridge accepted');
  $t(traefik_eligible($ok, 'Demo', null) === [], 'eligible: unknown ports (container not created yet) accepted');
  $t(count(traefik_eligible(['network'=>'host'] + $ok, 'Demo', ['80'])) === 1, 'blocked: host network');
  $t(count(traefik_eligible(['network'=>'container:vpn'] + $ok, 'Demo', ['80'])) === 1, 'blocked: container: network');
  $t(count(traefik_eligible(['ports'=>2] + $ok, 'Demo', ['80'])) === 1, 'blocked: template ports');
  $t(count(traefik_eligible(['extra'=>'-p 80:80'] + $ok, 'Demo', ['80'])) === 1, 'blocked: -p in extra');
  $t(count(traefik_eligible(['myip'=>'10.0.0.5'] + $ok, 'Demo', ['80'])) === 1, 'blocked: fixed ip');
  $t(count(traefik_eligible(['extra'=>'--ip=10.0.0.5'] + $ok, 'Demo', ['80'])) === 1, 'blocked: --ip');
  $t(count(traefik_eligible(['tailscale'=>true] + $ok, 'Demo', ['80'])) === 1, 'blocked: tailscale');
  $t(count(traefik_eligible(['labels'=>['traefik.enable'=>'true']] + $ok, 'Demo', ['80'])) === 1, 'blocked: no router');
  $t(count(traefik_eligible($ok, 'Demo', [])) === 1, 'blocked: no port to route to');
  $t(traefik_eligible(['labels'=>$ok['labels'] + ['traefik.http.services.a.loadbalancer.server.port'=>'80']] + $ok, 'Demo', []) === [], 'eligible: explicit port label, nothing exposed');
  $t(count(traefik_eligible(['network'=>'host', 'ports'=>1, 'tailscale'=>true] + $ok, 'Demo', ['80'])) === 3, 'blocked: reasons accumulate');

  // --- traefik_inject ---
  $o = traefik_inject(['traefik.http.routers.a.rule'=>'r'], 'My_App', ['443', '80'], true);
  $t($o === ["-l 'traefik.http.routers.a.service=My-App'", "-l 'traefik.http.services.My-App.loadbalancer.server.port=80'"], 'inject: service + port for a router without service');
  $o = traefik_inject(['traefik.http.routers.a.rule'=>'r', 'traefik.http.routers.b.rule'=>'r2'], 'app', ['80'], true);
  $t(count($o) === 3 && $o[1] === "-l 'traefik.http.services.app.loadbalancer.server.port=80'" && str_starts_with($o[2], "-l 'traefik.http.routers.b.service=app'"), 'inject: two routers share one service port label');
  $o = traefik_inject(['traefik.http.routers.a.rule'=>'r', 'traefik.http.services.app.loadbalancer.server.port'=>'8080'], 'app', ['80'], true);
  $t($o === ["-l 'traefik.http.routers.a.service=app'"], 'inject: existing port label for the default service is not duplicated');
  $o = traefik_inject(['traefik.http.routers.a.rule'=>'r', 'traefik.http.routers.a.service'=>'svc', 'traefik.http.services.svc.loadbalancer.server.port'=>'80'], 'app', ['80'], true);
  $t($o === [], 'inject: complete labels, nothing to add');
  $o = traefik_inject(['traefik.tcp.routers.db.rule'=>'HostSNI(`*`)'], 'pg', ['5432'], true);
  $t($o === ["-l 'traefik.tcp.routers.db.service=pg'", "-l 'traefik.tcp.services.pg.loadbalancer.server.port=5432'"], 'inject: tcp proto');
  $o = traefik_inject(['traefik.http.routers.a.rule'=>'r', 'traefik.http.routers.a.service'=>'svc', 'traefik.http.services.svc.loadbalancer.server.port'=>'3000'], 'app', ['80'], false);
  $t(count($o) === 4 && str_starts_with($o[0], "--health-cmd='nc -z 127.0.0.1 3000 || ") && $o[1] === '--health-interval=5s' && $o[2] === '--health-retries=3' && $o[3] === '--health-start-period=5s', 'inject: healthcheck on the explicit service port');
  $o = traefik_inject(['traefik.http.routers.a.rule'=>'r'], 'app', ['80'], false);
  $t(count($o) === 6 && str_contains($o[2], 'bash -c '."'\\''".'echo > /dev/tcp/127.0.0.1/80'."'\\''"), 'inject: healthcheck chain ends with bash /dev/tcp, quotes escaped for the shell');
  $t(traefik_inject(['traefik.http.routers.a.rule'=>'r'], 'app', [], false) === ["-l 'traefik.http.routers.a.service=app'"], 'inject: no port known = no port label, no healthcheck (eligibility already refused it)');

  // --- notify_wanted / rolling_included ---
  $t(notify_wanted('normal', []) && notify_wanted('warning', []) && notify_wanted('alert', []), 'notifications default to yes');
  $t(!notify_wanted('normal', ['NOTIFY'=>'no']) && notify_wanted('alert', ['NOTIFY'=>'no']), 'NOTIFY=no only silences success');
  $t(!notify_wanted('warning', ['NOTIFY_WARNING'=>'no']) && notify_wanted('normal', ['NOTIFY_WARNING'=>'no']), 'NOTIFY_WARNING=no only silences warnings');
  $t(!notify_wanted('alert', ['NOTIFY_ERROR'=>'no']) && notify_wanted('warning', ['NOTIFY_ERROR'=>'no']), 'NOTIFY_ERROR=no only silences errors');
  $t(rolling_included('Plex', ['INCLUDE'=>'Plex, Sonarr']) && !rolling_included('Radarr', ['INCLUDE'=>'Plex, Sonarr']), 'INCLUDE list membership');
  $t(!rolling_included('Plex', []) && !rolling_included('', ['INCLUDE'=>'']), 'empty INCLUDE includes nothing');

  echo $fails ? "selftest FAILED ($fails/$n)\n" : "selftest OK ($n checks)\n";
  return $fails === 0;
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) exit(rolling_selftest() ? 0 : 1);
```

- [ ] **Step 2: Run the self-test, expect a fatal error (functions undefined)**

Run: `make selftest`
Expected: `PHP Fatal error: Uncaught Error: Call to undefined function traefik_normalize()` (exit ≠ 0).

- [ ] **Step 3: Replace the four old functions with the new ones**

Delete `resolve_probe`, `traefik_missing`, `check_bluegreen` and `rolling_excluded` (everything between `extra_has_health` and `notify_wanted` except `notify_wanted` itself, plus `rolling_excluded`). Insert, right after `extra_has_health`:

```php
/** Same as Traefik's provider.Normalize(): every run of non-alphanumeric characters becomes '-'. This is the name of the default service Traefik creates for a container. */
function traefik_normalize(string $name): string {
  return implode('-', preg_split('/[^a-zA-Z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY));
}

/** Routers declared by traefik.<proto>.routers.<name>.* labels, with their explicit service ('' = none). */
function traefik_routers(array $labels): array {
  $routers = [];
  foreach ($labels as $k => $v) {
    if (preg_match('/^traefik\.(http|tcp|udp)\.routers\.([^.]+)\.(.+)$/', $k, $m)) {
      $routers["$m[1]/$m[2]"] ??= ['proto'=>$m[1], 'name'=>$m[2], 'service'=>''];
      if ($m[3] === 'service') $routers["$m[1]/$m[2]"]['service'] = trim($v);
    }
  }
  return $routers;
}

/** Whether the template puts the container behind Traefik (= shown in the Settings list). */
function traefik_managed(array $labels): bool {
  return ($labels['traefik.enable'] ?? '') === 'true' || traefik_routers($labels) !== [];
}

/** Container ports from a Docker Config.ExposedPorts map ({"80/tcp":{}}), sorted numerically. null = unknown. */
function exposed_ports(?array $exposedPorts): ?array {
  if ($exposedPorts === null) return null;
  $ports = array_map(fn($k) => explode('/', (string)$k, 2)[0], array_keys($exposedPorts));
  sort($ports, SORT_NUMERIC);
  return array_values($ports);
}

/** The container port Traefik routes to: the server.port label of the default service, else any server.port label, else the lowest exposed port (Traefik's own rule). */
function traefik_port(array $labels, string $name, ?array $exposedPorts): ?string {
  $s = traefik_normalize($name);
  foreach (['http', 'tcp', 'udp'] as $proto) {
    $v = trim($labels["traefik.$proto.services.$s.loadbalancer.server.port"] ?? '');
    if ($v !== '') return $v;
  }
  foreach ($labels as $k => $v) {
    if (preg_match('/^traefik\.(http|tcp|udp)\.services\.[^.]+\.loadbalancer\.server\.port$/', $k) && trim($v) !== '') return trim($v);
  }
  return $exposedPorts[0] ?? null;
}

/** Why a zero-downtime update is impossible for this template (empty = eligible). $exposedPorts null = unknown, not checked. */
function traefik_eligible(array $info, string $name, ?array $exposedPorts): array {
  $m = []; $net = $info['network'];
  if (in_array($net, ['host', 'none'], true) || str_starts_with($net, 'container:'))
    $m[] = "network '$net': two instances cannot run side by side";
  $extraPort = (bool)preg_match('/(^|\s)(-p|--publish)[\s=]/', $info['extra']);
  if ($info['ports'] > 0 || $extraPort)
    $m[] = 'publishes a host port'.($info['ports'] ? " ({$info['ports']} in the template)" : '').($extraPort ? ' (-p in Extra Parameters)' : '').': remove it, Traefik does not need it (put the public URL in the WebUI field)';
  if ($info['myip'] !== '' || preg_match('/(^|\s)--ip6?[\s=]/', $info['extra']))
    $m[] = 'fixed IP: two instances cannot share it';
  if ($info['tailscale']) $m[] = 'Tailscale is enabled: the sidecar is bound to the container name';
  if (!traefik_routers($info['labels'])) $m[] = 'no traefik.<proto>.routers.<name>.* label';
  elseif ($exposedPorts !== null && traefik_port($info['labels'], $name, $exposedPorts) === null)
    $m[] = 'no container port to route to: the image exposes none, add traefik.http.services.<name>.loadbalancer.server.port';
  return $m;
}

/** docker run options added to the new instance so Traefik merges it with the old one, plus a healthcheck when the image has none. Shell-escaped. */
function traefik_inject(array $labels, string $name, array $exposedPorts, bool $hasHealth): array {
  $opts = []; $s = traefik_normalize($name); $port = traefik_port($labels, $name, $exposedPorts); $portLabelDone = [];
  foreach (traefik_routers($labels) as $r) {
    if ($r['service'] !== '') continue;
    $opts[] = '-l '.escapeshellarg("traefik.{$r['proto']}.routers.{$r['name']}.service=$s");
    $key = "traefik.{$r['proto']}.services.$s.loadbalancer.server.port";
    if ($port !== null && !isset($labels[$key]) && !isset($portLabelDone[$key])) { $portLabelDone[$key] = true; $opts[] = '-l '.escapeshellarg("$key=$port"); }
  }
  if (!$hasHealth && $port !== null) {
    $probe = "nc -z 127.0.0.1 $port || wget -q -O /dev/null http://127.0.0.1:$port/ || curl -fs -o /dev/null http://127.0.0.1:$port/ || bash -c 'echo > /dev/tcp/127.0.0.1/$port'";
    array_push($opts, '--health-cmd='.escapeshellarg($probe), '--health-interval=5s', '--health-retries=3', '--health-start-period=5s');
  }
  return $opts;
}
```

And replace `rolling_excluded` with:

```php
/** Containers checked in Settings (comma-separated INCLUDE key) get the zero-downtime update; every other container uses the native update. */
function rolling_included(string $name, array $cfg): bool {
  return in_array($name, array_filter(array_map('trim', explode(',', $cfg['INCLUDE'] ?? ''))), true);
}
```

Update the file header comment to: `/* traefik.rolling.update - pure functions (no Unraid/Docker dependency), testable anywhere. \`php rolling.php\` runs the self-test. GPL-2.0. */` (unchanged if already so).

- [ ] **Step 4: Run the self-test, expect all checks to pass**

Run: `make selftest`
Expected: `selftest OK (58 checks)` (the exact count may differ by one or two; what matters is zero `FAIL:` lines and exit 0). If a `FAIL:` line appears, fix the implementation (not the test) unless the test itself contradicts the spec.

- [ ] **Step 5: Confirm the deleted symbols are gone from the include**

Run: `grep -n 'resolve_probe\|traefik_missing\|check_bluegreen\|rolling_excluded' source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update/include/rolling.php`
Expected: no output.

- [ ] **Step 6: Commit**

```bash
git add source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update/include/rolling.php
git commit -m "feat(core): Traefik detection, eligibility and label/healthcheck injection (pure)"
```

---

### Task 2: The update script (`scripts/rolling_update`)

**Files:**
- Modify: `SRC/scripts/rolling_update` (header comment, `image_has_health` neighbourhood, `abort_handler`, `wait_healthy`, delete `rollback_safe`/`update_safe`/`network_driver`, `update_bluegreen` signature, `update_one`)

**Interfaces:**
- Consumes (Task 1): `rolling_included`, `traefik_eligible`, `traefik_inject`, `exposed_ports`, `template_info`, `extra_has_health`.
- Produces: unchanged CLI contract — `rolling_update name1*name2` (URL-encoded names), output on nchan channel `docker`, ends with `_DONE_`, exit 1 if any container was rolled back or failed. New helper `image_exposed_ports(string $imageID): array`.

- [ ] **Step 1: Header and helpers**

Replace the file header comment (lines 3-5) with:

```php
/* traefik.rolling.update - zero-downtime update of containers behind Traefik (Docker provider).
 * Called by openDocker('rolling_update name1*name2'); output streamed to the native modal (nchan channel 'docker').
 * Checked containers: new instance alongside the old one, Traefik switches once healthy. Unchecked: native sequence.
 * GPL-2.0. Reuses portions of dynamix.docker.manager (Copyright Lime Technology / Bergware International). */
```

Delete `network_driver()` (5 lines after `image_has_health`) and add in its place:

```php
/** Container ports exposed by an image (EXPOSE), sorted: what Traefik routes to when no server.port label is set. */
function image_exposed_ports(string $imageID): array {
  if ($imageID === '') return [];
  $j = json_decode(dk("image inspect -f '{{json .Config.ExposedPorts}}' ".escapeshellarg($imageID)), true);
  return exposed_ports(is_array($j) ? $j : []) ?? [];
}
```

- [ ] **Step 2: Abort handler**

In `abort_handler()`, replace the line `if (ct_exists($u['rollback'])) rollback_safe($u, 'operation interrupted');` with `if (ct_exists($u['rollback'])) rollback_bg($u, 'operation interrupted');` and update the comment above `$inflight = null;` to `// $u context of the container in progress, set by update_bluegreen, removed at the point of no return`.

- [ ] **Step 3: Health gate reduced to the Docker healthcheck**

Replace the whole `wait_healthy` function (from `// ---------- health gate ----------` to the closing brace before `// ---------- rollback ----------`) with:

```php
// ---------- health gate ----------
/** Waits for $name to report healthy (Docker healthcheck). Returns null if OK, otherwise the failure reason. */
function wait_healthy(string $name, int $timeout): ?string {
  global $DockerClient;
  $waitID = mt_rand();
  write("<p class='logLine'></p>", "addLog\0<fieldset class='docker'><legend>Health gate: waiting for ".htmlspecialchars($name)." to become healthy (timeout {$timeout}s)</legend><p class='logLine'></p><span id='wait-$waitID'>Please wait </span></fieldset>", "show_Wait\0$waitID");
  $start = time(); $deadline = $start + $timeout;
  while (true) {
    $d = $DockerClient->getContainerDetails($name);
    $state = $d['State'] ?? [];
    $h = $state['Health']['Status'] ?? null;
    if (empty($state['Running'])) { $reason = 'container exited (code '.($state['ExitCode'] ?? '?').')'; break; }
    if ($h === 'healthy') { write("stop_Wait\0$waitID"); log_line('<b>Healthy after '.(time() - $start).'s</b>'); return null; }
    if ($h === null) { $reason = 'no healthcheck on the new container (disabled in the image or in Extra Parameters?)'; break; }
    if ($h === 'unhealthy' || time() >= $deadline) {
      $last = !empty($state['Health']['Log']) ? end($state['Health']['Log']) : null;   // the probe's own output says what is missing (e.g. "nc: not found")
      $reason = ($h === 'unhealthy' ? 'healthcheck reported unhealthy' : "timeout after {$timeout}s (health: $h)").($last && trim($last['Output'] ?? '') !== '' ? ' - last probe output: '.trim($last['Output']) : '');
      break;
    }
    sleep(2);
  }
  write("stop_Wait\0$waitID");
  log_err("Health gate failed: $reason");
  return $reason;
}
```

- [ ] **Step 4: Delete the safe mode**

Delete `rollback_safe()` (from `/** Safe mode: removes the new container...` to its closing brace) and `update_safe()` (from `/** Safe mode: stop -> rename to .rollback...` to its closing brace, just before `// ---------- bluegreen ----------`).

- [ ] **Step 5: Blue/green takes the injected options**

Change the signature to `function update_bluegreen(array $u, array $opts): string {`, change the strategy log line to `log_line('<b>Zero-downtime update</b> - new instance started alongside the old one, switched by Traefik once healthy');`, and replace the `substr_replace` line with:

```php
  $inject = $opts ? ' '.implode(' ', $opts) : '';
  if ($opts) log_info('Added to the new instance: '.implode(' ', $opts));
  $cmd = substr_replace($cmd, '--name='.escapeshellarg($u['new']).$inject, $pos, strlen($needle));   // first occurrence only
```

Replace `else $err = wait_healthy($u['new'], $u['probe']);` with `else $err = wait_healthy($u['new'], max(5, (int)($GLOBALS['cfg']['TIMEOUT'] ?? 120)));`.

- [ ] **Step 6: Native fallback log line**

In `update_native`, change the first line to `log_line('<b>Native update</b> - '.htmlspecialchars($why).' (stop, remove, recreate: no health gate, no rollback)');`.

- [ ] **Step 7: Rewrite `update_one`**

Replace the function from `$hasHealth  = image_has_health(...)` down to the `return $result;` before `// ---------- main loop ----------` (keep everything above it: template lookup, `$u` array minus the `'probe'=>[]` entry, `.rollback` guard, old details, pull, `$u['newImageID']`) with:

```php
  if (!rolling_included($Name, $cfg)) {
    $result = update_native($u, 'not selected in Settings');
    forget_webui_info($u['name']);
    return $result;
  }
  if (!$u['wasRunning']) {
    $result = update_native($u, 'container is not running, nothing to overlap');
    forget_webui_info($u['name']);
    return $result;
  }
  $exposed = image_exposed_ports($u['newImageID']);
  $blocked = traefik_eligible($info, $Name, $exposed);
  if ($blocked) {
    log_warn('zero-downtime update not possible for this container, using the native update:');
    foreach ($blocked as $b) log_line('&nbsp;&nbsp;- '.htmlspecialchars($b));
    $result = update_native($u, 'see the reasons above');
    forget_webui_info($u['name']);
    return $result;
  }
  $hasHealth = image_has_health($u['newImageID']) || extra_has_health($info['extra']);
  $result = update_bluegreen($u, traefik_inject($info['labels'], $Name, $exposed, $hasHealth));
  forget_webui_info($u['name']);   // we rename instead of removing: let the Docker tab recompute its badge
  return $result;
}
```

Also delete the line `$disabled = ($cfg['ENABLED'] ?? 'yes') === 'no';` and the `if ($disabled || rolling_excluded(...)) {...}` block if still present, and remove `'probe'=>[]` from the `$u` array literal.

- [ ] **Step 8: Syntax check and dead-symbol check**

Run: `php -l source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update/scripts/rolling_update && grep -n 'resolve_probe\|rolling_excluded\|check_bluegreen\|update_safe\|rollback_safe\|network_driver\|\$u\[.probe.\]\|ENABLED\|GRACE' source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update/scripts/rolling_update`
Expected: `No syntax errors detected` and no grep output. Then `make selftest` → OK.

- [ ] **Step 9: Commit**

```bash
git add source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update/scripts/rolling_update
git commit -m "feat(script): Traefik-only zero-downtime path, native update for everything else"
```

---

### Task 3: Settings page and default config

**Files:**
- Modify: `SRC/RollingUpdateSettings.page` (whole file)
- Modify: `SRC/default.cfg` (whole file)

**Interfaces:**
- Consumes (Task 1): `template_info`, `traefik_managed`, `traefik_eligible`, `exposed_ports`, `rolling_included`.
- Produces: config key `INCLUDE` (comma-separated container names) read by Tasks 2 and 4.

- [ ] **Step 1: `default.cfg`**

```
INCLUDE=""
TIMEOUT="120"
NOTIFY="yes"
NOTIFY_WARNING="yes"
NOTIFY_ERROR="yes"
```

- [ ] **Step 2: Settings page**

Replace the whole file with:

```
Menu="Utilities"
Title="Docker Rolling Update for Traefik"
Icon="refresh"
---
<?
$cfg = parse_plugin_cfg('traefik.rolling.update');
require_once "$docroot/plugins/dynamix.docker.manager/include/DockerClient.php";
require_once "$docroot/plugins/traefik.rolling.update/include/rolling.php";
$DockerClient = new DockerClient();
$ctList = '';   // one checkbox per container behind Traefik; blocked ones are greyed out with the reasons
foreach ((new DockerTemplates())->getTemplates('user') as $t) {
  $xml = @file_get_contents($t['path']);
  $x = $xml ? @simplexml_load_string($xml) : false;
  $n = $x ? trim((string)$x->Name) : '';
  if ($n === '') continue;
  $info = template_info($xml);
  if (!traefik_managed($info['labels'])) continue;
  $ct = $DockerClient->getContainerDetails($n);
  $exposed = !empty($ct['Id']) ? exposed_ports($ct['Config']['ExposedPorts'] ?? []) : null;
  $blocked = traefik_eligible($info, $n, $exposed);
  $name = htmlspecialchars($n);
  $ctList .= $blocked
    ? "<label style='display:block;margin:2px 0;opacity:.6'><input type='checkbox' disabled> $name <small>(".htmlspecialchars(implode('; ', $blocked)).')</small></label>'
    : "<label style='display:block;margin:2px 0'><input type='checkbox' class='rolling-ct' value='$name'".(rolling_included($n, $cfg) ? ' checked' : '')."> $name</label>";
}
?>
<form markdown="1" method="POST" action="/update.php" target="progressFrame" onsubmit="$('#INCLUDE').val($('.rolling-ct:checked').map(function(){return this.value}).get().join(','))">
<input type="hidden" name="#file" value="traefik.rolling.update/traefik.rolling.update.cfg">
<input type="hidden" name="INCLUDE" id="INCLUDE" value="<?=htmlspecialchars($cfg['INCLUDE'] ?? '')?>">

_(Containers updated with zero downtime)_:
: <span id="rolling-cts"><?=$ctList ?: '<i>'._('No container with Traefik labels found').'</i>'?></span>

> Only containers with Traefik labels are listed. Checked containers are updated with zero downtime: a new instance starts alongside the old one, Traefik switches over once it is healthy, then the old one is removed. Missing `service` / `server.port` labels and a missing healthcheck are added automatically. **The application must tolerate two instances running on the same data for a few seconds.** Greyed containers cannot be updated this way (the reason is shown). Unchecked and greyed containers use the native Unraid update. <a href="#" onclick="$('.rolling-ct').prop('checked',true);return false">Select all</a> - <a href="#" onclick="$('.rolling-ct').prop('checked',false);return false">Select none</a>

_(Health gate timeout)_ (seconds):
: <input type="number" name="TIMEOUT" min="5" max="3600" value="<?=htmlspecialchars($cfg['TIMEOUT'] ?? '120')?>">

> Maximum time to wait for the new instance to become healthy. On timeout the new instance is removed and the old one keeps running.

_(Notify on successful update)_:
: <select name="NOTIFY"><?=mk_option($cfg['NOTIFY'] ?? 'yes', 'yes', _('Yes'))?><?=mk_option($cfg['NOTIFY'] ?? 'yes', 'no', _('No'))?></select>

> Normal notification when a container was updated without any warning.

_(Notify on update with warnings)_:
: <select name="NOTIFY_WARNING"><?=mk_option($cfg['NOTIFY_WARNING'] ?? 'yes', 'yes', _('Yes'))?><?=mk_option($cfg['NOTIFY_WARNING'] ?? 'yes', 'no', _('No'))?></select>

> Warning notification when a checked container had to be updated the native way (a prerequisite is no longer met, e.g. a host port was added to the template).

_(Notify on errors)_:
: <select name="NOTIFY_ERROR"><?=mk_option($cfg['NOTIFY_ERROR'] ?? 'yes', 'yes', _('Yes'))?><?=mk_option($cfg['NOTIFY_ERROR'] ?? 'yes', 'no', _('No'))?></select>

> Alert notification on rollback (the new instance never became healthy, the old one is untouched), on a skipped update (image pull failed, template not found, leftover `.rollback` container) and when manual intervention is required.

&nbsp;
: <input type="submit" value="_(Apply)_"><input type="button" value="_(Done)_" onclick="done()">
</form>
```

- [ ] **Step 3: Check the PHP block parses and the old keys are gone**

Run: `sed -n '/^<?$/,/^?>$/p' source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update/RollingUpdateSettings.page | sed 's/^<?$/<?php/' | php -l && grep -c 'EXCLUDE\|GRACE\|ENABLED\|rolling.probe' source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update/RollingUpdateSettings.page source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update/default.cfg`
Expected: `No syntax errors detected` and `0` for both files.

- [ ] **Step 4: Commit**

```bash
git add source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update/RollingUpdateSettings.page source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update/default.cfg
git commit -m "feat(settings): list only Traefik containers, INCLUDE replaces EXCLUDE/ENABLED/GRACE"
```

---

### Task 4: Docker page override

**Files:**
- Modify: `SRC/RollingUpdate.Docker.page` (whole file)

**Interfaces:**
- Consumes: config key `INCLUDE` (Task 3); native globals `openDocker`, `updateContainer`, `updateAll`, `docker[]`, `loadlist`, `swal`, `_()` from Unraid's `docker.js`.
- Produces: nothing new; keeps calling `rolling_update` with `*`-joined URL-encoded names (Task 2 contract).

- [ ] **Step 1: Replace the file**

```
Menu="Docker"
Cond="is_file('/var/run/dockerd.pid')"
---
<?
// traefik.rolling.update: routes Update / Update All of the checked containers to scripts/rolling_update.
// Nothing is injected when no container is checked in Settings: the native buttons are left alone.
$rollingCts = array_values(array_filter(array_map('trim', explode(',', parse_plugin_cfg('traefik.rolling.update')['INCLUDE'] ?? ''))));
if ($rollingCts):
?>
<script>
// docker.js is loaded synchronously in the Docker page, so the globals exist by DOM ready.
$(function(){
  if (typeof openDocker !== 'function' || typeof updateContainer !== 'function' || typeof updateAll !== 'function') return;
  var rolling = <?=json_encode($rollingCts)?>, nativeUpdate = window.updateContainer, nativeUpdateAll = window.updateAll;
  window.updateContainer = function(container) {
    if (rolling.indexOf(container) < 0) return nativeUpdate(container);   // unchecked: the native dialog and script, untouched
    swal({
      title:_('Are you sure?'),
      text:_('Update container')+': '+container+'<br><small>Zero-downtime update behind Traefik</small>',
      type:'warning', html:true, showCancelButton:true, closeOnConfirm:false,
      confirmButtonText:_('Yes, update it!'), cancelButtonText:_('Cancel')
    }, function(){
      openDocker('rolling_update '+encodeURIComponent(container), _('Update container')+': '+container, '', 'loadlist');
    });
  };
  window.updateAll = function() {
    var ct = [], any = false;
    for (var i=0, d; d=docker[i]; i++) if (d.update==1) { ct.push(encodeURIComponent(d.name)); if (rolling.indexOf(d.name) >= 0) any = true; }
    if (!any) return nativeUpdateAll();   // nothing checked among the pending updates: native behaviour
    $('input[type=button]').prop('disabled', true);
    openDocker('rolling_update '+ct.join('*'), _('Updating all Containers')+' ('+ct.length+')', '', 'loadlist');   // the script updates the unchecked ones natively (one modal)
  };
});
</script>
<?endif;?>
```

- [ ] **Step 2: Check the PHP and JS parse**

Run: `f=source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update/RollingUpdate.Docker.page; sed -n '/^<?$/,/^?>$/p' $f | sed 's/^<?$/<?php/;s/^if (\$rollingCts):$/if ($rollingCts) {}/' | php -l; sed -n '/^<script>$/,/^<\/script>$/p' $f | sed '1d;$d' | sed 's/<?=json_encode(\$rollingCts)?>/["a"]/' | node --check /dev/stdin 2>&1 || echo "node missing: review the JS by eye"`
Expected: `No syntax errors detected`; node prints nothing (or is missing).

- [ ] **Step 3: Commit**

```bash
git add source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update/RollingUpdate.Docker.page
git commit -m "feat(docker-page): intercept only checked containers, native functions otherwise"
```

---

### Task 5: README, CLAUDE.md, test template and Makefile

**Files:**
- Modify: `SRC/README.md` (whole file)
- Modify: `CLAUDE.md` (Commands and Conventions sections)
- Modify: `tests/templates/my-RollingBG.xml` (whole file)
- Modify: `Makefile` (variables, `testbg`, new `select`)

**Interfaces:**
- Produces: `make testbg [LABELS=1] [HEALTH=fail] [PORTS=1]`, `make select CT=<name>` (adds a name to `INCLUDE` on the test server), used by Task 6.

- [ ] **Step 1: README**

```
**Docker Rolling Update for Traefik**

Zero-downtime updates for containers behind Traefik: check them in Settings, that is all. Update / Update All start the new version alongside the old one, Traefik switches over once it is healthy, then the old one is removed. Missing Traefik service labels and healthchecks are added automatically. Unchecked containers keep the native update.
```

- [ ] **Step 2: Test template**

Replace `tests/templates/my-RollingBG.xml` with (the `<!--SERVICE-->` and `<!--PORT-->` markers and `@EXTRA@` are filled by make):

```xml
<?xml version="1.0"?>
<Container version="2">
  <Name>RollingBG</Name>
  <Repository>nginx:stable-alpine</Repository>
  <Registry>https://hub.docker.com/_/nginx</Registry>
  <Network>frontend</Network>
  <MyIP/>
  <Shell>sh</Shell>
  <Privileged>false</Privileged>
  <Support/>
  <Project/>
  <Overview>Throwaway container for traefik.rolling.update zero-downtime tests</Overview>
  <Category>Tools:</Category>
  <WebUI>https://@BGHOST@/</WebUI>
  <TemplateURL/>
  <Icon/>
  <ExtraParams>@EXTRA@</ExtraParams>
  <PostArgs/>
  <CPUset/>
  <DateInstalled>0</DateInstalled>
  <DonateText/>
  <DonateLink/>
  <Requires/>
  <!--PORT-->
  <Config Name="traefik.enable" Target="traefik.enable" Default="true" Mode="" Description="" Type="Label" Display="always" Required="false" Mask="false">true</Config>
  <Config Name="router rule" Target="traefik.http.routers.rollingbg.rule" Default="" Mode="" Description="" Type="Label" Display="always" Required="false" Mask="false">Host(`@BGHOST@`)</Config>
  <Config Name="router entrypoints" Target="traefik.http.routers.rollingbg.entrypoints" Default="" Mode="" Description="" Type="Label" Display="always" Required="false" Mask="false">websecure</Config>
  <Config Name="router tls" Target="traefik.http.routers.rollingbg.tls" Default="" Mode="" Description="" Type="Label" Display="always" Required="false" Mask="false">true</Config>
  <Config Name="router certresolver" Target="traefik.http.routers.rollingbg.tls.certresolver" Default="" Mode="" Description="" Type="Label" Display="always" Required="false" Mask="false">cloudflare</Config>
  <!--SERVICE-->
</Container>
```

- [ ] **Step 3: Makefile**

Replace the variable block `PROBE ?= health` / `TIMEOUT ?= 120` / `PORTS ?=` and the `ifeq ($(PORTS),1)` block with:

```make
PORTS   ?=
LABELS  ?=
HEALTH  ?=
CT      ?= RollingBG
ifeq ($(PORTS),1)
PORTLINE := <Config Name="HTTP" Target="80" Default="18081" Mode="tcp" Description="" Type="Port" Display="always" Required="false" Mask="false">18081</Config>
endif
ifeq ($(LABELS),1)
SERVICELINES := <Config Name="router service" Target="traefik.http.routers.rollingbg.service" Default="" Mode="" Description="" Type="Label" Display="always" Required="false" Mask="false">rollingbg</Config><Config Name="service port" Target="traefik.http.services.rollingbg.loadbalancer.server.port" Default="" Mode="" Description="" Type="Label" Display="always" Required="false" Mask="false">80</Config>
endif
ifeq ($(HEALTH),fail)
EXTRA := --health-cmd=false --health-interval=5s
endif
```

Replace the `testct` target's `sed` line so it no longer references `@PROBE@`/`@TIMEOUT@`:

```make
	ssh $(HOST) 'cat > $(TPL)/my-RollingTest.xml' < tests/templates/my-RollingTest.xml
```

(Then edit `tests/templates/my-RollingTest.xml`: delete every `<Config ... Target="rolling.*">` line; the `@PROBE@`/`@TIMEOUT@` placeholders live only there.)

Replace the `testbg` target's `sed` line with:

```make
	sed -e 's|@BGHOST@|$(BGHOST)|' -e 's|@EXTRA@|$(EXTRA)|' -e 's|<!--PORT-->|$(PORTLINE)|' -e 's|<!--SERVICE-->|$(SERVICELINES)|' tests/templates/my-RollingBG.xml | ssh $(HOST) 'cat > $(TPL)/my-RollingBG.xml'
```

Update the two help comments: `testbg: ## disposable RollingBG container (frontend, Traefik) with a simulated "update ready"; LABELS=1 adds explicit service labels, HEALTH=fail forces an unhealthy probe, PORTS=1 publishes a host port` and add `select` to `.PHONY` plus the target:

```make
select: ## adds CT (default RollingBG) to INCLUDE in the plugin cfg on the server, e.g. make select CT=RollingBG
	ssh $(HOST) 'f=/boot/config/plugins/$(NAME)/$(NAME).cfg; php -r '"'"'$$f=$$argv[1]; $$c=parse_ini_file($$f) ?: []; $$l=array_filter(array_map("trim", explode(",", $$c["INCLUDE"] ?? ""))); $$l[]=$$argv[2]; $$c["INCLUDE"]=implode(",", array_unique($$l)); $$o=""; foreach ($$c as $$k=>$$v) $$o.="$$k=\"$$v\"\n"; file_put_contents($$f, $$o); echo "INCLUDE=", $$c["INCLUDE"], "\n";'"'"' $$f $(CT)'
```

- [ ] **Step 4: CLAUDE.md**

In `## Commands`: change `make selftest - 45 pure checks` to `make selftest - pure checks (Traefik detection, eligibility, injection)`; change the `testct`/`testbg` line to `` `make testct` / `make testbg [LABELS=1 HEALTH=fail PORTS=1]` - throwaway containers `RollingTest` / `RollingBG` with a simulated "update ready" (old nginx tag); `make select CT=RollingBG` checks it in the plugin cfg; never touch other containers on the test server ``.
In `## Conventions`: replace the labels line with `- No per-container labels: the only configuration is the Settings checklist (`INCLUDE`, comma-separated names -> zero-downtime update; everything else -> native update). Missing Traefik `service`/`server.port` labels and healthchecks are injected on the new instance, never written to the template`.
In `## Layout`: `RollingUpdate.Docker.page (JS override of Update/Update All, injected only when INCLUDE is non-empty)`.

- [ ] **Step 5: Dry-run the Makefile substitutions locally**

Run: `make -n testbg LABELS=1 HEALTH=fail PORTS=1 HOST=dummy | head -3 && make -n select HOST=dummy | head -2 && grep -c 'rolling\.' tests/templates/my-RollingTest.xml tests/templates/my-RollingBG.xml`
Expected: the printed `sed` line contains the service labels, `--health-cmd=false` and the port line; `select` prints an ssh line; the grep prints `0` for both templates.

- [ ] **Step 6: Commit**

```bash
git add source/traefik.rolling.update/usr/local/emhttp/plugins/traefik.rolling.update/README.md CLAUDE.md tests/templates/my-RollingBG.xml tests/templates/my-RollingTest.xml Makefile
git commit -m "chore(test): Traefik-only test container variants, README and CLAUDE.md"
```

---

### Task 6: Verification on the test server, build, commit the package

**Files:**
- Modify: `archive/traefik.rolling.update-<version>.txz` (new, from `make build`), `traefik.rolling.update.plg` (md5/version entities only)

**Interfaces:**
- Consumes: everything above; `local.mk` must define `HOST` and `BGHOST` (never commit them).

- [ ] **Step 1: Deploy and run the real-world case (validates spec §3.1)**

```bash
make deploy && make testbg && make select CT=RollingBG
ssh $(sed -n 's/^HOST *= *//p' local.mk) 'docker inspect RollingBG --format "{{json .Config.Labels}}" | grep -c "rollingbg.service" ; docker inspect RollingBG --format "{{json .Config.Healthcheck}}"'
```
Expected: `0` (no service label on the old instance) and `null` (no healthcheck).

Then, in two terminals: `make measure` (60 s loop) and, right after it starts, `ssh <HOST> 'ROLLING_STDOUT=1 /usr/local/emhttp/plugins/traefik.rolling.update/scripts/rolling_update RollingBG'`.
Expected in the script output: `Added to the new instance: -l 'traefik.http.routers.rollingbg.service=RollingBG' -l 'traefik.http.services.RollingBG.loadbalancer.server.port=80' --health-cmd=...`, `Healthy after Ns`, `Switched: RollingBG is now the new instance`, `Summary: 1 updated`. `make measure` prints `failures=0` (up to 2 accepted: in-flight requests at the stop, same as v1). `ssh <HOST> 'docker logs traefik 2>&1 | tail -50 | grep -ci "defined multiple times\|RollingBG"'` → `0` for "multiple times" lines. `ssh <HOST> 'docker ps --filter name=RollingBG --format "{{.Names}} {{.Status}}"'` → one line, `(healthy)`, no `.new`/`.rollback`.
If Traefik logs `router rollingbg defined multiple times with different configurations` during the overlap, the default service name differs from `traefik_normalize(<name>)`: read the real one from Traefik's API (`docker exec traefik wget -qO- http://127.0.0.1:8080/api/http/services` while only the old instance runs) and fix `traefik_normalize` accordingly (Task 1 test first).

- [ ] **Step 2: Failure path (rollback without downtime)**

```bash
make testbg HEALTH=fail
```
Then `make measure` + the same `rolling_update RollingBG` over SSH.
Expected: `Health gate failed: healthcheck reported unhealthy`, `rolled back`, `failures=0` in the loop, `docker ps` shows only `RollingBG` running, `make checkbadge CT=RollingBG` prints `updated='false'` (update still pending), an alert notification in the Unraid UI.

- [ ] **Step 3: Blocked container (host port) and unchecked container**

```bash
make testbg PORTS=1
```
Open Settings → Docker Rolling Update for Traefik: `RollingBG` is greyed with `publishes a host port (1 in the template)...`. Run `rolling_update RollingBG` over SSH (still in INCLUDE from Step 1): expected `Warning: zero-downtime update not possible...`, `Native update - see the reasons above`, summary `1 updated`, a warning notification.
Then `make testct` (RollingTest, not in INCLUDE): on the Docker page, click Update on `RollingTest` → the **native** swal text (no "Zero-downtime" line) and the native modal title. Update All with both pending → one modal, `RollingBG` rolled/native as configured, `RollingTest` native, summary correct.

- [ ] **Step 4: Clean up, build, commit**

```bash
make testclean
make selftest
make build
git add archive/ traefik.rolling.update.plg
git commit -m "build: package Traefik-only rolling update"
```
Expected: `make build` prints `archive/traefik.rolling.update-<today>.txz md5=...`; `git status` clean afterwards. Do not run `plugin install` from the raw GitHub URL right away after a push (CDN cache).

---

## Self-review

- **Spec coverage:** §2 flow → Task 2 (`update_one`, `update_bluegreen`, `wait_healthy`); §3.1/3.2 injection → Task 1 (`traefik_inject`) + Task 2 (insertion after `--name`); §4 eligibility → Task 1 (`traefik_eligible`), Task 3 (greyed list), Task 2 (native fallback + warning); §5 config → Task 3 (`default.cfg`, no migration code by design); §6 UI → Tasks 3, 4, README in Task 5; §7 code map → Tasks 1-2; §8 edge cases: normalize (Task 1 tests), tcp routers (Task 1 test), stopped container (Task 2 `wasRunning` branch), `--health-cmd` already present (`$hasHealth`); §9 tests → Task 1 self-test, Task 6 server; §10 packaging → Task 6 (the `<CHANGES>` entry belongs to the release branch, per CLAUDE.md).
- **Deviation from the spec, deliberate:** `traefik_port` uses Traefik's real rule (lowest exposed port, `getPort()` in the Docker provider) instead of "exactly one exposed port"; the eligibility reason is therefore "no port to route to" only when the image exposes nothing and no label exists. `traefik_eligible` takes the container name (needed to compute the default service name).
- **Type consistency:** `traefik_eligible(array $info, string $name, ?array $exposedPorts)` in Tasks 1, 2, 3; `traefik_inject(array $labels, string $name, array $exposedPorts, bool $hasHealth)` in Tasks 1, 2; `exposed_ports(?array): ?array` in Tasks 1, 2 (via `image_exposed_ports`), 3; `wait_healthy(string $name, int $timeout)` in Task 2 only; `update_bluegreen(array $u, array $opts)` in Task 2 only; `rolling_included(string, array)` in Tasks 1, 2, 3.
