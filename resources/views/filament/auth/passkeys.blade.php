{{-- The browser half of "Add a passkey" (App\Filament\Auth\ManagesPasskeys): the dialog
     sends the options in the nexusdav-passkey-create event, the browser makes the passkey,
     and registerPasskey() checks and stores it. --}}
<div
    x-data="{
        supported: true,
        init() {
            this.supported = window.PublicKeyCredential !== undefined && window.isSecureContext && window.location.origin === @js($origin)
        },
        async create(detail) {
            try {
                const credential = await navigator.credentials.create({ publicKey: window.NexusdavPasskeys.creationOptions(detail.options) })

                if (credential) {
                    await $wire.registerPasskey(detail.name, window.NexusdavPasskeys.serialize(credential))

                    return
                }
            } catch (error) {
                // Cancelled, timed out, or this device already holds one of the user's passkeys.
            }

            $wire.passkeyNotCreated()
        },
    }"
    x-on:nexusdav-passkey-create.window="create($event.detail)"
>
    <p x-show="! supported" x-cloak style="margin: 0 0 1rem; font-size: 0.875rem; color: var(--warning-600);">
        {{ __('This browser cannot use a passkey for this server here. Passkeys work on a secure page at :url.', ['url' => $origin]) }}
    </p>

    @if ($passkeys->isEmpty())
        <p style="margin: 0; font-size: 0.875rem; color: var(--gray-500);">{{ __('No passkeys yet.') }}</p>
    @endif
</div>
