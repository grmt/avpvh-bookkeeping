# Browser tests

Playwright tests for the member pages, at desktop, phone and tablet size. They
run against a WordPress in Docker (wp-env) with avpvh-members from GitHub
`main`, and in CI on every pull request. The shared setup (login, screen
sizes, CI workflow) is in [grmt/wp-plugin-ci](https://github.com/grmt/wp-plugin-ci#browser-tests-playwright).

| File | What |
|---|---|
| `balance.spec.cjs` | The bijdrage page: Status filter, filtering on a phone, "Betaal ook voor" |
| `seed.php` | Test data: a made-up family (Anna, Bram, Cas Jansen) and the page `/bijdrage/` |
| `mu-plugins/avpvh-e2e.php` | Test site only: the test login |
| `playwright.config.cjs` | Port 8892, login through the test endpoint |

## Run locally

```bash
npm ci
npx playwright install chromium   # once
npm run e2e:env:start             # WordPress at http://localhost:8892, admin / password
npm run e2e:seed                  # (again) fills in the test data
npm run test:e2e                  # all sizes, headless
npm run test:e2e -- --project=mobile
npm run test:e2e:headed           # watch it in a browser window
npm run e2e:env:stop
```

wp-env keeps the avpvh-members download it fetched first. To test against
the current `main` of avpvh-members, run `npx wp-env start --update`. CI
always fetches it fresh.

`seed.php` refuses any site that is not on localhost, and wipes and refills
the members and bookkeeping tables. The site itself has no real data: test
data stays made up, never copied from a live site.

`.wp-env.json` sets `AVPVH_JWT_SECRET` to a fixed value: avpvh-members ends a
session without one. It is a test value for this local site only.
