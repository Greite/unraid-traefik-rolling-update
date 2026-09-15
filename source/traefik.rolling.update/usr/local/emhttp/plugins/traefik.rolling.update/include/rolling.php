<?php
/* traefik.rolling.update - pure functions (no Unraid/Docker dependency), testable anywhere.
 * `php rolling.php` runs the self-test. GPL-2.0. */

/** Extracts from an Unraid template (XML v2) what the plugin needs. Tolerates invalid XML. */
function template_info(string $xml): array {
  $info = ['network'=>'', 'myip'=>'', 'extra'=>'', 'tailscale'=>false, 'ports'=>0, 'labels'=>[]];
  $x = @simplexml_load_string($xml);
  if ($x === false) return $info;
  $info['network']   = trim((string)$x->Network);
  $info['myip']      = trim((string)$x->MyIP);
  $info['extra']     = trim((string)$x->ExtraParams);
  $info['tailscale'] = trim((string)$x->TailscaleEnabled) === 'true';
  foreach ($x->Config as $c) {
    $type = (string)$c['Type'];
    if ($type === 'Port') $info['ports']++;
    if ($type === 'Label') {
      // same rule as xmlToCommand: entered value, otherwise Default
      $value = strlen((string)$c) ? (string)$c : (string)$c['Default'];
      $info['labels'][html_entity_decode((string)$c['Target'], ENT_XML1, 'UTF-8')] = html_entity_decode($value, ENT_XML1, 'UTF-8');   // = Unraid's xml_decode()
    }
  }
  return $info;
}

/** A `--health-cmd` in Extra Parameters counts as a HEALTHCHECK. */
function extra_has_health(string $extra): bool {
  return str_contains($extra, '--health-cmd');
}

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

/** The service a router without .service binds to. Traefik only creates the default service Normalize(name) when the
 *  container declares no traefik.<proto>.services.* label for that protocol; with exactly one declared, the router binds
 *  to it; with several, Traefik drops the router. null = several declared. */
function traefik_service(array $labels, string $name, string $proto): ?string {
  $declared = [];
  foreach ($labels as $k => $v)
    if (preg_match('/^traefik\.'.$proto.'\.services\.([^.]+)\./', $k, $m)) $declared[$m[1]] = true;
  if (count($declared) > 1) return null;
  return $declared ? array_key_first($declared) : traefik_normalize($name);
}

/** Whether the template puts the container behind Traefik (= shown in the Settings list). */
function traefik_managed(array $labels): bool {
  return ($labels['traefik.enable'] ?? '') === 'true' || traefik_routers($labels) !== [];
}

/** Container ports from a Docker Config.ExposedPorts map ({"80/tcp":{}}), sorted numerically. null = unknown. */
function exposed_ports(?array $exposedPorts): ?array {
  if ($exposedPorts === null) return null;
  $ports = array_unique(array_map(fn($k) => explode('/', (string)$k, 2)[0], array_keys($exposedPorts)));
  sort($ports, SORT_NUMERIC);
  return array_values($ports);
}

/** The container port Traefik routes to: the server.port label of the service a router without .service binds to, else the lowest exposed port (Traefik's own rule). */
function traefik_port(array $labels, string $name, ?array $exposedPorts): ?string {
  foreach (['http', 'tcp', 'udp'] as $proto) {
    $s = traefik_service($labels, $name, $proto);
    if ($s === null) continue;
    $v = trim($labels["traefik.$proto.services.$s.loadbalancer.server.port"] ?? '');
    if (ctype_digit($v)) return $v;
  }
  return $exposedPorts ? min($exposedPorts) : null;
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
  $routers = traefik_routers($info['labels']);
  if (!$routers) $m[] = 'no traefik.<proto>.routers.<name>.* label';
  else {
    foreach ($routers as $r)
      if ($r['service'] === '' && traefik_service($info['labels'], $name, $r['proto']) === null) {
        $m[] = "several Traefik services declared and a router without .service: add traefik.{$r['proto']}.routers.{$r['name']}.service=<service>";
        break;
      }
    if ($exposedPorts !== null && traefik_port($info['labels'], $name, $exposedPorts) === null)
      $m[] = 'no container port to route to: the image exposes none, add traefik.http.services.<name>.loadbalancer.server.port';
  }
  return $m;
}

