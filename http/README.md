# API request files

Ready-to-run requests for Mission Control's `/api` endpoints, one `.http` file per area,
each request with a pass/fail check on its status code (and its answer, where there is one).
The Map Regions requests also come as a [Bruno and Postman collection](#bruno-and-postman),
for anyone without an `.http` runner.

| File | Covers |
|------|--------|
| `utilities.http` | The text utilities: case conversion, base64, `is/json`, `is/url`, `text-between`, `preg-match` |
| `account.http` | `/api/me`: who a token belongs to |
| `agents.http` | Recent caller lookup |
| `inbound-email.http` | Forwarding an inbound email. **Its first request sends a real email** |
| `regions.http` | Map Regions: one region (`/api/regions/area/{slug}/contains`) and a client's group of regions (`/api/regions/client/{clientNumber}/contains`) |

Not covered: the MCP endpoints (called by AI clients after their OAuth sign-in), the fax
webhooks (signed calls from mFax and RingCentral), the inbound email view (signed links
only), and the Stripe fill-out (a valid request creates a real Stripe customer).

## Running them

- **PhpStorm**: built in. Open a file and click the run arrow beside a request, or the
  double arrow at the top to run the whole file. Pick the `local` environment when asked.
- **VS Code**: the **httpyac** extension runs requests and checks, and reads the same
  environment files. The **REST Client** extension sends the requests but ignores the
  checks; it doesn't read these environment files, so copy `baseUrl` and `token` into
  `rest-client.environmentVariables` in your VS Code settings.
- **Command line / CI**: JetBrains' `ijhttp` or `httpyac` can run the files headless.

## Setup

`http-client.env.json` (in git) holds the base URL, `http://localhost:8081` for Sail.
Tokens go in **`http-client.private.env.json`**, which is git-ignored. Create it next to
this README:

```json
{
  "local": {
    "token": "1|your-api-token",
    "tokenWithoutPermission": "2|a-token-without-regions-check",
    "inboundEmailForwardSecret": "the INBOUND_EMAIL_FORWARD_SECRET value"
  }
}
```

Only `token` is needed for most files. Create one from the user menu, **API Tokens**. Some
endpoints need a particular permission on the token (the region check needs
`regions:check`); each file says what it needs at the top.

Values specific to your data, such as a region's script name or a client number, are
variables at the top of each file (`@region = ...`). Edit them there.

## Bruno and Postman

The Map Regions requests from `regions.http`, as collections with the same tests:

| Tool | Open |
|------|------|
| [Bruno](https://www.usebruno.com/) (free, offline) | **Open Collection** → the `http/bruno` folder |
| [Postman](https://www.postman.com/) | **Import** both files in `http/postman` |

Pick the environment (**Local** in Bruno, **Mission Control (local)** in Postman), then set
`baseUrl`, `token` (with `regions:check`), `region` and `client`, and change the addresses
to ones inside and outside your regions. `tokenWithoutPermission` is only for the 403
request. Tokens are secret variables: Bruno keeps their values on your machine, outside
the collection files, and the Postman environment ships with them blank. Don't commit a
filled-in export.

Every new address costs one Geocodio lookup; repeats come from the 90-day cache, except
the city-only 422 request, which is never cached.

## Conventions

These keep the `.http` files working in every tool above. (Bruno and Postman have no such
limits, so their POST requests send real form fields.)

- **Parameters go in the query string, never in a request body.** REST Client doesn't
  know the `> {% %}` check blocks and sends them as the request body. With no real body
  that's harmless; with one it would corrupt it. Every endpoint here reads query
  parameters on POST as well as GET.
- **URL-encode values yourself**: `%20` for a space, `%2B` for `+` (a raw `+` arrives as a
  space), `%2F` for `/`. Neither tool documents what it does with a bare space.
- **No `Accept` header.** IS scripts don't send one, so the status codes you see are the
  ones a script gets.
- **Auth failures expect 401**, the behavior that ships with the Map Regions work. Before
  that is merged they come back as 400, so those checks fail on older builds.
