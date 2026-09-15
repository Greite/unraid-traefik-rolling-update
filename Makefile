NAME    := traefik.rolling.update
-include local.mk   # local values not version-controlled (e.g. BGHOST = a real subdomain with a certificate)
HOST    ?= unraid
PLUGDIR := usr/local/emhttp/plugins/$(NAME)
SRC     := source/$(NAME)/$(PLUGDIR)
TPL     := /boot/config/plugins/dockerMan/templates-user
DM      := /usr/local/emhttp/plugins/dynamix.docker.manager/scripts
BGHOST  ?= rollingbg.test
HOSTHDR ?= $(BGHOST)
PORT    ?= 4443
SCHEME  ?= https
VERSION ?= $(shell date +%Y.%m.%d)
PORTS   ?=
LABELS  ?=
HEALTH  ?=
CT      ?= RollingBG
ifeq ($(PORTS),1)
PORTLINE := <Config Name="HTTP" Target="80" Default="18081" Mode="tcp" Description="" Type="Port" Display="always" Required="false" Mask="false">18081</Config>
endif
PORTLABEL := <Config Name="service port" Target="traefik.http.services.rollingbg.loadbalancer.server.port" Default="" Mode="" Description="" Type="Label" Display="always" Required="false" Mask="false">80</Config>
ifeq ($(LABELS),1)
SERVICELINES := <Config Name="router service" Target="traefik.http.routers.rollingbg.service" Default="" Mode="" Description="" Type="Label" Display="always" Required="false" Mask="false">rollingbg</Config>$(PORTLABEL)
endif
# a declared service without routers.*.service: the router binds to it, not to Normalize(RollingBG)
ifeq ($(LABELS),port)
SERVICELINES := $(PORTLABEL)
endif
ifeq ($(HEALTH),fail)
EXTRA := --health-cmd=false --health-interval=5s
endif

.PHONY: deploy selftest testct testbg select measure testclean build checkbadge

deploy: ## rsync the plugin to the server's RAM disk (lost on reboot) + initial cfg
	rsync -a --delete $(SRC)/ $(HOST):/$(PLUGDIR)/
	ssh $(HOST) 'mkdir -p /boot/config/plugins/$(NAME); [ -f /boot/config/plugins/$(NAME)/$(NAME).cfg ] || cp /$(PLUGDIR)/default.cfg /boot/config/plugins/$(NAME)/$(NAME).cfg'

selftest: ## self-test of the pure functions, no Docker required
	php $(SRC)/include/rolling.php

testct: ## disposable RollingTest container (bridge, port 18080) with a simulated "update ready"
	ssh $(HOST) 'cat > $(TPL)/my-RollingTest.xml' < tests/templates/my-RollingTest.xml
	ssh $(HOST) 'docker rm -f RollingTest RollingTest.rollback RollingTest.new >/dev/null 2>&1; docker pull -q nginx:1.27.0-alpine >/dev/null && docker tag nginx:1.27.0-alpine nginx:stable-alpine && $(DM)/rebuild_container RollingTest >/dev/null; docker start RollingTest >/dev/null && php -r '"'"'$$docroot="/usr/local/emhttp"; require "$$docroot/plugins/dynamix.docker.manager/include/DockerClient.php"; $$s=DockerUtil::loadJSON($$dockerManPaths["update-status"]); unset($$s["library/nginx:stable-alpine"]); DockerUtil::saveJSON($$dockerManPaths["update-status"],$$s); (new DockerTemplates())->getAllInfo(true);'"'"' >/dev/null; docker ps --filter name=^RollingTest$$ --format "{{.Names}} {{.Status}} {{.Image}}"'

# @EXTRA@ = ExtraParams, <!--PORT--> = a published host port, <!--SERVICE--> = the traefik service labels (LABELS=)
bgtpl = sed -e 's|@BGHOST@|$(BGHOST)|' -e 's|@EXTRA@|$(1)|' -e 's|<!--PORT-->|$(PORTLINE)|' -e 's|<!--SERVICE-->|$(SERVICELINES)|' tests/templates/my-RollingBG.xml | ssh $(HOST) 'cat > $(TPL)/my-RollingBG.xml'

