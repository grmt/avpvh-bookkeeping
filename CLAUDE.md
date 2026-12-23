@AGENTS.md

# Werkwijze in deze repo

- **Nooit direct op `main` committen of pushen.** `main` is op GitHub beschermd
  (branch protection, `enforce_admins: true`) — een directe push wordt door
  GitHub geweigerd, ook voor de repo-eigenaar.
- Maak voor elke wijziging een feature branch (`feature/...` of `fix/...`),
  commit daar, push die branch, en open een pull request naar `main`.
- Reviews zijn niet verplicht (required_approving_review_count: 0) — een PR
  mag door de eigenaar zelf gemerged worden, maar moet wél als PR bestaan.
- Deploy naar productie (rsync naar de server) mag vanaf een feature branch
  vóór het mergen, zoals al gebruikelijk in deze workflow — dat is losstaand
  van de git-historie.

## Productieomgeving

Deze plugin draait op **twee servers**. Een release is pas uitgerold als
beide zijn bijgewerkt:

| Server | SSH | Site | Plugin-map | WP-CLI-service |
|---|---|---|---|---|
| avpvh.nl (ook rechtspreker.nl) | `$DEPLOY_HOST` uit `.env.local` | pvh — de vereniging (testserver volgens de gedeelde CLAUDE.md) | `/opt/docker/volumes/html/wp-content-pvh/plugins/avpvh-bookkeeping` | `wpcli-pvh` |
| cimico.com (Hetzner) | `grmt@cimico.com` | company.cimico.com — bedrijfsboekhouding | `/opt/docker/volumes/html/wp-content-company/plugins/avpvh-bookkeeping` | `wpcli-company` |

- **company.cimico.com is live**: vraag vóór een deploy of wijziging
  daar. Op 2026-12-23 stond daar nog 1.54.4 (pvh: 1.64.0).
- Het deploy-commando hieronder werkt voor beide; zet per server `HOST`
  en `REMOTE_DIR`.
- **Salarisscript op cimico.com**: `bin/process-company-payroll.py` staat
  niet in de plugin (`bin/` is `export-ignore`) maar los in
  `/home/grmt/.local/share/company-payroll/automation/`, met pypdf in
  `lib/` (`sys.path` wijst daarheen). Cron draait het elk uur via
  `/opt/docker/scripts/run-job.sh company-payroll 3600 /usr/bin/python3 …
  --config …/garbo.json --scheduled`; uitvoer in `payroll.log`, de status
  in `~/docker-metrics/jobs/company-payroll.status` en in de optie
  `avbk_payroll_automation_status_<bedrijf>` van company.cimico.com.
  Het leest de salarismails (alleen-lezen IMAP), zet loonstrook en
  loonheffing in de bedrijfsboekhouding en mailt de QR-codes. Bij een
  wijziging aan het script of aan `bin/company-payroll-requirements.txt`:
  kopieer het script en installeer pypdf in `lib/`
  (`pip install --require-hashes --only-binary :all: --target lib -r …`),
  en probeer eerst `--dry-run`. Lees `garbo.json` en het mailprofiel
  niet: daar staan inloggegevens in. Op 2026-12-23 stond in `lib/` nog
  pypdf 6.21.4, terwijl de repo 7.4.2 vastlegt.

