# Live test against a local Dokploy

`DokployLiveTest` deploys an application named `whoami` on a real Dokploy and follows it to `done`. It is skipped
unless both variables are set.

```bash
../testing/dokploy-local/up.sh
DEPLOY_LIVE_URL=http://127.0.0.1:3300 \
DEPLOY_LIVE_KEY_FILE="$(realpath ../testing/dokploy-local/.credentials)" \
  ../testing/run-plugin-tests.sh Deploy
```

The key file needs an `API_KEY=` line. The test never prints the key. Dokploy keys allow 10 requests a day by
default, and `testing/dokploy-local/bootstrap.sh` turns that limit off for the local instance.

`RequestPathLiveTest` uses the same variables and the same `whoami` app. It runs a deploy, sets and unsets
`DEPLOY_LIVE_PROBE` on `whoami`, then approves a protected run. It makes many Dokploy calls, so the key needs no
rate limit. It removes the probe variable in a `finally` block. A crash can still leave it behind, and it is harmless.

## Recreate the whoami app after `down.sh --purge`

`up.sh` creates the admin user and key but no apps. With `K` set to the key and `B=http://127.0.0.1:3300/api`:

1. `POST $B/project.create {"name":"e2e"}`. Note `environment.environmentId` in the response.
2. `POST $B/application.create {"name":"whoami","environmentId":"<id>","sourceType":"docker"}`. Note `applicationId`.
3. `POST $B/application.saveDockerProvider {"applicationId":"<id>","dockerImage":"traefik/whoami","username":null,"password":null,"registryUrl":null}`
4. `POST $B/domain.create {"applicationId":"<id>","host":"whoami.localtest.me","port":80,"https":false,"certificateType":"none","domainType":"application"}`

Send every request with the header `x-api-key: $K` and `content-type: application/json`.
