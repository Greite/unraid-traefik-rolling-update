**Traefik Rolling Update**

Zero-downtime updates for containers behind Traefik: check them in Settings, that is all. Update / Update All start the new version alongside the old one, Traefik switches over once it is healthy, then the old one is removed. Missing Traefik service labels and healthchecks are added automatically. Unchecked containers keep the native update.
