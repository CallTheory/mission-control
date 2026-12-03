<div>
    <div class="p-6">
        <h3 class="text-lg font-medium text-surface-fg mb-4">MCP Server &mdash; Streamable HTTP Test</h3>

        {{-- This page used to open an EventSource against /api/mcp/user-info.
             That endpoint never existed, and EventSource ignores a `headers`
             option entirely (its only init field is withCredentials), so the
             bearer token was never sent either. The server has always spoken
             Streamable HTTP -- one endpoint, JSON-RPC over POST, GET answered
             with 405 -- which is what the 2025-03-26 spec replaced the old
             HTTP+SSE transport with. This talks to it directly via fetch(). --}}
        <p class="text-sm text-surface-fg-soft mb-4">
            JSON-RPC 2.0 over POST to <code class="bg-surface-2 px-1 rounded">/api/mcp/protocol</code>.
            No streaming connection is held open, so nothing here needs proxy buffering turned off.
        </p>

        <div class="mb-4">
            <label for="apiToken" class="text-sm text-surface-fg-soft mb-1 block">API Token</label>
            <input type="text" id="apiToken" placeholder="Paste your API token"
                   class="w-full px-3 py-2 border border-border rounded-md focus:outline-none focus:ring-2 focus:ring-info">
            <p class="text-xs text-muted mt-1">
                <a href="{{ route('api-tokens.index') }}" class="font-semibold text-primary hover:underline">Create one under API Tokens</a>.
                Any token works &mdash; access is decided by your team and role, not by the token's permissions.
            </p>
        </div>

        <div class="mb-4">
            <label for="callId" class="text-sm text-surface-fg-soft mb-1 block">Call ID (for Get Call Details)</label>
            <input type="text" id="callId" inputmode="numeric" placeholder="e.g. 1234567" value=""
                   class="w-full px-3 py-2 border border-border rounded-md focus:outline-none focus:ring-2 focus:ring-info">
        </div>

        <div class="mb-4 flex flex-wrap gap-2">
            <button id="initBtn" class="px-4 py-2 bg-info text-info-fg rounded-md hover:bg-info-hover focus:outline-none focus:ring-2 focus:ring-info">
                Initialize
            </button>
            <button id="listToolsBtn" disabled
                    class="px-4 py-2 bg-success text-success-fg rounded-md hover:bg-success-hover focus:outline-none focus:ring-2 focus:ring-success disabled:opacity-50">
                List Tools
            </button>
            <button id="searchCallsBtn" disabled
                    class="px-4 py-2 bg-accent text-accent-fg rounded-md hover:bg-accent-hover focus:outline-none focus:ring-2 focus:ring-accent disabled:opacity-50">
                Search Last Hour
            </button>
            <button id="callDetailsBtn" disabled
                    class="px-4 py-2 bg-accent text-accent-fg rounded-md hover:bg-accent-hover focus:outline-none focus:ring-2 focus:ring-accent disabled:opacity-50">
                Get Call Details
            </button>
            <button id="clearBtn" class="px-4 py-2 bg-surface-3 text-surface-fg rounded-md hover:bg-border-strong focus:outline-none focus:ring-2 focus:ring-border">
                Clear Log
            </button>
        </div>

        <div>
            <h4 class="text-md font-medium text-surface-fg mb-2">Request / Response Log</h4>
            <div id="requestLog" class="p-3 bg-surface-2 rounded-md h-96 overflow-y-auto font-mono text-xs">
                <div class="text-muted">No requests sent yet...</div>
            </div>
        </div>
    </div>

    <script>
        (function () {
            const apiTokenInput = document.getElementById('apiToken');
            const callIdInput = document.getElementById('callId');
            const initBtn = document.getElementById('initBtn');
            const listToolsBtn = document.getElementById('listToolsBtn');
            const searchCallsBtn = document.getElementById('searchCallsBtn');
            const callDetailsBtn = document.getElementById('callDetailsBtn');
            const clearBtn = document.getElementById('clearBtn');
            const requestLog = document.getElementById('requestLog');

            // One of App\Services\Mcp\McpServer::PROTOCOL_VERSIONS.
            const PROTOCOL_VERSION = '2025-06-18';
            const ENDPOINT = '/api/mcp/protocol';

            let requestId = 1;
            let initialized = false;

            function log(message, type = 'info') {
                const stamp = new Date().toLocaleTimeString();
                const entry = document.createElement('div');
                entry.className = {
                    error: 'text-danger mb-2',
                    success: 'text-success mb-2',
                    request: 'text-info mb-2',
                    response: 'text-accent mb-2',
                }[type] || 'text-surface-fg-soft mb-2';

                if (type === 'request' || type === 'response') {
                    const pre = document.createElement('pre');
                    pre.className = 'whitespace-pre-wrap break-words';
                    pre.textContent = `[${stamp}] ${type.toUpperCase()}:\n${message}`;
                    entry.appendChild(pre);
                } else {
                    entry.textContent = `[${stamp}] ${message}`;
                }

                if (requestLog.firstChild && requestLog.firstChild.textContent.includes('No requests sent yet')) {
                    requestLog.innerHTML = '';
                }

                requestLog.appendChild(entry);
                requestLog.scrollTop = requestLog.scrollHeight;
            }

            // A notification has no id and gets 202 with no body back.
            async function send(method, params = null, notification = false) {
                const token = apiTokenInput.value.trim();

                if (!token) {
                    log('Enter an API token first.', 'error');
                    return null;
                }

                const request = { jsonrpc: '2.0', method: method };
                if (!notification) {
                    request.id = requestId++;
                }
                if (params !== null) {
                    request.params = params;
                }

                log(JSON.stringify(request, null, 2), 'request');

                let response;
                try {
                    response = await fetch(ENDPOINT, {
                        method: 'POST',
                        headers: {
                            'Authorization': `Bearer ${token}`,
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify(request),
                    });
                } catch (error) {
                    log(`Network error reaching ${ENDPOINT}: ${error.message}`, 'error');
                    return null;
                }

                // Report the status rather than failing silently. A 404 here almost
                // always means the mcp-server feature flag is off, which is
                // otherwise indistinguishable from a bad token.
                if (!response.ok) {
                    const body = await response.text();
                    log(`HTTP ${response.status} ${response.statusText} from ${ENDPOINT}`, 'error');

                    if (response.status === 404) {
                        log('The endpoint is not registered. Enable the MCP Server feature under System.', 'error');
                    } else if (response.status === 401) {
                        log('Token rejected. Create a fresh one under API Tokens.', 'error');
                    } else if (response.status === 403) {
                        log('Authenticated, but the MCP Server utility is not enabled for your team or role.', 'error');
                    }

                    if (body) {
                        log(body.slice(0, 2000), 'response');
                    }

                    return null;
                }

                if (response.status === 202) {
                    log('202 Accepted (notification, no reply).', 'info');
                    return {};
                }

                const data = await response.json();
                log(JSON.stringify(data, null, 2), 'response');

                // A JSON-RPC error arrives with HTTP 200, so it has to be read
                // out of the body rather than the status.
                if (data && data.error) {
                    log(`JSON-RPC error ${data.error.code}: ${data.error.message}`, 'error');
                    return null;
                }

                return data;
            }

            initBtn.addEventListener('click', async () => {
                log('Initializing...', 'info');

                const response = await send('initialize', {
                    protocolVersion: PROTOCOL_VERSION,
                    capabilities: { tools: {}, resources: {} },
                    clientInfo: { name: 'mission-control-test', version: '1.0.0' },
                });

                if (response && response.result) {
                    const served = response.result.protocolVersion;
                    log(`Initialized. Server protocol: ${served}`, 'success');

                    if (served && served !== PROTOCOL_VERSION) {
                        log(`Note: this page speaks ${PROTOCOL_VERSION}.`, 'info');
                    }

                    initialized = true;
                    listToolsBtn.disabled = false;
                    searchCallsBtn.disabled = false;
                    callDetailsBtn.disabled = false;

                    await send('notifications/initialized', null, true);
                }
            });

            listToolsBtn.addEventListener('click', async () => {
                if (!initialized) {
                    log('Initialize first.', 'error');
                    return;
                }

                log('Listing tools...', 'info');
                const response = await send('tools/list');

                if (response && response.result) {
                    const tools = response.result.tools || [];
                    log(`${tools.length} tool(s) available.`, 'success');

                    if (tools.length === 0) {
                        log('None enabled. Check Allowed Tools under System > MCP Server.', 'info');
                    }
                }
            });

            searchCallsBtn.addEventListener('click', async () => {
                if (!initialized) {
                    log('Initialize first.', 'error');
                    return;
                }

                // Naive local time; the server reads it in the switch's timezone.
                const pad = (n) => String(n).padStart(2, '0');
                const hourAgo = new Date(Date.now() - 3600 * 1000);
                const start = `${hourAgo.getFullYear()}-${pad(hourAgo.getMonth() + 1)}-${pad(hourAgo.getDate())} ${pad(hourAgo.getHours())}:${pad(hourAgo.getMinutes())}:00`;

                log('Searching calls from the last hour...', 'info');

                const response = await send('tools/call', {
                    name: 'search_calls',
                    arguments: { start: start, limit: 10 },
                });

                if (response && response.result) {
                    log(response.result.isError ? 'The tool reported an error (see response).' : 'Search complete.', response.result.isError ? 'error' : 'success');
                }
            });

            callDetailsBtn.addEventListener('click', async () => {
                if (!initialized) {
                    log('Initialize first.', 'error');
                    return;
                }

                const callId = callIdInput.value.trim();
                if (!/^\d+$/.test(callId)) {
                    log('Enter a numeric call ID (try Search Last Hour first).', 'error');
                    return;
                }

                log(`Fetching details for call ${callId}...`, 'info');

                const response = await send('tools/call', {
                    name: 'get_call_details',
                    arguments: { isCallId: callId },
                });

                if (response && response.result) {
                    log(response.result.isError ? 'The tool reported an error (see response).' : 'Call details retrieved.', response.result.isError ? 'error' : 'success');
                }
            });

            clearBtn.addEventListener('click', () => {
                requestLog.innerHTML = '<div class="text-muted">Log cleared...</div>';
            });
        })();
    </script>
</div>