- `DEPLOY_HOST` wordt lokaal geladen uit `.env.local` (bevat `DEPLOY_HOST=avpvh.nl`, wat dezelfde server is als `rechtspreker.nl`). Dit bestand is opgenomen in `.gitignore` zodat het lokaal blijft en nooit op GitHub terechtkomt.
- **Deployen**: regel: de server krijgt alléén wat nodig is om een lid te
  bedienen — geen tests, geen dev-tooling, geen secrets. Daarom deployen we
  via `git archive` (die `.gitattributes`' `export-ignore` respecteert —
  zie dat bestand voor wat precies wordt uitgesloten: `tests/`, `.github/`,
  `bin/`, `docs/`, `*.md`, dotfiles, `composer.json`/`.lock`), **niet** een
  rsync van de working tree:
  ```
  HOST="$DEPLOY_HOST"   # of grmt@cimico.com
  REMOTE_DIR=/opt/docker/volumes/html/wp-content-pvh/plugins/avpvh-bookkeeping   # of …/wp-content-company/…
  TMP=/tmp/avbk-deploy-$(date +%s)
  ssh "$HOST" "mkdir -p $TMP" \
    && git archive HEAD | ssh "$HOST" "tar -x -C $TMP" \
    && ssh "$HOST" "rsync -rlt --omit-dir-times --no-owner --no-group --perms --chmod=D775,F664 --delete --exclude=vendor --exclude=output $TMP/ $REMOTE_DIR/ && rm -rf $TMP"
  ```
  (Niet `rsync -a`: zie de gedeelde CLAUDE.md, php-fpm moet kunnen
  schrijven wat je uitrolt.)
  `vendor/` en `output/` staan niet in git (zie `.gitignore`) maar zijn wel
  nodig op productie resp. gegenereerd materiaal dat er mag blijven staan —
  vandaar de `--exclude` erop, zodat `--delete` ze met rust laat. Wijzigt
  `vendor/` (composer-afhankelijkheden), sync die dan apart:
  `rsync -rlt --omit-dir-times --no-owner --no-group --perms --chmod=D775,F664 --delete vendor/ "$HOST":$REMOTE_DIR/vendor/`.
  Check vóór elke deploy dat de archive schoon is:
  `git archive HEAD | tar -t | grep -E '\.md$|\.sh$|\.env|^\.|(^|/)test'`
  moet niets teruggeven. Dit is de live WordPress-install, gedraaid in
  Docker (webserver-container `scripts-wordpress-pvh-1`).
  Voor een losse bugfix aan één bestand (tussen volledige deploys in) mag
  je nog steeds gericht rsyncen, bijv.
  `rsync -rlt --no-owner --no-group --perms --chmod=D775,F664 --relative includes/class-db.php "$HOST":$REMOTE_DIR/` —
  maar doe daarna op een logisch moment alsnog een volledige archive-deploy,
  anders ontstaat weer drift tussen wat git denkt dat er staat en wat er
  werkelijk staat (zoals ontdekt tijdens deze sessie: 129 bestanden op
  productie die niet in git zaten, waaronder `.env.local` en `.claude/`).
- **Database / WP-CLI**: gebruik de daarvoor bedoelde `wpcli-pvh`
  service uit `docker-compose.yml` — **niet** `docker exec` direct op
  de webserver-container (`scripts-wordpress-pvh-1`): die heeft buiten
  de normale PHP-FPM-requestflow om geen werkende databaseverbinding
  (ontdekt tijdens deze sessie — `wp-load.php` requiren via een kale
  `docker exec php` geeft daar "Error establishing a database
  connection", ook al draait de site zelf prima).
  ```
  ssh "$DEPLOY_HOST" "docker compose -f /opt/docker/scripts/docker-compose.yml run --rm --no-deps wpcli-pvh wp <commando>"
  ```
  Bijv. `wp option get siteurl`, `wp db query "SELECT ..."`,
  `wp eval-file ...`. Laat `-it` weg — er is geen TTY beschikbaar via
  een niet-interactieve SSH-aanroep, dat geeft anders een docker-
  compose-TTY-fout. Een "Permission denied ... wpdb/" regel van een
  ander plugin (Code Snippets) in de output is onschuldig en negeerbaar.
  Alléén lezen tenzij expliciet gevraagd om iets te wijzigen — dit is
  productiedata van een echte vereniging (zie ook AGENTS.md over namen
  in query-resultaten: nooit overnemen in code, commits, of losse
  bestanden in de repo).
