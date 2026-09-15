# Docker Rolling Update for Traefik - Design v2

Date : 2026-09-14
Remplace : `2026-08-28-traefik-rolling-update-v1-design.md` (v1, historique ; les
faits Unraid 7.3.2 du §2 et le flux blue/green du §4bis y restent valables).
Plugin : `traefik.rolling.update` (id inchangé), nom affiché
« Docker Rolling Update for Traefik ».

## 1. Objectif

Mettre à jour **sans coupure** les containers Unraid qui sont derrière
**Traefik (provider Docker)**, sans rien configurer d'autre que **cocher le
container** dans la page Settings. Aucun label `rolling.*`, aucun label Traefik
supplémentaire, aucun healthcheck à ajouter : le plugin injecte lui-même ce qui
manque sur l'instance temporaire.

Tout ce qui n'est pas coché est mis à jour par le flux **natif** d'Unraid,
intact.

### Ce qui disparaît par rapport à la v1

- Le mode sûr (stop → start + porte de santé + rollback) pour tous les
  containers. Non coché = natif.
- Les labels `rolling.strategy|probe|timeout|grace`, les sondes `running`,
  `http://`, `tcp://`, `none`, la période de grâce.
- Les réglages `ENABLED`, `GRACE`, `EXCLUDE` (remplacé par `INCLUDE`).
- Le tableau des labels dans la page Settings.

### Non-objectifs

- Auto-update planifié (cron), autres proxies que Traefik, dépendants
  `--network container:X`, rollback a posteriori : inchangés (v1 §1).
- Vérifier que l'application tolère deux instances simultanées sur les mêmes
  données : impossible côté plugin. Cocher le container vaut acceptation ; une
  phrase le dit sous la liste.

## 2. Flux d'un container coché

Identique au blue/green v1 §4bis, avec l'injection du §3 en plus :

