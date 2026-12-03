<x-guest-layout>
    <x-authentication-card>
        <x-slot name="logo">
            <x-authentication-card-logo />
        </x-slot>

        <h1 class="text-lg font-semibold text-surface-fg">
            {{ __('Connect :client to :app?', ['client' => $client->name, 'app' => config('app.name')]) }}
        </h1>

        @if ($allowed)
            <p class="mt-3 text-sm text-surface-fg-soft">
                {{ __(':client is asking to use the Mission Control MCP server as you, :name.', ['client' => $client->name, 'name' => auth()->user()->name]) }}
            </p>

            <ul class="mt-4 space-y-2 text-sm text-surface-fg-soft list-disc pl-5">
                <li>{{ __('It can read call records, messages, transcripts, recordings and fax status for the accounts your team can see.') }}</li>
                <li>{{ __('It cannot change anything in Mission Control or the Intelligent Series.') }}</li>
                @if ($team)
                    <li>{{ __('Access follows your current team, :team, and your role on it.', ['team' => $team->name]) }}</li>
                @endif
                <li>{{ __('You can disconnect it at any time by deleting its token under API Tokens.') }}</li>
            </ul>

            <p class="mt-4 text-xs text-muted">
                {{ __('After you approve, you will be sent back to :host.', ['host' => $redirectHost]) }}
                {{ __('Only approve if you started this connection yourself.') }}
            </p>
        @else
            <p class="mt-3 text-sm text-surface-fg-soft">
                {{ __('The MCP Server utility is not enabled for your current team or role, so this connection cannot be approved. Ask an administrator, or switch to a team that has it.') }}
            </p>
        @endif

        <form method="POST" action="{{ route('mcp.oauth.authorize.decide') }}" class="mt-6 flex items-center justify-end gap-3">
            @csrf
            <input type="hidden" name="response_type" value="code">
            <input type="hidden" name="code_challenge_method" value="S256">
            <input type="hidden" name="client_id" value="{{ $params['client_id'] }}">
            <input type="hidden" name="redirect_uri" value="{{ $params['redirect_uri'] }}">
            <input type="hidden" name="code_challenge" value="{{ $params['code_challenge'] }}">
            @if ($params['state'] !== null)
                <input type="hidden" name="state" value="{{ $params['state'] }}">
            @endif

            <x-secondary-button type="submit" name="decision" value="deny">
                {{ __('Cancel') }}
            </x-secondary-button>

            @if ($allowed)
                <x-button name="decision" value="approve">
                    {{ __('Approve') }}
                </x-button>
            @endif
        </form>
    </x-authentication-card>
</x-guest-layout>
