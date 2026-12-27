# Region Contains API

## Overview

Answers one question for an Intelligent Series script: **is this address inside this map
region**, or **inside any of this client's regions?** Regions are drawn and managed at [System → Map Regions](../../system/geo-regions.md);
addresses are looked up with your own [Geocodio](../../system/integrations.md#geocodio) key.

> **Endpoints**
>
> - One region: `GET` or `POST` `/api/regions/area/{region}/contains`
> - A client's regions: `GET` or `POST` `/api/regions/client/{clientNumber}/contains`

Both take the same parameters, need the same token and answer with the same status codes.

## Authentication

**An API token is always required**, even when [System → API Gateway](../../system/api-gateway.md)
is set to whitelist-only or no token. Every check can spend a Geocodio lookup on your key,
so this endpoint is never open.

The token must have the **`regions:check`** permission, ticked when the token is created
(or edited) on the user's **API Tokens** page. Existing tokens do not get it automatically,
and a browser session does not count. If the API Gateway's IP whitelist is on, it applies
as well.

Send the token as `Authorization: Bearer <token>`.

## Parameters

| Parameter | Required | Type | Details |
|-----------|----------|------|---------|
| `region` | **Required** (one region) | `String` | In the URL: the region's **script name**, e.g. `north-dispatch-zone` |
| `clientNumber` | **Required** (by client) | `String` | In the URL: an Intelligent Series client number, digits only, e.g. `1234`. Every active region tagged with it is checked |
| `address` | **Required** | `String` | Query string or `POST` field. The full street address, up to 500 characters |
| `format` | *Optional* | `String` | `json` (default) or `text` |

Give as much of the address as you have: street, city and state/province, or a postal
code. `123 Main St` on its own cannot be located. Addresses are looked up in the region's
country (US or Canada); there is no need to add the country yourself.

## Responses

Intelligent Series scripting can read a response body **only on a 200**. On any error the
script sees the status code alone, so each failure has its own code. Branch on the code.

| Code | Meaning | What the script should usually do |
|------|---------|-----------------------------------|
| **200** | Answered. Read the body | Use the answer |
| **400** | `address` missing or blank, or an unknown `format` | Script bug: fix the script |
| **401** | No token, or the token is invalid or revoked | Configuration: fix the token |
| **403** | Token lacks `regions:check`, or the caller's IP is not on the whitelist | Configuration: fix the token or whitelist |
| **404** | No active region with that script name, no active region tagged with that client number, or Map Regions is switched off | Configuration: check the region's script name and that it is active |
| **422** | The address could not be found, or only to a city, postal code, county or state, or less precisely than the region's **minimum match** (by client: see [below](#by-client-number)) | Ask the caller to confirm the address, then try again |
| **429** | More than 60 checks a minute from this token | Wait and retry, or fall back to the manual process |
| **503** | Address lookup unavailable: no Geocodio key stored, key rejected, daily lookup limit reached, or Geocodio down or slow | Fall back to the manual process. Asking the caller again will not help |

422 and 503 are kept apart on purpose: 422 means *the address* is the problem, 503 means
*the lookup* is.

### `format=text`

The body is a bare `1` (inside) or `0` (outside). This is the easiest form to branch on in
a script.

### `format=json` (default)

```json
{
    "inside": true,
    "region": "north-dispatch-zone",
    "matched_address": "1109 N Highland St, Arlington, VA 22201",
    "latitude": 38.886665,
    "longitude": -77.094733,
    "precision": "rooftop",
    "distance_to_edge_m": 412.6
}
```

| Field | Meaning |
|-------|---------|
| `inside` | The answer. A point exactly on the boundary counts as inside |
| `matched_address` | The address Geocodio matched, so a script can read it back to the caller. For Canada, only the first three characters of the postal code are returned |
| `precision` | `rooftop` (the building), `address` (estimated along the street from the house number) or `street` |
| `distance_to_edge_m` | Metres from the matched point to the nearest edge of the region, inside or out |

> **Close to the edge?** An `address`-precision match can be tens of metres from the real
> building. If `distance_to_edge_m` is small (under about 50 m), consider confirming with
> the caller rather than relying on `inside` alone.

### By client number

`/api/regions/client/{clientNumber}/contains` checks the address against every **active**
region whose **Client numbers** include `clientNumber`:

- Inside **any** of them is a `1` / `"inside": true`.
- Outside all of them is a `0` / `"inside": false`.
- **422** if the address is outside every region that accepted the match while another
  of the client's regions refused it as less precise than its minimum match, since the
  address might be in that one. If any region contains the address, the answer is inside
  whatever the others said.

The address is looked up once per country, however many regions the client has. The JSON
body adds `client` and `regions`:

```json
{
    "inside": true,
    "client": "1234",
    "regions": ["north-dispatch-zone"],
    "region": "north-dispatch-zone",
    "matched_address": "1109 N Highland St, Arlington, VA 22201",
    "latitude": 38.886665,
    "longitude": -77.094733,
    "precision": "rooftop",
    "distance_to_edge_m": 412.6
}
```

| Field | Meaning |
|-------|---------|
| `regions` | Every one of the client's regions the address is inside; empty when outside |
| `region` | The region `distance_to_edge_m` refers to: when inside, the one the address is deepest in; when outside, the nearest |

## Examples

Ready-made requests for every case below, including each error code, are in the
repository's `http/` folder as a [Bruno](https://www.usebruno.com/) collection, a Postman
collection, and a `.http` file. See `http/README.md`.

| Value | Example |
|-------|---------|
| Region script name | `north-dispatch-zone` |
| Bearer token | `MISSION_CONTROL_API_TOKEN` |

### Text answer

```curl
curl --get 'https://mc.yourdomain.tld/api/regions/area/north-dispatch-zone/contains' \
--header 'Authorization: Bearer MISSION_CONTROL_API_TOKEN' \
--data-urlencode 'address=1109 N Highland St, Arlington, VA 22201' \
--data-urlencode 'format=text'
```

```
1
```

### By client number

```curl
curl --get 'https://mc.yourdomain.tld/api/regions/client/1234/contains' \
--header 'Authorization: Bearer MISSION_CONTROL_API_TOKEN' \
--data-urlencode 'address=1109 N Highland St, Arlington, VA 22201' \
--data-urlencode 'format=text'
```

### JSON answer, posted as form fields

```curl
curl --location --request POST 'https://mc.yourdomain.tld/api/regions/area/north-dispatch-zone/contains' \
--header 'Authorization: Bearer MISSION_CONTROL_API_TOKEN' \
--form 'address="1109 N Highland St, Arlington, VA 22201"'
```

## In an Intelligent Series script

1. Call the endpoint with `format=text`, passing the address field the agent filled in.
   Use the client endpoint when the account's service area is (or may become) several
   regions; adding a region to it is then just tagging it, with no script change.
2. Branch on the HTTP status code:
   - **200**: branch again on the body, `1` or `0`.
   - **422**: prompt the agent to confirm or correct the address with the caller and call
     again.
   - **anything else**: take the manual path (ask a supervisor, use a map, and so on), and
     let whoever maintains the script know. 401, 403 and 404 are configuration problems;
     503 usually means the Geocodio key or its daily limit.

Before going live, use **Test address** on the region at System → Map Regions. It runs
exactly what the API runs, including the lookup, and shows the code a script would get.
