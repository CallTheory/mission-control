# API request collections

Ready-made requests for Mission Control's API, in three formats. They hold the same
requests; use whichever tool you already have.

| Tool | Open |
|------|------|
| [Bruno](https://www.usebruno.com/) (free, offline) | **Open Collection** → the `http/bruno` folder |
| [Postman](https://www.postman.com/) | **Import** both files in `http/postman` |
| PhpStorm HTTP Client / VS Code REST Client | `http/*.http`, with tokens in `http/http-client.private.env.json` (git-ignored) |

## Set up

1. Pick the environment: **Local** in Bruno, **Mission Control (local)** in Postman.
2. Set `baseUrl` if your app is not at `http://localhost:8081`.
3. Set `token` to an API token with the **`regions:check`** permission (created on your
   **API Tokens** page). `tokenWithoutPermission` is any valid token *without* it, and is
   only used by the 403 request.
4. Set `region` to a region's script name and `client` to a client number tagged on one
   or more active regions. Change the addresses to ones inside and outside your regions.

Tokens are secret variables: Bruno keeps their values on your machine, outside the
collection files, and the Postman environment file ships with them blank. Don't
commit a filled-in export.

Each request has tests for the status code (and body, on a 200), so running a whole
folder checks every case. Every new address costs one Geocodio lookup; repeats come from
the 90-day cache, except the city-only 422 request, which is never cached.

## Requests

- **Map Regions** ([docs](../docs/api/regions/contains.md))
  - *One region*: inside/outside as text, JSON, and a POST with form fields
  - *By client*: the same against `/api/regions/client/{client}/contains`
  - *Error codes*: 400, 401, 403, 404 and 422