1. Template → `xmlToCommand` → pull (rien n'est touché si le pull échoue).
2. Éligibilité re-vérifiée (§4). Non éligible → `update_native` avec la raison
   dans la modale + notification `warning` (le container est coché mais ne
   peut pas être roulé : l'utilisateur doit le savoir).
3. Un `<nom>.new` résiduel est supprimé d'office.
4. `docker run -d` du template sous le nom `<nom>.new`, **plus** les options
   injectées (§3). Même technique que v1 : remplacement du premier
   `--name='<nom>'` et insertion des options juste derrière.
5. Attente `healthy` (inspect toutes les 2 s, `TIMEOUT` global). `unhealthy`,
   sortie du container ou délai dépassé → **rollback sans coupure** : logs du
   `.new` dans la modale, `rm -f <nom>.new`, image restaurée (re-tag + rmi
   best-effort), `reloadUpdateStatus`, notification `alert`. L'ancienne
   instance n'a jamais été touchée.
6. `healthy` → Traefik répartit déjà. Stop gracieux de l'ancienne,
   `rename <nom> <nom>.rollback`, `rename <nom>.new <nom>`, `addRoute`,
   `rm <nom>.rollback`, suppression de l'ancienne image, `forget_webui_info`,
   notification `normal` (ou `warning` si des avertissements ont été loggés).
   Un rename en échec → `rollback_bg` v1 (rename inverse, `docker start` de
   l'ancienne, `rm -f .new`).

Le résultat final porte les labels et le healthcheck injectés (ils étaient sur
`.new`) : le Docker tab affiche `(healthy)`, et l'update suivant réinjecte
la même chose. Le template n'est jamais modifié.

## 3. Injection automatique (ce qui rend « zéro label » possible)

Calculée par une fonction pure `traefik_inject(labels, name, exposedPorts,
hasHealth)` qui renvoie la liste des options `docker run` à ajouter (vide si
rien ne manque).

### 3.1 Router sans `service` explicite

Traefik ne crée le service par défaut nommé d'après le **nom du container
normalisé** (`provider.Normalize` : toute suite de caractères non
alphanumériques → `-`) que si le container **ne déclare aucun label
`traefik.<proto>.services.*` pour ce protocole** (`buildServiceConfiguration` :
`if len(configuration.Services) == 0`, par protocole). S'il en déclare
exactement un, un router sans `.service` est lié à **ce** service ; s'il en
déclare plusieurs, Traefik **supprime** le router. Deux containers
(`portfolio`, `portfolio.new`) définissant le même router avec deux services
différents → conflit → router supprimé → coupure. Le plugin aligne donc la
**nouvelle** instance sur ce que l'ancienne fait implicitement :

- `S` = `traefik_service(labels, nom, proto)` : l'**unique** service déclaré
  pour ce protocole, sinon `Normalize(<nom>)` (`My_App` → `My-App`). Plusieurs
  services déclarés pour le protocole d'un router sans `.service` = non
  éligible (§4) : Traefik lui-même supprimerait le router.
- `P` = valeur de `traefik.<proto>.services.<S>.loadbalancer.server.port` si
  le label existe, sinon le **plus petit** port exposé de l'image (règle
  Traefik ; aucun port exposé et pas de label = non éligible, §4).
- Pour chaque router `traefik.<proto>.routers.<r>.*` sans `.service` :
  `-l traefik.<proto>.routers.<r>.service=S`.
- Une fois, si absent : `-l traefik.<proto>.services.S.loadbalancer.server.port=P`.

Résultat : router identique sur les deux instances, service `S` défini par
l'ancienne (implicite) et la nouvelle (explicite), serveurs fusionnés. Les
routers qui ont déjà un `.service` explicite ne sont pas touchés (le port du
service correspondant est requis dans le template, comme en v1).

### 3.2 Healthcheck absent

Traefik 3 ignore les containers `starting`/`unhealthy` : sans healthcheck il
enverrait du trafic à une instance en plein boot. Si l'image n'a pas de
`HEALTHCHECK` (`Config.Healthcheck` absent ou `Test[0] = NONE`) et que
`ExtraParams` n'a pas de `--health-cmd`, le plugin ajoute :

```
--health-cmd 'nc -z 127.0.0.1 P || wget -q -O /dev/null http://127.0.0.1:P/ || curl -fs -o /dev/null http://127.0.0.1:P/ || bash -c "echo > /dev/tcp/127.0.0.1/P"'
--health-interval 5s --health-retries 3 --health-start-period 5s
```

Le premier outil présent dans l'image gagne. Image sans aucun d'eux
(distroless) → jamais `healthy` → rollback sans coupure au bout de `TIMEOUT`
avec le message : « no probe tool in the image (nc/wget/curl/bash): add
`--health-cmd` to Extra Parameters ». Sans `sh` dans l'image, `docker run`
échoue de la même manière (rollback). `wget`/`curl` échouent sur un code HTTP
d'erreur (401 sur une page d'accueil protégée, par exemple) : `nc` est testé en
premier justement parce qu'il ne regarde que le port.

### 3.3 Healthcheck configuré dans Settings (ajout du 2026-09-14, après-midi)

Chaque container coché peut avoir son propre check HTTP, à la Coolify : `scheme`
(http/https), `port` (vide = port routé par Traefik), `path`, `code` attendu
(vide = tout 2xx ou 3xx, une redirection = application debout), `text` attendu (sous-chaîne, optionnel), et le timing
`interval`/`timeout`/`retries`/`start` (défauts 5/3/3/5 s). Non repris de
Coolify : la méthode (GET seulement) et l'hôte (toujours `127.0.0.1`, la sonde
tourne dans le container).

- `path` renseigné → `--health-cmd` injecté **même si l'image a un
  HEALTHCHECK** (la config explicite prime) : `curl -ks` sur
  `scheme://127.0.0.1:port/path`, code vérifié, puis `grep` du texte ; sans
  `curl`, repli `wget` (succès = 2xx ; un code attendu non-2xx échoue avec le
  message « expected code X needs curl in the image »). Chaque échec écrit sa
  raison sur stdout (`HTTP 404, expected 200`…), reprise dans le message de
  rollback via `Health.Log`.
