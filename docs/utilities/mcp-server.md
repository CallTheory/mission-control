# MCP Server

The MCP (Model Context Protocol) Server gives AI assistants — Claude, ChatGPT, Claude Code,
VS Code, or your own agent — read-only access to Mission Control call data. A user adds
the server URL to their AI client, signs in to Mission Control in the browser, and the
assistant can then search calls, read call details and transcripts, and check fax status.

## Access

The MCP Server requires the `utility.mcp_server` capability, and must be enabled both as a
system utility and for the team. The **MCP Server** system feature must also be on, and
**Enable MCP Server** switched on under System → MCP Server. Personal teams cannot use it.
See [Permissions](../system/permissions.md).

Every tool applies the same account rules as the call pages (`App\Support\CallAccess`):
a team sees the calls in its allowed accounts and billing codes, and a team whose account
scope has never been set sees none. `search_faxes` additionally requires the Cloud Faxing
utility.

## Connecting an AI client

| | |
|---|---|
| **Server URL** | `https://your-server.tld/api/mcp/protocol` |
| **Transport** | Streamable HTTP — JSON-RPC 2.0 by `POST`, plain JSON responses. No Server-Sent Events; `GET` returns `405`. |
| **Protocol versions** | `2025-11-25`, `2025-06-18`, `2025-03-26` (the client's choice, if listed) |
| **Authentication** | OAuth 2.1 (automatic) or a bearer API token |

### With OAuth (Claude, ChatGPT and most clients)

Give the client the server URL and nothing else. For example, in Claude: *Settings →
Connectors → Add custom connector*, paste the URL. In Claude Code:

```bash
claude mcp add --transport http mission-control https://your-server.tld/api/mcp/protocol
```

then run `/mcp` to sign in.

What happens:

1. The client calls the endpoint without a token and gets `401` with a
   `WWW-Authenticate` header pointing at
   `/.well-known/oauth-protected-resource/api/mcp/protocol`.
2. It reads that and `/.well-known/oauth-authorization-server` to find the endpoints, and
   registers itself at `/api/mcp/oauth/register` (dynamic client registration).
3. Your browser opens `/mcp/oauth/authorize`. Sign in as usual — password, SAML, 2FA all
   apply — and approve the connection on the consent page.
4. The client receives a one-hour access token and a 30-day refresh token, which it renews
   automatically.

Nothing has to be registered with Anthropic, OpenAI or any other provider: their products
are the OAuth client, and Mission Control is the authorization server. The server must be
reachable from wherever the client runs — for Claude.ai and ChatGPT that means the public
internet, since their servers make the calls.

Each connection appears on the user's **API Tokens** page as `MCP OAuth: <client name>`.
Deleting it there disconnects the client; its refresh token stops working too. These
tokens only work on the MCP endpoint, not on the rest of the API.

> **SAML users:** if the IdP posts back cross-site, the browser may not return to the
> consent page after sign-in and lands on the dashboard instead. Start the connection again
> from the client — you are now signed in and go straight to the consent page.

### With an API token

For scripts and clients without OAuth, create a token at `/user/api-tokens` and send it as
`Authorization: Bearer <token>`. Any token works; access is decided by the user's team and
role, not by the token's permissions.

## Tools

Administrators choose which tools are offered under System → MCP Server → Available MCP
Tools. Until that list is first saved every tool is offered; after that it is exactly the
switched-on set, so tools added in later releases start switched off.

| Tool | Arguments | Returns |
|---|---|---|
| `search_calls` | `start` (required), `end`, `clientNumber`, `callerNumber`, `agentId`, `minDurationSeconds`, `maxDurationSeconds`, `hasMessages`, `hasRecordings`, `messageText`, `messageField`, `oldestFirst`, `limit` (≤100) | Calls in a window of at most 31 days, newest first, in the call center's timezone (the switch data timezone setting), which the result reports |
| `get_call_details` | `isCallId` | The call, its messages, message history, agent timeline, and whether a recording/transcript exists |
| `get_call_transcript` | `isCallId` | The Whisper transcript as text plus timed segments. If none exists yet it starts transcription and returns `status: "processing"` — call again in a minute or two |
| `get_call_recording` | `isCallId` | MP3 audio content. Recordings over the max response size (default 1 MB, roughly one minute) return an error pointing at the transcript |
| `search_faxes` | `clientNumber`, `faxNumber`, `status` (`pending`/`success`/`failed`), `since`, `until`, `limit` | Outbound cloud faxes and their delivery status. Faxes carry no billing code, so a team scoped only by billing code sees none |

A tool failure the caller can act on (no such call, bad date) comes back as a normal result
with `isError: true`, so the model can read it and retry. Unexpected failures are logged and
reported to the client as a generic message.

### Adding a tool

1. Create a class in `app/Services/Mcp/Tools/` implementing `ToolInterface`: a name, a
   description written for the model, a JSON Schema for its arguments, `authorize()`, and
   `execute()` returning a `ToolResult`.
2. For call data, use the `LoadsAuthorizedCalls` trait and the `CallRecords` gateway — never
   query the Stats models directly, and never skip `CallAccess`.
3. If the data belongs to another utility, check that utility's capability in `authorize()`.
4. Add the class to `McpServer::TOOLS`. It is resolved through the container, so constructor
   dependencies are injected.
5. Throw `ToolException` for failures the caller should see.

## Settings

System → MCP Server:

- **Rate limit** — requests per minute per user (default 100).
- **Timeout** — seconds per request (default 30).
- **Max response size** — bytes (default 1 MB). Larger responses become a JSON-RPC error.
- **Require team context** — reject users with no current team.
- **Logging** — logs each request's method and user id, and response sizes. Arguments
  and results are not logged.
- **CORS origins** — origins allowed to call the endpoint from a browser.

## Examples

```bash
# List the tools available to this token's user
curl -X POST https://your-server.tld/api/mcp/protocol \
  -H "Authorization: Bearer YOUR_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","method":"tools/list","id":1}'

# Calls from one account this morning
curl -X POST https://your-server.tld/api/mcp/protocol \
  -H "Authorization: Bearer YOUR_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","method":"tools/call","params":{"name":"search_calls","arguments":{"start":"2026-12-01 08:00:00","end":"2026-12-01 12:00:00","clientNumber":"1234"}},"id":2}'

# A call's transcript
curl -X POST https://your-server.tld/api/mcp/protocol \
  -H "Authorization: Bearer YOUR_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","method":"tools/call","params":{"name":"get_call_transcript","arguments":{"isCallId":"1234567"}},"id":3}'
```

## Protocol test

The MCP Server utility page (`/utilities/mcp-server`) has a built-in tester: paste an API
token, initialize, list tools, search the last hour of calls, and fetch one call's details.

## References

- [MCP specification](https://modelcontextprotocol.io/specification/2025-06-18)
- [Streamable HTTP transport](https://modelcontextprotocol.io/specification/2025-06-18/basic/transports)
- [MCP authorization](https://modelcontextprotocol.io/specification/2025-06-18/basic/authorization)