/** Per-container healthcheck settings as saved by the Settings page: HEALTHCHECKS cfg key = base64 of JSON {name: {field: value}}. Raw values. */
function healthchecks_decode(array $cfg): array {
  $all = json_decode(base64_decode($cfg['HEALTHCHECKS'] ?? '', true) ?: '', true);
  return is_array($all) ? array_filter($all, 'is_array') : [];
}

/** Healthcheck settings of one container with defaults applied: path '' = no custom HTTP check (automatic probe), port '' = the port Traefik routes to, code '' = any 2xx or 3xx (a redirect means the app is up, like the automatic probe). */
function healthcheck_for(string $name, array $cfg): array {
  $hc  = healthchecks_decode($cfg)[$name] ?? [];
  $str = fn(string $k) => trim((string)($hc[$k] ?? ''));
  $num = fn(string $k) => ctype_digit($str($k)) ? $str($k) : '';
  $sec = fn(string $k, int $d) => ctype_digit($str($k)) ? (int)$str($k) : $d;
  return [
    'path'     => $str('path') === '' ? '' : '/'.ltrim($str('path'), '/'),
    'scheme'   => $str('scheme') === 'https' ? 'https' : 'http',
    'port'     => $num('port'),
    'code'     => $num('code'),
    'text'     => $str('text'),
    'interval' => $sec('interval', 5), 'timeout' => $sec('timeout', 3), 'retries' => $sec('retries', 3), 'start' => $sec('start', 5),
  ];
}

/** Command run inside the container by Docker's healthcheck: the configured HTTP check when a path is set, else a TCP/HTTP probe on the port
 *  using whatever tool the image has. Quoted for the container's `sh -c`; the caller escapes it once more for the host shell. */
function health_cmd(array $hc, string $port): string {
  $p = $hc['port'] !== '' ? $hc['port'] : $port;
  if ($hc['path'] === '')
    return "nc -z 127.0.0.1 $p || wget -q -O /dev/null http://127.0.0.1:$p/ || curl -fs -o /dev/null http://127.0.0.1:$p/ || bash -c 'echo > /dev/tcp/127.0.0.1/$p'";
  $q    = fn(string $s) => "'".str_replace("'", "'\\''", $s)."'";
  $url  = $q("{$hc['scheme']}://127.0.0.1:$p{$hc['path']}");
  $f    = '/tmp/rolling.hc'; $t = $hc['timeout']; $code = $hc['code'];
  $check = $code !== '' ? "[ \"\$r\" = $code ] || { echo \"HTTP \$r, expected $code\"; exit 1; }"
                        : "case \"\$r\" in 2*|3*) ;; *) echo \"HTTP \$r\"; exit 1;; esac";
  $curl  = "r=\$(curl -ks -o $f -w '%{http_code}' --max-time $t $url) || { echo \"curl failed (\$?)\"; exit 1; }; $check";
  $wget  = "wget -q -T $t -O $f ".($hc['scheme'] === 'https' ? '--no-check-certificate ' : '')."$url || { echo 'wget failed'; exit 1; }"
         . ($code !== '' && $code[0] !== '2' ? "; echo 'expected code $code needs curl in the image'; exit 1" : '');
  $grep  = $hc['text'] !== '' ? "; grep -q ".$q($hc['text'])." $f || { echo 'response does not contain the expected text'; exit 1; }" : '';
  return "if command -v curl >/dev/null 2>&1; then $curl; else $wget; fi$grep";
}

/** docker run options added to the new instance so Traefik merges it with the old one, plus a healthcheck: the one configured in Settings
 *  (overrides the image's), else an automatic probe when the image has none. Shell-escaped for the host shell. */
function traefik_inject(array $labels, string $name, array $exposedPorts, bool $hasHealth, ?array $hc = null): array {
  $hc ??= healthcheck_for('', []);
  $opts = []; $port = traefik_port($labels, $name, $exposedPorts); $portLabelDone = [];
  foreach (traefik_routers($labels) as $r) {
    if ($r['service'] !== '') continue;
    $s = traefik_service($labels, $name, $r['proto']);
    if ($s === null) continue;                    // Traefik drops such routers: eligibility already refused this container
    $opts[] = '-l '.escapeshellarg("traefik.{$r['proto']}.routers.{$r['name']}.service=$s");
    // no port label for this service+proto: the old instance is routed to the lowest exposed port, mirror that
    $key = "traefik.{$r['proto']}.services.$s.loadbalancer.server.port";
    if ($exposedPorts && !isset($labels[$key]) && !isset($portLabelDone[$key])) { $portLabelDone[$key] = true; $opts[] = '-l '.escapeshellarg("$key=".min($exposedPorts)); }
  }
  $probePort = $hc['port'] !== '' ? $hc['port'] : (string)$port;
  if (($hc['path'] !== '' || !$hasHealth) && $probePort !== '')
    array_push($opts, '--health-cmd='.escapeshellarg(health_cmd($hc, $probePort)),
               "--health-interval={$hc['interval']}s", "--health-timeout={$hc['timeout']}s", "--health-retries={$hc['retries']}", "--health-start-period={$hc['start']}s");
  return $opts;
}