- Post Arguments du template : `xmlToCommand` les colle après l'image ; un
  `docker network connect <net> <nom>` y vise l'ancienne instance par son nom
  (« endpoint with name <nom> already exists ») → `postargs_for_new(cmd,
  image, nom, nom.new)` remplace le nom entier après l'image ; `docker rename`
  renomme ensuite les endpoints.
- `path` vide → §3.2 inchangé ; les 4 champs de timing s'appliquent à tout
  healthcheck injecté par le plugin (auto ou configuré), jamais à celui de
  l'image.
- Stockage : une seule clé cfg `HEALTHCHECKS` = base64 d'un JSON
  `{nom: {champs non vides}}` (le format cfg d'Unraid n'accepte pas de
  guillemets imbriqués). Fonctions pures : `healthchecks_decode(cfg)` (brut,
  pour le formulaire), `healthcheck_for(name, cfg)` (défauts appliqués),
  `health_cmd(hc, port)` ; `traefik_inject(labels, name, exposedPorts,
  hasHealth, hc)`.
- UI : le motif natif d'Unraid (bandeau `<div class="title">` + lignes
  `dl/dt/dd`, un champ par ligne) : un panneau « Global » (timeout,
  notifications), puis un panneau par container derrière Traefik. Bandeau =
  icône + nom + résumé à droite (« native update », « zero downtime, automatic
  probe » ou `zero downtime, GET scheme://127.0.0.1:port/path → code`,
  recalculé en JS). Première ligne « Zero-downtime update : Yes/No » ; si Yes,
  les 9 lignes du healthcheck (path, scheme, port, code, text, interval,
  timeout, retries, start). Container bloqué : une seule ligne « Not
  possible : raison ». Les sections sont émises en HTML par le PHP : le
  markdown de la page est converti **avant** l'évaluation PHP, et le
  traducteur `_(…)_` travaille par ligne (jamais deux marqueurs autour de code
  PHP sur une même ligne). Apply/Done dans un `<span class="inline-block">`
  comme les pages natives.

## 4. Éligibilité

Fonction pure `traefik_eligible(info, name, exposedPorts)` qui renvoie
la liste des raisons de blocage (vide = éligible). Utilisée par la page
Settings (grisé + raison) et par le script (repli natif + raison).

Apparaît dans la liste : un container dont le template a au moins un label
`traefik.<proto>.routers.<r>.*` ou `traefik.enable=true`. Les autres
n'apparaissent pas.

| Raison de blocage | Vérification | Pourquoi |
|---|---|---|
| Port host publié | `<Config Type="Port">` dans le template, ou `-p`/`--publish` dans `ExtraParams` | un port host n'a qu'un propriétaire ; derrière Traefik il ne sert qu'au bouton WebUI : le retirer du template (mettre l'URL publique dans `WebUI`) |
| IP fixe | `<MyIP>` non vide, ou `--ip`/`--ip6` dans `ExtraParams` | idem |
| Réseau `host`, `none`, `container:*` | `<Network>` | deux instances impossibles / Traefik ne joint pas |
| Tailscale actif | `<TailscaleEnabled>` = `true` | sidecar lié au nom |
| Port de service indéterminable | un router sans `.service`, aucun label `server.port` pour `S`, et aucun port exposé | Traefik lui-même ne saurait pas router l'ancienne instance |
| Plusieurs services déclarés | un router sans `.service` alors que le template déclare plusieurs `traefik.<proto>.services.*` pour ce protocole | Traefik supprime ces routers : « add `traefik.<proto>.routers.<r>.service=<service>` » |
| Aucun router | `traefik.enable=true` sans `traefik.*.routers.*` | rien à fusionner |

