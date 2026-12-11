# API Gateway

Secure access to your Mission Control API by API tokens or IP white lists.

![API Gateway](../assets/images/system-api-gateway.png)

You can use both the API whitelist and the API tokens to secure your API access.

## Require API Tokens

API tokens are created by individual users and are used to authenticate API requests.
Generate one at `/user/api-tokens` — click the user icon in the top right corner, then
**API Tokens**.

Send the token as a bearer token in the `Authorization` header:

```
Authorization: Bearer <api_key>
Accept: application/json
```

Set the `Accept` header as well, so that errors come back as JSON rather than HTML.

> Query-string and form-field API keys are not accepted on these endpoints. If you need to
> authorize a caller that cannot set a header, use the API whitelist below instead.

> Some endpoints require a token **whatever this setting says**: `/api/me`, Recent Caller,
> and the [Region Contains API](../api/regions/contains.md), which also needs the token to
> carry the `regions:check` permission.

## API Whitelist

Enter an IP address or network in /CIDR format to enable the whitelist - **_one per-line_**. 

> This feature support both IPv4 and IPv6 addresses/networks.

Assuming a well-behaved proxy, we will use the `X-Forwarded-*` family of headers to determine the client's IP address.

## Error status codes

Intelligent Series scripting can read a response body only on a 200; on an error it sees
the status code alone. So errors from `/api/*` keep their real status code, and scripts
can branch on it:

| Code | Meaning |
|------|---------|
| 400 | Bad request, or an error the endpoint did not classify |
| 401 | Missing or invalid API token |
| 403 | Refused: IP not on the whitelist, or the token lacks a required permission |
| 404 | No such endpoint or record, or the feature is switched off |
| 422 | The input was understood but cannot be used (see each endpoint) |
| 429 | Rate limited |
| 503 | A service the endpoint depends on is unavailable |

> Before December 2026, every error except 404 was returned as 400. A script that checked
> specifically for 400 on a bad token, a whitelist refusal or a rate limit should now check
> for 401, 403 or 429. Scripts that only check for 200 are unaffected.