/** Post Arguments are appended raw after the quoted image (xmlToCommand). A `docker network connect <net> <name>` there targets the
 *  running container by name: point it at the new instance instead. Only whole names after the image are touched. */
function postargs_for_new(string $cmd, string $quotedRepo, string $name, string $new): string {
  $pos = strrpos($cmd, $quotedRepo);
  if ($pos === false) return $cmd;
  $cut  = $pos + strlen($quotedRepo);
  return substr($cmd, 0, $cut).preg_replace('/(?<![\w.-])'.preg_quote($name, '/').'(?![\w.-])/', $new, substr($cmd, $cut));
}

/** Whether a notification of the given Unraid importance (normal|warning|alert) is enabled in the settings. */
function notify_wanted(string $importance, array $cfg): bool {
  $key = ['normal'=>'NOTIFY', 'warning'=>'NOTIFY_WARNING', 'alert'=>'NOTIFY_ERROR'][$importance] ?? 'NOTIFY_ERROR';
  return ($cfg[$key] ?? 'yes') !== 'no';
}

/** Containers checked in Settings (comma-separated INCLUDE key) get the zero-downtime update; every other container uses the native update. */
function rolling_included(string $name, array $cfg): bool {
  return in_array($name, array_filter(array_map('trim', explode(',', $cfg['INCLUDE'] ?? ''))), true);
}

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

  // --- traefik_service (what a router without .service binds to) ---
  $t(traefik_service([], 'My_App', 'http') === 'My-App', 'service: nothing declared -> Normalize(name)');
  $t(traefik_service(['traefik.http.services.nextcloud.loadbalancer.server.port'=>'8080'], 'Nextcloud', 'http') === 'nextcloud', 'service: the single declared one wins over Normalize(name)');
  $t(traefik_service(['traefik.tcp.services.db.loadbalancer.server.port'=>'5432'], 'app', 'http') === 'app', 'service: a service declared on another proto is ignored');
  $t(traefik_service(['traefik.http.services.a.loadbalancer.server.port'=>'1', 'traefik.http.services.b.loadbalancer.server.port'=>'2'], 'app', 'http') === null, 'service: several declared -> Traefik drops a router without .service');

  // --- exposed_ports / traefik_port ---
  $t(exposed_ports(['443/tcp'=>[], '80/tcp'=>[]]) === ['80', '443'], 'exposed: sorted numerically');
  $t(exposed_ports(['80/tcp'=>[], '80/udp'=>[]]) === ['80'], 'exposed: deduplicated');
  $t(exposed_ports(null) === null && exposed_ports([]) === [], 'exposed: null and empty');
  $t(traefik_port(['traefik.http.services.demo.loadbalancer.server.port'=>'8080'], 'demo', ['80']) === '8080', 'port: label for the default service wins');
  $t(traefik_port(['traefik.http.services.nextcloud.loadbalancer.server.port'=>'8080'], 'Nextcloud', ['80']) === '8080', 'port: declared service named differently from the container');
  $t(traefik_port(['traefik.http.services.a.loadbalancer.server.port'=>'1', 'traefik.http.services.b.loadbalancer.server.port'=>'2'], 'app', ['80']) === '80', 'port: several declared services -> no default service, lowest exposed port');
  $t(traefik_port(['traefik.http.services.app.loadbalancer.server.port'=>'http'], 'app', ['80']) === '80', 'port: non-numeric label value ignored');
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
  $multi = ['labels'=>$ok['labels'] + ['traefik.http.services.x.loadbalancer.server.port'=>'80', 'traefik.http.services.y.loadbalancer.server.port'=>'81']] + $ok;
  $t(count(traefik_eligible($multi, 'Demo', ['80'])) === 1 && str_contains(traefik_eligible($multi, 'Demo', ['80'])[0], 'several Traefik services'), 'blocked: several declared services and a router without .service');
  $t(traefik_eligible(['labels'=>$multi['labels'] + ['traefik.http.routers.a.service'=>'x']] + $ok, 'Demo', ['80']) === [], 'eligible: several services but every router names one');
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
  $t(count($o) === 5 && str_starts_with($o[0], "--health-cmd='nc -z 127.0.0.1 3000 || ") && array_slice($o, 1) === ['--health-interval=5s', '--health-timeout=3s', '--health-retries=3', '--health-start-period=5s'], 'inject: healthcheck on the explicit service port');
  $o = traefik_inject(['traefik.http.routers.a.rule'=>'r'], 'app', ['80'], false);
  $t(count($o) === 7 && str_contains($o[2], 'bash -c '."'\\''".'echo > /dev/tcp/127.0.0.1/80'."'\\''"), 'inject: healthcheck chain ends with bash /dev/tcp, quotes escaped for the shell');
  $t(traefik_inject(['traefik.http.routers.a.rule'=>'r'], 'app', [], false) === ["-l 'traefik.http.routers.a.service=app'"], 'inject: no port known = no port label, no healthcheck (eligibility already refused it)');
  $o = traefik_inject(['traefik.http.routers.x.rule'=>'r', 'traefik.http.services.nextcloud.loadbalancer.server.port'=>'8080'], 'Nextcloud', ['80'], true);
  $t($o === ["-l 'traefik.http.routers.x.service=nextcloud'"], 'inject: binds to the declared service, whose port label is already there');
  $o = traefik_inject(['traefik.http.routers.a.rule'=>'r', 'traefik.tcp.services.db.loadbalancer.server.port'=>'5432'], 'app', ['80'], true);
  $t($o === ["-l 'traefik.http.routers.a.service=app'", "-l 'traefik.http.services.app.loadbalancer.server.port=80'"], 'inject: a service declared on another proto leaves the http default service alone');
  $o = traefik_inject(['traefik.http.routers.a.rule'=>'r', 'traefik.http.services.x.loadbalancer.server.port'=>'80', 'traefik.http.services.y.loadbalancer.server.port'=>'81'], 'app', ['80'], true);
  $t($o === [], 'inject: several declared services -> router skipped (eligibility already refused it)');

  // --- healthcheck_for / health_cmd (per-container HTTP healthcheck from Settings) ---
  $enc = fn(array $a) => base64_encode(json_encode($a));
  $d = healthcheck_for('app', []);
  $t($d === ['path'=>'', 'scheme'=>'http', 'port'=>'', 'code'=>'', 'text'=>'', 'interval'=>5, 'timeout'=>3, 'retries'=>3, 'start'=>5], 'healthcheck: defaults when nothing is configured');
  $t(healthcheck_for('app', ['HEALTHCHECKS'=>'not base64 json']) === $d, 'healthcheck: garbage cfg gives defaults');
  $h = healthcheck_for('app', ['HEALTHCHECKS'=>$enc(['app'=>['path'=>'api/health', 'scheme'=>'https', 'port'=>'3000', 'code'=>'204', 'text'=>'OK', 'interval'=>'1', 'timeout'=>'2', 'retries'=>'10', 'start'=>'0']])]);
  $t($h['path'] === '/api/health' && $h['scheme'] === 'https' && $h['port'] === '3000' && $h['code'] === '204' && $h['text'] === 'OK', 'healthcheck: fields read, path gets its leading slash');
  $t($h['interval'] === 1 && $h['timeout'] === 2 && $h['retries'] === 10 && $h['start'] === 0, 'healthcheck: timing as ints, 0 allowed');
  $h = healthcheck_for('app', ['HEALTHCHECKS'=>$enc(['app'=>['scheme'=>'ftp', 'port'=>'80a', 'code'=>'ok', 'interval'=>'-1', 'timeout'=>'x']])]);
  $t($h['scheme'] === 'http' && $h['port'] === '' && $h['code'] === '' && $h['interval'] === 5 && $h['timeout'] === 3, 'healthcheck: invalid values fall back');
  $t(healthcheck_for('other', ['HEALTHCHECKS'=>$enc(['app'=>['path'=>'/x']])])['path'] === '', 'healthcheck: per container');
  $t(healthchecks_decode(['HEALTHCHECKS'=>$enc(['app'=>['path'=>'/x']])]) === ['app'=>['path'=>'/x']] && healthchecks_decode([]) === [], 'healthchecks_decode: raw values');
  $c = health_cmd($d, '80');
  $t(str_starts_with($c, 'nc -z 127.0.0.1 80 || wget'), 'health_cmd: no path = automatic tcp/http probe');
  $c = health_cmd(['path'=>'/api/health', 'scheme'=>'http', 'port'=>'', 'code'=>'', 'text'=>'', 'interval'=>5, 'timeout'=>3, 'retries'=>3, 'start'=>5], '8080');
  $t(str_contains($c, "curl -ks -o /tmp/rolling.hc -w '%{http_code}' --max-time 3 'http://127.0.0.1:8080/api/health'") && str_contains($c, 'case "$r" in 2*|3*)') && str_contains($c, "wget -q -T 3 -O /tmp/rolling.hc 'http://127.0.0.1:8080/api/health'") && !str_contains($c, 'grep'), 'health_cmd: path on the detected port, 2xx/3xx accepted, no text check');
  $c = health_cmd(['path'=>'/', 'scheme'=>'https', 'port'=>'3000', 'code'=>'301', 'text'=>"it's up", 'interval'=>5, 'timeout'=>9, 'retries'=>3, 'start'=>5], '80');
  $t(str_contains($c, "'https://127.0.0.1:3000/'") && str_contains($c, '[ "$r" = 301 ]') && str_contains($c, '--no-check-certificate') && str_contains($c, "grep -q 'it'\\''s up' /tmp/rolling.hc") && str_contains($c, "expected code 301 needs curl") && str_contains($c, '--max-time 9'), 'health_cmd: https, explicit port, exact code, text with a quote, wget cannot check a non-2xx code');
  $hc = healthcheck_for('app', ['HEALTHCHECKS'=>$enc(['app'=>['path'=>'/health', 'interval'=>'2', 'timeout'=>'1', 'retries'=>'4', 'start'=>'8']])]);
  $o = traefik_inject(['traefik.http.routers.a.rule'=>'r', 'traefik.http.routers.a.service'=>'svc', 'traefik.http.services.svc.loadbalancer.server.port'=>'3000'], 'app', ['80'], true, $hc);
  $t(count($o) === 5 && str_starts_with($o[0], "--health-cmd='if command -v curl") && str_contains($o[0], '127.0.0.1:3000/health') && array_slice($o, 1) === ['--health-interval=2s', '--health-timeout=1s', '--health-retries=4', '--health-start-period=8s'], 'inject: a configured path overrides the image healthcheck and carries the timing');
  $hc = healthcheck_for('app', ['HEALTHCHECKS'=>$enc(['app'=>['interval'=>'10']])]);
  $o = traefik_inject(['traefik.http.routers.a.rule'=>'r'], 'app', ['80'], false, $hc);
  $t(count($o) === 7 && str_starts_with($o[2], "--health-cmd='nc -z 127.0.0.1 80") && $o[3] === '--health-interval=10s', 'inject: timing applies to the automatic probe too');
  $t(traefik_inject([], 'app', ['80'], true, $hc) === [], 'inject: timing alone does not inject a healthcheck when the image has one');

  // --- postargs_for_new (Post Arguments naming the container, e.g. `&& docker network connect mariadb WordPress`) ---
  $c = "docker create --name='WordPress' -l 'a'='WordPress' 'img:latest' && docker network connect mariadb WordPress && docker network connect redis WordPress";
  $t(postargs_for_new($c, "'img:latest'", 'WordPress', 'WordPress.new') === "docker create --name='WordPress' -l 'a'='WordPress' 'img:latest' && docker network connect mariadb WordPress.new && docker network connect redis WordPress.new", 'postargs: name replaced after the image only');
  $t(postargs_for_new("docker create --name='X' 'img:latest'", "'img:latest'", 'X', 'X.new') === "docker create --name='X' 'img:latest'", 'postargs: none, unchanged');
  $t(postargs_for_new("docker create 'img' ; echo WordPressX WordPress-2 a.WordPress WordPress", "'img'", 'WordPress', 'WordPress.new') === "docker create 'img' ; echo WordPressX WordPress-2 a.WordPress WordPress.new", 'postargs: whole names only');
  $t(postargs_for_new("docker create 'other' && docker network connect n X", "'img'", 'X', 'X.new') === "docker create 'other' && docker network connect n X", 'postargs: image not found, unchanged');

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