`exposedPorts` vient de `Config.ExposedPorts` du container courant
(`getContainerDetails`), qui inclut les `EXPOSE` de l'image et les `--expose`.
Container inexistant → non vérifiable → considéré éligible (le script
re-vérifie sur l'image après le pull). Le réseau `bridge` par défaut est
accepté : si Traefik ne le joignait pas, le container ne fonctionnerait déjà
pas sous Traefik.

Un container coché puis devenu non éligible (port ajouté au template) reste
coché : le script le passe en natif avec la raison, notification `warning`.

## 5. Configuration

`/boot/config/plugins/traefik.rolling.update/traefik.rolling.update.cfg` :

| Clé | Défaut | Description |
|---|---|---|
| `INCLUDE` | vide | Noms cochés, séparés par des virgules. Vide = plugin inactif (la page Docker n'injecte pas la surcharge JS). |
| `TIMEOUT` | `120` | Délai max d'attente de `healthy` (s), min 5 |
| `HEALTHCHECKS` | vide | Healthchecks HTTP par container (§3.3), base64 JSON |
| `NOTIFY` | `yes` | Notification `normal` sur succès sans avertissement |
| `NOTIFY_WARNING` | `yes` | Notification `warning` : succès avec avertissements, container coché passé en natif |
| `NOTIFY_ERROR` | `yes` | Notification `alert` : rollback, update ignoré (pull échoué, template absent, `.rollback` résiduel), intervention manuelle |

Le post-install du `.plg` copie `default.cfg` si absent : une installation
existante garde son `.cfg` v1 avec `EXCLUDE`/`ENABLED`/`GRACE`, clés ignorées,
`INCLUDE` absent = rien de coché. **Migration voulue** : après l'update du
plugin, rien n'est roulé tant que l'utilisateur n'a pas coché ses containers
(la sémantique s'est inversée, on ne devine pas).

## 6. UI

### `RollingUpdateSettings.page` (`Menu="Utilities"`, `Title="Docker Rolling Update for Traefik"`)

- Liste des containers détectés (§4), une case par container. Éligible :
  cochable, coché si dans `INCLUDE`. Bloqué : case désactivée, nom grisé,
  raison(s) en petit à côté. Aucun détecté : « No container with Traefik labels
  found ». Liens « Select all » / « Select none » (éligibles seulement).
- Sous la liste : « Checked containers are updated with zero downtime: a new
  instance starts alongside the old one, Traefik switches over once it is
  healthy. The application must tolerate two instances running on the same data
  for a few seconds. Unchecked containers use the native Unraid update. »
- Par container coché : le bloc healthcheck HTTP (§3.3).
- `TIMEOUT`, les 3 `NOTIFY*`, Apply/Done côte à côte. Rien d'autre.
- Soumission : `INCLUDE` = noms cochés (hidden, rempli en JS comme aujourd'hui).

### `RollingUpdate.Docker.page` (`Menu="Docker"`)

Injecté seulement si `INCLUDE` est non vide. Le PHP émet la liste dans le JS
(`var rollingCts = [...]`), puis :

- `updateContainer(nom)` : `nom ∈ rollingCts` → swal puis
  `openDocker('rolling_update <nom>')` ; sinon → la fonction **native
  d'origine** (sauvegardée avant la surcharge).
- `updateAll()` : collecte native (`docker[i].update==1`) ; aucun nom dans
  `rollingCts` → `updateAll` natif d'origine ; sinon
  `openDocker('rolling_update a*b*c')` avec **tous** les noms, le script
  traite les non cochés via `update_native` (une seule modale, un seul
  `_DONE_`).

### `README.md`

Première ligne en gras = « Docker Rolling Update for Traefik » ; description
réécrite : cocher, c'est tout.

## 7. Code

`scripts/rolling_update` (PHP CLI) - conservé : helpers nchan (verbatim GPL),
`write/log_*`, `dk`, `ct_exists`, `image_has_health`, `container_logs`,
`forget_webui_info`, `notify_unraid`, `abort_handler`, `tailscale_wrap`,
`connect_extra`, `wait_healthy` (réduit au seul type `health`),
`restore_image`, `rollback_bg`, `update_bluegreen` (+ insertion des options
injectées), `update_native`, `finish_ok`, boucle principale et résumé.
Supprimé : `update_safe`, `rollback_safe`, `network_driver`, les branches
`running`/`http`/`tcp`/`none` de `wait_healthy`. `update_one` :

```
template → pull → coché ? (rolling_included) → éligible ? (traefik_eligible)
  non coché      → update_native('not selected in Settings'), pas de notification
  non éligible   → update_native(raison), log_warn, notification warning
  éligible       → options = traefik_inject(...) → update_bluegreen(u, options)
```

`include/rolling.php` (pur) - conservé : `template_info`, `extra_has_health`,
`notify_wanted`, `rolling_selftest`. Ajouté : `traefik_normalize(name)`,
`traefik_routers(labels)` (routers par proto avec leur `service`),
`traefik_service(labels, name, proto)` (le service auquel un router sans
`.service` est lié, `null` si plusieurs sont déclarés), `exposed_ports(map)`,
`traefik_port(labels, name, exposedPorts)`, `traefik_inject(labels, name,
exposedPorts, hasHealth)`, `traefik_eligible(info, name, exposedPorts)`,
`rolling_included(name, cfg)`. Supprimé : `resolve_probe`,
`traefik_missing`, `check_bluegreen`, `rolling_excluded`.

La page Settings et le script partagent `traefik_eligible` ; la page calcule
`exposedPorts` via `DockerClient`.

## 8. Erreurs et cas limites

Repris de v1 §8 (abort, `.rollback` résiduel, rename en échec, pull échoué,
template absent, image partagée entre containers). En plus :

- Nom de container contenant `.` ou `_` : `Normalize` s'applique (`S` peut
  différer du nom), c'est exactement ce que Traefik fait pour l'ancienne
  instance.
- Routers TCP/UDP : même injection, `traefik.tcp.services...server.port`.
- Le template définit `server.port` pour un service `X` (seul service déclaré
  du protocole) mais un router sans `.service` : Traefik lie déjà ce router à
  `X` sur les deux instances → injection de `service=X` seulement, le label de
  port existe déjà ; il ne reste que le healthcheck. Si le protocole déclare
  **plusieurs** services, non éligible (§4) : Traefik supprimerait le router.
- Container coché mais arrêté : `update_native` (rien à recouvrir, comme v1),
  pas de notification `warning` (comportement attendu).
- Healthcheck injecté et `--health-cmd` déjà présent dans `ExtraParams` :
  jamais les deux (`extra_has_health` gagne).

## 9. Tests

- `make selftest` (pur, local) : `traefik_normalize`, `traefik_routers`,
  `traefik_inject` (router sans service / avec service / port label présent /
  plusieurs routers / proto tcp / healthcheck présent ou non),
  `traefik_eligible` (chaque raison, et le cas OK), `rolling_included`,
  `template_info` (inchangé), `notify_wanted` (inchangé).
- Sur le serveur de test (containers jetables uniquement) :
  1. **Cas réel** : `make testbg` recréé avec un `RollingBG` **sans** label
     `service`, **sans** `server.port`, **sans** healthcheck (nginx expose 80
     seul), labels `traefik.enable`, `rule`, `entrypoints` seulement. Coché
     dans Settings → Update → `make measure` = 0 code ≠ 200 (tolérance : les
     requêtes en vol au stop, comme v1). Vérifier dans les logs Traefik
     l'absence de « router defined multiple times ». **Premier test à faire :
     il valide §3.1.**
  2. **Échec** : `PROBE=fail` → `--health-cmd=false` forcé en ExtraParams →
     rollback, 0 erreur dans la boucle, `.new` supprimé, badge « update
     ready », notification `alert`.
  3. **Bloqué** : `PORTS=1` → grisé dans Settings avec la raison ; forcé dans
     `INCLUDE` à la main → natif avec la raison, notification `warning`.
  4. **Non coché** : Update sur un container non coché → la modale native
     d'Unraid (titre natif, pas de mention rolling).
  5. **Update All** mixte : un coché + un non coché → une seule modale, résumé
     correct, badges à jour.

## 10. Packaging

Inchangé (v1 §10). Release datée du jour du merge, avec entrée `<CHANGES>` : « Traefik
only: check the containers in Settings, no labels needed. Safe mode removed,
unchecked containers use the native update. Existing installs: re-check your
containers (the list is now an inclusion list). »