testbg: ## disposable RollingBG container (frontend, Traefik) with a simulated "update ready"; LABELS=1 adds router service + service port labels, LABELS=port adds only the service port label (router without .service), HEALTH=fail forces an unhealthy probe, PORTS=1 publishes a host port
	$(call bgtpl,)
	ssh $(HOST) 'docker rm -f RollingBG RollingBG.rollback RollingBG.new >/dev/null 2>&1; docker pull -q nginx:1.27.0-alpine >/dev/null && docker tag nginx:1.27.0-alpine nginx:stable-alpine && $(DM)/rebuild_container RollingBG >/dev/null; docker start RollingBG >/dev/null && php -r '"'"'$$docroot="/usr/local/emhttp"; require "$$docroot/plugins/dynamix.docker.manager/include/DockerClient.php"; $$s=DockerUtil::loadJSON($$dockerManPaths["update-status"]); unset($$s["library/nginx:stable-alpine"]); DockerUtil::saveJSON($$dockerManPaths["update-status"],$$s); (new DockerTemplates())->getAllInfo(true);'"'"' >/dev/null; docker ps --filter name=^RollingBG$$ --format "{{.Names}} {{.Status}} {{.Image}}"'
	$(call bgtpl,$(EXTRA))   # EXTRA lands on the template only after the old instance is built: it must stay healthy for Traefik

select: ## adds CT (default RollingBG) to INCLUDE in the plugin cfg on the server; HPATH=/path [HCODE= HTEXT=] also sets its healthcheck (no HPATH = healthcheck cleared)
	ssh $(HOST) 'f=/boot/config/plugins/$(NAME)/$(NAME).cfg; php -r '"'"'$$f=$$argv[1]; $$c=parse_ini_file($$f) ?: []; $$l=array_filter(array_map("trim", explode(",", $$c["INCLUDE"] ?? ""))); $$l[]=$$argv[2]; $$c["INCLUDE"]=implode(",", array_unique($$l)); $$h=json_decode(base64_decode($$c["HEALTHCHECKS"] ?? ""), true) ?: []; unset($$h[$$argv[2]]); if ($$argv[3] !== "") $$h[$$argv[2]]=array_filter(["path"=>$$argv[3], "code"=>$$argv[4], "text"=>$$argv[5]]); $$c["HEALTHCHECKS"]=$$h ? base64_encode(json_encode($$h)) : ""; $$o=""; foreach ($$c as $$k=>$$v) $$o.="$$k=\"$$v\"\n"; file_put_contents($$f, $$o); echo "INCLUDE=", $$c["INCLUDE"], " HEALTHCHECKS=", json_encode($$h), "\n";'"'"' $$f $(CT) "$(HPATH)" "$(HCODE)" "$(HTEXT)"'

measure: ## 60 s of requests every 100 ms from the host; prints requests= failures=
	ssh $(HOST) 'end=$$((SECONDS+60)); ko=0; n=0; while [ $$SECONDS -lt $$end ]; do c=$$(curl -sk --resolve $(HOSTHDR):$(PORT):127.0.0.1 -o /dev/null -m 2 -w "%{http_code}" $(SCHEME)://$(HOSTHDR):$(PORT)/); n=$$((n+1)); [ "$$c" = 200 ] || ko=$$((ko+1)); sleep 0.1; done; echo "requests=$$n failures=$$ko"'

testclean: ## removes test containers, templates and image
	ssh $(HOST) 'docker rm -f RollingTest RollingTest.rollback RollingTest.new RollingBG RollingBG.rollback RollingBG.new >/dev/null 2>&1; rm -f $(TPL)/my-RollingTest.xml $(TPL)/my-RollingBG.xml; docker image rm nginx:1.27.0-alpine >/dev/null 2>&1; true'

build: ## builds dist/$(NAME)-$(VERSION).txz + .md5 locally (releases are cut by the GitHub "Release" workflow, which bumps the .plg)
	bash scripts/build.sh $(VERSION)

checkbadge: ## page-logic update status of a container (what the Docker tab shows), e.g. make checkbadge CT=RollingTest
	ssh $(HOST) 'php -r '"'"'$$docroot="/usr/local/emhttp"; require "$$docroot/plugins/dynamix.docker.manager/include/DockerClient.php"; $$i=(new DockerTemplates())->getAllInfo(); echo "$(CT) updated=", var_export($$i["$(CT)"]["updated"] ?? "absent", true), "\n";'"'"''
